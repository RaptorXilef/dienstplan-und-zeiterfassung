<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel;

use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\AnnualSummaryPeriod;
use App\SharedKernel\Domain\FlextimeMode;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeOrigin;
use App\SharedKernel\Domain\StartPagePreference;
use PHPUnit\Framework\TestCase;

final class SharedKernelDomainHardeningTest extends TestCase
{
    public function testScheduleCodeDefinitionValidatesInputsNormalizesTokensAndFormatsSummaries(): void
    {
        $def = new ScheduleCodeDefinition(
            id: 'FO-1',
            code: 'Fobi 0.5',
            fullName: 'Fortbildung halbtags',
            effect: ScheduleCodeEffect::PartialPaidAbsence,
            counter: ScheduleCodeCounter::Urlaub,
            counterDelta: 0.5,
            absenceFraction: 0.5,
            isSensitive: true,
            textColorHex: '#1D4ED8',
            badgeBackgroundHex: '#DBEAFE',
            origin: ScheduleCodeOrigin::Carrier,
            sortOrder: 10,
            isActive: true,
            aliases: ['Fortbildung 0,50', 'Fobi 0.5', '  ', 'Fortbildung 0.5'],
            requestableOnAbsenceHub: true,
            showInAnnualSummary: true,
        );

        self::assertSame('fobi 0,50', $def->normalizedCode());
        self::assertSame(['Fortbildung 0,50'], $def->aliases);
        self::assertSame('Fortbildung 0,50', $def->aliasesCsv());
        self::assertSame(['fobi 0,50', 'fortbildung 0,50'], $def->allNormalizedTokens());
        self::assertSame('sc-fo-1', $def->cssSlug());
        self::assertTrue($def->hasCustomColors());
        self::assertSame('#1d4ed8', $def->textColorHex);
        self::assertSame('Urlaub -0,5 | 50 % Soll', $def->effectSummaryLabel());
        self::assertSame(0.5, $def->effectiveAbsenceFraction());
        self::assertSame(0.5, $def->effectiveCounterDelta());

        $view = $def->toViewArray();
        self::assertSame('sc-fo-1', $view['cssSlug']);
        self::assertSame('Urlaub -0,5 | 50 % Soll', $view['effectSummary']);

        // Fallback absence fraction & counter delta & non-rolling counter (+) & weird slug
        $fallbackDef = new ScheduleCodeDefinition(
            id: '!!!',
            code: 'Ärzte 0.25',
            fullName: 'Arztbesuch',
            effect: ScheduleCodeEffect::PartialPaidAbsence,
            counter: ScheduleCodeCounter::Krank,
            counterDelta: 0.0,
            absenceFraction: 0.0,
        );
        self::assertStringStartsWith('sc-', $fallbackDef->cssSlug());
        self::assertMatchesRegularExpression(ScheduleCodeDefinition::CSS_SLUG_PATTERN, $fallbackDef->cssSlug());
        self::assertSame(0.5, $fallbackDef->effectiveAbsenceFraction());
        self::assertSame(0.5, $fallbackDef->effectiveCounterDelta());
        self::assertSame('aerzte 0,25', $fallbackDef->normalizedCode());
        self::assertFalse($fallbackDef->hasCustomColors());

        $sickDef = new ScheduleCodeDefinition(
            id: 'sc-k1',
            code: 'K',
            fullName: 'Krank',
            effect: ScheduleCodeEffect::PaidNeutralDay,
            counter: ScheduleCodeCounter::Krank,
            counterDelta: 1.0,
        );
        self::assertSame('sc-k1', $sickDef->cssSlug());
        self::assertSame('K +1 | +/- 0', $sickDef->effectSummaryLabel());
        self::assertSame(1.0, $sickDef->effectiveAbsenceFraction());
        self::assertSame(1.0, $sickDef->effectiveCounterDelta());

        $noBreakDef = new ScheduleCodeDefinition('nb', 'oP', 'Ohne Pause', ScheduleCodeEffect::NoBreakOverride);
        self::assertSame('Ohne Pause', $noBreakDef->effectSummaryLabel());
        self::assertSame(0.0, $noBreakDef->effectiveAbsenceFraction());
        self::assertSame(0.0, $noBreakDef->effectiveCounterDelta());

        $targetRed = new ScheduleCodeDefinition('tr', 'Frei', 'Freier Tag', ScheduleCodeEffect::TargetReduction, ScheduleCodeCounter::Bildungsurlaub);
        self::assertSame('Soll-Reduktion', $targetRed->effectSummaryLabel());
        self::assertSame(1.0, $targetRed->effectiveCounterDelta());

        $hint = new ScheduleCodeDefinition('h1', 'Info', 'Hinweis', ScheduleCodeEffect::HintOnly);
        self::assertSame('Nur Hinweis', $hint->effectSummaryLabel());

        // Static helpers
        self::assertNull(ScheduleCodeDefinition::validateHexColor(null));
        self::assertNull(ScheduleCodeDefinition::validateHexColor('   '));
        self::assertSame('', ScheduleCodeDefinition::normalizeToken(null));
        self::assertSame('', ScheduleCodeDefinition::normalizeToken('   '));
        self::assertSame('urlaub 0,75', ScheduleCodeDefinition::normalizeToken('Urlaub 0.75'));
        self::assertSame([], ScheduleCodeDefinition::parseAliasesString(null));
        self::assertSame([], ScheduleCodeDefinition::parseAliasesString('  '));
        self::assertSame(['A', 'B', 'C'], ScheduleCodeDefinition::parseAliasesString("A, B; C\n "));

        // Invalid constructor inputs
        $invalidCases = [
            fn (): ScheduleCodeDefinition => new ScheduleCodeDefinition('', 'X', 'Name', ScheduleCodeEffect::HintOnly),
            fn (): ScheduleCodeDefinition => new ScheduleCodeDefinition('id', '', 'Name', ScheduleCodeEffect::HintOnly),
            fn (): ScheduleCodeDefinition => new ScheduleCodeDefinition('id', 'A|B', 'Name', ScheduleCodeEffect::HintOnly),
            fn (): ScheduleCodeDefinition => new ScheduleCodeDefinition('id', 'X', '', ScheduleCodeEffect::HintOnly),
            fn (): ScheduleCodeDefinition => new ScheduleCodeDefinition('id', 'X', 'Name', ScheduleCodeEffect::HintOnly, counterDelta: 1.5),
            fn (): ScheduleCodeDefinition => new ScheduleCodeDefinition('id', 'X', 'Name', ScheduleCodeEffect::HintOnly, absenceFraction: -0.1),
            fn (): ScheduleCodeDefinition => new ScheduleCodeDefinition('id', 'X', 'Name', ScheduleCodeEffect::HintOnly, aliases: [str_repeat('a', 65)]),
            fn (): ScheduleCodeDefinition => new ScheduleCodeDefinition('id', 'X', 'Name', ScheduleCodeEffect::HintOnly, aliases: ['bad|alias']),
            fn (): ScheduleCodeDefinition => new ScheduleCodeDefinition('id', 'X', 'Name', ScheduleCodeEffect::HintOnly, textColorHex: 'red'),
        ];

        foreach ($invalidCases as $case) {
            try {
                $case();
                self::fail('Expected InvalidArgumentException.');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testScheduleCodeCounterEffectStartPageAndFlextimeModeEnums(): void
    {
        foreach (ScheduleCodeCounter::cases() as $counter) {
            self::assertNotSame('', $counter->label());
            self::assertNotSame('', $counter->shortLabel());
            if ($counter->isSickCounter()) {
                self::assertTrue($counter->isAnnualCounter());
                self::assertFalse($counter->isRollingAccount());
            }
        }
        self::assertTrue(ScheduleCodeCounter::Urlaub->isRollingAccount());
        self::assertTrue(ScheduleCodeCounter::Bildungsurlaub->isAnnualCounter());
        self::assertFalse(ScheduleCodeCounter::Bildungsurlaub->isSickCounter());

        foreach (ScheduleCodeEffect::cases() as $effect) {
            self::assertNotSame('', $effect->label());
            self::assertNotSame('', $effect->shortLabel());
        }

        foreach (StartPagePreference::cases() as $pref) {
            self::assertNotSame('', $pref->label());
            self::assertNotSame('', $pref->description());
            self::assertSame($pref, StartPagePreference::fromNullableString($pref->value));
        }
        self::assertSame(StartPagePreference::RoleDefault, StartPagePreference::fromNullableString(null));
        self::assertSame(StartPagePreference::RoleDefault, StartPagePreference::fromNullableString('   '));
        self::assertSame(StartPagePreference::RoleDefault, StartPagePreference::fromNullableString('unknown_page'));

        foreach (FlextimeMode::cases() as $mode) {
            self::assertNotSame('', $mode->label());
            self::assertNotSame('', $mode->shortLabel());
            self::assertNotSame('', $mode->description());
        }
    }

    public function testAnnualSummaryPeriodCoversCalendarYearAndKitaJahrWithoutGapsOrOverlaps(): void
    {
        $calendarCutoff = AnnualCutoffDate::calendarYear();
        $cal2026 = $calendarCutoff->resolvePeriodByEndYear(2026);

        self::assertTrue($cal2026->isCalendarYear());
        self::assertSame('2026-01-01', $cal2026->startIso());
        self::assertSame('2026-12-31', $cal2026->endIso());
        self::assertSame(2026, $cal2026->startYear());
        self::assertSame([2026], $cal2026->involvedCalendarYears());
        self::assertTrue($cal2026->contains(new \DateTimeImmutable('2026-01-01')));
        self::assertTrue($cal2026->contains(new \DateTimeImmutable('2026-12-31')));
        self::assertFalse($cal2026->contains(new \DateTimeImmutable('2025-12-31')));
        self::assertCount(53, $cal2026->isoWeeks());
        self::assertSame(2025, $cal2026->previous()->endYear);
        self::assertSame(2027, $cal2026->next()->endYear);

        // Mid-year cutoff (Kita-Jahr 31.07.)
        $kitaCutoff = new AnnualCutoffDate(7, 31);
        $kita2026 = $kitaCutoff->resolvePeriodByEndYear(2026);
        $kita2027 = $kita2026->next();

        self::assertFalse($kita2026->isCalendarYear());
        self::assertSame('2025-08-01', $kita2026->startIso());
        self::assertSame('2026-07-31', $kita2026->endIso());
        self::assertSame([2025, 2026], $kita2026->involvedCalendarYears());

        $weeks2026 = $kita2026->isoWeeks();
        $weeks2027 = $kita2027->isoWeeks();
        self::assertNotEmpty($weeks2026);
        $lastOf2026 = $weeks2026[count($weeks2026) - 1];
        $firstOf2027 = $weeks2027[0];
        self::assertSame($lastOf2026->next()->year, $firstOf2027->year);
        self::assertSame($lastOf2026->next()->week, $firstOf2027->week);

        $this->expectException(\InvalidArgumentException::class);
        new AnnualSummaryPeriod(
            startDate: new \DateTimeImmutable('2026-08-01'),
            endDate: new \DateTimeImmutable('2026-07-31'),
            endYear: 2026,
            periodKey: 'invalid',
            displayLabel: 'Invalid',
            cutoffDate: $kitaCutoff,
        );
    }
}
