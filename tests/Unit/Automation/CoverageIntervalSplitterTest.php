<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation;

use App\Automation\Domain\CoverageIntervalSplitter;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\NonFacilityDayKind;
use App\Contracts\Workspace\NonFacilityDayMode;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;
use PHPUnit\Framework\TestCase;

final class CoverageIntervalSplitterTest extends TestCase
{
    private CoverageIntervalSplitter $splitter;

    protected function setUp(): void
    {
        $this->splitter = new CoverageIntervalSplitter();
    }

    public function testTimedMpaEventSubtractsIntervalFromGroupAndFacilityCoverage(): void
    {
        $group1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000101');
        $staff = $this->makeStaff('0195b6a0-0000-7000-8000-000000000010', 'MA Alpha', $group1);

        $day = new DayEntryRecord(
            dayOfWeek: 1,
            block1: new ShiftBlockRecord(8, 0, 16, 0),
            dayEvents: [
                new DayEventRecord(
                    id: 'evt-mpa-1',
                    templateId: null,
                    code: 'mpa',
                    title: 'MPA',
                    startHour: 10,
                    startMinute: 0,
                    endHour: 12,
                    endMinute: 0,
                    countsInGroupCoverage: false,
                ),
            ],
        );

        $result = $this->splitter->splitDay($staff, $day);

        $expected = [
            ['start' => 480, 'end' => 600],
            ['start' => 720, 'end' => 960],
        ];
        self::assertSame($expected, $result->intervalsForScope($group1));
        self::assertSame($expected, $result->intervalsForScope(null));
    }

    public function testAllDayHomeofficeAndLegacyDayNotesProduceZeroCoverage(): void
    {
        $group1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000101');
        $staff = $this->makeStaff('0195b6a0-0000-7000-8000-000000000011', 'MA Beta', $group1);

        $allDayHomeofficeEvent = new DayEntryRecord(
            dayOfWeek: 1,
            block1: new ShiftBlockRecord(8, 0, 16, 0),
            dayEvents: [
                new DayEventRecord(
                    id: 'evt-ho-allday',
                    templateId: null,
                    code: 'homeoffice',
                    title: 'Homeoffice',
                    countsInGroupCoverage: false,
                ),
            ],
        );
        self::assertTrue($this->splitter->splitDay($staff, $allDayHomeofficeEvent)->isEmpty());

        foreach (['Homeoffice', 'HO', 'MPA', 'Mittelbare paed. Arbeit'] as $legacyNote) {
            $legacyDay = new DayEntryRecord(
                dayOfWeek: 2,
                block1: new ShiftBlockRecord(8, 0, 16, 0),
                dayNote: $legacyNote,
            );
            self::assertTrue(
                $this->splitter->splitDay($staff, $legacyDay)->isEmpty(),
                sprintf('Legacy dayNote "%s" must contribute zero group coverage.', $legacyNote),
            );
        }

        // Narrower timed event overrides plain dayNote "MPA"
        $timedOverrideDay = new DayEntryRecord(
            dayOfWeek: 3,
            block1: new ShiftBlockRecord(8, 0, 16, 0),
            dayNote: 'MPA',
            dayEvents: [
                new DayEventRecord(
                    id: 'evt-mpa-override',
                    templateId: null,
                    code: 'mpa',
                    title: 'MPA',
                    startHour: 13,
                    startMinute: 0,
                    endHour: 14,
                    endMinute: 30,
                    countsInGroupCoverage: false,
                ),
            ],
        );
        $overrideResult = $this->splitter->splitDay($staff, $timedOverrideDay);
        self::assertSame(
            [
                ['start' => 480, 'end' => 780],
                ['start' => 870, 'end' => 960],
            ],
            $overrideResult->intervalsForScope($group1),
        );
    }

    public function testCrossGroupSpringenTransfersExactIntervalWithoutFacilityDoubleCount(): void
    {
        $group1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000101');
        $group2 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000102');
        $staff = $this->makeStaff('0195b6a0-0000-7000-8000-000000000012', 'MA Gamma', $group1);

        $day = new DayEntryRecord(
            dayOfWeek: 1,
            block1: new ShiftBlockRecord(8, 0, 16, 0),
            dayEvents: [
                new DayEventRecord(
                    id: 'evt-springen-1',
                    templateId: null,
                    code: 'springen',
                    title: 'Aushelfen / Springen',
                    startHour: 10,
                    startMinute: 0,
                    endHour: 12,
                    endMinute: 0,
                    countsInGroupCoverage: true,
                    targetAreaId: $group2,
                    enteredByEmployee: true,
                ),
            ],
        );

        $result = $this->splitter->splitDay($staff, $day);

        self::assertSame(
            [
                ['start' => 480, 'end' => 600],
                ['start' => 720, 'end' => 960],
            ],
            $result->intervalsForScope($group1),
        );
        self::assertSame(
            [
                ['start' => 600, 'end' => 720],
            ],
            $result->intervalsForScope($group2),
        );
        // Facility-wide presence stays a single interval 08:00-16:00 (no double counting)
        self::assertSame(
            [
                ['start' => 480, 'end' => 960],
            ],
            $result->intervalsForScope(null),
        );
    }

    public function testNonCoverageEventTakesPrecedenceOverOverlappingSpringen(): void
    {
        $group1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000101');
        $group2 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000102');
        $staff = $this->makeStaff('0195b6a0-0000-7000-8000-000000000013', 'MA Delta', $group1);

        $day = new DayEntryRecord(
            dayOfWeek: 1,
            block1: new ShiftBlockRecord(8, 0, 16, 0),
            dayEvents: [
                new DayEventRecord(
                    id: 'evt-springen',
                    templateId: null,
                    code: 'springen',
                    title: 'Aushelfen / Springen',
                    startHour: 10,
                    startMinute: 0,
                    endHour: 14,
                    endMinute: 0,
                    countsInGroupCoverage: true,
                    targetAreaId: $group2,
                ),
                new DayEventRecord(
                    id: 'evt-talk',
                    templateId: null,
                    code: 'elterngespraech',
                    title: 'Elterngespraech',
                    startHour: 11,
                    startMinute: 0,
                    endHour: 11,
                    endMinute: 45,
                    countsInGroupCoverage: false,
                ),
            ],
        );

        $result = $this->splitter->splitDay($staff, $day);

        self::assertSame(
            [
                ['start' => 600, 'end' => 660],
                ['start' => 705, 'end' => 840],
            ],
            $result->intervalsForScope($group2),
        );
        self::assertSame(
            [
                ['start' => 480, 'end' => 660],
                ['start' => 705, 'end' => 960],
            ],
            $result->intervalsForScope(null),
        );
    }

    public function testAdditionalBlocksThreeAndFourContributeToCoverageIntervals(): void
    {
        $group1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000101');
        $staff = $this->makeStaff('0195b6a0-0000-7000-8000-000000000014', 'MA MultiBlock', $group1);

        $day = new DayEntryRecord(
            dayOfWeek: 1,
            block1: new ShiftBlockRecord(7, 30, 13, 30),
            block2: new ShiftBlockRecord(14, 0, 16, 0),
            additionalBlocks: [
                new ShiftBlockRecord(16, 15, 17, 30),
            ],
        );

        $result = $this->splitter->splitDay($staff, $day);

        $expected = [
            ['start' => 450, 'end' => 810],
            ['start' => 840, 'end' => 960],
            ['start' => 975, 'end' => 1050],
        ];
        self::assertSame($expected, $result->intervalsForScope($group1));
        self::assertSame($expected, $result->intervalsForScope(null));
    }

    public function testCompositePipeSeparatedNotesExcludeMpaHomeofficeAbsencesAndExternalWorkDaysFromCoverage(): void
    {
        $group1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000000101');
        $staff = new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000000015'),
            displayName: 'MA Composite',
            personnelNumber: null,
            areaId: $group1,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
            nonFacilityDayRule: new NonFacilityDayRuleRecord(
                mode: NonFacilityDayMode::Fixed,
                kind: NonFacilityDayKind::ExternalWorkDay,
                label: 'IT-Tag',
                externalWorkHours: 8.0,
                fixedWeekdays: [5],
                daysPerWeek: 1,
            ),
        );

        foreach (['MPA | DB | Jour-Fixe', 'W1 | Homeoffice', 'W1 | Urlaub', 'Springer Mitte | Krank', 'IT-Tag | Projekt X'] as $compositeNote) {
            $day = new DayEntryRecord(
                dayOfWeek: 1,
                block1: new ShiftBlockRecord(8, 0, 16, 0),
                dayNote: $compositeNote,
            );
            self::assertTrue(
                $this->splitter->splitDay($staff, $day)->isEmpty(),
                sprintf('Composite dayNote "%s" must produce zero group coverage.', $compositeNote),
            );
        }

        // Pure non-excluded info composite ("W1 | Dienstberatung") still counts in coverage!
        $normalComposite = new DayEntryRecord(
            dayOfWeek: 2,
            block1: new ShiftBlockRecord(8, 0, 16, 0),
            dayNote: 'W1 | Dienstberatung',
        );
        self::assertSame(
            [['start' => 480, 'end' => 960]],
            $this->splitter->splitDay($staff, $normalComposite)->intervalsForScope($group1),
        );
    }

    private function makeStaff(string $id, string $name, ?AreaId $areaId): StaffMemberRecord
    {
        return new StaffMemberRecord(
            id: StaffId::fromString($id),
            displayName: $name,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            isKeyHolder: true,
        );
    }
}
