<?php

declare(strict_types=1);

namespace App\StaffManagement\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\StaffManagement\Application\DeleteStaffMember\DeleteStaffMemberCommand;
use App\StaffManagement\Application\DeleteStaffMember\DeleteStaffMemberHandler;
use App\StaffManagement\Application\ListStaffMembers\ListStaffMembersHandler;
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
        $canAccessWorkspace = $this->isGranted(Permission::FacilitySwitchStorageMode->value, $subject)
            || $canCreateStaff
            || $canEditStaff
            || $this->isGranted(Permission::ScheduleEdit->value, $subject);

        $canViewAutomation = $this->isGranted(Permission::ScheduleViewSensitive->value, $subject)
            || $actor->hasEffectivePermission(Permission::ScheduleEdit);

        return $this->render('staff/index.html.twig', [
            'facility' => $facility,
            'isFileZipMode' => $facility->storageMode === FacilityStorageMode::FileZip,
            'listResult' => $listResult,
            'canViewSchedule' => $this->isGranted(Permission::ScheduleViewPublic->value, $subject),
            'canViewAutomation' => $canViewAutomation,
            'canCreateStaff' => $canCreateStaff,
            'canEditStaff' => $canEditStaff,
            'canDeleteStaff' => $canDeleteStaff,
            'canManageStaff' => $canCreateStaff || $canEditStaff || $canDeleteStaff,
            'canAccessWorkspace' => $canAccessWorkspace,
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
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

        if (!$this->workspaceRepository->hasWorkspace($facility->id, $facility->planningYear)) {
            $this->addFlash('error', 'Bitte laden oder starten Sie zuerst einen Arbeitsbereich.');

            return $this->redirectToRoute('app_workspace_index', ['id' => $facility->id->toString()]);
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        $error = null;
        $formValues = [
            'display_name' => '',
            'personnel_number' => '',
            'area_id' => '',
            'qualification' => StaffQualification::Fachkraft->value,
            'is_key_holder' => false,
            'secondary_area_ids' => [],
            'is_minor' => false,
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'annual_leave_days' => '30.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'azv_days' => '0.0',
            'regeneration_days' => '0.0',
            'is_active' => true,
        ];

        if ($request->isMethod('POST')) {
            $this->assertValidCsrfToken('staff_create_'.$facility->id->toString(), $request->request->getString('_token'));

            $formValues = $this->extractFormValues($request);

            try {
                $this->createHandler->handle(new CreateStaffMemberCommand(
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
                    qualification: $this->parseQualification($formValues['qualification']),
                    isKeyHolder: $formValues['is_key_holder'],
                    secondaryAreaIds: $this->parseSecondaryAreaIds($formValues['secondary_area_ids']),
                ));

                $this->addFlash('success', 'Mitarbeiter wurde angelegt.');

                return $this->redirectToRoute('app_staff_index', ['id' => $facility->id->toString()]);
            } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
                $error = $exception->getMessage();
            }
        }

        return $this->render('staff/form.html.twig', [
            'facility' => $facility,
            'areas' => $areas,
            'qualifications' => StaffQualification::cases(),
            'isEdit' => false,
            'staffId' => null,
            'error' => $error,
            'formValues' => $formValues,
            'csrfTokenId' => 'staff_create_'.$facility->id->toString(),
        ]);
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
            $this->addFlash('error', 'Bitte laden oder starten Sie zuerst einen Arbeitsbereich.');

            return $this->redirectToRoute('app_workspace_index', ['id' => $facility->id->toString()]);
        }

        $existing = $this->findStaffInSnapshot($snapshot->staffMembers, $parsedStaffId);
        if ($existing === null) {
            throw new NotFoundHttpException('Mitarbeiter wurde nicht gefunden.');
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        $error = null;
        $formValues = [
            'display_name' => $existing->displayName,
            'personnel_number' => $existing->personnelNumber ?? '',
            'area_id' => $existing->areaId?->toString() ?? '',
            'qualification' => $existing->qualification->value,
            'is_key_holder' => $existing->isKeyHolder,
            'secondary_area_ids' => array_map(
                static fn (AreaId $areaId): string => $areaId->toString(),
                $existing->secondaryAreaIds,
            ),
            'is_minor' => $existing->isMinor,
            'weekly_work_days' => (string) $existing->weeklyWorkDays,
            'weekly_hours' => (string) $existing->weeklyHours,
            'annual_leave_days' => (string) $existing->annualLeaveDays,
            'carryover_leave_days' => (string) $existing->carryoverLeaveDays,
            'overtime_carryover_minutes' => (string) $existing->overtimeCarryoverMinutes,
            'azv_days' => (string) $existing->azvDays,
            'regeneration_days' => (string) $existing->regenerationDays,
            'is_active' => $existing->isActive,
        ];

        if ($request->isMethod('POST')) {
            $this->assertValidCsrfToken('staff_edit_'.$parsedStaffId->toString(), $request->request->getString('_token'));

            $formValues = $this->extractFormValues($request);

            try {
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
                    qualification: $this->parseQualification($formValues['qualification']),
                    isKeyHolder: $formValues['is_key_holder'],
                    secondaryAreaIds: $this->parseSecondaryAreaIds($formValues['secondary_area_ids']),
                ));

                $this->addFlash('success', 'Mitarbeiterdaten wurden gespeichert.');

                return $this->redirectToRoute('app_staff_index', ['id' => $facility->id->toString()]);
            } catch (StaffMemberNotFoundException) {
                throw new NotFoundHttpException('Mitarbeiter wurde nicht gefunden.');
            } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
                $error = $exception->getMessage();
            }
        }

        return $this->render('staff/form.html.twig', [
            'facility' => $facility,
            'areas' => $areas,
            'qualifications' => StaffQualification::cases(),
            'isEdit' => true,
            'staffId' => $parsedStaffId->toString(),
            'error' => $error,
            'formValues' => $formValues,
            'csrfTokenId' => 'staff_edit_'.$parsedStaffId->toString(),
        ]);
    }

    #[Route('/facilities/{id}/staff/{staffId}/toggle-active', name: 'app_staff_toggle_active', methods: ['POST'])]
    public function toggleActive(string $id, string $staffId, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $this->denyAccessUnlessGranted(Permission::StaffEdit->value, FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId));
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
        } catch (StaffMemberNotFoundException) {
            throw new NotFoundHttpException('Mitarbeiter wurde nicht gefunden.');
        } catch (WorkspaceNotLoadedException $exception) {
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
        } catch (StaffMemberNotFoundException) {
            throw new NotFoundHttpException('Mitarbeiter wurde nicht gefunden.');
        } catch (WorkspaceNotLoadedException $exception) {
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
     * @return array{
     *     display_name: string,
     *     personnel_number: string,
     *     area_id: string,
     *     qualification: string,
     *     is_key_holder: bool,
     *     secondary_area_ids: list<string>,
     *     is_minor: bool,
     *     weekly_work_days: string,
     *     weekly_hours: string,
     *     annual_leave_days: string,
     *     carryover_leave_days: string,
     *     overtime_carryover_minutes: string,
     *     azv_days: string,
     *     regeneration_days: string,
     *     is_active: bool,
     * }
     */
    private function extractFormValues(Request $request): array
    {
        $rawSecondary = $request->request->all('secondary_area_ids');
        $secondaryAreaIds = [];
        foreach ($rawSecondary as $rawValue) {
            if (is_string($rawValue) && trim($rawValue) !== '') {
                $secondaryAreaIds[] = trim($rawValue);
            }
        }

        return [
            'display_name' => trim($request->request->getString('display_name')),
            'personnel_number' => trim($request->request->getString('personnel_number')),
            'area_id' => trim($request->request->getString('area_id')),
            'qualification' => trim($request->request->getString('qualification', StaffQualification::Fachkraft->value)),
            'is_key_holder' => $request->request->getBoolean('is_key_holder', false),
            'secondary_area_ids' => $secondaryAreaIds,
            'is_minor' => $request->request->getBoolean('is_minor', false),
            'weekly_work_days' => trim($request->request->getString('weekly_work_days')),
            'weekly_hours' => trim($request->request->getString('weekly_hours')),
            'annual_leave_days' => trim($request->request->getString('annual_leave_days', '0')),
            'carryover_leave_days' => trim($request->request->getString('carryover_leave_days', '0')),
            'overtime_carryover_minutes' => trim($request->request->getString('overtime_carryover_minutes', '0')),
            'azv_days' => trim($request->request->getString('azv_days', '0')),
            'regeneration_days' => trim($request->request->getString('regeneration_days', '0')),
            'is_active' => $request->request->getBoolean('is_active', false),
        ];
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

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.');
        }
    }

    private function parseStaffId(string $id): StaffId
    {
        try {
            return StaffId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Mitarbeiter-ID.');
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
