<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications;

use App\Notifications\Domain\Mail\MailOutboxBackoffPolicy;
use App\Notifications\Domain\Mail\SecretSanitizer;
use App\SharedKernel\Domain\Security\CronTokenHeaderMatcher;
use PHPUnit\Framework\TestCase;

final class MailOutboxBackoffPolicyTest extends TestCase
{
    public function testExponentialBackoffScheduleAndMaxAttemptsCutoff(): void
    {
        $policy = new MailOutboxBackoffPolicy();
        $now = new \DateTimeImmutable('2026-12-26 10:00:00', new \DateTimeZone('UTC'));

        self::assertSame(120, $policy->delaySecondsForAttempt(1));
        self::assertSame('2026-12-26 10:02:00', $policy->calculateNextAttemptAt(1, $now)->format('Y-m-d H:i:s'));

        self::assertSame(600, $policy->delaySecondsForAttempt(2));
        self::assertSame('2026-12-26 10:10:00', $policy->calculateNextAttemptAt(2, $now)->format('Y-m-d H:i:s'));

        self::assertSame(1800, $policy->delaySecondsForAttempt(3));
        self::assertSame('2026-12-26 10:30:00', $policy->calculateNextAttemptAt(3, $now)->format('Y-m-d H:i:s'));

        self::assertSame(7200, $policy->delaySecondsForAttempt(4));
        self::assertSame('2026-12-26 12:00:00', $policy->calculateNextAttemptAt(4, $now)->format('Y-m-d H:i:s'));

        self::assertTrue($policy->shouldRetry(1, 5, 'SMTP 421 Service temporarily unavailable'));
        self::assertTrue($policy->shouldRetry(4, 5, 'Connection timed out'));
        self::assertFalse($policy->shouldRetry(5, 5, 'Connection timed out'));
    }

    public function testTemporaryVsPermanentErrorClassification(): void
    {
        $policy = new MailOutboxBackoffPolicy();

        // Transient errors -> retryable
        foreach ([
            'SMTP 421 Too many concurrent connections',
            'SMTP 450 Mailbox temporarily unavailable',
            'SMTP 451 Requested action aborted',
            'SMTP 452 Insufficient system storage',
            'HTTP 429 Too Many Requests',
            'HTTP 503 Service Unavailable',
            'Simulated SMTP connection refused',
            'Connection timed out after 30s',
        ] as $transientError) {
            self::assertFalse($policy->isPermanentError($transientError), 'Expected transient: '.$transientError);
            self::assertTrue($policy->shouldRetry(1, 5, $transientError));
        }

        // Permanent errors -> immediate fail
        foreach ([
            'SMTP 550 5.1.1 User unknown',
            'SMTP 553 Relay access denied',
            'SMTP 554 Message rejected by policy',
            'HTTP 401 Unauthorized API key',
            'HTTP 403 Forbidden sender domain',
            'status 400 Bad Request',
        ] as $permanentError) {
            self::assertTrue($policy->isPermanentError($permanentError), 'Expected permanent: '.$permanentError);
            self::assertFalse($policy->shouldRetry(1, 5, $permanentError));
        }
    }

    public function testSecretSanitizerScrubsPasswordsBearerCronTokensAndResetUrls(): void
    {
        $sanitizer = new SecretSanitizer();
        $rawError = 'SMTP failed with Bearer eyJhbGciOiJIUzI1NiJ9.abc X-Mail-Cron-Token: super-secret-cron-token-1234567890 url=https://example.org/reset-password/abcdef0123456789?token=leakme';

        $sanitized = $sanitizer->sanitizeErrorMessage($rawError, ['my-smtp-secret']);

        self::assertStringNotContainsString('eyJhbGciOiJIUzI1NiJ9', $sanitized);
        self::assertStringNotContainsString('super-secret-cron-token-1234567890', $sanitized);
        self::assertStringNotContainsString('abcdef0123456789', $sanitized);
        self::assertStringNotContainsString('leakme', $sanitized);
        self::assertStringContainsString('[REDACTED]', $sanitized);
    }

    public function testCronTokenHeaderMatcherEnforcesMinimumLengthAndTimingSafeHeaderOnlyMatch(): void
    {
        $matcher = new CronTokenHeaderMatcher();
        $validToken = str_repeat('a1b2', 10); // 40 chars

        self::assertFalse($matcher->isConfigured('short-token-31-chars-1234567890'));
        self::assertTrue($matcher->isConfigured($validToken));

        self::assertTrue($matcher->authorizeHeaders($validToken, null, $validToken));
        self::assertTrue($matcher->authorizeHeaders($validToken, 'Bearer '.$validToken, null));
        self::assertFalse($matcher->authorizeHeaders($validToken, 'Bearer wrong', null));
        self::assertFalse($matcher->authorizeHeaders($validToken, null, null));
        // Custom header takes precedence over Bearer
        self::assertFalse($matcher->authorizeHeaders($validToken, 'Bearer '.$validToken, 'wrong-custom-header'));
    }
}
