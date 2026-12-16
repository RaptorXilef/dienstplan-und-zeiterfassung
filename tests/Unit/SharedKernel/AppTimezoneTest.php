<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel;

use App\SharedKernel\Domain\Time\AppTimezone;
use App\SharedKernel\Infrastructure\SystemClock;
use PHPUnit\Framework\TestCase;

final class AppTimezoneTest extends TestCase
{
    public function testResolveAcceptsValidTimezoneIdentifiers(): void
    {
        self::assertSame('Europe/Berlin', AppTimezone::resolve('Europe/Berlin')->getName());
        self::assertSame('Europe/Vienna', AppTimezone::resolve('  Europe/Vienna  ')->getName());
        self::assertSame('UTC', AppTimezone::resolveName('UTC'));
    }

    public function testResolveFallsBackToEuropeBerlinOnInvalidOrEmptyValues(): void
    {
        self::assertSame('Europe/Berlin', AppTimezone::resolve(null)->getName());
        self::assertSame('Europe/Berlin', AppTimezone::resolve('')->getName());
        self::assertSame('Europe/Berlin', AppTimezone::resolve('   ')->getName());
        self::assertSame('Europe/Berlin', AppTimezone::resolve('Mars/Olympus_Mons')->getName());
        self::assertSame('Europe/Berlin', AppTimezone::resolveName('Not/A_Timezone'));
    }

    public function testSystemClockAlwaysUsesConfiguredTimezoneEvenWhenPhpDefaultIsUtc(): void
    {
        $previousTimezone = date_default_timezone_get();
        date_default_timezone_set('UTC');

        try {
            $clock = new SystemClock('Europe/Berlin');

            self::assertSame('Europe/Berlin', $clock->now()->getTimezone()->getName());
            self::assertSame('Europe/Berlin', $clock->today()->getTimezone()->getName());
            self::assertSame('00:00:00', $clock->today()->format('H:i:s'));
        } finally {
            date_default_timezone_set($previousTimezone);
        }
    }
}
