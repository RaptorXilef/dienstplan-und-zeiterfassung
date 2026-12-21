<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\TimeTracking\EmployeeUpcomingScheduleSummary;
use App\Contracts\TimeTracking\PlannedShiftForDay;
use App\Contracts\TimeTracking\PlannedShiftLookupInterface;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\NextPlannedShiftResolver;

final readonly class WorkspacePlannedShiftLookup implements PlannedShiftLookupInterface
{
    public function __construct(
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private NextPlannedShiftResolver $upcomingResolver = new NextPlannedShiftResolver(),
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
    ) {
    }

    public function findForEmployeeOnDate(
        FacilityId $facilityId,
        StaffId $staffId,
        string $dateIso,
    ): ?PlannedShiftForDay {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateIso, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $dateIso) {
            return null;
        }

        $dayOfWeek = (int) $date->format('N');

        $isoWeek = IsoWeek::fromDate($date);
        $snapshot = $this->workspaceRepository->load($facilityId, $isoWeek->year);
        if ($snapshot === null) {
            return null;
        }

        $staffMember = null;
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                $staffMember = $member;
                break;
            }
        }

        if ($staffMember !== null && $staffMember->flextimeConfig->isFullFlextime()) {
            return null;
        }

        foreach ($snapshot->weeks as $week) {
            if ($week->weekNumber !== $isoWeek->week) {
                continue;
            }

            $publishedWeek = $week->publishedAsWeekRecord();
            if ($publishedWeek === null) {
                return null;
            }

            foreach ($publishedWeek->employeeRows as $row) {
                if (!$row->staffId->equals($staffId)) {
                    continue;
                }

                $day = $row->days[$dayOfWeek] ?? null;
                if ($day === null || $day->block1 === null || $day->isFlextimeDay) {
                    return null;
                }

                if ($staffMember !== null && $this->employmentResolver->isFlextimeDayForEmployee($staffMember, $day, $date)) {
                    return null;
                }

                return new PlannedShiftForDay(
                    date: $dateIso,
                    block1StartHour: $day->block1->startHour,
                    block1StartMinute: $day->block1->startMinute,
                    block1EndHour: $day->block1->endHour,
                    block1EndMinute: $day->block1->endMinute,
                    block2StartHour: $day->block2?->startHour,
                    block2StartMinute: $day->block2?->startMinute,
                    block2EndHour: $day->block2?->endHour,
                    block2EndMinute: $day->block2?->endMinute,
                    dayNote: $day->dayNote,
                    additionalBlocks: array_map(
                        static fn (ShiftBlockRecord $extra): array => [
                            'startHour' => $extra->startHour,
                            'startMinute' => $extra->startMinute,
                            'endHour' => $extra->endHour,
                            'endMinute' => $extra->endMinute,
                        ],
                        $day->additionalBlocks,
                    ),
                );
            }
        }

        return null;
    }

    public function findUpcomingScheduleSummary(
        FacilityId $facilityId,
        StaffId $staffId,
        string $todayIso,
        bool $isYouth = false,
        BreakCalculationSetting $breakCalculationSetting = BreakCalculationSetting::MinuteExact,
        ?string $areaName = null,
        int $lookaheadDays = self::DEFAULT_LOOKAHEAD_DAYS,
    ): EmployeeUpcomingScheduleSummary {
        $todayDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $todayIso, new \DateTimeZone('UTC'));
        if ($todayDate === false || $todayDate->format('Y-m-d') !== $todayIso) {
            throw new \InvalidArgumentException(sprintf('Invalid ISO date "%s".', $todayIso));
        }

        $effectiveLookahead = max(1, $lookaheadDays);
        $endDate = $todayDate->modify(sprintf('+%d days', $effectiveLookahead));

        // Load all ISO years touched by [today .. today + lookahead] so year boundaries work seamlessly.
        $isoYears = array_values(array_unique([
            (int) $todayDate->format('o'),
            (int) $endDate->format('o'),
        ]));

        /** @var array<int, array<int, WeekScheduleRecord>> $weeksByYearAndNumber */
        $weeksByYearAndNumber = [];
        /** @var array<int, array<int, EmployeeWeekRecord>> $rowsByYearAndWeek */
        $rowsByYearAndWeek = [];

        foreach ($isoYears as $isoYear) {
            $snapshot = $this->workspaceRepository->load($facilityId, $isoYear);
            if ($snapshot === null) {
                continue;
            }

            foreach ($snapshot->weeks as $week) {
                $publishedWeek = $week->publishedAsWeekRecord();
                if ($publishedWeek === null) {
                    continue;
                }

                $weeksByYearAndNumber[$isoYear][$publishedWeek->weekNumber] = $publishedWeek;
                foreach ($publishedWeek->employeeRows as $row) {
                    if ($row->staffId->equals($staffId)) {
                        $rowsByYearAndWeek[$isoYear][$publishedWeek->weekNumber] = $row;
                        break;
                    }
                }
            }
        }

        $daysByIsoDate = [];
        for ($offset = 0; $offset <= $effectiveLookahead; ++$offset) {
            $cursor = $todayDate->modify(sprintf('+%d days', $offset));
            $isoDate = $cursor->format('Y-m-d');
            $isoWeek = IsoWeek::fromDate($cursor);
            $dayOfWeek = (int) $cursor->format('N');

            $weekRecord = $weeksByYearAndNumber[$isoWeek->year][$isoWeek->week] ?? null;
            $row = $rowsByYearAndWeek[$isoWeek->year][$isoWeek->week] ?? null;

            $daysByIsoDate[$isoDate] = [
                'dayEntry' => $row?->days[$dayOfWeek] ?? null,
                'facilityDayNotice' => $weekRecord?->facilityDayNotices[$dayOfWeek] ?? null,
            ];
        }

        $breakMode = match ($breakCalculationSetting) {
            BreakCalculationSetting::MinuteExact => BreakCalculationMode::MinuteExact,
            BreakCalculationSetting::FullDeduction => BreakCalculationMode::FullDeduction,
        };

        return $this->upcomingResolver->resolve(
            todayIso: $todayIso,
            daysByIsoDate: $daysByIsoDate,
            isYouth: $isYouth,
            breakMode: $breakMode,
            areaName: $areaName,
            lookaheadDays: $effectiveLookahead,
        );
    }
}
