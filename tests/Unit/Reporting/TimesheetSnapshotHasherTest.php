<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\Contracts\Facility\OvertimeCalculationSource;
use App\Reporting\Application\EmployeeTimesheet\EmployeeTimesheetView;
use App\Reporting\Application\EmployeeTimesheet\TimesheetDayView;
use App\Reporting\Application\EmployeeTimesheet\TimesheetOvertimeCreditView;
use App\Reporting\Application\Signature\TimesheetSnapshotHasher;
use App\Reporting\Domain\TimesheetSignatureStatus;
use PHPUnit\Framework\TestCase;

final class TimesheetSnapshotHasherTest extends TestCase
{
    private TimesheetSnapshotHasher $hasher;

    protected function setUp(): void
    {
        $this->hasher = new TimesheetSnapshotHasher();
    }

    public function testIdenticalTimesheetsProduceIdenticalSha256HashIndependentOfDisplayFieldsAndOrdering(): void
    {
        $day1 = $this->createDayView(1, '2026-11-01', 480, 480, 30, 'Fruehdienst', [['start' => '08:00', 'end' => '16:30', 'label' => '08:00-16:30', 'isRemote' => false]]);
        $day2 = $this->createDayView(2, '2026-11-02', 480, 480, 0, 'U', []);

        $creditA = new TimesheetOvertimeCreditView(
            id: '019a0000-0000-7000-8000-000000000001',
            creditDateIso: '2026-11-05',
            creditDateLabel: '05.11.2026',
            minutes: 60,
            formattedSignedDuration: '+01:00',
            decimalHours: 1.0,
            reason: 'Elternabend',
            grantedByName: 'Leitung A',
            grantedAtFormatted: '06.11.2026 09:00',
            isActive: true,
        );
        $creditB = new TimesheetOvertimeCreditView(
            id: '019a0000-0000-7000-8000-000000000002',
            creditDateIso: '2026-11-12',
            creditDateLabel: '12.11.2026',
            minutes: 30,
            formattedSignedDuration: '+00:30',
            decimalHours: 0.5,
            reason: 'Teamabend',
            grantedByName: 'Leitung B',
            grantedAtFormatted: '13.11.2026 10:15',
            isActive: true,
        );

        $viewA = $this->createTimesheetView(
            days: [$day1, $day2],
            credits: [$creditA, $creditB],
            referenceDateIso: '2026-12-01',
            isDirty: false,
            printDensity: 'normal',
        );

        // Different day order, different credit order, different volatile UI/display fields
        $viewB = $this->createTimesheetView(
            days: [$day2, $day1],
            credits: [$creditB, $creditA],
            referenceDateIso: '2027-03-15',
            isDirty: true,
            printDensity: 'tight',
        );

        $resultA = $this->hasher->hash($viewA);
        $resultB = $this->hasher->hash($viewB);

        self::assertSame(TimesheetSnapshotHasher::SNAPSHOT_VERSION, $resultA->version);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $resultA->sha256Hash);
        self::assertSame($resultA->canonicalJson, $resultB->canonicalJson);
        self::assertSame($resultA->sha256Hash, $resultB->sha256Hash);
        self::assertSame(TimesheetSignatureStatus::Valid, $this->hasher->evaluateStatus($resultA->sha256Hash, $resultB->sha256Hash));
    }

    public function testChangingSingleMinuteOrAbsenceCodeFlipsHashToChangedAfterSignature(): void
    {
        $baseDay = $this->createDayView(1, '2026-11-01', 480, 480, 30, '', [['start' => '08:00', 'end' => '16:30', 'label' => '08:00-16:30', 'isRemote' => false]]);
        $baseHash = $this->hasher->hash($this->createTimesheetView(days: [$baseDay], totalNetMinutes: 480))->sha256Hash;

        // 1 minute difference
        $modifiedMinuteDay = $this->createDayView(1, '2026-11-01', 480, 481, 30, '', [['start' => '08:00', 'end' => '16:31', 'label' => '08:00-16:31', 'isRemote' => false]]);
        $minuteHash = $this->hasher->hash($this->createTimesheetView(days: [$modifiedMinuteDay], totalNetMinutes: 481))->sha256Hash;
        self::assertNotSame($baseHash, $minuteHash);
        self::assertSame(TimesheetSignatureStatus::ChangedAfterSignature, $this->hasher->evaluateStatus($baseHash, $minuteHash));

        // 1 absence code / remark difference
        $modifiedRemarkDay = $this->createDayView(1, '2026-11-01', 480, 480, 30, 'K', [['start' => '08:00', 'end' => '16:30', 'label' => '08:00-16:30', 'isRemote' => false]]);
        $remarkHash = $this->hasher->hash($this->createTimesheetView(days: [$modifiedRemarkDay], totalNetMinutes: 480))->sha256Hash;
        self::assertNotSame($baseHash, $remarkHash);
        self::assertSame(TimesheetSignatureStatus::ChangedAfterSignature, $this->hasher->evaluateStatus($baseHash, $remarkHash));

        // Unsigned when no active signature hash exists
        self::assertSame(TimesheetSignatureStatus::Unsigned, $this->hasher->evaluateStatus(null, $baseHash));
    }

    /**
     * @param list<array{start: string, end: string, label: string, isRemote: bool}> $workBlocks
     */
    private function createDayView(
        int $dayOfMonth,
        string $isoDate,
        int $targetMinutes,
        int $netMinutes,
        int $breakMinutes,
        string $remark,
        array $workBlocks,
    ): TimesheetDayView {
        return new TimesheetDayView(
            dayOfMonth: $dayOfMonth,
            isoDate: $isoDate,
            dateLabel: sprintf('%02d.11.', $dayOfMonth),
            weekdayShort: 'Mo',
            isWeekend: false,
            isFuture: false,
            hasEntry: true,
            block1Start: $workBlocks[0]['start'] ?? null,
            block1End: $workBlocks[0]['end'] ?? null,
            block2Start: null,
            block2End: null,
            breakMinutes: $breakMinutes,
            weeklyHoursReference: 39.0,
            targetMinutes: $targetMinutes,
            targetFormatted: '08:00',
            targetDecimal: 8.0,
            netMinutes: $netMinutes,
            netFormatted: '08:00',
            netDecimal: 8.0,
            dailyDeltaMinutes: $netMinutes - $targetMinutes,
            dailyDeltaFormatted: '+00:00',
            runningOvertimeMinutes: 0,
            runningOvertimeFormatted: '+00:00',
            runningOvertimeDecimal: 0.0,
            remark: $remark,
            remarkOverride: null,
            expandedScheduleNote: '',
            manualCorrectionDecimal: null,
            manualCorrectionMinutes: 0,
            trackedTimeUsed: true,
            workBlocks: $workBlocks,
        );
    }

    /**
     * @param list<TimesheetDayView>            $days
     * @param list<TimesheetOvertimeCreditView> $credits
     */
    private function createTimesheetView(
        array $days,
        array $credits = [],
        int $totalNetMinutes = 960,
        string $referenceDateIso = '2026-12-01',
        bool $isDirty = false,
        string $printDensity = 'normal',
    ): EmployeeTimesheetView {
        return new EmployeeTimesheetView(
            facilityId: '019a0000-0000-7000-8000-000000000100',
            facilityName: 'Kita Muster',
            workspaceLoaded: true,
            isDirty: $isDirty,
            staffId: '019a0000-0000-7000-8000-000000000200',
            staffDisplayName: 'Alex Beispiel',
            personnelNumber: 'PN-100',
            areaName: 'Krippe',
            year: 2026,
            month: 11,
            monthName: 'November',
            isCompletedMonth: true,
            documentTitle: 'Arbeitszeiterfassung',
            referenceDateIso: $referenceDateIso,
            carryoverFromPreviousMonthMinutes: 60,
            carryoverFromPreviousMonthFormatted: '+01:00',
            carryoverFromPreviousMonthDecimal: 1.0,
            closingOvertimeMinutes: 120,
            closingOvertimeFormatted: '+02:00',
            closingOvertimeDecimal: 2.0,
            showSignatures: true,
            verificationStatement: 'Bestaetigung',
            totalTargetMinutes: 960,
            totalTargetFormatted: '16:00',
            totalTargetDecimal: 16.0,
            totalNetMinutes: $totalNetMinutes,
            totalNetFormatted: '16:00',
            totalNetDecimal: 16.0,
            totalBreakMinutes: 30,
            canEditRemarks: false,
            days: $days,
            selectableStaff: [],
            previousYear: 2026,
            previousMonth: 10,
            nextYear: 2026,
            nextMonth: 12,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            usesTrackedTime: true,
            overtimeCredits: $credits,
            totalOvertimeCreditMinutes: 90,
            printDensity: $printDensity,
        );
    }
}
