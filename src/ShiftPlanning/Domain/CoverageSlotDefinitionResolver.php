<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\AreaId;

/**
 * Resolves compact Frueh / Kern / Spaet coverage slot definitions and per-employee
 * scheduling constraints from AutomationConfigRecord for live schedule intelligence.
 *
 * @phpstan-type CoverageSlotDayRule array{
 *     minStaff: int,
 *     idealStaff: int,
 *     minQualifiedAdults: int,
 *     requireKeyHolder: bool,
 *     hasRule: bool,
 * }
 * @phpstan-type CoverageSlotConfig array{
 *     key: 'early'|'core'|'late',
 *     shortLabel: 'F'|'K'|'S',
 *     label: string,
 *     startMinutes: int,
 *     endMinutes: int,
 *     byDay: array<int, CoverageSlotDayRule>,
 * }
 * @phpstan-type CoverageSlotMap array{
 *     early: CoverageSlotConfig,
 *     core: CoverageSlotConfig,
 *     late: CoverageSlotConfig,
 * }
 * @phpstan-type SchedulingProfileMeta array{
 *     allowedWeekdays: list<int>,
 *     earliestStartMinutes: int,
 *     latestEndMinutes: int,
 *     allowSecondaryAreas: bool,
 *     blockedEarlyWeekdays: list<int>,
 *     blockedLateWeekdays: list<int>,
 *     earlyMaxPerWeek: int,
 *     lateMaxPerWeek: int,
 * }
 */
final readonly class CoverageSlotDefinitionResolver
{
    private const int DEFAULT_EARLY_START = 360; // 06:00
    private const int DEFAULT_EARLY_END = 480;   // 08:00
    private const int DEFAULT_CORE_START = 540;  // 09:00
    private const int DEFAULT_CORE_END = 840;    // 14:00
    private const int DEFAULT_LATE_START = 960;  // 16:00
    private const int DEFAULT_LATE_END = 1050;   // 17:30

    /** @var list<int> */
    private const array WORKDAYS = [1, 2, 3, 4, 5];

    /**
     * @return CoverageSlotMap
     */
    public function resolveSlotDefinitions(
        AutomationConfigRecord $config,
        ?AreaId $selectedAreaId = null,
    ): array {
        $fairness = $config->effectiveFairnessPolicy();
        $earlyShiftType = $this->resolveShiftType($config->shiftTypes, $fairness->earlyShiftTypeCode, ['fruehdienst', 'fd', 'early']);
        $coreShiftType = $this->resolveShiftType($config->shiftTypes, 'kernzeit', ['kernzeit', 'kz', 'core']);
        $lateShiftType = $this->resolveShiftType($config->shiftTypes, $fairness->lateShiftTypeCode, ['spaetdienst', 'sd', 'late']);

        /** @var array<'early'|'core'|'late', list<StaffingRuleRecord>> $rulesBySlot */
        $rulesBySlot = [
            'early' => [],
            'core' => [],
            'late' => [],
        ];

        foreach ($config->staffingRules as $rule) {
            if (!$rule->isActive) {
                continue;
            }
            if ($rule->areaId !== null && ($selectedAreaId === null || !$rule->areaId->equals($selectedAreaId))) {
                continue;
            }

            $slot = $this->classifyRuleSlot($rule, $earlyShiftType, $coreShiftType, $lateShiftType);
            if ($slot !== null) {
                $rulesBySlot[$slot][] = $rule;
            }
        }

        return [
            'early' => $this->buildSlotConfig(
                key: 'early',
                shortLabel: 'F',
                label: 'Frueh',
                rules: $rulesBySlot['early'],
                shiftType: $earlyShiftType,
                fallbackStart: self::DEFAULT_EARLY_START,
                fallbackEnd: self::DEFAULT_EARLY_END,
                fallbackMinStaff: 1,
            ),
            'core' => $this->buildSlotConfig(
                key: 'core',
                shortLabel: 'K',
                label: 'Kern',
                rules: $rulesBySlot['core'],
                shiftType: $coreShiftType,
                fallbackStart: self::DEFAULT_CORE_START,
                fallbackEnd: self::DEFAULT_CORE_END,
                fallbackMinStaff: 2,
            ),
            'late' => $this->buildSlotConfig(
                key: 'late',
                shortLabel: 'S',
                label: 'Spaet',
                rules: $rulesBySlot['late'],
                shiftType: $lateShiftType,
                fallbackStart: self::DEFAULT_LATE_START,
                fallbackEnd: self::DEFAULT_LATE_END,
                fallbackMinStaff: 1,
            ),
        ];
    }

    /**
     * @return SchedulingProfileMeta
     */
    public function resolveEmployeeProfileMeta(
        AutomationConfigRecord $config,
        StaffMemberRecord $staff,
    ): array {
        $profile = $config->findEmployeeProfile($staff->id);
        if ($profile === null) {
            return [
                'allowedWeekdays' => self::WORKDAYS,
                'earliestStartMinutes' => 0,
                'latestEndMinutes' => 1439,
                'allowSecondaryAreas' => $staff->secondaryAreaIds !== [],
                'blockedEarlyWeekdays' => [],
                'blockedLateWeekdays' => [],
                'earlyMaxPerWeek' => 5,
                'lateMaxPerWeek' => 5,
            ];
        }

        $fairness = $config->effectiveFairnessPolicy();
        $earlyShiftType = $this->resolveShiftType($config->shiftTypes, $fairness->earlyShiftTypeCode, ['fruehdienst', 'fd', 'early']);
        $lateShiftType = $this->resolveShiftType($config->shiftTypes, $fairness->lateShiftTypeCode, ['spaetdienst', 'sd', 'late']);

        $blockedEarly = [];
        $earlyMaxPerWeek = 5;
        if ($earlyShiftType !== null) {
            $earlyAllowance = $profile->findShiftAllowance($earlyShiftType->id);
            if ($earlyAllowance !== null) {
                $earlyMaxPerWeek = $earlyAllowance->maxPerWeek;
                if ($earlyAllowance->maxPerWeek === 0) {
                    $blockedEarly = self::WORKDAYS;
                } elseif ($earlyAllowance->allowedWeekdays !== []) {
                    $blockedEarly = array_values(array_diff(self::WORKDAYS, $earlyAllowance->allowedWeekdays));
                }
            }
        }

        $blockedLate = [];
        $lateMaxPerWeek = 5;
        if ($lateShiftType !== null) {
            $lateAllowance = $profile->findShiftAllowance($lateShiftType->id);
            if ($lateAllowance !== null) {
                $lateMaxPerWeek = $lateAllowance->maxPerWeek;
                if ($lateAllowance->maxPerWeek === 0) {
                    $blockedLate = self::WORKDAYS;
                } elseif ($lateAllowance->allowedWeekdays !== []) {
                    $blockedLate = array_values(array_diff(self::WORKDAYS, $lateAllowance->allowedWeekdays));
                }
            }
        }

        return [
            'allowedWeekdays' => $profile->allowedWeekdays,
            'earliestStartMinutes' => $profile->earliestStartMinutes(),
            'latestEndMinutes' => $profile->latestEndMinutes(),
            'allowSecondaryAreas' => $profile->allowSecondaryAreas,
            'blockedEarlyWeekdays' => $blockedEarly,
            'blockedLateWeekdays' => $blockedLate,
            'earlyMaxPerWeek' => $earlyMaxPerWeek,
            'lateMaxPerWeek' => $lateMaxPerWeek,
        ];
    }

    /**
     * @param list<ShiftTypeRecord> $shiftTypes
     * @param list<string>          $fallbackAliases
     */
    private function resolveShiftType(array $shiftTypes, string $primaryCode, array $fallbackAliases): ?ShiftTypeRecord
    {
        $candidates = [];
        $normalizedPrimary = $this->normalizeCode($primaryCode);
        if ($normalizedPrimary !== '') {
            $candidates[] = $normalizedPrimary;
        }
        foreach ($fallbackAliases as $alias) {
            $normalizedAlias = $this->normalizeCode($alias);
            if ($normalizedAlias !== '' && !in_array($normalizedAlias, $candidates, true)) {
                $candidates[] = $normalizedAlias;
            }
        }

        foreach ($candidates as $candidate) {
            foreach ($shiftTypes as $shiftType) {
                if (
                    $this->normalizeCode($shiftType->code) === $candidate
                    || $this->normalizeCode($shiftType->name) === $candidate
                ) {
                    return $shiftType;
                }
            }
        }

        return null;
    }

    /**
     * @return 'early'|'core'|'late'|null
     */
    private function classifyRuleSlot(
        StaffingRuleRecord $rule,
        ?ShiftTypeRecord $earlyShiftType,
        ?ShiftTypeRecord $coreShiftType,
        ?ShiftTypeRecord $lateShiftType,
    ): ?string {
        $start = ($rule->startHour * 60) + $rule->startMinute;
        $end = ($rule->endHour * 60) + $rule->endMinute;
        $duration = $end - $start;

        if (
            ($earlyShiftType !== null && $rule->shiftTypeId === $earlyShiftType->id)
            || ($start < 450 && $end <= 480 && $duration <= 120)
        ) {
            return 'early';
        }

        if (
            ($lateShiftType !== null && $rule->shiftTypeId === $lateShiftType->id)
            || ($end >= 1020 && $start >= 960 && $duration <= 180)
        ) {
            return 'late';
        }

        if (
            ($coreShiftType !== null && $rule->shiftTypeId === $coreShiftType->id)
            || ($start < self::DEFAULT_CORE_END && $end > self::DEFAULT_CORE_START)
        ) {
            return 'core';
        }

        return null;
    }

    /**
     * @param 'early'|'core'|'late'    $key
     * @param 'F'|'K'|'S'              $shortLabel
     * @param list<StaffingRuleRecord> $rules
     *
     * @return CoverageSlotConfig
     */
    private function buildSlotConfig(
        string $key,
        string $shortLabel,
        string $label,
        array $rules,
        ?ShiftTypeRecord $shiftType,
        int $fallbackStart,
        int $fallbackEnd,
        int $fallbackMinStaff,
    ): array {
        $defaultStart = $shiftType !== null ? (($shiftType->startHour * 60) + $shiftType->startMinute) : $fallbackStart;
        $defaultEnd = $shiftType !== null ? (($shiftType->endHour * 60) + $shiftType->endMinute) : $fallbackEnd;

        if ($rules === []) {
            $byDay = [];
            for ($day = 1; $day <= 7; ++$day) {
                $isWorkday = $day <= 5;
                $byDay[$day] = [
                    'minStaff' => $isWorkday ? $fallbackMinStaff : 0,
                    'idealStaff' => $isWorkday ? $fallbackMinStaff : 0,
                    'minQualifiedAdults' => 0,
                    'requireKeyHolder' => false,
                    'hasRule' => false,
                ];
            }

            return [
                'key' => $key,
                'shortLabel' => $shortLabel,
                'label' => $label,
                'startMinutes' => $defaultStart,
                'endMinutes' => $defaultEnd,
                'byDay' => $byDay,
            ];
        }

        $minStart = PHP_INT_MAX;
        $maxEnd = 0;
        foreach ($rules as $rule) {
            $ruleStart = ($rule->startHour * 60) + $rule->startMinute;
            $ruleEnd = ($rule->endHour * 60) + $rule->endMinute;
            if ($ruleStart < $minStart) {
                $minStart = $ruleStart;
            }
            if ($ruleEnd > $maxEnd) {
                $maxEnd = $ruleEnd;
            }
        }

        $byDay = [];
        for ($day = 1; $day <= 7; ++$day) {
            $matched = false;
            $minStaff = 0;
            $idealStaff = 0;
            $minQualifiedAdults = 0;
            $requireKeyHolder = false;

            foreach ($rules as $rule) {
                if (!in_array($day, $rule->weekdays, true)) {
                    continue;
                }
                $matched = true;
                $minStaff = max($minStaff, $rule->minStaff);
                $idealStaff = max($idealStaff, $rule->idealStaff ?? $rule->minStaff);
                $minQualifiedAdults = max($minQualifiedAdults, $rule->minQualifiedAdults);
                $requireKeyHolder = $requireKeyHolder || $rule->requireKeyHolder;
            }

            $byDay[$day] = [
                'minStaff' => $minStaff,
                'idealStaff' => max($minStaff, $idealStaff),
                'minQualifiedAdults' => $minQualifiedAdults,
                'requireKeyHolder' => $requireKeyHolder,
                'hasRule' => $matched,
            ];
        }

        return [
            'key' => $key,
            'shortLabel' => $shortLabel,
            'label' => $label,
            'startMinutes' => $minStart,
            'endMinutes' => $maxEnd,
            'byDay' => $byDay,
        ];
    }

    private function normalizeCode(string $raw): string
    {
        $lower = mb_strtolower(trim($raw));
        $ascii = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $lower);

        return preg_replace('/[^a-z0-9]+/', '', $ascii) ?? '';
    }
}
