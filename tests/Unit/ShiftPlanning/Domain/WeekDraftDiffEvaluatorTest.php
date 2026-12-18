<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\WeekCellDiffKind;
use App\ShiftPlanning\Domain\WeekDraftDiffEvaluator;
use App\ShiftPlanning\Domain\WeekPublicationStatus;
use PHPUnit\Framework\TestCase;

final class WeekDraftDiffEvaluatorTest extends TestCase
{
    public function testNullOrEmptyNeverPublishedWeekEvaluatesToEmpty(): void
    {
        $evaluator = new WeekDraftDiffEvaluator();

        $nullResult = $evaluator->evaluate(null);
        self::assertSame(WeekPublicationStatus::Empty, $nullResult->status);
        self::assertFalse($nullResult->hasAnyUnpublishedChanges());
        self::assertSame(0, $nullResult->changedCellCount());

        $emptyWeekResult = $evaluator->evaluate(new WeekScheduleRecord(weekNumber: 5));
        self::assertSame(WeekPublicationStatus::Empty, $emptyWeekResult->status);
        self::assertSame([], $emptyWeekResult->changedCellsByStaffAndDay);
        self::assertSame([], $emptyWeekResult->changedNoticeDays);
    }

    public function testNeverPublishedWeekWithShiftsAndWeekendAndNoticeEvaluatesToDraftWithExactCells(): void
    {
        $evaluator = new WeekDraftDiffEvaluator();
        $staffA = StaffId::fromString('01955c60-0000-7000-8000-000000000101');
        $staffB = StaffId::fromString('01955c60-0000-7000-8000-000000000102');

        $draftWeek = new WeekScheduleRecord(
            weekNumber: 12,
            facilityDayNotices: [3 => 'Teamtag'],
            employeeRows: [
                new EmployeeWeekRecord($staffA, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
                    6 => new DayEntryRecord(6, new ShiftBlockRecord(9, 0, 13, 0), dayNote: 'Sommerfest'),
                ]),
                new EmployeeWeekRecord($staffB, [
                    2 => new DayEntryRecord(2, dayNote: 'Urlaub'),
                ]),
            ],
        );

        $result = $evaluator->evaluate($draftWeek);

        self::assertSame(WeekPublicationStatus::Draft, $result->status);
        self::assertTrue($result->hasAnyUnpublishedChanges());
        self::assertSame(3, $result->changedCellCount());
        self::assertSame(WeekCellDiffKind::Draft, $result->cellDiffKind($staffA->toString(), 1));
        self::assertNull($result->cellDiffKind($staffA->toString(), 2));
        self::assertSame(WeekCellDiffKind::Draft, $result->cellDiffKind($staffA->toString(), 6));
        self::assertSame(WeekCellDiffKind::Draft, $result->cellDiffKind($staffB->toString(), 2));
        self::assertTrue($result->isNoticeDayChanged(3));
        self::assertFalse($result->isNoticeDayChanged(1));
    }

    public function testPublishedWeekMatchingIdenticalDraftRemainsPublished(): void
    {
        $evaluator = new WeekDraftDiffEvaluator();
        $staffA = StaffId::fromString('01955c60-0000-7000-8000-000000000201');

        $week = (new WeekScheduleRecord(
            weekNumber: 14,
            facilityDayNotices: [5 => 'Feiertag'],
            employeeRows: [
                new EmployeeWeekRecord($staffA, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 14, 0), dayNote: 'Fruehdienst'),
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-03-20 10:00:00', new \DateTimeZone('UTC')), 'user-1');

        // Re-save identical content (with whitespace variations that normalize identically)
        $resavedIdentical = $week->withDraftContent(
            facilityDayNotices: [5 => '  Feiertag  '],
            employeeRows: [
                new EmployeeWeekRecord($staffA, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 14, 0), dayNote: '  Fruehdienst '),
                ]),
            ],
        );

        $result = $evaluator->evaluate($resavedIdentical);

        self::assertSame(WeekPublicationStatus::Published, $result->status);
        self::assertFalse($result->hasAnyUnpublishedChanges());
        self::assertSame(0, $result->changedCellCount());
        self::assertSame([], $result->changedNoticeDays);
    }

    public function testModifiedAfterPublishDetectsAddedModifiedClearedAndWeekendCells(): void
    {
        $evaluator = new WeekDraftDiffEvaluator();
        $staffA = StaffId::fromString('01955c60-0000-7000-8000-000000000301');
        $staffB = StaffId::fromString('01955c60-0000-7000-8000-000000000302');

        $publishedWeek = (new WeekScheduleRecord(
            weekNumber: 18,
            facilityDayNotices: [1 => 'Start'],
            employeeRows: [
                new EmployeeWeekRecord($staffA, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 14, 0)),
                    3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 14, 0)),
                ]),
                new EmployeeWeekRecord($staffB, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 15, 0)),
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-04-20 08:00:00', new \DateTimeZone('UTC')), 'planner-1');

        // Modify staffA Tue, clear staffA Wed, add staffA Sun (day 7), keep staffA Mon & staffB Mon identical, change Thu notice
        $editedWeek = $publishedWeek->withDraftContent(
            facilityDayNotices: [1 => 'Start', 4 => 'Elternabend'],
            employeeRows: [
                new EmployeeWeekRecord($staffA, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(9, 30, 16, 0)),
                    7 => new DayEntryRecord(7, new ShiftBlockRecord(10, 0, 14, 0), dayNote: 'Tag der offenen Tuer'),
                ]),
                new EmployeeWeekRecord($staffB, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 15, 0)),
                ]),
            ],
        );

        $result = $evaluator->evaluate($editedWeek);

        self::assertSame(WeekPublicationStatus::ModifiedAfterPublish, $result->status);
        self::assertTrue($result->hasAnyUnpublishedChanges());
        self::assertSame(3, $result->changedCellCount());
        self::assertNull($result->cellDiffKind($staffA->toString(), 1));
        self::assertSame(WeekCellDiffKind::Changed, $result->cellDiffKind($staffA->toString(), 2));
        self::assertSame(WeekCellDiffKind::Changed, $result->cellDiffKind($staffA->toString(), 3));
        self::assertSame(WeekCellDiffKind::Changed, $result->cellDiffKind($staffA->toString(), 7));
        self::assertNull($result->cellDiffKind($staffB->toString(), 1));
        self::assertFalse($result->isNoticeDayChanged(1));
        self::assertTrue($result->isNoticeDayChanged(4));
        self::assertSame([$staffA->toString()], $result->affectedStaffIds);

        // Verify per-employee change summaries for re-publish notifications
        self::assertNotNull($publishedWeek->publishedSnapshot);
        $summaries = $evaluator->detectPerEmployeeChangeSummaries($publishedWeek->publishedSnapshot, $editedWeek);
        self::assertArrayHasKey($staffA->toString(), $summaries);
        self::assertArrayNotHasKey($staffB->toString(), $summaries);
        self::assertStringContainsString('Di: 08:00-14:00 -> 09:30-16:00', $summaries[$staffA->toString()]);
        self::assertStringContainsString('Mi: 08:00-14:00 -> Frei', $summaries[$staffA->toString()]);
        self::assertStringContainsString('So: Frei -> 10:00-14:00 / Tag der offenen Tuer', $summaries[$staffA->toString()]);
    }
}
