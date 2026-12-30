<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Domain\Security\PasskeyVerificationException;
use App\Identity\Infrastructure\Security\MfaSessionState;
use App\Identity\Infrastructure\Security\WebAuthnPasskeyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class PasskeyLoginController extends AbstractController
{
    public const string LOGIN_FORM_CSRF_TOKEN_ID = 'authenticate';
    public const string LOGIN_PASSKEY_CSRF_TOKEN_ID = 'identity_login_passkey';
    public const string CSRF_EXPIRED_ERROR_CODE = 'csrf_expired';
    private const string WEBAUTHN_PURPOSE_LOGIN = 'login';

    public function __construct(
        private readonly WebAuthnPasskeyService $passkeyService,
        private readonly Security $security,
        private readonly MfaSessionState $mfaSessionState,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
    ) {
    }

    #[Route('/login/csrf-refresh', name: 'identity_login_csrf_refresh', methods: ['GET'])]
    public function refreshCsrfTokens(): JsonResponse
    {
        $response = new JsonResponse([
            'loginToken' => $this->csrfTokenManager->getToken(self::LOGIN_FORM_CSRF_TOKEN_ID)->getValue(),
            'passkeyToken' => $this->csrfTokenManager->getToken(self::LOGIN_PASSKEY_CSRF_TOKEN_ID)->getValue(),
        ], Response::HTTP_OK);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    #[Route('/login/passkey/options', name: 'identity_login_passkey_options', methods: ['POST'])]
    public function options(Request $request): JsonResponse
    {
        $csrfError = $this->validateHeaderCsrf($request, self::LOGIN_PASSKEY_CSRF_TOKEN_ID);
        if ($csrfError !== null) {
            return $csrfError;
        }

        $options = $this->passkeyService->createAuthenticationOptions(null, $request, self::WEBAUTHN_PURPOSE_LOGIN);

        return new JsonResponse($options, Response::HTTP_OK);
    }

    #[Route('/login/passkey/verify', name: 'identity_login_passkey_verify', methods: ['POST'])]
    public function verify(Request $request): JsonResponse
    {
        $csrfError = $this->validateHeaderCsrf($request, self::LOGIN_PASSKEY_CSRF_TOKEN_ID);
        if ($csrfError !== null) {
            return $csrfError;
        }

        $payload = $this->decodeJsonBody($request);
        $credential = $payload['credential'] ?? $payload;
        if (!is_array($credential)) {
            return new JsonResponse(['error' => 'Fehlende Passkey-Daten.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $credentialJson = json_encode($credential, JSON_THROW_ON_ERROR);
            $result = $this->passkeyService->verifyAuthentication(
                $credentialJson,
                $request,
                self::WEBAUTHN_PURPOSE_LOGIN,
                null,
            );
        } catch (CustomUserMessageAccountStatusException $exception) {
            return new JsonResponse(['error' => $exception->getMessageKey()], Response::HTTP_FORBIDDEN);
        } catch (PasskeyVerificationException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNAUTHORIZED);
        }

        $this->security->login($result->user, 'form_login', 'main');

        if ($result->userVerified) {
            $this->mfaSessionState->markVerified($result->user->getId());
            $redirect = $this->generateUrl('app_home');
        } elseif ($result->user->isTotpEnabled()) {
            $redirect = $this->generateUrl('identity_mfa_verify');
        } else {
            $this->mfaSessionState->markVerified($result->user->getId());
            $redirect = $this->generateUrl('app_home');
        }

        return new JsonResponse([
            'redirect' => $redirect,
        ], Response::HTTP_OK);
    }

    private function validateHeaderCsrf(Request $request, string $tokenId): ?JsonResponse
    {
        $token = (string) $request->headers->get('X-CSRF-Token', '');
        if ($token === '' || !$this->csrfTokenManager->isTokenValid(new CsrfToken($tokenId, $token))) {
            return new JsonResponse([
                'error' => 'Die Anmeldesitzung ist abgelaufen. Bitte laden Sie die Seite neu und versuchen Sie es erneut.',
                'code' => self::CSRF_EXPIRED_ERROR_CODE,
            ], Response::HTTP_BAD_REQUEST);
        }

        return null;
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
