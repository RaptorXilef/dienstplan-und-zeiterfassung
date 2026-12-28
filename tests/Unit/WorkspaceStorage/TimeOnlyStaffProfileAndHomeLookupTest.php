<?php

declare(strict_types=1);

namespace App\Tests\Unit\WorkspaceStorage;

use App\Automation\Domain\AutoSchedule\AutoScheduleRequest;
use App\Automation\Domain\AutoSchedule\AutoScheduleSolver;
use App\Automation\Domain\StaffingCoverageEvaluator;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\InvalidWorkspaceArchiveException;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\WorkspaceStorage\Infrastructure\Archive\StaffExtendedProfileCodec;
use App\WorkspaceStorage\Infrastructure\Persistence\DoctrineStaffHomeFacilityLookup;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;

final class TimeOnlyStaffProfileAndHomeLookupTest extends TestCase
{
    public function testStaffExtendedProfileCodecRoundTripsIsScheduledInRosterAndDefaultsToTrue(): void
    {
        $staffId = StaffId::fromString('019b1111-0000-7000-8000-000000000001');
        $timeOnly = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Freigestellte Leitung',
            personnelNumber: null,
            areaId: null,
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
            isScheduledInRoster: false,
        );

        // Must be detected as having extended profile data even when all other extended fields are empty
        self::assertTrue(StaffExtendedProfileCodec::hasExtendedProfileData($timeOnly));

        $encoded = StaffExtendedProfileCodec::encodeExtendedProfile($timeOnly);
        self::assertFalse($encoded['is_scheduled_in_roster']);

        $decoded = StaffExtendedProfileCodec::decodeExtendedProfile($encoded);
        self::assertFalse($decoded['isScheduledInRoster']);

        // Backward compatibility: older JSON without key defaults cleanly to true
        $legacyDecoded = StaffExtendedProfileCodec::decodeExtendedProfile([]);
        self::assertTrue($legacyDecoded['isScheduledInRoster']);

        // All 6 StaffMemberRecord::with* mutators preserve isScheduledInRoster === false
        self::assertFalse($timeOnly->withSortOrder(5)->isScheduledInRoster);
        self::assertFalse($timeOnly->withActive(false)->isScheduledInRoster);
        self::assertFalse($timeOnly->withRemoteWorkAllowed(true)->isScheduledInRoster);
        self::assertFalse($timeOnly->withExitDate('2026-12-31')->isScheduledInRoster);
        self::assertFalse($timeOnly->withOpeningBalances(2.0, 60, 0.0, 0.0)->isScheduledInRoster);
        self::assertFalse($timeOnly->withShiftTimeTemplates([])->isScheduledInRoster);
    }

    public function testStaffExtendedProfileCodecRejectsNonBooleanIsScheduledInRoster(): void
    {
        $this->expectException(InvalidWorkspaceArchiveException::class);
        StaffExtendedProfileCodec::decodeExtendedProfile(['is_scheduled_in_roster' => 'no']);
    }

    public function testAutoScheduleSolverAndCoverageEvaluatorExcludeTimeOnlyStaff(): void
    {
        $facilityId = FacilityId::fromString('019b2222-0000-7000-8000-000000000001');
        $areaId = AreaId::fromString('019b2222-0000-7000-8000-000000000010');
        $rosterStaffId = StaffId::fromString('019b2222-0000-7000-8000-000000000101');
        $timeOnlyStaffId = StaffId::fromString('019b2222-0000-7000-8000-000000000102');

        $rosterStaff = new StaffMemberRecord(
            id: $rosterStaffId,
            displayName: 'Erika Dienstplan',
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            isScheduledInRoster: true,
        );
        $timeOnlyStaff = new StaffMemberRecord(
            id: $timeOnlyStaffId,
            displayName: 'Bernd Nurzeit',
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 1,
            isActive: true,
            isScheduledInRoster: false,
        );

        $rule = new StaffingRuleRecord(
            id: 'rule-1',
            name: 'Kernzeit',
            areaId: null,
            weekdays: [1, 2, 3, 4, 5],
            shiftTypeId: null,
            startHour: 8,
            startMinute: 0,
            endHour: 14,
            endMinute: 0,
            minStaff: 1,
            minQualifiedAdults: 1,
            scopeMode: StaffingRuleScopeMode::Facility,
        );

        $config = new AutomationConfigRecord(
            shiftTypes: [
                new ShiftTypeRecord('st-fd', 'FD', 'Fruehdienst', 7, 30, 16, 0, sortOrder: 0),
            ],
            staffingRules: [$rule],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$rosterStaff, $timeOnlyStaff],
            automationConfig: $config,
        );

        // 1. AutoScheduleSolver must NEVER schedule timeOnlyStaff
        $solver = new AutoScheduleSolver();
        $draft = $solver->solve(new AutoScheduleRequest(
            snapshot: $snapshot,
            fromWeek: 6,
            toWeek: 6,
        ));

        self::assertCount(1, $draft->weeks);
        $scheduledStaffIds = array_map(
            static fn (EmployeeWeekRecord $row): string => $row->staffId->toString(),
            $draft->weeks[0]->schedule->employeeRows,
        );
        self::assertContains($rosterStaffId->toString(), $scheduledStaffIds);
        self::assertNotContains($timeOnlyStaffId->toString(), $scheduledStaffIds);

        // 2. StaffingCoverageEvaluator must NOT count timeOnlyStaff toward coverage
        $weekWithOnlyTimeOnly = new WeekScheduleRecord(
            weekNumber: 6,
            employeeRows: [
                new EmployeeWeekRecord(
                    staffId: $timeOnlyStaffId,
                    days: [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0)),
                    ],
                ),
            ],
        );

        $evaluator = new StaffingCoverageEvaluator();
        $report = $evaluator->evaluate(
            weekSchedule: $weekWithOnlyTimeOnly,
            staffMembers: [$rosterStaff, $timeOnlyStaff],
            rules: [$rule],
            planningYear: 2026,
        );

        // Even though timeOnlyStaff had a block on Monday, coverage must still be violated (0 counted)!
        self::assertGreaterThan(0, $report->violationCount);
    }

    public function testDoctrineStaffHomeFacilityLookupMemoizesAndResetsCleanly(): void
    {
        $conn = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
        $conn->executeStatement('CREATE TABLE facility (id VARCHAR(36) PRIMARY KEY, carrier_id VARCHAR(36) NULL)');
        $conn->executeStatement('CREATE TABLE staff_members (id VARCHAR(36) PRIMARY KEY, staff_id VARCHAR(36) NOT NULL, facility_id VARCHAR(36) NOT NULL, planning_year INTEGER NOT NULL, is_active INTEGER NOT NULL, extended_profile_json TEXT NULL)');

        $carrierId = '019b3333-0000-7000-8000-000000000001';
        $fac1 = '019b3333-0000-7000-8000-000000000011';
        $fac2 = '019b3333-0000-7000-8000-000000000012';
        $staffId = StaffId::fromString('019b3333-0000-7000-8000-000000000101');

        $conn->insert('facility', ['id' => $fac1, 'carrier_id' => $carrierId]);
        $conn->insert('facility', ['id' => $fac2, 'carrier_id' => $carrierId]);
        $conn->insert('staff_members', [
            'id' => 'row-1',
            'staff_id' => $staffId->toString(),
            'facility_id' => $fac1,
            'planning_year' => 2026,
            'is_active' => 1,
            'extended_profile_json' => '{"is_scheduled_in_roster":false}',
        ]);

        $lookup = new DoctrineStaffHomeFacilityLookup($conn);
        $first = $lookup->findByStaffId($staffId);
        self::assertNotNull($first);
        self::assertSame($fac1, $first->facilityId->toString());
        self::assertSame($carrierId, $first->carrierId?->toString());
        self::assertFalse($first->isScheduledInRoster);

        // Mutate DB row -> memoized lookup still returns cached $fac1 before reset()
        $conn->update('staff_members', ['facility_id' => $fac2, 'extended_profile_json' => '{"is_scheduled_in_roster":true}'], ['id' => 'row-1']);
        $cached = $lookup->findByStaffId($staffId);
        self::assertSame($fac1, $cached?->facilityId->toString());

        // After reset(), lookup reflects updated facility & flag
        $lookup->reset();
        $fresh = $lookup->findByStaffId($staffId);
        self::assertNotNull($fresh);
        self::assertSame($fac2, $fresh->facilityId->toString());
        self::assertTrue($fresh->isScheduledInRoster);
    }
}
