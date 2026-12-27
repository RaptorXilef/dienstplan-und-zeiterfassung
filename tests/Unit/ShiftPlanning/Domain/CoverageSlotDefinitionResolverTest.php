<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\EmployeeSchedulingProfileRecord;
use App\Contracts\Workspace\EmployeeShiftAllowanceRecord;
use App\Contracts\Workspace\FairnessPolicyRecord;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\CoverageSlotDefinitionResolver;
use PHPUnit\Framework\TestCase;

final class CoverageSlotDefinitionResolverTest extends TestCase
{
    public function testReturnsFallbackDefaultsWhenNoStaffingRulesExist(): void
    {
        $resolver = new CoverageSlotDefinitionResolver();
        $slots = $resolver->resolveSlotDefinitions(AutomationConfigRecord::withDefaultShiftTypes());

        // Uses default shift types FD (06:15-07:30), KZ (09:30-14:30), SD (16:30-17:30)
        self::assertSame(375, $slots['early']['startMinutes']);
        self::assertSame(450, $slots['early']['endMinutes']);
        self::assertSame('F', $slots['early']['shortLabel']);
        self::assertSame(1, $slots['early']['byDay'][1]['minStaff']);
        self::assertFalse($slots['early']['byDay'][1]['hasRule']);
        self::assertSame(0, $slots['early']['byDay'][6]['minStaff']);

        self::assertSame(570, $slots['core']['startMinutes']);
        self::assertSame(870, $slots['core']['endMinutes']);
        self::assertSame(2, $slots['core']['byDay'][3]['minStaff']);

        self::assertSame(990, $slots['late']['startMinutes']);
        self::assertSame(1050, $slots['late']['endMinutes']);
        self::assertSame(1, $slots['late']['byDay'][5]['minStaff']);
        self::assertSame(0, $slots['late']['byDay'][7]['minStaff']);
    }

    public function testReturnsHardcodedFallbackWindowsWhenShiftTypesAlsoEmpty(): void
    {
        $resolver = new CoverageSlotDefinitionResolver();
        $slots = $resolver->resolveSlotDefinitions(AutomationConfigRecord::empty());

        self::assertSame(360, $slots['early']['startMinutes']);
        self::assertSame(480, $slots['early']['endMinutes']);
        self::assertSame(540, $slots['core']['startMinutes']);
        self::assertSame(840, $slots['core']['endMinutes']);
        self::assertSame(960, $slots['late']['startMinutes']);
        self::assertSame(1050, $slots['late']['endMinutes']);
    }

    public function testAggregatesFacilityAndAreaScopedActiveRulesAndIgnoresInactiveOrOtherAreaRules(): void
    {
        $areaA = AreaId::fromString('01950000-0000-7000-8000-000000000101');
        $areaB = AreaId::fromString('01950000-0000-7000-8000-000000000102');

        $earlyType = new ShiftTypeRecord('st-early', 'FD', 'Fruehdienst', 6, 30, 7, 45, 0);
        $coreType = new ShiftTypeRecord('st-core', 'KZ', 'Kernzeit', 9, 0, 14, 0, 1);
        $lateType = new ShiftTypeRecord('st-late', 'SD', 'Spaetdienst', 16, 15, 17, 30, 2);

        $config = new AutomationConfigRecord(
            shiftTypes: [$earlyType, $coreType, $lateType],
            staffingRules: [
                // Facility-wide active early rule Mo-Fr
                new StaffingRuleRecord(
                    id: 'r-early-fac',
                    name: 'Fruehdienst Haus',
                    areaId: null,
                    weekdays: [1, 2, 3, 4, 5],
                    shiftTypeId: 'st-early',
                    startHour: 6,
                    startMinute: 30,
                    endHour: 7,
                    endMinute: 45,
                    minStaff: 1,
                    idealStaff: 2,
                    minQualifiedAdults: 1,
                    requireKeyHolder: true,
                    isActive: true,
                ),
                // Area A core rule Mo-Do + Saturday special
                new StaffingRuleRecord(
                    id: 'r-core-a',
                    name: 'Kernzeit Gruppe A',
                    areaId: $areaA,
                    weekdays: [1, 2, 3, 4, 6],
                    shiftTypeId: 'st-core',
                    startHour: 9,
                    startMinute: 0,
                    endHour: 14,
                    endMinute: 0,
                    minStaff: 3,
                    idealStaff: 4,
                    minQualifiedAdults: 2,
                    requireKeyHolder: false,
                    isActive: true,
                ),
                // Area B late rule (should be ignored when Area A is selected)
                new StaffingRuleRecord(
                    id: 'r-late-b',
                    name: 'Spaet Gruppe B',
                    areaId: $areaB,
                    weekdays: [1, 2, 3, 4, 5],
                    shiftTypeId: 'st-late',
                    startHour: 16,
                    startMinute: 15,
                    endHour: 17,
                    endMinute: 30,
                    minStaff: 2,
                    idealStaff: 2,
                    isActive: true,
                ),
                // Inactive late rule (must be ignored)
                new StaffingRuleRecord(
                    id: 'r-late-off',
                    name: 'Deaktiviert',
                    areaId: null,
                    weekdays: [1, 2, 3, 4, 5],
                    shiftTypeId: 'st-late',
                    startHour: 16,
                    startMinute: 15,
                    endHour: 17,
                    endMinute: 30,
                    minStaff: 5,
                    idealStaff: 5,
                    isActive: false,
                ),
                // Window-based late rule without shiftTypeId
                new StaffingRuleRecord(
                    id: 'r-late-win',
                    name: 'Spaet Fenster',
                    areaId: null,
                    weekdays: [1, 2, 3, 4, 5],
                    shiftTypeId: null,
                    startHour: 16,
                    startMinute: 30,
                    endHour: 17,
                    endMinute: 30,
                    minStaff: 1,
                    idealStaff: 2,
                    minQualifiedAdults: 1,
                    requireKeyHolder: true,
                    isActive: true,
                ),
            ],
            fairnessPolicy: new FairnessPolicyRecord(earlyShiftTypeCode: 'FD', lateShiftTypeCode: 'SD'),
        );

        $resolver = new CoverageSlotDefinitionResolver();
        $slotsAreaA = $resolver->resolveSlotDefinitions($config, $areaA);

        self::assertTrue($slotsAreaA['early']['byDay'][1]['hasRule']);
        self::assertSame(1, $slotsAreaA['early']['byDay'][1]['minStaff']);
        self::assertSame(2, $slotsAreaA['early']['byDay'][1]['idealStaff']);
        self::assertSame(1, $slotsAreaA['early']['byDay'][1]['minQualifiedAdults']);
        self::assertTrue($slotsAreaA['early']['byDay'][1]['requireKeyHolder']);

        // Core rule active Mo-Do and Sa, inactive Fr and So
        self::assertTrue($slotsAreaA['core']['byDay'][1]['hasRule']);
        self::assertSame(3, $slotsAreaA['core']['byDay'][1]['minStaff']);
        self::assertSame(4, $slotsAreaA['core']['byDay'][1]['idealStaff']);
        self::assertFalse($slotsAreaA['core']['byDay'][5]['hasRule']);
        self::assertSame(0, $slotsAreaA['core']['byDay'][5]['minStaff']);
        self::assertTrue($slotsAreaA['core']['byDay'][6]['hasRule']);
        self::assertSame(3, $slotsAreaA['core']['byDay'][6]['minStaff']);

        // Late rule uses facility window rule (minStaff 1, NOT Area B's 2 and NOT inactive 5)
        self::assertSame(990, $slotsAreaA['late']['startMinutes']);
        self::assertSame(1050, $slotsAreaA['late']['endMinutes']);
        self::assertSame(1, $slotsAreaA['late']['byDay'][5]['minStaff']);
        self::assertTrue($slotsAreaA['late']['byDay'][5]['requireKeyHolder']);
    }

    public function testResolvesEmployeeProfileMetaWithAndWithoutExplicitSchedulingProfile(): void
    {
        $areaA = AreaId::fromString('01950000-0000-7000-8000-000000000101');
        $areaB = AreaId::fromString('01950000-0000-7000-8000-000000000102');
        $staffA = new StaffMemberRecord(
            id: StaffId::fromString('01950000-0000-7000-8000-000000000201'),
            displayName: 'Clara Default',
            personnelNumber: null,
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            secondaryAreaIds: [$areaB],
        );

        $staffB = new StaffMemberRecord(
            id: StaffId::fromString('01950000-0000-7000-8000-000000000202'),
            displayName: 'Dora Restricted',
            personnelNumber: null,
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 4,
            weeklyHours: 30.0,
            annualLeaveDays: 24.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 1,
            isActive: true,
        );

        $defaultTypes = AutomationConfigRecord::defaultShiftTypes();
        $fdId = $defaultTypes[0]->id;
        $sdId = $defaultTypes[4]->id;

        $profileB = new EmployeeSchedulingProfileRecord(
            staffId: $staffB->id,
            autoScheduleEnabled: true,
            allowedWeekdays: [1, 2, 3, 4],
            earliestStartHour: 7,
            earliestStartMinute: 30,
            latestEndHour: 17,
            latestEndMinute: 30,
            allowSecondaryAreas: false,
            shiftAllowances: [
                new EmployeeShiftAllowanceRecord(shiftTypeId: $fdId, maxPerWeek: 0),
                new EmployeeShiftAllowanceRecord(shiftTypeId: $sdId, allowedWeekdays: [1, 3], maxPerWeek: 2),
            ],
        );

        $config = AutomationConfigRecord::withDefaultShiftTypes()->withEmployeeProfiles([$profileB]);
        $resolver = new CoverageSlotDefinitionResolver();

        $metaA = $resolver->resolveEmployeeProfileMeta($config, $staffA);
        self::assertSame([1, 2, 3, 4, 5], $metaA['allowedWeekdays']);
        self::assertSame(0, $metaA['earliestStartMinutes']);
        self::assertSame(1439, $metaA['latestEndMinutes']);
        self::assertTrue($metaA['allowSecondaryAreas']);
        self::assertSame([], $metaA['blockedEarlyWeekdays']);
        self::assertSame(5, $metaA['earlyMaxPerWeek']);

        $metaB = $resolver->resolveEmployeeProfileMeta($config, $staffB);
        self::assertSame([1, 2, 3, 4], $metaB['allowedWeekdays']);
        self::assertSame(450, $metaB['earliestStartMinutes']);
        self::assertSame(1050, $metaB['latestEndMinutes']);
        self::assertFalse($metaB['allowSecondaryAreas']);
        self::assertSame([1, 2, 3, 4, 5], $metaB['blockedEarlyWeekdays']);
        self::assertSame(0, $metaB['earlyMaxPerWeek']);
        self::assertSame([2, 4, 5], $metaB['blockedLateWeekdays']);
        self::assertSame(2, $metaB['lateMaxPerWeek']);
    }

    public function testResolveRuleDefinitionsReturnsFallbackDefaultsAndAllConfiguredFacilityAndAreaRules(): void
    {
        $resolver = new CoverageSlotDefinitionResolver();

        // 1. No custom rules -> 3 fallback default rules (F, K, S)
        $defaults = $resolver->resolveRuleDefinitions(AutomationConfigRecord::withDefaultShiftTypes(), []);
        self::assertCount(3, $defaults);
        self::assertSame(['F', 'K', 'S'], array_column($defaults, 'shortLabel'));
        self::assertSame(['default-early', 'default-core', 'default-late'], array_column($defaults, 'id'));

        // 2. Facility-wide + two area rules -> all included when selectedAreaId is null, with collision-free shortLabels
        $areaA = AreaId::fromString('01950000-0000-7000-8000-000000000201');
        $areaB = AreaId::fromString('01950000-0000-7000-8000-000000000202');
        $areaNames = [
            $areaA->toString() => 'Krippe EG',
            $areaB->toString() => 'Krippe OG',
        ];

        $config = new AutomationConfigRecord(
            shiftTypes: AutomationConfigRecord::defaultShiftTypes(),
            staffingRules: [
                new StaffingRuleRecord(
                    id: 'r-fac-early',
                    name: 'Fruehdienst Haus',
                    areaId: null,
                    weekdays: [1, 2, 3, 4, 5],
                    shiftTypeId: null,
                    startHour: 6,
                    startMinute: 15,
                    endHour: 7,
                    endMinute: 30,
                    minStaff: 1,
                    idealStaff: 2,
                    requireKeyHolder: true,
                ),
                new StaffingRuleRecord(
                    id: 'r-area-a',
                    name: 'Krippe EG Kern',
                    areaId: $areaA,
                    weekdays: [1, 2, 3, 4, 5],
                    shiftTypeId: null,
                    startHour: 9,
                    startMinute: 0,
                    endHour: 14,
                    endMinute: 0,
                    minStaff: 2,
                    idealStaff: 3,
                    minQualifiedAdults: 1,
                ),
                new StaffingRuleRecord(
                    id: 'r-area-b',
                    name: 'Krippe OG Kern',
                    areaId: $areaB,
                    weekdays: [1, 2, 3, 4, 5],
                    shiftTypeId: null,
                    startHour: 9,
                    startMinute: 0,
                    endHour: 14,
                    endMinute: 0,
                    minStaff: 2,
                ),
                new StaffingRuleRecord(
                    id: 'r-inactive',
                    name: 'Inaktive Regel',
                    areaId: null,
                    weekdays: [1],
                    shiftTypeId: null,
                    startHour: 12,
                    startMinute: 0,
                    endHour: 13,
                    endMinute: 0,
                    minStaff: 1,
                    isActive: false,
                ),
            ],
        );

        $allRules = $resolver->resolveRuleDefinitions($config, $areaNames, null);
        self::assertCount(3, $allRules);
        self::assertSame('F', $allRules[0]['shortLabel']);
        self::assertTrue($allRules[0]['requireKeyHolder']);
        self::assertSame('Gesamthaus', $allRules[0]['scopeLabel']);

        // Short labels must be unique even when both areas share prefix "Kr"
        $shortLabels = array_column($allRules, 'shortLabel');
        self::assertSame(count($shortLabels), count(array_unique($shortLabels)));

        // Filtering by areaA includes facility-wide + areaA only (never areaB)
        $scopedRules = $resolver->resolveRuleDefinitions($config, $areaNames, $areaA);
        self::assertCount(2, $scopedRules);
        self::assertSame(['r-fac-early', 'r-area-a'], array_column($scopedRules, 'id'));
    }

    public function testExpandsEachAreaStaffingRuleAcrossAllActiveAreasAndRespectsAreaFilter(): void
    {
        $areaKrippe = AreaId::fromString('01950000-0000-7000-8000-000000000301');
        $areaElementar = AreaId::fromString('01950000-0000-7000-8000-000000000302');
        $areaHort = AreaId::fromString('01950000-0000-7000-8000-000000000303');
        $areaNames = [
            $areaKrippe->toString() => 'Krippe',
            $areaElementar->toString() => 'Elementar',
            $areaHort->toString() => 'Hort',
        ];

        $config = new AutomationConfigRecord(
            shiftTypes: AutomationConfigRecord::defaultShiftTypes(),
            staffingRules: [
                new StaffingRuleRecord(
                    id: 'r-each-core',
                    name: 'Kernzeit je Bereich',
                    areaId: null,
                    weekdays: [1, 2, 3, 4, 5],
                    shiftTypeId: null,
                    startHour: 9,
                    startMinute: 0,
                    endHour: 14,
                    endMinute: 0,
                    minStaff: 2,
                    idealStaff: 3,
                    scopeMode: StaffingRuleScopeMode::EachArea,
                ),
            ],
        );

        $resolver = new CoverageSlotDefinitionResolver();
        $expandedAll = $resolver->resolveRuleDefinitions($config, $areaNames, null);
        self::assertCount(3, $expandedAll);

        // Sorted alphabetically by area name: Elementar, Hort, Krippe
        self::assertSame(['Elementar', 'Hort', 'Krippe'], array_column($expandedAll, 'scopeLabel'));
        self::assertSame(
            [
                'r-each-core:'.$areaElementar->toString(),
                'r-each-core:'.$areaHort->toString(),
                'r-each-core:'.$areaKrippe->toString(),
            ],
            array_column($expandedAll, 'id'),
        );
        self::assertSame(['ElK', 'HoK', 'KrK'], array_column($expandedAll, 'shortLabel'));

        // Area filter restricts expansion to the selected area only
        $filtered = $resolver->resolveRuleDefinitions($config, $areaNames, $areaHort);
        self::assertCount(1, $filtered);
        self::assertSame('Hort', $filtered[0]['scopeLabel']);
        self::assertSame($areaHort->toString(), $filtered[0]['areaId']);
    }
}
