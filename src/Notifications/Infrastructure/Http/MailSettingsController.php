<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Http;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\TenantMailFallbackPolicyUpdaterInterface;
use App\Contracts\Notifications\EffectiveMailConfigStatus;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\MailTriggerType;
use App\Contracts\Notifications\OutboundMailerPortInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Security\StepUpVerificationInterface;
use App\Contracts\Security\UserRole;
use App\Notifications\Application\Mail\MailConfigurationService;
use App\Notifications\Application\Mail\SaveMailConfigurationCommand;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Domain\Mail\MailConfigurationResolver;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
final class MailSettingsController extends AbstractController
{
    private const string STEP_UP_PASSKEY_CSRF_TOKEN_ID = 'security_step_up_passkey';

    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly MailConfigurationRepositoryInterface $repository,
        private readonly MailConfigurationService $mailConfigService,
        private readonly OutboundMailerPortInterface $outboundMailer,
        private readonly CarrierDirectoryInterface $carrierDirectory,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly TenantMailFallbackPolicyUpdaterInterface $tenantFallbackUpdater,
        private readonly SecurityAuditRecorderInterface $auditRecorder,
        private readonly StepUpVerificationInterface $stepUpVerifier,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly MailConfigurationResolver $mailConfigResolver = new MailConfigurationResolver(),
    ) {
    }

    // -------------------------------------------------------------------------
    // Tier 3: Global Fallback (/admin/mail-settings) - ROLE_SUPER_ADMIN ONLY
    // -------------------------------------------------------------------------

    #[Route('/admin/mail-settings', name: 'app_admin_mail_settings_index', methods: ['GET'])]
    public function globalIndex(): Response
    {
        $actor = $this->requireSuperAdmin();
        $config = $this->repository->findGlobalFallback();
        $globalFallbackAllowed = $config?->isGlobalFallbackAllowed() ?? false;
        $effectiveStatus = $this->mailConfigResolver->resolveGlobalPageStatus(
            globalConfig: $config?->toSnapshot(),
            globalFallbackAllowed: $globalFallbackAllowed,
        );

        return $this->renderSettingsPage(
            actor: $actor,
            scopeType: MailScopeType::GlobalFallback,
            scopeTargetId: null,
            pageTitle: 'Globaler E-Mail-Ausgang (System-Fallback)',
            pageSubtitle: 'Optionaler Standard-E-Mail-Ausgang fuer alle Traeger und Einrichtungen ohne eigene Konfiguration. Kann hier fuer das gesamte System vollstaendig deaktiviert werden.',
            scopeDisplayLabel: 'Globaler System-Fallback',
            config: $config,
            effectiveStatus: $effectiveStatus,
            saveRoute: $this->generateUrl('app_admin_mail_settings_save'),
            testRoute: $this->generateUrl('app_admin_mail_settings_test'),
            resetRoute: $this->generateUrl('app_admin_mail_settings_reset'),
            fallbackToggleRoute: $this->generateUrl('app_admin_mail_settings_toggle_fallback'),
            tenantFallbackToggleRoute: null,
            tenantFallbackCsrfTokenId: null,
            tenantFallbackAllowed: false,
            backUrl: $this->generateUrl('app_admin_system_index'),
            backLabel: 'Zur Systemwartung',
            carrier: null,
            facility: null,
        );
    }

    #[Route('/admin/mail-settings', name: 'app_admin_mail_settings_save', methods: ['POST'])]
    public function globalSave(Request $request): RedirectResponse
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidCsrf($request, 'mail_settings_save_global');

        $validation = $this->mailConfigService->saveConfiguration(
            $this->buildSaveCommand($request, $actor, MailScopeType::GlobalFallback, null),
        );

        if (!$validation->isValid()) {
            foreach ($validation->errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->redirectToRoute('app_admin_mail_settings_index');
        }

        $this->addFlash('success', 'Globaler E-Mail-Fallback wurde gespeichert (Zugangsdaten AES-256-GCM verschluesselt).');

        return $this->redirectToRoute('app_admin_mail_settings_index');
    }

    #[Route('/admin/mail-settings/fallback-toggle', name: 'app_admin_mail_settings_toggle_fallback', methods: ['POST'])]
    public function globalToggleFallback(Request $request): RedirectResponse
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidCsrf($request, 'mail_settings_toggle_global_fallback');

        $allowed = $request->request->getBoolean('global_fallback_allowed', false);
        $this->mailConfigService->toggleGlobalFallback($actor, $allowed);

        $this->addFlash(
            'success',
            $allowed
                ? 'Globaler E-Mail-Fallback ist fuer Traeger und Einrichtungen wieder erlaubt.'
                : 'Globaler E-Mail-Fallback wurde systemweit deaktiviert. Traeger/Einrichtungen muessen nun einen eigenen Ausgang konfigurieren.',
        );

        return $this->redirectToRoute('app_admin_mail_settings_index');
    }

    #[Route('/admin/mail-settings/test', name: 'app_admin_mail_settings_test', methods: ['POST'])]
    public function globalTest(Request $request): RedirectResponse
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidCsrf($request, 'mail_settings_test_global');

        $recipient = trim((string) $request->request->get('test_recipient_email', ''));
        $result = $this->mailConfigService->sendTestMail(
            actor: $actor,
            scopeType: MailScopeType::GlobalFallback,
            scopeTargetId: null,
            recipientEmail: $recipient,
            scopeDisplayLabel: 'Globaler System-Fallback',
        );

        $this->addTestResultFlash($result->success, $recipient, $result->errorMessage);

        return $this->redirectToRoute('app_admin_mail_settings_index');
    }

    #[Route('/admin/mail-settings/reset', name: 'app_admin_mail_settings_reset', methods: ['POST'])]
    public function globalReset(Request $request): RedirectResponse
    {
        $actor = $this->requireSuperAdmin();
        $this->assertValidCsrf($request, 'mail_settings_reset_global');

        $deleted = $this->mailConfigService->resetConfiguration($actor, MailScopeType::GlobalFallback, null);
        $this->addFlash(
            'success',
            $deleted
                ? 'Globale E-Mail-Konfiguration und verschluesselte Zugangsdaten wurden zurueckgesetzt.'
                : 'Es war keine globale E-Mail-Konfiguration gespeichert.',
        );

        return $this->redirectToRoute('app_admin_mail_settings_index');
    }

    // -------------------------------------------------------------------------
    // Tier 2: Carrier Mail Settings (/carriers/{carrierId}/mail-settings)
    // -------------------------------------------------------------------------

    #[Route('/carriers/{carrierId}/mail-settings', name: 'app_carrier_mail_settings_index', methods: ['GET'])]
    public function carrierIndex(string $carrierId): Response
    {
        [$actor, $carrier] = $this->requireCarrierMailAccess($carrierId);
        $config = $this->repository->findByCarrierId($carrier->id);
        $effectiveStatus = $this->outboundMailer->resolveEffectiveStatus(null, $carrier->id);

        return $this->renderSettingsPage(
            actor: $actor,
            scopeType: MailScopeType::Carrier,
            scopeTargetId: $carrier->id->toString(),
            pageTitle: sprintf('E-Mail-Ausgang: Traeger %s', $carrier->name),
            pageSubtitle: 'Primaerer E-Mail-Ausgang fuer alle Einrichtungen dieses Traegers. Einrichtungen koennen diese Einstellungen bei Bedarf einzeln ueberschreiben.',
            scopeDisplayLabel: sprintf('Traeger %s', $carrier->name),
            config: $config,
            effectiveStatus: $effectiveStatus,
            saveRoute: $this->generateUrl('app_carrier_mail_settings_save', ['carrierId' => $carrier->id->toString()]),
            testRoute: $this->generateUrl('app_carrier_mail_settings_test', ['carrierId' => $carrier->id->toString()]),
            resetRoute: $this->generateUrl('app_carrier_mail_settings_reset', ['carrierId' => $carrier->id->toString()]),
            fallbackToggleRoute: null,
            tenantFallbackToggleRoute: $actor->isSystemAdmin()
                ? $this->generateUrl('app_carrier_mail_settings_toggle_fallback', ['carrierId' => $carrier->id->toString()])
                : null,
            tenantFallbackCsrfTokenId: 'mail_settings_toggle_carrier_fallback_'.$carrier->id->toString(),
            tenantFallbackAllowed: $carrier->allowSystemMailFallback,
            backUrl: $this->isGranted(Permission::CarrierManage->value)
                ? $this->generateUrl('app_carrier_index')
                : $this->generateUrl('app_facility_index'),
            backLabel: $this->isGranted(Permission::CarrierManage->value)
                ? 'Zurueck zu Traegern'
                : 'Zurueck zu Einrichtungen',
            carrier: $carrier,
            facility: null,
        );
    }

    #[Route('/carriers/{carrierId}/mail-settings', name: 'app_carrier_mail_settings_save', methods: ['POST'])]
    public function carrierSave(string $carrierId, Request $request): RedirectResponse
    {
        [$actor, $carrier] = $this->requireCarrierMailAccess($carrierId);
        $this->assertValidCsrf($request, 'mail_settings_save_carrier_'.$carrier->id->toString());

        $validation = $this->mailConfigService->saveConfiguration(
            $this->buildSaveCommand($request, $actor, MailScopeType::Carrier, $carrier->id->toString()),
        );

        if (!$validation->isValid()) {
            foreach ($validation->errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->redirectToRoute('app_carrier_mail_settings_index', ['carrierId' => $carrier->id->toString()]);
        }

        $this->addFlash('success', sprintf('E-Mail-Ausgang fuer Traeger "%s" wurde gespeichert.', $carrier->name));

        return $this->redirectToRoute('app_carrier_mail_settings_index', ['carrierId' => $carrier->id->toString()]);
    }

    #[Route('/carriers/{carrierId}/mail-settings/fallback-toggle', name: 'app_carrier_mail_settings_toggle_fallback', methods: ['POST'])]
    public function carrierToggleFallback(string $carrierId, Request $request): RedirectResponse
    {
        [$actor, $carrier] = $this->requireCarrierMailAccess($carrierId);
        if (!$actor->isSystemAdmin()) {
            throw $this->createAccessDeniedException('Nur Admins oder Superadmins duerfen den System-E-Mail-Fallback fuer Traeger freigeben.');
        }

        $this->assertValidCsrf($request, 'mail_settings_toggle_carrier_fallback_'.$carrier->id->toString());

        $allowed = $request->request->getBoolean('allow_system_mail_fallback', false);
        $this->tenantFallbackUpdater->updateCarrierSystemMailFallback($carrier->id, $allowed);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'mail.tenant_fallback_toggled',
            targetType: 'carrier',
            targetId: $carrier->id->toString(),
            metadata: [
                'carrier_name' => $carrier->name,
                'allow_system_mail_fallback' => $allowed,
            ],
        );

        $this->addFlash(
            'success',
            $allowed
                ? sprintf('System-E-Mail als Fallback fuer Traeger "%s" wurde freigegeben (wirksam, sofern der globale Fallback aktiv ist).', $carrier->name)
                : sprintf('System-E-Mail als Fallback fuer Traeger "%s" wurde deaktiviert.', $carrier->name),
        );

        return $this->redirectToRoute('app_carrier_mail_settings_index', ['carrierId' => $carrier->id->toString()]);
    }

    #[Route('/carriers/{carrierId}/mail-settings/test', name: 'app_carrier_mail_settings_test', methods: ['POST'])]
    public function carrierTest(string $carrierId, Request $request): RedirectResponse
    {
        [$actor, $carrier] = $this->requireCarrierMailAccess($carrierId);
        $this->assertValidCsrf($request, 'mail_settings_test_carrier_'.$carrier->id->toString());

        $recipient = trim((string) $request->request->get('test_recipient_email', ''));
        $result = $this->mailConfigService->sendTestMail(
            actor: $actor,
            scopeType: MailScopeType::Carrier,
            scopeTargetId: $carrier->id->toString(),
            recipientEmail: $recipient,
            scopeDisplayLabel: sprintf('Traeger %s', $carrier->name),
        );

        $this->addTestResultFlash($result->success, $recipient, $result->errorMessage);

        return $this->redirectToRoute('app_carrier_mail_settings_index', ['carrierId' => $carrier->id->toString()]);
    }

    #[Route('/carriers/{carrierId}/mail-settings/reset', name: 'app_carrier_mail_settings_reset', methods: ['POST'])]
    public function carrierReset(string $carrierId, Request $request): RedirectResponse
    {
        [$actor, $carrier] = $this->requireCarrierMailAccess($carrierId);
        $this->assertValidCsrf($request, 'mail_settings_reset_carrier_'.$carrier->id->toString());

        $deleted = $this->mailConfigService->resetConfiguration($actor, MailScopeType::Carrier, $carrier->id->toString());
        $this->addFlash(
            'success',
            $deleted
                ? sprintf('E-Mail-Konfiguration fuer Traeger "%s" wurde zurueckgesetzt.', $carrier->name)
                : 'Fuer diesen Traeger war keine eigene E-Mail-Konfiguration gespeichert.',
        );

        return $this->redirectToRoute('app_carrier_mail_settings_index', ['carrierId' => $carrier->id->toString()]);
    }

    #[Route('/carriers/{carrierId}/mail-settings/cron/reveal', name: 'app_carrier_mail_settings_cron_reveal', methods: ['POST'])]
    public function carrierRevealCustomCronSecret(string $carrierId, Request $request): JsonResponse
    {
        [$actor, $carrier] = $this->requireCarrierMailAccess($carrierId);
        $csrfTokenId = 'mail_settings_cron_reveal_carrier_'.$carrier->id->toString();
        $config = $this->repository->findByCarrierId($carrier->id);

        return $this->handleRevealCustomCronSecret($request, $actor, $config, $csrfTokenId);
    }

    // -------------------------------------------------------------------------
    // Tier 1: Facility Mail Settings (/facilities/{facilityId}/mail-settings)
    // -------------------------------------------------------------------------

    #[Route('/facilities/{facilityId}/mail-settings', name: 'app_facility_mail_settings_index', methods: ['GET'])]
    public function facilityIndex(string $facilityId): Response
    {
        [$actor, $facility, $carrier] = $this->requireFacilityMailAccess($facilityId);
        $config = $this->repository->findByFacilityId($facility->id);
        $effectiveStatus = $this->outboundMailer->resolveEffectiveStatus($facility->id, $facility->carrierId);

        return $this->renderSettingsPage(
            actor: $actor,
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facility->id->toString(),
            pageTitle: sprintf('E-Mail-Ausgang: %s', $facility->name),
            pageSubtitle: 'Optionaler eigener E-Mail-Ausgang nur fuer diese Einrichtung. Ohne eigene aktive Konfiguration gilt automatisch der Traeger-Ausgang oder (sofern erlaubt) der globale System-Fallback.',
            scopeDisplayLabel: sprintf('Einrichtung %s', $facility->name),
            config: $config,
            effectiveStatus: $effectiveStatus,
            saveRoute: $this->generateUrl('app_facility_mail_settings_save', ['facilityId' => $facility->id->toString()]),
            testRoute: $this->generateUrl('app_facility_mail_settings_test', ['facilityId' => $facility->id->toString()]),
            resetRoute: $this->generateUrl('app_facility_mail_settings_reset', ['facilityId' => $facility->id->toString()]),
            fallbackToggleRoute: null,
            tenantFallbackToggleRoute: ($facility->carrierId === null && $actor->isSystemAdmin())
                ? $this->generateUrl('app_facility_mail_settings_toggle_fallback', ['facilityId' => $facility->id->toString()])
                : null,
            tenantFallbackCsrfTokenId: 'mail_settings_toggle_facility_fallback_'.$facility->id->toString(),
            tenantFallbackAllowed: $facility->carrierId !== null
                ? ($carrier !== null && $carrier->allowSystemMailFallback)
                : $facility->allowSystemMailFallback,
            backUrl: $this->generateUrl('app_facility_settings', ['id' => $facility->id->toString()]),
            backLabel: 'Zurueck zu Einrichtungseinstellungen',
            carrier: $carrier,
            facility: $facility,
        );
    }

    #[Route('/facilities/{facilityId}/mail-settings', name: 'app_facility_mail_settings_save', methods: ['POST'])]
    public function facilitySave(string $facilityId, Request $request): RedirectResponse
    {
        [$actor, $facility] = $this->requireFacilityMailAccess($facilityId);
        $this->assertValidCsrf($request, 'mail_settings_save_facility_'.$facility->id->toString());

        $validation = $this->mailConfigService->saveConfiguration(
            $this->buildSaveCommand($request, $actor, MailScopeType::Facility, $facility->id->toString()),
        );

        if (!$validation->isValid()) {
            foreach ($validation->errors as $error) {
                $this->addFlash('error', $error);
            }

            return $this->redirectToRoute('app_facility_mail_settings_index', ['facilityId' => $facility->id->toString()]);
        }

        $this->addFlash('success', sprintf('Eigener E-Mail-Ausgang fuer "%s" wurde gespeichert.', $facility->name));

        return $this->redirectToRoute('app_facility_mail_settings_index', ['facilityId' => $facility->id->toString()]);
    }

    #[Route('/facilities/{facilityId}/mail-settings/fallback-toggle', name: 'app_facility_mail_settings_toggle_fallback', methods: ['POST'])]
    public function facilityToggleFallback(string $facilityId, Request $request): RedirectResponse
    {
        [$actor, $facility] = $this->requireFacilityMailAccess($facilityId);
        if (!$actor->isSystemAdmin()) {
            throw $this->createAccessDeniedException('Nur Admins oder Superadmins duerfen den System-E-Mail-Fallback fuer eigenstaendige Einrichtungen freigeben.');
        }

        if ($facility->carrierId !== null) {
            throw $this->createAccessDeniedException('Fuer Einrichtungen mit Traeger wird der System-E-Mail-Fallback ueber den jeweiligen Traeger gesteuert.');
        }

        $this->assertValidCsrf($request, 'mail_settings_toggle_facility_fallback_'.$facility->id->toString());

        $allowed = $request->request->getBoolean('allow_system_mail_fallback', false);
        $this->tenantFallbackUpdater->updateStandaloneFacilitySystemMailFallback($facility->id, $allowed);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'mail.tenant_fallback_toggled',
            targetType: 'facility',
            targetId: $facility->id->toString(),
            metadata: [
                'facility_name' => $facility->name,
                'allow_system_mail_fallback' => $allowed,
            ],
        );

        $this->addFlash(
            'success',
            $allowed
                ? sprintf('System-E-Mail als Fallback fuer die eigenstaendige Einrichtung "%s" wurde freigegeben.', $facility->name)
                : sprintf('System-E-Mail als Fallback fuer die eigenstaendige Einrichtung "%s" wurde deaktiviert.', $facility->name),
        );

        return $this->redirectToRoute('app_facility_mail_settings_index', ['facilityId' => $facility->id->toString()]);
    }

    #[Route('/facilities/{facilityId}/mail-settings/test', name: 'app_facility_mail_settings_test', methods: ['POST'])]
    public function facilityTest(string $facilityId, Request $request): RedirectResponse
    {
        [$actor, $facility] = $this->requireFacilityMailAccess($facilityId);
        $this->assertValidCsrf($request, 'mail_settings_test_facility_'.$facility->id->toString());

        $recipient = trim((string) $request->request->get('test_recipient_email', ''));
        $result = $this->mailConfigService->sendTestMail(
            actor: $actor,
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facility->id->toString(),
            recipientEmail: $recipient,
            scopeDisplayLabel: sprintf('Einrichtung %s', $facility->name),
        );

        $this->addTestResultFlash($result->success, $recipient, $result->errorMessage);

        return $this->redirectToRoute('app_facility_mail_settings_index', ['facilityId' => $facility->id->toString()]);
    }

    #[Route('/facilities/{facilityId}/mail-settings/reset', name: 'app_facility_mail_settings_reset', methods: ['POST'])]
    public function facilityReset(string $facilityId, Request $request): RedirectResponse
    {
        [$actor, $facility] = $this->requireFacilityMailAccess($facilityId);
        $this->assertValidCsrf($request, 'mail_settings_reset_facility_'.$facility->id->toString());

        $deleted = $this->mailConfigService->resetConfiguration($actor, MailScopeType::Facility, $facility->id->toString());
        $this->addFlash(
            'success',
            $deleted
                ? sprintf('Einrichtungs-Ausgang fuer "%s" wurde zurueckgesetzt. Es gilt nun wieder der Traeger-/System-Standard.', $facility->name)
                : 'Fuer diese Einrichtung war keine eigene E-Mail-Konfiguration gespeichert.',
        );

        return $this->redirectToRoute('app_facility_mail_settings_index', ['facilityId' => $facility->id->toString()]);
    }

    #[Route('/facilities/{facilityId}/mail-settings/cron/reveal', name: 'app_facility_mail_settings_cron_reveal', methods: ['POST'])]
    public function facilityRevealCustomCronSecret(string $facilityId, Request $request): JsonResponse
    {
        [$actor, $facility] = $this->requireFacilityMailAccess($facilityId);
        $csrfTokenId = 'mail_settings_cron_reveal_facility_'.$facility->id->toString();
        $config = $this->repository->findByFacilityId($facility->id);

        return $this->handleRevealCustomCronSecret($request, $actor, $config, $csrfTokenId);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function requireSuperAdmin(): AuthenticatedActorInterface
    {
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');
        $actor = $this->actorProvider->requireCurrentActor();
        if (!$actor->isSuperAdmin()) {
            throw $this->createAccessDeniedException('Nur Superadmins duerfen den globalen E-Mail-Fallback verwalten.');
        }

        return $actor;
    }

    /**
     * @return array{0: AuthenticatedActorInterface, 1: CarrierSummary}
     */
    private function requireCarrierMailAccess(string $carrierIdRaw): array
    {
        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $carrierId = CarrierId::fromString($carrierIdRaw);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Traeger nicht gefunden.', previous: $e);
        }

        if (!$actor->isSystemAdmin()) {
            $isOwnCarrier = $actor->highestRole() === UserRole::Carrier
                && $actor->carrierId() !== null
                && $actor->carrierId()->equals($carrierId)
                && $actor->hasEffectivePermission(Permission::FacilityManageMailSettings);

            if (!$isOwnCarrier) {
                throw $this->createAccessDeniedException('Kein Zugriff auf die E-Mail-Einstellungen dieses Traegers.');
            }
        }

        $carrier = $this->carrierDirectory->findById($carrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Traeger nicht gefunden.');
        }

        return [$actor, $carrier];
    }

    /**
     * @return array{0: AuthenticatedActorInterface, 1: FacilitySummary, 2: ?CarrierSummary}
     */
    private function requireFacilityMailAccess(string $facilityIdRaw): array
    {
        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $facilityId = FacilityId::fromString($facilityIdRaw);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Einrichtung nicht gefunden.', previous: $e);
        }

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung nicht gefunden.');
        }

        $this->denyAccessUnlessGranted(
            Permission::FacilityManageMailSettings->value,
            FacilityAccessSubject::fromSummary($facility),
        );

        $carrier = $facility->carrierId !== null
            ? $this->carrierDirectory->findById($facility->carrierId)
            : null;

        return [$actor, $facility, $carrier];
    }

    private function assertValidCsrf(Request $request, string $tokenId): void
    {
        $token = (string) $request->request->get('_token', '');
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw $this->createAccessDeniedException('Ungueltiges CSRF-Token.');
        }
    }

    private function buildSaveCommand(
        Request $request,
        AuthenticatedActorInterface $actor,
        MailScopeType $scopeType,
        ?string $scopeTargetId,
    ): SaveMailConfigurationCommand {
        $driverRaw = trim((string) $request->request->get('driver', MailDriverType::Smtp->value));
        $driver = MailDriverType::tryFrom($driverRaw) ?? MailDriverType::Smtp;

        $portRaw = trim((string) $request->request->get('smtp_port', ''));
        $smtpPort = $portRaw !== '' && is_numeric($portRaw) ? (int) $portRaw : null;

        $settings = new MailTransportSettings(
            smtpHost: $this->nullableTrimmed($request, 'smtp_host'),
            smtpPort: $smtpPort,
            smtpEncryption: strtolower(trim((string) $request->request->get('smtp_encryption', MailTransportSettings::ENCRYPTION_TLS))),
            smtpUsername: $this->nullableTrimmed($request, 'smtp_username'),
            oauthTokenUrl: $this->nullableTrimmed($request, 'oauth_token_url'),
            oauthTenantId: $this->nullableTrimmed($request, 'oauth_tenant_id'),
            oauthClientId: $this->nullableTrimmed($request, 'oauth_client_id'),
            oauthScope: $this->nullableTrimmed($request, 'oauth_scope'),
            graphSenderUser: $this->nullableTrimmed($request, 'graph_sender_user'),
        );

        $triggers = new MailTriggerSettings(
            notifications: $request->request->getBoolean('trigger_notifications', false),
            requestDecisions: $request->request->getBoolean('trigger_request_decisions', false),
            ownScheduleChanges: $request->request->getBoolean('trigger_own_schedule_changes', false),
            schedulePublish: $request->request->getBoolean('trigger_schedule_publish', false),
            passwordReset: $request->request->getBoolean('trigger_password_reset', false),
        );

        $rateLimitPerRun = $this->intField(
            $request,
            'rate_limit_per_run',
            MailConfigurationEntity::DEFAULT_RATE_LIMIT_PER_RUN,
        );
        $rateLimitPerHour = $this->intField(
            $request,
            'rate_limit_per_hour',
            MailConfigurationEntity::DEFAULT_RATE_LIMIT_PER_HOUR,
        );
        $rateLimitPerDay = $this->intField(
            $request,
            'rate_limit_per_day',
            MailConfigurationEntity::DEFAULT_RATE_LIMIT_PER_DAY,
        );

        return new SaveMailConfigurationCommand(
            actor: $actor,
            scopeType: $scopeType,
            scopeTargetId: $scopeTargetId,
            isActive: $request->request->getBoolean('is_active', false),
            driver: $driver,
            fromEmail: trim((string) $request->request->get('from_email', '')),
            fromName: trim((string) $request->request->get('from_name', '')),
            replyToEmail: $this->nullableTrimmed($request, 'reply_to_email'),
            settings: $settings,
            triggers: $triggers,
            newSmtpPassword: $this->rawSecret($request, 'smtp_password'),
            clearSmtpPassword: $request->request->getBoolean('clear_smtp_password', false),
            newOauthClientSecret: $this->rawSecret($request, 'oauth_client_secret'),
            clearOauthClientSecret: $request->request->getBoolean('clear_oauth_client_secret', false),
            newOauthRefreshToken: $this->rawSecret($request, 'oauth_refresh_token'),
            clearOauthRefreshToken: $request->request->getBoolean('clear_oauth_refresh_token', false),
            newApiKey: $this->rawSecret($request, 'api_key'),
            clearApiKey: $request->request->getBoolean('clear_api_key', false),
            rateLimitPerRun: $rateLimitPerRun,
            rateLimitPerHour: $rateLimitPerHour,
            rateLimitPerDay: $rateLimitPerDay,
            customCronEnabled: $scopeType !== MailScopeType::GlobalFallback && $request->request->getBoolean('custom_cron_enabled', false),
            newCustomCronSecret: $scopeType !== MailScopeType::GlobalFallback ? $this->rawSecret($request, 'custom_cron_secret') : null,
            clearCustomCronSecret: $scopeType !== MailScopeType::GlobalFallback && $request->request->getBoolean('clear_custom_cron_secret', false),
        );
    }

    private function intField(Request $request, string $field, int $default): int
    {
        $raw = trim((string) $request->request->get($field, ''));
        if ($raw === '' || preg_match('/^-?\d+$/', $raw) !== 1) {
            return $default;
        }

        return (int) $raw;
    }

    private function handleRevealCustomCronSecret(
        Request $request,
        AuthenticatedActorInterface $actor,
        ?MailConfigurationEntity $config,
        string $csrfTokenId,
    ): JsonResponse {
        $headerToken = (string) $request->headers->get('X-CSRF-Token', '');
        $formToken = (string) $request->request->get('_token', '');
        $submittedCsrf = $headerToken !== '' ? $headerToken : $formToken;
        if ($submittedCsrf === '' || !$this->csrfTokenManager->isTokenValid(new CsrfToken($csrfTokenId, $submittedCsrf))) {
            return $this->jsonNoStore(['ok' => false, 'error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_FORBIDDEN);
        }

        if ($config === null || !$config->hasCustomCronSecret()) {
            return $this->jsonNoStore([
                'ok' => false,
                'error' => 'Fuer diese Ebene ist aktuell kein eigenes Cron-Geheimnis gespeichert.',
            ], Response::HTTP_BAD_REQUEST);
        }

        $payload = $this->extractStepUpPayload($request);
        if ($payload === null) {
            return $this->jsonNoStore(['ok' => false, 'error' => 'Ungueltiger JSON-Request.'], Response::HTTP_BAD_REQUEST);
        }

        $verification = $this->stepUpVerifier->verify(
            actor: $actor,
            actionKey: StepUpVerificationInterface::ACTION_MAIL_CRON_REVEAL,
            currentPassword: $payload['current_password'],
            totpCode: $payload['totp_code'],
            passkeyProofToken: $payload['step_up_passkey_token'],
        );

        if (!$verification->verified) {
            return $this->jsonNoStore([
                'ok' => false,
                'error' => $verification->errorMessage ?? 'Step-Up-Bestaetigung fehlgeschlagen.',
            ], Response::HTTP_FORBIDDEN);
        }

        try {
            $secret = $this->mailConfigService->revealCustomCronSecret(
                actor: $actor,
                entity: $config,
                stepUpMethod: $verification->method ?? 'password',
            );
        } catch (\Throwable) {
            return $this->jsonNoStore([
                'ok' => false,
                'error' => 'Das gespeicherte Cron-Geheimnis konnte nicht entschluesselt werden.',
            ], Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $cronUrl = $this->buildCronEndpointUrl($config->getId());

        return $this->jsonNoStore([
            'ok' => true,
            'cronUrl' => $cronUrl,
            'secret' => $secret,
            'headerName' => 'X-Mail-Cron-Token',
            'headerLine' => 'X-Mail-Cron-Token: '.$secret,
            'method' => 'POST',
            'intervalSeconds' => 60,
            'timeoutSeconds' => 30,
            'providerPreset' => [
                'name' => 'cron-job.org',
                'title' => 'Standardeinstellung fuer cron-job.org',
                'steps' => [
                    'Methode (Request method): POST',
                    'URL: '.$cronUrl,
                    'Ausfuehrungsplan: Jede Minute (alle 60 Sekunden)',
                    'Erweitert -> Header: Name "X-Mail-Cron-Token", Wert = Cron-Geheimnis',
                    'Erweitert -> Timeout: 30 Sekunden',
                ],
            ],
        ], Response::HTTP_OK);
    }

    /**
     * @return array{current_password: string, totp_code: string, step_up_passkey_token: string}|null
     */
    private function extractStepUpPayload(Request $request): ?array
    {
        $contentType = strtolower((string) $request->headers->get('Content-Type', ''));
        $rawBody = trim($request->getContent());

        if ($rawBody !== '' && str_contains($contentType, 'application/json')) {
            try {
                $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return null;
            }

            if (!is_array($decoded)) {
                return null;
            }

            $password = $decoded['current_password'] ?? '';
            $totpCode = $decoded['totp_code'] ?? '';
            $passkeyToken = $decoded['step_up_passkey_token'] ?? '';

            return [
                'current_password' => is_string($password) ? $password : '',
                'totp_code' => is_string($totpCode) ? $totpCode : '',
                'step_up_passkey_token' => is_string($passkeyToken) ? $passkeyToken : '',
            ];
        }

        return [
            'current_password' => $request->request->getString('current_password'),
            'totp_code' => $request->request->getString('totp_code'),
            'step_up_passkey_token' => $request->request->getString('step_up_passkey_token'),
        ];
    }

    private function buildCronEndpointUrl(string $configId): string
    {
        $relativePath = $this->generateUrl('app_cron_mail_outbox_config', ['configId' => $configId]);
        $envBaseUrl = $_ENV['APP_BASE_URL'] ?? $_SERVER['APP_BASE_URL'] ?? null;
        if (is_string($envBaseUrl)) {
            $trimmed = rtrim(trim($envBaseUrl), '/');
            if (str_starts_with($trimmed, 'https://') || str_starts_with($trimmed, 'http://')) {
                return $trimmed.$relativePath;
            }
        }

        return $this->generateUrl(
            'app_cron_mail_outbox_config',
            ['configId' => $configId],
            UrlGeneratorInterface::ABSOLUTE_URL,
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
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }

    private function nullableTrimmed(Request $request, string $field): ?string
    {
        $value = trim((string) $request->request->get($field, ''));

        return $value !== '' ? $value : null;
    }

    private function rawSecret(Request $request, string $field): ?string
    {
        $value = (string) $request->request->get($field, '');

        return $value !== '' ? $value : null;
    }

    private function addTestResultFlash(bool $success, string $recipient, ?string $errorMessage): void
    {
        if ($success) {
            $this->addFlash('success', sprintf('Test-E-Mail wurde erfolgreich an %s uebermittelt.', $recipient));

            return;
        }

        $this->addFlash(
            'error',
            sprintf('Test-E-Mail fehlgeschlagen: %s', $errorMessage ?? 'Unbekannter Fehler.'),
        );
    }

    private function renderSettingsPage(
        AuthenticatedActorInterface $actor,
        MailScopeType $scopeType,
        ?string $scopeTargetId,
        string $pageTitle,
        string $pageSubtitle,
        string $scopeDisplayLabel,
        ?MailConfigurationEntity $config,
        EffectiveMailConfigStatus $effectiveStatus,
        string $saveRoute,
        string $testRoute,
        string $resetRoute,
        ?string $fallbackToggleRoute,
        ?string $tenantFallbackToggleRoute,
        ?string $tenantFallbackCsrfTokenId,
        bool $tenantFallbackAllowed,
        string $backUrl,
        string $backLabel,
        ?CarrierSummary $carrier,
        ?FacilitySummary $facility,
    ): Response {
        $csrfSuffix = match ($scopeType) {
            MailScopeType::GlobalFallback => 'global',
            MailScopeType::Carrier => 'carrier_'.$scopeTargetId,
            MailScopeType::Facility => 'facility_'.$scopeTargetId,
        };

        $transportSettings = $config?->getTransportSettings() ?? new MailTransportSettings(smtpPort: 587);
        $triggerSettings = $config?->getTriggerSettings() ?? MailTriggerSettings::allDisabled();
        $secretPresence = $this->mailConfigService->getStoredSecretPresence($config);
        $hasSavedConfig = $config !== null && trim($config->getFromEmail()) !== '';
        $outboxStatus = $this->mailConfigService->getOutboxStatusForConfig($config);
        $hasCustomCronSecret = $config !== null && $config->hasCustomCronSecret();
        $stepUpContext = $this->stepUpVerifier->getActorContext($actor);

        $cronRevealRoute = match ($scopeType) {
            MailScopeType::Carrier => $carrier !== null
                ? $this->generateUrl('app_carrier_mail_settings_cron_reveal', ['carrierId' => $carrier->id->toString()])
                : null,
            MailScopeType::Facility => $facility !== null
                ? $this->generateUrl('app_facility_mail_settings_cron_reveal', ['facilityId' => $facility->id->toString()])
                : null,
            MailScopeType::GlobalFallback => null,
        };
        $cronRevealCsrfTokenId = 'mail_settings_cron_reveal_'.$csrfSuffix;

        return $this->render('notifications/mail_settings.html.twig', [
            'pageTitle' => $pageTitle,
            'pageSubtitle' => $pageSubtitle,
            'scopeType' => $scopeType,
            'scopeDisplayLabel' => $scopeDisplayLabel,
            'config' => $config,
            'hasSavedConfig' => $hasSavedConfig,
            'transportSettings' => $transportSettings,
            'triggerSettings' => $triggerSettings,
            'secretPresence' => $secretPresence,
            'effectiveStatus' => $effectiveStatus,
            'outboxStatus' => $outboxStatus,
            'hasCustomCronSecret' => $hasCustomCronSecret,
            'cronRevealRoute' => $cronRevealRoute,
            'cronRevealCsrfToken' => $cronRevealRoute !== null
                ? $this->csrfTokenManager->getToken($cronRevealCsrfTokenId)->getValue()
                : null,
            'cronRevealActionKey' => StepUpVerificationInterface::ACTION_MAIL_CRON_REVEAL,
            'actorHasTotp' => $stepUpContext->hasTotp,
            'actorTotpDigits' => $stepUpContext->totpDigits,
            'actorHasPasskeys' => $stepUpContext->hasPasskeys,
            'stepUpPasskeyCsrfToken' => $this->csrfTokenManager->getToken(self::STEP_UP_PASSKEY_CSRF_TOKEN_ID)->getValue(),
            'drivers' => MailDriverType::cases(),
            'triggers' => MailTriggerType::cases(),
            'saveRoute' => $saveRoute,
            'testRoute' => $testRoute,
            'resetRoute' => $resetRoute,
            'fallbackToggleRoute' => $fallbackToggleRoute,
            'tenantFallbackToggleRoute' => $tenantFallbackToggleRoute,
            'tenantFallbackCsrfTokenId' => $tenantFallbackCsrfTokenId,
            'tenantFallbackAllowed' => $tenantFallbackAllowed,
            'isSystemAdmin' => $actor->isSystemAdmin(),
            'saveCsrfTokenId' => 'mail_settings_save_'.$csrfSuffix,
            'testCsrfTokenId' => 'mail_settings_test_'.$csrfSuffix,
            'resetCsrfTokenId' => 'mail_settings_reset_'.$csrfSuffix,
            'backUrl' => $backUrl,
            'backLabel' => $backLabel,
            'carrier' => $carrier,
            'facility' => $facility,
            'defaultTestRecipient' => $actor->getEmail(),
        ]);
    }
}
