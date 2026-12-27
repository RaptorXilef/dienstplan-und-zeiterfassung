<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation\Domain\Rules;

use App\Automation\Domain\Rules\EffectiveEmployeeRulesResolver;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeShiftAllowanceRecord;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class EffectiveEmployeeRulesResolverTest extends TestCase
{
    public function testComposesMultipleTemplatesAndRemovesOneNonDestructively(): void
    {
        $resolver = new EffectiveEmployeeRulesResolver();
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-00000000a001');

        $shiftTypes = [
            'st-fd' => new ShiftTypeRecord('st-fd', 'FD', 'Fruehdienst', 6, 15, 7, 30),
            'st-sd' => new ShiftTypeRecord('st-sd', 'SD', 'Spaetdienst', 15, 0, 17, 30),
        ];

        $tplNoEarly = new RuleTemplateRecord(
            id: 'tpl-no-early',
            name: 'Kein Fruehdienst',
            priority: RulePriority::Must,
            excludedShiftTypeIds: ['st-fd'],
            earliestStartTime: '08:00',
        );
        $tplMaxLate60d = new RuleTemplateRecord(
            id: 'tpl-late-60d',
            name: 'Max. 2 Spaetdienste / 60 Tage',
            priority: RulePriority::Must,
            maxShiftTypeId: 'st-sd',
            maxShiftCount: 2,
            maxShiftPeriod: RollingRulePeriod::days(60),
        );
        $tplPreferFridayOff = new RuleTemplateRecord(
            id: 'tpl-fri-soft',
            name: 'Freitag moeglichst frei',
            priority: RulePriority::Should,
            blockedWeekdays: [5],
        );

        $templatesById = [
            $tplNoEarly->id => $tplNoEarly,
            $tplMaxLate60d->id => $tplMaxLate60d,
            $tplPreferFridayOff->id => $tplPreferFridayOff,
        ];

        // Direct profile has custom latest end (16:30), custom preferred start (08:30), and Wednesday custom rule
        $directProfile = new EmployeeSchedulingProfileRecord(
            staffId: $staffId,
            autoScheduleEnabled: true,
            allowedWeekdays: [1, 2, 4, 5],
            earliestStartHour: 7,
            earliestStartMinute: 30,
            latestEndHour: 16,
            latestEndMinute: 30,
            preferredStartHour: 8,
            preferredStartMinute: 30,
            allowSecondaryAreas: true,
            shiftAllowances: [
                new EmployeeShiftAllowanceRecord('st-sd', maxPerWeek: 1),
            ],
            assignedRuleTemplateIds: ['tpl-no-early', 'tpl-late-60d', 'tpl-fri-soft', 'deleted-stale-id'],
        );

        $resolved = $resolver->resolve($directProfile, $templatesById, $shiftTypes);

        // Stale template ID ignored, 3 valid templates applied
        self::assertCount(3, $resolved->appliedTemplates);
        self::assertSame([], $resolved->conflicts);
        self::assertSame('08:00', $resolved->effectiveProfile->earliestStartFormatted());
        self::assertSame('16:30', $resolved->effectiveProfile->latestEndFormatted());
        self::assertSame([1, 2, 4, 5], $resolved->effectiveProfile->allowedWeekdays);
        self::assertSame([5], $resolved->softBlockedWeekdays);
        self::assertSame(0, $resolved->effectiveProfile->findShiftAllowance('st-fd')?->maxPerWeek);
        self::assertCount(1, $resolved->hardRollingLimits);
        self::assertSame(2, $resolved->hardRollingLimits[0]->maxCount);
        self::assertSame('60 Tage', $resolved->hardRollingLimits[0]->period->formatGerman());

        // Now remove ONLY 'tpl-no-early' -> other templates AND all direct custom rules stay 100% intact!
        $afterRemoval = $directProfile->withAssignedRuleTemplateIds(['tpl-late-60d', 'tpl-fri-soft']);
        $resolvedAfter = $resolver->resolve($afterRemoval, $templatesById, $shiftTypes);

        self::assertCount(2, $resolvedAfter->appliedTemplates);
        self::assertSame('07:30', $resolvedAfter->effectiveProfile->earliestStartFormatted());
        self::assertSame('16:30', $resolvedAfter->effectiveProfile->latestEndFormatted());
        self::assertSame('08:30', $resolvedAfter->effectiveProfile->preferredStartFormatted());
        self::assertSame([1, 2, 4, 5], $resolvedAfter->effectiveProfile->allowedWeekdays);
        self::assertNull($resolvedAfter->effectiveProfile->findShiftAllowance('st-fd'));
        self::assertSame(1, $resolvedAfter->effectiveProfile->findShiftAllowance('st-sd')?->maxPerWeek);
        self::assertCount(1, $resolvedAfter->hardRollingLimits);
        self::assertSame([5], $resolvedAfter->softBlockedWeekdays);
    }

    public function testDetectsContradictoryMustTemplatesWithoutThrowing(): void
    {
        $resolver = new EffectiveEmployeeRulesResolver();
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-00000000a002');

        $tplLateStart = new RuleTemplateRecord(
            id: 'tpl-after-14',
            name: 'Ab 14 Uhr',
            priority: RulePriority::Must,
            earliestStartTime: '14:00',
        );
        $tplEarlyEnd = new RuleTemplateRecord(
            id: 'tpl-before-12',
            name: 'Bis 12 Uhr',
            priority: RulePriority::Must,
            latestEndTime: '12:00',
        );

        $profile = new EmployeeSchedulingProfileRecord(
            staffId: $staffId,
            assignedRuleTemplateIds: ['tpl-after-14', 'tpl-before-12'],
        );

        $resolved = $resolver->resolve(
            directProfile: $profile,
            templatesById: [
                'tpl-after-14' => $tplLateStart,
                'tpl-before-12' => $tplEarlyEnd,
            ],
            shiftTypesById: [],
        );

        self::assertNotEmpty($resolved->conflicts);
        self::assertFalse($resolved->effectiveProfile->autoScheduleEnabled);
        self::assertStringContainsString('14:00', $resolved->conflicts[0]);
        self::assertStringContainsString('12:00', $resolved->conflicts[0]);
        // Conflicting time window rolls back safely to direct profile bounds
        self::assertSame('06:15', $resolved->effectiveProfile->earliestStartFormatted());
        self::assertSame('17:30', $resolved->effectiveProfile->latestEndFormatted());
    }

    public function testResolvesAllMustAndShouldBranchesSummariesConflictsAndDefaultProfileDiffs(): void
    {
        $resolver = new EffectiveEmployeeRulesResolver();
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-00000000a003');
        $shiftTypes = [
            'st-fd' => new ShiftTypeRecord('st-fd', 'FD', 'Fruehdienst', 6, 15, 7, 30),
            'st-kz' => new ShiftTypeRecord('st-kz', 'KZ', 'Kernzeit', 8, 0, 14, 0),
            'st-sd' => new ShiftTypeRecord('st-sd', 'SD', 'Spaetdienst', 15, 0, 17, 30),
            'st-ss' => new ShiftTypeRecord('st-ss', 'SS', 'Spaetschicht', 16, 0, 16, 30),
        ];

        // 1. Clean default profile produces zero custom summaries and hasCustomRules = false
        $defaultProfile = new EmployeeSchedulingProfileRecord(
            staffId: $staffId,
            autoScheduleEnabled: true,
            allowedWeekdays: [1, 2, 3, 4, 5],
            earliestStartHour: 7,
            earliestStartMinute: 0,
            latestEndHour: 17,
            latestEndMinute: 0,
            allowSecondaryAreas: false,
        );
        $cleanResolved = $resolver->resolve($defaultProfile, [], $shiftTypes, $defaultProfile);
        self::assertFalse($cleanResolved->hasCustomRules);
        self::assertSame([], $cleanResolved->customRuleSummaries);
        self::assertSame([], $cleanResolved->effectiveSummaryLines);
        self::assertSame([], $cleanResolved->conflicts);

        // 2. Direct profile with rolling limit, month cap, preferred/allowed weekdays, and secondary area diff
        $directCustom = new EmployeeSchedulingProfileRecord(
            staffId: $staffId,
            autoScheduleEnabled: true,
            allowedWeekdays: [1, 2, 3, 4, 5],
            earliestStartHour: 7,
            earliestStartMinute: 30,
            latestEndHour: 16,
            latestEndMinute: 30,
            preferredStartHour: 8,
            preferredStartMinute: 15,
            allowSecondaryAreas: true,
            shiftAllowances: [
                new EmployeeShiftAllowanceRecord(
                    shiftTypeId: 'st-fd',
                    allowedWeekdays: [1, 2],
                    preferredWeekdays: [1],
                    maxPerWeek: 2,
                    rollingLimitCount: 4,
                    rollingLimitPeriod: RollingRulePeriod::days(30),
                ),
                new EmployeeShiftAllowanceRecord(
                    shiftTypeId: 'st-kz',
                    maxPerWeek: 5,
                    maxPerMonth: 8,
                ),
                new EmployeeShiftAllowanceRecord(
                    shiftTypeId: 'st-ss',
                    maxPerWeek: 0,
                ),
            ],
            assignedRuleTemplateIds: [
                'tpl-must-block',
                'tpl-must-zero-cap',
                'tpl-must-no-sec',
                'tpl-should-exclude',
                'tpl-should-prefer',
            ],
        );

        $templates = [
            'tpl-must-block' => new RuleTemplateRecord(
                id: 'tpl-must-block',
                name: 'Muss Zeitfenster',
                priority: RulePriority::Must,
                blockedWeekdays: [4],
                earliestStartTime: '07:00', // earlier than direct 07:30 -> must NOT loosen 07:30!
                latestEndTime: '16:00', // tighter than direct 16:30 -> tightens to 16:00!
            ),
            'tpl-must-zero-cap' => new RuleTemplateRecord(
                id: 'tpl-must-zero-cap',
                name: 'Muss Null Spaetdienst',
                priority: RulePriority::Must,
                maxShiftTypeId: 'st-sd',
                maxShiftCount: 0,
                maxShiftPeriod: RollingRulePeriod::weeks(2),
            ),
            'tpl-must-no-sec' => new RuleTemplateRecord(
                id: 'tpl-must-no-sec',
                name: 'Kein Zweitbereich',
                priority: RulePriority::Must,
                allowSecondaryAreas: false,
            ),
            'tpl-should-exclude' => new RuleTemplateRecord(
                id: 'tpl-should-exclude',
                name: 'Soll Ausschluss',
                priority: RulePriority::Should,
                blockedWeekdays: [4, 5], // 4 already hard-blocked -> only 5 in softBlockedWeekdays
                excludedShiftTypeIds: ['st-sd', 'st-kz'], // st-sd is hard-excluded via maxShiftCount=0 -> only st-kz gets soft limit!
            ),
            'tpl-should-prefer' => new RuleTemplateRecord(
                id: 'tpl-should-prefer',
                name: 'Soll Wunschpaket',
                priority: RulePriority::Should,
                preferredShiftTypeIds: ['st-fd', 'st-sd', 'st-ss', 'st-extra'], // st-sd hard-excluded; st-ss has maxPerWeek=0; st-fd merges preferred days; st-extra creates new allowance
                preferredWeekdays: [2, 3, 4], // 4 already hard-blocked -> only [2, 3]
                maxShiftTypeId: 'st-fd',
                maxShiftCount: 3,
                maxShiftPeriod: RollingRulePeriod::months(1),
                allowSecondaryAreas: true, // must NOT override Must allowSecondaryAreas=false!
            ),
        ];

        $resolved = $resolver->resolve($directCustom, $templates, $shiftTypes, $defaultProfile);

        self::assertTrue($resolved->hasCustomRules);
        self::assertSame('07:30', $resolved->effectiveProfile->earliestStartFormatted());
        self::assertSame('16:00', $resolved->effectiveProfile->latestEndFormatted());
        self::assertSame([1, 2, 3, 5], $resolved->effectiveProfile->allowedWeekdays);
        self::assertFalse($resolved->effectiveProfile->allowSecondaryAreas);
        self::assertSame([5], $resolved->softBlockedWeekdays);
        self::assertSame(['st-fd', 'st-ss', 'st-extra'], $resolved->preferredShiftTypeIds);

        // Hard rolling limits: direct 'Einzelregel' + template 'tpl-must-zero-cap'
        self::assertCount(2, $resolved->hardRollingLimits);
        self::assertSame('Einzelregel', $resolved->hardRollingLimits[0]->sourceLabel);
        self::assertNull($resolved->hardRollingLimits[0]->sourceTemplateId);
        self::assertSame('tpl-must-zero-cap', $resolved->hardRollingLimits[1]->sourceTemplateId);
        self::assertSame(0, $resolved->hardRollingLimits[1]->maxCount);

        // Soft rolling limits: st-kz excluded (maxCount=0, 1 week) + st-fd soft cap (maxCount=3, 1 month)
        self::assertCount(2, $resolved->softRollingLimits);
        self::assertSame('st-kz', $resolved->softRollingLimits[0]->shiftTypeId);
        self::assertSame(0, $resolved->softRollingLimits[0]->maxCount);
        self::assertSame('1 Woche', $resolved->softRollingLimits[0]->period->formatGerman());
        self::assertSame('st-fd', $resolved->softRollingLimits[1]->shiftTypeId);
        self::assertSame(3, $resolved->softRollingLimits[1]->maxCount);

        // Merged preferred weekdays on st-fd ([1] + [2, 3] = [1, 2, 3]), untouched maxPerWeek=0 on st-ss, new allowance on st-extra
        $fdAllowance = $resolved->effectiveProfile->findShiftAllowance('st-fd');
        self::assertNotNull($fdAllowance);
        self::assertSame([1, 2, 3], $fdAllowance->preferredWeekdays);
        self::assertSame([1, 2], $fdAllowance->allowedWeekdays);
        self::assertSame(2, $fdAllowance->maxPerWeek);

        $ssAllowance = $resolved->effectiveProfile->findShiftAllowance('st-ss');
        self::assertNotNull($ssAllowance);
        self::assertSame(0, $ssAllowance->maxPerWeek);
        self::assertSame([], $ssAllowance->preferredWeekdays);

        $extraAllowance = $resolved->effectiveProfile->findShiftAllowance('st-extra');
        self::assertNotNull($extraAllowance);
        self::assertSame([2, 3], $extraAllowance->preferredWeekdays);

        // Direct custom summaries & effective summary lines assertions
        self::assertContains('Zeitfenster 07:30-16:30 Uhr', $resolved->customRuleSummaries);
        self::assertContains('Wunschbeginn 08:15 Uhr', $resolved->customRuleSummaries);
        self::assertContains('Zweitbereiche erlaubt', $resolved->customRuleSummaries);
        self::assertContains('Fruehdienst: nur Mo, Di, bevorzugt Mo, max. 2/Woche, max. 4 in 30 Tage', $resolved->customRuleSummaries);
        self::assertContains('Kernzeit: max. 8/Monat', $resolved->customRuleSummaries);
        self::assertContains('Kein Spaetschicht', $resolved->customRuleSummaries);

        self::assertContains('[Muss] Spaetdienst: max. 0 in 2 Wochen', $resolved->effectiveSummaryLines);
        self::assertContains('[Soll] Moeglichst kein Kernzeit', $resolved->effectiveSummaryLines);
        self::assertContains('[Soll] Fruehdienst: moeglichst max. 3 in 1 Monat', $resolved->effectiveSummaryLines);
        self::assertContains('[Soll] Moeglichst frei: Fr', $resolved->effectiveSummaryLines);
        self::assertContains('[Soll] Bevorzugt: Fruehdienst, Spaetschicht, st-extra', $resolved->effectiveSummaryLines);

        // 3. Should allowSecondaryAreas=true succeeds when no Must template forbids it
        $secOffProfile = new EmployeeSchedulingProfileRecord(
            staffId: $staffId,
            autoScheduleEnabled: false,
            allowSecondaryAreas: false,
            assignedRuleTemplateIds: ['tpl-should-sec'],
        );
        $secResolved = $resolver->resolve(
            $secOffProfile,
            ['tpl-should-sec' => new RuleTemplateRecord('tpl-should-sec', 'Soll Zweitbereich', RulePriority::Should, allowSecondaryAreas: true)],
            $shiftTypes,
            null,
        );
        self::assertTrue($secResolved->effectiveProfile->allowSecondaryAreas);
        self::assertContains('Automatische Einplanung deaktiviert', $secResolved->customRuleSummaries);
        self::assertContains('Keine Zweitbereiche', $secResolved->customRuleSummaries);

        // 4. Full weekday wipeout conflict AND exact earliest === latest boundary conflict
        $wipeoutResolved = $resolver->resolve(
            new EmployeeSchedulingProfileRecord(
                staffId: $staffId,
                allowedWeekdays: [1, 2],
                assignedRuleTemplateIds: ['tpl-wipe-days', 'tpl-start-12', 'tpl-end-12'],
            ),
            [
                'tpl-wipe-days' => new RuleTemplateRecord('tpl-wipe-days', 'Keine Tage', RulePriority::Must, blockedWeekdays: [1, 2]),
                'tpl-start-12' => new RuleTemplateRecord('tpl-start-12', 'Ab 12', RulePriority::Must, earliestStartTime: '12:00'),
                'tpl-end-12' => new RuleTemplateRecord('tpl-end-12', 'Bis 12', RulePriority::Must, latestEndTime: '12:00'),
            ],
            $shiftTypes,
        );
        self::assertCount(2, $wipeoutResolved->conflicts);
        self::assertStringContainsString('keine erlaubten Wochentage', $wipeoutResolved->conflicts[0]);
        self::assertStringContainsString('12:00', $wipeoutResolved->conflicts[1]);
        self::assertFalse($wipeoutResolved->effectiveProfile->autoScheduleEnabled);
        self::assertContains('Tage: Keine', $wipeoutResolved->effectiveSummaryLines);
    }
}
