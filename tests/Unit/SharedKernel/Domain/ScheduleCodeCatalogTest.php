<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel\Domain;

use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeOrigin;
use App\SharedKernel\Domain\ScheduleCodeStylesheetBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ScheduleCodeCatalogTest extends TestCase
{
    public function testSystemDefaultsIncludeAllStandardKitaAndAbsenceCodes(): void
    {
        $catalog = ScheduleCodeCatalog::systemDefaults();

        foreach (['U', 'U0,5', 'K', 'KK', 'AZV', 'RT', 'BU', 'Fortbildung', 'DB', 'MPA', 'ohnePause'] as $code) {
            $matched = $catalog->matchToken($code);
            self::assertNotNull($matched, sprintf('Expected built-in system default for "%s".', $code));
            self::assertSame(ScheduleCodeOrigin::SystemDefault, $matched->origin);
        }

        // Verify aliases work case-insensitively and with fraction normalization
        self::assertSame('U', $catalog->matchToken('urlaub')?->code);
        self::assertSame('U0,5', $catalog->matchToken('U 0.5')?->code);
        self::assertSame('U0,5', $catalog->matchToken('Urlaub 0,50')?->code);
        self::assertSame('DB', $catalog->matchToken('Dienstberatung')?->code);
        self::assertSame('ohnePause', $catalog->matchToken('oP')?->code);
        self::assertTrue($catalog->matchToken('K')?->isSensitive);
        self::assertTrue($catalog->matchToken('KK')?->isSensitive);
        self::assertFalse($catalog->matchToken('U')?->isSensitive);
    }

    public function testCarrierAndFacilityMergePrecedenceAndCollisionHandling(): void
    {
        $carrierFobi = new ScheduleCodeDefinition(
            id: '019b1000-0000-7000-8000-000000000101',
            code: 'FOBI',
            fullName: 'Fortbildung extern',
            effect: ScheduleCodeEffect::PaidNeutralDay,
            counter: ScheduleCodeCounter::None,
            counterDelta: 0.0,
            absenceFraction: 1.0,
            isSensitive: false,
            textColorHex: '#1D4ED8',
            badgeBackgroundHex: '#DBEAFE',
            origin: ScheduleCodeOrigin::Carrier,
        );

        $facilityTeam = new ScheduleCodeDefinition(
            id: '019b1000-0000-7000-8000-000000000102',
            code: 'TEAM',
            fullName: 'Team-Nachmittag',
            effect: ScheduleCodeEffect::HintOnly,
            counter: ScheduleCodeCounter::None,
            counterDelta: 0.0,
            absenceFraction: 0.0,
            isSensitive: false,
            textColorHex: '#7c2d12',
            badgeBackgroundHex: '#ffedd5',
            origin: ScheduleCodeOrigin::Facility,
        );

        $catalog = ScheduleCodeCatalog::merge(
            carrierCodes: [$carrierFobi],
            facilityCodes: [$facilityTeam],
            throwOnCarrierFacilityCollision: true,
        );

        // Carrier code overrides built-in alias "Fobi" cleanly
        $resolvedFobi = $catalog->matchToken('fobi');
        self::assertNotNull($resolvedFobi);
        self::assertSame(ScheduleCodeOrigin::Carrier, $resolvedFobi->origin);
        self::assertSame('Fortbildung extern', $resolvedFobi->fullName);
        self::assertSame('#1d4ed8', $resolvedFobi->textColorHex);
        self::assertSame('#dbeafe', $resolvedFobi->badgeBackgroundHex);

        // Facility code merges cleanly alongside carrier & system defaults
        $resolvedTeam = $catalog->matchToken('TEAM');
        self::assertNotNull($resolvedTeam);
        self::assertSame(ScheduleCodeOrigin::Facility, $resolvedTeam->origin);
        self::assertSame('Team-Nachmittag', $resolvedTeam->fullName);

        // Colliding facility code throws clear German message when strict validation is requested
        $collidingFacilityFobi = new ScheduleCodeDefinition(
            id: '019b1000-0000-7000-8000-000000000103',
            code: 'fobi',
            fullName: 'Versuch Ueberschreibung',
            effect: ScheduleCodeEffect::HintOnly,
            origin: ScheduleCodeOrigin::Facility,
        );

        try {
            ScheduleCodeCatalog::merge(
                carrierCodes: [$carrierFobi],
                facilityCodes: [$collidingFacilityFobi],
                throwOnCarrierFacilityCollision: true,
            );
            self::fail('Expected collision exception when facility code collides with carrier code.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Dieses Kuerzel ist bereits durch den Traeger vorgegeben.', $exception->getMessage());
        }

        // Defensive read-time merge: Carrier ALWAYS wins over a colliding facility code
        $defensiveCatalog = ScheduleCodeCatalog::merge(
            carrierCodes: [$carrierFobi],
            facilityCodes: [$collidingFacilityFobi],
            throwOnCarrierFacilityCollision: false,
        );
        $resolved = $defensiveCatalog->matchToken('FOBI');
        self::assertNotNull($resolved);
        self::assertSame('Fortbildung extern', $resolved->fullName);
        self::assertSame(ScheduleCodeOrigin::Carrier, $resolved->origin);
    }

    #[DataProvider('provideInvalidHexColors')]
    public function testHexColorValidationRejectsInvalidOrMaliciousCssStrings(string $maliciousColor): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ScheduleCodeDefinition(
            id: '019b1000-0000-7000-8000-000000000199',
            code: 'TEST',
            fullName: 'Test Code',
            effect: ScheduleCodeEffect::HintOnly,
            textColorHex: $maliciousColor,
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideInvalidHexColors(): iterable
    {
        yield 'css injection semicolon' => ['red; background:url(https://evil.test/x)'];
        yield 'css closing brace breakout' => ['#112233} body{display:none'];
        yield 'short 3-digit hex' => ['#fff'];
        yield 'missing hash' => ['1d4ed8'];
        yield 'non-hex characters' => ['#12345g'];
        yield 'named color' => ['blue'];
    }

    public function testPipeCharacterIsRejectedInCodeAndAliases(): void
    {
        try {
            new ScheduleCodeDefinition(
                id: 'pipe-code-test',
                code: 'A|B',
                fullName: 'Ungueltig',
                effect: ScheduleCodeEffect::HintOnly,
            );
            self::fail('Expected pipe character in code to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('Pipe', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        new ScheduleCodeDefinition(
            id: 'pipe-alias-test',
            code: 'OK',
            fullName: 'Alias mit Pipe',
            effect: ScheduleCodeEffect::HintOnly,
            aliases: ['Alias|Bad'],
        );
    }

    public function testMultiTokenPipeResolutionAndCssSlugStylesheetGeneration(): void
    {
        $custom = new ScheduleCodeDefinition(
            id: '019b1000-0000-7000-8000-000000000222',
            code: 'TEAM',
            fullName: 'Team-Nachmittag',
            effect: ScheduleCodeEffect::HintOnly,
            textColorHex: '#7c2d12',
            badgeBackgroundHex: '#ffedd5',
            origin: ScheduleCodeOrigin::Facility,
        );

        $catalog = ScheduleCodeCatalog::merge(facilityCodes: [$custom]);

        $mpaDb = $catalog->resolveTokensInNote('MPA | DB');
        self::assertCount(2, $mpaDb);
        self::assertSame('MPA', $mpaDb[0]->code);
        self::assertSame('DB', $mpaDb[1]->code);

        $w1HalfLeave = $catalog->resolveTokensInNote('W1 | U0,5 | TEAM');
        self::assertCount(2, $w1HalfLeave);
        self::assertSame('U0,5', $w1HalfLeave[0]->code);
        self::assertSame('TEAM', $w1HalfLeave[1]->code);

        $slug = $custom->cssSlug();
        self::assertMatchesRegularExpression('/^[a-z0-9_-]+$/', $slug);
        self::assertStringStartsWith('sc-', $slug);

        $builder = new ScheduleCodeStylesheetBuilder();
        $css = $builder->buildCss($catalog);
        self::assertStringContainsString('@layer components {', $css);
        self::assertStringContainsString('.schedule-code-badge--'.$slug, $css);
        self::assertStringContainsString('--code-fg: #7c2d12;', $css);
        self::assertStringContainsString('--code-bg: #ffedd5;', $css);
        self::assertStringNotContainsString('color: #7c2d12;', $css);
    }

    public function testEffectExplanationTextDescribesLeaveAndHoursImpactInPlainGerman(): void
    {
        $catalog = ScheduleCodeCatalog::systemDefaults();

        $urlaub = $catalog->matchToken('U');
        self::assertNotNull($urlaub);
        self::assertStringContainsString('Urlaubskonto: -1 Tag', $urlaub->effectExplanationText());
        self::assertStringContainsString('Stundenkonto: +/- 0 h', $urlaub->effectExplanationText());

        $halfUrlaub = $catalog->matchToken('U0,5');
        self::assertNotNull($halfUrlaub);
        self::assertStringContainsString('Urlaubskonto: -0,5 Tag', $halfUrlaub->effectExplanationText());
        self::assertStringContainsString('50 %', $halfUrlaub->effectExplanationText());

        $krank = $catalog->matchToken('K');
        self::assertNotNull($krank);
        self::assertStringContainsString('Jahreszaehler K: +1 Tag', $krank->effectExplanationText());

        $azv = $catalog->matchToken('AZV');
        self::assertNotNull($azv);
        self::assertStringContainsString('AZV-Konto: -1 Tag', $azv->effectExplanationText());

        $rt = $catalog->matchToken('RT');
        self::assertNotNull($rt);
        self::assertStringContainsString('Regenerationstage: -1 Tag', $rt->effectExplanationText());

        $hint = $catalog->matchToken('MPA');
        self::assertNotNull($hint);
        self::assertStringContainsString('Kein Kontoabzug', $hint->effectExplanationText());
        self::assertStringContainsString('keine Auswirkung', $hint->effectExplanationText());

        $noBreak = $catalog->matchToken('ohnePause');
        self::assertNotNull($noBreak);
        self::assertStringContainsString('kein automatischer Pausenabzug', $noBreak->effectExplanationText());
    }
}
