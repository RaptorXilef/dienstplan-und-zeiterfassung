<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\Minutes;

final readonly class StaffEmploymentResolver
{
    public const string MASKED_INACTIVE_PERIOD_LABEL = 'Ruhend';

    public function isMinorOnDate(StaffMemberRecord $staff, \DateTimeImmutable $date): bool
    {
        if ($staff->birthDate === null) {
            return $staff->isMinor;
        }

        $birth = \DateTimeImmutable::createFromFormat('!Y-m-d', $staff->birthDate);
        if ($birth === false) {
            return $staff->isMinor;
        }

        $eighteenthBirthdayIso = $birth->modify('+18 years')->format('Y-m-d');

        return $date->format('Y-m-d') < $eighteenthBirthdayIso;
    }

    public function effectiveCountsAsQualifiedSpecialist(StaffMemberRecord $staff): bool
    {
        return $staff->effectiveCountsAsQualifiedSpecialist();
    }

    /**
     * @return list<StaffQualificationAssignmentRecord>
     */
    public function effectiveQualifications(StaffMemberRecord $staff): array
    {
        return $staff->effectiveQualifications();
    }

    public function isQualifiedAdultOnDate(StaffMemberRecord $staff, \DateTimeImmutable $date): bool
    {
        if ($this->isMinorOnDate($staff, $date)) {
            return false;
        }

        return $this->effectiveCountsAsQualifiedSpecialist($staff);
    }

    public function isEmployedAndActiveOnDate(StaffMemberRecord $staff, \DateTimeImmutable $date): bool
    {
        return $this->inactiveReasonOnDate($staff, $date) === null;
    }

    public function inactiveReasonOnDate(
        StaffMemberRecord $staff,
        \DateTimeImmutable $date,
        bool $maskSensitive = false,
    ): ?string {
        if (!$staff->isActive && $staff->exitDate === null && !$staff->hasDeactivationPeriod()) {
            return 'Inaktiv';
        }

        $isoDate = $date->format('Y-m-d');

        if ($staff->entryDate !== null && $isoDate < $staff->entryDate) {
            return 'Vor Eintritt';
        }

        if ($staff->exitDate !== null && $isoDate > $staff->exitDate) {
            return 'Nach Austritt';
        }

        foreach ($staff->inactivePeriods as $period) {
            if ($period->coversDate($isoDate)) {
                if ($maskSensitive && $period->type !== InactivePeriodType::Deaktiviert) {
                    return self::MASKED_INACTIVE_PERIOD_LABEL;
                }

                return $period->type->label();
            }
        }

        return null;
    }

    public function resolveContractForDate(StaffMemberRecord $staff, \DateTimeImmutable $date): ResolvedContract
    {
        $isoDate = $date->format('Y-m-d');

        foreach ($staff->contractPhases as $phase) {
            if ($phase->coversDate($isoDate)) {
                return new ResolvedContract(
                    weeklyHours: $phase->weeklyHours,
                    weeklyWorkDays: $phase->weeklyWorkDays,
                    distributionMode: $phase->distributionMode,
                    fixedWeekdayHours: $phase->fixedWeekdayHours,
                    flexibleDailyHourPool: $phase->flexibleDailyHourPool,
                    fromPhase: true,
                );
            }
        }

        return new ResolvedContract(
            weeklyHours: $staff->weeklyHours,
            weeklyWorkDays: $staff->weeklyWorkDays,
            distributionMode: $staff->defaultDistributionMode,
            fixedWeekdayHours: $staff->defaultFixedWeekdayHours,
            flexibleDailyHourPool: $staff->defaultFlexibleDailyHourPool,
            fromPhase: false,
        );
    }

    public function resolveWeeklyTargetForWeek(
        StaffMemberRecord $staff,
        \DateTimeImmutable $monday,
    ): ResolvedWeekContract {
        $dailyActive = [];
        $dailyInactiveReason = [];
        $dailyMaskedInactiveReason = [];
        $dailyContracts = [];
        $dailyWeeklyHours = [];
        $dailyTargetNetMinutes = [];
        $dailyIsMinor = [];

        $anyActive = false;
        $anyMinor = false;
        $firstActiveWorkDays = null;
        $distinctSignatures = [];
        $weekdayWeeklyHoursSum = 0.0;

        for ($day = 1; $day <= 7; ++$day) {
            $dayDate = $monday->modify(sprintf('+%d days', $day - 1));
            $reason = $this->inactiveReasonOnDate($staff, $dayDate, false);
            $maskedReason = $this->inactiveReasonOnDate($staff, $dayDate, true);
            $isActive = $reason === null;

            $contract = $this->resolveContractForDate($staff, $dayDate);
            $isMinor = $this->isMinorOnDate($staff, $dayDate);

            $dailyActive[$day] = $isActive;
            $dailyInactiveReason[$day] = $reason;
            $dailyMaskedInactiveReason[$day] = $maskedReason;
            $dailyContracts[$day] = $contract;
            $dailyWeeklyHours[$day] = $isActive ? $contract->weeklyHours : 0.0;
            // Weekend days (Sat/Sun) never inflate a Mo-Fr employee's contract target
            // unless explicitly configured in a custom fixed weekday profile.
            $hasExplicitWeekendTarget = $day >= 6
                && $contract->distributionMode === DailyDistributionMode::CustomFixed
                && ($contract->fixedWeekdayHours[$day] ?? 0.0) > 0.0;
            $dailyTargetNetMinutes[$day] = ($isActive && ($day <= 5 || $hasExplicitWeekendTarget))
                ? Minutes::fromDecimalHours($contract->targetNetHoursForWeekday($day))->value
                : 0;
            $dailyIsMinor[$day] = $isMinor;

            if ($day <= 5) {
                $weekdayWeeklyHoursSum += $dailyWeeklyHours[$day];
            }

            if ($isActive) {
                $anyActive = true;
                if ($day <= 5) {
                    $firstActiveWorkDays ??= $contract->weeklyWorkDays;
                    $distinctSignatures[sprintf('%.2f:%d:%s', $contract->weeklyHours, $contract->weeklyWorkDays, $contract->distributionMode->value)] = true;
                }
            }
            if ($isMinor) {
                $anyMinor = true;
            }
        }

        $averageWeeklyHours = round($weekdayWeeklyHoursSum / 5.0, 2);

        return new ResolvedWeekContract(
            dailyActive: $dailyActive,
            dailyInactiveReason: $dailyInactiveReason,
            dailyMaskedInactiveReason: $dailyMaskedInactiveReason,
            dailyContracts: $dailyContracts,
            dailyWeeklyHours: $dailyWeeklyHours,
            dailyTargetNetMinutes: $dailyTargetNetMinutes,
            dailyIsMinor: $dailyIsMinor,
            isWholeWeekInactive: !$anyActive,
            baseWeeklyWorkDays: $firstActiveWorkDays ?? $staff->weeklyWorkDays,
            averageWeeklyHours: $averageWeeklyHours,
            anyMinorInWeek: $anyMinor,
            hasPhaseChangeInWeek: count($distinctSignatures) > 1,
        );
    }

    public function matchesExternalWorkDay(StaffMemberRecord $staff, ?string $dayNote): bool
    {
        return $staff->nonFacilityDayRule !== null
            && $staff->nonFacilityDayRule->matchesDayNote($dayNote);
    }

    public function isFlextimeDayForEmployee(
        StaffMemberRecord $staff,
        ?DayEntryRecord $dayEntry,
        \DateTimeImmutable $date,
    ): bool {
        if (!$this->isEmployedAndActiveOnDate($staff, $date)) {
            return false;
        }

        if ($staff->flextimeConfig->isFullFlextime()) {
            return true;
        }

        if ($dayEntry !== null && $dayEntry->isFlextimeDay) {
            return true;
        }

        if (!$staff->flextimeConfig->isHybridFlextime()) {
            return false;
        }

        if ($dayEntry !== null && $dayEntry->block1 !== null) {
            return false;
        }

        $isoDay = (int) $date->format('N');

        // Contractual Mo-Fr workday without a fixed planned shift in HybridFlextime mode
        return $isoDay <= 5;
    }

    public function resolveFlextimeLabelForDay(
        StaffMemberRecord $staff,
        ?DayEntryRecord $dayEntry,
        \DateTimeImmutable $date,
    ): ?string {
        if (!$this->isFlextimeDayForEmployee($staff, $dayEntry, $date)) {
            return null;
        }

        if ($dayEntry !== null && $dayEntry->isFlextimeDay && $dayEntry->flextimeLabel !== '') {
            return $dayEntry->flextimeLabel;
        }

        $isoDay = (int) $date->format('N');
        $fixedRule = $staff->flextimeConfig->fixedRuleForWeekday($isoDay);
        if ($fixedRule !== null) {
            return $fixedRule->label;
        }

        return 'Gleitzeit';
    }
}
