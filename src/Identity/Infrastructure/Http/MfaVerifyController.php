<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Identity\KioskSessionKeys;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\Security\AuthRateLimiterInterface;
use App\Identity\Domain\Security\MfaEnforcementPolicy;
use App\Identity\Domain\Security\PasskeyVerificationException;
use App\Identity\Domain\Security\RecoveryCodeGenerator;
use App\Identity\Domain\Security\SecretCipherException;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\MfaSessionState;
use App\Identity\Infrastructure\Security\WebAuthnPasskeyService;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class MfaVerifyController extends AbstractController
{
    public const string PASSKEY_MFA_CSRF_TOKEN_ID = 'identity_mfa_passkey';
    private const string WEBAUTHN_PURPOSE_MFA = 'mfa';

    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly UserPasskeyRepositoryInterface $passkeyRepository,
        private readonly TotpService $totpService,
        private readonly RecoveryCodeGenerator $recoveryCodeGenerator,
        private readonly SecretCipherInterface $secretCipher,
        private readonly WebAuthnPasskeyService $passkeyService,
        private readonly MfaSessionState $mfaSessionState,
        private readonly AuthRateLimiterInterface $authRateLimiter,
        private readonly SecurityAuditLogger $auditLogger,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly MfaEnforcementPolicy $mfaEnforcementPolicy = new MfaEnforcementPolicy(),
    ) {
    }

    #[Route('/mfa/verify', name: 'identity_mfa_verify', methods: ['GET', 'POST'])]
    public function verify(Request $request): Response
    {
        $user = $this->requireAuthenticatedUser();
        $passkeyCount = $this->passkeyRepository->countByUserId($user->getId());
        $hasMfa = $user->isTotpEnabled() || $passkeyCount > 0;

        if ($this->mfaSessionState->isVerifiedFor($user->getId())) {
            return $this->redirectToRoute('app_home');
        }

        if (!$hasMfa) {
            if ($this->mfaEnforcementPolicy->isMfaMandatory($user->highestRole())) {
                return $this->redirectToRoute('identity_security_index');
            }

            return $this->redirectToRoute('app_home');
        }

        $clientIp = $request->getClientIp() ?? 'unknown';
        $rateLimitStatus = $this->authRateLimiter->checkMfa($user->getId(), $clientIp);

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('identity_mfa_verify', $request->request->getString('_token'))) {
                throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
            }

            $mode = $request->request->getString('mode', 'totp');

            if (!$rateLimitStatus->allowed) {
                $this->auditLogger->record(
                    actor: $user,
                    action: SecurityAuditAction::MfaVerificationFailed,
                    targetType: 'user',
                    targetId: $user->getIdString(),
                    metadata: [
                        'mode' => $mode,
                        'reason' => 'rate_limited',
                        'retry_after_seconds' => $rateLimitStatus->retryAfterSeconds,
                    ],
                );

                return $this->renderVerifyView(
                    user: $user,
                    passkeyCount: $passkeyCount,
                    remainingAttempts: 0,
                    lockoutMessage: self::formatMfaLockoutMessage($rateLimitStatus->retryAfterSeconds),
                    statusCode: Response::HTTP_TOO_MANY_REQUESTS,
                    retryAfterSeconds: $rateLimitStatus->retryAfterSeconds,
                );
            }

            if ($mode === 'recovery') {
                return $this->handleRecoveryCodeVerification($user, $request);
            }

            return $this->handleTotpVerification($user, $request);
        }

        $sessionRemaining = max(0, MfaSessionState::MAX_FAILED_ATTEMPTS - $this->mfaSessionState->getFailedAttempts());
        $remainingAttempts = min($sessionRemaining, $rateLimitStatus->remainingAttempts);
        $lockoutMessage = !$rateLimitStatus->allowed
            ? self::formatMfaLockoutMessage($rateLimitStatus->retryAfterSeconds)
            : null;

        return $this->renderVerifyView(
            user: $user,
            passkeyCount: $passkeyCount,
            remainingAttempts: $remainingAttempts,
            lockoutMessage: $lockoutMessage,
        );
    }

    #[Route('/mfa/passkey/options', name: 'identity_mfa_passkey_options', methods: ['POST'])]
    public function passkeyOptions(Request $request): JsonResponse
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidHeaderCsrf($request, self::PASSKEY_MFA_CSRF_TOKEN_ID);

        $options = $this->passkeyService->createAuthenticationOptions($user, $request, self::WEBAUTHN_PURPOSE_MFA);

        return new JsonResponse($options, Response::HTTP_OK);
    }

    #[Route('/mfa/passkey/verify', name: 'identity_mfa_passkey_verify', methods: ['POST'])]
    public function passkeyVerify(Request $request): JsonResponse
    {
        $user = $this->requireAuthenticatedUser();
        $this->assertValidHeaderCsrf($request, self::PASSKEY_MFA_CSRF_TOKEN_ID);

        $clientIp = $request->getClientIp() ?? 'unknown';
        $rateLimitStatus = $this->authRateLimiter->checkMfa($user->getId(), $clientIp);
        if (!$rateLimitStatus->allowed) {
            $this->auditLogger->record(
                actor: $user,
                action: SecurityAuditAction::MfaVerificationFailed,
                targetType: 'user',
                targetId: $user->getIdString(),
                metadata: [
                    'mode' => 'passkey',
                    'reason' => 'rate_limited',
                    'retry_after_seconds' => $rateLimitStatus->retryAfterSeconds,
                ],
            );

            return new JsonResponse(
                ['error' => self::formatMfaLockoutMessage($rateLimitStatus->retryAfterSeconds)],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) $rateLimitStatus->retryAfterSeconds],
            );
        }

        $payload = $this->decodeJsonBody($request);
        $credential = $payload['credential'] ?? $payload;
        if (!is_array($credential)) {
            return new JsonResponse(['error' => 'Fehlende Passkey-Daten.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $credentialJson = json_encode($credential, JSON_THROW_ON_ERROR);
            $this->passkeyService->verifyAuthentication($credentialJson, $request, self::WEBAUTHN_PURPOSE_MFA, $user);
        } catch (CustomUserMessageAccountStatusException $exception) {
            $redirectUrl = $this->resolvePostTerminationLoginUrl($request);
            $this->terminateSession($request);

            return new JsonResponse([
                'error' => $exception->getMessageKey(),
                'redirect' => $redirectUrl,
            ], Response::HTTP_FORBIDDEN);
        } catch (PasskeyVerificationException $exception) {
            $attempts = $this->mfaSessionState->incrementFailedAttempts();
            $this->authRateLimiter->recordMfaFailure($user->getId(), $clientIp);
            $this->auditLogger->record(
                actor: $user,
                action: SecurityAuditAction::MfaVerificationFailed,
                targetType: 'user',
                targetId: $user->getIdString(),
                metadata: [
                    'mode' => 'passkey',
                    'attempts' => $attempts,
                ],
            );

            if ($attempts >= MfaSessionState::MAX_FAILED_ATTEMPTS) {
                $redirectUrl = $this->resolvePostTerminationLoginUrl($request);
                $this->terminateSession($request);

                return new JsonResponse([
                    'error' => 'Zu viele fehlgeschlagene MFA-Versuche. Bitte melden Sie sich erneut an.',
                    'redirect' => $redirectUrl,
                ], Response::HTTP_UNAUTHORIZED);
            }

            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNAUTHORIZED);
        }

        $targetUrl = $this->completeVerification($user, $request);

        return new JsonResponse(['redirect' => $targetUrl], Response::HTTP_OK);
    }

    private function handleTotpVerification(UserEntity $user, Request $request): RedirectResponse
    {
        $encryptedSecret = $user->getTotpSecretEncrypted();
        if (!$user->isTotpEnabled() || $encryptedSecret === null) {
            return $this->handleFailedAttempt($user, $request, 'totp');
        }

        try {
            $secret = $this->secretCipher->decrypt($encryptedSecret);
        } catch (SecretCipherException) {
            return $this->handleFailedAttempt($user, $request, 'totp');
        }

        $code = $request->request->getString('code');
        $matchedSlice = $this->totpService->verifyCode(
            $secret,
            $code,
            $user->getLastTotpTimeSlice(),
            config: $user->getTotpConfig(),
        );
        if ($matchedSlice === null) {
            return $this->handleFailedAttempt($user, $request, 'totp');
        }

        $user->recordTotpTimeSlice($matchedSlice);
        $this->userRepository->save($user);

        return new RedirectResponse($this->completeVerification($user, $request));
    }

    private function handleRecoveryCodeVerification(UserEntity $user, Request $request): RedirectResponse
    {
        $recoveryCode = $request->request->getString('recovery_code');
        $remainingHashes = $this->recoveryCodeGenerator->verifyAndConsume(
            $recoveryCode,
            $user->getRecoveryCodeHashes(),
        );

        if ($remainingHashes === null) {
            return $this->handleFailedAttempt($user, $request, 'recovery');
        }

        $user->replaceRecoveryCodeHashes($remainingHashes);
        $this->userRepository->save($user);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::MfaRecoveryCodeUsed,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'remaining_codes' => count($remainingHashes),
            ],
        );

        if (count($remainingHashes) <= 2) {
            $this->addFlash(
                'error',
                sprintf(
                    'Hinweis: Sie haben nur noch %d Wiederherstellungscode(s) uebrig. Bitte erzeugen Sie unter Kontosicherheit neue Codes.',
                    count($remainingHashes),
                ),
            );
        }

        return new RedirectResponse($this->completeVerification($user, $request));
    }

    private function handleFailedAttempt(UserEntity $user, Request $request, string $mode): RedirectResponse
    {
        $clientIp = $request->getClientIp() ?? 'unknown';
        $rateLimitStatus = $this->authRateLimiter->recordMfaFailure($user->getId(), $clientIp);
        $attempts = $this->mfaSessionState->incrementFailedAttempts();

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::MfaVerificationFailed,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'mode' => $mode,
                'attempts' => $attempts,
                'remaining_attempts' => $rateLimitStatus->remainingAttempts,
            ],
        );

        if ($attempts >= MfaSessionState::MAX_FAILED_ATTEMPTS) {
            $redirectUrl = $this->resolvePostTerminationLoginUrl($request);
            $this->terminateSession($request);
            $this->addFlash('error', 'Zu viele fehlgeschlagene Bestaetigungsversuche. Ihre Sitzung wurde beendet. Bitte melden Sie sich erneut an.');

            return new RedirectResponse($redirectUrl);
        }

        if (!$rateLimitStatus->allowed) {
            $this->addFlash('error', self::formatMfaLockoutMessage($rateLimitStatus->retryAfterSeconds));

            return $this->redirectToRoute('identity_mfa_verify');
        }

        $this->addFlash('error', 'Ungueltiger Bestaetigungscode. Bitte versuchen Sie es erneut.');

        return $this->redirectToRoute('identity_mfa_verify');
    }

    private function completeVerification(UserEntity $user, Request $request): string
    {
        $this->authRateLimiter->resetMfa($user->getId(), $request->getClientIp() ?? 'unknown');
        $targetPath = $this->mfaSessionState->consumeTargetPath();
        if ($request->hasSession()) {
            $request->getSession()->migrate(true);
        }
        $this->mfaSessionState->markVerified($user->getId());

        return $targetPath ?? $this->generateUrl('app_home');
    }

    private function renderVerifyView(
        UserEntity $user,
        int $passkeyCount,
        int $remainingAttempts,
        ?string $lockoutMessage = null,
        int $statusCode = Response::HTTP_OK,
        ?int $retryAfterSeconds = null,
    ): Response {
        $response = $this->render('identity/mfa_verify.html.twig', [
            'user' => $user,
            'totpEnabled' => $user->isTotpEnabled(),
            'totpConfig' => $user->getTotpConfig(),
            'totpDigits' => $user->getTotpDigits(),
            'hasPasskeys' => $passkeyCount > 0,
            'hasRecoveryCodes' => $user->remainingRecoveryCodeCount() > 0,
            'remainingAttempts' => $remainingAttempts,
            'lockoutMessage' => $lockoutMessage,
            'passkeyCsrfToken' => $this->csrfTokenManager->getToken(self::PASSKEY_MFA_CSRF_TOKEN_ID)->getValue(),
        ]);
        $response->setStatusCode($statusCode);
        if ($retryAfterSeconds !== null && $retryAfterSeconds > 0) {
            $response->headers->set('Retry-After', (string) $retryAfterSeconds);
        }

        return $response;
    }

    private static function formatMfaLockoutMessage(int $retryAfterSeconds): string
    {
        $minutes = max(1, (int) ceil($retryAfterSeconds / 60));

        return sprintf(
            'Zu viele fehlgeschlagene MFA-Versuche. Die Zwei-Faktor-Pruefung ist voruebergehend gesperrt (bitte ca. %d Min. warten).',
            $minutes,
        );
    }

    private function resolvePostTerminationLoginUrl(Request $request): string
    {
        if ($request->hasSession()) {
            $originFacilityId = $request->getSession()->get(KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID);
            if (is_string($originFacilityId) && trim($originFacilityId) !== '') {
                try {
                    $parsedFacilityId = FacilityId::fromString(trim($originFacilityId));

                    return $this->generateUrl('app_kiosk_login', [
                        'facilityId' => $parsedFacilityId->toString(),
                    ]);
                } catch (\InvalidArgumentException) {
                    // Fall back to standard /login for invalid values
                }
            }
        }

        return $this->generateUrl('app_login');
    }

    private function terminateSession(Request $request): void
    {
        $this->tokenStorage->setToken(null);
        if ($request->hasSession()) {
            $request->getSession()->invalidate();
        }
    }

    private function requireAuthenticatedUser(): UserEntity
    {
        $user = $this->getUser();
        if (!$user instanceof UserEntity) {
            throw new AccessDeniedHttpException('Anmeldung erforderlich.');
        }

        return $user;
    }

    private function assertValidHeaderCsrf(Request $request, string $tokenId): void
    {
        $token = (string) $request->headers->get('X-CSRF-Token', '');
        if ($token === '' || !$this->csrfTokenManager->isTokenValid(new CsrfToken($tokenId, $token))) {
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
}
