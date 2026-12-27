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
    }
}
