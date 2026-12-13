<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\Security\TotpService;
use App\SharedKernel\Domain\ClockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TotpServiceTest extends TestCase
{
    private const string RFC_SECRET_ASCII = '12345678901234567890';
    private const string RFC_SECRET_BASE32 = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testBase32EncodingMatchesRfc4648(): void
    {
        $service = new TotpService($this->fixedClock(1_700_000_000));

        self::assertSame(self::RFC_SECRET_BASE32, $service->base32Encode(self::RFC_SECRET_ASCII));
        self::assertSame(self::RFC_SECRET_ASCII, $service->base32Decode(self::RFC_SECRET_BASE32));
        self::assertSame(self::RFC_SECRET_ASCII, $service->base32Decode('gezd-gnbv gy3t qojq gezd gnbv gy3t qojq==='));
    }

    public function testGenerateSecretProducesValid160BitBase32Secret(): void
    {
        $service = new TotpService($this->fixedClock(1_700_000_000));

        $secretA = $service->generateSecret();
        $secretB = $service->generateSecret();

        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secretA);
        self::assertSame(20, strlen($service->base32Decode($secretA)));
        self::assertNotSame($secretA, $secretB);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function rfc6238VectorProvider(): iterable
    {
        yield 't=59' => [59, '287082'];
        yield 't=1111111109' => [1111111109, '081804'];
        yield 't=1111111111' => [1111111111, '050471'];
        yield 't=1234567890' => [1234567890, '005924'];
        yield 't=2000000000' => [2000000000, '279037'];
    }

    #[DataProvider('rfc6238VectorProvider')]
    public function testComputesOfficialRfc6238Sha1Vectors(int $timestamp, string $expectedCode): void
    {
        $service = new TotpService($this->fixedClock($timestamp));

        self::assertSame($expectedCode, $service->computeCode(self::RFC_SECRET_BASE32));
    }

    public function testVerifyCodeSupportsDriftToleranceAndRejectsInvalidAndReplayedCodes(): void
    {
        $baseTimestamp = 1_700_000_100; // slice 56666670
        $service = new TotpService($this->fixedClock($baseTimestamp));
        $currentSlice = intdiv($baseTimestamp, 30);

        $prevCode = $service->computeCodeForTimeSlice(self::RFC_SECRET_BASE32, $currentSlice - 1);
        $currCode = $service->computeCodeForTimeSlice(self::RFC_SECRET_BASE32, $currentSlice);
        $nextCode = $service->computeCodeForTimeSlice(self::RFC_SECRET_BASE32, $currentSlice + 1);
        $tooOldCode = $service->computeCodeForTimeSlice(self::RFC_SECRET_BASE32, $currentSlice - 2);
        $tooNewCode = $service->computeCodeForTimeSlice(self::RFC_SECRET_BASE32, $currentSlice + 2);

        self::assertSame($currentSlice - 1, $service->verifyCode(self::RFC_SECRET_BASE32, $prevCode));
        self::assertSame($currentSlice, $service->verifyCode(self::RFC_SECRET_BASE32, $currCode));
        self::assertSame($currentSlice + 1, $service->verifyCode(self::RFC_SECRET_BASE32, $nextCode));
        self::assertNull($service->verifyCode(self::RFC_SECRET_BASE32, $tooOldCode));
        self::assertNull($service->verifyCode(self::RFC_SECRET_BASE32, $tooNewCode));
        self::assertNull($service->verifyCode(self::RFC_SECRET_BASE32, 'abc123'));
        self::assertNull($service->verifyCode(self::RFC_SECRET_BASE32, '12345'));

        // Replay protection: reusing same or older time-slice must be rejected
        self::assertNull($service->verifyCode(self::RFC_SECRET_BASE32, $currCode, lastUsedTimeSlice: $currentSlice));
        self::assertNull($service->verifyCode(self::RFC_SECRET_BASE32, $prevCode, lastUsedTimeSlice: $currentSlice));
        self::assertSame($currentSlice + 1, $service->verifyCode(self::RFC_SECRET_BASE32, $nextCode, lastUsedTimeSlice: $currentSlice));
    }

    public function testBuildProvisioningUriFollowsStandardFormat(): void
    {
        $service = new TotpService($this->fixedClock(1_700_000_000));
        $uri = $service->buildProvisioningUri(self::RFC_SECRET_BASE32, 'admin@example.test', 'Dienstplan & Zeiterfassung');

        self::assertSame(
            'otpauth://totp/Dienstplan%20%26%20Zeiterfassung:admin%40example.test?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=Dienstplan%20%26%20Zeiterfassung&algorithm=SHA1&digits=6&period=30',
            $uri,
        );
    }

    private function fixedClock(int $unixTimestamp): ClockInterface
    {
        return new readonly class($unixTimestamp) implements ClockInterface {
            public function __construct(private int $unixTimestamp)
            {
            }

            public function today(): \DateTimeImmutable
            {
                return $this->now()->setTime(0, 0, 0);
            }

            public function now(): \DateTimeImmutable
            {
                return (new \DateTimeImmutable('@'.$this->unixTimestamp))->setTimezone(new \DateTimeZone('UTC'));
            }
        };
    }
}
