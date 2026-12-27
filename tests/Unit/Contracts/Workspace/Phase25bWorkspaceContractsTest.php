<?php

declare(strict_types=1);

namespace App\Tests\Unit\Contracts\Workspace;

use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeShiftAllowanceRecord;
use App\Contracts\Workspace\FairnessLimitRuleRecord;
use App\Contracts\Workspace\FairnessLimitTargetMode;
use App\Contracts\Workspace\FairnessPolicyRecord;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;

final class Phase25bWorkspaceContractsTest extends TestCase
{
    public function testStaffingRuleScopeModeNormalizationAndWeekendDays(): void
    {
        $areaId = AreaId::fromString('01950000-0000-7000-8000-000000000101');

        // Legacy construction derives Facility vs Area automatically
        $facRule = new StaffingRuleRecord(
            id: 'r-fac',
            name: 'Haus',
            areaId: null,
            weekdays: [1, 2, 3, 4, 5, 6, 7],
            shiftTypeId: null,
            startHour: 7,
            startMinute: 0,
            endHour: 12,
            endMinute: 0,
            minStaff: 1,
        );
        self::assertSame(StaffingRuleScopeMode::Facility, $facRule->scopeMode);
        self::assertNull($facRule->areaId);
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $facRule->weekdays);

        $areaRule = new StaffingRuleRecord(
            id: 'r-area',
            name: 'Bereich',
            areaId: $areaId,
            weekdays: [6, 7],
            shiftTypeId: null,
            startHour: 8,
            startMinute: 0,
            endHour: 12,
            endMinute: 0,
            minStaff: 1,
        );
        self::assertSame(StaffingRuleScopeMode::Area, $areaRule->scopeMode);
        self::assertNotNull($areaRule->areaId);

        // EachArea normalizes areaId to null even if passed accidentally
        $eachAreaRule = new StaffingRuleRecord(
            id: 'r-each',
            name: 'Jeder Bereich',
            areaId: $areaId,
            weekdays: [1, 2, 3, 4, 5],
            shiftTypeId: null,
            startHour: 9,
            startMinute: 0,
            endHour: 14,
            endMinute: 0,
            minStaff: 2,
            scopeMode: StaffingRuleScopeMode::EachArea,
        );
        self::assertSame(StaffingRuleScopeMode::EachArea, $eachAreaRule->scopeMode);
        self::assertNull($eachAreaRule->areaId);
        self::assertSame('Jeder aktive Bereich einzeln', StaffingRuleScopeMode::EachArea->label());

        // Area scope without areaId throws
        $this->expectException(\InvalidArgumentException::class);
        new StaffingRuleRecord(
            id: 'r-bad',
            name: 'Fehlend',
            areaId: null,
            weekdays: [1],
            shiftTypeId: null,
            startHour: 8,
            startMinute: 0,
            endHour: 10,
            endMinute: 0,
            minStaff: 1,
            scopeMode: StaffingRuleScopeMode::Area,
        );
    }

    public function testFairnessLimitRuleRecordValidationRoundTripAndGermanSummary(): void
    {
        $shiftRule = new FairnessLimitRuleRecord(
            id: 'fl-late-week',
            targetMode: FairnessLimitTargetMode::ShiftType,
            period: RollingRulePeriod::weeks(1),
            shiftTypeCode: 'spaetdienst',
            weekdays: [5, 6],
            maxMust: 2,
            maxShould: 1,
            label: 'Wochenend-Spaet',
        );

        self::assertTrue($shiftRule->matchesWeekday(5));
        self::assertTrue($shiftRule->matchesWeekday(6));
        self::assertFalse($shiftRule->matchesWeekday(1));
        self::assertNull($shiftRule->startMinutes());
        self::assertNull($shiftRule->endMinutes());

        $summary = $shiftRule->summarizeGerman(['spaetdienst' => 'Spaetdienst']);
        self::assertStringContainsString('Spaetdienst (Fr, Sa)', $summary);
        self::assertStringContainsString('Soll 1x', $summary);
        self::assertStringContainsString('Muss max. 2x', $summary);
        self::assertStringContainsString('1 Woche', $summary);

        $rehydrated = FairnessLimitRuleRecord::fromArray($shiftRule->toArray());
        self::assertSame($shiftRule->toArray(), $rehydrated->toArray());

        $rangeRule = new FairnessLimitRuleRecord(
            id: 'fl-afternoon',
            targetMode: FairnessLimitTargetMode::ManualRange,
            period: RollingRulePeriod::days(30),
            startTime: '14:00',
            endTime: '17:30',
            maxMust: 4,
        );
        self::assertSame(840, $rangeRule->startMinutes());
        self::assertSame(1050, $rangeRule->endMinutes());
        self::assertTrue($rangeRule->matchesWeekday(7));
        self::assertStringContainsString('14:00-17:30 Uhr', $rangeRule->summarizeGerman());

        $rehydratedRange = FairnessLimitRuleRecord::fromArray($rangeRule->toArray());
        self::assertSame($rangeRule->toArray(), $rehydratedRange->toArray());
    }

    #[DoesNotPerformAssertions]
    public function testFairnessLimitRuleRejectsInvalidCombinations(): void
    {
        $cases = [
            // maxShould > maxMust
            static fn (): FairnessLimitRuleRecord => new FairnessLimitRuleRecord(
                id: 'bad-1',
                targetMode: FairnessLimitTargetMode::ShiftType,
                period: RollingRulePeriod::weeks(1),
                shiftTypeCode: 'sd',
                maxMust: 1,
                maxShould: 2,
            ),
            // neither maxMust nor maxShould
            static fn (): FairnessLimitRuleRecord => new FairnessLimitRuleRecord(
                id: 'bad-2',
                targetMode: FairnessLimitTargetMode::ShiftType,
                period: RollingRulePeriod::weeks(1),
                shiftTypeCode: 'sd',
            ),
            // ShiftType with manual times
            static fn (): FairnessLimitRuleRecord => new FairnessLimitRuleRecord(
                id: 'bad-3',
                targetMode: FairnessLimitTargetMode::ShiftType,
                period: RollingRulePeriod::weeks(1),
                shiftTypeCode: 'sd',
                startTime: '14:00',
                endTime: '17:00',
                maxMust: 2,
            ),
            // ManualRange with shiftTypeCode
            static fn (): FairnessLimitRuleRecord => new FairnessLimitRuleRecord(
                id: 'bad-4',
                targetMode: FairnessLimitTargetMode::ManualRange,
                period: RollingRulePeriod::weeks(1),
                shiftTypeCode: 'sd',
                startTime: '14:00',
                endTime: '17:00',
                maxMust: 2,
            ),
            // ManualRange with end <= start
            static fn (): FairnessLimitRuleRecord => new FairnessLimitRuleRecord(
                id: 'bad-5',
                targetMode: FairnessLimitTargetMode::ManualRange,
                period: RollingRulePeriod::weeks(1),
                startTime: '17:00',
                endTime: '14:00',
                maxMust: 2,
            ),
        ];

        foreach ($cases as $index => $factory) {
            try {
                $factory();
                self::fail(sprintf('Case #%d should have thrown InvalidArgumentException.', $index));
            } catch (\InvalidArgumentException) {
            }
        }
    }

    public function testFairnessPolicyLegacySynthesisAndExplicitUnifiedRules(): void
    {
        $legacyPolicy = new FairnessPolicyRecord(
            defaultTargetLateShiftsPerWeek: 1,
            defaultMaxLateShiftsPerWeek: 2,
            maxFridayLateShiftsPerRollingWeeks: 1,
            fridayLateShiftRollingWindowWeeks: 4,
            defaultMaxLateShiftsPerWeekdayInMonth: [5 => 2, 6 => 1],
            defaultMaxEarlyShifts: 4,
            defaultEarlyShiftPeriod: RollingRulePeriod::months(1),
            defaultMaxLateShiftsLimit: 6,
            defaultLateShiftPeriod: RollingRulePeriod::days(60),
        );

        $synthesized = $legacyPolicy->effectiveLimitRules();
        self::assertCount(6, $synthesized);
        self::assertSame('legacy-late-weekly', $synthesized[0]->id);
        self::assertSame(2, $synthesized[0]->maxMust);
        self::assertSame(1, $synthesized[0]->maxShould);
        self::assertSame('legacy-friday-late', $synthesized[1]->id);
        self::assertSame([5], $synthesized[1]->weekdays);
        self::assertSame('legacy-late-rolling', $synthesized[2]->id);
        self::assertSame('legacy-late-weekday-5', $synthesized[3]->id);
        self::assertSame('legacy-late-weekday-6', $synthesized[4]->id);
        self::assertSame('legacy-early-rolling', $synthesized[5]->id);

        // Explicit empty unified rules do NOT resurrect legacy rules
        $emptyUnified = new FairnessPolicyRecord(limitRules: []);
        self::assertSame([], $emptyUnified->effectiveLimitRules());

        // Explicit unified rules are returned verbatim
        $custom = new FairnessLimitRuleRecord(
            id: 'custom-1',
            targetMode: FairnessLimitTargetMode::ManualRange,
            period: RollingRulePeriod::weeks(2),
            startTime: '15:00',
            endTime: '17:30',
            maxMust: 3,
            maxShould: 2,
        );
        $unifiedPolicy = new FairnessPolicyRecord(limitRules: [$custom]);
        self::assertCount(1, $unifiedPolicy->effectiveLimitRules());
        self::assertSame('custom-1', $unifiedPolicy->effectiveLimitRules()[0]->id);
    }

    public function testWeekendDaysAndSharedShiftTimeTemplateCsrfTokenId(): void
    {
        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000000301');
        $profile = new EmployeeSchedulingProfileRecord(
            staffId: $staffId,
            allowedWeekdays: [1, 2, 3, 4, 5, 6, 7],
            shiftAllowances: [
                new EmployeeShiftAllowanceRecord(
                    shiftTypeId: 'st-sd',
                    allowedWeekdays: [5, 6, 7],
                    preferredWeekdays: [6],
                    maxPerWeek: 6,
                    maxPerWeekdayInMonth: [6 => 2, 7 => 1],
                ),
            ],
        );
        self::assertTrue($profile->allowsWeekday(6));
        self::assertTrue($profile->allowsWeekday(7));
        self::assertTrue($profile->shiftAllowances[0]->allowsWeekday(6));
        self::assertSame(2, $profile->shiftAllowances[0]->maxForWeekdayInMonth(6));

        $tpl = new RuleTemplateRecord(
            id: 'tpl-sat-free',
            name: 'Samstag frei',
            priority: RulePriority::Must,
            blockedWeekdays: [6],
            preferredWeekdays: [7],
        );
        self::assertStringContainsString('Samstag frei', $tpl->summarizeGerman());
        self::assertStringContainsString('Bevorzugt So', $tpl->summarizeGerman());

        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000000401');
        self::assertSame(
            'schedule_time_templates_01950000-0000-7000-8000-000000000401',
            ShiftTimeTemplateRecord::csrfTokenId($facilityId),
        );
    }
}
