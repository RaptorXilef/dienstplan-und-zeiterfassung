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
}
