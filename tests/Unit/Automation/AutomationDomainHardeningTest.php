<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation;

use App\Automation\Domain\ApplyConflictMode;
use App\Automation\Domain\AutoSchedule\AutoScheduleDiagnostics;
use App\Automation\Domain\AutoSchedule\AutoScheduleDraftResult;
use App\Automation\Domain\AutoSchedule\AutoScheduleDraftWeek;
use App\Automation\Domain\DefaultStaffingRulesFactory;
use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Automation\WeekCoverageReport;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Workspace\ShiftTypeRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use PHPUnit\Framework\TestCase;

final class AutomationDomainHardeningTest extends TestCase
{
    public function testDefaultStaffingRulesFactoryLinksMatchingShiftTypesAndFallsBackWithoutThem(): void
    {
        $idGenerator = new class implements IdGeneratorInterface {
            private int $seq = 1;

            public function generateUuidV7(): string
            {
                return sprintf('019c0000-0000-7000-8000-%012d', $this->seq++);
            }

            public function generateFacilityId(): FacilityId
            {
                return FacilityId::fromString($this->generateUuidV7());
            }

            public function generateCarrierId(): CarrierId
            {
                return CarrierId::fromString($this->generateUuidV7());
            }

            public function generateUserId(): UserId
            {
                return UserId::fromString($this->generateUuidV7());
            }

            public function generateAreaId(): AreaId
            {
                return AreaId::fromString($this->generateUuidV7());
            }

            public function generateStaffId(): StaffId
            {
                return StaffId::fromString($this->generateUuidV7());
            }
        };

        $shiftTypes = [
            new ShiftTypeRecord('st-fd', 'fd', 'Fruehdienst', 6, 30, 8, 0),
            new ShiftTypeRecord('st-kz', 'KZ', 'Kernzeit', 9, 0, 14, 0),
            new ShiftTypeRecord('st-sd', 'SD', 'Spaetdienst', 16, 0, 17, 45),
        ];

        $linkedRules = DefaultStaffingRulesFactory::createKitaHortPreset($shiftTypes, $idGenerator);
        self::assertCount(3, $linkedRules);
        self::assertSame('st-fd', $linkedRules[0]->shiftTypeId);
        self::assertSame(6, $linkedRules[0]->startHour);
        self::assertSame(30, $linkedRules[0]->startMinute);
        self::assertTrue($linkedRules[0]->requireKeyHolder);
        self::assertSame('st-kz', $linkedRules[1]->shiftTypeId);
        self::assertFalse($linkedRules[1]->requireKeyHolder);
        self::assertSame('st-sd', $linkedRules[2]->shiftTypeId);
        self::assertSame(2, $linkedRules[2]->maxStaff);

        $fallbackRules = DefaultStaffingRulesFactory::createKitaHortPreset([], $idGenerator);
        self::assertCount(3, $fallbackRules);
        self::assertNull($fallbackRules[0]->shiftTypeId);
        self::assertSame(6, $fallbackRules[0]->startHour);
        self::assertSame(15, $fallbackRules[0]->startMinute);
        self::assertSame(9, $fallbackRules[1]->startHour);
        self::assertSame(16, $fallbackRules[2]->startHour);
    }

    public function testAutoScheduleDiagnosticsRoundTripAndSanitizesMalformedInput(): void
    {
        $diag = new AutoScheduleDiagnostics(
            assignedShifts: 14,
            preservedAbsences: 3,
            preservedHolidays: 1,
            preservedExistingShifts: 2,
            skippedOutOfScopeStaff: 1,
            preferencesFulfilled: 10,
            preferencesMissed: 4,
            fairnessWarnings: ['Ungleichgewicht Fruehdienst'],
            coverageExplanations: ['Montag Kernzeit unterbesetzt'],
            infoNotes: ['Hinweis 1'],
        );

        $restored = AutoScheduleDiagnostics::fromArray($diag->toArray());
        self::assertEquals($diag, $restored);

        $sanitized = AutoScheduleDiagnostics::fromArray([
            'assigned_shifts' => 'invalid',
            'fairness_warnings' => 'not-a-list',
            'coverage_explanations' => ['ok', 123, null],
            'info_notes' => ['a', 'b'],
        ]);
        self::assertSame(0, $sanitized->assignedShifts);
        self::assertSame([], $sanitized->fairnessWarnings);
        self::assertSame(['ok'], $sanitized->coverageExplanations);
        self::assertSame(['a', 'b'], $sanitized->infoNotes);
    }

    public function testAutoScheduleDraftResultAggregatesStatusAndAppliesWeeksToSnapshot(): void
    {
        $diag = new AutoScheduleDiagnostics(5, 0, 0, 0, 0, 0, 0);
        $week1 = new AutoScheduleDraftWeek(
            weekNumber: 10,
            schedule: new WeekScheduleRecord(10, []),
            coverageReport: new WeekCoverageReport(10, violationCount: 0, belowIdealCount: 1, optimalCount: 4, holidaySkippedCount: 0),
            assignedShifts: 3,
            preservedAbsences: 0,
            preservedExistingShifts: 0,
        );
        $week2 = new AutoScheduleDraftWeek(
            weekNumber: 11,
            schedule: new WeekScheduleRecord(11, []),
            coverageReport: new WeekCoverageReport(11, violationCount: 2, belowIdealCount: 0, optimalCount: 3, holidaySkippedCount: 0),
            assignedShifts: 2,
            preservedAbsences: 0,
            preservedExistingShifts: 0,
        );

        $withViolation = new AutoScheduleDraftResult(2026, 10, 11, ApplyConflictMode::PreserveAbsencesAndExisting, [$week1, $week2], $diag);
        self::assertSame(2, $withViolation->totalViolationCount());
        self::assertSame(1, $withViolation->totalBelowIdealCount());
        self::assertSame(7, $withViolation->totalOptimalCount());
        self::assertSame(CoverageStatus::Violation, $withViolation->overallStatus());

        $belowIdealOnly = new AutoScheduleDraftResult(2026, 10, 10, ApplyConflictMode::PreserveAbsencesAndExisting, [$week1], $diag);
        self::assertSame(CoverageStatus::BelowIdeal, $belowIdealOnly->overallStatus());

        $optimalWeek = new AutoScheduleDraftWeek(
            weekNumber: 12,
            schedule: new WeekScheduleRecord(12, []),
            coverageReport: new WeekCoverageReport(12, violationCount: 0, belowIdealCount: 0, optimalCount: 5, holidaySkippedCount: 0),
            assignedShifts: 5,
            preservedAbsences: 0,
            preservedExistingShifts: 0,
        );
        $optimalResult = new AutoScheduleDraftResult(2026, 12, 12, ApplyConflictMode::PreserveAbsencesAndExisting, [$optimalWeek], $diag);
        self::assertSame(CoverageStatus::Optimal, $optimalResult->overallStatus());

        $snapshot = new WorkspaceSnapshot(
            facilityId: FacilityId::fromString('019c0000-0000-7000-8000-000000000050'),
            planningYear: 2026,
            facilityName: 'Kita Test',
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            weeks: [new WeekScheduleRecord(9, []), new WeekScheduleRecord(10, [])],
        );

        $updated = $withViolation->applyToSnapshot($snapshot);
        self::assertCount(3, $updated->weeks);
    }
}
