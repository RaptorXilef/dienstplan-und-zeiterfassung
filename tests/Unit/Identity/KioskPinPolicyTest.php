<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\Kiosk\KioskPinPolicy;
use PHPUnit\Framework\TestCase;

final class KioskPinPolicyTest extends TestCase
{
    public function testAcceptsFourToTwelveDigitPins(): void
    {
        $policy = new KioskPinPolicy();

        $policy->validate('1234');
        $policy->validate('0000');
        $policy->validate('123456789012');

        self::assertTrue($policy->isValid('1234'));
        self::assertTrue($policy->isValid('098765432109'));
    }

    public function testRejectsEmptyShortLongAndNonNumericPins(): void
    {
        $policy = new KioskPinPolicy();

        self::assertFalse($policy->isValid(''));
        self::assertFalse($policy->isValid('123'));
        self::assertFalse($policy->isValid('1234567890123'));
        self::assertFalse($policy->isValid('12a4'));
        self::assertFalse($policy->isValid('12-4'));
        self::assertFalse($policy->isValid(' 1234 '));

        $this->expectException(\InvalidArgumentException::class);
        $policy->validate('123');
    }
}
