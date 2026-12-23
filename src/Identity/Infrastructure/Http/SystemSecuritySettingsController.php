<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\IdleTimeoutPolicy;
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
            'idleBounds' => [
                'minAllowed' => IdleTimeoutPolicy::MIN_ALLOWED_BOUND,
                'maxMinAllowed' => IdleTimeoutPolicy::MAX_MIN_BOUND,
                'maxAllowed' => IdleTimeoutPolicy::MAX_ALLOWED_BOUND,
                'warningMin' => IdleTimeoutPolicy::WARNING_MIN_SECONDS,
                'warningMax' => IdleTimeoutPolicy::WARNING_MAX_SECONDS,
            ],
        ]);
    }

    #[Route('/admin/security-settings', name: 'app_admin_security_settings_update', methods: ['POST'])]
    public function update(Request $request): Response
    {
        $this->denyAccessUnlessGranted(UserRole::SuperAdmin->value);

        if (!$this->isCsrfTokenValid('admin_security_settings_update', $request->request->getString('_token'))) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }

        $currentSettings = $this->settingsRepository->get();
        $currentIdle = $currentSettings->getIdleTimeoutSettings();

        $algorithm = $request->request->getString('default_totp_algorithm', $currentSettings->getDefaultTotpAlgorithm()->value);
        $digits = $request->request->getInt('default_totp_digits', $currentSettings->getDefaultTotpDigits());
        $period = $request->request->getInt('default_totp_period', $currentSettings->getDefaultTotpPeriod());
        $allowOverride = $request->request->getBoolean('allow_user_totp_override', false);

        try {
            $idleMin = $this->parseRequiredIntField($request, 'idle_timeout_min_seconds', $currentIdle->minSeconds, 'Untergrenze fuer Idle-Timeout');
            $idleMax = $this->parseRequiredIntField($request, 'idle_timeout_max_seconds', $currentIdle->maxSeconds, 'Obergrenze fuer Idle-Timeout');
            $idleDefault = $this->parseRequiredIntField($request, 'idle_timeout_default_seconds', $currentIdle->normalDefaultSeconds, 'Standard-Timeout (normale Sitzungen)');
            $kioskDefault = $this->parseRequiredIntField($request, 'kiosk_idle_timeout_default_seconds', $currentIdle->kioskDefaultSeconds, 'Standard-Timeout (Kiosk-Sitzungen)');
            $warningDefault = $this->parseRequiredIntField($request, 'idle_warning_default_seconds', $currentIdle->warningDefaultSeconds, 'Standard-Vorwarnzeit');

            $idleSettings = IdleTimeoutPolicy::assertValidGlobalSettings(
                minSeconds: $idleMin,
                maxSeconds: $idleMax,
                normalDefaultSeconds: $idleDefault,
                kioskDefaultSeconds: $kioskDefault,
                warningDefaultSeconds: $warningDefault,
            );

            $config = TotpConfig::fromPrimitives($algorithm, $digits, $period);
            $this->updateHandler->handle(new UpdateSystemSecuritySettingsCommand(
                actor: $this->actorProvider->requireCurrentActor(),
                defaultTotpConfig: $config,
                allowUserTotpOverride: $allowOverride,
                idleTimeoutSettings: $idleSettings,
            ));

            $this->addFlash('success', 'Globale Sicherheitsrichtlinie (TOTP & automatische Abmeldung) wurde gespeichert.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_admin_security_settings_index');
    }

    private function parseRequiredIntField(Request $request, string $fieldName, int $fallbackWhenMissing, string $label): int
    {
        if (!$request->request->has($fieldName)) {
            return $fallbackWhenMissing;
        }

        $raw = trim($request->request->getString($fieldName));
        if ($raw === '' || preg_match('/^-?\d+$/', $raw) !== 1) {
            throw new \InvalidArgumentException(sprintf('Bitte geben Sie fuer "%s" eine gueltige Ganzzahl in Sekunden ein.', $label));
        }

        return (int) $raw;
    }
}
