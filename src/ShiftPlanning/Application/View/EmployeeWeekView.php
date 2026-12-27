<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

use App\ShiftPlanning\Domain\CoverageSlotDefinitionResolver;

/**
 * @phpstan-import-type SchedulingProfileMeta from CoverageSlotDefinitionResolver
 */
final readonly class EmployeeWeekView
{
    /**
     * @param array<int, DayScheduleView>                                                                                $days
     * @param list<ValidationErrorView>                                                                                  $validationErrors
     * @param array<int, int>                                                                                            $dailyTargetNetMinutes
     * @param list<array{id: string, label: string, mode: string, startTime: ?string, endTime: ?string, sortOrder: int}> $staffTimeTemplates
     * @param list<string>                                                                                               $secondaryAreaIds
     * @param ?SchedulingProfileMeta                                                                                     $schedulingProfileMeta
     */
    public function __construct(
        public string $staffId,
        public string $displayName,
        public ?string $areaId,
        public ?string $areaName,
        public ?bool $isMinor,
        public bool $isActive,
        public bool $isOwnRow,
        public bool $canEdit,
        public ?int $contractWeeklyWorkDays,
        public ?float $contractWeeklyHours,
        public ?int $weeklyWorkDaysOverride,
        public bool $extraRowVisible,
        public array $days,
        public ?int $effectiveWorkdays,
        public ?int $weeklyBreakMinutes,
        public ?int $weeklyTargetMinutes,
        public ?string $weeklyTargetFormatted,
        public ?int $weeklyActualMinutes,
        public ?string $weeklyActualFormatted,
        public ?int $weeklyDeltaMinutes,
        public ?string $weeklyDeltaFormatted,
        public ?int $overtimeBalanceMinutes,
        public ?string $overtimeBalanceFormatted,
        public ?float $remainingLeaveDays,
        public ?float $remainingAzvDays,
        public ?float $remainingRegenerationDays,
        public ?AnnualCountersView $annualCounters,
        public array $validationErrors,
        public ?string $shortName = null,
        public ?int $remainingPlannableMinutes = null,
        public ?string $remainingPlannableLabel = null,
        public ?string $remainingPlannableStatus = null,
        public ?float $additionalLeaveDays = null,
        public bool $isWholeWeekInactive = false,
        public ?int $weeklyOvertimeCreditMinutes = null,
        public ?string $weeklyOvertimeCreditFormatted = null,
        public string $flextimeMode = 'fixed_schedule',
        public ?string $flextimeModeLabel = null,
        public bool $isSecondedIn = false,
        public ?string $secondmentSourceFacilityName = null,
        public ?string $secondmentRangeLabel = null,
        public array $dailyTargetNetMinutes = [],
        public array $staffTimeTemplates = [],
        public int $avgDailyNetMinutes = 0,
        public int $fairnessBaseEarly = 0,
        public int $fairnessBaseLate = 0,
        public ?int $prevWeekLastEndMinutes = null,
        public ?int $prevWeekLastDayOfWeek = null,
        public array $secondaryAreaIds = [],
        public bool $isQualifiedAdult = false,
        public bool $isKeyHolder = false,
        public ?array $schedulingProfileMeta = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $serializedDays = [];
        foreach ($this->days as $dayOfWeek => $day) {
            $serializedDays[(string) $dayOfWeek] = $day->toArray();
        }

        $serializedDailyTargets = [];
        foreach ($this->dailyTargetNetMinutes as $dayOfWeek => $targetMinutes) {
            $serializedDailyTargets[(string) $dayOfWeek] = $targetMinutes;
        }

        return [
            'staffId' => $this->staffId,
            'displayName' => $this->displayName,
            'shortName' => $this->shortName,
            'areaId' => $this->areaId,
            'areaName' => $this->areaName,
            'isMinor' => $this->isMinor,
            'isActive' => $this->isActive,
            'isWholeWeekInactive' => $this->isWholeWeekInactive,
            'isOwnRow' => $this->isOwnRow,
            'canEdit' => $this->canEdit,
            'contractWeeklyWorkDays' => $this->contractWeeklyWorkDays,
            'contractWeeklyHours' => $this->contractWeeklyHours,
            'weeklyWorkDaysOverride' => $this->weeklyWorkDaysOverride,
            'extraRowVisible' => $this->extraRowVisible,
            'days' => $serializedDays,
            'effectiveWorkdays' => $this->effectiveWorkdays,
            'weeklyBreakMinutes' => $this->weeklyBreakMinutes,
            'weeklyTargetMinutes' => $this->weeklyTargetMinutes,
            'weeklyTargetFormatted' => $this->weeklyTargetFormatted,
            'weeklyActualMinutes' => $this->weeklyActualMinutes,
            'weeklyActualFormatted' => $this->weeklyActualFormatted,
            'weeklyDeltaMinutes' => $this->weeklyDeltaMinutes,
            'weeklyDeltaFormatted' => $this->weeklyDeltaFormatted,
            'weeklyOvertimeCreditMinutes' => $this->weeklyOvertimeCreditMinutes,
            'weeklyOvertimeCreditFormatted' => $this->weeklyOvertimeCreditFormatted,
            'flextimeMode' => $this->flextimeMode,
            'flextimeModeLabel' => $this->flextimeModeLabel,
            'isSecondedIn' => $this->isSecondedIn,
            'secondmentSourceFacilityName' => $this->secondmentSourceFacilityName,
            'secondmentRangeLabel' => $this->secondmentRangeLabel,
            'remainingPlannableMinutes' => $this->remainingPlannableMinutes,
            'remainingPlannableLabel' => $this->remainingPlannableLabel,
            'remainingPlannableStatus' => $this->remainingPlannableStatus,
            'overtimeBalanceMinutes' => $this->overtimeBalanceMinutes,
            'overtimeBalanceFormatted' => $this->overtimeBalanceFormatted,
            'remainingLeaveDays' => $this->remainingLeaveDays,
            'additionalLeaveDays' => $this->additionalLeaveDays,
            'remainingAzvDays' => $this->remainingAzvDays,
            'remainingRegenerationDays' => $this->remainingRegenerationDays,
            'annualCounters' => $this->annualCounters?->toArray(),
            'validationErrors' => array_map(
                static fn (ValidationErrorView $error): array => $error->toArray(),
                $this->validationErrors,
            ),
            'dailyTargetNetMinutes' => $serializedDailyTargets,
            'staffTimeTemplates' => $this->staffTimeTemplates,
            'avgDailyNetMinutes' => $this->avgDailyNetMinutes,
            'fairnessBaseEarly' => $this->fairnessBaseEarly,
            'fairnessBaseLate' => $this->fairnessBaseLate,
            'prevWeekLastEndMinutes' => $this->prevWeekLastEndMinutes,
            'prevWeekLastDayOfWeek' => $this->prevWeekLastDayOfWeek,
            'secondaryAreaIds' => $this->secondaryAreaIds,
            'isQualifiedAdult' => $this->isQualifiedAdult,
            'isKeyHolder' => $this->isKeyHolder,
            'schedulingProfileMeta' => $this->schedulingProfileMeta,
        ];
    }
}
