<?php

declare(strict_types=1);

namespace App\Tests\Unit\Facility;

use App\Contracts\Facility\OrganizationTerminology;
use PHPUnit\Framework\TestCase;

final class OrganizationTerminologyTest extends TestCase
{
    public function testDefaultValuesAndFlags(): void
    {
        $terms = OrganizationTerminology::default();

        self::assertSame('Traeger', $terms->orgSingular);
        self::assertSame('Traeger', $terms->orgPlural);
        self::assertSame('Regionalbuero', $terms->regionSingular);
        self::assertSame('Regionalbueros', $terms->regionPlural);
        self::assertSame('Einrichtung', $terms->unitSingular);
        self::assertSame('Einrichtungen', $terms->unitPlural);
        self::assertTrue($terms->isDefault());
        self::assertTrue($terms->isOrgDefault());
        self::assertTrue($terms->isRegionDefault());
        self::assertTrue($terms->isUnitDefault());
        self::assertSame('Traeger / Regionalbuero / Einrichtung', $terms->summaryLabel());
        self::assertSame('1 Einrichtung', $terms->countLabel(1));
        self::assertSame('3 Einrichtungen', $terms->countLabel(3));
    }

    public function testPartialOverridesAndBlankNormalizationFallbackToDefaults(): void
    {
        $terms = OrganizationTerminology::fromNullableOverrides(
            orgSingular: '  Unternehmen  ',
            orgPlural: '   ',
            regionSingular: null,
            regionPlural: '',
            unitSingular: 'Heizwerk',
            unitPlural: 'Heizwerke',
        );

        self::assertSame('Unternehmen', $terms->orgSingular);
        self::assertSame('Traeger', $terms->orgPlural);
        self::assertSame('Regionalbuero', $terms->regionSingular);
        self::assertSame('Regionalbueros', $terms->regionPlural);
        self::assertSame('Heizwerk', $terms->unitSingular);
        self::assertSame('Heizwerke', $terms->unitPlural);
        self::assertFalse($terms->isDefault());
        self::assertFalse($terms->isOrgDefault());
        self::assertTrue($terms->isRegionDefault());
        self::assertFalse($terms->isUnitDefault());
        self::assertSame('1 Heizwerk', $terms->countLabel(1, OrganizationTerminology::LEVEL_UNIT));
        self::assertSame('4 Heizwerke', $terms->countLabel(4, OrganizationTerminology::LEVEL_UNIT));
        self::assertSame('1 Unternehmen', $terms->countLabel(1, OrganizationTerminology::LEVEL_ORG));
        self::assertSame('2 Regionalbueros', $terms->countLabel(2, OrganizationTerminology::LEVEL_REGION));
    }

    public function testWithOverridesUpdatesOnlyProvidedLevels(): void
    {
        $base = OrganizationTerminology::fromNullableOverrides(
            orgSingular: 'Unternehmen',
            orgPlural: 'Unternehmen',
            regionSingular: 'Bezirk',
            regionPlural: 'Bezirke',
            unitSingular: 'Heizwerk',
            unitPlural: 'Heizwerke',
        );

        $updated = $base->withOverrides(
            unitSingular: 'Standort',
            unitPlural: 'Standorte',
        );

        self::assertSame('Unternehmen', $updated->orgSingular);
        self::assertSame('Bezirk', $updated->regionSingular);
        self::assertSame('Standort', $updated->unitSingular);
        self::assertSame('Standorte', $updated->unitPlural);
    }

    public function testAcceptsExactMaxLengthAndRejectsOverflow(): void
    {
        $exact60 = str_repeat('A', OrganizationTerminology::MAX_TERM_LENGTH);
        self::assertSame($exact60, OrganizationTerminology::normalizeTerm($exact60, 'Test'));

        $this->expectException(\InvalidArgumentException::class);
        OrganizationTerminology::normalizeTerm(str_repeat('B', OrganizationTerminology::MAX_TERM_LENGTH + 1), 'Test');
    }

    public function testRejectsControlCharacters(): void
    {
        foreach (["Firma\nInjected", "Firma\rTest", "Firma\tTab", "Firma\0Null"] as $invalid) {
            try {
                OrganizationTerminology::normalizeTerm($invalid, 'Ebene 1');
                self::fail(sprintf('Expected InvalidArgumentException for control-char input "%s".', addslashes($invalid)));
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('Steuerzeichen', $exception->getMessage());
            }
        }
    }

    public function testRejectsAngleBrackets(): void
    {
        foreach (['<script>alert(1)</script>', 'Firma > Test', '<b>Unit'] as $invalid) {
            try {
                OrganizationTerminology::normalizeTerm($invalid, 'Ebene 3');
                self::fail(sprintf('Expected InvalidArgumentException for HTML-like input "%s".', $invalid));
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('Klammern', $exception->getMessage());
            }
        }
    }

    public function testRequireTermRejectsEmptyString(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        OrganizationTerminology::requireTerm('   ', 'Singular');
    }
}
