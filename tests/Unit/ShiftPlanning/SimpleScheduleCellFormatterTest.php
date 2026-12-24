<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning;

use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\ShiftPlanning\Domain\SimpleScheduleCell;
use App\ShiftPlanning\Domain\SimpleScheduleCellFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SimpleScheduleCellFormatterTest extends TestCase
{
    private SimpleScheduleCellFormatter $formatter;

    protected function setUp(): void
    {
        $customCatalog = ScheduleCodeCatalog::merge(facilityCodes: [
            new ScheduleCodeDefinition(
                id: 'custom-konz',
                code: 'KONZ',
                fullName: 'Konzeptionstag',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                isSensitive: false,
            ),
            new ScheduleCodeDefinition(
                id: 'custom-sond',
                code: 'SOND',
                fullName: 'Sonderurlaub',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::None,
                isSensitive: true,
            ),
            new ScheduleCodeDefinition(
                id: 'custom-hint',
                code: 'EXK',
                fullName: 'Exkursion',
                effect: ScheduleCodeEffect::HintOnly,
                isSensitive: false,
            ),
        ]);

        $this->formatter = SimpleScheduleCellFormatter::withScheduleCodeCatalog($customCatalog);
    }

    #[DataProvider('provideAbsenceNotesWithoutShifts')]
    public function testAllAbsenceNotesWithoutShiftsNeutralizeToAbwesend(string $note): void
    {
        $cell = $this->formatter->formatFromRecord(new DayEntryRecord(1, dayNote: $note));

        self::assertTrue($cell->isAbsent(), sprintf('Expected "%s" to neutralize to Abwesend.', $note));
        self::assertSame(SimpleScheduleCell::ABSENT_LABEL, $cell->label);
        self::assertSame([], $cell->shiftLines);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideAbsenceNotesWithoutShifts(): iterable
    {
        $notes = [
            'Urlaub',
            'U',
            'Krank',
            'K',
            'KO',
            'Karenztag',
            'KA',
            'Krank mit Attest',
            'KK',
            'Kindkrank',
            'AZV',
            'RT',
            'Regenerationstag',
            'BU',
            'Bildungsurlaub',
            'Fortbildung',
            'Fobi',
            'Frei',
            'Schule',
            'S',
            'BlockSchule',
            'Feiertag',
            'Homeoffice',
            'HO',
            'IT',
            'MPA',
            'DB',
            'Mehrzeit',
            'Ueberstunden',
            'UES',
            'Fehlt unentschuldigt',
            'KONZ',
            'SOND',
            'EXK',
            'Arzttermin privat',
            'Reha Aufenthalt',
            'Kur Massnahme',
        ];

        foreach ($notes as $note) {
            yield $note => [$note];
        }
    }

    public function testPlannedMultiBlockShiftsFormatCleanlyAndDropNotesAndActualBlocks(): void
    {
        $entry = new DayEntryRecord(
            dayOfWeek: 1,
            block1: new ShiftBlockRecord(7, 30, 12, 0),
            block2: new ShiftBlockRecord(13, 0, 16, 30),
            dayNote: 'MPA | U 0,5 | DB',
            manualBreakCorrectionMinutes: 15,
            actualBlock1: new ShiftBlockRecord(8, 15, 17, 45),
            additionalBlocks: [new ShiftBlockRecord(17, 0, 18, 0)],
        );

        $cell = $this->formatter->formatFromRecord($entry);

        self::assertTrue($cell->hasShifts());
        self::assertSame(['07:30 - 12:00', '13:00 - 16:30', '17:00 - 18:00'], $cell->shiftLines);
        self::assertSame('', $cell->label);
    }

    public function testWorkLikeCodesWithPlannedShiftsKeepOnlyShiftTimes(): void
    {
        foreach (['HO', 'Homeoffice', 'Fobi', 'Fortbildung', 'oP', 'U 0,5'] as $note) {
            $entry = new DayEntryRecord(
                dayOfWeek: 2,
                block1: new ShiftBlockRecord(8, 0, 15, 30),
                dayNote: $note,
            );

            $cell = $this->formatter->formatFromRecord($entry);
            self::assertTrue($cell->hasShifts(), sprintf('Expected shift times to remain visible for "%s".', $note));
            self::assertSame(['08:00 - 15:30'], $cell->shiftLines);
        }
    }

    #[DataProvider('provideFullOrSensitiveAbsencesOverridingStaleShifts')]
    public function testFullOrSensitiveAbsenceFailsClosedEvenWithStaleShiftBlocks(string $note): void
    {
        $entry = new DayEntryRecord(
            dayOfWeek: 3,
            block1: new ShiftBlockRecord(8, 0, 16, 0),
            dayNote: $note,
        );

        $cell = $this->formatter->formatFromRecord($entry);

        self::assertTrue($cell->isAbsent());
        self::assertSame('Abwesend', $cell->label);
        self::assertSame([], $cell->shiftLines);
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function provideFullOrSensitiveAbsencesOverridingStaleShifts(): iterable
    {
        yield 'Urlaub' => ['Urlaub'];
        yield 'Krank' => ['Krank'];
        yield 'KO' => ['KO'];
        yield 'KA' => ['KA'];
        yield 'KK' => ['KK'];
        yield 'AZV' => ['AZV'];
        yield 'RT' => ['RT'];
        yield 'Frei' => ['Frei'];
        yield 'Custom sensitive SOND' => ['SOND'];
        yield 'Free-text Reha' => ['Reha'];
        yield 'Free-text Mutterschutz' => ['Mutterschutz'];
    }

    public function testInactiveDayAlwaysReturnsAbwesend(): void
    {
        $entry = new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 16, 0));

        $cell = $this->formatter->formatFromRecord($entry, isInactiveDay: true);

        self::assertTrue($cell->isAbsent());
        self::assertSame('Abwesend', $cell->label);
        self::assertSame([], $cell->shiftLines);
    }

    public function testActiveAbsenceBadgeAlwaysReturnsAbwesend(): void
    {
        $entry = new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 12, 0));

        $cell = $this->formatter->formatFromRecord($entry, hasActiveAbsenceBadge: true);

        self::assertTrue($cell->isAbsent());
        self::assertSame('Abwesend', $cell->label);
    }

    public function testPureBreakOverrideWithoutBlocksReturnsEmpty(): void
    {
        foreach (['oP', 'ohne Pause', 'ohnePause'] as $note) {
            $cell = $this->formatter->formatFromRecord(new DayEntryRecord(1, dayNote: $note));
            self::assertTrue($cell->isEmpty(), sprintf('Expected "%s" without blocks to be empty.', $note));
            self::assertSame('-', $cell->label);
        }
    }

    public function testFlextimeDayWithoutBlocksOrNoteReturnsGleitzeit(): void
    {
        $cell = $this->formatter->formatFromRecord(
            new DayEntryRecord(1, isFlextimeDay: true, flextimeLabel: 'Gleitzeit Buero'),
        );

        self::assertTrue($cell->isFlextime());
        self::assertSame('Gleitzeit', $cell->label);
    }

    public function testEmptyDayReturnsDash(): void
    {
        $cell = $this->formatter->formatFromRecord(null);

        self::assertTrue($cell->isEmpty());
        self::assertSame('-', $cell->label);
    }
}
