<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure;

use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\Time\AppTimezone;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class SystemClock implements ClockInterface
{
    private \DateTimeZone $timezone;

    public function __construct(
        #[Autowire('%env(default:app.default_timezone:APP_TIMEZONE)%')]
        ?string $timezone = AppTimezone::DEFAULT_TIMEZONE,
    ) {
        $this->timezone = AppTimezone::resolve($timezone);
    }

    public function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('today', $this->timezone);
    }

    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', $this->timezone);
    }
}
