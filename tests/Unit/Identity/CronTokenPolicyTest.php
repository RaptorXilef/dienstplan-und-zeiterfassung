<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\SystemOperations\CronTokenPolicy;
use PHPUnit\Framework\TestCase;

final class CronTokenPolicyTest extends TestCase
{
    private const string VALID_TOKEN = 'cron-secret-token-0123456789abcdef0123456789abcdef';

    public function testRejectsEmptyOrShortConfiguredTokenFailClosed(): void
    {
        $policy = new CronTokenPolicy();

        self::assertFalse($policy->isConfigured(''));
        self::assertFalse($policy->isConfigured('   '));
        self::assertFalse($policy->isConfigured(str_repeat('a', 31)));
        self::assertTrue($policy->isConfigured(str_repeat('a', 32)));

        // Fail closed even if submitted token equals short configured token
        $shortToken = str_repeat('x', 24);
        self::assertFalse($policy->matches($shortToken, $shortToken));
        self::assertFalse($policy->authorizeHeaders($shortToken, 'Bearer '.$shortToken, null));
    }

    public function testAuthorizesBearerAndXCronTokenHeadersAndRejectsInvalid(): void
    {
        $policy = new CronTokenPolicy();

        self::assertTrue($policy->authorizeHeaders(self::VALID_TOKEN, 'Bearer '.self::VALID_TOKEN, null));
        self::assertTrue($policy->authorizeHeaders(self::VALID_TOKEN, 'bearer   '.self::VALID_TOKEN.'  ', null));
        self::assertTrue($policy->authorizeHeaders(self::VALID_TOKEN, null, self::VALID_TOKEN));
        self::assertTrue($policy->authorizeHeaders(self::VALID_TOKEN, 'Bearer wrong', self::VALID_TOKEN));

        self::assertFalse($policy->authorizeHeaders(self::VALID_TOKEN, null, null));
        self::assertFalse($policy->authorizeHeaders(self::VALID_TOKEN, '', ''));
        self::assertFalse($policy->authorizeHeaders(self::VALID_TOKEN, 'Basic '.base64_encode('user:pass'), null));
        self::assertFalse($policy->authorizeHeaders(self::VALID_TOKEN, 'Bearer wrong-token-value', null));
        self::assertFalse($policy->authorizeHeaders(self::VALID_TOKEN, null, 'wrong-cron-header'));
    }
}
