<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Notifications\PasswordResetAvailabilityInterface;
use App\Identity\Infrastructure\Security\LoginThrottledException;
use App\Identity\Infrastructure\Security\SessionIdleTimeoutSubscriber;
use App\Identity\Infrastructure\SystemOperations\SetupStateDetector;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class LoginController extends AbstractController
{
    public function __construct(
        private readonly SetupStateDetector $setupStateDetector,
        private readonly PasswordResetAvailabilityInterface $passwordResetAvailability,
    ) {
    }

    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(Request $request, AuthenticationUtils $authenticationUtils): Response
    {
        if ($this->getUser() !== null) {
            return $this->redirectToRoute('app_home');
        }

        $authError = $authenticationUtils->getLastAuthenticationError();
        $errorMessage = null;
        $sessionRefreshedNotice = null;
        $timeoutNotice = null;

        if ($authError instanceof LoginThrottledException) {
            $errorMessage = $authError->getMessageKey();
        } elseif ($authError instanceof CustomUserMessageAccountStatusException) {
            $errorMessage = $authError->getMessageKey();
        } elseif ($authError instanceof InvalidCsrfTokenException) {
            $sessionRefreshedNotice = 'Die Anmeldeseite war laenger geoeffnet und wurde automatisch aktualisiert. Bitte melden Sie sich erneut an.';
        } elseif ($authError !== null) {
            $errorMessage = 'Ungueltige Anmeldedaten. Bitte pruefen Sie E-Mail-Adresse und Passwort.';
        } elseif ($request->query->getString('reason') === 'timeout') {
            $timeoutNotice = SessionIdleTimeoutSubscriber::EXPIRED_MESSAGE;
        }

        return $this->render('identity/login.html.twig', [
            'last_username' => $authenticationUtils->getLastUsername(),
            'errorMessage' => $errorMessage,
            'sessionRefreshedNotice' => $sessionRefreshedNotice,
            'timeoutNotice' => $timeoutNotice,
            'setupDetection' => $this->setupStateDetector->detectDetailed(),
            'passwordResetAvailable' => $this->passwordResetAvailability->isAnyActiveConfigAllowingPasswordReset(),
        ]);
    }

    #[Route('/logout', name: 'app_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Logout is handled by the Symfony security firewall.');
    }
}
