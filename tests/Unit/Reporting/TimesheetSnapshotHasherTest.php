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

    public function testV2HashCoversHeaderReasonStatusRevocationAndTailBoundaryFieldsWhileV1RemainsBackwardCompatible(): void
    {
        $baseDay = $this->createDayView(
            1,
            '2026-11-01',
            480,
            480,
            30,
            '',
            [['start' => '08:00', 'end' => '16:30', 'label' => '08:00-16:30', 'isRemote' => false]],
            actualCorrectionReason: 'Urspruenglicher Grund',
            physicalPresenceLabel: '08:00-16:30',
            spontaneousOvertimeReason: 'Elterngespraech',
            trackedConfirmationStatus: 'confirmed_by_employee',
        );
        $baseCredit = new TimesheetOvertimeCreditView(
            id: '019a0000-0000-7000-8000-000000000010',
            creditDateIso: '2026-11-05',
            creditDateLabel: '05.11.2026',
            minutes: 30,
            formattedSignedDuration: '+00:30',
            decimalHours: 0.5,
            reason: 'Teamabend',
            grantedByName: 'Leitung',
            grantedAtFormatted: '06.11.2026 09:00',
            isActive: false,
            revokedAtFormatted: '07.11.2026 09:00',
            revokedByName: 'Leitung',
            revocationReason: 'Doppelt eingetragen',
        );

        $baseView = $this->createTimesheetView(days: [$baseDay], credits: [$baseCredit], tailBoundaryDeltaMinutes: 0);
        $baseV2 = $this->hasher->hash($baseView);
        $baseV1 = $this->hasher->hash($baseView, TimesheetSnapshotHasher::LEGACY_SNAPSHOT_VERSION_V1);

        self::assertSame('v2', $baseV2->version);
        self::assertSame('v1', $baseV1->version);
        self::assertNotSame($baseV1->sha256Hash, $baseV2->sha256Hash);

        // Mutating each v2 header/totals field MUST flip v2 hash while leaving v1 hash unchanged
        $mutations = [
            $this->createTimesheetView(days: [$baseDay], credits: [$baseCredit], staffDisplayName: 'Alex Geaendert'),
            $this->createTimesheetView(days: [$baseDay], credits: [$baseCredit], personnelNumber: 'PN-999'),
            $this->createTimesheetView(days: [$baseDay], credits: [$baseCredit], facilityName: 'Kita Neu'),
            $this->createTimesheetView(days: [$baseDay], credits: [$baseCredit], areaName: 'Elementar'),
            $this->createTimesheetView(days: [$baseDay], credits: [$baseCredit], tailBoundaryDeltaMinutes: 45),
            $this->createTimesheetView(days: [$this->createDayView(1, '2026-11-01', 480, 480, 30, '', [['start' => '08:00', 'end' => '16:30', 'label' => '08:00-16:30', 'isRemote' => false]], actualCorrectionReason: 'Anderer Grund', physicalPresenceLabel: '08:00-16:30', spontaneousOvertimeReason: 'Elterngespraech', trackedConfirmationStatus: 'confirmed_by_employee')], credits: [$baseCredit]),
            $this->createTimesheetView(days: [$this->createDayView(1, '2026-11-01', 480, 480, 30, '', [['start' => '08:00', 'end' => '16:30', 'label' => '08:00-16:30', 'isRemote' => false]], actualCorrectionReason: 'Urspruenglicher Grund', physicalPresenceLabel: '08:00-17:00', spontaneousOvertimeReason: 'Elterngespraech', trackedConfirmationStatus: 'confirmed_by_employee')], credits: [$baseCredit]),
            $this->createTimesheetView(days: [$this->createDayView(1, '2026-11-01', 480, 480, 30, '', [['start' => '08:00', 'end' => '16:30', 'label' => '08:00-16:30', 'isRemote' => false]], actualCorrectionReason: 'Urspruenglicher Grund', physicalPresenceLabel: '08:00-16:30', spontaneousOvertimeReason: 'Vertretung', trackedConfirmationStatus: 'confirmed_by_employee')], credits: [$baseCredit]),
            $this->createTimesheetView(days: [$this->createDayView(1, '2026-11-01', 480, 480, 30, '', [['start' => '08:00', 'end' => '16:30', 'label' => '08:00-16:30', 'isRemote' => false]], actualCorrectionReason: 'Urspruenglicher Grund', physicalPresenceLabel: '08:00-16:30', spontaneousOvertimeReason: 'Elterngespraech', trackedConfirmationStatus: 'disputed_by_employee')], credits: [$baseCredit]),
            $this->createTimesheetView(days: [$baseDay], credits: [
                new TimesheetOvertimeCreditView(
                    id: $baseCredit->id,
                    creditDateIso: $baseCredit->creditDateIso,
                    creditDateLabel: $baseCredit->creditDateLabel,
                    minutes: $baseCredit->minutes,
                    formattedSignedDuration: $baseCredit->formattedSignedDuration,
                    decimalHours: $baseCredit->decimalHours,
                    reason: $baseCredit->reason,
                    grantedByName: $baseCredit->grantedByName,
                    grantedAtFormatted: $baseCredit->grantedAtFormatted,
                    isActive: false,
                    revokedAtFormatted: $baseCredit->revokedAtFormatted,
                    revokedByName: $baseCredit->revokedByName,
                    revocationReason: 'Geaenderter Stornogrund',
                ),
            ]),
        ];

        foreach ($mutations as $mutatedView) {
            self::assertNotSame($baseV2->sha256Hash, $this->hasher->hash($mutatedView)->sha256Hash);
            self::assertSame($baseV1->sha256Hash, $this->hasher->hash($mutatedView, TimesheetSnapshotHasher::LEGACY_SNAPSHOT_VERSION_V1)->sha256Hash);
        }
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
        ?string $actualCorrectionReason = null,
        ?string $physicalPresenceLabel = null,
        ?string $spontaneousOvertimeReason = null,
        ?string $trackedConfirmationStatus = null,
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
            trackedConfirmationStatus: $trackedConfirmationStatus,
            actualCorrectionReason: $actualCorrectionReason,
            physicalPresenceLabel: $physicalPresenceLabel,
            spontaneousOvertimeReason: $spontaneousOvertimeReason,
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
        string $facilityName = 'Kita Muster',
        string $staffDisplayName = 'Alex Beispiel',
        ?string $personnelNumber = 'PN-100',
        ?string $areaName = 'Krippe',
        int $tailBoundaryDeltaMinutes = 0,
    ): EmployeeTimesheetView {
        return new EmployeeTimesheetView(
            facilityId: '019a0000-0000-7000-8000-000000000100',
            facilityName: $facilityName,
            workspaceLoaded: true,
            isDirty: $isDirty,
            staffId: '019a0000-0000-7000-8000-000000000200',
            staffDisplayName: $staffDisplayName,
            personnelNumber: $personnelNumber,
            areaName: $areaName,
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
            tailBoundaryDeltaMinutes: $tailBoundaryDeltaMinutes,
        );
    }
}
