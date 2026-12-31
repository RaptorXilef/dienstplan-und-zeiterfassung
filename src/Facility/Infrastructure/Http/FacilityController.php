<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Http;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\FacilityTypeDirectoryInterface;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\PostLoginStartPageResolverInterface;
use App\Contracts\Security\RegionalLeadScopeManagerInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Security\SystemIdleTimeoutSettingsProviderInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Facility\Application\CreateFacility\CreateFacilityCommand;
use App\Facility\Application\CreateFacility\CreateFacilityHandler;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\LeadApproval\LeadApprovalConfigurationForbiddenException;
use App\Facility\Application\LeadApproval\UpdateFacilityLeadApprovalSettingsCommand;
use App\Facility\Application\LeadApproval\UpdateFacilityLeadApprovalSettingsHandler;
use App\Facility\Application\ListFacilities\ListFacilitiesForActorHandler;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\ManageAreas\DeleteAreaCommand;
use App\Facility\Application\ManageAreas\DeleteAreaHandler;
use App\Facility\Application\ManageAreas\RenameAreaCommand;
use App\Facility\Application\ManageAreas\RenameAreaHandler;
use App\Facility\Application\ManageAreas\ReorderAreasCommand;
use App\Facility\Application\ManageAreas\ReorderAreasHandler;
use App\Facility\Application\ManageCarriers\CarrierNotFoundException;
use App\Facility\Application\ManageCustomCatalogs\AddCustomKitaRoleCommand;
use App\Facility\Application\ManageCustomCatalogs\AddCustomKitaRoleHandler;
use App\Facility\Application\ManageCustomCatalogs\AddCustomQualificationCommand;
use App\Facility\Application\ManageCustomCatalogs\AddCustomQualificationHandler;
use App\Facility\Application\ManageCustomCatalogs\RemoveCustomKitaRoleCommand;
use App\Facility\Application\ManageCustomCatalogs\RemoveCustomKitaRoleHandler;
use App\Facility\Application\ManageCustomCatalogs\RemoveCustomQualificationCommand;
use App\Facility\Application\ManageCustomCatalogs\RemoveCustomQualificationHandler;
use App\Facility\Application\ManageExportPassword\UpdateFacilityExportPasswordHandler;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use App\SharedKernel\Domain\Security\ExportPasswordPolicy;
use App\SharedKernel\Domain\UserId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class FacilityController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly PostLoginStartPageResolverInterface $startPageResolver,
        private readonly FacilityRepositoryInterface $facilityRepository,
        private readonly CarrierRepositoryInterface $carrierRepository,
        private readonly FacilityTypeDirectoryInterface $facilityTypeDirectory,
        private readonly ListFacilitiesForActorHandler $listFacilitiesHandler,
        private readonly CreateFacilityHandler $createFacilityHandler,
        private readonly UpdateFacilitySettingsHandler $updateFacilitySettingsHandler,
        private readonly UpdateFacilityExportPasswordHandler $updateFacilityExportPasswordHandler,
        private readonly CreateAreaHandler $createAreaHandler,
        private readonly RenameAreaHandler $renameAreaHandler,
        private readonly DeleteAreaHandler $deleteAreaHandler,
        private readonly ReorderAreasHandler $reorderAreasHandler,
        private readonly AddCustomQualificationHandler $addCustomQualificationHandler,
        private readonly RemoveCustomQualificationHandler $removeCustomQualificationHandler,
        private readonly AddCustomKitaRoleHandler $addCustomKitaRoleHandler,
        private readonly RemoveCustomKitaRoleHandler $removeCustomKitaRoleHandler,
        private readonly ClockInterface $clock,
        private readonly SystemIdleTimeoutSettingsProviderInterface $idleTimeoutSettingsProvider,
        private readonly ?RegionalLeadScopeManagerInterface $regionalLeadScopeManager = null,
        private readonly ?SecurityAuditRecorderInterface $auditRecorder = null,
        private readonly ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
        private readonly ?LeadApproverManagerInterface $leadApproverManager = null,
        private readonly ?UpdateFacilityLeadApprovalSettingsHandler $updateLeadApprovalSettingsHandler = null,
    ) {
    }

    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function home(): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $target = $this->startPageResolver->resolve($actor);

        return $this->redirectToRoute($target->routeName, $target->routeParams);
    }

    #[Route('/facilities', name: 'app_facility_index', methods: ['GET'])]
    public function index(): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $facilities = $this->listFacilitiesHandler->handle($actor);

        $carrierNamesById = [];
        $carrierCutoffsById = [];
        foreach ($this->carrierRepository->findAllOrdered() as $carrier) {
            $carrierNamesById[$carrier->getIdString()] = $carrier->getName();
            $carrierCutoffsById[$carrier->getIdString()] = $carrier->getAnnualSummaryCutoffDate();
        }

        $facilityIds = array_map(
            static fn (FacilityEntity $facility): FacilityId => $facility->getId(),
            $facilities,
        );
        $leadApprovalByFacility = $this->leadApprovalPolicy?->evaluatePermissionsForFacilities($actor, $facilityIds) ?? [];

        $permissionsByFacility = [];
        foreach ($facilities as $facility) {
            $facilityIdString = $facility->getIdString();
            $leadApproval = $leadApprovalByFacility[$facilityIdString] ?? ['canApprove' => false, 'canConfigure' => false];
            $subject = FacilityAccessSubject::forFacility($facility->getId(), $facility->getCarrierId());
            $canViewSchedule = $this->isGranted(Permission::ScheduleViewPublic->value, $subject);
            $canViewScheduleReleases = $canViewSchedule
                && $this->hasAnyScheduleEditGrant($facility->getId(), $actor, $facility->getCarrierId());
            $permissionsByFacility[$facilityIdString] = [
                'viewSchedule' => $canViewSchedule,
                'viewScheduleReleases' => $canViewScheduleReleases,
                'viewAutomation' => $this->isGranted(Permission::ScheduleViewSensitive->value, $subject)
                    || $actor->hasEffectivePermission(Permission::ScheduleEdit),
                'manageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
                'exportData' => $this->isGranted(Permission::FacilityExportData->value, $subject),
                'manageUsers' => $this->isGranted(Permission::AccountManageFacilityUsers->value, $subject)
                    || $this->isGranted(Permission::AccountManageLeitung->value, $subject),
                'viewStaff' => $this->isGranted(Permission::StaffViewPlanningData->value, $subject),
                'viewTimeTracking' => $facility->isTimeTrackingEnabled() && (
                    $this->isGranted(Permission::TimeTrackingClockOwn->value, $subject)
                    || $this->isGranted(Permission::TimeTrackingViewAll->value, $subject)
                ),
                'viewRequests' => $this->isGranted(Permission::AbsenceRequestSubmitOwn->value, $subject)
                    || $this->isGranted(Permission::AbsenceRequestManage->value, $subject)
                    || $this->isGranted(Permission::TimeTrackingEditRetroactive->value, $subject)
                    || $leadApproval['canApprove'],
                'configureLeadApproval' => $leadApproval['canConfigure'],
            ];
        }

        $facilityTypeLabels = [];
        foreach ($this->facilityTypeDirectory->listAll() as $facilityType) {
            $facilityTypeLabels[$facilityType->code] = $facilityType->name;
        }

        $effectiveCutoffsByFacility = [];
        foreach ($facilities as $facility) {
            $override = $facility->getAnnualSummaryCutoffOverride();
            $carrierIdStr = $facility->getCarrierIdString();
            $inherited = ($carrierIdStr !== null && isset($carrierCutoffsById[$carrierIdStr]))
                ? $carrierCutoffsById[$carrierIdStr]
                : AnnualCutoffDate::calendarYear();
            $effectiveCutoffsByFacility[$facility->getIdString()] = $override ?? $inherited;
        }

        return $this->render('facility/index.html.twig', [
            'actor' => $actor,
            'facilities' => $facilities,
            'carrierNamesById' => $carrierNamesById,
            'effectiveCutoffsByFacility' => $effectiveCutoffsByFacility,
            'facilityTypeLabels' => $facilityTypeLabels,
            'permissionsByFacility' => $permissionsByFacility,
            'canCreateFacility' => $this->isGranted(Permission::FacilityCreate->value),
            'canManageCarriers' => $this->isGranted(Permission::CarrierManage->value),
        ]);
    }

    #[Route('/facilities/new', name: 'app_facility_create', methods: ['GET', 'POST'])]
    public function create(Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::FacilityCreate->value);
        $actor = $this->actorProvider->requireCurrentActor();

        $isCarrierLocked = $actor->highestRole()->isCarrierScoped() || $actor->highestRole()->isRegionalScoped();
        $lockedCarrier = null;
        if ($isCarrierLocked) {
            $actorCarrierId = $actor->carrierId();
            if ($actorCarrierId === null) {
                throw new AccessDeniedHttpException('Keine gueltige Traegerzuordnung fuer das Anlegen neuer Einrichtungen vorhanden.');
            }

            $lockedCarrier = $this->carrierRepository->findById($actorCarrierId);
            if ($lockedCarrier === null) {
                throw new AccessDeniedHttpException('Zugeordneter Traeger wurde nicht gefunden.');
            }

            $carriers = [$lockedCarrier];
        } else {
            $carriers = $this->carrierRepository->findAllOrdered();
        }

        $facilityTypes = $this->facilityTypeDirectory->listAll();
        $defaultType = $this->facilityTypeDirectory->getDefault();
        $error = null;
        $formValues = [
            'name' => '',
            'type' => $defaultType->code,
            'planning_year' => (int) date('Y'),
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => 3,
            'carrier_id' => $lockedCarrier?->getIdString() ?? '',
        ];

        if ($request->isMethod('POST')) {
            $this->assertValidCsrfToken('facility_create', $request->request->getString('_token'));

            $submittedCarrierId = trim($request->request->getString('carrier_id'));
            if ($lockedCarrier !== null) {
                if ($submittedCarrierId !== '' && $submittedCarrierId !== $lockedCarrier->getIdString()) {
                    throw new AccessDeniedHttpException('Einrichtungen duerfen ausschliesslich fuer den eigenen Traeger angelegt werden.');
                }

                $submittedCarrierId = $lockedCarrier->getIdString();
            }

            $formValues = [
                'name' => trim($request->request->getString('name')),
                'type' => FacilityType::normalizeCode($request->request->getString('type')),
                'planning_year' => $request->request->getInt('planning_year'),
                'break_calculation_mode' => $request->request->getString('break_calculation_mode', BreakCalculationSetting::MinuteExact->value),
                'default_view_detail_level' => $request->request->getInt('default_view_detail_level', 3),
                'carrier_id' => $submittedCarrierId,
            ];

            $resolvedType = $this->facilityTypeDirectory->findByCode($formValues['type']);

            if ($resolvedType === null) {
                $error = 'Bitte gueltigen Einrichtungstyp waehlen.';
            } else {
                try {
                    $carrierId = $lockedCarrier?->getId() ?? ($formValues['carrier_id'] !== '' ? CarrierId::fromString($formValues['carrier_id']) : null);

                    $facility = $this->createFacilityHandler->handle(new CreateFacilityCommand(
                        name: $formValues['name'],
                        type: $resolvedType->code,
                        planningYear: $formValues['planning_year'],
                        breakCalculationMode: $formValues['break_calculation_mode'],
                        defaultViewDetailLevel: $formValues['default_view_detail_level'],
                        carrierId: $carrierId,
                    ));

                    $autoAssignedRegionalLead = false;
                    if ($actor->highestRole() === UserRole::RegionalLead) {
                        if ($this->regionalLeadScopeManager === null) {
                            throw new \LogicException('RegionalLeadScopeManagerInterface is required to auto-assign newly created facilities.');
                        }

                        $this->regionalLeadScopeManager->assignFacility($actor->getActorUserId(), $facility->getId());
                        $autoAssignedRegionalLead = true;
                    }

                    $this->auditRecorder?->recordAuditEvent(
                        actor: $actor,
                        action: 'facility.created',
                        targetType: 'facility',
                        targetId: $facility->getIdString(),
                        metadata: [
                            'name' => $facility->getName(),
                            'type' => $facility->getType(),
                            'carrier_id' => $facility->getCarrierIdString(),
                            'carrier_locked' => $isCarrierLocked,
                            'auto_assigned_regional_lead' => $autoAssignedRegionalLead,
                        ],
                    );

                    $this->addFlash(
                        'success',
                        $autoAssignedRegionalLead
                            ? 'Einrichtung wurde angelegt und Ihrem Regionalbereich automatisch zugeordnet.'
                            : 'Einrichtung wurde angelegt.',
                    );

                    $createdSubject = FacilityAccessSubject::forFacility($facility->getId(), $facility->getCarrierId());
                    if ($this->isGranted(Permission::FacilityManageSettings->value, $createdSubject)) {
                        return $this->redirectToRoute('app_facility_settings', ['id' => $facility->getIdString()]);
                    }

                    return $this->redirectToRoute('app_facility_dashboard', ['facilityId' => $facility->getIdString()]);
                } catch (\InvalidArgumentException|CarrierNotFoundException $exception) {
                    $error = $exception->getMessage();
                }
            }
        }

        return $this->render('facility/create.html.twig', [
            'actor' => $actor,
            'error' => $error,
            'formValues' => $formValues,
            'facilityTypes' => $facilityTypes,
            'breakModes' => BreakCalculationSetting::cases(),
            'carriers' => $carriers,
            'isCarrierLocked' => $isCarrierLocked,
            'lockedCarrier' => $lockedCarrier,
            'canManageCarriers' => $this->isGranted(Permission::CarrierManage->value),
        ]);
    }

    #[Route('/facilities/{id}/settings', name: 'app_facility_settings', methods: ['GET'])]
    public function settings(string $id): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId());
        $actor = $this->actorProvider->requireCurrentActor();
        $canManageSettings = $this->isGranted(Permission::FacilityManageSettings->value, $subject);
        $canConfigureLeadApproval = $this->leadApprovalPolicy?->canConfigureFacilityLeadApproval($actor, $facilityId) ?? false;

        if (!$canManageSettings && !$canConfigureLeadApproval) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Zugriff auf die Einrichtungseinstellungen.');
        }

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $leadApprovalOnlyMode = !$canManageSettings;
        $leadApprovalAssignedUserIds = array_map(
            static fn (UserId $userId): string => $userId->toString(),
            $this->leadApproverManager?->findPersistedApproverUserIds($facilityId) ?? [],
        );
        $leadApprovalEligibleCandidates = $canConfigureLeadApproval
            ? ($this->leadApproverManager?->findEligibleApproverCandidates($facilityId) ?? [])
            : [];
        $leadApprovalActiveApprovers = $this->leadApproverManager?->findActiveApproverSummaries($facilityId) ?? [];
        $leadApprovalEmergencyFallbackActive = $this->leadApprovalPolicy?->isEmergencyFallbackActive($facilityId) ?? false;

        if ($leadApprovalOnlyMode) {
            return $this->render('facility/settings.html.twig', [
                'facility' => $facility,
                'leadApprovalOnlyMode' => true,
                'canConfigureLeadApproval' => $canConfigureLeadApproval,
                'leadApprovalRequired' => $facility->isLeadApprovalRequired(),
                'leadApprovalEligibleCandidates' => $leadApprovalEligibleCandidates,
                'leadApprovalAssignedUserIds' => $leadApprovalAssignedUserIds,
                'leadApprovalActiveApprovers' => $leadApprovalActiveApprovers,
                'leadApprovalEmergencyFallbackActive' => $leadApprovalEmergencyFallbackActive,
                'canManageAbsenceRequests' => false,
                'canManageMailSettings' => false,
                'canExportData' => false,
                'areas' => [],
            ]);
        }

        $canManageCarriers = $this->isGranted(Permission::CarrierManage->value);
        $assignedCarrier = $facility->getCarrierId() !== null
            ? $this->carrierRepository->findById($facility->getCarrierId())
            : null;
        $inheritedCutoff = $assignedCarrier?->getAnnualSummaryCutoffDate() ?? AnnualCutoffDate::calendarYear();
        $facilityCutoffOverride = $facility->getAnnualSummaryCutoffOverride();
        $effectiveCutoff = $facilityCutoffOverride ?? $inheritedCutoff;

        $carrierEmailScope = $assignedCarrier?->getSchedulePublishEmailScope();
        $allowFacilityEmailScopeOverride = $assignedCarrier?->allowFacilityScheduleEmailScopeOverride() ?? true;
        $facilityEmailScopeOverride = $facility->getSchedulePublishEmailScopeOverride();
        $effectiveEmailScope = SchedulePublishEmailScope::resolveEffectiveSchedulePublishEmailScope(
            carrierScope: $carrierEmailScope,
            allowFacilityOverride: $allowFacilityEmailScopeOverride,
            facilityOverride: $facilityEmailScopeOverride,
        );
        $inheritedMaxKarenzDays = $assignedCarrier?->getDefaultMaxKarenzDaysPerYear() ?? 3;
        $facilityMaxKarenzDaysOverride = $facility->getMaxKarenzDaysPerYearOverride();
        $effectiveMaxKarenzDays = $facilityMaxKarenzDaysOverride ?? $inheritedMaxKarenzDays;

        $inheritedAzvEnabled = $assignedCarrier?->isDefaultAzvEnabled() ?? true;
        $inheritedRtEnabled = $assignedCarrier?->isDefaultRtEnabled() ?? true;
        $inheritedBuEnabled = $assignedCarrier?->isDefaultBuEnabled() ?? true;
        $facilityAzvEnabledOverride = $facility->getAzvEnabledOverride();
        $facilityRtEnabledOverride = $facility->getRtEnabledOverride();
        $facilityBuEnabledOverride = $facility->getBuEnabledOverride();
        $effectiveAzvEnabled = $facilityAzvEnabledOverride ?? $inheritedAzvEnabled;
        $effectiveRtEnabled = $facilityRtEnabledOverride ?? $inheritedRtEnabled;
        $effectiveBuEnabled = $facilityBuEnabledOverride ?? $inheritedBuEnabled;

        return $this->render('facility/settings.html.twig', [
            'facility' => $facility,
            'assignedCarrier' => $assignedCarrier,
            'inheritedCutoff' => $inheritedCutoff,
            'facilityCutoffOverride' => $facilityCutoffOverride,
            'effectiveCutoff' => $effectiveCutoff,
            'inheritedMaxKarenzDays' => $inheritedMaxKarenzDays,
            'facilityMaxKarenzDaysOverride' => $facilityMaxKarenzDaysOverride,
            'effectiveMaxKarenzDays' => $effectiveMaxKarenzDays,
            'inheritedAzvEnabled' => $inheritedAzvEnabled,
            'inheritedRtEnabled' => $inheritedRtEnabled,
            'inheritedBuEnabled' => $inheritedBuEnabled,
            'facilityAzvEnabledOverride' => $facilityAzvEnabledOverride,
            'facilityRtEnabledOverride' => $facilityRtEnabledOverride,
            'facilityBuEnabledOverride' => $facilityBuEnabledOverride,
            'effectiveAzvEnabled' => $effectiveAzvEnabled,
            'effectiveRtEnabled' => $effectiveRtEnabled,
            'effectiveBuEnabled' => $effectiveBuEnabled,
            'schedulePublishEmailScopes' => SchedulePublishEmailScope::cases(),
            'carrierEmailScope' => $carrierEmailScope,
            'allowFacilityEmailScopeOverride' => $allowFacilityEmailScopeOverride,
            'facilityEmailScopeOverride' => $facilityEmailScopeOverride,
            'effectiveEmailScope' => $effectiveEmailScope,
            'areas' => $facility->getAreas(),
            'facilityTypes' => $this->facilityTypeDirectory->listAll(),
            'breakModes' => BreakCalculationSetting::cases(),
            'builtInEducationStatuses' => EducationStatus::cases(),
            'builtInKitaRoles' => KitaAdditionalRole::cases(),
            'customQualifications' => $facility->getCustomQualifications(),
            'customKitaRoles' => $facility->getCustomKitaRoles(),
            'carriers' => $canManageCarriers ? $this->carrierRepository->findAllOrdered() : [],
            'canManageCarriers' => $canManageCarriers,
            'canManageCarrierBranding' => $assignedCarrier !== null && (
                $canManageCarriers
                || ($actor->highestRole() === UserRole::Carrier && $actor->carrierId()?->equals($assignedCarrier->getId()) === true)
            ),
            'canManageCarrierEesSettings' => $assignedCarrier !== null && (
                $canManageCarriers
                || ($actor->highestRole() === UserRole::Carrier && $actor->carrierId()?->equals($assignedCarrier->getId()) === true)
            ),
            'hasFacilityExportPassword' => $facility->hasExportZipPassword(),
            'hasCarrierExportPassword' => $assignedCarrier?->hasExportZipPassword() ?? false,
            'exportPasswordStatusLabel' => ExportPasswordPolicy::statusBadgeLabel(
                $facility->hasExportZipPassword(),
                $assignedCarrier?->hasExportZipPassword() ?? false,
            ),
            'minExportPasswordLength' => ExportPasswordPolicy::MIN_LENGTH,
            'canExportData' => $this->isGranted(Permission::FacilityExportData->value, $subject),
            'canManageMailSettings' => $this->isGranted(Permission::FacilityManageMailSettings->value, $subject),
            'canManageAbsenceRequests' => $this->isGranted(Permission::AbsenceRequestManage->value, $subject),
            'leadApprovalOnlyMode' => false,
            'idleTimeoutSettings' => $this->idleTimeoutSettingsProvider->getSettings(),
            'effectiveKioskIdleTimeoutSeconds' => IdleTimeoutPolicy::resolveEffectiveKioskTimeout(
                $facility->getKioskIdleTimeoutSecondsOverride(),
                $this->idleTimeoutSettingsProvider->getSettings(),
            ),
            'canConfigureLeadApproval' => $canConfigureLeadApproval,
            'leadApprovalRequired' => $facility->isLeadApprovalRequired(),
            'leadApprovalEligibleCandidates' => $leadApprovalEligibleCandidates,
            'leadApprovalAssignedUserIds' => $leadApprovalAssignedUserIds,
            'leadApprovalActiveApprovers' => $leadApprovalActiveApprovers,
            'leadApprovalEmergencyFallbackActive' => $leadApprovalEmergencyFallbackActive,
        ]);
    }

    #[Route('/facilities/{id}/lead-approval-settings', name: 'app_facility_lead_approval_settings', methods: ['GET'])]
    public function leadApprovalSettings(string $id): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $actor = $this->actorProvider->requireCurrentActor();
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility->getCarrierId());
        $canManageSettings = $this->isGranted(Permission::FacilityManageSettings->value, $subject);
        $canConfigureLeadApproval = $this->leadApprovalPolicy?->canConfigureFacilityLeadApproval($actor, $facilityId) ?? false;

        if (!$canManageSettings && !$canConfigureLeadApproval) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Konfigurieren der Freigabekette.');
        }

        return $this->redirectToRoute('app_facility_settings', [
            'id' => $facilityId->toString(),
            '_fragment' => 'freigabekette',
        ]);
    }

    #[Route('/facilities/{id}/lead-approval-settings', name: 'app_facility_lead_approval_settings_update', methods: ['POST'])]
    public function updateLeadApprovalSettings(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $actor = $this->actorProvider->requireCurrentActor();
        $isAllowedActor = $this->leadApprovalPolicy?->canConfigureFacilityLeadApproval($actor, $facilityId) ?? false;
        if (!$isAllowedActor) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Konfigurieren der Freigabekette.');
        }

        $this->assertValidCsrfToken('facility_lead_approval_settings_'.$facilityId->toString(), $request->request->getString('_token'));

        $redirectToSettings = true;

        $leadApprovalRequired = $request->request->getBoolean('lead_approval_required', false);
        $rawApproverIds = $request->request->all('approver_user_ids');
        $approverUserIds = [];

        foreach ($rawApproverIds as $rawApproverId) {
            if (!is_string($rawApproverId) || trim($rawApproverId) === '') {
                continue;
            }

            try {
                $approverUserIds[] = UserId::fromString(trim($rawApproverId));
            } catch (\InvalidArgumentException) {
                $this->addFlash('error', 'Ungueltige Benutzer-ID in der Freigeber-Auswahl.');

                return $this->redirectAfterLeadApprovalUpdate($facilityId, $redirectToSettings);
            }
        }

        if ($this->updateLeadApprovalSettingsHandler === null) {
            throw new \LogicException('UpdateFacilityLeadApprovalSettingsHandler is not configured.');
        }

        try {
            $updated = $this->updateLeadApprovalSettingsHandler->handle(new UpdateFacilityLeadApprovalSettingsCommand(
                actor: $actor,
                facilityId: $facilityId,
                leadApprovalRequired: $leadApprovalRequired,
                approverUserIds: $approverUserIds,
            ));

            $this->addFlash(
                'success',
                $updated->isLeadApprovalRequired()
                    ? 'Freigabekette fuer die Einrichtungsleitung wurde aktiviert und gespeichert.'
                    : 'Freigabekette fuer die Einrichtungsleitung wurde gespeichert (inaktiv).',
            );
        } catch (LeadApprovalConfigurationForbiddenException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectAfterLeadApprovalUpdate($facilityId, $redirectToSettings);
    }

    private function redirectAfterLeadApprovalUpdate(FacilityId $facilityId, bool $redirectToSettings): Response
    {
        if ($redirectToSettings) {
            return $this->redirectToRoute('app_facility_settings', [
                'id' => $facilityId->toString(),
                '_fragment' => 'freigabekette',
            ]);
        }

        return $this->redirectToRoute('app_facility_lead_approval_settings', [
            'id' => $facilityId->toString(),
        ]);
    }

    #[Route('/facilities/{id}/settings', name: 'app_facility_settings_update', methods: ['POST'])]
    public function updateSettings(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId());
        $this->denyAccessUnlessGranted(Permission::FacilityManageSettings->value, $subject);

        $this->assertValidCsrfToken('facility_settings_'.$facilityId->toString(), $request->request->getString('_token'));

        $resolvedType = $this->facilityTypeDirectory->findByCode($request->request->getString('type'));
        if ($resolvedType === null) {
            $this->addFlash('error', 'Ungueltiger Einrichtungstyp.');

            return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
        }

        $updateCarrier = false;
        $carrierId = null;
        if ($request->request->has('carrier_id') && $this->isGranted(Permission::CarrierManage->value)) {
            $updateCarrier = true;
            $rawCarrierId = trim($request->request->getString('carrier_id'));
            if ($rawCarrierId !== '') {
                try {
                    $carrierId = CarrierId::fromString($rawCarrierId);
                } catch (\InvalidArgumentException) {
                    $this->addFlash('error', 'Ungueltige Traeger-ID.');

                    return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
                }
            }
        }

        $timeTrackingEnabled = $request->request->getBoolean('time_tracking_enabled', false);
        $overtimeCalculationSource = $timeTrackingEnabled
            ? OvertimeCalculationSource::TrackedTime
            : OvertimeCalculationSource::Schedule;
        $autoApproveHourlyOvertimeReduction = $request->request->getBoolean('auto_approve_hourly_overtime_reduction', false);
        $employeesCanViewTeamSchedule = $request->request->has('employees_can_view_team_schedule_present') || $request->request->has('employees_can_view_team_schedule')
            ? $request->request->getBoolean('employees_can_view_team_schedule', false)
            : ($facility?->employeesCanViewTeamSchedule() ?? true);
        $employeesCanViewLivePresence = $request->request->has('employees_can_view_live_presence_present') || $request->request->has('employees_can_view_live_presence')
            ? $request->request->getBoolean('employees_can_view_live_presence', false)
            : ($facility?->employeesCanViewLivePresence() ?? false);

        $punchDeviationThreshold = $request->request->has('punch_deviation_prompt_threshold_minutes')
            ? $request->request->getInt('punch_deviation_prompt_threshold_minutes')
            : ($facility?->getPunchDeviationPromptThresholdMinutes() ?? 5);
        $breakGracePeriod = $request->request->has('break_grace_period_minutes')
            ? $request->request->getInt('break_grace_period_minutes')
            : ($facility?->getBreakGracePeriodMinutes() ?? 10);
        $alertWindowDays = $request->request->has('alert_window_days')
            ? $request->request->getInt('alert_window_days')
            : ($facility?->getAlertWindowDays() ?? 30);
        $breakWarningAlertCount = $request->request->has('break_warning_alert_threshold_count')
            ? $request->request->getInt('break_warning_alert_threshold_count')
            : ($facility?->getBreakWarningAlertThresholdCount() ?? 3);
        $spontaneousOvertimeAlertMinutes = $request->request->has('spontaneous_overtime_alert_threshold_minutes')
            ? $request->request->getInt('spontaneous_overtime_alert_threshold_minutes')
            : ($facility?->getSpontaneousOvertimeAlertThresholdMinutes() ?? 120);
        $defaultTeamPresenceFilter = $request->request->has('default_team_presence_filter')
            ? trim($request->request->getString('default_team_presence_filter'))
            : ($facility?->getDefaultTeamPresenceFilter() ?? FacilityEntity::DEFAULT_TEAM_PRESENCE_FILTER);
        $kioskCardSortOrder = $request->request->has('kiosk_card_sort_order')
            ? trim($request->request->getString('kiosk_card_sort_order'))
            : ($facility?->getKioskCardSortOrder() ?? 'alphabetical');
        $kioskPinRetentionDays = $facility?->getKioskPinRetentionDays() ?? 30;
        if (
            $request->request->has('kiosk_pin_retention_present')
            || $request->request->has('kiosk_pin_retention_days')
            || $request->request->has('kiosk_pin_retention_unlimited')
        ) {
            $kioskPinRetentionDays = $request->request->getBoolean('kiosk_pin_retention_unlimited', false)
                ? null
                : $request->request->getInt('kiosk_pin_retention_days', 30);
        }
        $updateKioskCode = $request->request->has('kiosk_code');
        $kioskCode = $updateKioskCode ? $request->request->getString('kiosk_code') : null;

        $updateKioskIdleTimeoutSecondsOverride = $request->request->has('kiosk_idle_timeout_override_present')
            || $request->request->has('kiosk_idle_timeout_seconds_override');
        $kioskIdleTimeoutSecondsOverride = null;
        if ($updateKioskIdleTimeoutSecondsOverride) {
            $rawKioskIdleTimeout = trim($request->request->getString('kiosk_idle_timeout_seconds_override'));
            if ($rawKioskIdleTimeout !== '') {
                if (preg_match('/^-?\d+$/', $rawKioskIdleTimeout) !== 1) {
                    $this->addFlash('error', 'Bitte geben Sie fuer den Kiosk-Idle-Timeout eine gueltige Ganzzahl in Sekunden ein oder lassen Sie das Feld leer.');

                    return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
                }

                $kioskIdleTimeoutSecondsOverride = (int) $rawKioskIdleTimeout;
            }
        }

        $updateAnnualSummaryCutoff = $request->request->has('annual_summary_cutoff_present')
            || $request->request->has('annual_summary_cutoff_mode')
            || $request->request->has('annual_summary_cutoff_month')
            || $request->request->has('annual_summary_cutoff_day');
        $annualSummaryCutoffOverride = null;
        if ($updateAnnualSummaryCutoff) {
            $cutoffMode = trim($request->request->getString('annual_summary_cutoff_mode', 'inherit'));
            if ($cutoffMode === 'override') {
                $cutoffMonth = $request->request->getInt('annual_summary_cutoff_month', AnnualCutoffDate::DEFAULT_MONTH);
                $cutoffDay = $request->request->getInt('annual_summary_cutoff_day', AnnualCutoffDate::DEFAULT_DAY);
                try {
                    $annualSummaryCutoffOverride = AnnualCutoffDate::fromMonthDay($cutoffMonth, $cutoffDay);
                } catch (\InvalidArgumentException $exception) {
                    $this->addFlash('error', $exception->getMessage());

                    return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
                }
            }
        }

        $updateSchedulePublishEmailScopeOverride = $request->request->has('schedule_publish_email_scope_present')
            || $request->request->has('schedule_publish_email_scope_override');
        $schedulePublishEmailScopeOverride = null;
        if ($updateSchedulePublishEmailScopeOverride) {
            $rawEmailScope = trim($request->request->getString('schedule_publish_email_scope_override'));
            if ($rawEmailScope !== '') {
                $schedulePublishEmailScopeOverride = SchedulePublishEmailScope::tryFrom($rawEmailScope);
                if ($schedulePublishEmailScopeOverride === null) {
                    $this->addFlash('error', 'Ungueltiger Versandumfang fuer "Freigeben & Benachrichtigen".');

                    return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
                }
            }
        }

        $wasTimeTrackingEnabled = $facility !== null && $facility->isTimeTrackingEnabled();
        $hasTimeTrackingFromInput = $request->request->has('time_tracking_enabled_from_present')
            || $request->request->has('time_tracking_enabled_from');
        $rawTimeTrackingFrom = trim($request->request->getString('time_tracking_enabled_from'));
        $updateTimeTrackingEnabledFrom = false;
        $timeTrackingEnabledFrom = null;

        if ($rawTimeTrackingFrom !== '') {
            $parsedFrom = \DateTimeImmutable::createFromFormat('!Y-m-d', $rawTimeTrackingFrom, new \DateTimeZone('UTC'));
            if ($parsedFrom === false || $parsedFrom->format('Y-m-d') !== $rawTimeTrackingFrom) {
                $this->addFlash('error', 'Ungueltiges Startdatum fuer "Stempeluhr aktiv ab" (Format JJJJ-MM-TT erwartet).');

                return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
            }
            $timeTrackingEnabledFrom = $parsedFrom;
            $updateTimeTrackingEnabledFrom = true;
        } elseif (!$wasTimeTrackingEnabled && $timeTrackingEnabled) {
            $todayBerlin = $this->clock->today();
            $timeTrackingEnabledFrom = new \DateTimeImmutable($todayBerlin->format('Y-m-d').' 00:00:00', new \DateTimeZone('UTC'));
            $updateTimeTrackingEnabledFrom = true;
        } elseif ($hasTimeTrackingFromInput) {
            $timeTrackingEnabledFrom = null;
            $updateTimeTrackingEnabledFrom = true;
        }

        $updateMaxKarenzDaysPerYearOverride = $request->request->has('max_karenz_days_present')
            || $request->request->has('max_karenz_days_mode')
            || $request->request->has('max_karenz_days_per_year_override');
        $maxKarenzDaysPerYearOverride = null;
        if ($updateMaxKarenzDaysPerYearOverride) {
            $karenzMode = trim($request->request->getString('max_karenz_days_mode', 'inherit'));
            if ($karenzMode === 'override') {
                $maxKarenzDaysPerYearOverride = $request->request->getInt('max_karenz_days_per_year_override', 3);
            }
        }

        $updateAzvEnabledOverride = $request->request->has('optional_absences_present')
            || $request->request->has('azv_enabled_mode');
        $updateRtEnabledOverride = $request->request->has('optional_absences_present')
            || $request->request->has('rt_enabled_mode');
        $updateBuEnabledOverride = $request->request->has('optional_absences_present')
            || $request->request->has('bu_enabled_mode');

        try {
            $azvEnabledOverride = $updateAzvEnabledOverride
                ? $this->parseTriStateOverrideMode($request->request->getString('azv_enabled_mode', 'inherit'), 'AZV')
                : null;
            $rtEnabledOverride = $updateRtEnabledOverride
                ? $this->parseTriStateOverrideMode($request->request->getString('rt_enabled_mode', 'inherit'), 'Regenerationstage (RT)')
                : null;
            $buEnabledOverride = $updateBuEnabledOverride
                ? $this->parseTriStateOverrideMode($request->request->getString('bu_enabled_mode', 'inherit'), 'Bildungsurlaub (BU)')
                : null;
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
        }

        $updateEesVisibleToFacilityLead = $facility !== null
            && $facility->getCarrierId() === null
            && ($request->request->has('ees_visible_to_facility_lead_present') || $request->request->has('ees_visible_to_facility_lead'));
        $previousEesVisibleToFacilityLead = $facility?->isEesVisibleToFacilityLead() ?? true;
        $eesVisibleToFacilityLead = $updateEesVisibleToFacilityLead
            ? $request->request->getBoolean('ees_visible_to_facility_lead', false)
            : $previousEesVisibleToFacilityLead;

        try {
            $this->updateFacilitySettingsHandler->handle(new UpdateFacilitySettingsCommand(
                facilityId: $facilityId,
                name: $request->request->getString('name'),
                type: $resolvedType->code,
                planningYear: $request->request->getInt('planning_year'),
                breakCalculationMode: $request->request->getString('break_calculation_mode'),
                defaultViewDetailLevel: $request->request->getInt('default_view_detail_level'),
                updateCarrier: $updateCarrier,
                carrierId: $carrierId,
                timeTrackingEnabled: $timeTrackingEnabled,
                overtimeCalculationSource: $overtimeCalculationSource,
                autoApproveHourlyOvertimeReduction: $autoApproveHourlyOvertimeReduction,
                punchDeviationPromptThresholdMinutes: $punchDeviationThreshold,
                breakGracePeriodMinutes: $breakGracePeriod,
                alertWindowDays: $alertWindowDays,
                breakWarningAlertThresholdCount: $breakWarningAlertCount,
                spontaneousOvertimeAlertThresholdMinutes: $spontaneousOvertimeAlertMinutes,
                employeesCanViewTeamSchedule: $employeesCanViewTeamSchedule,
                employeesCanViewLivePresence: $employeesCanViewLivePresence,
                kioskCardSortOrder: $kioskCardSortOrder,
                kioskPinRetentionDays: $kioskPinRetentionDays,
                kioskCode: $kioskCode,
                updateKioskCode: $updateKioskCode,
                kioskIdleTimeoutSecondsOverride: $kioskIdleTimeoutSecondsOverride,
                updateKioskIdleTimeoutSecondsOverride: $updateKioskIdleTimeoutSecondsOverride,
                annualSummaryCutoffOverride: $annualSummaryCutoffOverride,
                updateAnnualSummaryCutoff: $updateAnnualSummaryCutoff,
                schedulePublishEmailScopeOverride: $schedulePublishEmailScopeOverride,
                updateSchedulePublishEmailScopeOverride: $updateSchedulePublishEmailScopeOverride,
                timeTrackingEnabledFrom: $timeTrackingEnabledFrom,
                updateTimeTrackingEnabledFrom: $updateTimeTrackingEnabledFrom,
                maxKarenzDaysPerYearOverride: $maxKarenzDaysPerYearOverride,
                updateMaxKarenzDaysPerYearOverride: $updateMaxKarenzDaysPerYearOverride,
                azvEnabledOverride: $azvEnabledOverride,
                updateAzvEnabledOverride: $updateAzvEnabledOverride,
                rtEnabledOverride: $rtEnabledOverride,
                updateRtEnabledOverride: $updateRtEnabledOverride,
                buEnabledOverride: $buEnabledOverride,
                updateBuEnabledOverride: $updateBuEnabledOverride,
                eesVisibleToFacilityLead: $eesVisibleToFacilityLead,
                updateEesVisibleToFacilityLead: $updateEesVisibleToFacilityLead,
                defaultTeamPresenceFilter: $defaultTeamPresenceFilter,
            ));

            if ($updateEesVisibleToFacilityLead && $previousEesVisibleToFacilityLead !== $eesVisibleToFacilityLead) {
                $this->auditRecorder?->recordAuditEvent(
                    actor: $this->actorProvider->requireCurrentActor(),
                    action: 'facility.ees_visibility_updated',
                    targetType: 'facility',
                    targetId: $facilityId->toString(),
                    metadata: [
                        'previous_ees_visible_to_facility_lead' => $previousEesVisibleToFacilityLead,
                        'updated_ees_visible_to_facility_lead' => $eesVisibleToFacilityLead,
                    ],
                );
            }

            $this->addFlash('success', 'Einrichtungseinstellungen wurden gespeichert.');
        } catch (FacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException|CarrierNotFoundException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/export-password', name: 'app_facility_export_password_update', methods: ['POST'])]
    public function updateExportPassword(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId());
        if (
            !$this->isGranted(Permission::FacilityManageSettings->value, $subject)
            && !$this->isGranted(Permission::FacilityExportData->value, $subject)
        ) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Verwalten des Einrichtungs-Export-Passworts.');
        }

        $this->assertValidCsrfToken('facility_export_password_'.$facilityId->toString(), $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();
        $action = trim($request->request->getString('action', 'set'));
        $redirectTo = trim($request->request->getString('redirect_to', 'settings'));

        try {
            if ($action === 'clear') {
                $this->updateFacilityExportPasswordHandler->clearPassword($facilityId, $actor);
                $this->addFlash('success', 'Einrichtungs-Export-Passwort wurde entfernt.');
            } else {
                $this->updateFacilityExportPasswordHandler->setPassword(
                    facilityId: $facilityId,
                    rawPassword: $request->request->getString('export_password'),
                    rawConfirmation: $request->request->getString('export_password_confirm'),
                    actor: $actor,
                );
                $this->addFlash('success', 'Einrichtungs-Export-Passwort wurde verschluesselt gespeichert.');
            }
        } catch (FacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        if ($redirectTo === 'export' && $this->isGranted(Permission::FacilityExportData->value, $subject)) {
            return $this->redirectToRoute('app_facility_export_index', ['facilityId' => $facilityId->toString()]);
        }

        return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/areas', name: 'app_facility_area_create', methods: ['POST'])]
    public function createArea(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $this->denyAccessUnlessGranted(
            Permission::FacilityManageSettings->value,
            FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId()),
        );
        $this->assertValidCsrfToken('facility_area_create_'.$facilityId->toString(), $request->request->getString('_token'));

        try {
            $this->createAreaHandler->handle(new CreateAreaCommand(
                facilityId: $facilityId,
                name: $request->request->getString('name'),
            ));

            $this->addFlash('success', 'Bereich wurde angelegt.');
        } catch (FacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/areas/{areaId}/rename', name: 'app_facility_area_rename', methods: ['POST'])]
    public function renameArea(string $id, string $areaId, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $parsedAreaId = $this->parseAreaId($areaId);
        $facility = $this->facilityRepository->findById($facilityId);
        $this->denyAccessUnlessGranted(
            Permission::FacilityManageSettings->value,
            FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId()),
        );
        $this->assertValidCsrfToken('facility_area_rename_'.$parsedAreaId->toString(), $request->request->getString('_token'));

        try {
            $this->renameAreaHandler->handle(new RenameAreaCommand(
                facilityId: $facilityId,
                areaId: $parsedAreaId,
                name: $request->request->getString('name'),
            ));

            $this->addFlash('success', 'Bereich wurde umbenannt.');
        } catch (FacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/areas/{areaId}/delete', name: 'app_facility_area_delete', methods: ['POST'])]
    public function deleteArea(string $id, string $areaId, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $parsedAreaId = $this->parseAreaId($areaId);
        $facility = $this->facilityRepository->findById($facilityId);
        $this->denyAccessUnlessGranted(
            Permission::FacilityManageSettings->value,
            FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId()),
        );
        $this->assertValidCsrfToken('facility_area_delete_'.$parsedAreaId->toString(), $request->request->getString('_token'));

        try {
            $this->deleteAreaHandler->handle(new DeleteAreaCommand(
                facilityId: $facilityId,
                areaId: $parsedAreaId,
            ));

            $this->addFlash('success', 'Bereich wurde entfernt.');
        } catch (FacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/areas/reorder', name: 'app_facility_area_reorder', methods: ['POST'])]
    public function reorderAreas(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $this->denyAccessUnlessGranted(
            Permission::FacilityManageSettings->value,
            FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId()),
        );
        $this->assertValidCsrfToken('facility_area_reorder_'.$facilityId->toString(), $request->request->getString('_token'));

        $rawOrder = $request->request->all('area_ids');
        $orderedAreaIds = [];

        foreach ($rawOrder as $rawAreaId) {
            if (!is_string($rawAreaId)) {
                throw new BadRequestHttpException('Ungueltige Bereichsreihenfolge.');
            }

            $orderedAreaIds[] = $this->parseAreaId($rawAreaId);
        }

        try {
            $this->reorderAreasHandler->handle(new ReorderAreasCommand(
                facilityId: $facilityId,
                orderedAreaIds: $orderedAreaIds,
            ));

            $this->addFlash('success', 'Reihenfolge der Bereiche wurde aktualisiert.');
        } catch (FacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_settings', [
            'id' => $facilityId->toString(),
            '_fragment' => 'tab-bereiche',
        ]);
    }

    #[Route('/facilities/{id}/settings/custom-qualifications', name: 'app_facility_custom_qualification_add', methods: ['POST'])]
    public function addCustomQualification(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $this->denyAccessUnlessGranted(
            Permission::FacilityManageSettings->value,
            FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId()),
        );
        $this->assertValidCsrfToken('facility_custom_qual_add_'.$facilityId->toString(), $request->request->getString('_token'));

        try {
            $created = $this->addCustomQualificationHandler->handle(new AddCustomQualificationCommand(
                facilityId: $facilityId,
                name: $request->request->getString('name'),
                defaultCountsAsQualifiedSpecialist: $request->request->getBoolean('default_counts_as_qualified_specialist', false),
            ));

            $this->addFlash('success', sprintf('Eigene Qualifikation "%s" wurde hinzugefuegt.', $created->name));
        } catch (FacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/settings/custom-qualifications/{code}/delete', name: 'app_facility_custom_qualification_delete', methods: ['POST'])]
    public function deleteCustomQualification(string $id, string $code, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $this->denyAccessUnlessGranted(
            Permission::FacilityManageSettings->value,
            FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId()),
        );
        $this->assertValidCsrfToken('facility_custom_qual_delete_'.$facilityId->toString().'_'.$code, $request->request->getString('_token'));

        try {
            $this->removeCustomQualificationHandler->handle(new RemoveCustomQualificationCommand(
                facilityId: $facilityId,
                code: $code,
            ));

            $this->addFlash('success', 'Eigene Qualifikation wurde aus dem Katalog entfernt. Bestehende Zuordnungen bei Mitarbeitenden bleiben erhalten.');
        } catch (FacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/settings/custom-kita-roles', name: 'app_facility_custom_kita_role_add', methods: ['POST'])]
    public function addCustomKitaRole(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $this->denyAccessUnlessGranted(
            Permission::FacilityManageSettings->value,
            FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId()),
        );
        $this->assertValidCsrfToken('facility_custom_kita_role_add_'.$facilityId->toString(), $request->request->getString('_token'));

        try {
            $created = $this->addCustomKitaRoleHandler->handle(new AddCustomKitaRoleCommand(
                facilityId: $facilityId,
                name: $request->request->getString('name'),
            ));

            $this->addFlash('success', sprintf('Eigene Kita-Zusatzfunktion "%s" wurde hinzugefuegt.', $created->name));
        } catch (FacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/settings/custom-kita-roles/{code}/delete', name: 'app_facility_custom_kita_role_delete', methods: ['POST'])]
    public function deleteCustomKitaRole(string $id, string $code, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $this->denyAccessUnlessGranted(
            Permission::FacilityManageSettings->value,
            FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId()),
        );
        $this->assertValidCsrfToken('facility_custom_kita_role_delete_'.$facilityId->toString().'_'.$code, $request->request->getString('_token'));

        try {
            $this->removeCustomKitaRoleHandler->handle(new RemoveCustomKitaRoleCommand(
                facilityId: $facilityId,
                code: $code,
            ));

            $this->addFlash('success', 'Eigene Kita-Zusatzfunktion wurde aus dem Katalog entfernt. Bestehende Zuordnungen bei Mitarbeitenden bleiben erhalten.');
        } catch (FacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_settings', ['id' => $facilityId->toString()]);
    }

    private function parseTriStateOverrideMode(string $rawMode, string $label): ?bool
    {
        return match (trim($rawMode)) {
            '', 'inherit' => null,
            'enabled' => true,
            'disabled' => false,
            default => throw new \InvalidArgumentException(sprintf('Ungueltige Auswahl fuer %s.', $label)),
        };
    }

    private function hasAnyScheduleEditGrant(FacilityId $facilityId, AuthenticatedActorInterface $actor, ?CarrierId $carrierId = null): bool
    {
        if ($this->isGranted(Permission::ScheduleEdit->value, FacilityAccessSubject::forFacility($facilityId, $carrierId))) {
            return true;
        }

        foreach ($actor->getAllowedAreaIds() as $allowedAreaId) {
            if ($this->isGranted(Permission::ScheduleEdit->value, FacilityAccessSubject::forArea($facilityId, $allowedAreaId, $carrierId))) {
                return true;
            }
        }

        return false;
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.', previous: $e);
        }
    }

    private function parseAreaId(string $id): AreaId
    {
        try {
            return AreaId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Bereichs-ID.', previous: $e);
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
