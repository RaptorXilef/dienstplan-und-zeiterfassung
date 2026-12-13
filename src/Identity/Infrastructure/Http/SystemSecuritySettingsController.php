<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\SystemSecuritySettingsRepositoryInterface;
use App\Identity\Application\SecuritySettings\UpdateSystemSecuritySettingsCommand;
use App\Identity\Application\SecuritySettings\UpdateSystemSecuritySettingsHandler;
use App\Identity\Domain\Security\TotpAlgorithm;
use App\Identity\Domain\Security\TotpConfig;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class SystemSecuritySettingsController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly SystemSecuritySettingsRepositoryInterface $settingsRepository,
        private readonly UpdateSystemSecuritySettingsHandler $updateHandler,
    ) {
    }

    #[Route('/admin/security-settings', name: 'app_admin_security_settings_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);

        return $this->render('identity/security_settings.html.twig', [
            'settings' => $this->settingsRepository->get(),
            'algorithms' => TotpAlgorithm::cases(),
            'allowedDigits' => TotpConfig::ALLOWED_DIGITS,
            'allowedPeriods' => TotpConfig::ALLOWED_PERIODS,
        ]);
    }

    #[Route('/admin/security-settings', name: 'app_admin_security_settings_update', methods: ['POST'])]
    public function update(Request $request): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);

        if (!$this->isCsrfTokenValid('admin_security_settings_update', $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }

        $algorithm = $request->request->getString('default_totp_algorithm', TotpAlgorithm::Sha1->value);
        $digits = $request->request->getInt('default_totp_digits', 6);
        $period = $request->request->getInt('default_totp_period', 30);
        $allowOverride = $request->request->getBoolean('allow_user_totp_override', false);

        try {
            $config = TotpConfig::fromPrimitives($algorithm, $digits, $period);
            $this->updateHandler->handle(new UpdateSystemSecuritySettingsCommand(
                actor: $this->actorProvider->requireCurrentActor(),
                defaultTotpConfig: $config,
                allowUserTotpOverride: $allowOverride,
            ));

            $this->addFlash('success', 'Globale TOTP-Sicherheitsrichtlinie wurde gespeichert. Bestehende Einrichtungen bleiben unveraendert gueltig.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_security_settings_index');
    }
}
