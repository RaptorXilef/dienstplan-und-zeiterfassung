<?php

declare(strict_types=1);

namespace App\Automation\Domain\Rules;

use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeShiftAllowanceRecord;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\ShiftTypeRecord;

final readonly class EffectiveEmployeeRulesResolver
{
    /** @var array<int, string> */
    private const array WEEKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    /**
     * Non-destructively composes an employee's direct scheduling profile with assigned facility
     * rule templates. Removing a template never mutates other templates or custom employee rules.
     *
     * @param array<string, RuleTemplateRecord> $templatesById
     * @param array<string, ShiftTypeRecord>    $shiftTypesById
     */
    public function resolve(
        EmployeeSchedulingProfileRecord $directProfile,
        array $templatesById,
        array $shiftTypesById,
        ?EmployeeSchedulingProfileRecord $defaultProfile = null,
    ): ResolvedEmployeeRules {
        /** @var list<RuleTemplateRecord> $appliedTemplates */
        $appliedTemplates = [];
        foreach ($directProfile->assignedRuleTemplateIds as $templateId) {
            if (isset($templatesById[$templateId])) {
                $appliedTemplates[] = $templatesById[$templateId];
            }
        }

        $shiftTypeNamesById = [];
        foreach ($shiftTypesById as $id => $shiftType) {
            $shiftTypeNamesById[$id] = $shiftType->name;
        }

        $allowedWeekdays = $directProfile->allowedWeekdays;
        $earliestMinutes = $directProfile->earliestStartMinutes();
        $latestMinutes = $directProfile->latestEndMinutes();
        $allowSecondaryAreas = $directProfile->allowSecondaryAreas;

        /** @var array<string, EmployeeShiftAllowanceRecord> $allowancesByShiftType */
        $allowancesByShiftType = [];
        /** @var list<EffectiveRollingLimit> $hardRollingLimits */
        $hardRollingLimits = [];
        /** @var list<EffectiveRollingLimit> $softRollingLimits */
        $softRollingLimits = [];

        foreach ($directProfile->shiftAllowances as $allowance) {
            $allowancesByShiftType[$allowance->shiftTypeId] = $allowance;
            if ($allowance->rollingLimitCount !== null && $allowance->rollingLimitPeriod !== null) {
                $hardRollingLimits[] = new EffectiveRollingLimit(
                    shiftTypeId: $allowance->shiftTypeId,
                    maxCount: $allowance->rollingLimitCount,
                    period: $allowance->rollingLimitPeriod,
                    sourceLabel: 'Einzelregel',
                    sourceTemplateId: null,
                );
            }
        }

        /** @var array<string, true> $hardExcludedShiftTypes */
        $hardExcludedShiftTypes = [];
        $hardForcedNoSecondary = false;

        // Pass 1: Apply MUST templates (hard intersections & strictest limits)
        foreach ($appliedTemplates as $template) {
            if ($template->priority !== RulePriority::Must) {
                continue;
            }

            if ($template->blockedWeekdays !== []) {
                $allowedWeekdays = array_values(array_diff($allowedWeekdays, $template->blockedWeekdays));
            }

            foreach ($template->excludedShiftTypeIds as $shiftTypeId) {
                $hardExcludedShiftTypes[$shiftTypeId] = true;
                $existing = $allowancesByShiftType[$shiftTypeId] ?? null;
                $allowancesByShiftType[$shiftTypeId] = new EmployeeShiftAllowanceRecord(
                    shiftTypeId: $shiftTypeId,
                    allowedWeekdays: [],
                    preferredWeekdays: [],
                    minPerWeek: 0,
                    targetPerWeek: 0,
                    maxPerWeek: 0,
                    maxPerMonth: 0,
                    maxPerWeekdayInMonth: [],
                    rollingLimitCount: $existing?->rollingLimitCount,
                    rollingLimitPeriod: $existing?->rollingLimitPeriod,
                );
            }

            if ($template->earliestStartTime !== null) {
                $tplStart = self::parseMinutes($template->earliestStartTime);
                if ($tplStart > $earliestMinutes) {
                    $earliestMinutes = $tplStart;
                }
            }

            if ($template->latestEndTime !== null) {
                $tplEnd = self::parseMinutes($template->latestEndTime);
                if ($tplEnd < $latestMinutes) {
                    $latestMinutes = $tplEnd;
                }
            }

            if ($template->maxShiftTypeId !== null && $template->maxShiftCount !== null && $template->maxShiftPeriod !== null) {
                $hardRollingLimits[] = new EffectiveRollingLimit(
                    shiftTypeId: $template->maxShiftTypeId,
                    maxCount: $template->maxShiftCount,
                    period: $template->maxShiftPeriod,
                    sourceLabel: $template->name,
                    sourceTemplateId: $template->id,
                );
                if ($template->maxShiftCount === 0) {
                    $hardExcludedShiftTypes[$template->maxShiftTypeId] = true;
                }
            }

            if ($template->allowSecondaryAreas === false) {
                $allowSecondaryAreas = false;
                $hardForcedNoSecondary = true;
            }
        }

        // Pass 2: Apply SHOULD templates (soft preferences & guidance)
        /** @var array<int, int> $softBlockedMap */
        $softBlockedMap = [];
        /** @var array<string, string> $preferredShiftMap */
        $preferredShiftMap = [];
        /** @var array<int, int> $softPreferredWeekdays */
        $softPreferredWeekdays = [];

        foreach ($appliedTemplates as $template) {
            if ($template->priority !== RulePriority::Should) {
                continue;
            }

            foreach ($template->blockedWeekdays as $day) {
                if (in_array($day, $allowedWeekdays, true)) {
                    $softBlockedMap[$day] = $day;
                }
            }

            foreach ($template->excludedShiftTypeIds as $shiftTypeId) {
                if (!isset($hardExcludedShiftTypes[$shiftTypeId])) {
                    $softRollingLimits[] = new EffectiveRollingLimit(
                        shiftTypeId: $shiftTypeId,
                        maxCount: 0,
                        period: RollingRulePeriod::weeks(1),
                        sourceLabel: $template->name,
                        sourceTemplateId: $template->id,
                    );
                }
            }

            foreach ($template->preferredShiftTypeIds as $shiftTypeId) {
                if (!isset($hardExcludedShiftTypes[$shiftTypeId])) {
                    $preferredShiftMap[$shiftTypeId] = $shiftTypeId;
                }
            }

            foreach ($template->preferredWeekdays as $day) {
                if (in_array($day, $allowedWeekdays, true)) {
                    $softPreferredWeekdays[$day] = $day;
                }
            }

            if ($template->maxShiftTypeId !== null && $template->maxShiftCount !== null && $template->maxShiftPeriod !== null) {
                $softRollingLimits[] = new EffectiveRollingLimit(
                    shiftTypeId: $template->maxShiftTypeId,
                    maxCount: $template->maxShiftCount,
                    period: $template->maxShiftPeriod,
                    sourceLabel: $template->name,
                    sourceTemplateId: $template->id,
                );
            }

            if ($template->allowSecondaryAreas === true && !$hardForcedNoSecondary) {
                $allowSecondaryAreas = true;
            }
        }

        ksort($softBlockedMap);
        ksort($softPreferredWeekdays);
        $softBlockedWeekdays = array_values($softBlockedMap);
        $preferredShiftTypeIds = array_values($preferredShiftMap);

        // Merge soft preferred weekdays into preferred shift type allowances when not excluded
        if ($softPreferredWeekdays !== []) {
            $prefDaysList = array_values($softPreferredWeekdays);
            foreach ($preferredShiftTypeIds as $shiftTypeId) {
                $existing = $allowancesByShiftType[$shiftTypeId] ?? null;
                if ($existing !== null) {
                    if ($existing->maxPerWeek === 0) {
                        continue;
                    }
                    $mergedPreferred = array_values(array_unique(array_merge($existing->preferredWeekdays, $prefDaysList)));
                    sort($mergedPreferred);
                    $allowancesByShiftType[$shiftTypeId] = new EmployeeShiftAllowanceRecord(
                        shiftTypeId: $existing->shiftTypeId,
                        allowedWeekdays: $existing->allowedWeekdays,
                        preferredWeekdays: $mergedPreferred,
                        minPerWeek: $existing->minPerWeek,
                        targetPerWeek: $existing->targetPerWeek,
                        maxPerWeek: $existing->maxPerWeek,
                        maxPerMonth: $existing->maxPerMonth,
                        maxPerWeekdayInMonth: $existing->maxPerWeekdayInMonth,
                        rollingLimitCount: $existing->rollingLimitCount,
                        rollingLimitPeriod: $existing->rollingLimitPeriod,
                    );
                } else {
                    $allowancesByShiftType[$shiftTypeId] = new EmployeeShiftAllowanceRecord(
                        shiftTypeId: $shiftTypeId,
                        allowedWeekdays: [],
                        preferredWeekdays: $prefDaysList,
                    );
                }
            }
        }

        // Detect conflicts safely without throwing
        /** @var list<string> $conflicts */
        $conflicts = [];
        $effectiveAutoEnabled = $directProfile->autoScheduleEnabled;
        $safeEarliest = $earliestMinutes;
        $safeLatest = $latestMinutes;

        if ($effectiveAutoEnabled && $allowedWeekdays === []) {
            $conflicts[] = 'Konflikt: Durch kombinierte Muss-Regeln bleiben keine erlaubten Wochentage uebrig.';
            $effectiveAutoEnabled = false;
        }

        if ($latestMinutes <= $earliestMinutes) {
            $conflicts[] = sprintf(
                'Konflikt: Fruehester Beginn (%02d:%02d) kollidiert mit spaetestem Ende (%02d:%02d).',
                intdiv($earliestMinutes, 60),
                $earliestMinutes % 60,
                intdiv($latestMinutes, 60),
                $latestMinutes % 60,
            );
            $effectiveAutoEnabled = false;
            $safeEarliest = $directProfile->earliestStartMinutes();
            $safeLatest = $directProfile->latestEndMinutes();
        }

        $effectiveProfile = new EmployeeSchedulingProfileRecord(
            staffId: $directProfile->staffId,
            autoScheduleEnabled: $effectiveAutoEnabled,
            allowedWeekdays: $allowedWeekdays,
            earliestStartHour: intdiv($safeEarliest, 60),
            earliestStartMinute: $safeEarliest % 60,
            latestEndHour: intdiv($safeLatest, 60),
            latestEndMinute: $safeLatest % 60,
            preferredStartHour: $directProfile->preferredStartHour,
            preferredStartMinute: $directProfile->preferredStartMinute,
            allowSecondaryAreas: $allowSecondaryAreas,
            shiftAllowances: array_values($allowancesByShiftType),
            assignedRuleTemplateIds: array_map(
                static fn (RuleTemplateRecord $tpl): string => $tpl->id,
                $appliedTemplates,
            ),
        );

        $customRuleSummaries = self::buildDirectCustomSummaries($directProfile, $defaultProfile, $shiftTypeNamesById);
        $effectiveSummaryLines = self::buildEffectiveSummaryLines(
            effectiveProfile: $effectiveProfile,
            hardRollingLimits: $hardRollingLimits,
            softRollingLimits: $softRollingLimits,
            softBlockedWeekdays: $softBlockedWeekdays,
            preferredShiftTypeIds: $preferredShiftTypeIds,
            shiftTypeNamesById: $shiftTypeNamesById,
            defaultProfile: $defaultProfile,
        );

        $hasCustomRules = $customRuleSummaries !== [] || $appliedTemplates !== [];

        return new ResolvedEmployeeRules(
            effectiveProfile: $effectiveProfile,
            hardRollingLimits: $hardRollingLimits,
            softRollingLimits: $softRollingLimits,
            softBlockedWeekdays: $softBlockedWeekdays,
            preferredShiftTypeIds: $preferredShiftTypeIds,
            appliedTemplates: $appliedTemplates,
            customRuleSummaries: $customRuleSummaries,
            effectiveSummaryLines: $effectiveSummaryLines,
            conflicts: $conflicts,
            hasCustomRules: $hasCustomRules,
        );
    }

    /**
     * @param array<string, string> $shiftTypeNamesById
     *
     * @return list<string>
     */
    private static function buildDirectCustomSummaries(
        EmployeeSchedulingProfileRecord $profile,
        ?EmployeeSchedulingProfileRecord $defaultProfile,
        array $shiftTypeNamesById,
    ): array {
        $lines = [];

        if (!$profile->autoScheduleEnabled) {
            $lines[] = 'Automatische Einplanung deaktiviert';
        }

        if ($profile->allowedWeekdays !== [1, 2, 3, 4, 5]) {
            $lines[] = 'Tage: '.self::formatWeekdays($profile->allowedWeekdays);
        }

        $defaultEarliest = $defaultProfile?->earliestStartMinutes()
            ?? ((EmployeeSchedulingProfileRecord::DEFAULT_EARLIEST_START_HOUR * 60) + EmployeeSchedulingProfileRecord::DEFAULT_EARLIEST_START_MINUTE);
        $defaultLatest = $defaultProfile?->latestEndMinutes()
            ?? ((EmployeeSchedulingProfileRecord::DEFAULT_LATEST_END_HOUR * 60) + EmployeeSchedulingProfileRecord::DEFAULT_LATEST_END_MINUTE);

        if ($profile->earliestStartMinutes() !== $defaultEarliest || $profile->latestEndMinutes() !== $defaultLatest) {
            $lines[] = sprintf('Zeitfenster %s-%s Uhr', $profile->earliestStartFormatted(), $profile->latestEndFormatted());
        }

        $preferredStart = $profile->preferredStartFormatted();
        if ($preferredStart !== null) {
            $lines[] = sprintf('Wunschbeginn %s Uhr', $preferredStart);
        }

        if ($defaultProfile !== null && $profile->allowSecondaryAreas !== $defaultProfile->allowSecondaryAreas) {
            $lines[] = $profile->allowSecondaryAreas ? 'Zweitbereiche erlaubt' : 'Keine Zweitbereiche';
        } elseif ($defaultProfile === null && !$profile->allowSecondaryAreas) {
            $lines[] = 'Keine Zweitbereiche';
        }

        foreach ($profile->shiftAllowances as $allowance) {
            $shiftLabel = $shiftTypeNamesById[$allowance->shiftTypeId] ?? $allowance->shiftTypeId;
            if ($allowance->maxPerWeek === 0) {
                $lines[] = sprintf('Kein %s', $shiftLabel);
                continue;
            }

            $details = [];
            if ($allowance->allowedWeekdays !== [] && $allowance->allowedWeekdays !== [1, 2, 3, 4, 5]) {
                $details[] = 'nur '.self::formatWeekdays($allowance->allowedWeekdays);
            }
            if ($allowance->preferredWeekdays !== []) {
                $details[] = 'bevorzugt '.self::formatWeekdays($allowance->preferredWeekdays);
            }
            if ($allowance->maxPerWeek < 5) {
                $details[] = sprintf('max. %d/Woche', $allowance->maxPerWeek);
            }
            if ($allowance->rollingLimitCount !== null && $allowance->rollingLimitPeriod !== null) {
                $details[] = sprintf('max. %d in %s', $allowance->rollingLimitCount, $allowance->rollingLimitPeriod->formatGerman());
            } elseif ($allowance->maxPerMonth !== null) {
                $details[] = sprintf('max. %d/Monat', $allowance->maxPerMonth);
            }

            if ($details !== []) {
                $lines[] = sprintf('%s: %s', $shiftLabel, implode(', ', $details));
            }
        }

        return $lines;
    }

    /**
     * @param list<EffectiveRollingLimit> $hardRollingLimits
     * @param list<EffectiveRollingLimit> $softRollingLimits
     * @param list<int>                   $softBlockedWeekdays
     * @param list<string>                $preferredShiftTypeIds
     * @param array<string, string>       $shiftTypeNamesById
     *
     * @return list<string>
     */
    private static function buildEffectiveSummaryLines(
        EmployeeSchedulingProfileRecord $effectiveProfile,
        array $hardRollingLimits,
        array $softRollingLimits,
        array $softBlockedWeekdays,
        array $preferredShiftTypeIds,
        array $shiftTypeNamesById,
        ?EmployeeSchedulingProfileRecord $defaultProfile,
    ): array {
        $lines = self::buildDirectCustomSummaries($effectiveProfile, $defaultProfile, $shiftTypeNamesById);

        foreach ($hardRollingLimits as $limit) {
            if ($limit->sourceTemplateId === null) {
                continue;
            }
            $shiftLabel = $shiftTypeNamesById[$limit->shiftTypeId] ?? $limit->shiftTypeId;
            $lines[] = sprintf(
                '[Muss] %s: max. %d in %s',
                $shiftLabel,
                $limit->maxCount,
                $limit->period->formatGerman(),
            );
        }

        foreach ($softRollingLimits as $limit) {
            $shiftLabel = $shiftTypeNamesById[$limit->shiftTypeId] ?? $limit->shiftTypeId;
            if ($limit->maxCount === 0) {
                $lines[] = sprintf('[Soll] Moeglichst kein %s', $shiftLabel);
            } else {
                $lines[] = sprintf(
                    '[Soll] %s: moeglichst max. %d in %s',
                    $shiftLabel,
                    $limit->maxCount,
                    $limit->period->formatGerman(),
                );
            }
        }

        if ($softBlockedWeekdays !== []) {
            $lines[] = '[Soll] Moeglichst frei: '.self::formatWeekdays($softBlockedWeekdays);
        }

        if ($preferredShiftTypeIds !== []) {
            $labels = array_map(
                static fn (string $id): string => $shiftTypeNamesById[$id] ?? $id,
                $preferredShiftTypeIds,
            );
            $lines[] = '[Soll] Bevorzugt: '.implode(', ', $labels);
        }

        return array_values(array_unique($lines));
    }

    /**
     * @param list<int> $weekdays
     */
    private static function formatWeekdays(array $weekdays): string
    {
        if ($weekdays === []) {
            return 'Keine';
        }

        return implode(', ', array_map(
            static fn (int $day): string => self::WEEKDAY_LABELS[$day] ?? (string) $day,
            $weekdays,
        ));
    }

    private static function parseMinutes(string $hhmm): int
    {
        [$hour, $minute] = explode(':', $hhmm);

        return (((int) $hour) * 60) + (int) $minute;
    }
}
