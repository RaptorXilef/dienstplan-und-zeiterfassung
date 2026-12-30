<?php

declare(strict_types=1);

namespace App\Reporting\Application\EmployeePeriodSchedule;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Reporting\Application\Projection\AnnualWorkspaceProjectionService;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\Projection\ProjectedDay;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\ReportingStaffNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\StaffId;

final readonly class BuildEmployeePeriodScheduleHandler
{
    private const int MAX_PERIOD_DAYS = 366;

    /** @var array<int, string> */
    private const array WEEKDAY_SHORT = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ClockInterface $clock,
        private AnnualWorkspaceProjectionService $projectionService = new AnnualWorkspaceProjectionService(),
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
    ) {
    }

    public function handle(BuildEmployeePeriodScheduleQuery $query): EmployeePeriodScheduleView
    {
        $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
        $hasFacilityAccess = $this->accessPolicy->canAccessFacility($query->actor, $query->facilityId, $facility?->carrierId);
        $hasPersonalHomeAccess = !$hasFacilityAccess
            && $this->accessPolicy->canAccessPersonalHomeFacility($query->actor, $query->facilityId, $facility?->carrierId)
            && $this->accessPolicy->isOwnStaff($query->actor, $query->staffId);
        if (!$hasFacilityAccess && !$hasPersonalHomeAccess) {
            throw new ReportingAccessDeniedException('Kein Zugriff auf diese Einrichtung.');
        }

        if ($facility === null) {
            throw ReportingFacilityNotFoundException::forId($query->facilityId);
        }

        [$from, $to, $activePreset] = $this->resolvePeriodRange($query, (int) $this->clock->today()->format('Y'));
        $primaryYear = $query->year ?? (int) $from->format('Y');

        $areas = $this->facilityDirectory->findAreasByFacilityId($query->facilityId);
        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $snapshot = $resolver->resolveForYear($facility, $areas, $primaryYear);
        $isDirty = $this->workspaceRepository->isDirty($query->facilityId, $primaryYear);

        if ($snapshot === null) {
            // Check basic staff-level permission for Mitarbeiter even when workspace is not loaded
            if ($query->actor->getLinkedStaffId() !== null
                && !$this->accessPolicy->canViewSensitiveReports($query->actor, $query->facilityId, $facility->carrierId)
                && !$this->accessPolicy->isOwnStaff($query->actor, $query->staffId)
                && $query->actor->highestRole()->value === 'ROLE_MITARBEITER'
            ) {
                throw new ReportingAccessDeniedException('Kein Zugriff auf den Dienstplan anderer Mitarbeitender.');
            }

            return new EmployeePeriodScheduleView(
                facilityId: $facility->id->toString(),
                facilityName: $facility->name,
                workspaceLoaded: false,
                isDirty: false,
                staffId: $query->staffId->toString(),
                staffDisplayName: '',
                areaName: null,
                planningYear: $primaryYear,
                fromIso: $from->format('Y-m-d'),
                toIso: $to->format('Y-m-d'),
                periodRangeLabel: sprintf('%s - %s', $from->format('d.m.Y'), $to->format('d.m.Y')),
                activePreset: $activePreset,
                canViewHoursColumns: true,
                totalBreakMinutes: 0,
                totalNetMinutes: 0,
                totalNetFormatted: '00:00',
                weekGroups: [],
                selectableStaff: [],
            );
        }

        $staff = $this->findStaff($snapshot->staffMembers, $query->staffId);
        if ($staff === null) {
            throw ReportingStaffNotFoundException::forId($query->staffId);
        }

        if (!$this->accessPolicy->canViewEmployeePeriodSchedule($query->actor, $query->facilityId, $staff, $facility->carrierId)) {
            throw new ReportingAccessDeniedException('Kein Zugriff auf den Einzel-Dienstplan dieses Mitarbeiters.');
        }

        // Collect projected days across all ISO years spanned by [from, to]
        /** @var array<string, ProjectedDay> $daysByIsoDate */
        $daysByIsoDate = [];
        $areaName = null;

        $isoYears = array_values(array_unique([
            (int) $from->format('o'),
            (int) $to->format('o'),
            $primaryYear,
        ]));

        $publishedOnly = $query->actor->highestRole() === UserRole::Mitarbeiter;

        foreach ($isoYears as $isoYear) {
            $yearSnapshot = $isoYear === $primaryYear
                ? $snapshot
                : $resolver->resolveForYear($facility, $areas, $isoYear);

            if ($yearSnapshot === null) {
                continue;
            }

            $projection = $this->projectionService->project(
                $yearSnapshot,
                $areas,
                publishedOnly: $publishedOnly,
                scheduleCodeCatalog: $facility->effectiveScheduleCodeCatalog($yearSnapshot->scheduleCodeTemplates),
            );
            $employeeProjection = $projection->findEmployee($query->staffId);
            if ($employeeProjection === null) {
                continue;
            }

            if ($isoYear === $primaryYear || $areaName === null) {
                $areaName = $employeeProjection->areaName;
            }

            foreach ($employeeProjection->daysByIsoDate as $isoDate => $projectedDay) {
                $daysByIsoDate[$isoDate] = $projectedDay;
            }
        }

        /** @var array<string, list<EmployeePeriodDayView>> $daysGroupedByWeekKey */
        $daysGroupedByWeekKey = [];
        /** @var array<string, IsoWeek> $weekMetaByKey */
        $weekMetaByKey = [];

        $cursor = $from;
        while ($cursor <= $to) {
            $dayOfWeek = (int) $cursor->format('N');
            $isoDate = $cursor->format('Y-m-d');
            $projected = $daysByIsoDate[$isoDate] ?? null;

            if ($dayOfWeek <= 5 || ($projected !== null && $projected->hasAnyEntry)) {
                $isoWeek = IsoWeek::fromDate($cursor);
                $weekKey = $isoWeek->format();
                $weekMetaByKey[$weekKey] = $isoWeek;

                $daysGroupedByWeekKey[$weekKey][] = new EmployeePeriodDayView(
                    isoDate: $isoDate,
                    dateLabel: $cursor->format('d.m.Y'),
                    weekdayShort: self::WEEKDAY_SHORT[$dayOfWeek],
                    dayOfWeek: $dayOfWeek,
                    block1Formatted: $this->formatBlock($projected?->block1),
                    block2Formatted: $this->formatBlock($projected?->block2),
                    note: $projected !== null ? $projected->expandedScheduleNote : '',
                    breakMinutes: $projected !== null ? $projected->breakMinutes : 0,
                    netMinutes: $projected !== null ? $projected->netTime->toInt() : 0,
                    netFormatted: $projected !== null ? $projected->netTime->format() : '00:00',
                    hasEntry: $projected !== null && $projected->hasAnyEntry,
                );
            }

            $cursor = $cursor->modify('+1 day');
        }

        $totalBreakMinutes = 0;
        $totalNetMinutes = 0;
        /** @var list<EmployeePeriodWeekGroupView> $weekGroups */
        $weekGroups = [];

        foreach ($daysGroupedByWeekKey as $weekKey => $weekDays) {
            $isoWeek = $weekMetaByKey[$weekKey];
            $weeklyBreak = 0;
            $weeklyNet = 0;

            foreach ($weekDays as $dayView) {
                $weeklyBreak += $dayView->breakMinutes;
                $weeklyNet += $dayView->netMinutes;
            }

            $totalBreakMinutes += $weeklyBreak;
            $totalNetMinutes += $weeklyNet;

            $weekGroups[] = new EmployeePeriodWeekGroupView(
                isoYear: $isoWeek->year,
                weekNumber: $isoWeek->week,
                weekRangeLabel: sprintf('%s - %s', $isoWeek->monday()->format('d.m.Y'), $isoWeek->friday()->format('d.m.Y')),
                days: $weekDays,
                weeklyBreakMinutes: $weeklyBreak,
                weeklyNetMinutes: $weeklyNet,
                weeklyNetFormatted: Minutes::fromInt($weeklyNet)->format(),
            );
        }

        $selectableStaff = [];
        foreach ($snapshot->staffMembers as $member) {
            if ($this->accessPolicy->canViewEmployeePeriodSchedule($query->actor, $query->facilityId, $member, $facility->carrierId)) {
                $selectableStaff[] = [
                    'id' => $member->id->toString(),
                    'displayName' => $member->displayName,
                ];
            }
        }
        usort(
            $selectableStaff,
            static fn (array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']),
        );

        return new EmployeePeriodScheduleView(
            facilityId: $facility->id->toString(),
            facilityName: $facility->name,
            workspaceLoaded: true,
            isDirty: $isDirty,
            staffId: $staff->id->toString(),
            staffDisplayName: $staff->displayName,
            areaName: $areaName,
            planningYear: $primaryYear,
            fromIso: $from->format('Y-m-d'),
            toIso: $to->format('Y-m-d'),
            periodRangeLabel: sprintf('%s - %s', $from->format('d.m.Y'), $to->format('d.m.Y')),
            activePreset: $activePreset,
            canViewHoursColumns: true,
            totalBreakMinutes: $totalBreakMinutes,
            totalNetMinutes: $totalNetMinutes,
            totalNetFormatted: Minutes::fromInt($totalNetMinutes)->format(),
            weekGroups: $weekGroups,
            selectableStaff: $selectableStaff,
        );
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: ?string}
     */
    private function resolvePeriodRange(BuildEmployeePeriodScheduleQuery $query, int $facilityPlanningYear): array
    {
        $tz = new \DateTimeZone('UTC');

        if ($query->fromDate !== null && $query->toDate !== null && trim($query->fromDate) !== '' && trim($query->toDate) !== '') {
            $from = $this->parseDate($query->fromDate, $tz);
            $to = $this->parseDate($query->toDate, $tz);

            if ($from !== null && $to !== null) {
                if ($to < $from) {
                    [$from, $to] = [$to, $from];
                }

                $diffDays = (int) $from->diff($to)->format('%a');
                if ($diffDays > self::MAX_PERIOD_DAYS) {
                    $to = $from->modify(sprintf('+%d days', self::MAX_PERIOD_DAYS));
                }

                return [$from, $to, null];
            }
        }

        $today = $this->clock->today();
        $ref = $query->referenceDate !== null ? $this->parseDate($query->referenceDate, $tz) : null;
        if ($ref === null) {
            $year = $query->year ?? $facilityPlanningYear;
            if ((int) $today->format('Y') === $year) {
                $ref = new \DateTimeImmutable($today->format('Y-m-d').' 00:00:00', $tz);
            } else {
                $ref = new \DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year), $tz);
            }
        }

        $preset = $query->preset ?? BuildEmployeePeriodScheduleQuery::PRESET_MONTH;

        return match ($preset) {
            BuildEmployeePeriodScheduleQuery::PRESET_1W => $this->weekRange($ref, 1, BuildEmployeePeriodScheduleQuery::PRESET_1W),
            BuildEmployeePeriodScheduleQuery::PRESET_4W => $this->weekRange($ref, 4, BuildEmployeePeriodScheduleQuery::PRESET_4W),
            BuildEmployeePeriodScheduleQuery::PRESET_QUARTER => $this->quarterRange($ref),
            default => [
                new \DateTimeImmutable($ref->format('Y-m-01').' 00:00:00', $tz),
                new \DateTimeImmutable($ref->format('Y-m-t').' 00:00:00', $tz),
                BuildEmployeePeriodScheduleQuery::PRESET_MONTH,
            ],
        };
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: string}
     */
    private function weekRange(\DateTimeImmutable $ref, int $weeks, string $preset): array
    {
        $isoWeek = IsoWeek::fromDate($ref);
        $monday = $isoWeek->monday();
        $endFriday = $monday->modify(sprintf('+%d days', ($weeks * 7) - 3));

        return [$monday, $endFriday, $preset];
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable, 2: string}
     */
    private function quarterRange(\DateTimeImmutable $ref): array
    {
        $tz = $ref->getTimezone();
        $year = (int) $ref->format('Y');
        $month = (int) $ref->format('n');
        $quarterStartMonth = (intdiv($month - 1, 3) * 3) + 1;
        $quarterEndMonth = $quarterStartMonth + 2;

        $start = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $quarterStartMonth), $tz);
        $endMonthStart = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $quarterEndMonth), $tz);
        $end = new \DateTimeImmutable($endMonthStart->format('Y-m-t').' 00:00:00', $tz);

        return [$start, $end, BuildEmployeePeriodScheduleQuery::PRESET_QUARTER];
    }

    private function parseDate(string $value, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        $trimmed = trim($value);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, $tz);
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            return null;
        }

        return $parsed;
    }

    /**
     * @param list<StaffMemberRecord> $staffMembers
     */
    private function findStaff(array $staffMembers, StaffId $staffId): ?StaffMemberRecord
    {
        foreach ($staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }

    private function formatBlock(?ShiftBlockRecord $block): ?string
    {
        if ($block === null) {
            return null;
        }

        return sprintf('%02d:%02d - %02d:%02d', $block->startHour, $block->startMinute, $block->endHour, $block->endMinute);
    }
}
