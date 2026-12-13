<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\SystemOperations;

use App\Identity\Application\SystemOperations\DeployRateLimiterInterface;
use App\Identity\Application\SystemOperations\DeployRateLimitStatus;
use App\SharedKernel\Domain\ClockInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class CacheDeployRateLimiter implements DeployRateLimiterInterface
{
    public const int MAX_FAILED_ATTEMPTS = 5;
    public const int WINDOW_SECONDS = 900;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cachePool,
        private ClockInterface $clock,
    ) {
    }

    public function check(string $clientKey): DeployRateLimitStatus
    {
        $now = $this->clock->now()->getTimestamp();
        $cacheKey = $this->buildCacheKey($clientKey);
        $item = $this->cachePool->getItem($cacheKey);

        if (!$item->isHit()) {
            return new DeployRateLimitStatus(
                allowed: true,
                remainingAttempts: self::MAX_FAILED_ATTEMPTS,
                retryAfterSeconds: 0,
            );
        }

        $timestamps = $this->pruneExpiredTimestamps($this->extractTimestamps($item->get()), $now);

        return $this->evaluateStatus($timestamps, $now);
    }

    public function recordFailure(string $clientKey): DeployRateLimitStatus
    {
        $now = $this->clock->now()->getTimestamp();
        $cacheKey = $this->buildCacheKey($clientKey);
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

    public function reset(string $clientKey): void
    {
        $this->cachePool->deleteItem($this->buildCacheKey($clientKey));
    }

    private function buildCacheKey(string $clientKey): string
    {
        $normalized = trim($clientKey);
        if ($normalized === '') {
            $normalized = 'unknown';
        }

        return 'deploy_rate_limit_'.hash('sha256', $normalized);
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
    private function evaluateStatus(array $activeTimestamps, int $now): DeployRateLimitStatus
    {
        $count = count($activeTimestamps);
        if ($count >= self::MAX_FAILED_ATTEMPTS) {
            $oldestRelevantIndex = $count - self::MAX_FAILED_ATTEMPTS;
            $oldestTimestamp = $activeTimestamps[$oldestRelevantIndex];
            $retryAfter = max(1, ($oldestTimestamp + self::WINDOW_SECONDS) - $now);

            return new DeployRateLimitStatus(
                allowed: false,
                remainingAttempts: 0,
                retryAfterSeconds: $retryAfter,
            );
        }

        return new DeployRateLimitStatus(
            allowed: true,
            remainingAttempts: self::MAX_FAILED_ATTEMPTS - $count,
            retryAfterSeconds: 0,
        );
    }
}
