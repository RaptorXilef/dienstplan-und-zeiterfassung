<?php

declare(strict_types=1);

namespace App\Tests\Unit\Identity;

use App\Identity\Domain\Security\TotpAlgorithm;
use App\Identity\Domain\Security\TotpConfig;
use App\Identity\Domain\Security\TotpService;
use App\SharedKernel\Domain\ClockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TotpServiceTest extends TestCase
{
    private const string RFC_SHA1_SECRET_ASCII = '12345678901234567890';
    private const string RFC_SHA1_SECRET_BASE32 = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
    private const string RFC_SHA256_SECRET_ASCII = '12345678901234567890123456789012';
    private const string RFC_SHA512_SECRET_ASCII = '1234567890123456789012345678901234567890123456789012345678901234';

    public function testBase32EncodingMatchesRfc4648(): void
    {
        $service = new TotpService($this->fixedClock(1_700_000_000));

        self::assertSame(self::RFC_SHA1_SECRET_BASE32, $service->base32Encode(self::RFC_SHA1_SECRET_ASCII));
        self::assertSame(self::RFC_SHA1_SECRET_ASCII, $service->base32Decode(self::RFC_SHA1_SECRET_BASE32));
        self::assertSame(self::RFC_SHA1_SECRET_ASCII, $service->base32Decode('gezd-gnbv gy3t qojq gezd gnbv gy3t qojq==='));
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
     * Official RFC 6238 Appendix B vectors across SHA-1, SHA-256, and SHA-512 for 6 and 8 digits.
     *
     * @return iterable<string, array{TotpAlgorithm, int, string, int, string}>
     */
    public static function rfc6238AllAlgorithmVectorProvider(): iterable
    {
        // SHA-1 (20-byte ASCII secret) - 8 digits and 6 digits
        yield 'SHA-1 8-digit t=59' => [TotpAlgorithm::Sha1, 8, self::RFC_SHA1_SECRET_ASCII, 59, '94287082'];
        yield 'SHA-1 6-digit t=59' => [TotpAlgorithm::Sha1, 6, self::RFC_SHA1_SECRET_ASCII, 59, '287082'];
        yield 'SHA-1 8-digit t=1111111109' => [TotpAlgorithm::Sha1, 8, self::RFC_SHA1_SECRET_ASCII, 1111111109, '07081804'];
        yield 'SHA-1 6-digit t=1111111109' => [TotpAlgorithm::Sha1, 6, self::RFC_SHA1_SECRET_ASCII, 1111111109, '081804'];
        yield 'SHA-1 8-digit t=1111111111' => [TotpAlgorithm::Sha1, 8, self::RFC_SHA1_SECRET_ASCII, 1111111111, '14050471'];
        yield 'SHA-1 6-digit t=1111111111' => [TotpAlgorithm::Sha1, 6, self::RFC_SHA1_SECRET_ASCII, 1111111111, '050471'];
        yield 'SHA-1 8-digit t=1234567890' => [TotpAlgorithm::Sha1, 8, self::RFC_SHA1_SECRET_ASCII, 1234567890, '89005924'];
        yield 'SHA-1 6-digit t=1234567890' => [TotpAlgorithm::Sha1, 6, self::RFC_SHA1_SECRET_ASCII, 1234567890, '005924'];
        yield 'SHA-1 8-digit t=2000000000' => [TotpAlgorithm::Sha1, 8, self::RFC_SHA1_SECRET_ASCII, 2000000000, '69279037'];
        yield 'SHA-1 6-digit t=2000000000' => [TotpAlgorithm::Sha1, 6, self::RFC_SHA1_SECRET_ASCII, 2000000000, '279037'];
        yield 'SHA-1 8-digit t=20000000000' => [TotpAlgorithm::Sha1, 8, self::RFC_SHA1_SECRET_ASCII, 20000000000, '65353130'];
        yield 'SHA-1 6-digit t=20000000000' => [TotpAlgorithm::Sha1, 6, self::RFC_SHA1_SECRET_ASCII, 20000000000, '353130'];

        // SHA-256 (32-byte ASCII secret) - 8 digits and 6 digits
        yield 'SHA-256 8-digit t=59' => [TotpAlgorithm::Sha256, 8, self::RFC_SHA256_SECRET_ASCII, 59, '46119246'];
        yield 'SHA-256 6-digit t=59' => [TotpAlgorithm::Sha256, 6, self::RFC_SHA256_SECRET_ASCII, 59, '119246'];
        yield 'SHA-256 8-digit t=1111111109' => [TotpAlgorithm::Sha256, 8, self::RFC_SHA256_SECRET_ASCII, 1111111109, '68084774'];
        yield 'SHA-256 6-digit t=1111111109' => [TotpAlgorithm::Sha256, 6, self::RFC_SHA256_SECRET_ASCII, 1111111109, '084774'];
        yield 'SHA-256 8-digit t=1111111111' => [TotpAlgorithm::Sha256, 8, self::RFC_SHA256_SECRET_ASCII, 1111111111, '67062674'];
        yield 'SHA-256 6-digit t=1111111111' => [TotpAlgorithm::Sha256, 6, self::RFC_SHA256_SECRET_ASCII, 1111111111, '062674'];
        yield 'SHA-256 8-digit t=1234567890' => [TotpAlgorithm::Sha256, 8, self::RFC_SHA256_SECRET_ASCII, 1234567890, '91819424'];
        yield 'SHA-256 6-digit t=1234567890' => [TotpAlgorithm::Sha256, 6, self::RFC_SHA256_SECRET_ASCII, 1234567890, '819424'];
        yield 'SHA-256 8-digit t=2000000000' => [TotpAlgorithm::Sha256, 8, self::RFC_SHA256_SECRET_ASCII, 2000000000, '90698825'];
        yield 'SHA-256 6-digit t=2000000000' => [TotpAlgorithm::Sha256, 6, self::RFC_SHA256_SECRET_ASCII, 2000000000, '698825'];
        yield 'SHA-256 8-digit t=20000000000' => [TotpAlgorithm::Sha256, 8, self::RFC_SHA256_SECRET_ASCII, 20000000000, '77737706'];
        yield 'SHA-256 6-digit t=20000000000' => [TotpAlgorithm::Sha256, 6, self::RFC_SHA256_SECRET_ASCII, 20000000000, '737706'];

        // SHA-512 (64-byte ASCII secret) - 8 digits and 6 digits
        yield 'SHA-512 8-digit t=59' => [TotpAlgorithm::Sha512, 8, self::RFC_SHA512_SECRET_ASCII, 59, '90693936'];
        yield 'SHA-512 6-digit t=59' => [TotpAlgorithm::Sha512, 6, self::RFC_SHA512_SECRET_ASCII, 59, '693936'];
        yield 'SHA-512 8-digit t=1111111109' => [TotpAlgorithm::Sha512, 8, self::RFC_SHA512_SECRET_ASCII, 1111111109, '25091201'];
        yield 'SHA-512 6-digit t=1111111109' => [TotpAlgorithm::Sha512, 6, self::RFC_SHA512_SECRET_ASCII, 1111111109, '091201'];
        yield 'SHA-512 8-digit t=1111111111' => [TotpAlgorithm::Sha512, 8, self::RFC_SHA512_SECRET_ASCII, 1111111111, '99943326'];
        yield 'SHA-512 6-digit t=1111111111' => [TotpAlgorithm::Sha512, 6, self::RFC_SHA512_SECRET_ASCII, 1111111111, '943326'];
        yield 'SHA-512 8-digit t=1234567890' => [TotpAlgorithm::Sha512, 8, self::RFC_SHA512_SECRET_ASCII, 1234567890, '93441116'];
        yield 'SHA-512 6-digit t=1234567890' => [TotpAlgorithm::Sha512, 6, self::RFC_SHA512_SECRET_ASCII, 1234567890, '441116'];
        yield 'SHA-512 8-digit t=2000000000' => [TotpAlgorithm::Sha512, 8, self::RFC_SHA512_SECRET_ASCII, 2000000000, '38618901'];
        yield 'SHA-512 6-digit t=2000000000' => [TotpAlgorithm::Sha512, 6, self::RFC_SHA512_SECRET_ASCII, 2000000000, '618901'];
        yield 'SHA-512 8-digit t=20000000000' => [TotpAlgorithm::Sha512, 8, self::RFC_SHA512_SECRET_ASCII, 20000000000, '47863826'];
        yield 'SHA-512 6-digit t=20000000000' => [TotpAlgorithm::Sha512, 6, self::RFC_SHA512_SECRET_ASCII, 20000000000, '863826'];
    }

    #[DataProvider('rfc6238AllAlgorithmVectorProvider')]
    public function testComputesOfficialRfc6238VectorsAcrossAllAlgorithmsAndDigitLengths(
        TotpAlgorithm $algorithm,
        int $digits,
        string $asciiSecret,
        int $timestamp,
        string $expectedCode,
    ): void {
        $service = new TotpService($this->fixedClock($timestamp));
        $base32Secret = $service->base32Encode($asciiSecret);
        $config = new TotpConfig($algorithm, $digits, 30);

        self::assertSame($expectedCode, $service->computeCode($base32Secret, config: $config));
    }

    public function testVerifyCodeSupportsDriftToleranceAndRejectsInvalidAndReplayedCodes(): void
    {
        $baseTimestamp = 1_700_000_100; // slice 56666670
        $service = new TotpService($this->fixedClock($baseTimestamp));
        $currentSlice = intdiv($baseTimestamp, 30);

        $prevCode = $service->computeCodeForTimeSlice(self::RFC_SHA1_SECRET_BASE32, $currentSlice - 1);
        $currCode = $service->computeCodeForTimeSlice(self::RFC_SHA1_SECRET_BASE32, $currentSlice);
        $nextCode = $service->computeCodeForTimeSlice(self::RFC_SHA1_SECRET_BASE32, $currentSlice + 1);
        $tooOldCode = $service->computeCodeForTimeSlice(self::RFC_SHA1_SECRET_BASE32, $currentSlice - 2);
        $tooNewCode = $service->computeCodeForTimeSlice(self::RFC_SHA1_SECRET_BASE32, $currentSlice + 2);

        self::assertSame($currentSlice - 1, $service->verifyCode(self::RFC_SHA1_SECRET_BASE32, $prevCode));
        self::assertSame($currentSlice, $service->verifyCode(self::RFC_SHA1_SECRET_BASE32, $currCode));
        self::assertSame($currentSlice + 1, $service->verifyCode(self::RFC_SHA1_SECRET_BASE32, $nextCode));
        self::assertNull($service->verifyCode(self::RFC_SHA1_SECRET_BASE32, $tooOldCode));
        self::assertNull($service->verifyCode(self::RFC_SHA1_SECRET_BASE32, $tooNewCode));
        self::assertNull($service->verifyCode(self::RFC_SHA1_SECRET_BASE32, 'abc123'));
        self::assertNull($service->verifyCode(self::RFC_SHA1_SECRET_BASE32, '12345'));

        // Replay protection: reusing same or older time-slice must be rejected
        self::assertNull($service->verifyCode(self::RFC_SHA1_SECRET_BASE32, $currCode, lastUsedTimeSlice: $currentSlice));
        self::assertNull($service->verifyCode(self::RFC_SHA1_SECRET_BASE32, $prevCode, lastUsedTimeSlice: $currentSlice));
        self::assertSame($currentSlice + 1, $service->verifyCode(self::RFC_SHA1_SECRET_BASE32, $nextCode, lastUsedTimeSlice: $currentSlice));
    }

    public function testVerifyCodeEnforcesConfiguredEightDigitSha256AndPeriod(): void
    {
        $baseTimestamp = 1_700_000_120;
        $service = new TotpService($this->fixedClock($baseTimestamp));
        $config = new TotpConfig(TotpAlgorithm::Sha256, 8, 60);
        $expectedSlice = intdiv($baseTimestamp, 60);

        $eightDigitCode = $service->computeCode(self::RFC_SHA1_SECRET_BASE32, config: $config);
        self::assertSame(8, strlen($eightDigitCode));
        self::assertSame($expectedSlice, $service->verifyCode(self::RFC_SHA1_SECRET_BASE32, $eightDigitCode, config: $config));

        // 6-digit code must be rejected when 8 digits are configured
        $sixDigitSuffix = substr($eightDigitCode, -6);
        self::assertNull($service->verifyCode(self::RFC_SHA1_SECRET_BASE32, $sixDigitSuffix, config: $config));
    }

    public function testBuildProvisioningUriFollowsStandardFormatForAllConfigurations(): void
    {
        $service = new TotpService($this->fixedClock(1_700_000_000));

        $defaultUri = $service->buildProvisioningUri(self::RFC_SHA1_SECRET_BASE32, 'admin@example.test', 'Dienstplan & Zeiterfassung');
        self::assertSame(
            'otpauth://totp/Dienstplan%20%26%20Zeiterfassung:admin%40example.test?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=Dienstplan%20%26%20Zeiterfassung&algorithm=SHA1&digits=6&period=30',
            $defaultUri,
        );

        $sha256Uri = $service->buildProvisioningUri(
            self::RFC_SHA1_SECRET_BASE32,
            'admin@example.test',
            'Dienstplan & Zeiterfassung',
            new TotpConfig(TotpAlgorithm::Sha256, 8, 30),
        );
        self::assertSame(
            'otpauth://totp/Dienstplan%20%26%20Zeiterfassung:admin%40example.test?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=Dienstplan%20%26%20Zeiterfassung&algorithm=SHA256&digits=8&period=30',
            $sha256Uri,
        );

        $sha512Uri = $service->buildProvisioningUri(
            self::RFC_SHA1_SECRET_BASE32,
            'admin@example.test',
            'Dienstplan & Zeiterfassung',
            new TotpConfig(TotpAlgorithm::Sha512, 8, 60),
        );
        self::assertSame(
            'otpauth://totp/Dienstplan%20%26%20Zeiterfassung:admin%40example.test?secret=GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ&issuer=Dienstplan%20%26%20Zeiterfassung&algorithm=SHA512&digits=8&period=60',
            $sha512Uri,
        );
    }

    public function testTotpConfigRejectsUnsupportedDigitsAndPeriod(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new TotpConfig(TotpAlgorithm::Sha256, 7, 30);
    }

    public function testTotpConfigFromPrimitivesRejectsUnsupportedAlgorithm(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TotpConfig::fromPrimitives('md5', 6, 30);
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
