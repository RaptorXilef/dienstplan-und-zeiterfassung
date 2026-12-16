<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Identity\Application\PasswordReset\PasswordResetService;
use App\Identity\Application\PasswordReset\PasswordResetTokenInvalidException;
use App\Identity\Application\PasswordReset\PasswordResetValidationException;
use App\Identity\Domain\PasswordResetTokenPolicy;
use App\Identity\Infrastructure\Security\PasswordResetRateLimiter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PasswordResetController extends AbstractController
{
    public const string GENERIC_REQUEST_CONFIRMATION = 'Falls fuer diese E-Mail-Adresse ein aktives Konto existiert und der Passwort-Reset fuer Ihren Bereich freigegeben ist, wurde soeben ein Link zum Zuruecksetzen gesendet (gueltig fuer 60 Minuten).';
    private const string CSRF_REFRESHED_NOTICE = 'Die Sitzung ist abgelaufen und wurde automatisch aktualisiert. Bitte senden Sie das Formular erneut ab.';

    public function __construct(
        private readonly PasswordResetService $passwordResetService,
        private readonly PasswordResetRateLimiter $rateLimiter,
    ) {
    }

    #[Route('/forgot-password', name: 'identity_forgot_password', methods: ['GET', 'POST'])]
    public function requestReset(Request $request): Response
    {
        if ($this->getUser() !== null) {
            return $this->redirectToRoute('app_home');
        }

        $submitted = false;
        $errorMessage = null;
        $statusCode = Response::HTTP_OK;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('identity_forgot_password', $request->request->getString('_token'))) {
                $this->addFlash('warning', self::CSRF_REFRESHED_NOTICE);
                $redirect = $this->redirectToRoute('identity_forgot_password', [], Response::HTTP_SEE_OTHER);
                $redirect->headers->set('Cache-Control', 'no-store, private');

                return $redirect;
            }

            $clientIp = $request->getClientIp() ?? 'unknown';
            $rawEmail = $request->request->getString('email');

            if (!$this->rateLimiter->consumeIpQuota($clientIp)) {
                $errorMessage = 'Zu viele Anfragen in kurzer Zeit. Bitte warten Sie einige Minuten und versuchen Sie es erneut.';
                $statusCode = Response::HTTP_TOO_MANY_REQUESTS;
            } else {
                $submitted = true;

                if ($this->rateLimiter->consumeEmailQuota($rawEmail)) {
                    $this->passwordResetService->requestReset(
                        rawEmail: $rawEmail,
                        clientIp: $clientIp,
                        resetUrlBuilder: fn (string $rawToken): string => $this->generateUrl(
                            'identity_reset_password',
                            ['token' => $rawToken],
                            UrlGeneratorInterface::ABSOLUTE_URL,
                        ),
                    );
                }
            }
        }

        $response = $this->render('identity/forgot_password.html.twig', [
            'submitted' => $submitted,
            'confirmationMessage' => self::GENERIC_REQUEST_CONFIRMATION,
            'errorMessage' => $errorMessage,
        ]);
        $response->setStatusCode($statusCode);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    #[Route('/reset-password/{token}', name: 'identity_reset_password', methods: ['GET', 'POST'])]
    public function resetPassword(string $token, Request $request): Response
    {
        if ($this->getUser() !== null) {
            return $this->redirectToRoute('app_home');
        }

        $tokenValid = $this->passwordResetService->isTokenValid($token);
        $errorMessage = null;
        $statusCode = Response::HTTP_OK;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('identity_reset_password', $request->request->getString('_token'))) {
                $this->addFlash('warning', self::CSRF_REFRESHED_NOTICE);
                $redirect = $this->redirectToRoute('identity_reset_password', ['token' => $token], Response::HTTP_SEE_OTHER);
                $redirect->headers->set('Cache-Control', 'no-store, private');
                $redirect->headers->set('Referrer-Policy', 'no-referrer');

                return $redirect;
            }

            if (!$tokenValid) {
                $errorMessage = 'Dieser Link zum Zuruecksetzen des Passworts ist ungueltig, abgelaufen oder wurde bereits verwendet.';
                $statusCode = Response::HTTP_BAD_REQUEST;
            } else {
                $newPassword = $request->request->getString('new_password');
                $confirmPassword = $request->request->getString('confirm_password');

                try {
                    $this->passwordResetService->completeReset($token, $newPassword, $confirmPassword);
                    $this->addFlash('success', 'Ihr Passwort wurde erfolgreich zurueckgesetzt. Sie koennen sich jetzt mit Ihrem neuen Passwort anmelden.');

                    return $this->redirectToRoute('app_login');
                } catch (PasswordResetValidationException $exception) {
                    $errorMessage = $exception->getMessage();
                    $statusCode = Response::HTTP_UNPROCESSABLE_ENTITY;
                } catch (PasswordResetTokenInvalidException $exception) {
                    $tokenValid = false;
                    $errorMessage = $exception->getMessage();
                    $statusCode = Response::HTTP_BAD_REQUEST;
                }
            }
        }

        $response = $this->render('identity/reset_password.html.twig', [
            'token' => $token,
            'tokenValid' => $tokenValid,
            'minPasswordLength' => PasswordResetTokenPolicy::MIN_PASSWORD_LENGTH,
            'errorMessage' => $errorMessage,
        ]);
        $response->setStatusCode($statusCode);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
