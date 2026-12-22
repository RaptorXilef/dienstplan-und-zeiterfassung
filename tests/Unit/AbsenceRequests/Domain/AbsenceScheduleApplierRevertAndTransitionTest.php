<?php

declare(strict_types=1);

namespace App\Tests\Unit\AbsenceRequests\Domain;

use App\AbsenceRequests\Domain\AbsenceScheduleApplier;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Domain\WorkdaySlot;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use PHPUnit\Framework\TestCase;

final class AbsenceScheduleApplierRevertAndTransitionTest extends TestCase
{
    public function testReplaceKarenzWithCertificateAndRemoveAbsencePreserveUnrelatedMetadata(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-0000000016f5');
        $staffId = StaffId::fromString('01950000-0000-7000-8000-0000000016f6');
        $event = new DayEventRecord(
            id: 'evt-1',
            templateId: null,
            code: 'DB',
            title: 'Team-Meeting',
            startHour: 14,
            startMinute: 0,
            endHour: 15,
            endMinute: 0,
        );

        $monEntry = new DayEntryRecord(
            dayOfWeek: 1,
            block1: null,
            block2: null,
            dayNote: 'Karenztag | DB',
            timesheetRemarkOverride: 'Chef-Notiz',
            dayEvents: [$event],
            employeeTimesheetNote: 'Eigene Notiz',
        );
        $tueEntry = new DayEntryRecord(
            dayOfWeek: 2,
            block1: null,
            block2: null,
            dayNote: 'Urlaub | DB',
            dayEvents: [$event],
            employeeTimesheetNote: 'Urlaubs-Notiz',
        );
        $wedEntry = new DayEntryRecord(
            dayOfWeek: 3,
            block1: null,
            block2: null,
            dayNote: 'Urlaub',
        );
        $thuEntry = new DayEntryRecord(
            dayOfWeek: 4,
            block1: new ShiftBlockRecord(8, 0, 12, 0),
            block2: null,
            dayNote: 'Mehrzeit 12:00-14:00 | DB',
            dayEvents: [$event],
        );

        $row = new EmployeeWeekRecord(
            staffId: $staffId,
            days: [
                1 => $monEntry,
                2 => $tueEntry,
                3 => $wedEntry,
                4 => $thuEntry,
            ],
        );
        $week = new WeekScheduleRecord(
            weekNumber: 20,
            facilityDayNotices: [],
            employeeRows: [$row],
            publishedAt: new \DateTimeImmutable('2026-05-01 08:00:00', new \DateTimeZone('UTC')),
            publishedByUserId: '01950000-0000-7000-8000-0000000016f9',
            publishedSnapshot: new PublishedWeekSnapshot(
                facilityDayNotices: [],
                employeeRows: [$row],
            ),
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Test',
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [],
            weeks: [$week],
        );

        $applier = new AbsenceScheduleApplier();

        // 1) Convert Monday KO -> KA preserving DB token, events, and notes in both draft & published
        $afterCert = $applier->replaceSickLeaveDayNote(
            snapshot: $snapshot,
            staffId: $staffId,
            workdays: [new WorkdaySlot('2026-05-11', 2026, 20, 1)],
            fromCanonicalNote: SickLeaveType::Karenztag->value,
            toCanonicalNote: SickLeaveType::KrankMitAttest->value,
        );

        $monDraft = $afterCert->weeks[0]->employeeRows[0]->days[1];
        self::assertSame('Krank mit Attest | DB', $monDraft->dayNote);
        self::assertSame('Eigene Notiz', $monDraft->employeeTimesheetNote);
        self::assertSame('Chef-Notiz', $monDraft->timesheetRemarkOverride);
        self::assertCount(1, $monDraft->dayEvents);

        $monPub = $afterCert->weeks[0]->publishedSnapshot?->employeeRows[0]->days[1];
        self::assertNotNull($monPub);
        self::assertSame('Krank mit Attest | DB', $monPub->dayNote);

        // 2) Remove full-day Urlaub from Tue (preserves DB + event + note) and Wed (unsets empty DayEntryRecord)
        $afterCancel = $applier->removeFullDayAbsence(
            snapshot: $afterCert,
            staffId: $staffId,
            workdays: [
                new WorkdaySlot('2026-05-12', 2026, 20, 2),
                new WorkdaySlot('2026-05-13', 2026, 20, 3),
            ],
            expectedCanonicalDayNote: 'Urlaub',
        );

        $tueDraft = $afterCancel->weeks[0]->employeeRows[0]->days[2];
        self::assertSame('DB', $tueDraft->dayNote);
        self::assertSame('Urlaubs-Notiz', $tueDraft->employeeTimesheetNote);
        self::assertCount(1, $tueDraft->dayEvents);
        self::assertArrayNotHasKey(3, $afterCancel->weeks[0]->employeeRows[0]->days);
        self::assertArrayNotHasKey(3, $afterCancel->weeks[0]->publishedSnapshot?->employeeRows[0]->days ?? []);

        // 3) Remove hourly Mehrzeit 12:00-14:00 from Thu (preserves block1, DB token, and dayEvents)
        $afterHourlyCancel = $applier->removeHourlyOvertimeReduction(
            snapshot: $afterCancel,
            staffId: $staffId,
            workdays: [new WorkdaySlot('2026-05-14', 2026, 20, 4)],
            reductionWindow: new TimeRange(new TimeOfDay(12, 0), new TimeOfDay(14, 0)),
        );

        $thuDraft = $afterHourlyCancel->weeks[0]->employeeRows[0]->days[4];
        self::assertSame('DB', $thuDraft->dayNote);
        self::assertNotNull($thuDraft->block1);
        self::assertCount(1, $thuDraft->dayEvents);
    }
}
