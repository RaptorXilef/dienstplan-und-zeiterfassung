<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Kiosk\KioskPinRateLimiterInterface;
use App\Identity\Application\Kiosk\KioskPinRateLimitStatus;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class CacheKioskPinRateLimiter implements KioskPinRateLimiterInterface
{
    public const int MAX_FAILED_ATTEMPTS = 5;
    public const int WINDOW_SECONDS = 900;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cachePool,
        private ClockInterface $clock,
    ) {
    }

    public function check(FacilityId $facilityId, UserId $userId, string $clientIp): KioskPinRateLimitStatus
    {
        $now = $this->clock->now()->getTimestamp();
        $item = $this->cachePool->getItem($this->buildCacheKey($facilityId, $userId, $clientIp));

        if (!$item->isHit()) {
            return new KioskPinRateLimitStatus(
                allowed: true,
                remainingAttempts: self::MAX_FAILED_ATTEMPTS,
                retryAfterSeconds: 0,
            );
        }

        $timestamps = $this->pruneExpiredTimestamps($this->extractTimestamps($item->get()), $now);

        return $this->evaluateStatus($timestamps, $now);
    }

    public function recordFailure(FacilityId $facilityId, UserId $userId, string $clientIp): KioskPinRateLimitStatus
    {
        $now = $this->clock->now()->getTimestamp();
        $cacheKey = $this->buildCacheKey($facilityId, $userId, $clientIp);
        $item = $this->cachePool->getItem($cacheKey);

        $timestamps = $item->isHit()
            ? $this->pruneExpiredTimestamps($this->extractTimestamps($item->get()), $now)
            : [];

        $timestamps[] = $now;
        sort($timestamps);

        $item->set($timestamps);
        $item->expiresAfter(self::WINDOW_SECONDS);
        $this->cachePool->save($item);

        return $this->evaluateStatus($timestamps, $now);
    }

    public function reset(FacilityId $facilityId, UserId $userId, string $clientIp): void
    {
        $this->cachePool->deleteItem($this->buildCacheKey($facilityId, $userId, $clientIp));
    }

    private function buildCacheKey(FacilityId $facilityId, UserId $userId, string $clientIp): string
    {
        $normalizedIp = trim($clientIp);
        if ($normalizedIp === '') {
            $normalizedIp = 'unknown';
        }

        $payload = sprintf('%s|%s|%s', $facilityId->toString(), $userId->toString(), $normalizedIp);

        return 'kiosk_pin_rate_limit_'.hash('sha256', $payload);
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
    private function pruneExpiredTimestamps(array $timestamps, int $now): array
    {
        $windowStart = $now - self::WINDOW_SECONDS;

        return array_values(array_filter(
            $timestamps,
            static fn (int $timestamp): bool => $timestamp > $windowStart,
        ));
    }

    /**
     * @param list<int> $activeTimestamps
     */
    private function evaluateStatus(array $activeTimestamps, int $now): KioskPinRateLimitStatus
    {
        $count = count($activeTimestamps);
        if ($count >= self::MAX_FAILED_ATTEMPTS) {
            $oldestRelevantIndex = $count - self::MAX_FAILED_ATTEMPTS;
            $oldestTimestamp = $activeTimestamps[$oldestRelevantIndex];
            $retryAfter = max(1, ($oldestTimestamp + self::WINDOW_SECONDS) - $now);

            return new KioskPinRateLimitStatus(
                allowed: false,
                remainingAttempts: 0,
                retryAfterSeconds: $retryAfter,
            );
        }

        return new KioskPinRateLimitStatus(
            allowed: true,
            remainingAttempts: self::MAX_FAILED_ATTEMPTS - $count,
            retryAfterSeconds: 0,
        );
    }
}
