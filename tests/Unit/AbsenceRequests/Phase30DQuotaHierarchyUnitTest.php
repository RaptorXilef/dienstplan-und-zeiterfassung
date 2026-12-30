<?php

declare(strict_types=1);

namespace App\Tests\Unit\AbsenceRequests;

use App\AbsenceRequests\Domain\AbsenceEmployeeConfirmationStatus;
use App\AbsenceRequests\Domain\AbsenceQuotaEvaluator;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\AnnualCalendarRequestInput;
use App\AbsenceRequests\Domain\OccupiedAbsenceRecord;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class Phase30DQuotaHierarchyUnitTest extends TestCase
{
    public function testThreeTierHierarchyEnforcesAreaOverrideOtherAreasHouseCapAndNovemberRevert(): void
    {
        $areaX = AreaId::fromString('01950000-0000-7000-8000-00000000000a');
        $areaY = AreaId::fromString('01950000-0000-7000-8000-00000000000b');
        $areaZ = AreaId::fromString('01950000-0000-7000-8000-00000000000c');

        $rules = [
            new QuotaRuleDefinition('r-global', 'Haus-Limit', null, null, null, 4, true, QuotaRuleDefinition::SCOPE_GLOBAL_FACILITY),
            new QuotaRuleDefinition('r-area', 'Bereichs-Standard', null, null, 2, null, true, QuotaRuleDefinition::SCOPE_GENERAL_AREA),
            new QuotaRuleDefinition('r-x-oct', 'Bereich X Oktober', '2027-10-01', '2027-10-31', 1, null, true, QuotaRuleDefinition::SCOPE_AREA_SPECIFIC, $areaX->toString()),
        ];

        $evaluator = new AbsenceQuotaEvaluator();
        $expander = new WorkdayRangeExpander();
        $reqStaff = StaffId::fromString('01950000-0000-7000-8000-000000000199');
        $s1 = StaffId::fromString('01950000-0000-7000-8000-000000000101');
        $s2 = StaffId::fromString('01950000-0000-7000-8000-000000000102');
        $s3 = StaffId::fromString('01950000-0000-7000-8000-000000000103');
        $s4 = StaffId::fromString('01950000-0000-7000-8000-000000000104');

        // 15.10.2027: Area X has 1 absent -> 2nd request in Area X MUST violate Tier-3 cap (max 1)
        $oct15 = $expander->expand('2027-10-15', '2027-10-15');
        $resX = $evaluator->evaluate(
            $oct15,
            $reqStaff,
            $areaX,
            'Bereich X',
            [new OccupiedAbsenceRecord('2027-10-15', $s1, $areaX)],
            $rules,
        );
        self::assertTrue($resX->hasQuotaConflict);
        self::assertTrue($resX->days[0]->isAreaOverQuota);
        self::assertFalse($resX->days[0]->isFacilityOverQuota);
        self::assertSame(1, $resX->days[0]->areaMaxAllowed);
        self::assertSame(4, $resX->days[0]->facilityMaxAllowed);
        self::assertTrue($resX->days[0]->isAreaOverride);
        self::assertSame('Bereich X Oktober', $resX->days[0]->areaRuleName);
        self::assertSame('Haus-Limit', $resX->days[0]->facilityRuleName);

        // 15.10.2027: Area Y still has Tier-2 cap (max 2) -> 2nd request in Area Y is ALLOWED
        $resY = $evaluator->evaluate(
            $oct15,
            $reqStaff,
            $areaY,
            'Bereich Y',
            [new OccupiedAbsenceRecord('2027-10-15', $s2, $areaY)],
            $rules,
        );
        self::assertFalse($resY->hasQuotaConflict);
        self::assertSame(2, $resY->days[0]->areaMaxAllowed);
        self::assertFalse($resY->days[0]->isAreaOverride);

        // 15.10.2027: 4 already absent across other areas -> 5th request in Area Z hits Tier-1 Global cap (max 4)
        $resHouse = $evaluator->evaluate(
            $oct15,
            $reqStaff,
            $areaZ,
            'Bereich Z',
            [
                new OccupiedAbsenceRecord('2027-10-15', $s1, $areaX),
                new OccupiedAbsenceRecord('2027-10-15', $s2, $areaY),
                new OccupiedAbsenceRecord('2027-10-15', $s3, $areaY),
                new OccupiedAbsenceRecord('2027-10-15', $s4, $areaZ),
            ],
            $rules,
        );
        self::assertTrue($resHouse->hasQuotaConflict);
        self::assertFalse($resHouse->days[0]->isAreaOverQuota);
        self::assertTrue($resHouse->days[0]->isFacilityOverQuota);

        // 01.11.2027: Area X reverts back to Tier-2 General Per-Area cap (max 2)
        $nov01 = $expander->expand('2027-11-01', '2027-11-01');
        $resXNov = $evaluator->evaluate(
            $nov01,
            $reqStaff,
            $areaX,
            'Bereich X',
            [new OccupiedAbsenceRecord('2027-11-01', $s1, $areaX)],
            $rules,
        );
        self::assertFalse($resXNov->hasQuotaConflict);
        self::assertSame(2, $resXNov->days[0]->areaMaxAllowed);
        self::assertFalse($resXNov->days[0]->isAreaOverride);
    }

    public function testTier3RelaxationIsAlwaysHardCappedByTier1Global(): void
    {
        $areaLarge = AreaId::fromString('01950000-0000-7000-8000-00000000001a');
        $areaOther = AreaId::fromString('01950000-0000-7000-8000-00000000001b');

        $rules = [
            new QuotaRuleDefinition('g', 'Haus max 4', null, null, null, 4, true, QuotaRuleDefinition::SCOPE_GLOBAL_FACILITY),
            new QuotaRuleDefinition('a', 'Standard max 2', null, null, 2, null, true, QuotaRuleDefinition::SCOPE_GENERAL_AREA),
            new QuotaRuleDefinition('s', 'Grossbereich max 3', null, null, 3, null, true, QuotaRuleDefinition::SCOPE_AREA_SPECIFIC, $areaLarge->toString()),
        ];

        $evaluator = new AbsenceQuotaEvaluator();
        $day = (new WorkdayRangeExpander())->expand('2027-07-07', '2027-07-07');
        $reqStaff = StaffId::fromString('01950000-0000-7000-8000-000000000299');

        $res = $evaluator->evaluate(
            $day,
            $reqStaff,
            $areaLarge,
            'Grossbereich',
            [
                new OccupiedAbsenceRecord('2027-07-07', StaffId::fromString('01950000-0000-7000-8000-000000000201'), $areaLarge),
                new OccupiedAbsenceRecord('2027-07-07', StaffId::fromString('01950000-0000-7000-8000-000000000202'), $areaLarge),
                new OccupiedAbsenceRecord('2027-07-07', StaffId::fromString('01950000-0000-7000-8000-000000000203'), $areaOther),
                new OccupiedAbsenceRecord('2027-07-07', StaffId::fromString('01950000-0000-7000-8000-000000000204'), $areaOther),
            ],
            $rules,
        );

        self::assertTrue($res->hasQuotaConflict);
        self::assertFalse($res->days[0]->isAreaOverQuota, 'Tier-3 allows 3 in areaLarge');
        self::assertTrue($res->days[0]->isFacilityOverQuota, 'Tier-1 Global max 4 MUST still block the 5th house-wide absence');
    }

    public function testOverlappingRulesWithinSameTierAndLegacyCombinedCompatibility(): void
    {
        $areaA = AreaId::fromString('01950000-0000-7000-8000-00000000002a');
        $rules = [
            new QuotaRuleDefinition('leg', 'Bestandsregel', null, null, 3, 5),
            new QuotaRuleDefinition('g-strict', 'Strenges Haus', '2027-08-01', '2027-08-31', null, 3, true, QuotaRuleDefinition::SCOPE_GLOBAL_FACILITY),
            new QuotaRuleDefinition('g-loose', 'Lockeres Haus', '2027-08-01', '2027-08-31', null, 6, true, QuotaRuleDefinition::SCOPE_GLOBAL_FACILITY),
            new QuotaRuleDefinition('a-strict', 'Strenger Bereich', '2027-08-01', '2027-08-31', 1, null, true, QuotaRuleDefinition::SCOPE_GENERAL_AREA),
        ];

        $evaluator = new AbsenceQuotaEvaluator();
        $caps = $evaluator->resolveCapsForDateAndArea('2027-08-10', $areaA, $rules);
        self::assertNotNull($caps);
        self::assertSame(3, $caps->facilityMaxAllowed);
        self::assertSame(1, $caps->areaMaxAllowed);
        self::assertSame('Strenges Haus / Lockeres Haus', $caps->facilityRuleName);

        // Outside August, legacy_combined supplies both Tier-1 and Tier-2 caps seamlessly
        $capsDefault = $evaluator->resolveCapsForDateAndArea('2027-05-10', $areaA, $rules);
        self::assertNotNull($capsDefault);
        self::assertSame(5, $capsDefault->facilityMaxAllowed);
        self::assertSame(3, $capsDefault->areaMaxAllowed);
    }

    public function testAllFullDayAbsenceTypesCountAndHourlySickHolidayDoNot(): void
    {
        $customCode = new ScheduleCodeDefinition(
            id: 'sb-1',
            code: 'SB',
            fullName: 'Sonderbildung',
            effect: ScheduleCodeEffect::PaidNeutralDay,
        );
        $catalog = ScheduleCodeCatalog::merge(facilityCodes: [$customCode]);
        $evaluator = new AbsenceQuotaEvaluator();

        self::assertTrue($evaluator->isQuotaRelevantScheduleNote('U', scheduleCatalog: $catalog));
        self::assertTrue($evaluator->isQuotaRelevantScheduleNote('AZV', scheduleCatalog: $catalog));
        self::assertTrue($evaluator->isQuotaRelevantScheduleNote('RT', scheduleCatalog: $catalog));
        self::assertTrue($evaluator->isQuotaRelevantScheduleNote('Mehrzeit', scheduleCatalog: $catalog));
        self::assertTrue($evaluator->isQuotaRelevantScheduleNote('BU', scheduleCatalog: $catalog));
        self::assertTrue($evaluator->isQuotaRelevantScheduleNote('Bildungsurlaub', scheduleCatalog: $catalog));
        self::assertTrue($evaluator->isQuotaRelevantScheduleNote('SB', scheduleCatalog: $catalog));

        // Excluded: sick leave, Frei, holidays
        self::assertFalse($evaluator->isQuotaRelevantScheduleNote('K', scheduleCatalog: $catalog));
        self::assertFalse($evaluator->isQuotaRelevantScheduleNote('KO', scheduleCatalog: $catalog));
        self::assertFalse($evaluator->isQuotaRelevantScheduleNote('Frei', scheduleCatalog: $catalog));
        self::assertFalse($evaluator->isQuotaRelevantScheduleNote('Feiertag', scheduleCatalog: $catalog));

        // Annual calendar projection counts BU + custom SB, excludes hourly OvertimeReductionHourly, and surfaces Tier-3 override
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-0000000000f1');
        $areaX = AreaId::fromString('01950000-0000-7000-8000-0000000000a1');
        $areaY = AreaId::fromString('01950000-0000-7000-8000-0000000000a2');

        $staff1 = new StaffMemberRecord(StaffId::fromString('01950000-0000-7000-8000-000000000301'), 'Anna BU', 'P-1', $areaX, false, 5, 39.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true);
        $staff2 = new StaffMemberRecord(StaffId::fromString('01950000-0000-7000-8000-000000000302'), 'Berta SB', 'P-2', $areaY, false, 5, 39.0, 30.0, 0.0, 0, 0.0, 0.0, 1, true);
        $staff3 = new StaffMemberRecord(StaffId::fromString('01950000-0000-7000-8000-000000000303'), 'Carl Std', 'P-3', $areaY, false, 5, 39.0, 30.0, 0.0, 0, 0.0, 0.0, 2, true);

        // 2027-10-15 is Friday of ISO week 41 (2027)
        $week41 = new WeekScheduleRecord(
            weekNumber: 41,
            employeeRows: [
                new EmployeeWeekRecord($staff1->id, [5 => new DayEntryRecord(dayOfWeek: 5, dayNote: 'BU')]),
                new EmployeeWeekRecord($staff2->id, [5 => new DayEntryRecord(dayOfWeek: 5, dayNote: 'SB')]),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita 30D',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($areaX, $facilityId, 'Bereich X', 0),
                new FacilityAreaSummary($areaY, $facilityId, 'Bereich Y', 1),
            ],
            staffMembers: [$staff1, $staff2, $staff3],
            weeks: [$week41],
            scheduleCodeTemplates: [$customCode],
        );

        $projection = $evaluator->buildManagementAnnualCalendar(
            year: 2027,
            selectedAreaId: null,
            allowedAreaIds: [],
            snapshotsByYear: [2027 => $snapshot],
            absenceRequests: [
                new AnnualCalendarRequestInput(
                    requestId: 'req-hourly',
                    staffId: $staff3->id,
                    type: AbsenceRequestType::OvertimeReductionHourly,
                    status: AbsenceRequestStatus::Approved,
                    startDateIso: '2027-10-15',
                    endDateIso: '2027-10-15',
                    effectiveLabel: 'Mehrzeitabbau (stundenweise)',
                    customCode: null,
                    recordedByManagement: false,
                    employeeConfirmationStatus: AbsenceEmployeeConfirmationStatus::NotRequired,
                    hourlyWindow: '14:00-16:00',
                ),
            ],
            sickLeaves: [],
            outgoingSecondmentsByStaff: [],
            rules: [
                new QuotaRuleDefinition('r-global', 'Haus-Limit', null, null, null, 4, true, QuotaRuleDefinition::SCOPE_GLOBAL_FACILITY),
                new QuotaRuleDefinition('r-area', 'Bereichs-Standard', null, null, 2, null, true, QuotaRuleDefinition::SCOPE_GENERAL_AREA),
                new QuotaRuleDefinition('r-x-oct', 'Bereich X Oktober', '2027-10-01', '2027-10-31', 1, null, true, QuotaRuleDefinition::SCOPE_AREA_SPECIFIC, $areaX->toString()),
            ],
            areasById: [$areaX->toString() => 'Bereich X', $areaY->toString() => 'Bereich Y'],
            facilityDayNoticesByYearWeek: [],
            canViewSensitive: true,
            todayIso: '2027-01-05',
            effectiveScheduleCodeCatalog: $catalog,
        );

        $day = $projection->daysByDateIso['2027-10-15'];
        self::assertNotNull($day->ruleStatus);
        // BU + SB counted = 2; hourly OvertimeReductionHourly NOT counted!
        self::assertSame(2, $day->ruleStatus->facilityCurrentCount);
        self::assertSame(4, $day->ruleStatus->facilityMaxAllowed);
        // Area X reached its Tier-3 cap (1/1), beating Area Y (1/2)!
        self::assertSame('Bereich X', $day->ruleStatus->areaName);
        self::assertSame(1, $day->ruleStatus->areaCurrentCount);
        self::assertSame(1, $day->ruleStatus->areaMaxAllowed);
        self::assertTrue($day->ruleStatus->isAreaReached);
        self::assertTrue($day->ruleStatus->isAreaSpecificOverride);
        self::assertSame('Bereich X Oktober', $day->ruleStatus->areaRuleName);
        self::assertSame('Haus-Limit', $day->ruleStatus->facilityRuleName);
    }
}
