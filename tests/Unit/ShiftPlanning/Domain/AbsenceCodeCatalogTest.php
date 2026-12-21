<?php

declare(strict_types=1);

namespace App\Tests\Unit\ShiftPlanning\Domain;

use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\AnnualCounterType;
use App\ShiftPlanning\Domain\RollingAccountType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AbsenceCodeCatalogTest extends TestCase
{
    private AbsenceCodeCatalog $catalog;

    protected function setUp(): void
    {
        $this->catalog = new AbsenceCodeCatalog();
    }

    #[DataProvider('provideNoteClassifications')]
    public function testClassifyNormalizesCaseWhitespaceAndFractions(?string $note, ?AbsenceCategory $expected): void
    {
        self::assertSame($expected, $this->catalog->classify($note));
    }

    /**
     * @return iterable<string, array{?string, ?AbsenceCategory}>
     */
    public static function provideNoteClassifications(): iterable
    {
        yield 'null note' => [null, null];
        yield 'blank note' => ['   ', null];
        yield 'full vacation uppercase' => ['URLAUB', AbsenceCategory::FullPaid];
        yield 'short vacation lowercase' => ['u', AbsenceCategory::FullPaid];
        yield 'krank kind variant' => ['Krank Kind', AbsenceCategory::FullPaid];
        yield 'karenztag full text' => ['Krank ohne Attest', AbsenceCategory::FullPaid];
        yield 'team fobi' => ['T-Fobi', AbsenceCategory::FullPaid];
        yield 'partial quarter vacation' => ['U 0,25', AbsenceCategory::PartialQuarter];
        yield 'partial quarter dot' => ['azv 0.25', AbsenceCategory::PartialQuarter];
        yield 'partial half single digit' => ['U 0,5', AbsenceCategory::PartialHalf];
        yield 'partial half two digits' => ['U 0,50', AbsenceCategory::PartialHalf];
        yield 'partial half extra spaces and dot' => ['  RT   0.5 ', AbsenceCategory::PartialHalf];
        yield 'partial three quarters' => ['Regenerationstag 0,75', AbsenceCategory::PartialThreeQuarters];
        yield 'non-working day schule' => ['Schule', AbsenceCategory::NonWorkingDayTargetReduction];
        yield 'non-working day s' => ['S', AbsenceCategory::NonWorkingDayTargetReduction];
        yield 'non-working day frei' => ['Frei', AbsenceCategory::NonWorkingDayTargetReduction];
        yield 'unpaid mehrzeit' => ['Mehrzeit', AbsenceCategory::UnpaidNoTargetReduction];
        yield 'unpaid ueberstunden ascii' => ['Ueberstunden', AbsenceCategory::UnpaidNoTargetReduction];
        yield 'unpaid ueberstunden umlaut' => ['Überstunden', AbsenceCategory::UnpaidNoTargetReduction];
        yield 'unpaid ues umlaut' => ['ÜS', AbsenceCategory::UnpaidNoTargetReduction];
        yield 'unpaid ues ascii' => ['UeS', AbsenceCategory::UnpaidNoTargetReduction];
        yield 'unpaid unexcused' => ['Fehlt unentschuldigt', AbsenceCategory::UnpaidNoTargetReduction];
        yield 'no break override ohnePause' => ['ohnePause', AbsenceCategory::NoBreakOverride];
        yield 'no break override ohne Pause' => ['ohne Pause', AbsenceCategory::NoBreakOverride];
        yield 'no break override oP' => ['oP', AbsenceCategory::NoBreakOverride];
        yield 'known info code DB' => ['DB', AbsenceCategory::InfoOnly];
        yield 'known info code with umlaut' => ['Elterngespräch', AbsenceCategory::InfoOnly];
        yield 'known info code ascii' => ['Schluessel', AbsenceCategory::InfoOnly];
        yield 'arbitrary free text note' => ['Sommerfest Vorbereitung', AbsenceCategory::InfoOnly];
    }

    #[DataProvider('provideLabelExpansions')]
    public function testExpandLabelForTimeTracking(?string $input, string $expected): void
    {
        self::assertSame($expected, $this->catalog->expandLabel($input));
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function provideLabelExpansions(): iterable
    {
        yield 'null' => [null, ''];
        yield 'blank' => ['  ', ''];
        yield 'BU' => ['BU', 'Bildungsurlaub'];
        yield 'bu lowercase' => ['bu', 'Bildungsurlaub'];
        yield 'DB' => ['DB', 'Dienstberatung'];
        yield 'Fobi' => ['Fobi', 'Fortbildung'];
        yield 'HO' => ['HO', 'Homeoffice'];
        yield 'KA' => ['KA', 'Krank mit Attest'];
        yield 'KK' => ['KK', 'Kindkrank'];
        yield 'KO' => ['KO', 'Karenztag'];
        yield 'MPA' => ['MPA', 'Mittelbare paed. Arbeit'];
        yield 'RT' => ['RT', 'Regenerationstag'];
        yield 'RT 0,25' => ['RT 0,25', 'Regenerationstag 0,25'];
        yield 'RT 0,5' => ['RT 0,5', 'Regenerationstag 0,5'];
        yield 'RT 0,50' => ['RT 0,50', 'Regenerationstag 0,5'];
        yield 'RT 0,75' => ['RT 0,75', 'Regenerationstag 0,75'];
        yield 'S' => ['S', 'Schule'];
        yield 'Team Fobi' => ['Team Fobi', 'Team-Fortbildung'];
        yield 'T-Fobi' => ['T-Fobi', 'Team-Fortbildung'];
        yield 'U' => ['U', 'Urlaub'];
        yield 'U 0,25' => ['U 0,25', 'Urlaub 0,25'];
        yield 'U 0,5' => ['U 0,5', 'Urlaub 0,5'];
        yield 'U 0,50' => ['U 0,50', 'Urlaub 0,5'];
        yield 'U 0,75' => ['U 0,75', 'Urlaub 0,75'];
        yield 'unmapped label stays trimmed' => ['  Urlaub  ', 'Urlaub'];
    }

    public function testFacilityFreeDayDetection(): void
    {
        self::assertTrue($this->catalog->isFacilityFreeDay('Frei'));
        self::assertTrue($this->catalog->isFacilityFreeDay('  FEIERTAG '));
        self::assertFalse($this->catalog->isFacilityFreeDay('Schliesstag Info'));
        self::assertFalse($this->catalog->isFacilityFreeDay(null));
    }

    public function testRollingAccountAndAnnualCounterLookups(): void
    {
        self::assertSame(RollingAccountType::Vacation, $this->catalog->rollingAccountType('U 0,50'));
        self::assertSame(RollingAccountType::Azv, $this->catalog->rollingAccountType('AZV'));
        self::assertSame(RollingAccountType::Regeneration, $this->catalog->rollingAccountType('RT 0,25'));
        self::assertNull($this->catalog->rollingAccountType('Krank'));

        self::assertSame(AnnualCounterType::Bildungsurlaub, $this->catalog->annualCounterType('BU'));
        self::assertSame(AnnualCounterType::Krank, $this->catalog->annualCounterType('K'));
        self::assertSame(AnnualCounterType::Kindkrank, $this->catalog->annualCounterType('Krank Kind'));
        self::assertSame(AnnualCounterType::KrankMitAttest, $this->catalog->annualCounterType('KA'));
        self::assertSame(AnnualCounterType::Karenztag, $this->catalog->annualCounterType('Krank ohne Attest'));
        self::assertNull($this->catalog->annualCounterType('Urlaub'));
    }

    public function testSplitTokensTrimsAndDiscardsEmptySegments(): void
    {
        self::assertSame([], $this->catalog->splitTokens(null));
        self::assertSame([], $this->catalog->splitTokens('   '));
        self::assertSame([], $this->catalog->splitTokens(' |  | '));
        self::assertSame(['W1', 'Urlaub'], $this->catalog->splitTokens('W1 | Urlaub'));
        self::assertSame(['MPA', 'DB', 'Jour-Fixe'], $this->catalog->splitTokens(' MPA |  DB  | Jour-Fixe | '));
    }

    public function testCompositeMultiTokenClassificationCountersSensitivityAndExpansion(): void
    {
        // "W1 | Urlaub" -> FullPaid, break exempt, Vacation account, not sensitive
        self::assertSame(AbsenceCategory::FullPaid, $this->catalog->classify('W1 | Urlaub'));
        self::assertTrue($this->catalog->isBreakExempt('W1 | Urlaub'));
        self::assertFalse($this->catalog->reducesWeeklyWorkDays('W1 | Urlaub'));
        self::assertSame(RollingAccountType::Vacation, $this->catalog->rollingAccountType('W1 | Urlaub'));
        self::assertFalse($this->catalog->isSickLeaveNote('W1 | Urlaub'));
        self::assertFalse($this->catalog->isSensitiveForColleagues('W1 | Urlaub'));
        self::assertSame('W1 | Urlaub', $this->catalog->expandForTimesheet('W1 | Urlaub'));
        self::assertSame('W1 | Urlaub', $this->catalog->expandForTimesheet('W1 | U'));

        // "Springer Mitte | Krank" -> FullPaid, Krank counter, sick + sensitive for colleagues
        self::assertSame(AbsenceCategory::FullPaid, $this->catalog->classify('Springer Mitte | Krank'));
        self::assertSame(AnnualCounterType::Krank, $this->catalog->annualCounterType('Springer Mitte | Krank'));
        self::assertTrue($this->catalog->isSickLeaveNote('Springer Mitte | Krank'));
        self::assertTrue($this->catalog->isSensitiveAbsenceNote('Springer Mitte | Krank'));
        self::assertTrue($this->catalog->isSensitiveForColleagues('Springer Mitte | Krank'));
        self::assertTrue($this->catalog->isBreakExempt('Springer Mitte | Krank'));

        // "MPA | DB | Jour-Fixe" -> InfoOnly, not break exempt, expands each token individually
        self::assertSame(AbsenceCategory::InfoOnly, $this->catalog->classify('MPA | DB | Jour-Fixe'));
        self::assertFalse($this->catalog->isBreakExempt('MPA | DB | Jour-Fixe'));
        self::assertSame(
            'Mittelbare paed. Arbeit | Dienstberatung | Jour-Fixe',
            $this->catalog->expandForTimesheet('MPA | DB | Jour-Fixe'),
        );

        // "ohnePause | Dienstberatung" -> break exempt, not full absence
        self::assertSame(AbsenceCategory::NoBreakOverride, $this->catalog->classify('ohnePause | Dienstberatung'));
        self::assertTrue($this->catalog->isBreakExempt('ohnePause | Dienstberatung'));

        // "W1 | Urlaub 0,5" -> PartialHalf + Vacation account
        self::assertSame(AbsenceCategory::PartialHalf, $this->catalog->classify('W1 | Urlaub 0,5'));
        self::assertSame(RollingAccountType::Vacation, $this->catalog->rollingAccountType('W1 | Urlaub 0,5'));
        self::assertFalse($this->catalog->isBreakExempt('W1 | Urlaub 0,5'));

        // "W1 | Urlaub 0,5 | ohnePause" -> PartialHalf AND break exempt!
        self::assertSame(AbsenceCategory::PartialHalf, $this->catalog->classify('W1 | Urlaub 0,5 | ohnePause'));
        self::assertTrue($this->catalog->isBreakExempt('W1 | Urlaub 0,5 | ohnePause'));

        // Target reduction: "W1 | Schule" reduces workdays, but "Schule | Urlaub" is overridden by FullPaid
        self::assertTrue($this->catalog->reducesWeeklyWorkDays('W1 | Schule'));
        self::assertSame(AbsenceCategory::FullPaid, $this->catalog->classify('Schule | Urlaub'));
        self::assertFalse($this->catalog->reducesWeeklyWorkDays('Schule | Urlaub'));
    }

    public function testTrueFullDayAbsenceAndWorkLikeHelpersDistinguishAbsencesFromWorkCodes(): void
    {
        // Work-like codes MUST allow tracked punches to take precedence
        self::assertFalse($this->catalog->isTrueFullDayAbsence('HO'));
        self::assertFalse($this->catalog->isTrueFullDayAbsence('Homeoffice'));
        self::assertFalse($this->catalog->isTrueFullDayAbsence('Fobi'));
        self::assertFalse($this->catalog->isTrueFullDayAbsence('Fortbildung'));
        self::assertFalse($this->catalog->isTrueFullDayAbsence('Team-Fortbildung'));
        self::assertFalse($this->catalog->isTrueFullDayAbsence('BS'));
        self::assertFalse($this->catalog->isTrueFullDayAbsence('IT | HO'));
        self::assertFalse($this->catalog->isTrueFullDayAbsence('MPA | Fobi'));
        self::assertFalse($this->catalog->isTrueFullDayAbsence('U 0,5'));

        // Genuine full-day absences block tracked override
        self::assertTrue($this->catalog->isTrueFullDayAbsence('U'));
        self::assertTrue($this->catalog->isTrueFullDayAbsence('Urlaub'));
        self::assertTrue($this->catalog->isTrueFullDayAbsence('K'));
        self::assertTrue($this->catalog->isTrueFullDayAbsence('KK'));
        self::assertTrue($this->catalog->isTrueFullDayAbsence('KA'));
        self::assertTrue($this->catalog->isTrueFullDayAbsence('KO'));
        self::assertTrue($this->catalog->isTrueFullDayAbsence('AZV'));
        self::assertTrue($this->catalog->isTrueFullDayAbsence('RT'));
        self::assertTrue($this->catalog->isTrueFullDayAbsence('BU'));
        self::assertTrue($this->catalog->isTrueFullDayAbsence('Feiertag'));
        self::assertTrue($this->catalog->isTrueFullDayAbsence('U | HO'));

        // Work-like info notes (IT, MPA)
        self::assertTrue($this->catalog->isWorkLikeInfoNote('IT'));
        self::assertTrue($this->catalog->isWorkLikeInfoNote('MPA'));
        self::assertTrue($this->catalog->isWorkLikeInfoNote('IT | Vorbereitung'));
        self::assertFalse($this->catalog->isWorkLikeInfoNote('DB'));

        // Leave / holiday tint helper
        self::assertTrue($this->catalog->isLeaveOrHolidayNote('U'));
        self::assertTrue($this->catalog->isLeaveOrHolidayNote('AZV'));
        self::assertTrue($this->catalog->isLeaveOrHolidayNote('RT'));
        self::assertTrue($this->catalog->isLeaveOrHolidayNote('BU'));
        self::assertTrue($this->catalog->isLeaveOrHolidayNote('Feiertag'));
        self::assertFalse($this->catalog->isLeaveOrHolidayNote('K'));
        self::assertFalse($this->catalog->isLeaveOrHolidayNote('HO'));
    }
}
