<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\SharedKernel\Domain\ClockInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class PasswordResetRateLimiter
{
    public const int MAX_REQUESTS_PER_IP = 5;
    public const int MAX_REQUESTS_PER_EMAIL = 3;
    public const int WINDOW_SECONDS = 900;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cachePool,
        private ClockInterface $clock,
    ) {
    }

    public function consumeIpQuota(string $clientIp): bool
    {
        $normalizedIp = trim($clientIp);
        if ($normalizedIp === '') {
            $normalizedIp = 'unknown';
        }

        $key = 'password_reset_ip_'.hash('sha256', $normalizedIp);

        return $this->consumeBucket($key, self::MAX_REQUESTS_PER_IP);
    }

    public function consumeEmailQuota(string $rawEmail): bool
    {
        $normalizedEmail = strtolower(trim($rawEmail));
        if ($normalizedEmail === '') {
            return false;
        }

        $key = 'password_reset_email_'.hash('sha256', $normalizedEmail);

        return $this->consumeBucket($key, self::MAX_REQUESTS_PER_EMAIL);
    }

    private function consumeBucket(string $cacheKey, int $maxRequests): bool
    {
        $now = $this->clock->now()->getTimestamp();
        $item = $this->cachePool->getItem($cacheKey);
        $timestamps = $item->isHit()
            ? $this->pruneExpired($this->extractTimestamps($item->get()), $now)
            : [];

        if (count($timestamps) >= $maxRequests) {
            return false;
        }

        $timestamps[] = $now;
        sort($timestamps);

        $item->set($timestamps);
        $item->expiresAfter(self::WINDOW_SECONDS);
        $this->cachePool->save($item);

        return true;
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
