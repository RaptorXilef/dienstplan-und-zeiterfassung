<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Http;

use App\Contracts\Facility\OrganizationTerminology;
use App\Contracts\Facility\TerminologyCatalogInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Security\UserRole;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\ManageCarriers\AssignFacilityCarrierCommand;
use App\Facility\Application\ManageCarriers\AssignFacilityCarrierHandler;
use App\Facility\Application\ManageCarriers\CarrierNotFoundException;
use App\Facility\Application\ManageCarriers\CreateCarrierCommand;
use App\Facility\Application\ManageCarriers\CreateCarrierHandler;
use App\Facility\Application\ManageCarriers\RenameCarrierCommand;
use App\Facility\Application\ManageCarriers\RenameCarrierHandler;
use App\Facility\Application\ManageExportPassword\UpdateCarrierExportPasswordHandler;
use App\Facility\Application\ManageTerminology\UpdateCarrierTerminologyHandler;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use App\SharedKernel\Domain\Security\ExportPasswordPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class CarrierController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly CarrierRepositoryInterface $carrierRepository,
        private readonly FacilityRepositoryInterface $facilityRepository,
        private readonly CreateCarrierHandler $createCarrierHandler,
        private readonly RenameCarrierHandler $renameCarrierHandler,
        private readonly AssignFacilityCarrierHandler $assignFacilityCarrierHandler,
        private readonly UpdateCarrierExportPasswordHandler $updateCarrierExportPasswordHandler,
        private readonly UpdateCarrierTerminologyHandler $updateCarrierTerminologyHandler,
        private readonly TerminologyCatalogInterface $terminologyCatalog,
        private readonly SecurityAuditRecorderInterface $auditRecorder,
    ) {
    }

    #[Route('/carriers', name: 'app_carrier_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);

        $carriers = $this->carrierRepository->findAllOrdered();
        $facilities = $this->facilityRepository->findAllOrdered();

        $facilitiesByCarrierId = [];
        foreach ($facilities as $facility) {
            $carrierId = $facility->getCarrierIdString();
            if ($carrierId !== null) {
                $facilitiesByCarrierId[$carrierId][] = $facility;
            }
        }

        return $this->render('facility/carriers.html.twig', [
            'carriers' => $carriers,
            'facilities' => $facilities,
            'facilitiesByCarrierId' => $facilitiesByCarrierId,
            'schedulePublishEmailScopes' => SchedulePublishEmailScope::cases(),
            'terminologyPresets' => $this->terminologyCatalog->listPresets(),
            'terminologyTermsByLevel' => $this->terminologyCatalog->listTermsByLevel(),
            'defaultTerminology' => OrganizationTerminology::default(),
        ]);
    }

    #[Route('/carriers/create', name: 'app_carrier_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);
        $this->assertValidCsrfToken('carrier_create', $request->request->getString('_token'));

        try {
            $rawShortCode = trim($request->request->getString('short_code'));
            $rawSuffix = trim($request->request->getString('login_domain_suffix'));
            $kioskRetentionUnlimited = $request->request->getBoolean('kiosk_pin_retention_unlimited', false);
            $kioskPinRetentionDays = $kioskRetentionUnlimited
                ? null
                : ($request->request->has('kiosk_pin_retention_days')
                    ? $request->request->getInt('kiosk_pin_retention_days', 30)
                    : 30);

            $cutoffDate = $this->parseCarrierCutoffDate($request);
            $schedulePublishEmailScope = $this->parseCarrierSchedulePublishEmailScope($request);
            $allowFacilityEmailScopeOverride = (
                $request->request->has('allow_facility_schedule_email_scope_override_present')
                || $request->request->has('allow_facility_schedule_email_scope_override')
            )
                ? $request->request->getBoolean('allow_facility_schedule_email_scope_override', false)
                : true;
            $defaultMaxKarenzDays = $request->request->has('default_max_karenz_days_per_year')
                ? $request->request->getInt('default_max_karenz_days_per_year', 3)
                : 3;
            $hasOptionalAbsencesInput = $request->request->has('default_optional_absences_present')
                || $request->request->has('default_azv_enabled')
                || $request->request->has('default_rt_enabled')
                || $request->request->has('default_bu_enabled');
            $defaultAzvEnabled = $hasOptionalAbsencesInput
                ? $request->request->getBoolean('default_azv_enabled', false)
                : true;
            $defaultRtEnabled = $hasOptionalAbsencesInput
                ? $request->request->getBoolean('default_rt_enabled', false)
                : true;
            $defaultBuEnabled = $hasOptionalAbsencesInput
                ? $request->request->getBoolean('default_bu_enabled', false)
                : true;
            $allowSystemMailFallback = $request->request->getBoolean('allow_system_mail_fallback', false);

            $createdCarrier = $this->createCarrierHandler->handle(new CreateCarrierCommand(
                name: $request->request->getString('name'),
                shortCode: $rawShortCode !== '' ? $rawShortCode : null,
                loginDomainSuffix: $rawSuffix !== '' ? $rawSuffix : null,
                kioskPinRetentionDays: $kioskPinRetentionDays,
                annualSummaryCutoffDate: $cutoffDate,
                schedulePublishEmailScope: $schedulePublishEmailScope,
                allowFacilityScheduleEmailScopeOverride: $allowFacilityEmailScopeOverride,
                defaultMaxKarenzDaysPerYear: $defaultMaxKarenzDays,
                defaultAzvEnabled: $defaultAzvEnabled,
                defaultRtEnabled: $defaultRtEnabled,
                defaultBuEnabled: $defaultBuEnabled,
                allowSystemMailFallback: $allowSystemMailFallback,
                termOrgSingular: $request->request->has('term_org_singular') ? $request->request->getString('term_org_singular') : null,
                termOrgPlural: $request->request->has('term_org_plural') ? $request->request->getString('term_org_plural') : null,
                termRegionSingular: $request->request->has('term_region_singular') ? $request->request->getString('term_region_singular') : null,
                termRegionPlural: $request->request->has('term_region_plural') ? $request->request->getString('term_region_plural') : null,
                termUnitSingular: $request->request->has('term_unit_singular') ? $request->request->getString('term_unit_singular') : null,
                termUnitPlural: $request->request->has('term_unit_plural') ? $request->request->getString('term_unit_plural') : null,
            ));

            if ($allowSystemMailFallback) {
                $this->auditRecorder->recordAuditEvent(
                    actor: $this->actorProvider->requireCurrentActor(),
                    action: 'mail.tenant_fallback_toggled',
                    targetType: 'carrier',
                    targetId: $createdCarrier->getIdString(),
                    metadata: [
                        'carrier_name' => $createdCarrier->getName(),
                        'allow_system_mail_fallback' => true,
                    ],
                );
            }

            if (!$createdCarrier->getTerminology()->isDefault()) {
                $this->auditRecorder->recordAuditEvent(
                    actor: $this->actorProvider->requireCurrentActor(),
                    action: 'carrier.terminology_updated',
                    targetType: 'carrier',
                    targetId: $createdCarrier->getIdString(),
                    metadata: [
                        'carrier_name' => $createdCarrier->getName(),
                        'previous' => OrganizationTerminology::default()->summaryLabel(),
                        'current' => $createdCarrier->getTerminology()->summaryLabel(),
                        'is_default' => false,
                    ],
                );
            }

            $this->addFlash('success', 'Traeger wurde angelegt.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_carrier_index');
    }

    #[Route('/carriers/{id}/rename', name: 'app_carrier_rename', methods: ['POST'])]
    public function rename(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);
        $carrierId = $this->parseCarrierId($id);
        $this->assertValidCsrfToken('carrier_rename_'.$carrierId->toString(), $request->request->getString('_token'));

        try {
            $updateLoginDomain = $request->request->has('short_code') || $request->request->has('login_domain_suffix');
            $rawShortCode = trim($request->request->getString('short_code'));
            $rawSuffix = trim($request->request->getString('login_domain_suffix'));
            $updateKioskPinRetention = $request->request->has('kiosk_pin_retention_present')
                || $request->request->has('kiosk_pin_retention_days')
                || $request->request->has('kiosk_pin_retention_unlimited');
            $kioskRetentionUnlimited = $request->request->getBoolean('kiosk_pin_retention_unlimited', false);
            $kioskPinRetentionDays = $kioskRetentionUnlimited
                ? null
                : $request->request->getInt('kiosk_pin_retention_days', 30);

            $updateAnnualSummaryCutoff = $request->request->has('annual_summary_cutoff_present')
                || $request->request->has('annual_summary_cutoff_month')
                || $request->request->has('annual_summary_cutoff_day');
            $cutoffDate = $updateAnnualSummaryCutoff ? $this->parseCarrierCutoffDate($request) : null;

            $updateSchedulePublishEmailPolicy = $request->request->has('schedule_publish_email_policy_present')
                || $request->request->has('schedule_publish_email_scope')
                || $request->request->has('allow_facility_schedule_email_scope_override');
            $schedulePublishEmailScope = $updateSchedulePublishEmailPolicy
                ? $this->parseCarrierSchedulePublishEmailScope($request)
                : null;
            $allowFacilityEmailScopeOverride = $request->request->getBoolean('allow_facility_schedule_email_scope_override', false);
            $updateDefaultMaxKarenzDays = $request->request->has('default_max_karenz_days_present')
                || $request->request->has('default_max_karenz_days_per_year');
            $defaultMaxKarenzDays = $request->request->getInt('default_max_karenz_days_per_year', 3);
            $updateDefaultOptionalAbsences = $request->request->has('default_optional_absences_present')
                || $request->request->has('default_azv_enabled')
                || $request->request->has('default_rt_enabled')
                || $request->request->has('default_bu_enabled');
            $defaultAzvEnabled = $request->request->getBoolean('default_azv_enabled', false);
            $defaultRtEnabled = $request->request->getBoolean('default_rt_enabled', false);
            $defaultBuEnabled = $request->request->getBoolean('default_bu_enabled', false);
            $updateAllowSystemMailFallback = $request->request->has('allow_system_mail_fallback_present')
                || $request->request->has('allow_system_mail_fallback');
            $allowSystemMailFallback = $request->request->getBoolean('allow_system_mail_fallback', false);

            $updateTerminology = $request->request->has('terminology_present')
                || $request->request->has('term_org_singular')
                || $request->request->has('term_org_plural')
                || $request->request->has('term_region_singular')
                || $request->request->has('term_region_plural')
                || $request->request->has('term_unit_singular')
                || $request->request->has('term_unit_plural');

            $existingCarrier = ($updateAllowSystemMailFallback || $updateTerminology)
                ? $this->carrierRepository->findById($carrierId)
                : null;
            $previousFallbackAllowed = $updateAllowSystemMailFallback
                ? ($existingCarrier?->isSystemMailFallbackAllowed() ?? false)
                : null;
            $previousTerminology = $updateTerminology
                ? ($existingCarrier?->getTerminology() ?? OrganizationTerminology::default())
                : null;

            $updatedCarrier = $this->renameCarrierHandler->handle(new RenameCarrierCommand(
                carrierId: $carrierId,
                name: $request->request->getString('name'),
                updateLoginDomain: $updateLoginDomain,
                shortCode: $rawShortCode !== '' ? $rawShortCode : null,
                loginDomainSuffix: $rawSuffix !== '' ? $rawSuffix : null,
                updateKioskPinRetention: $updateKioskPinRetention,
                kioskPinRetentionDays: $kioskPinRetentionDays,
                updateAnnualSummaryCutoff: $updateAnnualSummaryCutoff,
                annualSummaryCutoffDate: $cutoffDate,
                updateSchedulePublishEmailPolicy: $updateSchedulePublishEmailPolicy,
                schedulePublishEmailScope: $schedulePublishEmailScope,
                allowFacilityScheduleEmailScopeOverride: $allowFacilityEmailScopeOverride,
                updateDefaultMaxKarenzDays: $updateDefaultMaxKarenzDays,
                defaultMaxKarenzDaysPerYear: $defaultMaxKarenzDays,
                updateDefaultOptionalAbsences: $updateDefaultOptionalAbsences,
                defaultAzvEnabled: $defaultAzvEnabled,
                defaultRtEnabled: $defaultRtEnabled,
                defaultBuEnabled: $defaultBuEnabled,
                updateAllowSystemMailFallback: $updateAllowSystemMailFallback,
                allowSystemMailFallback: $allowSystemMailFallback,
                updateTerminology: $updateTerminology,
                termOrgSingular: $request->request->has('term_org_singular') ? $request->request->getString('term_org_singular') : null,
                termOrgPlural: $request->request->has('term_org_plural') ? $request->request->getString('term_org_plural') : null,
                termRegionSingular: $request->request->has('term_region_singular') ? $request->request->getString('term_region_singular') : null,
                termRegionPlural: $request->request->has('term_region_plural') ? $request->request->getString('term_region_plural') : null,
                termUnitSingular: $request->request->has('term_unit_singular') ? $request->request->getString('term_unit_singular') : null,
                termUnitPlural: $request->request->has('term_unit_plural') ? $request->request->getString('term_unit_plural') : null,
            ));

            if ($updateAllowSystemMailFallback && $previousFallbackAllowed !== $updatedCarrier->isSystemMailFallbackAllowed()) {
                $this->auditRecorder->recordAuditEvent(
                    actor: $this->actorProvider->requireCurrentActor(),
                    action: 'mail.tenant_fallback_toggled',
                    targetType: 'carrier',
                    targetId: $updatedCarrier->getIdString(),
                    metadata: [
                        'carrier_name' => $updatedCarrier->getName(),
                        'allow_system_mail_fallback' => $updatedCarrier->isSystemMailFallbackAllowed(),
                    ],
                );
            }

            if ($previousTerminology !== null) {
                $currentTerminology = $updatedCarrier->getTerminology();
                if (
                    $previousTerminology->summaryLabel() !== $currentTerminology->summaryLabel()
                    || $previousTerminology->orgPlural !== $currentTerminology->orgPlural
                    || $previousTerminology->regionPlural !== $currentTerminology->regionPlural
                    || $previousTerminology->unitPlural !== $currentTerminology->unitPlural
                ) {
                    $this->auditRecorder->recordAuditEvent(
                        actor: $this->actorProvider->requireCurrentActor(),
                        action: 'carrier.terminology_updated',
                        targetType: 'carrier',
                        targetId: $updatedCarrier->getIdString(),
                        metadata: [
                            'carrier_name' => $updatedCarrier->getName(),
                            'previous' => $previousTerminology->summaryLabel(),
                            'current' => $currentTerminology->summaryLabel(),
                            'is_default' => $currentTerminology->isDefault(),
                        ],
                    );
                }
            }

            $this->addFlash('success', 'Traeger wurde aktualisiert.');
        } catch (CarrierNotFoundException $e) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_carrier_index');
    }

    #[Route('/carriers/assign-facility', name: 'app_carrier_assign_facility', methods: ['POST'])]
    public function assignFacility(Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);
        $this->assertValidCsrfToken('carrier_assign_facility', $request->request->getString('_token'));

        $facilityId = $this->parseFacilityId($request->request->getString('facility_id'));
        $rawCarrierId = trim($request->request->getString('carrier_id'));
        $carrierId = $rawCarrierId !== '' ? $this->parseCarrierId($rawCarrierId) : null;

        try {
            $this->assignFacilityCarrierHandler->handle(new AssignFacilityCarrierCommand(
                facilityId: $facilityId,
                carrierId: $carrierId,
            ));

            $this->addFlash('success', 'Traeger-Zuordnung der Einrichtung wurde aktualisiert.');
        } catch (FacilityNotFoundException|CarrierNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->redirectToRoute('app_carrier_index');
    }

    #[Route('/carriers/{id}/export-password', name: 'app_carrier_export_password_index', methods: ['GET'])]
    public function exportPasswordIndex(string $id): Response
    {
        $carrierId = $this->parseCarrierId($id);
        $this->assertCanManageCarrierExportPassword($carrierId);

        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.');
        }

        return $this->render('facility/carrier_export_password.html.twig', [
            'carrier' => $carrier,
            'minPasswordLength' => ExportPasswordPolicy::MIN_LENGTH,
            'canManageCarriers' => $this->isGranted(Permission::CarrierManage->value),
        ]);
    }

    #[Route('/carriers/{id}/export-password', name: 'app_carrier_export_password_update', methods: ['POST'])]
    public function updateExportPassword(string $id, Request $request): Response
    {
        $carrierId = $this->parseCarrierId($id);
        $this->assertCanManageCarrierExportPassword($carrierId);
        $this->assertValidCsrfToken('carrier_export_password_'.$carrierId->toString(), $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();
        $action = trim($request->request->getString('action', 'set'));
        $redirectTo = trim($request->request->getString('redirect_to', ''));

        try {
            if ($action === 'clear') {
                $this->updateCarrierExportPasswordHandler->clearPassword($carrierId, $actor);
                $this->addFlash('success', 'Traeger-Export-Passwort wurde entfernt.');
            } else {
                $this->updateCarrierExportPasswordHandler->setPassword(
                    carrierId: $carrierId,
                    rawPassword: $request->request->getString('export_password'),
                    rawConfirmation: $request->request->getString('export_password_confirm'),
                    actor: $actor,
                );
                $this->addFlash('success', 'Traeger-Export-Passwort wurde verschluesselt gespeichert.');
            }
        } catch (CarrierNotFoundException $e) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        if ($redirectTo === 'carriers' && $this->isGranted(Permission::CarrierManage->value)) {
            return $this->redirectToRoute('app_carrier_index');
        }

        return $this->redirectToRoute('app_carrier_export_password_index', ['id' => $carrierId->toString()]);
    }

    #[Route('/carriers/{id}/terminology', name: 'app_carrier_terminology_index', methods: ['GET'])]
    public function terminologyIndex(string $id): Response
    {
        $carrierId = $this->parseCarrierId($id);
        $this->assertCanManageCarrierTerminology($carrierId);

        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.');
        }

        return $this->render('facility/carrier_terminology.html.twig', [
            'carrier' => $carrier,
            'terminologyPresets' => $this->terminologyCatalog->listPresets(),
            'terminologyTermsByLevel' => $this->terminologyCatalog->listTermsByLevel(),
            'defaultTerminology' => OrganizationTerminology::default(),
            'canManageCarriers' => $this->isGranted(Permission::CarrierManage->value),
        ]);
    }

    #[Route('/carriers/{id}/terminology', name: 'app_carrier_terminology_update', methods: ['POST'])]
    public function updateTerminology(string $id, Request $request): Response
    {
        $carrierId = $this->parseCarrierId($id);
        $this->assertCanManageCarrierTerminology($carrierId);
        $this->assertValidCsrfToken('carrier_terminology_'.$carrierId->toString(), $request->request->getString('_token'));

        try {
            $this->updateCarrierTerminologyHandler->handle(
                carrierId: $carrierId,
                orgSingular: $request->request->getString('term_org_singular'),
                orgPlural: $request->request->getString('term_org_plural'),
                regionSingular: $request->request->getString('term_region_singular'),
                regionPlural: $request->request->getString('term_region_plural'),
                unitSingular: $request->request->getString('term_unit_singular'),
                unitPlural: $request->request->getString('term_unit_plural'),
                actor: $this->actorProvider->requireCurrentActor(),
            );

            $this->addFlash('success', 'Bezeichnungen wurden gespeichert.');
        } catch (CarrierNotFoundException $e) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_carrier_terminology_index', ['id' => $carrierId->toString()]);
    }

    private function assertCanManageCarrierTerminology(CarrierId $carrierId): void
    {
        if ($this->isGranted(Permission::CarrierManage->value)) {
            return;
        }

        $actor = $this->actorProvider->requireCurrentActor();
        if (
            $actor->highestRole() === UserRole::Carrier
            && $actor->carrierId()?->equals($carrierId) === true
            && $actor->hasEffectivePermission(Permission::FacilityManageSettings)
        ) {
            return;
        }

        throw new AccessDeniedHttpException('Keine Berechtigung zum Verwalten der Bezeichnungen.');
    }

    private function assertCanManageCarrierExportPassword(CarrierId $carrierId): void
    {
        if ($this->isGranted(Permission::CarrierManage->value)) {
            return;
        }

        $actor = $this->actorProvider->requireCurrentActor();
        if (
            $actor->highestRole() === UserRole::Carrier
            && $actor->carrierId()?->equals($carrierId) === true
            && $actor->hasEffectivePermission(Permission::FacilityExportData)
        ) {
            return;
        }

        throw new AccessDeniedHttpException('Keine Berechtigung zum Verwalten des Traeger-Export-Passworts.');
    }

    private function parseCarrierCutoffDate(Request $request): AnnualCutoffDate
    {
        $hasMonth = $request->request->has('annual_summary_cutoff_month');
        $hasDay = $request->request->has('annual_summary_cutoff_day');
        if (!$hasMonth && !$hasDay) {
            return AnnualCutoffDate::calendarYear();
        }

        $month = $request->request->getInt('annual_summary_cutoff_month', AnnualCutoffDate::DEFAULT_MONTH);
        $day = $request->request->getInt('annual_summary_cutoff_day', AnnualCutoffDate::DEFAULT_DAY);

        return AnnualCutoffDate::fromMonthDay($month, $day);
    }

    private function parseCarrierSchedulePublishEmailScope(Request $request): SchedulePublishEmailScope
    {
        if (!$request->request->has('schedule_publish_email_scope')) {
            return SchedulePublishEmailScope::OwnOnly;
        }

        $raw = trim($request->request->getString('schedule_publish_email_scope'));
        if ($raw === '') {
            return SchedulePublishEmailScope::OwnOnly;
        }

        $parsed = SchedulePublishEmailScope::tryFrom($raw);
        if ($parsed === null) {
            throw new \InvalidArgumentException('Ungueltiger Versandumfang fuer "Freigeben & Benachrichtigen".');
        }

        return $parsed;
    }

    private function parseCarrierId(string $id): CarrierId
    {
        try {
            return CarrierId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Traeger-ID.', previous: $e);
        }
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.', previous: $e);
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
