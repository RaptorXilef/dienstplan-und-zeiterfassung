<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation\Domain\AutoSchedule;

use App\Automation\Domain\AutoSchedule\RollingRosterResolver;
use App\Contracts\Workspace\RollingRotationRecord;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class RollingRosterResolverTest extends TestCase
{
    private RollingRosterResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new RollingRosterResolver();
    }

    public function testIsoWeeksBetweenHandlesSameYearNegativeAnd53WeekYearBoundaries(): void
    {
        self::assertSame(0, $this->resolver->isoWeeksBetween(new IsoWeek(2026, 10), new IsoWeek(2026, 10)));
        self::assertSame(5, $this->resolver->isoWeeksBetween(new IsoWeek(2026, 10), new IsoWeek(2026, 15)));
        self::assertSame(-3, $this->resolver->isoWeeksBetween(new IsoWeek(2026, 10), new IsoWeek(2026, 7)));

        // 2025 has 52 ISO weeks: 2025-W52 -> 2026-W01 is exactly +1 week
        self::assertSame(1, $this->resolver->isoWeeksBetween(new IsoWeek(2025, 52), new IsoWeek(2026, 1)));
        self::assertSame(-1, $this->resolver->isoWeeksBetween(new IsoWeek(2026, 1), new IsoWeek(2025, 52)));

        // 2026 has 53 ISO weeks: 2026-W52 -> 2026-W53 is +1, 2026-W52 -> 2027-W01 is +2
        self::assertSame(53, IsoWeek::weeksInYear(2026));
        self::assertSame(1, $this->resolver->isoWeeksBetween(new IsoWeek(2026, 52), new IsoWeek(2026, 53)));
        self::assertSame(2, $this->resolver->isoWeeksBetween(new IsoWeek(2026, 52), new IsoWeek(2027, 1)));
        self::assertSame(1, $this->resolver->isoWeeksBetween(new IsoWeek(2026, 53), new IsoWeek(2027, 1)));
        self::assertSame(-2, $this->resolver->isoWeeksBetween(new IsoWeek(2027, 1), new IsoWeek(2026, 52)));
    }

    public function testPrimaryParticipantIndexAcrossYearBoundariesIntervalsAndNegativeDeltas(): void
    {
        $staffA = StaffId::fromString('0195b6a0-0000-7000-8000-000000000501');
        $staffB = StaffId::fromString('0195b6a0-0000-7000-8000-000000000502');
        $staffC = StaffId::fromString('0195b6a0-0000-7000-8000-000000000503');
        $staffD = StaffId::fromString('0195b6a0-0000-7000-8000-000000000504');

        // Weekly progression across 53-week year boundary (2026-W52 -> 2026-W53 -> 2027-W01 -> 2027-W02)
        $crossYearTrack = $this->makeTrack([$staffA, $staffB, $staffC], anchorWeek: 52, interval: 1, anchorYear: 2026);
        self::assertSame(0, $this->resolver->primaryParticipantIndex($crossYearTrack, new IsoWeek(2026, 52), 2027));
        self::assertSame(1, $this->resolver->primaryParticipantIndex($crossYearTrack, new IsoWeek(2026, 53), 2027));
        self::assertSame(2, $this->resolver->primaryParticipantIndex($crossYearTrack, new IsoWeek(2027, 1), 2027));
        self::assertSame(0, $this->resolver->primaryParticipantIndex($crossYearTrack, new IsoWeek(2027, 2), 2027));
        self::assertTrue($staffC->equals($this->resolver->resolvePrimaryStaffId($crossYearTrack, new IsoWeek(2027, 1), 2027)));

        // Legacy anchorYear = 0 falls back to fallbackAnchorYear, clamping anchorWeek=53 in a 52-week year (2025)
        $legacyTrack = $this->makeTrack([$staffA, $staffB, $staffC], anchorWeek: 53, interval: 1, anchorYear: 0);
        self::assertSame(0, $this->resolver->primaryParticipantIndex($legacyTrack, new IsoWeek(2025, 52), 2025));
        self::assertSame(1, $this->resolver->primaryParticipantIndex($legacyTrack, new IsoWeek(2026, 1), 2025));

        // Bi-weekly interval (interval=2) with positive AND negative deltas (floor division)
        $biWeeklyTrack = $this->makeTrack([$staffA, $staffB, $staffC, $staffD], anchorWeek: 10, interval: 2, anchorYear: 2026);
        self::assertSame(0, $this->resolver->primaryParticipantIndex($biWeeklyTrack, new IsoWeek(2026, 10), 2026));
        self::assertSame(0, $this->resolver->primaryParticipantIndex($biWeeklyTrack, new IsoWeek(2026, 11), 2026));
        self::assertSame(1, $this->resolver->primaryParticipantIndex($biWeeklyTrack, new IsoWeek(2026, 12), 2026));
        self::assertSame(1, $this->resolver->primaryParticipantIndex($biWeeklyTrack, new IsoWeek(2026, 13), 2026));
        // Negative deltas: delta=-1 -> step=-1 -> idx 3; delta=-2 -> step=-1 -> idx 3; delta=-3 -> step=-2 -> idx 2
        self::assertSame(3, $this->resolver->primaryParticipantIndex($biWeeklyTrack, new IsoWeek(2026, 9), 2026));
        self::assertSame(3, $this->resolver->primaryParticipantIndex($biWeeklyTrack, new IsoWeek(2026, 8), 2026));
        self::assertSame(2, $this->resolver->primaryParticipantIndex($biWeeklyTrack, new IsoWeek(2026, 7), 2026));
        self::assertSame(2, $this->resolver->primaryParticipantIndex($biWeeklyTrack, new IsoWeek(2026, 6), 2026));
    }

    public function testResolveSlotSkipsUnavailableStaffEmitsDiagnosticsAndAdvancesFairlyNextWeek(): void
    {
        $staffA = StaffId::fromString('0195b6a0-0000-7000-8000-000000000601');
        $staffB = StaffId::fromString('0195b6a0-0000-7000-8000-000000000602');
        $staffC = StaffId::fromString('0195b6a0-0000-7000-8000-000000000603');
        $names = [
            $staffA->toString() => 'Anna',
            $staffB->toString() => 'Berta',
            $staffC->toString() => 'Clara',
        ];
        $track = $this->makeTrack([$staffA, $staffB, $staffC], anchorWeek: 20, interval: 1, anchorYear: 2026);

        // KW 20: Primary Anna is absent, Berta has limit reached -> Clara wins; 2 diagnostic notes emitted
        $resKw20 = $this->resolver->resolveSlot(
            track: $track,
            targetWeek: new IsoWeek(2026, 20),
            fallbackAnchorYear: 2026,
            dayOfWeek: 1,
            evaluateCandidate: static function (StaffId $id) use ($staffA, $staffB): array {
                if ($id->equals($staffA)) {
                    return ['status' => 'skip', 'reason' => 'Urlaub'];
                }
                if ($id->equals($staffB)) {
                    return ['status' => 'skip', 'reason' => 'Limit 60 Tage erreicht'];
                }

                return ['status' => 'eligible'];
            },
            staffNamesById: $names,
        );

        self::assertNotNull($resKw20['assignedStaffId']);
        self::assertTrue($staffC->equals($resKw20['assignedStaffId']));
        self::assertNull($resKw20['satisfiedByExistingStaffId']);
        self::assertCount(2, $resKw20['skipped']);
        self::assertSame('Urlaub', $resKw20['skipped'][0]['reason']);
        self::assertSame('Limit 60 Tage erreicht', $resKw20['skipped'][1]['reason']);
        self::assertSame([
            'Fruehdienst-Bahn (KW 20 Mo): Anna uebersprungen (Urlaub) -> Clara zugeteilt',
            'Fruehdienst-Bahn (KW 20 Mo): Berta uebersprungen (Limit 60 Tage erreicht) -> Clara zugeteilt',
        ], $resKw20['infoNotes']);

        // KW 21: Next week advances strictly from anchor formula -> Berta is primary (no double punishment for Anna!)
        $resKw21 = $this->resolver->resolveSlot(
            track: $track,
            targetWeek: new IsoWeek(2026, 21),
            fallbackAnchorYear: 2026,
            dayOfWeek: 1,
            evaluateCandidate: static fn (StaffId $id): array => ['status' => 'eligible'],
            staffNamesById: $names,
        );

        self::assertNotNull($resKw21['assignedStaffId']);
        self::assertTrue($staffB->equals($resKw21['assignedStaffId']));
        self::assertSame([], $resKw21['skipped']);
        self::assertSame([], $resKw21['infoNotes']);
    }

    public function testResolveSlotHandlesSatisfiedProtectedCellFallbacksAndExhaustedTrack(): void
    {
        $staffA = StaffId::fromString('0195b6a0-0000-7000-8000-000000000701');
        $staffB = StaffId::fromString('0195b6a0-0000-7000-8000-000000000702');
        $track = $this->makeTrack([$staffA, $staffB], anchorWeek: 10, interval: 1, anchorYear: 2026);

        // Primary skipped with empty reason (falls back to 'nicht verfuegbar'), Berta already covers slot manually
        $satisfiedRes = $this->resolver->resolveSlot(
            track: $track,
            targetWeek: new IsoWeek(2026, 10),
            fallbackAnchorYear: 2026,
            dayOfWeek: 5,
            evaluateCandidate: static function (StaffId $id) use ($staffA): array {
                if ($id->equals($staffA)) {
                    return ['status' => 'skip', 'reason' => '   '];
                }

                return ['status' => 'satisfied'];
            },
            staffNamesById: [$staffA->toString() => 'Anna', $staffB->toString() => 'Berta'],
        );

        self::assertNull($satisfiedRes['assignedStaffId']);
        self::assertNotNull($satisfiedRes['satisfiedByExistingStaffId']);
        self::assertTrue($staffB->equals($satisfiedRes['satisfiedByExistingStaffId']));
        self::assertSame([
            'Fruehdienst-Bahn (KW 10 Fr): Anna uebersprungen (nicht verfuegbar) -> bereits durch Berta abgedeckt',
        ], $satisfiedRes['infoNotes']);

        // Primary itself is satisfied -> zero notes
        $primarySatisfied = $this->resolver->resolveSlot(
            track: $track,
            targetWeek: new IsoWeek(2026, 10),
            fallbackAnchorYear: 2026,
            dayOfWeek: 2,
            evaluateCandidate: static fn (StaffId $id): array => ['status' => 'satisfied'],
        );
        self::assertTrue($primarySatisfied['satisfiedByExistingStaffId']?->equals($staffA));
        self::assertSame([], $primarySatisfied['infoNotes']);

        // All candidates skipped + fallback staffId names + fallback day label
        $exhaustedRes = $this->resolver->resolveSlot(
            track: $track,
            targetWeek: new IsoWeek(2026, 10),
            fallbackAnchorYear: 2026,
            dayOfWeek: 8,
            evaluateCandidate: static fn (StaffId $id): array => ['status' => 'skip', 'reason' => 'Ruhezeit < 11h'],
            staffNamesById: [],
        );
        self::assertNull($exhaustedRes['assignedStaffId']);
        self::assertNull($exhaustedRes['satisfiedByExistingStaffId']);
        self::assertCount(2, $exhaustedRes['skipped']);
        self::assertSame([
            'Fruehdienst-Bahn (KW 10 Tag 8): Keine geeignete Person verfuegbar (Ruhezeit < 11h)',
        ], $exhaustedRes['infoNotes']);
    }

    /**
     * @param list<StaffId> $participants
     */
    private function makeTrack(
        array $participants,
        int $anchorWeek,
        int $interval,
        int $anchorYear,
    ): RollingRotationRecord {
        return new RollingRotationRecord(
            id: 'rot-track-1',
            name: 'Fruehdienst-Bahn',
            shiftTypeId: null,
            weekdays: [1, 2, 3, 4, 5],
            startHour: 6,
            startMinute: 15,
            endHour: 7,
            endMinute: 30,
            dayNote: '',
            participantStaffIds: $participants,
            anchorWeek: $anchorWeek,
            rotationIntervalWeeks: $interval,
            isActive: true,
            anchorYear: $anchorYear,
        );
    }
}
