<?php

declare(strict_types=1);

namespace App\StaffManagement\Infrastructure\Http;

use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\AccountOnboardingForbiddenException;
use App\Contracts\Identity\StaffAccountOnboardingContext;
use App\Contracts\Identity\StaffAccountOnboardingDraft;
use App\Contracts\Identity\StaffAccountOnboardingProvisionerInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Contracts\Workspace\NonFacilityDayKind;
use App\Contracts\Workspace\NonFacilityDayMode;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\StaffQualificationAssignmentRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\FlextimeConfig;
use App\SharedKernel\Domain\FlextimeDayRule;
use App\SharedKernel\Domain\FlextimeDayRuleType;
use App\SharedKernel\Domain\FlextimeMode;
use App\SharedKernel\Domain\StaffId;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\StaffManagement\Application\DeleteStaffMember\DeleteStaffMemberCommand;
use App\StaffManagement\Application\DeleteStaffMember\DeleteStaffMemberHandler;
use App\StaffManagement\Application\DeleteStaffMember\StaffHasSignedTimesheetsException;
use App\StaffManagement\Application\ListStaffMembers\ListStaffMembersHandler;
use App\StaffManagement\Application\Mobility\StaffMobilityPolicy;
use App\StaffManagement\Application\ReorderStaffMembers\ReorderStaffMembersCommand;
use App\StaffManagement\Application\ReorderStaffMembers\ReorderStaffMembersHandler;
use App\StaffManagement\Application\StaffMemberNotFoundException;
use App\StaffManagement\Application\ToggleStaffActive\ToggleStaffActiveCommand;
use App\StaffManagement\Application\ToggleStaffActive\ToggleStaffActiveHandler;
use App\StaffManagement\Application\UpdateStaffMember\UpdateStaffMemberCommand;
use App\StaffManagement\Application\UpdateStaffMember\UpdateStaffMemberHandler;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class StaffController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private readonly ListStaffMembersHandler $listHandler,
        private readonly CreateStaffMemberHandler $createHandler,
        private readonly UpdateStaffMemberHandler $updateHandler,
        private readonly ToggleStaffActiveHandler $toggleActiveHandler,
        private readonly DeleteStaffMemberHandler $deleteHandler,
        private readonly ReorderStaffMembersHandler $reorderHandler,
        private readonly StaffAccountOnboardingProvisionerInterface $accountOnboardingProvisioner,
        private readonly StaffMobilityPolicy $mobilityPolicy = new StaffMobilityPolicy(),
        private readonly ?StaffSecondmentLookupInterface $secondmentLookup = null,
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    #[Route('/facilities/{id}/staff', name: 'app_staff_index', methods: ['GET'])]
    public function index(string $id): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::StaffViewPlanningData->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $actor = $this->actorProvider->requireCurrentActor();
        $listResult = $this->listHandler->handle($facility->id, $actor);

        $canCreateStaff = $this->isGranted(Permission::StaffCreate->value, $subject);
        $canEditStaff = $this->isGranted(Permission::StaffEdit->value, $subject);
        $canDeleteStaff = $this->isGranted(Permission::StaffDelete->value, $subject);
        $canReorderStaff = $canEditStaff && ($actor->highestRole() !== UserRole::Planer || $actor->getAllowedAreaIds() === []);
        $canManageOvertimeCredits = $this->isGranted(Permission::OvertimeCreditManage->value, $subject);

        $canViewAutomation = $this->isGranted(Permission::ScheduleViewSensitive->value, $subject)
            || $actor->hasEffectivePermission(Permission::ScheduleEdit);
        $canManageMobility = $this->mobilityPolicy->canActorManageMobilityForFacility($actor, $facility);

        $todayIso = $this->clock?->today()->format('Y-m-d') ?? (new \DateTimeImmutable('today', new \DateTimeZone('Europe/Berlin')))->format('Y-m-d');

        /** @var array<string, string> $activeSecondmentBadgeByStaffId */
        $activeSecondmentBadgeByStaffId = [];
        /** @var list<array{id: string, direction: string, staffName: string, otherFacilityName: string, rangeLabel: string, isActiveNow: bool}> $activeSecondmentOverview */
        $activeSecondmentOverview = [];

        if ($this->secondmentLookup !== null && $facility->carrierId !== null) {
            /** @var array<string, string> $facilityNamesById */
            $facilityNamesById = [];
            foreach ($this->facilityDirectory->findSummariesByCarrierId($facility->carrierId) as $carrierFacility) {
                $facilityNamesById[$carrierFacility->id->toString()] = $carrierFacility->name;
            }

            /** @var array<string, string> $staffNamesById */
            $staffNamesById = [];
            foreach ($listResult->detailMembers as $m) {
                $staffNamesById[$m->id->toString()] = $m->displayName;
            }
            foreach ($listResult->planningMembers as $m) {
                $staffNamesById[$m->id->toString()] = $m->displayName;
            }

            /** @var array<string, ?WorkspaceSnapshot> $sourceSnapshotsByFacilityId */
            $sourceSnapshotsByFacilityId = [];

            foreach ($this->secondmentLookup->listForFacility($facility->id) as $sec) {
                if (!$sec->isActive() || $sec->endDate < $todayIso) {
                    continue;
                }

                $isOutgoing = $sec->sourceFacilityId === $facility->id->toString();
                $otherFacilityId = $isOutgoing ? $sec->targetFacilityId : $sec->sourceFacilityId;
                $otherFacilityName = $facilityNamesById[$otherFacilityId] ?? 'Andere Einrichtung';
                $rangeLabel = sprintf('%s - %s', $sec->startDateGerman(), $sec->endDateGerman());

                if ($isOutgoing && !isset($activeSecondmentBadgeByStaffId[$sec->staffId])) {
                    $activeSecondmentBadgeByStaffId[$sec->staffId] = sprintf('Abgeordnet nach %s (%s)', $otherFacilityName, $rangeLabel);
                }

                $staffName = $staffNamesById[$sec->staffId] ?? 'Aushilfe';
                if (!$isOutgoing && $staffName === 'Aushilfe') {
                    if (!array_key_exists($sec->sourceFacilityId, $sourceSnapshotsByFacilityId)) {
                        $sourceSnapshotsByFacilityId[$sec->sourceFacilityId] = $this->workspaceRepository->load(
                            FacilityId::fromString($sec->sourceFacilityId),
                            $facility->planningYear,
                        );
                    }
                    $sourceSnap = $sourceSnapshotsByFacilityId[$sec->sourceFacilityId];
                    if ($sourceSnap !== null) {
                        foreach ($sourceSnap->staffMembers as $sourceMember) {
                            if ($sourceMember->id->toString() === $sec->staffId) {
                                $staffName = $sourceMember->displayName;
                                break;
                            }
                        }
                    }
                }

                $activeSecondmentOverview[] = [
                    'id' => $sec->id,
                    'direction' => $isOutgoing ? 'outgoing' : 'incoming',
                    'staffName' => $staffName,
                    'otherFacilityName' => $otherFacilityName,
                    'rangeLabel' => $rangeLabel,
                    'isActiveNow' => $sec->startDate <= $todayIso && $sec->endDate >= $todayIso,
                ];
            }
        }

        return $this->render('staff/index.html.twig', [
            'facility' => $facility,
            'listResult' => $listResult,
            'canViewSchedule' => $this->isGranted(Permission::ScheduleViewPublic->value, $subject),
            'canViewAutomation' => $canViewAutomation,
            'canCreateStaff' => $canCreateStaff,
            'canEditStaff' => $canEditStaff,
            'canDeleteStaff' => $canDeleteStaff,
            'canReorderStaff' => $canReorderStaff,
            'canManageOvertimeCredits' => $canManageOvertimeCredits,
            'canManageStaff' => $canCreateStaff || $canEditStaff || $canDeleteStaff,
            'canManageMobility' => $canManageMobility,
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
            'activeSecondmentBadgeByStaffId' => $activeSecondmentBadgeByStaffId,
            'activeSecondmentOverview' => $activeSecondmentOverview,
        ]);
    }

    #[Route('/facilities/{id}/staff/new', name: 'app_staff_create', methods: ['GET', 'POST'])]
    public function create(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::StaffCreate->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            $this->addFlash('error', 'Der Planungsstand fuer dieses Planungsjahr konnte nicht geladen werden.');

            return $this->redirectToRoute('app_staff_index', ['id' => $facility->id->toString()]);
        }

        $actor = $this->actorProvider->requireCurrentActor();
        $canManageSensitiveData = $this->isGranted(Permission::StaffViewSensitiveData->value, $subject);
        $onboardingContext = $this->accountOnboardingProvisioner->getContextForFacility($actor, $facility->id);
        $areas = $this->filterAreasForActor($actor, $this->facilityDirectory->findAreasByFacilityId($facility->id));
        $qualificationOptions = $this->buildQualificationOptions($facility, $snapshot, null);
        $kitaRoleOptions = $this->buildKitaRoleOptions($facility, $snapshot, null);
        $error = null;
        $formValues = $this->defaultFormValues();
        if ($this->isAreaRestrictedPlaner($actor) && count($areas) === 1) {
            $formValues['area_id'] = $areas[0]->id->toString();
        }

        if ($request->isMethod('POST')) {
            $this->assertValidCsrfToken('staff_create_'.$facility->id->toString(), $request->request->getString('_token'));

            $formValues = $this->extractFormValues($request, $canManageSensitiveData);
            if ($this->isAreaRestrictedPlaner($actor)) {
                $submittedAreaId = $formValues['area_id'] !== '' ? $this->parseOptionalAreaId($formValues['area_id']) : null;
                if (!$this->isAreaAllowedForActor($actor, $submittedAreaId)) {
                    throw new AccessDeniedHttpException('Keine Berechtigung zum Anlegen von Mitarbeitenden ausserhalb Ihrer zugewiesenen Bereiche.');
                }
            }
            $wantsAccount = $formValues['create_account'] === '1';
            $accountDraft = null;

            try {
                if ($wantsAccount) {
                    $accountDisplayName = $request->request->has('account_display_name')
                        ? (string) $formValues['account_display_name']
                        : (string) $formValues['display_name'];
                    $accountDraft = new StaffAccountOnboardingDraft(
                        roleValue: (string) $formValues['account_role'],
                        displayName: $accountDisplayName,
                        email: (string) $formValues['account_email'],
                        isFictionalEmail: $formValues['account_email_mode'] === 'fictional',
                        plainPassword: $request->request->getString('account_password'),
                    );

                    // Validate ALL account fields & RBAC BEFORE persisting staff so no orphan staff record is created!
                    $this->accountOnboardingProvisioner->validateOnboardingAccount($actor, $facility->id, $accountDraft);
                }

                $qualifications = $this->parseQualifications($formValues['qualifications'], $qualificationOptions);
                [$educationStatus, $educationSpecialization, $qualification] = $this->deriveLegacyQualificationFields(
                    qualifications: $qualifications,
                    rawEducationStatus: $formValues['education_status'],
                    rawEducationSpecialization: $formValues['education_specialization'],
                    rawLegacyQualification: $formValues['qualification'],
                );

                [$defaultDistributionMode, $defaultFixedWeekdayHours, $defaultFlexibleDailyHourPool] = $this->parseDefaultWeekdayProfile($formValues);

                $createdStaff = $this->createHandler->handle(new CreateStaffMemberCommand(
                    facilityId: $facility->id,
                    displayName: $formValues['display_name'],
                    personnelNumber: $formValues['personnel_number'] !== '' ? $formValues['personnel_number'] : null,
                    areaId: $formValues['area_id'] !== '' ? AreaId::fromString($formValues['area_id']) : null,
                    isMinor: $formValues['is_minor'],
                    weeklyWorkDays: $this->parseIntField($formValues['weekly_work_days'], 'Wochenarbeitstage'),
                    weeklyHours: $this->parseFloatField($formValues['weekly_hours'], 'Wochenstunden'),
                    annualLeaveDays: $this->parseFloatField($formValues['annual_leave_days'], 'Jahresurlaub'),
                    carryoverLeaveDays: $this->parseFloatField($formValues['carryover_leave_days'], 'Resturlaub Vorjahr'),
                    overtimeCarryoverMinutes: $this->parseIntField($formValues['overtime_carryover_minutes'], 'Ueberstunden-Uebertrag'),
                    azvDays: $this->parseFloatField($formValues['azv_days'], 'AZV-Tage'),
                    regenerationDays: $this->parseFloatField($formValues['regeneration_days'], 'Regenerationstage'),
                    isActive: $formValues['is_active'],
                    qualification: $qualification,
                    isKeyHolder: $formValues['is_key_holder'],
                    secondaryAreaIds: $this->parseSecondaryAreaIds($formValues['secondary_area_ids']),
                    shortName: $formValues['short_name'] !== '' ? $formValues['short_name'] : null,
                    birthDate: $canManageSensitiveData && $formValues['birth_date'] !== '' ? $formValues['birth_date'] : null,
                    educationStatus: $educationStatus,
                    educationSpecialization: $educationSpecialization,
                    countsAsQualifiedSpecialist: $formValues['counts_as_qualified_specialist'],
                    entryDate: $formValues['entry_date'] !== '' ? $formValues['entry_date'] : null,
                    exitDate: $formValues['exit_date'] !== '' ? $formValues['exit_date'] : null,
                    contractEndDate: $canManageSensitiveData && $formValues['contract_end_date'] !== '' ? $formValues['contract_end_date'] : null,
                    probationEndDate: $canManageSensitiveData && $formValues['probation_end_date'] !== '' ? $formValues['probation_end_date'] : null,
                    additionalLeaveDays: $canManageSensitiveData ? $this->parseFloatField($formValues['additional_leave_days'], 'Zusatzurlaub') : 0.0,
                    contractPhases: $this->parseContractPhases($formValues['contract_phases']),
                    nonFacilityDayRule: $this->parseNonFacilityDayRule($formValues),
                    kitaRoles: $this->parseKitaRoles($formValues['kita_roles'], $kitaRoleOptions),
                    inactivePeriods: $canManageSensitiveData ? $this->parseInactivePeriods($formValues['inactive_periods']) : [],
                    qualifications: $qualifications,
                    flextimeConfig: $this->parseFlextimeConfig($formValues),
                    remoteWorkAllowed: (bool) $formValues['remote_work_allowed'],
                    defaultDistributionMode: $defaultDistributionMode,
                    defaultFixedWeekdayHours: $defaultFixedWeekdayHours,
                    isScheduledInRoster: (bool) $formValues['is_scheduled_in_roster'],
                    defaultFlexibleDailyHourPool: $defaultFlexibleDailyHourPool,
                ));

                if ($accountDraft !== null) {
                    try {
                        $this->accountOnboardingProvisioner->createLinkedAccountForStaff(
                            actor: $actor,
                            facilityId: $facility->id,
                            staffId: $createdStaff->id,
                            draft: $accountDraft,
                        );
                        $this->addFlash('success', 'Mitarbeiter und Benutzerkonto wurden angelegt.');
                    } catch (\Throwable) {
                        $this->addFlash('warning', 'Mitarbeiter wurde angelegt, das Benutzerkonto konnte jedoch nicht automatisch erstellt werden. Bitte legen Sie das Konto unter Einrichtungs-Konten an.');
                    }
                } else {
                    $this->addFlash('success', 'Mitarbeiter wurde angelegt.');
                }

                return $this->redirectToRoute('app_staff_index', ['id' => $facility->id->toString()]);
            } catch (AccountOnboardingForbiddenException $exception) {
                throw new AccessDeniedHttpException($exception->getMessage(), $exception);
            } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
                $error = $exception->getMessage();
            }
        }

        return $this->render('staff/form.html.twig', $this->buildFormTemplateParams(
            facility: $facility,
            areas: $areas,
            qualificationOptions: $qualificationOptions,
            kitaRoleOptions: $kitaRoleOptions,
            isEdit: false,
            staffId: null,
            error: $error,
            formValues: $formValues,
            csrfTokenId: 'staff_create_'.$facility->id->toString(),
            canManageSensitiveData: $canManageSensitiveData,
            existing: null,
            onboardingContext: $onboardingContext,
        ));
    }

    #[Route('/facilities/{id}/staff/{staffId}/edit', name: 'app_staff_edit', methods: ['GET', 'POST'])]
    public function edit(string $id, string $staffId, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::StaffEdit->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            $this->addFlash('error', 'Der Planungsstand fuer dieses Planungsjahr konnte nicht geladen werden.');

            return $this->redirectToRoute('app_staff_index', ['id' => $facility->id->toString()]);
        }

        $existing = $this->findStaffInSnapshot($snapshot->staffMembers, $parsedStaffId);
        if ($existing === null) {
            throw new NotFoundHttpException('Mitarbeiter wurde nicht gefunden.');
        }

        $actor = $this->actorProvider->requireCurrentActor();
        if (!$this->isAreaAllowedForActor($actor, $existing->areaId)) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Bearbeiten von Mitarbeitenden ausserhalb Ihrer zugewiesenen Bereiche.');
        }

        $canManageSensitiveData = $this->isGranted(Permission::StaffViewSensitiveData->value, $subject);
        $areas = $this->filterAreasForActor($actor, $this->facilityDirectory->findAreasByFacilityId($facility->id));
        $qualificationOptions = $this->buildQualificationOptions($facility, $snapshot, $existing);
        $kitaRoleOptions = $this->buildKitaRoleOptions($facility, $snapshot, $existing);
        $error = null;
        $formValues = $this->formValuesFromRecord($existing, $canManageSensitiveData);

        if ($request->isMethod('POST')) {
            $this->assertValidCsrfToken('staff_edit_'.$parsedStaffId->toString(), $request->request->getString('_token'));

            $formValues = $this->extractFormValues($request, $canManageSensitiveData, $existing);
            if ($this->isAreaRestrictedPlaner($actor)) {
                $submittedAreaId = $formValues['area_id'] !== '' ? $this->parseOptionalAreaId($formValues['area_id']) : null;
                if (!$this->isAreaAllowedForActor($actor, $submittedAreaId)) {
                    throw new AccessDeniedHttpException('Keine Berechtigung zum Verschieben von Mitarbeitenden in einen nicht zugewiesenen Bereich.');
                }
            }

            try {
                $qualifications = $this->parseQualifications($formValues['qualifications'], $qualificationOptions);
                [$educationStatus, $educationSpecialization, $qualification] = $this->deriveLegacyQualificationFields(
                    qualifications: $qualifications,
                    rawEducationStatus: $formValues['education_status'],
                    rawEducationSpecialization: $formValues['education_specialization'],
                    rawLegacyQualification: $formValues['qualification'],
                );

                [$defaultDistributionMode, $defaultFixedWeekdayHours, $defaultFlexibleDailyHourPool] = $this->parseDefaultWeekdayProfile($formValues);

                $this->updateHandler->handle(new UpdateStaffMemberCommand(
                    facilityId: $facility->id,
                    staffId: $parsedStaffId,
                    displayName: $formValues['display_name'],
                    personnelNumber: $formValues['personnel_number'] !== '' ? $formValues['personnel_number'] : null,
                    areaId: $formValues['area_id'] !== '' ? AreaId::fromString($formValues['area_id']) : null,
                    isMinor: $formValues['is_minor'],
                    weeklyWorkDays: $this->parseIntField($formValues['weekly_work_days'], 'Wochenarbeitstage'),
                    weeklyHours: $this->parseFloatField($formValues['weekly_hours'], 'Wochenstunden'),
                    annualLeaveDays: $this->parseFloatField($formValues['annual_leave_days'], 'Jahresurlaub'),
                    carryoverLeaveDays: $this->parseFloatField($formValues['carryover_leave_days'], 'Resturlaub Vorjahr'),
                    overtimeCarryoverMinutes: $this->parseIntField($formValues['overtime_carryover_minutes'], 'Ueberstunden-Uebertrag'),
                    azvDays: $this->parseFloatField($formValues['azv_days'], 'AZV-Tage'),
                    regenerationDays: $this->parseFloatField($formValues['regeneration_days'], 'Regenerationstage'),
                    isActive: $formValues['is_active'],
                    qualification: $qualification,
                    isKeyHolder: $formValues['is_key_holder'],
                    secondaryAreaIds: $this->parseSecondaryAreaIds($formValues['secondary_area_ids']),
                    shortName: $formValues['short_name'] !== '' ? $formValues['short_name'] : null,
                    birthDate: $canManageSensitiveData && $formValues['birth_date'] !== '' ? $formValues['birth_date'] : null,
                    educationStatus: $educationStatus,
                    educationSpecialization: $educationSpecialization,
                    countsAsQualifiedSpecialist: $formValues['counts_as_qualified_specialist'],
                    entryDate: $formValues['entry_date'] !== '' ? $formValues['entry_date'] : null,
                    exitDate: $formValues['exit_date'] !== '' ? $formValues['exit_date'] : null,
                    contractEndDate: $canManageSensitiveData && $formValues['contract_end_date'] !== '' ? $formValues['contract_end_date'] : null,
                    probationEndDate: $canManageSensitiveData && $formValues['probation_end_date'] !== '' ? $formValues['probation_end_date'] : null,
                    additionalLeaveDays: $canManageSensitiveData ? $this->parseFloatField($formValues['additional_leave_days'], 'Zusatzurlaub') : 0.0,
                    contractPhases: $this->parseContractPhases($formValues['contract_phases']),
                    nonFacilityDayRule: $this->parseNonFacilityDayRule($formValues),
                    kitaRoles: $this->parseKitaRoles($formValues['kita_roles'], $kitaRoleOptions),
                    inactivePeriods: $canManageSensitiveData ? $this->parseInactivePeriods($formValues['inactive_periods']) : [],
                    preserveConfidentialFields: !$canManageSensitiveData,
                    qualifications: $qualifications,
                    flextimeConfig: $this->parseFlextimeConfig($formValues),
                    remoteWorkAllowed: (bool) $formValues['remote_work_allowed'],
                    defaultDistributionMode: $defaultDistributionMode,
                    defaultFixedWeekdayHours: $defaultFixedWeekdayHours,
                    isScheduledInRoster: (bool) $formValues['is_scheduled_in_roster'],
                    defaultFlexibleDailyHourPool: $defaultFlexibleDailyHourPool,
                ));

                $this->addFlash('success', 'Mitarbeiterdaten wurden gespeichert.');

                return $this->redirectToRoute('app_staff_index', ['id' => $facility->id->toString()]);
            } catch (StaffMemberNotFoundException $e) {
                throw new NotFoundHttpException('Mitarbeiter wurde nicht gefunden.', previous: $e);
            } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
                $error = $exception->getMessage();
            }
        }

        return $this->render('staff/form.html.twig', $this->buildFormTemplateParams(
            facility: $facility,
            areas: $areas,
            qualificationOptions: $qualificationOptions,
            kitaRoleOptions: $kitaRoleOptions,
            isEdit: true,
            staffId: $parsedStaffId->toString(),
            error: $error,
            formValues: $formValues,
            csrfTokenId: 'staff_edit_'.$parsedStaffId->toString(),
            canManageSensitiveData: $canManageSensitiveData,
            existing: $existing,
        ));
    }

    #[Route('/facilities/{id}/staff/{staffId}/toggle-active', name: 'app_staff_toggle_active', methods: ['POST'])]
    public function toggleActive(string $id, string $staffId, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $this->denyAccessUnlessGranted(Permission::StaffEdit->value, FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId));

        $actor = $this->actorProvider->requireCurrentActor();
        if ($facility !== null && $this->isAreaRestrictedPlaner($actor)) {
            $snapshot = $this->workspaceRepository->load($facilityId, $facility->planningYear);
            $existing = $snapshot !== null ? $this->findStaffInSnapshot($snapshot->staffMembers, $parsedStaffId) : null;
            if ($existing !== null && !$this->isAreaAllowedForActor($actor, $existing->areaId)) {
                throw new AccessDeniedHttpException('Keine Berechtigung zum Aendern des Status von Mitarbeitenden ausserhalb Ihrer zugewiesenen Bereiche.');
            }
        }

        $this->assertValidCsrfToken('staff_toggle_'.$parsedStaffId->toString(), $request->request->getString('_token'));

        try {
            $updated = $this->toggleActiveHandler->handle(new ToggleStaffActiveCommand(
                facilityId: $facilityId,
                staffId: $parsedStaffId,
            ));

            $this->addFlash('success', sprintf(
                'Status fuer "%s" auf %s geaendert.',
                $updated->displayName,
                $updated->isActive ? 'aktiv' : 'inaktiv',
            ));
        } catch (StaffMemberNotFoundException $e) {
            throw new NotFoundHttpException('Mitarbeiter wurde nicht gefunden.', previous: $e);
        } catch (StaffHasSignedTimesheetsException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_staff_index', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/staff/{staffId}/delete', name: 'app_staff_delete', methods: ['POST'])]
    public function delete(string $id, string $staffId, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $this->denyAccessUnlessGranted(Permission::StaffDelete->value, FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId));
        $this->assertValidCsrfToken('staff_delete_'.$parsedStaffId->toString(), $request->request->getString('_token'));

        try {
            $this->deleteHandler->handle(new DeleteStaffMemberCommand(
                facilityId: $facilityId,
                staffId: $parsedStaffId,
            ));

            $this->addFlash('success', 'Mitarbeiter wurde entfernt.');
        } catch (StaffMemberNotFoundException $e) {
            throw new NotFoundHttpException('Mitarbeiter wurde nicht gefunden.', previous: $e);
        } catch (StaffHasSignedTimesheetsException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_staff_index', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/staff/reorder', name: 'app_staff_reorder', methods: ['POST'])]
    public function reorder(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $this->denyAccessUnlessGranted(Permission::StaffEdit->value, FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId));

        $actor = $this->actorProvider->requireCurrentActor();
        if ($this->isAreaRestrictedPlaner($actor)) {
            throw new AccessDeniedHttpException('Keine Berechtigung zum Neuordnen der einrichtungsweiten Mitarbeiterliste.');
        }

        $this->assertValidCsrfToken('staff_reorder_'.$facilityId->toString(), $request->request->getString('_token'));

        $rawIds = $request->request->all('staff_ids');
        $orderedStaffIds = [];
        foreach ($rawIds as $rawId) {
            if (!is_string($rawId)) {
                throw new BadRequestHttpException('Ungueltige Mitarbeiterreihenfolge.');
            }

            $orderedStaffIds[] = $this->parseStaffId($rawId);
        }

        try {
            $this->reorderHandler->handle(new ReorderStaffMembersCommand(
                facilityId: $facilityId,
                orderedStaffIds: $orderedStaffIds,
            ));

            $this->addFlash('success', 'Mitarbeiterreihenfolge wurde aktualisiert.');
        } catch (StaffMemberNotFoundException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_staff_index', ['id' => $facilityId->toString()]);
    }

    /**
     * @param list<FacilityAreaSummary>                                                         $areas
     * @param list<array{code: string, label: string, defaultSpecialist: bool, isCustom: bool}> $qualificationOptions
     * @param list<array{code: string, label: string, isCustom: bool}>                          $kitaRoleOptions
     * @param array<string, mixed>                                                              $formValues
     *
     * @return array{
     *     facility: FacilitySummary,
     *     areas: list<FacilityAreaSummary>,
     *     qualifications: list<StaffQualification>,
     *     educationStatuses: list<EducationStatus>,
     *     qualificationOptions: list<array{code: string, label: string, defaultSpecialist: bool, isCustom: bool}>,
     *     kitaRoleOptions: list<array{code: string, label: string, isCustom: bool}>,
     *     distributionModes: list<DailyDistributionMode>,
     *     nonFacilityModes: list<NonFacilityDayMode>,
     *     nonFacilityKinds: list<NonFacilityDayKind>,
     *     flextimeModes: list<FlextimeMode>,
     *     flextimeRuleTypes: list<FlextimeDayRuleType>,
     *     flextimeLabelSuggestions: list<string>,
     *     kitaRoles: list<KitaAdditionalRole>,
     *     inactivePeriodTypes: list<InactivePeriodType>,
     *     weekdays: array<int, string>,
     *     isEdit: bool,
     *     staffId: ?string,
     *     error: ?string,
     *     formValues: array<string, mixed>,
     *     csrfTokenId: string,
     *     canManageSensitiveData: bool,
     *     showAzvField: bool,
     *     showRtField: bool,
     *     azvIsLegacyDisabled: bool,
     *     rtIsLegacyDisabled: bool,
     *     onboardingContext: StaffAccountOnboardingContext,
     *     canCreateAccount: bool,
     * }
     */
    private function buildFormTemplateParams(
        FacilitySummary $facility,
        array $areas,
        array $qualificationOptions,
        array $kitaRoleOptions,
        bool $isEdit,
        ?string $staffId,
        ?string $error,
        array $formValues,
        string $csrfTokenId,
        bool $canManageSensitiveData,
        ?StaffMemberRecord $existing = null,
        ?StaffAccountOnboardingContext $onboardingContext = null,
    ): array {
        $hasLegacyAzv = $existing !== null && abs($existing->azvDays) > 0.0001;
        $hasLegacyRt = $existing !== null && abs($existing->regenerationDays) > 0.0001;
        $showAzvField = $facility->effectiveAzvEnabled || $hasLegacyAzv;
        $showRtField = $facility->effectiveRtEnabled || $hasLegacyRt;
        $resolvedOnboardingContext = $onboardingContext ?? StaffAccountOnboardingContext::disallowed();

        return [
            'facility' => $facility,
            'areas' => $areas,
            'qualifications' => StaffQualification::cases(),
            'educationStatuses' => EducationStatus::cases(),
            'qualificationOptions' => $qualificationOptions,
            'kitaRoleOptions' => $kitaRoleOptions,
            'distributionModes' => DailyDistributionMode::cases(),
            'nonFacilityModes' => NonFacilityDayMode::cases(),
            'nonFacilityKinds' => NonFacilityDayKind::cases(),
            'flextimeModes' => FlextimeMode::cases(),
            'flextimeRuleTypes' => FlextimeDayRuleType::cases(),
            'flextimeLabelSuggestions' => ['Homeoffice', 'IT', 'Buero / Verwaltung', 'MPA', 'Leitungszeit', 'Konzeption'],
            'kitaRoles' => KitaAdditionalRole::cases(),
            'inactivePeriodTypes' => InactivePeriodType::selectableForForm(),
            'weekdays' => [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr'],
            'isEdit' => $isEdit,
            'staffId' => $staffId,
            'error' => $error,
            'formValues' => $formValues,
            'csrfTokenId' => $csrfTokenId,
            'canManageSensitiveData' => $canManageSensitiveData,
            'showAzvField' => $showAzvField,
            'showRtField' => $showRtField,
            'azvIsLegacyDisabled' => !$facility->effectiveAzvEnabled && $hasLegacyAzv,
            'rtIsLegacyDisabled' => !$facility->effectiveRtEnabled && $hasLegacyRt,
            'onboardingContext' => $resolvedOnboardingContext,
            'canCreateAccount' => !$isEdit && $resolvedOnboardingContext->canCreateAccount,
        ];
    }

    /**
     * @return list<array{code: string, label: string, defaultSpecialist: bool, isCustom: bool}>
     */
    private function buildQualificationOptions(
        FacilitySummary $facility,
        WorkspaceSnapshot $snapshot,
        ?StaffMemberRecord $existing,
    ): array {
        $byCode = [];
        foreach (EducationStatus::cases() as $status) {
            $byCode[$status->value] = [
                'code' => $status->value,
                'label' => $status->label(),
                'defaultSpecialist' => $status->defaultCountsAsQualifiedSpecialist(),
                'isCustom' => false,
            ];
        }

        foreach (array_merge($facility->customQualifications, $snapshot->customQualifications) as $custom) {
            $byCode[$custom->code] ??= [
                'code' => $custom->code,
                'label' => $custom->name,
                'defaultSpecialist' => $custom->defaultCountsAsQualifiedSpecialist,
                'isCustom' => true,
            ];
        }

        if ($existing !== null) {
            foreach ($existing->qualifications as $assigned) {
                $byCode[$assigned->code] ??= [
                    'code' => $assigned->code,
                    'label' => $assigned->label,
                    'defaultSpecialist' => $assigned->countsAsQualifiedSpecialist,
                    'isCustom' => true,
                ];
            }
        }

        return array_values($byCode);
    }

    /**
     * @return list<array{code: string, label: string, isCustom: bool}>
     */
    private function buildKitaRoleOptions(
        FacilitySummary $facility,
        WorkspaceSnapshot $snapshot,
        ?StaffMemberRecord $existing,
    ): array {
        $byCode = [];
        foreach (KitaAdditionalRole::cases() as $role) {
            $byCode[$role->value] = [
                'code' => $role->value,
                'label' => $role->label(),
                'isCustom' => false,
            ];
        }

        foreach (array_merge($facility->customKitaRoles, $snapshot->customKitaRoles) as $custom) {
            $byCode[$custom->code] ??= [
                'code' => $custom->code,
                'label' => $custom->name,
                'isCustom' => true,
            ];
        }

        if ($existing !== null) {
            foreach ($existing->kitaRoles as $assigned) {
                $byCode[$assigned->roleCode] ??= [
                    'code' => $assigned->roleCode,
                    'label' => $assigned->roleLabel,
                    'isCustom' => true,
                ];
            }
        }

        return array_values($byCode);
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultFormValues(): array
    {
        return [
            'display_name' => '',
            'short_name' => '',
            'personnel_number' => '',
            'area_id' => '',
            'qualification' => StaffQualification::Fachkraft->value,
            'education_status' => EducationStatus::StaatlichAnerkannterErzieher->value,
            'education_specialization' => '',
            'qualifications' => [
                [
                    'code' => EducationStatus::StaatlichAnerkannterErzieher->value,
                    'specialization' => '',
                ],
            ],
            'counts_as_qualified_specialist' => true,
            'is_key_holder' => false,
            'secondary_area_ids' => [],
            'is_minor' => false,
            'birth_date' => '',
            'entry_date' => '',
            'exit_date' => '',
            'contract_end_date' => '',
            'probation_end_date' => '',
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'default_distribution_mode' => DailyDistributionMode::Even->value,
            'default_fixed_weekday_hours' => [1 => '', 2 => '', 3 => '', 4 => '', 5 => ''],
            'default_flexible_pool' => '',
            'annual_leave_days' => '30.0',
            'additional_leave_days' => '0.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'azv_days' => '0.0',
            'regeneration_days' => '0.0',
            'is_active' => true,
            'is_scheduled_in_roster' => true,
            'contract_phases' => [],
            'non_facility_enabled' => false,
            'non_facility_mode' => NonFacilityDayMode::Fixed->value,
            'non_facility_kind' => NonFacilityDayKind::Frei->value,
            'non_facility_label' => 'Frei',
            'non_facility_external_hours' => '',
            'non_facility_days_per_week' => '1',
            'non_facility_fixed_weekdays' => [],
            'non_facility_candidate_weekdays' => [],
            'flextime_mode' => FlextimeMode::FixedSchedule->value,
            'flextime_rules' => [],
            'remote_work_allowed' => false,
            'kita_roles' => [],
            'inactive_periods' => [],
            'create_account' => '0',
            'account_role' => UserRole::Mitarbeiter->value,
            'account_display_name' => '',
            'account_email_mode' => 'real',
            'account_email' => '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formValuesFromRecord(StaffMemberRecord $existing, bool $canManageSensitiveData): array
    {
        $kitaRoles = [];
        foreach ($existing->kitaRoles as $assigned) {
            $kitaRoles[] = [
                'code' => $assigned->roleCode,
                'valid_until' => $assigned->validUntil ?? '',
            ];
        }

        $qualifications = array_map(
            static fn (StaffQualificationAssignmentRecord $item): array => [
                'code' => $item->code,
                'specialization' => $item->specialization ?? '',
            ],
            $existing->effectiveQualifications(),
        );

        $contractPhases = [];
        foreach ($existing->contractPhases as $phase) {
            $fixedStrings = [];
            for ($d = 1; $d <= 5; ++$d) {
                $fixedStrings[$d] = isset($phase->fixedWeekdayHours[$d]) ? (string) $phase->fixedWeekdayHours[$d] : '';
            }
            $contractPhases[] = [
                'valid_from' => $phase->validFrom,
                'valid_to' => $phase->validTo,
                'weekly_hours' => (string) $phase->weeklyHours,
                'weekly_work_days' => (string) $phase->weeklyWorkDays,
                'distribution_mode' => $phase->distributionMode->value,
                'fixed_weekday_hours' => $fixedStrings,
                'flexible_pool' => implode(', ', array_map(static fn (float $h): string => (string) $h, $phase->flexibleDailyHourPool)),
            ];
        }

        $inactivePeriods = [];
        if ($canManageSensitiveData) {
            foreach ($existing->inactivePeriods as $period) {
                if ($period->type === InactivePeriodType::Deaktiviert) {
                    continue;
                }
                $inactivePeriods[] = [
                    'type' => $period->type->value,
                    'from_date' => $period->fromDate,
                    'to_date' => $period->toDate,
                    'note' => $period->note ?? '',
                ];
            }
        }

        $rule = $existing->nonFacilityDayRule;
        $flextimeRules = array_map(
            static fn (FlextimeDayRule $flexRule): array => [
                'id' => $flexRule->id,
                'type' => $flexRule->type->value,
                'label' => $flexRule->label,
                'fixed_weekday' => $flexRule->fixedWeekday !== null ? (string) $flexRule->fixedWeekday : '3',
                'allowed_weekdays' => $flexRule->allowedWeekdays,
                'days_per_week' => (string) $flexRule->daysPerWeek,
            ],
            $existing->flextimeConfig->rules,
        );

        $defaultFixedWeekdayHours = [];
        for ($d = 1; $d <= 5; ++$d) {
            $defaultFixedWeekdayHours[$d] = isset($existing->defaultFixedWeekdayHours[$d])
                ? (string) $existing->defaultFixedWeekdayHours[$d]
                : '';
        }

        return [
            'display_name' => $existing->displayName,
            'short_name' => $existing->shortName ?? '',
            'personnel_number' => $existing->personnelNumber ?? '',
            'area_id' => $existing->areaId?->toString() ?? '',
            'qualification' => $existing->qualification->value,
            'education_status' => $existing->effectiveEducationStatus()->value,
            'education_specialization' => $existing->educationSpecialization ?? '',
            'qualifications' => $qualifications,
            'counts_as_qualified_specialist' => $existing->effectiveCountsAsQualifiedSpecialist(),
            'is_key_holder' => $existing->isKeyHolder,
            'secondary_area_ids' => array_map(
                static fn (AreaId $areaId): string => $areaId->toString(),
                $existing->secondaryAreaIds,
            ),
            'is_minor' => $existing->isMinor,
            'birth_date' => $canManageSensitiveData ? ($existing->birthDate ?? '') : '',
            'entry_date' => $existing->entryDate ?? '',
            'exit_date' => $existing->exitDate ?? '',
            'contract_end_date' => $canManageSensitiveData ? ($existing->contractEndDate ?? '') : '',
            'probation_end_date' => $canManageSensitiveData ? ($existing->probationEndDate ?? '') : '',
            'weekly_work_days' => (string) $existing->weeklyWorkDays,
            'weekly_hours' => (string) $existing->weeklyHours,
            'default_distribution_mode' => $existing->defaultDistributionMode->value,
            'default_fixed_weekday_hours' => $defaultFixedWeekdayHours,
            'default_flexible_pool' => implode(', ', array_map(static fn (float $h): string => (string) $h, $existing->defaultFlexibleDailyHourPool)),
            'annual_leave_days' => (string) $existing->annualLeaveDays,
            'additional_leave_days' => $canManageSensitiveData ? (string) $existing->additionalLeaveDays : '0.0',
            'carryover_leave_days' => (string) $existing->carryoverLeaveDays,
            'overtime_carryover_minutes' => (string) $existing->overtimeCarryoverMinutes,
            'azv_days' => (string) $existing->azvDays,
            'regeneration_days' => (string) $existing->regenerationDays,
            'is_active' => $existing->isActive,
            'is_scheduled_in_roster' => $existing->isScheduledInRoster,
            'contract_phases' => $contractPhases,
            'non_facility_enabled' => $rule !== null,
            'non_facility_mode' => $rule?->mode->value ?? NonFacilityDayMode::Fixed->value,
            'non_facility_kind' => $rule?->kind->value ?? NonFacilityDayKind::Frei->value,
            'non_facility_label' => $rule->label ?? 'Frei',
            'non_facility_external_hours' => ($rule !== null && $rule->externalWorkHours !== null) ? (string) $rule->externalWorkHours : '',
            'non_facility_days_per_week' => $rule !== null ? (string) $rule->daysPerWeek : '1',
            'non_facility_fixed_weekdays' => $rule->fixedWeekdays ?? [],
            'non_facility_candidate_weekdays' => $rule->candidateWeekdays ?? [],
            'flextime_mode' => $existing->flextimeConfig->mode->value,
            'flextime_rules' => $flextimeRules,
            'remote_work_allowed' => $existing->remoteWorkAllowed,
            'kita_roles' => $kitaRoles,
            'inactive_periods' => $inactivePeriods,
        ];
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function findStaffInSnapshot(array $staffMembers, StaffId $staffId): ?StaffMemberRecord
    {
        foreach ($staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractFormValues(
        Request $request,
        bool $canManageSensitiveData,
        ?StaffMemberRecord $existing = null,
    ): array {
        $rawSecondary = $request->request->all('secondary_area_ids');
        $secondaryAreaIds = [];
        foreach ($rawSecondary as $rawValue) {
            if (is_string($rawValue) && trim($rawValue) !== '') {
                $secondaryAreaIds[] = trim($rawValue);
            }
        }

        $fixedWeekdays = [];
        foreach ($request->request->all('non_facility_fixed_weekdays') as $rawDay) {
            if (is_scalar($rawDay) && preg_match('/^[1-5]$/', (string) $rawDay)) {
                $fixedWeekdays[] = (int) $rawDay;
            }
        }

        $candidateWeekdays = [];
        foreach ($request->request->all('non_facility_candidate_weekdays') as $rawDay) {
            if (is_scalar($rawDay) && preg_match('/^[1-5]$/', (string) $rawDay)) {
                $candidateWeekdays[] = (int) $rawDay;
            }
        }

        $kitaRoles = [];
        $rawKitaRoles = $request->request->all('kita_roles');
        foreach ($rawKitaRoles as $roleKey => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (array_key_exists('code', $entry)) {
                $code = is_string($entry['code']) ? trim($entry['code']) : '';
                if ($code === '') {
                    continue;
                }
                $kitaRoles[] = [
                    'code' => $code,
                    'valid_until' => is_string($entry['valid_until'] ?? null) ? trim($entry['valid_until']) : '',
                ];
            } elseif (is_string($roleKey) && !empty($entry['enabled'])) {
                $kitaRoles[] = [
                    'code' => trim($roleKey),
                    'valid_until' => is_string($entry['valid_until'] ?? null) ? trim($entry['valid_until']) : '',
                ];
            }
        }

        $qualifications = [];
        if ($request->request->has('qualifications')) {
            foreach ($request->request->all('qualifications') as $rawQualification) {
                if (!is_array($rawQualification)) {
                    continue;
                }
                $code = is_string($rawQualification['code'] ?? null) ? trim($rawQualification['code']) : '';
                if ($code === '') {
                    continue;
                }
                $qualifications[] = [
                    'code' => $code,
                    'specialization' => is_string($rawQualification['specialization'] ?? null) ? trim($rawQualification['specialization']) : '',
                ];
            }
        } else {
            $legacyStatus = trim($request->request->getString('education_status'));
            if ($legacyStatus !== '') {
                $qualifications[] = [
                    'code' => $legacyStatus,
                    'specialization' => trim($request->request->getString('education_specialization')),
                ];
            }
        }

        $contractPhases = [];
        $rawPhases = $request->request->all('contract_phases');
        foreach ($rawPhases as $rawPhase) {
            if (!is_array($rawPhase)) {
                continue;
            }
            $validFrom = is_string($rawPhase['valid_from'] ?? null) ? trim($rawPhase['valid_from']) : '';
            $validTo = is_string($rawPhase['valid_to'] ?? null) ? trim($rawPhase['valid_to']) : '';
            $weeklyHours = is_string($rawPhase['weekly_hours'] ?? null) ? trim($rawPhase['weekly_hours']) : '';
            $weeklyWorkDays = is_string($rawPhase['weekly_work_days'] ?? null) ? trim($rawPhase['weekly_work_days']) : '';
            if ($validFrom === '' && $validTo === '' && $weeklyHours === '' && $weeklyWorkDays === '') {
                continue;
            }
            $fixedStrings = [];
            $rawFixed = is_array($rawPhase['fixed_weekday_hours'] ?? null) ? $rawPhase['fixed_weekday_hours'] : [];
            for ($d = 1; $d <= 5; ++$d) {
                $val = $rawFixed[$d] ?? $rawFixed[(string) $d] ?? '';
                $fixedStrings[$d] = is_string($val) ? trim($val) : '';
            }
            $contractPhases[] = [
                'valid_from' => $validFrom,
                'valid_to' => $validTo,
                'weekly_hours' => $weeklyHours,
                'weekly_work_days' => $weeklyWorkDays,
                'distribution_mode' => is_string($rawPhase['distribution_mode'] ?? null) ? trim($rawPhase['distribution_mode']) : DailyDistributionMode::Even->value,
                'fixed_weekday_hours' => $fixedStrings,
                'flexible_pool' => is_string($rawPhase['flexible_pool'] ?? null) ? trim($rawPhase['flexible_pool']) : '',
            ];
        }

        $inactivePeriods = [];
        if ($canManageSensitiveData) {
            $rawPeriods = $request->request->all('inactive_periods');
            foreach ($rawPeriods as $rawPeriod) {
                if (!is_array($rawPeriod)) {
                    continue;
                }
                $fromDate = is_string($rawPeriod['from_date'] ?? null) ? trim($rawPeriod['from_date']) : '';
                $toDate = is_string($rawPeriod['to_date'] ?? null) ? trim($rawPeriod['to_date']) : '';
                $note = is_string($rawPeriod['note'] ?? null) ? trim($rawPeriod['note']) : '';
                if ($fromDate === '' && $toDate === '' && $note === '') {
                    continue;
                }
                $inactivePeriods[] = [
                    'type' => is_string($rawPeriod['type'] ?? null) ? trim($rawPeriod['type']) : InactivePeriodType::Elternzeit->value,
                    'from_date' => $fromDate,
                    'to_date' => $toDate,
                    'note' => $note,
                ];
            }
        }

        $flextimeRules = [];
        $rawFlexRules = $request->request->all('flextime_rules');
        foreach ($rawFlexRules as $ruleIdx => $rawFlexRule) {
            if (!is_array($rawFlexRule)) {
                continue;
            }
            $ruleType = is_string($rawFlexRule['type'] ?? null) ? trim($rawFlexRule['type']) : FlextimeDayRuleType::FixedWeekday->value;
            $ruleLabel = is_string($rawFlexRule['label'] ?? null) ? trim($rawFlexRule['label']) : '';
            $ruleId = is_string($rawFlexRule['id'] ?? null) ? trim($rawFlexRule['id']) : '';
            if (str_contains($ruleId, '__INDEX__')) {
                $ruleId = '';
            }
            $fixedWeekday = is_scalar($rawFlexRule['fixed_weekday'] ?? null) ? trim((string) $rawFlexRule['fixed_weekday']) : '3';
            $daysPerWeek = is_scalar($rawFlexRule['days_per_week'] ?? null) ? trim((string) $rawFlexRule['days_per_week']) : '1';
            $allowedWeekdays = [];
            if (is_array($rawFlexRule['allowed_weekdays'] ?? null)) {
                foreach ($rawFlexRule['allowed_weekdays'] as $rawDay) {
                    if (is_scalar($rawDay) && preg_match('/^[1-5]$/', (string) $rawDay)) {
                        $allowedWeekdays[] = (int) $rawDay;
                    }
                }
            }
            $hasRuleType = is_string($rawFlexRule['type'] ?? null) && trim($rawFlexRule['type']) !== '';
            if (!$hasRuleType && $ruleLabel === '' && $allowedWeekdays === [] && $ruleId === '') {
                continue;
            }
            $flextimeRules[] = [
                'id' => $ruleId !== '' ? $ruleId : sprintf('rule-%d', is_int($ruleIdx) ? $ruleIdx + 1 : count($flextimeRules) + 1),
                'type' => $ruleType,
                'label' => $ruleLabel,
                'fixed_weekday' => $fixedWeekday,
                'allowed_weekdays' => $allowedWeekdays,
                'days_per_week' => $daysPerWeek,
            ];
        }

        $rawDefaultFixed = $request->request->all('default_fixed_weekday_hours');
        $defaultFixedWeekdayHours = [];
        for ($d = 1; $d <= 5; ++$d) {
            $val = $rawDefaultFixed[$d] ?? $rawDefaultFixed[(string) $d] ?? '';
            $defaultFixedWeekdayHours[$d] = is_string($val) ? trim($val) : '';
        }

        $rawDefaultMode = trim($request->request->getString('default_distribution_mode', DailyDistributionMode::Even->value));
        $parsedDefaultMode = DailyDistributionMode::tryFrom($rawDefaultMode);
        $defaultDistributionModeValue = $parsedDefaultMode !== null
            ? $parsedDefaultMode->value
            : DailyDistributionMode::Even->value;

        $hasSpecialistFlagSubmitted = $request->request->has('counts_as_qualified_specialist_present');
        $countsAsQualified = $hasSpecialistFlagSubmitted
            ? $request->request->getBoolean('counts_as_qualified_specialist', false)
            : null;

        return [
            'display_name' => trim($request->request->getString('display_name')),
            'short_name' => trim($request->request->getString('short_name')),
            'personnel_number' => trim($request->request->getString('personnel_number')),
            'area_id' => trim($request->request->getString('area_id')),
            'qualification' => trim($request->request->getString('qualification', StaffQualification::Fachkraft->value)),
            'education_status' => trim($request->request->getString('education_status')),
            'education_specialization' => trim($request->request->getString('education_specialization')),
            'qualifications' => $qualifications,
            'counts_as_qualified_specialist' => $countsAsQualified,
            'is_key_holder' => $request->request->getBoolean('is_key_holder', false),
            'secondary_area_ids' => $secondaryAreaIds,
            'is_minor' => $request->request->getBoolean('is_minor', false),
            'birth_date' => $canManageSensitiveData ? trim($request->request->getString('birth_date')) : '',
            'entry_date' => trim($request->request->getString('entry_date')),
            'exit_date' => trim($request->request->getString('exit_date')),
            'contract_end_date' => $canManageSensitiveData ? trim($request->request->getString('contract_end_date')) : '',
            'probation_end_date' => $canManageSensitiveData ? trim($request->request->getString('probation_end_date')) : '',
            'weekly_work_days' => trim($request->request->getString('weekly_work_days')),
            'weekly_hours' => trim($request->request->getString('weekly_hours')),
            'default_distribution_mode' => $defaultDistributionModeValue,
            'default_fixed_weekday_hours' => $defaultFixedWeekdayHours,
            'default_flexible_pool' => trim($request->request->getString('default_flexible_pool')),
            'annual_leave_days' => trim($request->request->getString('annual_leave_days', '0')),
            'additional_leave_days' => $canManageSensitiveData ? trim($request->request->getString('additional_leave_days', '0')) : '0',
            'carryover_leave_days' => trim($request->request->getString('carryover_leave_days', '0')),
            'overtime_carryover_minutes' => trim($request->request->getString('overtime_carryover_minutes', '0')),
            'azv_days' => $request->request->has('azv_days')
                ? trim($request->request->getString('azv_days', '0'))
                : ($existing !== null ? (string) $existing->azvDays : '0.0'),
            'regeneration_days' => $request->request->has('regeneration_days')
                ? trim($request->request->getString('regeneration_days', '0'))
                : ($existing !== null ? (string) $existing->regenerationDays : '0.0'),
            'is_active' => $request->request->getBoolean('is_active', false),
            'is_scheduled_in_roster' => $request->request->has('is_scheduled_in_roster_present')
                ? $request->request->getBoolean('is_scheduled_in_roster', false)
                : ($request->request->has('is_scheduled_in_roster')
                    ? $request->request->getBoolean('is_scheduled_in_roster', true)
                    : ($existing->isScheduledInRoster ?? true)),
            'contract_phases' => $contractPhases,
            'non_facility_enabled' => $request->request->getBoolean('non_facility_enabled', false),
            'non_facility_mode' => trim($request->request->getString('non_facility_mode', NonFacilityDayMode::Fixed->value)),
            'non_facility_kind' => trim($request->request->getString('non_facility_kind', NonFacilityDayKind::Frei->value)),
            'non_facility_label' => trim($request->request->getString('non_facility_label', 'Frei')),
            'non_facility_external_hours' => trim($request->request->getString('non_facility_external_hours')),
            'non_facility_days_per_week' => trim($request->request->getString('non_facility_days_per_week', '1')),
            'non_facility_fixed_weekdays' => $fixedWeekdays,
            'non_facility_candidate_weekdays' => $candidateWeekdays,
            'flextime_mode' => trim($request->request->getString('flextime_mode', FlextimeMode::FixedSchedule->value)),
            'flextime_rules' => $flextimeRules,
            'remote_work_allowed' => $request->request->getBoolean('remote_work_allowed', false),
            'kita_roles' => $kitaRoles,
            'inactive_periods' => $inactivePeriods,
            'create_account' => trim($request->request->getString('create_account', '0')) === '1' ? '1' : '0',
            'account_role' => trim($request->request->getString('account_role', UserRole::Mitarbeiter->value)),
            'account_display_name' => trim($request->request->getString('account_display_name')),
            'account_email_mode' => trim($request->request->getString('account_email_mode', 'real')) === 'fictional' ? 'fictional' : 'real',
            'account_email' => trim($request->request->getString('account_email')),
        ];
    }

    /**
     * @param array<string, mixed> $formValues
     *
     * @return array{0: DailyDistributionMode, 1: array<int, float>, 2: list<float>}
     */
    private function parseDefaultWeekdayProfile(array $formValues): array
    {
        $rawMode = is_string($formValues['default_distribution_mode'] ?? null)
            ? $formValues['default_distribution_mode']
            : DailyDistributionMode::Even->value;
        $mode = DailyDistributionMode::tryFrom($rawMode) ?? DailyDistributionMode::Even;

        if ($mode === DailyDistributionMode::CustomFixed) {
            $fixedHours = [];
            $rawFixed = is_array($formValues['default_fixed_weekday_hours'] ?? null)
                ? $formValues['default_fixed_weekday_hours']
                : [];
            for ($d = 1; $d <= 5; ++$d) {
                $rawVal = is_string($rawFixed[$d] ?? null) ? trim($rawFixed[$d]) : '';
                if ($rawVal !== '') {
                    $fixedHours[$d] = $this->parseFloatField($rawVal, sprintf('Individuelles Tagessoll Tag %d', $d));
                }
            }

            return [DailyDistributionMode::CustomFixed, $fixedHours, []];
        }

        if ($mode === DailyDistributionMode::CustomFlexiblePool) {
            $rawPool = is_string($formValues['default_flexible_pool'] ?? null) ? trim($formValues['default_flexible_pool']) : '';

            return [DailyDistributionMode::CustomFlexiblePool, [], $this->parseFlexibleHourPool($rawPool)];
        }

        return [DailyDistributionMode::Even, [], []];
    }

    /**
     * Parses a comma/semicolon/whitespace-separated list of daily hour packages,
     * supporting both dot decimals ("8, 8, 8, 8, 7.5") and German comma decimals
     * ("8; 8; 8; 8; 7,5" or "8, 8, 8, 8, 7,5").
     *
     * @return list<float>
     */
    private function parseFlexibleHourPool(string $rawPool): array
    {
        $trimmedPool = trim($rawPool);
        if ($trimmedPool === '') {
            return [];
        }

        $parts = preg_split('/\s*;\s*|\s*,\s+|\s+/', $trimmedPool) ?: [];
        if (count($parts) === 1 && preg_match('/^\d+(?:\.\d+)?(?:,\d+(?:\.\d+)?){2,}$/', $parts[0])) {
            $parts = explode(',', $parts[0]);
        }

        $pool = [];
        foreach ($parts as $part) {
            $trimmed = trim($part, " \t\n\r\0\x0B,;");
            if ($trimmed !== '') {
                $pool[] = $this->parseFloatField($trimmed, 'Flexibles Tagesstunden-Kontingent');
            }
        }

        return $pool;
    }

    private function parseOptionalEducationStatus(string $raw): ?EducationStatus
    {
        if ($raw === '') {
            return null;
        }

        $status = EducationStatus::tryFrom($raw);
        if ($status === null) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Bildungsstand "%s".', $raw));
        }

        return $status;
    }

    /**
     * @param list<array<string, mixed>> $rawPhases
     *
     * @return list<ContractPhaseRecord>
     */
    private function parseContractPhases(array $rawPhases): array
    {
        $phases = [];
        foreach ($rawPhases as $phase) {
            $modeRaw = is_string($phase['distribution_mode'] ?? null) ? $phase['distribution_mode'] : DailyDistributionMode::Even->value;
            $mode = DailyDistributionMode::tryFrom($modeRaw);
            if ($mode === null) {
                throw new \InvalidArgumentException(sprintf('Ungueltiger Verteilungsmodus "%s".', $modeRaw));
            }

            $fixedHours = [];
            if ($mode === DailyDistributionMode::CustomFixed && is_array($phase['fixed_weekday_hours'] ?? null)) {
                for ($d = 1; $d <= 5; ++$d) {
                    $rawH = is_string($phase['fixed_weekday_hours'][$d] ?? null) ? trim($phase['fixed_weekday_hours'][$d]) : '';
                    if ($rawH !== '') {
                        $fixedHours[$d] = $this->parseFloatField($rawH, sprintf('Feste Tagesstunden Tag %d', $d));
                    }
                }
            }

            $pool = [];
            if ($mode === DailyDistributionMode::CustomFlexiblePool) {
                $rawPool = is_string($phase['flexible_pool'] ?? null) ? trim($phase['flexible_pool']) : '';
                $pool = $this->parseFlexibleHourPool($rawPool);
            }

            $phases[] = new ContractPhaseRecord(
                validFrom: is_string($phase['valid_from'] ?? null) ? $phase['valid_from'] : '',
                validTo: is_string($phase['valid_to'] ?? null) ? $phase['valid_to'] : '',
                weeklyHours: $this->parseFloatField(is_string($phase['weekly_hours'] ?? null) ? $phase['weekly_hours'] : '', 'Vertragsphase Wochenstunden'),
                weeklyWorkDays: $this->parseIntField(is_string($phase['weekly_work_days'] ?? null) ? $phase['weekly_work_days'] : '', 'Vertragsphase Wochenarbeitstage'),
                distributionMode: $mode,
                fixedWeekdayHours: $fixedHours,
                flexibleDailyHourPool: $pool,
            );
        }

        return $phases;
    }

    /**
     * @param array<string, mixed> $formValues
     */
    private function parseNonFacilityDayRule(array $formValues): ?NonFacilityDayRuleRecord
    {
        if (empty($formValues['non_facility_enabled'])) {
            return null;
        }

        $modeRaw = is_string($formValues['non_facility_mode'] ?? null) ? $formValues['non_facility_mode'] : NonFacilityDayMode::Fixed->value;
        $mode = NonFacilityDayMode::tryFrom($modeRaw);
        if ($mode === null) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Modus fuer Nicht-Einrichtungstag "%s".', $modeRaw));
        }

        $kindRaw = is_string($formValues['non_facility_kind'] ?? null) ? $formValues['non_facility_kind'] : NonFacilityDayKind::Frei->value;
        $kind = NonFacilityDayKind::tryFrom($kindRaw);
        if ($kind === null) {
            throw new \InvalidArgumentException(sprintf('Ungueltige Art fuer Nicht-Einrichtungstag "%s".', $kindRaw));
        }

        $externalHoursRaw = is_string($formValues['non_facility_external_hours'] ?? null) ? trim($formValues['non_facility_external_hours']) : '';
        $externalHours = ($kind === NonFacilityDayKind::ExternalWorkDay && $externalHoursRaw !== '')
            ? $this->parseFloatField($externalHoursRaw, 'Stunden fuer externen Arbeitstag')
            : null;

        /** @var list<int> $fixedWeekdays */
        $fixedWeekdays = is_array($formValues['non_facility_fixed_weekdays'] ?? null) ? $formValues['non_facility_fixed_weekdays'] : [];
        /** @var list<int> $candidateWeekdays */
        $candidateWeekdays = is_array($formValues['non_facility_candidate_weekdays'] ?? null) ? $formValues['non_facility_candidate_weekdays'] : [];

        return new NonFacilityDayRuleRecord(
            mode: $mode,
            kind: $kind,
            label: is_string($formValues['non_facility_label'] ?? null) ? $formValues['non_facility_label'] : 'Frei',
            externalWorkHours: $externalHours,
            fixedWeekdays: $fixedWeekdays,
            candidateWeekdays: $candidateWeekdays,
            daysPerWeek: $this->parseIntField(is_string($formValues['non_facility_days_per_week'] ?? null) ? $formValues['non_facility_days_per_week'] : '1', 'Nicht-Einrichtungstage pro Woche'),
        );
    }

    /**
     * @param array<string, mixed> $formValues
     */
    private function parseFlextimeConfig(array $formValues): FlextimeConfig
    {
        $rawMode = is_string($formValues['flextime_mode'] ?? null) ? trim($formValues['flextime_mode']) : FlextimeMode::FixedSchedule->value;
        $mode = FlextimeMode::tryFrom($rawMode);
        if ($mode === null) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Arbeitszeit- / Gleitzeit-Modus "%s".', $rawMode));
        }

        if ($mode !== FlextimeMode::HybridFlextime) {
            return new FlextimeConfig($mode, []);
        }

        $rawRules = is_array($formValues['flextime_rules'] ?? null) ? $formValues['flextime_rules'] : [];
        $rules = [];
        $seenIds = [];
        $counter = 0;

        foreach ($rawRules as $rawRule) {
            if (!is_array($rawRule)) {
                continue;
            }
            ++$counter;
            $rawType = is_string($rawRule['type'] ?? null) ? trim($rawRule['type']) : FlextimeDayRuleType::FixedWeekday->value;
            $type = FlextimeDayRuleType::tryFrom($rawType);
            if ($type === null) {
                throw new \InvalidArgumentException(sprintf('Ungueltiger Gleitzeit-Baustein-Typ "%s".', $rawType));
            }

            $rawId = is_string($rawRule['id'] ?? null) ? trim($rawRule['id']) : '';
            if (str_contains($rawId, '__INDEX__')) {
                $rawId = '';
            }
            $id = $rawId !== '' ? $rawId : sprintf('rule-%d', $counter);
            while (isset($seenIds[$id])) {
                $id = sprintf('rule-%d-%d', $counter, count($seenIds) + 1);
            }
            $seenIds[$id] = true;

            $label = is_string($rawRule['label'] ?? null) ? trim($rawRule['label']) : '';

            if ($type === FlextimeDayRuleType::FixedWeekday) {
                $fixedWeekdayRaw = is_scalar($rawRule['fixed_weekday'] ?? null) ? trim((string) $rawRule['fixed_weekday']) : '';
                $fixedWeekday = $this->parseIntField($fixedWeekdayRaw, 'Fester Gleitzeit-Wochentag');
                $rules[] = FlextimeDayRule::fixed($id, $fixedWeekday, $label);
            } else {
                /** @var list<int> $allowedWeekdays */
                $allowedWeekdays = is_array($rawRule['allowed_weekdays'] ?? null) ? $rawRule['allowed_weekdays'] : [];
                $daysPerWeekRaw = is_scalar($rawRule['days_per_week'] ?? null) ? trim((string) $rawRule['days_per_week']) : '1';
                $daysPerWeek = $this->parseIntField($daysPerWeekRaw, 'Flexible Gleitzeittage pro Woche');
                $rules[] = FlextimeDayRule::flexible($id, $allowedWeekdays, $daysPerWeek, $label);
            }
        }

        return FlextimeConfig::hybrid($rules);
    }

    /**
     * @param list<array{code: string, specialization: string}>                                 $rawQualifications
     * @param list<array{code: string, label: string, defaultSpecialist: bool, isCustom: bool}> $qualificationOptions
     *
     * @return list<StaffQualificationAssignmentRecord>
     */
    private function parseQualifications(array $rawQualifications, array $qualificationOptions): array
    {
        $optionsByCode = [];
        foreach ($qualificationOptions as $opt) {
            $optionsByCode[$opt['code']] = $opt;
        }

        $result = [];
        foreach ($rawQualifications as $row) {
            $code = trim($row['code']);
            if ($code === '') {
                continue;
            }
            if (!isset($optionsByCode[$code])) {
                throw new \InvalidArgumentException(sprintf('Ungueltige Qualifikation "%s".', $code));
            }

            $opt = $optionsByCode[$code];
            $specialization = trim($row['specialization']);
            $result[] = new StaffQualificationAssignmentRecord(
                code: $opt['code'],
                label: $opt['label'],
                specialization: $specialization !== '' ? $specialization : null,
                countsAsQualifiedSpecialist: $opt['defaultSpecialist'],
            );
        }

        return $result;
    }

    /**
     * @param list<StaffQualificationAssignmentRecord> $qualifications
     *
     * @return array{0: ?EducationStatus, 1: ?string, 2: StaffQualification}
     */
    private function deriveLegacyQualificationFields(
        array $qualifications,
        string $rawEducationStatus,
        string $rawEducationSpecialization,
        string $rawLegacyQualification,
    ): array {
        if ($qualifications !== []) {
            $primaryEducationStatus = null;
            foreach ($qualifications as $assignment) {
                $matched = EducationStatus::tryFrom($assignment->code);
                if ($matched !== null) {
                    $primaryEducationStatus = $matched;
                    break;
                }
            }
            $primaryEducationStatus ??= EducationStatus::Sonstige;

            $primarySpecialization = $qualifications[0]->specialization;
            $legacyQualification = $primaryEducationStatus->toLegacyQualification();

            return [$primaryEducationStatus, $primarySpecialization, $legacyQualification];
        }

        $educationStatus = $this->parseOptionalEducationStatus($rawEducationStatus);
        $qualification = $educationStatus?->toLegacyQualification() ?? $this->parseQualification($rawLegacyQualification);
        $specialization = $rawEducationSpecialization !== '' ? $rawEducationSpecialization : null;

        return [$educationStatus, $specialization, $qualification];
    }

    /**
     * @param list<array{code: string, valid_until: string}>           $rawKitaRoles
     * @param list<array{code: string, label: string, isCustom: bool}> $kitaRoleOptions
     *
     * @return list<KitaRoleAssignmentRecord>
     */
    private function parseKitaRoles(array $rawKitaRoles, array $kitaRoleOptions): array
    {
        $optionsByCode = [];
        foreach ($kitaRoleOptions as $opt) {
            $optionsByCode[$opt['code']] = $opt;
        }

        $roles = [];
        foreach ($rawKitaRoles as $entry) {
            $code = trim($entry['code']);
            if ($code === '') {
                continue;
            }
            if (!isset($optionsByCode[$code])) {
                throw new \InvalidArgumentException(sprintf('Ungueltige Kita-Zusatzfunktion "%s".', $code));
            }
            $opt = $optionsByCode[$code];
            $roles[] = new KitaRoleAssignmentRecord(
                role: $opt['code'],
                validUntil: $entry['valid_until'] !== '' ? $entry['valid_until'] : null,
                roleLabel: $opt['label'],
            );
        }

        return $roles;
    }

    /**
     * @param list<array{type: string, from_date: string, to_date: string, note: string}> $rawPeriods
     *
     * @return list<InactivePeriodRecord>
     */
    private function parseInactivePeriods(array $rawPeriods): array
    {
        $periods = [];
        foreach ($rawPeriods as $raw) {
            $type = InactivePeriodType::tryFrom($raw['type']);
            if ($type === null || $type === InactivePeriodType::Deaktiviert) {
                throw new \InvalidArgumentException(sprintf('Ungueltiger Typ fuer ruhende Phase "%s".', $raw['type']));
            }
            $periods[] = new InactivePeriodRecord(
                type: $type,
                fromDate: $raw['from_date'],
                toDate: $raw['to_date'],
                note: $raw['note'] !== '' ? $raw['note'] : null,
            );
        }

        return $periods;
    }

    private function parseQualification(string $raw): StaffQualification
    {
        $qualification = StaffQualification::tryFrom($raw);
        if ($qualification === null) {
            throw new \InvalidArgumentException(sprintf('Ungueltige Qualifikation "%s".', $raw));
        }

        return $qualification;
    }

    /**
     * @param list<string> $rawIds
     *
     * @return list<AreaId>
     */
    private function parseSecondaryAreaIds(array $rawIds): array
    {
        $result = [];
        foreach ($rawIds as $rawId) {
            $result[] = AreaId::fromString($rawId);
        }

        return $result;
    }

    private function parseIntField(string $rawValue, string $label): int
    {
        if (!preg_match('/^-?\d+$/', $rawValue)) {
            throw new \InvalidArgumentException(sprintf('%s muss eine ganze Zahl sein.', $label));
        }

        return (int) $rawValue;
    }

    private function parseFloatField(string $rawValue, string $label): float
    {
        $normalized = str_replace(',', '.', $rawValue);
        if (!is_numeric($normalized)) {
            throw new \InvalidArgumentException(sprintf('%s muss eine gueltige Zahl sein.', $label));
        }

        return (float) $normalized;
    }

    private function isAreaRestrictedPlaner(AuthenticatedActorInterface $actor): bool
    {
        return $actor->highestRole() === UserRole::Planer && $actor->getAllowedAreaIds() !== [];
    }

    private function isAreaAllowedForActor(AuthenticatedActorInterface $actor, ?AreaId $areaId): bool
    {
        if (!$this->isAreaRestrictedPlaner($actor)) {
            return true;
        }

        if ($areaId === null) {
            return false;
        }

        foreach ($actor->getAllowedAreaIds() as $allowedAreaId) {
            if ($allowedAreaId->equals($areaId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     *
     * @return list<FacilityAreaSummary>
     */
    private function filterAreasForActor(AuthenticatedActorInterface $actor, array $areas): array
    {
        if (!$this->isAreaRestrictedPlaner($actor)) {
            return $areas;
        }

        return array_values(array_filter(
            $areas,
            fn (FacilityAreaSummary $area): bool => $this->isAreaAllowedForActor($actor, $area->id),
        ));
    }

    private function parseOptionalAreaId(string $raw): ?AreaId
    {
        try {
            return AreaId::fromString($raw);
        } catch (\InvalidArgumentException) {
            return null;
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

    private function parseStaffId(string $id): StaffId
    {
        try {
            return StaffId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Mitarbeiter-ID.', previous: $e);
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
