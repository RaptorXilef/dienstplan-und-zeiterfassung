<?php

declare(strict_types=1);

namespace App\Tests\Unit\WorkspaceStorage;

use App\WorkspaceStorage\Infrastructure\Export\EncryptedZipArchiveBuilder;
use PHPUnit\Framework\TestCase;

final class EncryptedZipArchiveBuilderTest extends TestCase
{
    public function testBuildsAes256EncryptedZipWithVerifiedManifestSha256Checksums(): void
    {
        $builder = new EncryptedZipArchiveBuilder();
        $password = 'Aes256StrongExportPass!';

        $zipBinary = $builder->build(
            jsonPayloadsByPath: [
                'facility.json' => ['name' => 'Kita Sonnenschein', 'umlaut' => 'AeOeUe'],
                'schedules/2026.json' => ['planning_year' => 2026, 'weeks' => []],
            ],
            manifestMetadata: [
                'export_mode' => 'full_facility',
                'facility_id' => '0193c8a1-0000-7000-8000-000000000001',
            ],
            password: $password,
        );

        self::assertNotSame('', $zipBinary);

        $tempFile = tempnam(sys_get_temp_dir(), 'dpz_test_zip_');
        self::assertNotFalse($tempFile);

        try {
            file_put_contents($tempFile, $zipBinary);

            // Opening with wrong password must fail to decrypt every entry
            $wrongZip = new \ZipArchive();
            self::assertTrue($wrongZip->open($tempFile) === true);
            $wrongZip->setPassword('WrongExportPassword2026!');
            self::assertFalse($wrongZip->getFromName('manifest.json'));
            self::assertFalse($wrongZip->getFromName('facility.json'));
            self::assertFalse($wrongZip->getFromName('schedules/2026.json'));

            // Every entry must report AES-256 encryption method
            $manifestStat = $wrongZip->statName('manifest.json');
            self::assertIsArray($manifestStat);
            self::assertSame(\ZipArchive::EM_AES_256, $manifestStat['encryption_method']);

            $facilityStat = $wrongZip->statName('facility.json');
            self::assertIsArray($facilityStat);
            self::assertSame(\ZipArchive::EM_AES_256, $facilityStat['encryption_method']);
            $wrongZip->close();

            // Opening with correct password yields valid UTF-8 JSON matching every SHA-256 checksum
            $goodZip = new \ZipArchive();
            self::assertTrue($goodZip->open($tempFile) === true);
            $goodZip->setPassword($password);

            $manifestRaw = $goodZip->getFromName('manifest.json');
            self::assertIsString($manifestRaw);
            /** @var array{schema_version: string, encryption: string, export_mode: string, files: array<string, array{sha256: string, bytes: int}>} $manifest */
            $manifest = json_decode($manifestRaw, true, 512, \JSON_THROW_ON_ERROR);

            self::assertSame('2.0', $manifest['schema_version']);
            self::assertSame('AES-256', $manifest['encryption']);
            self::assertSame('full_facility', $manifest['export_mode']);
            self::assertArrayHasKey('facility.json', $manifest['files']);
            self::assertArrayHasKey('schedules/2026.json', $manifest['files']);

            foreach ($manifest['files'] as $path => $fileMeta) {
                $content = $goodZip->getFromName($path);
                self::assertIsString($content, sprintf('Failed to decrypt %s', $path));
                self::assertSame($fileMeta['sha256'], hash('sha256', $content));
                self::assertSame($fileMeta['bytes'], strlen($content));
                $decoded = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
                self::assertIsArray($decoded);
            }

            $goodZip->close();
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }
    }

    public function testRejectsShortPassword(): void
    {
        $builder = new EncryptedZipArchiveBuilder();

        $this->expectException(\InvalidArgumentException::class);
        $builder->build(['facility.json' => ['ok' => true]], ['export_mode' => 'full_facility'], 'too-short');
    }

    public function testRejectsPathTraversalInArchiveEntry(): void
    {
        $builder = new EncryptedZipArchiveBuilder();

        $this->expectException(\InvalidArgumentException::class);
        $builder->build(['../evil.json' => ['ok' => true]], ['export_mode' => 'full_facility'], 'ValidLongPassword2026!');
    }
}
