<?php

declare(strict_types=1);

namespace App\Tests\Unit\AbsenceRequests;

use App\AbsenceRequests\Domain\AbsenceQuotaEvaluator;
use App\AbsenceRequests\Domain\CapacityCalendarDay;
use App\AbsenceRequests\Domain\OccupiedAbsenceRecord;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class AbsenceQuotaEvaluatorTest extends TestCase
{
    public function testSpecificFerienRuleOverridesDefaultRuleAndDetectsAreaLimitBreach(): void
    {
        $expander = new WorkdayRangeExpander();
        $evaluator = new AbsenceQuotaEvaluator();

        $area1 = AreaId::fromString('01950000-0000-7000-8000-000000000101');
        $staff1 = StaffId::fromString('01950000-0000-7000-8000-000000000201');
        $staff2 = StaffId::fromString('01950000-0000-7000-8000-000000000202');

        $rules = [
            new QuotaRuleDefinition(
                id: 'default-rule',
                name: 'Standard',
                startDateIso: null,
                endDateIso: null,
                maxPerArea: 2,
                maxPerFacility: 4,
            ),
            new QuotaRuleDefinition(
                id: 'ferien-rule',
                name: 'Ferien',
                startDateIso: '2027-07-12',
                endDateIso: '2027-07-23',
                maxPerArea: 1,
                maxPerFacility: 3,
            ),
        ];

        // Staff 1 is already absent on 2027-07-14 (inside Ferien) and 2027-07-07 (outside Ferien).
        // Provide duplicate record for staff 1 to verify deduplication.
        $existing = [
            new OccupiedAbsenceRecord('2027-07-14', $staff1, $area1),
            new OccupiedAbsenceRecord('2027-07-14', $staff1, $area1),
            new OccupiedAbsenceRecord('2027-07-07', $staff1, $area1),
        ];

        // Outside Ferien (2027-07-07): default rule allows 2/area -> 1 existing + 1 new = 2 -> OK
        $outsideResult = $evaluator->evaluate(
            requestedWorkdays: $expander->expand('2027-07-07', '2027-07-07'),
            requesterStaffId: $staff2,
            requesterAreaId: $area1,
            requesterAreaName: 'Gruppe 1',
            existingAbsences: $existing,
            rules: $rules,
        );
        self::assertFalse($outsideResult->hasQuotaConflict);
        self::assertNull($outsideResult->warningSummary);
        self::assertSame('Standard', $outsideResult->days[0]->activeRuleName);
        self::assertSame(1, $outsideResult->days[0]->areaCurrentCount);
        self::assertSame(2, $outsideResult->days[0]->areaMaxAllowed);

        // Inside Ferien (2027-07-14): Ferien rule allows max 1/area -> 1 existing + 1 new = 2 > 1 -> OVER QUOTA!
        $insideResult = $evaluator->evaluate(
            requestedWorkdays: $expander->expand('2027-07-14', '2027-07-14'),
            requesterStaffId: $staff2,
            requesterAreaId: $area1,
            requesterAreaName: 'Gruppe 1',
            existingAbsences: $existing,
            rules: $rules,
        );
        self::assertTrue($insideResult->hasQuotaConflict);
        self::assertTrue($insideResult->days[0]->isAreaOverQuota);
        self::assertFalse($insideResult->days[0]->isFacilityOverQuota);
        self::assertSame('Ferien', $insideResult->days[0]->activeRuleName);
        self::assertNotNull($insideResult->warningSummary);
        self::assertStringContainsString('Ferien-Kontingent ueberschritten am 14.07.2027', $insideResult->warningSummary);
        self::assertStringContainsString('Bereich Gruppe 1 (1/1 belegt)', $insideResult->warningSummary);
        self::assertStringContainsString('Haus gesamt (1/3)', $insideResult->warningSummary);
    }

    public function testDetectsFacilityWideLimitBreachEvenWhenAreaStillHasRoom(): void
    {
        $expander = new WorkdayRangeExpander();
        $evaluator = new AbsenceQuotaEvaluator();

        $area1 = AreaId::fromString('01950000-0000-7000-8000-000000000101');
        $area2 = AreaId::fromString('01950000-0000-7000-8000-000000000102');
        $area3 = AreaId::fromString('01950000-0000-7000-8000-000000000103');

        $existing = [
            new OccupiedAbsenceRecord('2027-07-14', StaffId::fromString('01950000-0000-7000-8000-000000000201'), $area1),
            new OccupiedAbsenceRecord('2027-07-14', StaffId::fromString('01950000-0000-7000-8000-000000000202'), $area2),
        ];

        $rules = [
            new QuotaRuleDefinition('default', 'Standard', null, null, maxPerArea: 2, maxPerFacility: 2),
        ];

        $result = $evaluator->evaluate(
            requestedWorkdays: $expander->expand('2027-07-14', '2027-07-14'),
            requesterStaffId: StaffId::fromString('01950000-0000-7000-8000-000000000203'),
            requesterAreaId: $area3,
            requesterAreaName: 'Gruppe 3',
            existingAbsences: $existing,
            rules: $rules,
        );

        self::assertTrue($result->hasQuotaConflict);
        self::assertFalse($result->days[0]->isAreaOverQuota);
        self::assertTrue($result->days[0]->isFacilityOverQuota);
        self::assertSame(2, $result->days[0]->facilityCurrentCount);
        self::assertSame(2, $result->days[0]->facilityMaxAllowed);
    }

    public function testPrivacySafeCapacityCalendarNeverExposesNamesOrReasons(): void
    {
        $evaluator = new AbsenceQuotaEvaluator();
        $area1 = AreaId::fromString('01950000-0000-7000-8000-000000000101');
        $staff1 = StaffId::fromString('01950000-0000-7000-8000-000000000201');
        $staff2 = StaffId::fromString('01950000-0000-7000-8000-000000000202');

        $rules = [
            new QuotaRuleDefinition('default', 'Standard', null, null, maxPerArea: 2, maxPerFacility: 4),
        ];

        // Mon 2027-07-12: 0 occupied -> open (2 of 2)
        // Tue 2027-07-13: 1 occupied -> tight (1 of 2)
        // Wed 2027-07-14: 2 occupied -> full (0 of 2)
        // Thu 2027-07-15: Feiertag -> holiday
        $existing = [
            new OccupiedAbsenceRecord('2027-07-13', $staff1, $area1),
            new OccupiedAbsenceRecord('2027-07-14', $staff1, $area1),
            new OccupiedAbsenceRecord('2027-07-14', $staff2, $area1),
        ];

        $calendar = $evaluator->buildCapacityCalendar(
            fromDateIso: '2027-07-12',
            toDateIso: '2027-07-15',
            viewerAreaId: $area1,
            existingAbsences: $existing,
            rules: $rules,
            facilityDayNoticesByYearWeek: [2027 => [28 => [4 => 'Feiertag']]],
        );

        self::assertCount(4, $calendar);
        self::assertSame(CapacityCalendarDay::STATUS_OPEN, $calendar[0]->status);
        self::assertSame('2 von 2 frei in deinem Bereich', $calendar[0]->availabilityLabel);

        self::assertSame(CapacityCalendarDay::STATUS_TIGHT, $calendar[1]->status);
        self::assertSame('1 von 2 frei in deinem Bereich', $calendar[1]->availabilityLabel);

        self::assertSame(CapacityCalendarDay::STATUS_FULL, $calendar[2]->status);
        self::assertStringContainsString('0 von 2 frei', $calendar[2]->availabilityLabel);

        self::assertSame(CapacityCalendarDay::STATUS_HOLIDAY, $calendar[3]->status);

        // Verify privacy: no absence reason words or staff IDs in any label
        foreach ($calendar as $day) {
            self::assertStringNotContainsString('Urlaub', $day->availabilityLabel);
            self::assertStringNotContainsString('Krank', $day->availabilityLabel);
            self::assertStringNotContainsString($staff1->toString(), $day->availabilityLabel);
        }
    }
}
