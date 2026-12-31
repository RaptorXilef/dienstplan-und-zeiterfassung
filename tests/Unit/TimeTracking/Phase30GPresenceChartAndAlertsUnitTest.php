<?php

declare(strict_types=1);

namespace App\Tests\Unit\TimeTracking;

use App\TimeTracking\Domain\ManagementAlertEvaluator;
use App\TimeTracking\Domain\ManagementAlertRecordInput;
use App\TimeTracking\Domain\TeamPresenceChartCalculator;
use App\TimeTracking\Domain\TeamPresenceQualificationFilter;
use App\TimeTracking\Domain\TeamPresenceRecordInput;
use App\TimeTracking\Domain\TeamPresenceStaffInput;
use App\TimeTracking\Domain\TimeInterval;
use PHPUnit\Framework\TestCase;

final class Phase30GPresenceChartAndAlertsUnitTest extends TestCase
{
    public function testDeterministicAlertKeyRemainsStableForSameIncidentAndChangesOnNewIncident(): void
    {
        $evaluator = new ManagementAlertEvaluator();
        $reference = new \DateTimeImmutable('2026-06-30', new \DateTimeZone('UTC'));

        $baseRecords = [
            new ManagementAlertRecordInput('staff-1', 'Anna Eins', 'Krippe', '2026-06-10', true, 0),
            new ManagementAlertRecordInput('staff-1', 'Anna Eins', 'Krippe', '2026-06-15', true, 0),
            new ManagementAlertRecordInput('staff-1', 'Anna Eins', 'Krippe', '2026-06-20', true, 0),
        ];

        $firstRun = $evaluator->evaluate($baseRecords, $reference, 30, 3, 120);
        $secondRun = $evaluator->evaluate($baseRecords, $reference->modify('+1 day'), 30, 3, 120);

        self::assertCount(1, $firstRun);
        self::assertCount(1, $secondRun);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $firstRun[0]->alertKey);
        self::assertSame($firstRun[0]->alertKey, $secondRun[0]->alertKey);

        // New break warning incident advances latestTriggerDate & observedValue -> new alertKey!
        $withNewIncident = [
            ...$baseRecords,
            new ManagementAlertRecordInput('staff-1', 'Anna Eins', 'Krippe', '2026-06-25', true, 0),
        ];
        $afterNewIncident = $evaluator->evaluate($withNewIncident, $reference, 30, 3, 120);

        self::assertCount(1, $afterNewIncident);
        self::assertNotSame($firstRun[0]->alertKey, $afterNewIncident[0]->alertKey);
        self::assertSame(4, $afterNewIncident[0]->observedValue);
    }

    public function testPresenceTimelineHandlesBreaksSplitBlocksStaggeredShiftsOpenPunchesAndCeilingVsTarget(): void
    {
        $calculator = new TeamPresenceChartCalculator();
        $tz = new \DateTimeZone('Europe/Berlin');
        $now = new \DateTimeImmutable('2026-06-15 11:15:00', $tz);

        $staffInputs = [
            // Employed + scheduled specialist (present 07:00-11:15 with break 09:00-09:30)
            new TeamPresenceStaffInput('s1', 'area-a', true, true, true),
            // Employed + scheduled non-specialist (split blocks 08:00-10:00 and 09:30-11:00 -> deduplicated!)
            new TeamPresenceStaffInput('s2', 'area-a', false, true, true),
            // Employed specialist on vacation/sick (no scheduled shift, still counts toward employedCeiling!)
            new TeamPresenceStaffInput('s3', 'area-a', true, true, false),
            // Inactive / outgoing-seconded staff -> excluded from BOTH ceiling and target
            new TeamPresenceStaffInput('s4', 'area-a', true, false, false),
            // Area B non-specialist, employed & scheduled, not yet punched in
            new TeamPresenceStaffInput('s5', 'area-b', false, true, true),
        ];

        $recordInputs = [
            new TeamPresenceRecordInput(
                staffId: 's1',
                areaId: 'area-a',
                isSpecialist: true,
                workIntervals: [
                    new TimeInterval(new \DateTimeImmutable('2026-06-15 07:00:00', $tz), null),
                ],
                breakIntervals: [
                    new TimeInterval(
                        new \DateTimeImmutable('2026-06-15 09:00:00', $tz),
                        new \DateTimeImmutable('2026-06-15 09:30:00', $tz),
                    ),
                ],
                openSegmentCapAt: $now,
            ),
            new TeamPresenceRecordInput(
                staffId: 's2',
                areaId: 'area-a',
                isSpecialist: false,
                workIntervals: [
                    new TimeInterval(
                        new \DateTimeImmutable('2026-06-15 08:00:00', $tz),
                        new \DateTimeImmutable('2026-06-15 10:00:00', $tz),
                    ),
                    new TimeInterval(
                        new \DateTimeImmutable('2026-06-15 09:30:00', $tz),
                        new \DateTimeImmutable('2026-06-15 11:00:00', $tz),
                    ),
                ],
                breakIntervals: [],
            ),
        ];

        $result = $calculator->calculate(
            dateIso: '2026-06-15',
            staffInputs: $staffInputs,
            recordInputs: $recordInputs,
            visibleAreas: [
                ['id' => 'area-a', 'name' => 'Krippe'],
                ['id' => 'area-b', 'name' => 'Hort'],
            ],
            qualification: TeamPresenceQualificationFilter::All,
            isAreaRestricted: false,
            now: $now,
        );

        self::assertNotNull($result['house']);
        self::assertSame(4, $result['house']->employedCeiling);
        self::assertSame(3, $result['house']->scheduledTarget);
        self::assertSame(2, $result['house']->peakActual);

        $byLabel = [];
        foreach ($result['house']->points as $pt) {
            $byLabel[$pt['label']] = $pt['actual'];
        }

        self::assertSame(0, $byLabel['06:45']);
        self::assertSame(1, $byLabel['07:00']); // s1 checked in
        self::assertSame(2, $byLabel['08:00']); // s1 + s2
        self::assertSame(1, $byLabel['09:00']); // s1 on break, s2 present
        self::assertSame(1, $byLabel['09:15']); // s1 still on break
        self::assertSame(2, $byLabel['09:30']); // s1 back, s2 overlapping split blocks counted once!
        self::assertSame(1, $byLabel['11:00']); // s2 checked out, s1 still open
        self::assertSame(1, $byLabel['11:15']); // capped at now
        self::assertNull($byLabel['11:30']); // future bucket is null!
    }

    public function testQualificationFilteringAndAreaRestrictionHideHouseAggregateAndFilterCounts(): void
    {
        $calculator = new TeamPresenceChartCalculator();
        $tz = new \DateTimeZone('Europe/Berlin');
        $now = new \DateTimeImmutable('2026-06-15 12:00:00', $tz);

        $staffInputs = [
            new TeamPresenceStaffInput('sp1', 'area-a', true, true, true),
            new TeamPresenceStaffInput('ns1', 'area-a', false, true, true),
            new TeamPresenceStaffInput('sp2', 'area-b', true, true, true),
        ];
        $records = [
            new TeamPresenceRecordInput('sp1', 'area-a', true, [
                new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $tz), new \DateTimeImmutable('2026-06-15 12:00:00', $tz)),
            ], []),
            new TeamPresenceRecordInput('ns1', 'area-a', false, [
                new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $tz), new \DateTimeImmutable('2026-06-15 12:00:00', $tz)),
            ], []),
            new TeamPresenceRecordInput('sp2', 'area-b', true, [
                new TimeInterval(new \DateTimeImmutable('2026-06-15 08:00:00', $tz), new \DateTimeImmutable('2026-06-15 12:00:00', $tz)),
            ], []),
        ];

        $specialist = $calculator->calculate(
            '2026-06-15',
            $staffInputs,
            $records,
            [['id' => 'area-a', 'name' => 'Krippe']],
            TeamPresenceQualificationFilter::Specialist,
            isAreaRestricted: true,
            now: $now,
        );

        self::assertNull($specialist['house']);
        self::assertCount(1, $specialist['areas']);
        self::assertSame(1, $specialist['areas'][0]->employedCeiling);
        self::assertSame(1, $specialist['areas'][0]->scheduledTarget);
        self::assertSame(1, $specialist['areas'][0]->peakActual);

        $nonSpecialist = $calculator->calculate(
            '2026-06-15',
            $staffInputs,
            $records,
            [['id' => 'area-a', 'name' => 'Krippe'], ['id' => 'area-b', 'name' => 'Hort']],
            TeamPresenceQualificationFilter::NonSpecialist,
            isAreaRestricted: false,
            now: $now,
        );

        self::assertNotNull($nonSpecialist['house']);
        self::assertSame(1, $nonSpecialist['house']->employedCeiling);
        self::assertSame(1, $nonSpecialist['house']->scheduledTarget);
        self::assertSame(1, $nonSpecialist['house']->peakActual);
        self::assertSame(0, $nonSpecialist['areas'][1]->employedCeiling);
    }

    public function testWindowExpandsForEarlyAndLatePunchesAndIgnoresStaleUnclosedPastSegments(): void
    {
        $calculator = new TeamPresenceChartCalculator();
        $tz = new \DateTimeZone('Europe/Berlin');
        $now = new \DateTimeImmutable('2026-06-15 10:00:00', $tz);

        $records = [
            // Early start at 04:30, late end at 20:15
            new TeamPresenceRecordInput('s1', 'area-a', true, [
                new TimeInterval(new \DateTimeImmutable('2026-06-14 04:30:00', $tz), new \DateTimeImmutable('2026-06-14 20:15:00', $tz)),
            ], []),
            // Stale unclosed segment from past day with openSegmentCapAt = null -> MUST be ignored!
            new TeamPresenceRecordInput('s2', 'area-a', true, [
                new TimeInterval(new \DateTimeImmutable('2026-06-14 08:00:00', $tz), null),
            ], [], openSegmentCapAt: null),
        ];

        $result = $calculator->calculate(
            '2026-06-14',
            [
                new TeamPresenceStaffInput('s1', 'area-a', true, true, true),
                new TeamPresenceStaffInput('s2', 'area-a', true, true, true),
            ],
            $records,
            [['id' => 'area-a', 'name' => 'Krippe']],
            TeamPresenceQualificationFilter::All,
            isAreaRestricted: false,
            now: $now,
        );

        self::assertSame(240, $result['windowStartMinute']); // 04:00
        self::assertSame(1260, $result['windowEndMinute']); // 21:00
        self::assertNotNull($result['house']);
        self::assertSame(1, $result['house']->peakActual);
    }
}
