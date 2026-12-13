<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\Security\RecoveryCodeGenerator;
use PHPUnit\Framework\TestCase;

final class RecoveryCodeGeneratorTest extends TestCase
{
    public function testGeneratesEightUniqueUnambiguousFormattedCodes(): void
    {
        $generator = new RecoveryCodeGenerator();
        $codes = $generator->generateSet();

        self::assertCount(8, $codes);
        self::assertSame(8, count(array_unique($codes)));

        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/^[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}-[ABCDEFGHJKMNPQRSTUVWXYZ23456789]{4}$/', $code);
        }
    }

    public function testNormalizesInputAndConsumesSingleUseHashes(): void
    {
        $generator = new RecoveryCodeGenerator();
        $codes = $generator->generateSet(4);
        $hashes = $generator->hashCodes($codes);

        self::assertCount(4, $hashes);

        $first = $codes[0];
        $formattedVariant = '  '.strtolower(str_replace('-', ' ', $first)).'  ';

        $remaining = $generator->verifyAndConsume($formattedVariant, $hashes);
        self::assertNotNull($remaining);
        self::assertCount(3, $remaining);

        // Reusing consumed code fails
        self::assertNull($generator->verifyAndConsume($first, $remaining));

        // Wrong code fails
        self::assertNull($generator->verifyAndConsume('ZZZZ-ZZZZ-ZZZZ', $remaining));
    }
}
