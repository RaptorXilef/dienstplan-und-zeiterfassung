<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Security\StepUpVerificationInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\SystemOperations\StepUpProofStoreInterface;
use App\Identity\Domain\Security\PasskeyVerificationException;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\WebAuthnPasskeyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class TenantStepUpPasskeyController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'security_step_up_passkey';

    private const array ALLOWED_ACTION_KEYS = [
        StepUpVerificationInterface::ACTION_MAIL_CRON_REVEAL,
    ];

    public function __construct(
        private readonly UserPasskeyRepositoryInterface $passkeyRepository,
        private readonly StepUpProofStoreInterface $stepUpProofStore,
        private readonly WebAuthnPasskeyService $passkeyService,
        private readonly SecurityAuditLogger $auditLogger,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route('/security/step-up/passkey/options', name: 'app_security_step_up_passkey_options', methods: ['POST'])]
    public function options(Request $request): JsonResponse
    {
        $actor = $this->requireAuthenticatedUser();
        $this->assertValidHeaderCsrf($request);

        $payload = $this->decodeJsonBody($request);
        $actionKey = $this->parseActionKey($payload['action'] ?? null);
        if ($actionKey === null) {
            return $this->jsonNoStore(['error' => 'Ungueltige Aktion fuer die Step-Up-Bestaetigung.'], Response::HTTP_BAD_REQUEST);
        }

        if ($this->passkeyRepository->countByUserId($actor->getId()) === 0) {
            return $this->jsonNoStore(['error' => 'Fuer Ihr Konto ist kein Passkey registriert.'], Response::HTTP_BAD_REQUEST);
        }

        $options = $this->passkeyService->createAuthenticationOptions(
            forUser: $actor,
            request: $request,
            purpose: 'step_up:'.$actionKey,
        );

        return $this->jsonNoStore($options, Response::HTTP_OK);
    }

    #[Route('/security/step-up/passkey/verify', name: 'app_security_step_up_passkey_verify', methods: ['POST'])]
    public function verify(Request $request): JsonResponse
    {
        $actor = $this->requireAuthenticatedUser();
        $this->assertValidHeaderCsrf($request);

        $payload = $this->decodeJsonBody($request);
        $actionKey = $this->parseActionKey($payload['action'] ?? null);
        if ($actionKey === null) {
            return $this->jsonNoStore(['error' => 'Ungueltige Aktion fuer die Step-Up-Bestaetigung.'], Response::HTTP_BAD_REQUEST);
        }

        $credential = $payload['credential'] ?? null;
        if (!is_array($credential)) {
            return $this->jsonNoStore(['error' => 'Fehlende Passkey-Daten.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $credentialJson = json_encode($credential, JSON_THROW_ON_ERROR);
            $result = $this->passkeyService->verifyAuthentication(
                credentialJson: $credentialJson,
                request: $request,
                purpose: 'step_up:'.$actionKey,
                expectedUser: $actor,
            );
        } catch (CustomUserMessageAccountStatusException $exception) {
            $this->recordFailure($actor, $actionKey, 'inactive_account');

            return $this->jsonNoStore(['error' => $exception->getMessageKey()], Response::HTTP_FORBIDDEN);
        } catch (PasskeyVerificationException $exception) {
            $this->recordFailure($actor, $actionKey, 'passkey_verification_failed');

            return $this->jsonNoStore(['error' => $exception->getMessage()], Response::HTTP_UNAUTHORIZED);
        }

        if (!$result->userVerified) {
            $this->recordFailure($actor, $actionKey, 'passkey_user_not_verified');

            return $this->jsonNoStore([
                'error' => 'Fuer die Step-Up-Bestaetigung ist eine biometrische oder PIN-Verifikation am Passkey erforderlich.',
            ], Response::HTTP_UNAUTHORIZED);
        }

        $proofToken = $this->stepUpProofStore->issueActionProof(
            userId: $actor->getId(),
            actionKey: $actionKey,
            ttlSeconds: StepUpProofStoreInterface::DEFAULT_TTL_SECONDS,
        );

        return $this->jsonNoStore([
            'ok' => true,
            'proofToken' => $proofToken,
            'action' => $actionKey,
            'expiresInSeconds' => StepUpProofStoreInterface::DEFAULT_TTL_SECONDS,
        ], Response::HTTP_OK);
    }

    private function requireAuthenticatedUser(): UserEntity
    {
        $user = $this->getUser();
        if (!$user instanceof UserEntity) {
            throw new AccessDeniedHttpException('Anmeldung erforderlich.');
        }

        return $user;
    }

    private function assertValidHeaderCsrf(Request $request): void
    {
        $token = (string) $request->headers->get('X-CSRF-Token', '');
        if ($token === '' || !$this->csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_TOKEN_ID, $token))) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJsonBody(Request $request): array
    {
        try {
            $decoded = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new BadRequestHttpException('Ungueltiger JSON-Request.', previous: $e);
        }

        if (!is_array($decoded)) {
            throw new BadRequestHttpException('Ungueltiger JSON-Request.');
        }

        /* @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function parseActionKey(mixed $rawAction): ?string
    {
        if (!is_string($rawAction)) {
            return null;
        }

        $trimmed = trim($rawAction);

        return in_array($trimmed, self::ALLOWED_ACTION_KEYS, true) ? $trimmed : null;
    }

    private function recordFailure(UserEntity $actor, string $actionKey, string $reason): void
    {
        $this->auditLogger->record(
            actor: $actor,
            action: SecurityAuditAction::MailStepUpFailed,
            targetType: 'mail_configuration',
            targetId: null,
            metadata: [
                'action_key' => $actionKey,
                'reason' => $reason,
            ],
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonNoStore(array $data, int $status): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
