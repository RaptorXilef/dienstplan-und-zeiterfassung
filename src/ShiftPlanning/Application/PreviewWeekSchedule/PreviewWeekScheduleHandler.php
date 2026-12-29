<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\PreviewWeekSchedule;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentLookupInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Application\MultiYearScheduleWorkspaceResolver;
use App\ShiftPlanning\Application\SaveWeekSchedule\EmployeeWeekInput;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\ScheduleViewPolicy;
use App\ShiftPlanning\Application\View\WeekScheduleView;
use App\ShiftPlanning\Application\WeekScheduleCalculatorService;

final readonly class PreviewWeekScheduleHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private WeekScheduleCalculatorService $calculatorService = new WeekScheduleCalculatorService(),
        private ScheduleViewPolicy $policy = new ScheduleViewPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private ?ClockInterface $clock = null,
        private ?StaffSecondmentLookupInterface $secondmentLookup = null,
    ) {
    }

    public function handle(PreviewWeekScheduleQuery $query): WeekScheduleView
    {
        $isoWeek = new IsoWeek($query->year, $query->weekNumber);

        if (!$this->policy->canEditAny($query->actor)) {
            throw new ScheduleAccessDeniedException('Keine Bearbeitungsberechtigung fuer die Live-Vorschau.');
        }

        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        if ($facility === null) {
            throw ScheduleFacilityNotFoundException::forId($query->facilityId);
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $currentCalendarYear = $this->clock !== null ? (int) $this->clock->now()->format('Y') : $query->year;
        $resolver = new MultiYearScheduleWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $resolved = $resolver->resolveForWeek($facility, $areas, $isoWeek, $currentCalendarYear);
        if ($resolved === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($query->facilityId, $query->year);
        }

        $snapshot = $resolved['snapshot'];

        /** @var array<string, StaffMemberRecord> $staffById */
        $staffById = [];
        foreach ($snapshot->staffMembers as $member) {
            $staffById[$member->id->toString()] = $member;
        }

        /** @var array<string, StaffMemberRecord> $secondedInStaffById */
        $secondedInStaffById = [];
        if ($this->secondmentLookup !== null) {
            $allDays = $isoWeek->allDays();
            $weekFromIso = $allDays[0]->format('Y-m-d');
            $weekToIso = $allDays[6]->format('Y-m-d');
            foreach ($this->secondmentLookup->findActiveForTargetFacilityInRange($facility->id, $weekFromIso, $weekToIso) as $sec) {
                if (isset($staffById[$sec->staffId]) || isset($secondedInStaffById[$sec->staffId])) {
                    continue;
                }
                $secondedInStaffById[$sec->staffId] = new StaffMemberRecord(
                    id: StaffId::fromString($sec->staffId),
                    displayName: 'Abgeordnete Fachkraft',
                    personnelNumber: null,
                    areaId: $sec->targetAreaId !== null ? AreaId::fromString($sec->targetAreaId) : null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 0.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 9999,
                    isActive: true,
                );
            }
        }

        $existingNotices = [];
        foreach ($snapshot->weeks as $weekRecord) {
            if ($weekRecord->weekNumber === $query->weekNumber) {
                $existingNotices = $weekRecord->facilityDayNotices;
                break;
            }
        }

        $effectiveNotices = $existingNotices;
        if ($query->facilityDayNotices !== null) {
            $normalizedNotices = [];
            foreach ($query->facilityDayNotices as $day => $notice) {
                if ($day < 1 || $day > 7) {
                    throw new ScheduleInputValidationException(sprintf('Ungueltiger Wochentag %d fuer Tagesinfo.', $day));
                }

                $trimmed = trim($notice);
                if ($trimmed !== '') {
                    $normalizedNotices[$day] = $trimmed;
                }
            }
            ksort($normalizedNotices);

            if ($normalizedNotices !== $existingNotices && !$this->policy->canEditFacilityNotices($query->actor)) {
                throw new ScheduleAccessDeniedException('Keine Berechtigung zum Aendern einrichtungsweiter Tagesinfos.');
            }

            if ($this->policy->canEditFacilityNotices($query->actor)) {
                $effectiveNotices = $normalizedNotices;
            }
        }

        /** @var array<string, EmployeeWeekInput> $overrideInputs */
        $overrideInputs = [];
        foreach ($query->employeeRows as $rowInput) {
            $staffIdString = $rowInput->staffId->toString();
            $staff = $staffById[$staffIdString] ?? $secondedInStaffById[$staffIdString] ?? null;
            if ($staff === null) {
                throw new ScheduleInputValidationException(sprintf('Unbekannter Mitarbeiter "%s".', $staffIdString));
            }

            if (!$this->policy->canEditStaffRow($query->actor, $staff)) {
                throw new ScheduleAccessDeniedException(sprintf('Keine Bearbeitungsberechtigung fuer "%s" in diesem Bereich.', $staff->displayName));
            }

            if ($rowInput->weeklyWorkDaysOverride !== null && ($rowInput->weeklyWorkDaysOverride < 1 || $rowInput->weeklyWorkDaysOverride > 5)) {
                throw new ScheduleInputValidationException(sprintf('%s: Wochenarbeitstage muessen zwischen 1 und 5 liegen.', $staff->displayName));
            }

            $overrideInputs[$staffIdString] = $rowInput;
        }

        return $this->calculatorService->calculateWeekView(
            facility: $facility,
            areas: $areas,
            snapshot: $snapshot,
            isoWeek: $isoWeek,
            actor: $query->actor,
            selectedAreaId: $query->filterAreaId,
            requestedDetailLevel: $query->requestedDetailLevel,
            isDirty: $resolved['isDirty'],
            overrideFacilityDayNotices: $effectiveNotices,
            overrideEmployeeInputs: $overrideInputs,
            snapshotsByYear: $resolved['snapshotsByYear'],
            availableYears: $resolved['availableYears'],
            requestedShowWeekend: $query->requestedShowWeekend,
            today: $this->clock?->today(),
            now: $this->clock?->now(),
        );
    }
}
