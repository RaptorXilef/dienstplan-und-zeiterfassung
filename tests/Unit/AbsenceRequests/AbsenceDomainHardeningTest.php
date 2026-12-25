<?php

declare(strict_types=1);

namespace App\Tests\Unit\AbsenceRequests;

use App\AbsenceRequests\Domain\AbsenceQuotaEvaluator;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\CapacityCalendarDay;
use App\AbsenceRequests\Domain\OccupiedAbsenceRecord;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\WorkdaySlot;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class AbsenceDomainHardeningTest extends TestCase
{
    public function testAbsenceRequestTypeMetadataAndClassification(): void
    {
        foreach (AbsenceRequestType::cases() as $type) {
            self::assertNotSame('', $type->label());
            self::assertNotSame('', $type->badgeCategory());
        }

        self::assertSame('Urlaub', AbsenceRequestType::Urlaub->canonicalDayNote());
        self::assertSame('Mehrzeit', AbsenceRequestType::OvertimeReductionHourly->canonicalDayNote());
        self::assertSame('', AbsenceRequestType::CustomCode->canonicalDayNote());
        self::assertTrue(AbsenceRequestType::OvertimeReductionHourly->isHourly());
        self::assertFalse(AbsenceRequestType::OvertimeReductionDay->isHourly());
        self::assertTrue(AbsenceRequestType::Azv->isOptionalBuiltIn());
        self::assertTrue(AbsenceRequestType::Regenerationstag->isOptionalBuiltIn());
        self::assertTrue(AbsenceRequestType::Bildungsurlaub->isOptionalBuiltIn());
        self::assertFalse(AbsenceRequestType::Urlaub->isOptionalBuiltIn());
        self::assertTrue(AbsenceRequestType::CustomCode->isCustomCode());
        self::assertFalse(AbsenceRequestType::Urlaub->isCustomCode());
    }

    public function testQuotaEvaluatorHandlesNoRuleOverQuotaTruncationCapacityCalendarAndScheduleExtraction(): void
    {
        $evaluator = new AbsenceQuotaEvaluator();
        $area1 = AreaId::fromString('019c0000-0000-7000-8000-0000000000a1');
        $area2 = AreaId::fromString('019c0000-0000-7000-8000-0000000000a2');
        $staffRequester = StaffId::fromString('019c0000-0000-7000-8000-0000000000b1');
        $staffOther1 = StaffId::fromString('019c0000-0000-7000-8000-0000000000b2');
        $staffOther2 = StaffId::fromString('019c0000-0000-7000-8000-0000000000b3');

        $slots = [
            new WorkdaySlot('2026-07-06', 2026, 28, 1),
            new WorkdaySlot('2026-07-07', 2026, 28, 2),
            new WorkdaySlot('2026-07-08', 2026, 28, 3),
        ];

        // No rules configured -> no conflict
        $noRuleRes = $evaluator->evaluate($slots, $staffRequester, $area1, 'Sterne', [], []);
        self::assertFalse($noRuleRes->hasQuotaConflict);
        self::assertNull($noRuleRes->days[0]->activeRuleName);

        // Specific rule overrides default rule, >2 conflicts truncates summary with "(+ 1 weitere Tage)"
        $defaultRule = new QuotaRuleDefinition('r-def', 'Standard', null, null, maxPerArea: 2, maxPerFacility: 4);
        $summerRule = new QuotaRuleDefinition('r-sum', 'Sommerferien', '2026-07-01', '2026-07-31', maxPerArea: 1, maxPerFacility: 2);
        $occupied = [
            new OccupiedAbsenceRecord('2026-07-06', $staffOther1, $area1),
            new OccupiedAbsenceRecord('2026-07-07', $staffOther1, $area1),
            new OccupiedAbsenceRecord('2026-07-08', $staffOther1, $area1),
            // Duplicate for same staff on same date must be deduplicated
            new OccupiedAbsenceRecord('2026-07-06', $staffOther1, $area1),
            // Requester's own existing absence must be excluded
            new OccupiedAbsenceRecord('2026-07-06', $staffRequester, $area1),
        ];

        $conflictRes = $evaluator->evaluate($slots, $staffRequester, $area1, '  ', $occupied, [$defaultRule, $summerRule]);
        self::assertTrue($conflictRes->hasQuotaConflict);
        self::assertNotNull($conflictRes->warningSummary);
        self::assertStringContainsString('Sommerferien-Kontingent ueberschritten', $conflictRes->warningSummary);
        self::assertStringContainsString('(+ 1 weitere Tage)', $conflictRes->warningSummary);
        self::assertSame(1, $conflictRes->days[0]->areaCurrentCount);

        // Capacity calendar: holiday, no-rule, open, tight, full (area full & facility full), and viewer without area
        $calendarOccupied = [
            new OccupiedAbsenceRecord('2026-07-06', $staffOther1, $area1), // area1 full (0/1)
            new OccupiedAbsenceRecord('2026-07-07', $staffOther1, $area2),
            new OccupiedAbsenceRecord('2026-07-07', $staffOther2, $area2), // facility full (0/2), area1 has 1/1
        ];
        $calendar = $evaluator->buildCapacityCalendar(
            fromDateIso: '2026-07-06',
            toDateIso: '2026-07-10',
            viewerAreaId: $area1,
            existingAbsences: $calendarOccupied,
            rules: [$summerRule],
            facilityDayNoticesByYearWeek: [2026 => [28 => [5 => 'Feiertag']]],
        );
        self::assertCount(5, $calendar);
        self::assertSame(CapacityCalendarDay::STATUS_FULL, $calendar[0]->status);
        self::assertStringContainsString('0 von 1 frei in deinem Bereich', $calendar[0]->availabilityLabel);
        self::assertSame(CapacityCalendarDay::STATUS_FULL, $calendar[1]->status);
        self::assertStringContainsString('Haus-Kontingent ausgeschoepft', $calendar[1]->availabilityLabel);
        self::assertSame(CapacityCalendarDay::STATUS_TIGHT, $calendar[2]->status);
        self::assertSame(CapacityCalendarDay::STATUS_HOLIDAY, $calendar[4]->status);

        // Without viewerAreaId and without rule
        $noAreaCalendar = $evaluator->buildCapacityCalendar('2026-07-07', '2026-07-08', null, $calendarOccupied, [$summerRule]);
        self::assertStringContainsString('0 von 2 frei im Haus', $noAreaCalendar[0]->availabilityLabel);
        self::assertStringContainsString('2 von 2 frei im Haus', $noAreaCalendar[1]->availabilityLabel);
        self::assertSame(CapacityCalendarDay::STATUS_OPEN, $noAreaCalendar[1]->status);

        $noRuleCalendar = $evaluator->buildCapacityCalendar('2026-07-08', '2026-07-08', null, [], []);
        self::assertSame(CapacityCalendarDay::STATUS_OPEN, $noRuleCalendar[0]->status);
        self::assertStringContainsString('kein Kontingent', $noRuleCalendar[0]->availabilityLabel);

        // Schedule extraction filters valid quota-relevant notes
        $snapshot = new WorkspaceSnapshot(
            facilityId: FacilityId::fromString('019c0000-0000-7000-8000-0000000000f1'),
            planningYear: 2026,
            facilityName: 'Kita Quota',
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord($staffOther1, 'Kraft 1', null, $area1, false, 5, 39.0, 30.0, 0.0, 0, 0.0, 0.0, 1, true),
            ],
            weeks: [
                new WeekScheduleRecord(53, []), // invalid week for 2025 (52 weeks) skipped
                new WeekScheduleRecord(28, [], [
                    new EmployeeWeekRecord($staffOther1, [
                        1 => new DayEntryRecord(1, dayNote: 'Urlaub'),
                        2 => new DayEntryRecord(2, dayNote: 'Mehrzeit 2h'),
                        3 => new DayEntryRecord(3, dayNote: 'UeS'),
                        4 => new DayEntryRecord(4, dayNote: 'Fortbildung'),
                        5 => new DayEntryRecord(5, dayNote: null),
                        6 => new DayEntryRecord(6, dayNote: 'Urlaub'), // weekend skipped
                    ]),
                ]),
            ],
        );

        $extracted = $evaluator->extractScheduleAbsences([2025 => $snapshot]);
        self::assertCount(3, $extracted);
        self::assertSame('2025-07-07', $extracted[0]->dateIso);
        self::assertSame('2025-07-08', $extracted[1]->dateIso);
        self::assertSame('2025-07-09', $extracted[2]->dateIso);

        // Invalid range throws
        $this->expectException(\InvalidArgumentException::class);
        $evaluator->buildCapacityCalendar('2026-07-10', '2026-07-06', null, [], []);
    }
}
