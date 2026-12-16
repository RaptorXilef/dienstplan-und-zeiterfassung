<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications;

use App\Notifications\Domain\Mail\FictionalEmailGuard;
use PHPUnit\Framework\TestCase;

final class FictionalEmailGuardTest extends TestCase
{
    private FictionalEmailGuard $guard;

    protected function setUp(): void
    {
        $this->guard = new FictionalEmailGuard();
    }

    public function testDetectsCarrierFictionalLoginDomainCaseInsensitively(): void
    {
        self::assertTrue($this->guard->isFictionalOrNonRoutable('1234@jus.de', 'jus', 'de'));
        self::assertTrue($this->guard->isFictionalOrNonRoutable('1234@JUS.DE', 'jus', null));
        self::assertTrue($this->guard->isFictionalOrNonRoutable('ma-42@traeger-nord.org', 'traeger-nord', 'org'));
    }

    public function testDetectsReservedNonRoutableAndInvalidDomains(): void
    {
        self::assertTrue($this->guard->isFictionalOrNonRoutable('user@kita.local'));
        self::assertTrue($this->guard->isFictionalOrNonRoutable('user@kita.invalid'));
        self::assertTrue($this->guard->isFictionalOrNonRoutable('user@kita.test'));
        self::assertTrue($this->guard->isFictionalOrNonRoutable('user@localhost'));
        self::assertTrue($this->guard->isFictionalOrNonRoutable('not-an-email'));
    }

    public function testAllowsRealRoutableAddresses(): void
    {
        self::assertFalse($this->guard->isFictionalOrNonRoutable('anna@example.org', 'jus', 'de'));
        self::assertFalse($this->guard->isFictionalOrNonRoutable('leitung@kita-sonnenschein.de', 'jus', 'de'));
    }
}
