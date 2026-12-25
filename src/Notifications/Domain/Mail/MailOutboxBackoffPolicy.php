<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

final readonly class MailOutboxBackoffPolicy
{
    public const int STALE_LOCK_TIMEOUT_SECONDS = 300;
    public const int DEFAULT_RETENTION_DAYS = 30;

    /**
     * Exponential retry delays in seconds keyed by completed attempt count (1-based).
     *
     * Attempt 1 failed -> +2 min
     * Attempt 2 failed -> +10 min
     * Attempt 3 failed -> +30 min
     * Attempt 4 failed -> +2 h
     */
    private const array BACKOFF_SECONDS_BY_ATTEMPT = [
        1 => 120,
        2 => 600,
        3 => 1800,
        4 => 7200,
    ];

    public function isPermanentError(string $errorMessage): bool
    {
        $normalized = trim($errorMessage);
        if ($normalized === '') {
            return false;
        }

        // Explicitly transient SMTP 4xx or HTTP 429 / 5xx are always retryable
        if (preg_match('/\b(421|429|450|451|452|500|502|503|504)\b/', $normalized) === 1) {
            return false;
        }

        // Permanent SMTP 55x rejects (invalid mailbox / policy rejection / relay denied)
        if (preg_match('/\b(550|551|553|554)\b/', $normalized) === 1) {
            return true;
        }

        // Permanent HTTP 4xx API configuration / validation errors (excluding 429 rate-limit)
        return preg_match('/\b(?:HTTP|status)\s+(400|401|403|404|422)\b/i', $normalized) === 1;
    }

    public function shouldRetry(int $completedAttempts, int $maxAttempts, string $errorMessage): bool
    {
        if ($completedAttempts >= max(1, $maxAttempts)) {
            return false;
        }

        return !$this->isPermanentError($errorMessage);
    }

    public function delaySecondsForAttempt(int $completedAttempts): int
    {
        $attempt = max(1, $completedAttempts);

        return self::BACKOFF_SECONDS_BY_ATTEMPT[$attempt] ?? 7200;
    }

    public function calculateNextAttemptAt(int $completedAttempts, \DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->modify(sprintf('+%d seconds', $this->delaySecondsForAttempt($completedAttempts)));
    }
}
