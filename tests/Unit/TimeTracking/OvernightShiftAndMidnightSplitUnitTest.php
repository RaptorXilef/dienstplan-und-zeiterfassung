<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\ManagementAlertEvaluator;
use App\TimeTracking\Domain\ManagementAlertRecordInput;
use App\TimeTracking\Domain\ManagementAlertType;
use App\TimeTracking\Domain\MidnightIntervalSplitter;
use App\TimeTracking\Domain\OvernightShiftPolicy;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\RestPeriodEvaluator;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\DoctrineTrackedWorkTimeProvider;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use PHPUnit\Framework\TestCase;

final class OvernightShiftAndMidnightSplitUnitTest extends TestCase
{
    public function testSixteenHourActiveOvernightWindowVsForgottenPunchOut(): void
    {
        $policy = new OvernightShiftPolicy();
        $tz = new \DateTimeZone('Europe/Berlin');
        $workDate = new \DateTimeImmutable('2026-12-17 00:00:00', $tz);
        $shiftStart = new \DateTimeImmutable('2026-12-17 20:00:00', $tz);

        // 8.5 hours elapsed (04:30 next morning) -> active overnight shift
        self::assertTrue($policy->isActiveOvernightShift(
            status: PunchSessionStatus::Working,
            workDate: $workDate,
            shiftStartAt: $shiftStart,
            now: new \DateTimeImmutable('2026-12-18 04:30:00', $tz),
        ));

        // 15h 59m elapsed (11:59 next day) -> still active overnight shift
        self::assertTrue($policy->isActiveOvernightShift(
            status: PunchSessionStatus::OnBreak,
            workDate: $workDate,
            shiftStartAt: $shiftStart,
            now: new \DateTimeImmutable('2026-12-18 11:59:00', $tz),
        ));

        // Exact 16h 00m elapsed -> boundary still active
        self::assertTrue($policy->isActiveOvernightShift(
            status: PunchSessionStatus::Working,
            workDate: $workDate,
            shiftStartAt: $shiftStart,
            now: new \DateTimeImmutable('2026-12-18 12:00:00', $tz),
        ));

        // 16h 01m elapsed (12:01 next day) -> forgotten punch-out!
        self::assertFalse($policy->isActiveOvernightShift(
            status: PunchSessionStatus::Working,
            workDate: $workDate,
            shiftStartAt: $shiftStart,
            now: new \DateTimeImmutable('2026-12-18 12:01:00', $tz),
        ));

        // 2+ days old -> always forgotten punch-out
        self::assertFalse($policy->isActiveOvernightShift(
            status: PunchSessionStatus::Working,
            workDate: new \DateTimeImmutable('2026-12-16 00:00:00', $tz),
            shiftStartAt: new \DateTimeImmutable('2026-12-16 20:00:00', $tz),
            now: new \DateTimeImmutable('2026-12-18 02:00:00', $tz),
        ));

        // Already checked out -> not an active overnight shift
        self::assertFalse($policy->isActiveOvernightShift(
            status: PunchSessionStatus::CheckedOut,
            workDate: $workDate,
            shiftStartAt: $shiftStart,
            now: new \DateTimeImmutable('2026-12-18 04:30:00', $tz),
        ));

        self::assertSame(
            'Nachtschicht vom 17.12.2026 (laeuft seit 20:00)',
            $policy->formatActiveOvernightBadge($workDate, $shiftStart),
        );
    }

    public function testMultiBlockPreviousDayUsesOpenSegmentStartAndExplicitYesterdayCheckoutBounds(): void
    {
        $policy = new OvernightShiftPolicy();
        $tz = new \DateTimeZone('Europe/Berlin');
        $workDate = new \DateTimeImmutable('2026-12-28 00:00:00', $tz);

        // Multi-block day: Block 1 07:30-12:00 (already checked out), Block 2 22:00-open
        $morningBlock = new TimeInterval(
            new \DateTimeImmutable('2026-12-28 07:30:00', $tz),
            new \DateTimeImmutable('2026-12-28 12:00:00', $tz),
        );
        $eveningOpenBlock = new TimeInterval(
            new \DateTimeImmutable('2026-12-28 22:00:00', $tz),
            null,
        );

        $resolvedStart = $policy->resolveShiftStartAt([$morningBlock, $eveningOpenBlock], []);
        self::assertNotNull($resolvedStart);
        self::assertSame('22:00', $resolvedStart->format('H:i'));

        // At 02:42 next morning: 19h 12m since 07:30, but only 4h 42m since open block 22:00 -> MUST be active overnight!
        $afterMidnight = new \DateTimeImmutable('2026-12-29 02:42:00', $tz);
        self::assertTrue($policy->isActiveOvernightFromIntervals(
            status: PunchSessionStatus::Working,
            workDate: $workDate,
            physicalSegments: [$morningBlock, $eveningOpenBlock],
            billedSegments: [$morningBlock, $eveningOpenBlock],
            now: $afterMidnight,
        ));

        // Badge normalizes UTC start timestamps to local display timezone
        $utcStart = new \DateTimeImmutable('2026-12-28 21:00:00', new \DateTimeZone('UTC'));
        self::assertSame(
            'Nachtschicht vom 28.12.2026 (laeuft seit 22:00)',
            $policy->formatActiveOvernightBadge($workDate, $utcStart, $tz),
        );

        // Single long block from 07:30 yesterday at 02:42 today (19h 12m > 16h):
        // Automatic 16h takeover expired, but explicit yesterday checkout is allowed up to 36h.
        $longSingleBlock = [new TimeInterval(new \DateTimeImmutable('2026-12-28 07:30:00', $tz), null)];
        self::assertFalse($policy->isActiveOvernightFromIntervals(
            status: PunchSessionStatus::Working,
            workDate: $workDate,
            physicalSegments: $longSingleBlock,
            billedSegments: $longSingleBlock,
            now: $afterMidnight,
        ));
        self::assertTrue($policy->canExplicitlyCloseOpenYesterdayFromIntervals(
            status: PunchSessionStatus::Working,
            workDate: $workDate,
            physicalSegments: $longSingleBlock,
            billedSegments: $longSingleBlock,
            now: $afterMidnight,
        ));

        // Multiple open segments tie-breaker -> picks latest open segment start
        $openEarlier = new TimeInterval(new \DateTimeImmutable('2026-12-28 20:00:00', $tz), null);
        $openLater = new TimeInterval(new \DateTimeImmutable('2026-12-28 22:30:00', $tz), null);
        self::assertSame('22:30', $policy->resolveShiftStartAt([$openEarlier, $openLater], [])?->format('H:i'));
        self::assertSame('22:30', $policy->resolveShiftStartAt([$openLater, $openEarlier], [])?->format('H:i'));

        // Exact 0s elapsed allowed, negative elapsed (-1s) rejected
        $exactMidnight = new \DateTimeImmutable('2026-12-29 00:00:00', $tz);
        self::assertTrue($policy->isActiveOvernightShift(
            status: PunchSessionStatus::Working,
            workDate: $workDate,
            shiftStartAt: $exactMidnight,
            now: $exactMidnight,
        ));
        self::assertFalse($policy->isActiveOvernightShift(
            status: PunchSessionStatus::Working,
            workDate: $workDate,
            shiftStartAt: $exactMidnight->modify('+1 second'),
            now: $exactMidnight,
        ));

        // Today-punch overlap guard blocks explicit yesterday close whenever today already has any punch
        self::assertFalse($policy->canExplicitlyCloseOpenYesterdayShift(
            status: PunchSessionStatus::Working,
            workDate: $workDate,
            shiftStartAt: new \DateTimeImmutable('2026-12-28 07:30:00', $tz),
            now: $afterMidnight,
            hasTodayPunch: true,
        ));
        self::assertFalse($policy->canExplicitlyCloseOpenYesterdayFromIntervals(
            status: PunchSessionStatus::Working,
            workDate: $workDate,
            physicalSegments: $longSingleBlock,
            billedSegments: $longSingleBlock,
            now: $afterMidnight,
            hasTodayPunch: true,
        ));

        // Exact 36h boundary (129600s) allowed, 36h 01s (129601s) rejected, 2+ days old rejected
        $earlyStart = new \DateTimeImmutable('2026-12-28 00:05:00', $tz);
        self::assertTrue($policy->canExplicitlyCloseOpenYesterdayShift(
            status: PunchSessionStatus::OnBreak,
            workDate: $workDate,
            shiftStartAt: $earlyStart,
            now: $earlyStart->modify('+129600 seconds'),
        ));
        self::assertFalse($policy->canExplicitlyCloseOpenYesterdayShift(
            status: PunchSessionStatus::OnBreak,
            workDate: $workDate,
            shiftStartAt: $earlyStart,
            now: $earlyStart->modify('+129601 seconds'),
        ));
        self::assertFalse($policy->canExplicitlyCloseOpenYesterdayShift(
            status: PunchSessionStatus::Working,
            workDate: new \DateTimeImmutable('2026-12-27 00:00:00', $tz),
            shiftStartAt: new \DateTimeImmutable('2026-12-27 20:00:00', $tz),
            now: $afterMidnight,
        ));
    }

    public function testContinuousOvernightShiftBreakComplianceWithoutAutoDeduction(): void
    {
        $calculator = new TrackedWorkTimeCalculator();
        $tz = new \DateTimeZone('Europe/Berlin');

        $overnightSegment = new TimeInterval(
            new \DateTimeImmutable('2026-12-17 20:00:00', $tz),
            new \DateTimeImmutable('2026-12-18 04:30:00', $tz),
        );

        // 8.5h continuous shift with 0 break -> zero auto-deduction (Phase 16E-Fix) AND ArbZG warning triggered!
        $noBreakResult = $calculator->calculate(
            segments: [$overnightSegment],
            breaks: [],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(510, $noBreakResult->grossMinutes->toInt());
        self::assertSame(0, $noBreakResult->effectiveBreakMinutes->toInt());
        self::assertSame(0, $noBreakResult->statutoryBreakTopUpMinutes->toInt());
        self::assertSame(510, $noBreakResult->netMinutes->toInt());
        self::assertTrue($noBreakResult->statutoryBreakWarningTriggered);

        // 8.5h continuous shift with 30m break spanning midnight (23:45-00:15) -> compliant!
        $withBreakResult = $calculator->calculate(
            segments: [$overnightSegment],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 23:45:00', $tz),
                    new \DateTimeImmutable('2026-12-18 00:15:00', $tz),
                ),
            ],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(510, $withBreakResult->grossMinutes->toInt());
        self::assertSame(30, $withBreakResult->effectiveBreakMinutes->toInt());
        self::assertSame(480, $withBreakResult->netMinutes->toInt());
        self::assertFalse($withBreakResult->statutoryBreakWarningTriggered);

        // Multi-block overnight shift (20:00-23:00 + 23:30-04:30): 30m gap credited cleanly!
        $multiBlockResult = $calculator->calculate(
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 20:00:00', $tz),
                    new \DateTimeImmutable('2026-12-17 23:00:00', $tz),
                ),
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 23:30:00', $tz),
                    new \DateTimeImmutable('2026-12-18 04:30:00', $tz),
                ),
            ],
            breaks: [],
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
        );
        self::assertSame(480, $multiBlockResult->grossMinutes->toInt());
        self::assertSame(0, $multiBlockResult->effectiveBreakMinutes->toInt());
        self::assertFalse($multiBlockResult->statutoryBreakWarningTriggered);
    }

    public function testRestPeriodEvaluatorAndManagementAlertForAdultAndMinor(): void
    {
        $evaluator = new RestPeriodEvaluator();
        $tz = new \DateTimeZone('Europe/Berlin');
        $checkoutAt = new \DateTimeImmutable('2026-12-18 04:30:00', $tz);

        // Adult: 10:00 check-in = 5h 30m (< 11h) -> violation
        $adultViolation = $evaluator->evaluate(
            previousEndAt: $checkoutAt,
            nextStartAt: new \DateTimeImmutable('2026-12-18 10:00:00', $tz),
            isMinor: false,
        );
        self::assertNotNull($adultViolation);
        self::assertSame(330, $adultViolation->observedRestMinutes);
        self::assertSame(660, $adultViolation->requiredRestMinutes);
        self::assertStringContainsString('05:30 h', $adultViolation->message);
        self::assertStringContainsString('11 Std.', $adultViolation->message);

        // Adult: 15:30 check-in = exact 11h 00m -> compliant
        self::assertNull($evaluator->evaluate(
            previousEndAt: $checkoutAt,
            nextStartAt: new \DateTimeImmutable('2026-12-18 15:30:00', $tz),
            isMinor: false,
        ));

        // Minor: 16:00 check-in = 11h 30m (< 12h JArbSchG) -> violation
        $minorViolation = $evaluator->evaluate(
            previousEndAt: $checkoutAt,
            nextStartAt: new \DateTimeImmutable('2026-12-18 16:00:00', $tz),
            isMinor: true,
        );
        self::assertNotNull($minorViolation);
        self::assertSame(690, $minorViolation->observedRestMinutes);
        self::assertSame(720, $minorViolation->requiredRestMinutes);
        self::assertStringContainsString('12 Std.', $minorViolation->message);
        self::assertStringContainsString('JArbSchG', $minorViolation->message);

        // Minor: 16:30 check-in = exact 12h 00m -> compliant
        self::assertNull($evaluator->evaluate(
            previousEndAt: $checkoutAt,
            nextStartAt: new \DateTimeImmutable('2026-12-18 16:30:00', $tz),
            isMinor: true,
        ));

        // ManagementAlertEvaluator produces RestPeriodViolation alert
        $alertEvaluator = new ManagementAlertEvaluator($evaluator);
        $alerts = $alertEvaluator->evaluate(
            records: [
                new ManagementAlertRecordInput(
                    staffId: 'staff-1',
                    staffDisplayName: 'Nachtkraft Eins',
                    areaName: 'Wohngruppe',
                    workDateIso: '2026-12-17',
                    statutoryBreakWarningTriggered: false,
                    spontaneousOvertimeMinutes: 0,
                    firstStartAt: new \DateTimeImmutable('2026-12-17 20:00:00', $tz),
                    lastEndAt: $checkoutAt,
                    isMinor: false,
                ),
                new ManagementAlertRecordInput(
                    staffId: 'staff-1',
                    staffDisplayName: 'Nachtkraft Eins',
                    areaName: 'Wohngruppe',
                    workDateIso: '2026-12-18',
                    statutoryBreakWarningTriggered: false,
                    spontaneousOvertimeMinutes: 0,
                    firstStartAt: new \DateTimeImmutable('2026-12-18 10:00:00', $tz),
                    lastEndAt: new \DateTimeImmutable('2026-12-18 14:00:00', $tz),
                    isMinor: false,
                ),
            ],
            referenceDate: new \DateTimeImmutable('2026-12-18', $tz),
            alertWindowDays: 30,
            breakWarningAlertThresholdCount: 3,
            spontaneousOvertimeAlertThresholdMinutes: 120,
        );

        self::assertCount(1, $alerts);
        self::assertSame(ManagementAlertType::RestPeriodViolation, $alerts[0]->type);
        self::assertSame(1, $alerts[0]->observedValue);
    }

    public function testMidnightEndSupportInShiftBlockRecordAndTimeRange(): void
    {
        $block1 = new ShiftBlockRecord(20, 0, 24, 0);
        self::assertSame(24, $block1->endHour);
        self::assertSame(0, $block1->endMinute);

        $range1 = TimeRange::untilMidnight(new TimeOfDay(20, 0));
        $range2 = TimeRange::fromStrings('00:00', '04:30');
        self::assertTrue($range1->isValid());
        self::assertSame('20:00-24:00', $range1->format());
        self::assertSame(240, $range1->duration()->toInt());
        self::assertSame(270, $range2->duration()->toInt());
        self::assertSame(510, $range1->duration()->toInt() + $range2->duration()->toInt());

        $this->expectException(\InvalidArgumentException::class);
        new ShiftBlockRecord(20, 0, 24, 1);
    }

    public function testMidnightSplitSpanningBreakAndYearBoundaryAndDay2Merge(): void
    {
        $splitter = new MidnightIntervalSplitter();
        $tz = new \DateTimeZone('Europe/Berlin');

        // 1. 20:00-04:30 with break 23:45-00:15 -> Day 1: 240-15=225m, Day 2: 270-15=255m, Sum = 480m exact!
        $slices = $splitter->split(
            anchorWorkDateIso: '2026-12-17',
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 20:00:00', $tz),
                    new \DateTimeImmutable('2026-12-18 04:30:00', $tz),
                    WorkLocation::OnSite,
                ),
            ],
            breaks: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-17 23:45:00', $tz),
                    new \DateTimeImmutable('2026-12-18 00:15:00', $tz),
                ),
            ],
            totalRecordedBreakMinutes: 30,
            totalEffectiveBreakMinutes: 30,
            totalAppliedBreakGraceMinutes: 0,
            totalNetMinutes: 480,
        );

        self::assertCount(2, $slices);
        self::assertSame('2026-12-17', $slices[0]->dateIso);
        self::assertCount(1, $slices[0]->workBlocks);
        self::assertSame(20, $slices[0]->workBlocks[0]->startHour);
        self::assertSame(24, $slices[0]->workBlocks[0]->endHour);
        self::assertSame(0, $slices[0]->workBlocks[0]->endMinute);
        self::assertSame(15, $slices[0]->effectiveBreakMinutes);
        self::assertSame(225, $slices[0]->netMinutes);
        self::assertTrue($slices[0]->continuesNextDay);
        self::assertFalse($slices[0]->continuesFromPreviousDay);

        self::assertSame('2026-12-18', $slices[1]->dateIso);
        self::assertCount(1, $slices[1]->workBlocks);
        self::assertSame(0, $slices[1]->workBlocks[0]->startHour);
        self::assertSame(4, $slices[1]->workBlocks[0]->endHour);
        self::assertSame(30, $slices[1]->workBlocks[0]->endMinute);
        self::assertSame(15, $slices[1]->effectiveBreakMinutes);
        self::assertSame(255, $slices[1]->netMinutes);
        self::assertFalse($slices[1]->continuesNextDay);
        self::assertTrue($slices[1]->continuesFromPreviousDay);
        self::assertSame(480, $slices[0]->netMinutes + $slices[1]->netMinutes);

        // 2. Year boundary 2026-12-31 20:00 -> 2027-01-01 04:30
        $nyeSlices = $splitter->split(
            anchorWorkDateIso: '2026-12-31',
            segments: [
                new TimeInterval(
                    new \DateTimeImmutable('2026-12-31 20:00:00', $tz),
                    new \DateTimeImmutable('2027-01-01 04:30:00', $tz),
                    WorkLocation::Remote,
                ),
            ],
            breaks: [],
            totalRecordedBreakMinutes: 0,
            totalEffectiveBreakMinutes: 0,
            totalAppliedBreakGraceMinutes: 0,
            totalNetMinutes: 510,
        );
        self::assertCount(2, $nyeSlices);
        self::assertSame('2026-12-31', $nyeSlices[0]->dateIso);
        self::assertSame(240, $nyeSlices[0]->netMinutes);
        self::assertTrue($nyeSlices[0]->hasRemoteWork);
        self::assertSame('2027-01-01', $nyeSlices[1]->dateIso);
        self::assertSame(270, $nyeSlices[1]->netMinutes);
        self::assertTrue($nyeSlices[1]->hasRemoteWork);

        // 3. Merging Day 1 spillover (00:00-04:30) with Day 2 separate shift (16:00-19:00) via DoctrineTrackedWorkTimeProvider
        $facilityId = FacilityId::fromString('019b1000-0000-7000-8000-000000016a01');
        $staffId = StaffId::fromString('019b1000-0000-7000-8000-000000016a02');
        $calculator = new TrackedWorkTimeCalculator();

        $day1Rec = new TimeRecordEntity(
            id: '019b1000-0000-7000-8000-000000016a11',
            facilityId: $facilityId,
            staffId: $staffId,
            workDate: new \DateTimeImmutable('2026-12-17 00:00:00', $tz),
            now: new \DateTimeImmutable('2026-12-18 04:30:00', $tz),
        );
        $day1Segs = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 20:00:00', $tz),
                new \DateTimeImmutable('2026-12-18 04:30:00', $tz),
            ),
        ];
        $day1Rec->applyPunchTransition(
            newState: new PunchState(PunchSessionStatus::CheckedOut, $day1Segs, []),
            calculation: $calculator->calculate($day1Segs, [], false, BreakCalculationMode::MinuteExact),
            now: new \DateTimeImmutable('2026-12-18 04:30:00', $tz),
        );

        $day2Rec = new TimeRecordEntity(
            id: '019b1000-0000-7000-8000-000000016a12',
            facilityId: $facilityId,
            staffId: $staffId,
            workDate: new \DateTimeImmutable('2026-12-18 00:00:00', $tz),
            now: new \DateTimeImmutable('2026-12-18 19:00:00', $tz),
        );
        $day2Segs = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-18 16:00:00', $tz),
                new \DateTimeImmutable('2026-12-18 19:00:00', $tz),
                WorkLocation::Remote,
            ),
        ];
        $day2Rec->applyPunchTransition(
            newState: new PunchState(PunchSessionStatus::CheckedOut, $day2Segs, []),
            calculation: $calculator->calculate($day2Segs, [], false, BreakCalculationMode::MinuteExact),
            now: new \DateTimeImmutable('2026-12-18 19:00:00', $tz),
        );

        $stubRepo = new readonly class([$day1Rec, $day2Rec]) implements TimeRecordRepositoryInterface {
            /** @param list<TimeRecordEntity> $records */
            public function __construct(private array $records)
            {
            }

            public function findById(string $id): ?TimeRecordEntity
            {
                return null;
            }

            public function findByFacilityStaffAndDate(FacilityId $facilityId, StaffId $staffId, \DateTimeImmutable $workDate): ?TimeRecordEntity
            {
                return null;
            }

            public function findByFacilityStaffAndDateForUpdate(FacilityId $facilityId, StaffId $staffId, \DateTimeImmutable $workDate): ?TimeRecordEntity
            {
                return null;
            }

            public function lockForUpdate(TimeRecordEntity $record): void
            {
            }

            public function runInTransaction(callable $operation): mixed
            {
                return $operation();
            }

            public function findByFacilityAndStaffInRange(FacilityId $facilityId, StaffId $staffId, \DateTimeImmutable $fromDate, \DateTimeImmutable $toDate): array
            {
                return [];
            }

            public function findPendingOrDisputedForStaff(FacilityId $facilityId, StaffId $staffId): array
            {
                return [];
            }

            /** @return list<TimeRecordEntity> */
            public function findPendingOrDisputedByFacility(FacilityId $facilityId): array
            {
                return [];
            }

            public function findByFacilityInRange(FacilityId $facilityId, \DateTimeImmutable $fromDate, \DateTimeImmutable $toDate): array
            {
                return [];
            }

            public function findCheckedOutByFacilityInDateRange(
                FacilityId $facilityId,
                \DateTimeImmutable $fromDate,
                \DateTimeImmutable $toDate,
            ): array {
                return $this->records;
            }

            public function findOpenBeforeDateForStaff(FacilityId $facilityId, StaffId $staffId, \DateTimeImmutable $beforeDate): array
            {
                return [];
            }

            public function findOpenBeforeDateByFacility(FacilityId $facilityId, \DateTimeImmutable $beforeDate): array
            {
                return [];
            }

            public function save(TimeRecordEntity $record): void
            {
            }
        };

        $provider = new DoctrineTrackedWorkTimeProvider($stubRepo);
        $byStaffAndDate = $provider->findConfirmedOrActiveInDateRange(
            $facilityId,
            new \DateTimeImmutable('2026-01-01 00:00:00'),
            new \DateTimeImmutable('2026-12-31 00:00:00'),
        );
        $staffKey = $staffId->toString();

        self::assertArrayHasKey('2026-12-17', $byStaffAndDate[$staffKey]);
        self::assertArrayHasKey('2026-12-18', $byStaffAndDate[$staffKey]);

        $dec18 = $byStaffAndDate[$staffKey]['2026-12-18'];
        self::assertCount(2, $dec18->allEffectiveBlocks());
        self::assertSame(0, $dec18->allEffectiveBlocks()[0]->startHour);
        self::assertSame(4, $dec18->allEffectiveBlocks()[0]->endHour);
        self::assertSame(30, $dec18->allEffectiveBlocks()[0]->endMinute);
        self::assertSame(16, $dec18->allEffectiveBlocks()[1]->startHour);
        self::assertSame(19, $dec18->allEffectiveBlocks()[1]->endHour);
        self::assertSame(450, $dec18->netMinutes);
        self::assertTrue($dec18->continuesFromPreviousDay);
        self::assertTrue($dec18->hasRemoteWork);
        self::assertSame(180, $dec18->remoteWorkMinutes);
    }
}
