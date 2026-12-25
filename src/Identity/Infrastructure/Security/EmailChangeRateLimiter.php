<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\UserId;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class EmailChangeRateLimiter
{
    public const int MAX_REQUESTS_PER_USER = 3;
    public const int WINDOW_SECONDS = 900;
    public const int RESEND_COOLDOWN_SECONDS = 60;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cachePool,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Checks and consumes user quota for self-service email change requests/resends.
     *
     * @return string|null clear German error message when rate-limited, or null when allowed
     */
    public function consumeQuota(UserId $userId, bool $enforceResendCooldown = false): ?string
    {
        $now = $this->clock->now()->getTimestamp();
        $cacheKey = 'email_change_user_'.hash('sha256', $userId->toString());
        $item = $this->cachePool->getItem($cacheKey);
        $timestamps = $item->isHit()
            ? $this->pruneExpired($this->extractTimestamps($item->get()), $now)
            : [];

        if ($enforceResendCooldown && $timestamps !== []) {
            $lastTimestamp = $timestamps[array_key_last($timestamps)];
            $secondsSinceLast = $now - $lastTimestamp;
            if ($secondsSinceLast < self::RESEND_COOLDOWN_SECONDS) {
                $waitSeconds = max(1, self::RESEND_COOLDOWN_SECONDS - $secondsSinceLast);

                return sprintf(
                    'Bitte warten Sie noch %d Sekunden, bevor Sie den Bestaetigungslink erneut anfordern.',
                    $waitSeconds,
                );
            }
        }

        if (count($timestamps) >= self::MAX_REQUESTS_PER_USER) {
            return 'Zu viele E-Mail-Aenderungsanfragen in kurzer Zeit. Bitte warten Sie 15 Minuten und versuchen Sie es erneut.';
        }

        $timestamps[] = $now;
        sort($timestamps);

        $item->set($timestamps);
        $item->expiresAfter(self::WINDOW_SECONDS);
        $this->cachePool->save($item);

        return null;
    }

    /**
     * @return list<int>
     */
    private function extractTimestamps(mixed $rawValue): array
    {
        if (!is_array($rawValue)) {
            return [];
        }

        $timestamps = [];
        foreach ($rawValue as $entry) {
            if (is_int($entry)) {
                $timestamps[] = $entry;
            }
        }

        sort($timestamps);

        return $timestamps;
    }

    /**
     * @param list<int> $timestamps
     *
     * @return list<int>
     */
    private function pruneExpired(array $timestamps, int $now): array
    {
        $windowStart = $now - self::WINDOW_SECONDS;

        return array_values(array_filter(
            $timestamps,
            static fn (int $timestamp): bool => $timestamp > $windowStart,
        ));
    }
}
