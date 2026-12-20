<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Export;

use App\SharedKernel\Domain\Security\ExportPasswordPolicy;

/**
 * Builds strictly AES-256 password-protected ZIP archives containing readable UTF-8 JSON payloads
 * plus a manifest.json with SHA-256 checksums and byte sizes for every included file.
 *
 * Security invariants:
 * - Never writes an unencrypted ZIP file or entry under any circumstances.
 * - Rejects passwords shorter than ExportPasswordPolicy::MIN_LENGTH.
 * - Rejects unsafe entry paths (path traversal / absolute paths).
 * - Reliably removes temporary files even on error.
 */
final readonly class EncryptedZipArchiveBuilder
{
    public const string SCHEMA_VERSION = '2.0';

    /**
     * @param array<string, mixed> $jsonPayloadsByPath Relative archive paths (e.g. 'facility.json', 'schedules/2026.json') => JSON-serializable payload
     * @param array<string, mixed> $manifestMetadata   Metadata merged into manifest.json (export_mode, facility_id, etc.)
     */
    public function build(
        array $jsonPayloadsByPath,
        array $manifestMetadata,
        string $password,
    ): string {
        $validatedPassword = ExportPasswordPolicy::validatePassword($password);

        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('Die PHP-Erweiterung ext-zip ist nicht verfuegbar.');
        }

        if ($jsonPayloadsByPath === []) {
            throw new \InvalidArgumentException('Export-Archiv muss mindestens eine Datendatei enthalten.');
        }

        ksort($jsonPayloadsByPath);

        /** @var array<string, string> $encodedFiles */
        $encodedFiles = [];
        /** @var array<string, array{sha256: string, bytes: int}> $fileChecksums */
        $fileChecksums = [];

        foreach ($jsonPayloadsByPath as $entryPath => $payload) {
            $normalizedPath = $this->validateEntryPath($entryPath);
            if ($normalizedPath === 'manifest.json') {
                throw new \InvalidArgumentException('manifest.json wird automatisch erzeugt und darf nicht ueberschrieben werden.');
            }

            $json = $this->encodeJson($payload);
            $encodedFiles[$normalizedPath] = $json;
            $fileChecksums[$normalizedPath] = [
                'sha256' => hash('sha256', $json),
                'bytes' => strlen($json),
            ];
        }

        $manifestPayload = array_merge($manifestMetadata, [
            'schema_version' => self::SCHEMA_VERSION,
            'encryption' => 'AES-256',
            'files' => $fileChecksums,
        ]);
        $manifestJson = $this->encodeJson($manifestPayload);

        $tempPath = tempnam(sys_get_temp_dir(), 'dpz_exp_');
        if ($tempPath === false) {
            throw new \RuntimeException('Temporaere Datei fuer den verschluesselten Datenexport konnte nicht erstellt werden.');
        }

        try {
            $zip = new \ZipArchive();
            $opened = $zip->open($tempPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
            if ($opened !== true) {
                throw new \RuntimeException(sprintf('ZIP-Archiv konnte nicht erstellt werden (Fehlercode %d).', (int) $opened));
            }

            try {
                $this->addEncryptedEntry($zip, 'manifest.json', $manifestJson, $validatedPassword);
                foreach ($encodedFiles as $entryPath => $json) {
                    $this->addEncryptedEntry($zip, $entryPath, $json, $validatedPassword);
                }

                if (!$zip->close()) {
                    throw new \RuntimeException('Verschluesseltes ZIP-Archiv konnte nicht finalisiert werden.');
                }
            } catch (\Throwable $exception) {
                $zip->unchangeAll();
                $zip->close();
                throw $exception;
            }

            $binary = file_get_contents($tempPath);
            if ($binary === false || $binary === '') {
                throw new \RuntimeException('Verschluesseltes ZIP-Archiv konnte nicht gelesen werden.');
            }

            return $binary;
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private function addEncryptedEntry(\ZipArchive $zip, string $entryPath, string $contents, string $password): void
    {
        if (!$zip->addFromString($entryPath, $contents)) {
            throw new \RuntimeException(sprintf('Datei "%s" konnte nicht zum ZIP-Archiv hinzugefuegt werden.', $entryPath));
        }

        if (!$zip->setEncryptionName($entryPath, \ZipArchive::EM_AES_256, $password)) {
            throw new \RuntimeException(sprintf('AES-256-Verschluesselung fuer "%s" konnte nicht aktiviert werden.', $entryPath));
        }
    }

    private function validateEntryPath(string $path): string
    {
        $normalized = str_replace('\\', '/', trim($path));
        if (
            $normalized === ''
            || str_starts_with($normalized, '/')
            || str_contains($normalized, '..')
            || str_contains($normalized, "\0")
            || preg_match('/^[a-zA-Z0-9._\/-]+$/', $normalized) !== 1
        ) {
            throw new \InvalidArgumentException(sprintf('Ungueltiger Archivpfad "%s".', $path));
        }

        return $normalized;
    }

    private function encodeJson(mixed $payload): string
    {
        $json = json_encode($payload, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);

        return $json."\n";
    }
}
