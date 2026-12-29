<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\DelegationCeiling;
use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Identity\Domain\AccountLifecyclePolicy;
use App\Identity\Domain\AccountLifecycleStatus;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\Security\TotpConfig;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\UserManagementPolicy;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Reporting\Application\EmployeeTimesheet\EmployeeTimesheetView;
use App\Reporting\Application\EmployeeTimesheet\TimesheetDayView;
use App\Reporting\Application\EmployeeTimesheet\TimesheetOvertimeCreditView;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\Reporting\Application\Security\TimesheetSignatureVisibilityPolicy;
use App\Reporting\Application\Signature\TimesheetSnapshotHasher;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\SharedKernel\Domain\UserId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\BreakCalculator;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use PHPUnit\Framework\TestCase;

final class CriticalKernelMutationHardeningTest extends TestCase
{
    public function testTimesheetSnapshotHasherCanonicalPayloadCoversAllLegallyRelevantFields(): void
    {
        $hasher = new TimesheetSnapshotHasher();

        $day = new TimesheetDayView(
            dayOfMonth: 10,
            isoDate: '2026-06-10',
            dateLabel: '10.06.2026',
            weekdayShort: 'Mi',
            isWeekend: false,
            isFuture: false,
            hasEntry: true,
            block1Start: '08:00',
            block1End: '16:30',
            block2Start: null,
            block2End: null,
            breakMinutes: 30,
            weeklyHoursReference: 38.555,
            targetMinutes: 468,
            targetFormatted: '07:48',
            targetDecimal: 7.8,
            netMinutes: 480,
            netFormatted: '08:00',
            netDecimal: 8.0,
            dailyDeltaMinutes: 12,
            dailyDeltaFormatted: '+00:12',
            runningOvertimeMinutes: 12,
            runningOvertimeFormatted: '+00:12',
            runningOvertimeDecimal: 0.2,
            remark: 'Elternabend',
            remarkOverride: null,
            expandedScheduleNote: 'Elternabend',
            manualCorrectionDecimal: 0.25,
            manualCorrectionMinutes: 15,
            trackedTimeUsed: true,
            wasRetroactivelyEdited: true,
            trackedConfirmationStatus: 'confirmed',
            actualCorrectionUsed: true,
            plannedShiftLabel: '08:00-16:00',
            actualCorrectionReason: 'Korrektur',
            physicalPresenceLabel: '08:00-16:30',
            spontaneousOvertimeReason: 'Spaetabholung',
            additionalBlocks: [],
            employeeNote: 'Notiz Mitarbeiter',
            canEditEmployeeRemarks: true,
            hasRemoteWork: true,
            remoteWorkMinutes: 60,
            isActiveDay: true,
            inactiveReason: 'Abordnung',
            rowTint: 'normal',
            workBlocks: [
                ['start' => '08:00', 'end' => '15:30', 'label' => 'Vor Ort', 'isRemote' => false],
                ['start' => '15:30', 'end' => '16:30', 'label' => 'Homeoffice', 'isRemote' => true],
            ],
            breakTimeRanges: ['12:00-12:30'],
            isAutoBreak: true,
            manualCorrectionFormatted: '+00:15',
            dayCredits: [
                ['formatted' => '+01:00', 'reason' => 'Zweiter Grund'],
                ['formatted' => '+00:30', 'reason' => 'Erster Grund'],
                ['formatted' => '+00:30', 'reason' => 'Anderer Grund'],
            ],
            hasOpenPastPunch: true,
            openPastPunchStartLabel: '08:00',
            isUnpunchedPastWorkday: true,
            continuesNextDay: true,
            continuesFromPreviousDay: true,
        );

        $view = new EmployeeTimesheetView(
            facilityId: 'fac-1',
            facilityName: 'Kita Test',
            workspaceLoaded: true,
            isDirty: false,
            staffId: 'staff-1',
            staffDisplayName: 'Kraft 1',
            personnelNumber: 'PN-1',
            areaName: 'Sterne',
            year: 2026,
            month: 6,
            monthName: 'Juni',
            isCompletedMonth: true,
            documentTitle: 'Zeiterfassung',
            referenceDateIso: '2026-07-01',
            carryoverFromPreviousMonthMinutes: 30,
            carryoverFromPreviousMonthFormatted: '+00:30',
            carryoverFromPreviousMonthDecimal: 0.5,
            closingOvertimeMinutes: 42,
            closingOvertimeFormatted: '+00:42',
            closingOvertimeDecimal: 0.7,
            showSignatures: true,
            verificationStatement: 'Bestaetigt',
            totalTargetMinutes: 468,
            totalTargetFormatted: '07:48',
            totalTargetDecimal: 7.8,
            totalNetMinutes: 480,
            totalNetFormatted: '08:00',
            totalNetDecimal: 8.0,
            totalBreakMinutes: 30,
            canEditRemarks: false,
            days: [$day],
            selectableStaff: [],
            previousYear: 2026,
            previousMonth: 5,
            nextYear: 2026,
            nextMonth: 7,
            usesTrackedTime: true,
            overtimeCredits: [
                new TimesheetOvertimeCreditView('c-2', '2026-06-12', '12.06.2026', 60, '+01:00', 1.0, 'B', 'Leitung', '12.06.', true),
                new TimesheetOvertimeCreditView('c-1', '2026-06-10', '10.06.2026', 30, '+00:30', 0.5, 'A', 'Leitung', '10.06.', false, '11.06.', 'Leitung', 'Storniert'),
            ],
            totalOvertimeCreditMinutes: 60,
            totalDeltaMinutes: 12,
            tailBoundaryDeltaMinutes: 15,
        );

        $result = $hasher->hash($view);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($result->canonicalJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(hash('sha256', $result->canonicalJson), $result->sha256Hash);
        self::assertSame('v2', $decoded['version']);
        self::assertSame('fac-1', $decoded['facility_id']);
        self::assertSame('Kita Test', $decoded['facility_name']);
        self::assertSame('staff-1', $decoded['staff_id']);
        self::assertSame('Kraft 1', $decoded['staff_display_name']);
        self::assertSame('PN-1', $decoded['personnel_number']);
        self::assertSame('Sterne', $decoded['area_name']);
        /** @var array<string, mixed> $totals */
        $totals = $decoded['totals'];
        self::assertSame(15, $totals['tail_boundary_delta_minutes']);

        /** @var list<array<string, mixed>> $days */
        $days = $decoded['days'];
        self::assertCount(1, $days);
        $d0 = $days[0];
        self::assertTrue($d0['actual_correction_used']);
        self::assertSame(30, $d0['break_minutes']);
        self::assertSame(['12:00-12:30'], $d0['break_time_ranges']);
        self::assertTrue($d0['continues_from_previous_day']);
        self::assertTrue($d0['continues_next_day']);
        self::assertSame(12, $d0['daily_delta_minutes']);
        self::assertSame('Notiz Mitarbeiter', $d0['employee_note']);
        self::assertTrue($d0['has_open_past_punch']);
        self::assertTrue($d0['has_remote_work']);
        self::assertSame('Abordnung', $d0['inactive_reason']);
        self::assertTrue($d0['is_active_day']);
        self::assertTrue($d0['is_auto_break']);
        self::assertTrue($d0['is_unpunched_past_workday']);
        self::assertSame('2026-06-10', $d0['iso_date']);
        self::assertSame(15, $d0['manual_correction_minutes']);
        self::assertSame(480, $d0['net_minutes']);
        self::assertSame('Korrektur', $d0['actual_correction_reason']);
        self::assertSame('08:00-16:30', $d0['physical_presence_label']);
        self::assertSame('Spaetabholung', $d0['spontaneous_overtime_reason']);
        self::assertSame('confirmed', $d0['tracked_confirmation_status']);
        self::assertSame('Elternabend', $d0['remark']);
        self::assertSame(60, $d0['remote_work_minutes']);
        self::assertSame(468, $d0['target_minutes']);
        self::assertTrue($d0['tracked_time_used']);
        self::assertTrue($d0['was_retroactively_edited']);
        // 38.555 * 100 = 3855.5 -> round() = 3856 (strict int, kills floor/ceil/99/101/div/cast mutants!)
        self::assertSame(3856, $d0['weekly_hours_centi']);
        self::assertSame([
            ['end' => '15:30', 'is_remote' => false, 'start' => '08:00'],
            ['end' => '16:30', 'is_remote' => true, 'start' => '15:30'],
        ], $d0['work_blocks']);
        // Sorted deterministically by [formatted, reason]
        self::assertSame([
            ['formatted' => '+00:30', 'reason' => 'Anderer Grund'],
            ['formatted' => '+00:30', 'reason' => 'Erster Grund'],
            ['formatted' => '+01:00', 'reason' => 'Zweiter Grund'],
        ], $d0['day_credits']);

        /** @var list<array<string, mixed>> $credits */
        $credits = $decoded['overtime_credits'];
        self::assertSame('c-1', $credits[0]['id']);
        self::assertSame('Storniert', $credits[0]['revocation_reason']);
        self::assertSame('c-2', $credits[1]['id']);
        self::assertNull($credits[1]['revocation_reason']);

        // Legacy v1 payload compatibility (omits v2-only fields so pre-v2 signatures still verify)
        $v1Result = $hasher->hash($view, TimesheetSnapshotHasher::LEGACY_SNAPSHOT_VERSION_V1);
        self::assertSame('v1', $v1Result->version);
        /** @var array<string, mixed> $v1Decoded */
        $v1Decoded = json_decode($v1Result->canonicalJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('v1', $v1Decoded['version']);
        self::assertArrayNotHasKey('staff_display_name', $v1Decoded);
        self::assertArrayNotHasKey('facility_name', $v1Decoded);
        self::assertArrayNotHasKey('personnel_number', $v1Decoded);
        self::assertArrayNotHasKey('area_name', $v1Decoded);
        /** @var array<string, mixed> $v1Totals */
        $v1Totals = $v1Decoded['totals'];
        self::assertArrayNotHasKey('tail_boundary_delta_minutes', $v1Totals);
        /** @var list<array<string, mixed>> $v1Days */
        $v1Days = $v1Decoded['days'];
        self::assertArrayNotHasKey('actual_correction_reason', $v1Days[0]);
        self::assertArrayNotHasKey('physical_presence_label', $v1Days[0]);
        self::assertArrayNotHasKey('spontaneous_overtime_reason', $v1Days[0]);
        self::assertArrayNotHasKey('tracked_confirmation_status', $v1Days[0]);
        /** @var list<array<string, mixed>> $v1Credits */
        $v1Credits = $v1Decoded['overtime_credits'];
        self::assertArrayNotHasKey('revocation_reason', $v1Credits[0]);
    }

    public function testTimesheetSignatureVisibilityPolicyKillsRbacAndKioskMutants(): void
    {
        $policy = new TimesheetSignatureVisibilityPolicy();
        $carrierId = CarrierId::fromString('019c0000-0000-7000-8000-000000000001');
        $otherCarrierId = CarrierId::fromString('019c0000-0000-7000-8000-000000000002');
        $facId = FacilityId::fromString('019c0000-0000-7000-8000-000000000011');
        $staffId = StaffId::fromString('019c0000-0000-7000-8000-000000000021');
        $otherStaffId = StaffId::fromString('019c0000-0000-7000-8000-000000000022');

        $facility = new FacilitySummary($facId, 'Kita A', 'kita', 2026, carrierId: $carrierId, eesVisibleToFacilityLead: true);
        $standaloneFacility = new FacilitySummary($facId, 'Kita Frei', 'kita', 2026, carrierId: null, eesVisibleToFacilityLead: true);
        $carrier = new CarrierSummary($carrierId, 'Traeger A', eesVisibleToCarrier: true, eesVisibleToRegionalLead: true, eesVisibleToFacilityLead: true);
        $otherCarrier = new CarrierSummary($otherCarrierId, 'Traeger B', eesVisibleToCarrier: true, eesVisibleToRegionalLead: true, eesVisibleToFacilityLead: true);

        $employee = $this->makeUser('019c0000-0000-7000-8000-000000000101', UserRole::Mitarbeiter, facilityId: $facId, linkedStaffId: $staffId);
        $inactiveEmployee = $this->makeUser('019c0000-0000-7000-8000-000000000102', UserRole::Mitarbeiter, facilityId: $facId, linkedStaffId: $staffId, isActive: false);
        $planer = $this->makeUser('019c0000-0000-7000-8000-000000000103', UserRole::Planer, facilityId: $facId);
        $leitung = $this->makeUser('019c0000-0000-7000-8000-000000000104', UserRole::Leitung, facilityId: $facId);
        $carrierUser = $this->makeUser('019c0000-0000-7000-8000-000000000105', UserRole::Carrier, carrierId: $carrierId);
        $regionalUser = $this->makeUser('019c0000-0000-7000-8000-000000000106', UserRole::RegionalLead, carrierId: $carrierId);

        $scopeLookup = new readonly class($regionalUser->getId(), $facId) implements RegionalLeadScopeLookupInterface {
            public function __construct(
                private UserId $regionalId,
                private FacilityId $assignedFacId,
            ) {
            }

            public function findAssignedFacilityIds(UserId $userId): array
            {
                return $userId->equals($this->regionalId) ? [$this->assignedFacId] : [];
            }

            public function isFacilityAssigned(UserId $userId, FacilityId $facilityId): bool
            {
                return $userId->equals($this->regionalId) && $facilityId->equals($this->assignedFacId);
            }

            public function findAssignedFacilityIdsByUserIds(array $userIds): array
            {
                return [];
            }
        };
        $policy = new TimesheetSignatureVisibilityPolicy(new ReportingAccessPolicy($scopeLookup));

        // Default isKioskSession = false
        self::assertTrue($policy->isAuthorizedSigner($employee, $facility, $staffId));
        self::assertFalse($policy->isAuthorizedSigner($employee, $facility, $staffId, isKioskSession: true));
        self::assertFalse($policy->isAuthorizedSigner($inactiveEmployee, $facility, $staffId));

        // canViewFacilitySignatures inactive & kiosk & role branches
        self::assertFalse($policy->canViewFacilitySignatures($inactiveEmployee, $facility, $carrier, isKioskSession: false));
        self::assertFalse($policy->canViewFacilitySignatures($planer, $facility, $carrier));
        self::assertFalse($policy->canViewFacilitySignatures($employee, $facility, $carrier));
        self::assertFalse($policy->canViewSignature($planer, $facility, $carrier, $otherStaffId));
        self::assertFalse($policy->canViewSignature($employee, $facility, $carrier, $otherStaffId));
        self::assertFalse($policy->canViewSignature($employee, $facility, $carrier, $staffId, isKioskSession: true));

        // Carrier & RegionalLead with null carrier or mismatched carrier or standalone facility
        self::assertTrue($policy->canViewFacilitySignatures($carrierUser, $facility, $carrier));
        self::assertFalse($policy->canViewFacilitySignatures($carrierUser, $facility, null));
        self::assertFalse($policy->canViewFacilitySignatures($carrierUser, $facility, $otherCarrier));
        self::assertFalse($policy->canViewFacilitySignatures($carrierUser, $standaloneFacility, $carrier));

        self::assertTrue($policy->canViewFacilitySignatures($regionalUser, $facility, $carrier));
        self::assertFalse($policy->canViewFacilitySignatures($regionalUser, $facility, null));
        self::assertFalse($policy->canViewFacilitySignatures($regionalUser, $facility, $otherCarrier));
        self::assertFalse($policy->canViewFacilitySignatures($regionalUser, $standaloneFacility, $carrier));

        // Leitung with standalone vs carrier mismatch vs carrier match
        self::assertTrue($policy->canViewFacilitySignatures($leitung, $standaloneFacility, null));
        self::assertFalse($policy->canViewFacilitySignatures($leitung, $facility, null));
        self::assertFalse($policy->canViewFacilitySignatures($leitung, $facility, $otherCarrier));
        self::assertTrue($policy->canViewFacilitySignatures($leitung, $facility, $carrier));
    }

    public function testTrackedWorkTimeCalculatorAndBreakCalculatorKillBoundaryMutants(): void
    {
        $calc = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('Europe/Berlin');

        // Open segment BEFORE closed segment must continue, not break!
        $openSeg = new TimeInterval(new \DateTimeImmutable('2026-06-10 07:00', $tz), null);
        $closedSeg = new TimeInterval(new \DateTimeImmutable('2026-06-10 08:00', $tz), new \DateTimeImmutable('2026-06-10 12:00', $tz));
        $resOpenFirst = $calc->calculate([$openSeg, $closedSeg], [], false, BreakCalculationMode::MinuteExact);
        self::assertSame(240, $resOpenFirst->grossMinutes->value);

        // Negative override break clamped to 0; break > gross clamps net to 0
        $resNegBreak = $calc->calculate([$closedSeg], [], false, BreakCalculationMode::MinuteExact, overrideStampedBreakMinutes: -10);
        self::assertSame(0, $resNegBreak->rawStampedBreakMinutes->value);
        $resHugeBreak = $calc->calculate([$closedSeg], [], false, BreakCalculationMode::MinuteExact, overrideStampedBreakMinutes: 300);
        self::assertSame(0, $resHugeBreak->netMinutes->value);

        // Spontaneous overtime without break: exact boundary checks
        $seg390 = new TimeInterval(new \DateTimeImmutable('2026-06-10 08:00', $tz), new \DateTimeImmutable('2026-06-10 14:30', $tz)); // 390m > 360m
        // Whitespace-only reason -> NOT allowed (triggers missing break warning instead of spontaneous warning)
        $resBlankReason = $calc->calculate([$seg390], [], false, BreakCalculationMode::MinuteExact, 0, 0, true, '   ', 360);
        self::assertSame(TrackedWorkTimeCalculator::STATUTORY_BREAK_MISSING_WARNING_MESSAGE, $resBlankReason->statutoryBreakWarningMessage);
        self::assertSame(0, $resBlankReason->spontaneousOvertimeMinutes);

        // gross === plannedGrossMinutes -> NOT exceedsPlanned -> spontaneous NOT allowed
        $resEqualPlanned = $calc->calculate([$seg390], [], false, BreakCalculationMode::MinuteExact, 0, 0, true, 'Notfall', 390);
        self::assertSame(TrackedWorkTimeCalculator::STATUTORY_BREAK_MISSING_WARNING_MESSAGE, $resEqualPlanned->statutoryBreakWarningMessage);
        self::assertSame(0, $resEqualPlanned->spontaneousOvertimeMinutes);

        // gross > plannedGrossMinutes, rawStampedBreak === 0, reason present -> spontaneous ALLOWED
        $resSpontAdult = $calc->calculate([$seg390], [], false, BreakCalculationMode::MinuteExact, 0, 0, true, 'Notfall', 360);
        self::assertSame(TrackedWorkTimeCalculator::STATUTORY_BREAK_WARNING_MESSAGE, $resSpontAdult->statutoryBreakWarningMessage);
        self::assertSame(30, $resSpontAdult->spontaneousOvertimeMinutes);
        self::assertSame(0, $resSpontAdult->statutoryBreakTopUpMinutes->value);

        // plannedGrossMinutes === null -> adult baseline 360, minor baseline 270
        $resSpontAdultNull = $calc->calculate([$seg390], [], false, BreakCalculationMode::MinuteExact, 0, 0, true, 'Notfall', null);
        self::assertSame(30, $resSpontAdultNull->spontaneousOvertimeMinutes);
        $seg300 = new TimeInterval(new \DateTimeImmutable('2026-06-10 08:00', $tz), new \DateTimeImmutable('2026-06-10 13:00', $tz)); // 300m
        $resSpontMinorNull = $calc->calculate([$seg300], [], true, BreakCalculationMode::MinuteExact, 0, 0, true, 'Notfall', null);
        self::assertSame(30, $resSpontMinorNull->spontaneousOvertimeMinutes);

        // Adult with 300m (no statutory break required) -> spontaneous flag must NOT trigger warning
        $resNoBreakNeeded = $calc->calculate([$seg300], [], false, BreakCalculationMode::MinuteExact, 0, 0, true, 'Grund', 240);
        self::assertFalse($resNoBreakNeeded->statutoryBreakWarningTriggered);
        self::assertSame(60, $resNoBreakNeeded->spontaneousOvertimeMinutes);

        // Break grace period boundaries: exact required break (30m) gets 0 grace; 35m with 10m grace gets 5m grace; 45m with 10m grace gets 10m grace; negative grace gets 0
        $resExactBreak = $calc->calculate([$seg390], [], false, BreakCalculationMode::MinuteExact, 30, 10);
        self::assertSame(0, $resExactBreak->appliedBreakGraceMinutes->value);
        self::assertSame(30, $resExactBreak->effectiveBreakMinutes->value);
        self::assertFalse($resExactBreak->statutoryBreakWarningTriggered);

        $resNegGrace = $calc->calculate([$seg390], [], false, BreakCalculationMode::MinuteExact, 40, -5);
        self::assertSame(0, $resNegGrace->appliedBreakGraceMinutes->value);
        self::assertSame(40, $resNegGrace->effectiveBreakMinutes->value);

        $resNoReqBreakGrace = $calc->calculate([$seg300], [], false, BreakCalculationMode::MinuteExact, 20, 10);
        self::assertSame(0, $resNoReqBreakGrace->appliedBreakGraceMinutes->value);
        self::assertSame(20, $resNoReqBreakGrace->effectiveBreakMinutes->value);

        // BreakCalculator exact ArbZG / JArbSchG boundaries
        $breakCalc = new BreakCalculator();
        self::assertSame(0, $breakCalc->lookupTableBreak(Minutes::fromInt(0), false, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(0, $breakCalc->lookupTableBreak(Minutes::fromInt(360), false, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(1, $breakCalc->lookupTableBreak(Minutes::fromInt(361), false, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(30, $breakCalc->lookupTableBreak(Minutes::fromInt(390), false, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(30, $breakCalc->lookupTableBreak(Minutes::fromInt(540), false, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(31, $breakCalc->lookupTableBreak(Minutes::fromInt(541), false, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(45, $breakCalc->lookupTableBreak(Minutes::fromInt(555), false, BreakCalculationMode::MinuteExact)->value);

        self::assertSame(0, $breakCalc->lookupTableBreak(Minutes::fromInt(270), true, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(1, $breakCalc->lookupTableBreak(Minutes::fromInt(271), true, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(30, $breakCalc->lookupTableBreak(Minutes::fromInt(300), true, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(30, $breakCalc->lookupTableBreak(Minutes::fromInt(360), true, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(31, $breakCalc->lookupTableBreak(Minutes::fromInt(361), true, BreakCalculationMode::MinuteExact)->value);
        self::assertSame(60, $breakCalc->lookupTableBreak(Minutes::fromInt(390), true, BreakCalculationMode::MinuteExact)->value);

        // 2-block where second block is exactly at threshold (360m adult / 270m youth)
        $b1 = new TimeRange(new TimeOfDay(8, 0), new TimeOfDay(10, 0)); // 120m
        $b2Adult = new TimeRange(new TimeOfDay(10, 30), new TimeOfDay(16, 30)); // 360m
        self::assertSame(0, $breakCalc->calculate($b1, $b2Adult, false, BreakCalculationMode::FullDeduction)->automaticBreak->value);

        // 3 unsorted blocks -> must sort chronologically before crediting gaps
        $u1 = new TimeRange(new TimeOfDay(14, 0), new TimeOfDay(17, 0));
        $u2 = new TimeRange(new TimeOfDay(8, 0), new TimeOfDay(10, 30));
        $u3 = new TimeRange(new TimeOfDay(11, 0), new TimeOfDay(13, 30));
        self::assertSame(0, $breakCalc->calculate($u1, $u2, false, BreakCalculationMode::FullDeduction, additionalBlocks: [$u3])->automaticBreak->value);

        // Custom ScheduleCodeCatalog with NoBreakOverride
        $customCat = ScheduleCodeCatalog::merge([], [
            new ScheduleCodeDefinition('nb-1', 'KeinAbzug', 'Kein Pausenabzug', ScheduleCodeEffect::NoBreakOverride),
        ]);
        $customBreakCalc = new BreakCalculator(customCatalog: $customCat);
        $longRange = new TimeRange(new TimeOfDay(8, 0), new TimeOfDay(16, 0));
        self::assertSame(0, $customBreakCalc->calculate($longRange, null, false, BreakCalculationMode::FullDeduction, note: 'KeinAbzug')->automaticBreak->value);
    }

    public function testIdleTimeoutPolicyAccountLifecycleDelegationAndTotpKillBoundaryMutants(): void
    {
        // DelegationCeiling exact members & list keys
        $leitungDelegatable = DelegationCeiling::delegatablePermissionsForRole(UserRole::Leitung);
        self::assertSame([0, 1], array_keys($leitungDelegatable));
        self::assertContains(Permission::FacilityManageMailSettings, $leitungDelegatable);
        self::assertContains(Permission::FacilityExportData, $leitungDelegatable);

        // IdleTimeoutPolicy exact boundary checks
        $edge = IdleTimeoutPolicy::assertValidGlobalSettings(
            minSeconds: IdleTimeoutPolicy::MIN_ALLOWED_BOUND,
            maxSeconds: IdleTimeoutPolicy::MAX_ALLOWED_BOUND,
            normalDefaultSeconds: IdleTimeoutPolicy::MIN_ALLOWED_BOUND,
            kioskDefaultSeconds: IdleTimeoutPolicy::MAX_ALLOWED_BOUND,
            warningDefaultSeconds: IdleTimeoutPolicy::WARNING_MIN_SECONDS,
        );
        self::assertSame(IdleTimeoutPolicy::MIN_ALLOWED_BOUND, $edge->minSeconds);

        $edge2 = IdleTimeoutPolicy::assertValidGlobalSettings(
            minSeconds: IdleTimeoutPolicy::MAX_MIN_BOUND,
            maxSeconds: IdleTimeoutPolicy::MAX_MIN_BOUND,
            normalDefaultSeconds: IdleTimeoutPolicy::MAX_MIN_BOUND,
            kioskDefaultSeconds: IdleTimeoutPolicy::MAX_MIN_BOUND,
            warningDefaultSeconds: IdleTimeoutPolicy::WARNING_MAX_SECONDS,
        );
        self::assertSame(IdleTimeoutPolicy::MAX_MIN_BOUND, $edge2->maxSeconds);

        $edge3 = IdleTimeoutPolicy::assertValidGlobalSettings(
            minSeconds: IdleTimeoutPolicy::MIN_ALLOWED_BOUND,
            maxSeconds: IdleTimeoutPolicy::MIN_ALLOWED_BOUND,
            normalDefaultSeconds: IdleTimeoutPolicy::MIN_ALLOWED_BOUND,
            kioskDefaultSeconds: IdleTimeoutPolicy::MIN_ALLOWED_BOUND,
            warningDefaultSeconds: IdleTimeoutPolicy::WARNING_MIN_SECONDS,
        );
        self::assertSame(IdleTimeoutPolicy::MIN_ALLOWED_BOUND, $edge3->maxSeconds);

        try {
            IdleTimeoutPolicy::assertValidGlobalSettings(600, 300, 400, 400, 30);
            self::fail('Expected InvalidArgumentException when min > max.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            IdleTimeoutPolicy::assertValidUserWarningPreference(IdleTimeoutPolicy::WARNING_MIN_SECONDS - 1);
            self::fail('Expected InvalidArgumentException for warning below min.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
        try {
            IdleTimeoutPolicy::assertValidUserWarningPreference(IdleTimeoutPolicy::WARNING_MAX_SECONDS + 1);
            self::fail('Expected InvalidArgumentException for warning above max.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        self::assertSame(100, IdleTimeoutPolicy::clampTimeout(50, 100, 80));
        self::assertSame(100, IdleTimeoutPolicy::clampTimeout(100, 100, 100));
        self::assertSame(30, IdleTimeoutPolicy::resolveEffectiveWarning(45, 600, IdleTimeoutPolicy::defaultSettings()));
        self::assertSame(45, IdleTimeoutPolicy::resolveEffectiveWarning(45, 900, IdleTimeoutPolicy::defaultSettings()));

        // AccountLifecyclePolicy boundary checks
        $lifecycle = new AccountLifecyclePolicy();
        $now = new \DateTimeImmutable('2026-06-15 12:00:00', new \DateTimeZone('UTC'));
        $past = new \DateTimeImmutable('2026-06-14', new \DateTimeZone('UTC'));
        $sameDay = new \DateTimeImmutable('2026-06-15', new \DateTimeZone('UTC'));

        // isEffectivelyActive: active=true, deactivatedAt!=null, anonymizedAt=null => false
        self::assertFalse($lifecycle->isEffectivelyActive(true, $past, null, null, $now));
        self::assertTrue($lifecycle->isExpiredByAccessEndDate($past, $now));
        self::assertFalse($lifecycle->isExpiredByAccessEndDate($sameDay, $now));

        // needsExitDateFinalization all combinations
        self::assertTrue($lifecycle->needsExitDateFinalization(false, null, $past, null, $now));
        self::assertTrue($lifecycle->needsExitDateFinalization(true, $past, $past, null, $now));
        self::assertFalse($lifecycle->needsExitDateFinalization(false, $past, $past, null, $now));

        // calculateScheduledDeletionAt exact MIN/MAX retention years & 00:00:00 time & leap-year clamping
        $minDel = $lifecycle->calculateScheduledDeletionAt(new \DateTimeImmutable('2024-02-29 15:45:30', new \DateTimeZone('UTC')), AccountLifecyclePolicy::MIN_RETENTION_YEARS);
        self::assertSame('2025-02-28 00:00:00', $minDel->format('Y-m-d H:i:s'));
        $maxDel = $lifecycle->calculateScheduledDeletionAt(new \DateTimeImmutable('2026-03-31 15:45:30', new \DateTimeZone('UTC')), AccountLifecyclePolicy::MAX_RETENTION_YEARS);
        self::assertSame('2056-03-31 00:00:00', $maxDel->format('Y-m-d H:i:s'));

        // assertValidScheduledDeletionAt equal date allowed, null one side allowed
        $lifecycle->assertValidScheduledDeletionAt($sameDay, $sameDay);
        $lifecycle->assertValidScheduledDeletionAt(null, $sameDay);
        $lifecycle->assertValidScheduledDeletionAt($sameDay, null);
        self::addToAssertionCount(3);

        // describeStatus & inactiveBlockMessage branches
        $expiredView = $lifecycle->describeStatus(true, null, $past, null, null, $now);
        self::assertSame(AccountLifecycleStatus::Locked, $expiredView->status);
        self::assertStringContainsString('Austrittsdatum', (string) $expiredView->detailText);

        $manualView = $lifecycle->describeStatus(false, $past, null, null, null, $now);
        self::assertStringContainsString('Deaktiviert am', (string) $manualView->detailText);

        self::assertStringContainsString('anonymisiert', $lifecycle->inactiveBlockMessage(null, $past, $now));
        self::assertStringContainsString('Austrittsdatum', $lifecycle->inactiveBlockMessage($past, null, $now));
        self::assertStringContainsString('deaktiviert', $lifecycle->inactiveBlockMessage(null, null, $now));

        // TotpService boundary checks
        $clock = new MutableClock();
        $clock->setNow(new \DateTimeImmutable('@0', new \DateTimeZone('UTC')));
        $totp = new TotpService($clock);
        self::assertSame(0, $totp->currentTimeSlice(new \DateTimeImmutable('@0', new \DateTimeZone('UTC'))));
        $secret = $totp->generateSecret(); // non-5-byte-multiple tests base32 tail bits!
        $cfg = TotpConfig::default();
        $codeAt0 = $totp->computeCodeForTimeSlice($secret, 0, $cfg);
        self::assertSame(0, $totp->verifyCode($secret, $codeAt0, window: 0, at: new \DateTimeImmutable('@0', new \DateTimeZone('UTC')), config: $cfg));

        $at100 = new \DateTimeImmutable('@3000', new \DateTimeZone('UTC')); // slice 100
        $code99 = $totp->computeCodeForTimeSlice($secret, 99, $cfg);
        $code101 = $totp->computeCodeForTimeSlice($secret, 101, $cfg);
        self::assertSame(99, $totp->verifyCode($secret, $code99, window: 1, at: $at100, config: $cfg));
        self::assertSame(101, $totp->verifyCode($secret, $code101, window: 1, at: $at100, config: $cfg));
        self::assertNull($totp->verifyCode($secret, 'abc', window: 1, at: $at100, config: $cfg));

        $uri = $totp->buildProvisioningUri($secret, '  user@example.test  ', '  Kita App  ', $cfg);
        self::assertStringContainsString('Kita%20App', $uri);
        self::assertStringContainsString('user%40example.test', $uri);

        foreach ([
            fn (): string => $totp->buildProvisioningUri('INVALID!SECRET!', 'a@b.de', 'App'),
            fn (): string => $totp->buildProvisioningUri($secret, '   ', 'App'),
            fn (): string => $totp->buildProvisioningUri($secret, 'a@b.de', '   '),
        ] as $invalidCall) {
            try {
                $invalidCall();
                self::fail('Expected InvalidArgumentException.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        // UserManagementPolicy extra RBAC mutants
        $policy = new UserManagementPolicy();
        $superAdmin = $this->makeUser('019c0000-0000-7000-8000-000000000301', UserRole::SuperAdmin);
        $inactiveSuperAdmin = $this->makeUser('019c0000-0000-7000-8000-000000000302', UserRole::SuperAdmin, isActive: false);
        $admin = $this->makeUser('019c0000-0000-7000-8000-000000000303', UserRole::Admin);
        $carrierId = CarrierId::fromString('019c0000-0000-7000-8000-000000000001');
        $fac1 = new FacilitySummary(FacilityId::fromString('019c0000-0000-7000-8000-000000000011'), 'Kita A', 'kita', 2026, carrierId: $carrierId);
        $leitung = $this->makeUser('019c0000-0000-7000-8000-000000000304', UserRole::Leitung, facilityId: $fac1->id);
        $mitarbeiter = $this->makeUser('019c0000-0000-7000-8000-000000000305', UserRole::Mitarbeiter, facilityId: $fac1->id);

        // Deleting/deactivating an INACTIVE SuperAdmin is allowed even when activeSuperAdminCount === 1
        $policy->assertCanToggleActive($superAdmin, $inactiveSuperAdmin, null, true, 1);
        $policy->assertCanDeleteUser($superAdmin, $inactiveSuperAdmin, null, 1);
        $policy->assertCanDeleteUser($superAdmin, $mitarbeiter, $fac1, 1);
        self::addToAssertionCount(3);

        // Grantable permissions > 1 for Leitung by SuperAdmin (kills ArrayOneItem)
        self::assertGreaterThan(1, count($policy->delegatablePermissionsGrantableByActor($superAdmin, UserRole::Leitung)));
        self::assertNotEmpty($policy->delegatablePermissionsGrantableByActor($admin, UserRole::Carrier));

        // assertCanModifyUser must enforce delegation ceiling & permission group & scope
        $group = new PermissionGroupEntity('019c0000-0000-7000-8000-000000000401', 'grp1', 'G', null, UserRole::Planer, [Permission::ScheduleViewPublic]);
        try {
            $policy->assertCanModifyUser($leitung, $mitarbeiter, $fac1, UserRole::Mitarbeiter, null, $fac1, [], $group, 2);
            self::fail('Expected PrivilegeEscalationException for non-admin assigning permission group on modify.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanModifyUser($leitung, $mitarbeiter, $fac1, UserRole::Mitarbeiter, null, $fac1, [Permission::SystemManageSuperAdmins], null, 2);
            self::fail('Expected PrivilegeEscalationException for exceeding delegation ceiling on modify.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanModifyUser($leitung, $mitarbeiter, $fac1, UserRole::Mitarbeiter, $carrierId, $fac1, [], null, 2);
            self::fail('Expected PrivilegeEscalationException for leitung assigning carrierId on modify.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }

        try {
            $policy->assertCanGrantDelegatedPermissions($leitung, UserRole::Carrier, [Permission::FacilityExportData]);
            self::fail('Expected PrivilegeEscalationException for non-admin granting carrier delegated permissions.');
        } catch (PrivilegeEscalationException) {
            self::addToAssertionCount(1);
        }
    }

    private function makeUser(
        string $id,
        UserRole $role,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
        ?StaffId $linkedStaffId = null,
        bool $isActive = true,
    ): UserEntity {
        return new UserEntity(
            id: UserId::fromString($id),
            email: sprintf('%s@example.test', substr($id, -4)),
            displayName: 'User '.$role->value,
            passwordHash: 'hashed-password',
            role: $role,
            facilityId: $facilityId,
            linkedStaffId: $linkedStaffId,
            carrierId: $carrierId,
            isActive: $isActive,
        );
    }
}
