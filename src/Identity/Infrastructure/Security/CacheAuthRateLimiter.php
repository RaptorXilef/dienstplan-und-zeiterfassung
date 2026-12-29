<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Security\AuthRateLimiterInterface;
use App\Identity\Application\Security\AuthRateLimitStatus;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\UserId;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class CacheAuthRateLimiter implements AuthRateLimiterInterface
{
    public const int MAX_LOGIN_ATTEMPTS_PER_ACCOUNT = 5;
    public const int MAX_LOGIN_ATTEMPTS_PER_IP = 20;
    public const int MAX_MFA_ATTEMPTS = 5;
    public const int WINDOW_SECONDS = 900;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cachePool,
        private ClockInterface $clock,
    ) {
    }

    public function checkLogin(string $rawEmail, string $clientIp): AuthRateLimitStatus
    {
        $now = $this->clock->now()->getTimestamp();
        $normalizedEmail = self::normalizeEmail($rawEmail);
        $normalizedIp = self::normalizeIp($clientIp);

        $ipStatus = $this->checkBucket(
            $this->buildLoginIpKey($normalizedIp),
            self::MAX_LOGIN_ATTEMPTS_PER_IP,
            $now,
        );

        if ($normalizedEmail === '') {
            return $ipStatus;
        }

        $pairStatus = $this->checkBucket(
            $this->buildLoginPairKey($normalizedEmail, $normalizedIp),
            self::MAX_LOGIN_ATTEMPTS_PER_ACCOUNT,
            $now,
        );

        return self::combineStatuses($pairStatus, $ipStatus);
    }

    public function recordLoginFailure(string $rawEmail, string $clientIp): AuthRateLimitStatus
    {
        $now = $this->clock->now()->getTimestamp();
        $normalizedEmail = self::normalizeEmail($rawEmail);
        $normalizedIp = self::normalizeIp($clientIp);

        $ipStatus = $this->recordBucketFailure(
            $this->buildLoginIpKey($normalizedIp),
            self::MAX_LOGIN_ATTEMPTS_PER_IP,
            $now,
        );

        if ($normalizedEmail === '') {
            return $ipStatus;
        }

        $pairStatus = $this->recordBucketFailure(
            $this->buildLoginPairKey($normalizedEmail, $normalizedIp),
            self::MAX_LOGIN_ATTEMPTS_PER_ACCOUNT,
            $now,
        );

        return self::combineStatuses($pairStatus, $ipStatus);
    }

    public function resetLogin(string $rawEmail, string $clientIp): void
    {
        $normalizedEmail = self::normalizeEmail($rawEmail);
        if ($normalizedEmail === '') {
            return;
        }

        $normalizedIp = self::normalizeIp($clientIp);
        $this->cachePool->deleteItem($this->buildLoginPairKey($normalizedEmail, $normalizedIp));
    }

    public function checkMfa(UserId $userId, string $clientIp): AuthRateLimitStatus
    {
        $now = $this->clock->now()->getTimestamp();

        return $this->checkBucket(
            $this->buildMfaKey($userId, self::normalizeIp($clientIp)),
            self::MAX_MFA_ATTEMPTS,
            $now,
        );
    }

    public function recordMfaFailure(UserId $userId, string $clientIp): AuthRateLimitStatus
    {
        $now = $this->clock->now()->getTimestamp();

        return $this->recordBucketFailure(
            $this->buildMfaKey($userId, self::normalizeIp($clientIp)),
            self::MAX_MFA_ATTEMPTS,
            $now,
        );
    }

    public function resetMfa(UserId $userId, string $clientIp): void
    {
        $this->cachePool->deleteItem($this->buildMfaKey($userId, self::normalizeIp($clientIp)));
    }

    public function checkIpAction(string $bucket, string $clientIp, int $maxAttempts): AuthRateLimitStatus
    {
        $now = $this->clock->now()->getTimestamp();

        return $this->checkBucket(
            $this->buildIpActionKey($bucket, self::normalizeIp($clientIp)),
            max(1, $maxAttempts),
            $now,
        );
    }

    public function recordIpActionFailure(string $bucket, string $clientIp, int $maxAttempts): AuthRateLimitStatus
    {
        $now = $this->clock->now()->getTimestamp();

        return $this->recordBucketFailure(
            $this->buildIpActionKey($bucket, self::normalizeIp($clientIp)),
            max(1, $maxAttempts),
            $now,
        );
    }

    public function resetIpAction(string $bucket, string $clientIp): void
    {
        $this->cachePool->deleteItem($this->buildIpActionKey($bucket, self::normalizeIp($clientIp)));
    }

    private function checkBucket(string $cacheKey, int $maxAttempts, int $now): AuthRateLimitStatus
    {
        $item = $this->cachePool->getItem($cacheKey);
        if (!$item->isHit()) {
            return new AuthRateLimitStatus(
                allowed: true,
                remainingAttempts: $maxAttempts,
                retryAfterSeconds: 0,
            );
        }

        $timestamps = $this->pruneExpiredTimestamps($this->extractTimestamps($item->get()), $now);

        return $this->evaluateStatus($timestamps, $maxAttempts, $now);
    }

    private function recordBucketFailure(string $cacheKey, int $maxAttempts, int $now): AuthRateLimitStatus
    {
        $item = $this->cachePool->getItem($cacheKey);
        $timestamps = $item->isHit()
            ? $this->pruneExpiredTimestamps($this->extractTimestamps($item->get()), $now)
            : [];

        $timestamps[] = $now;
        sort($timestamps);

        $item->set($timestamps);
        $item->expiresAfter(self::WINDOW_SECONDS);
        $this->cachePool->save($item);

        return $this->evaluateStatus($timestamps, $maxAttempts, $now);
    }

    private function buildLoginPairKey(string $normalizedEmail, string $normalizedIp): string
    {
        return 'auth_login_pair_'.hash('sha256', $normalizedEmail.'|'.$normalizedIp);
    }

    private function buildLoginIpKey(string $normalizedIp): string
    {
        return 'auth_login_ip_'.hash('sha256', $normalizedIp);
    }

    private function buildMfaKey(UserId $userId, string $normalizedIp): string
    {
        return 'auth_mfa_'.hash('sha256', $userId->toString().'|'.$normalizedIp);
    }

    private function buildIpActionKey(string $bucket, string $normalizedIp): string
    {
        return 'auth_ip_action_'.hash('sha256', strtolower(trim($bucket)).'|'.$normalizedIp);
    }

    private static function normalizeEmail(string $rawEmail): string
    {
        return strtolower(trim($rawEmail));
    }

    private static function normalizeIp(string $clientIp): string
    {
        $trimmed = trim($clientIp);

        return $trimmed !== '' ? $trimmed : 'unknown';
    }

    private static function combineStatuses(AuthRateLimitStatus $first, AuthRateLimitStatus $second): AuthRateLimitStatus
    {
        if (!$first->allowed || !$second->allowed) {
            return new AuthRateLimitStatus(
                allowed: false,
                remainingAttempts: 0,
                retryAfterSeconds: max($first->retryAfterSeconds, $second->retryAfterSeconds),
            );
        }

        return new AuthRateLimitStatus(
            allowed: true,
            remainingAttempts: min($first->remainingAttempts, $second->remainingAttempts),
            retryAfterSeconds: 0,
        );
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
    private function evaluateStatus(array $activeTimestamps, int $maxAttempts, int $now): AuthRateLimitStatus
    {
        $count = count($activeTimestamps);
        if ($count >= $maxAttempts) {
            $oldestRelevantIndex = $count - $maxAttempts;
            $oldestTimestamp = $activeTimestamps[$oldestRelevantIndex];
            $retryAfter = max(1, ($oldestTimestamp + self::WINDOW_SECONDS) - $now);

            return new AuthRateLimitStatus(
                allowed: false,
                remainingAttempts: 0,
                retryAfterSeconds: $retryAfter,
            );
        }

        return new AuthRateLimitStatus(
            allowed: true,
            remainingAttempts: $maxAttempts - $count,
            retryAfterSeconds: 0,
        );
    }
}
