<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Storage;

use App\SharedKernel\Infrastructure\Image\SignatureImageProcessor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Append-only filesystem store for GD-normalized EES signature PNGs.
 *
 * Security invariants:
 * - Privacy-safe random filenames (`sig-<hex32>.png`) never leak staff/facility UUIDs.
 * - Strict path-traversal validation on every lookup.
 * - Never deletes prior revision signature images so superseded audit records stay verifiable.
 */
final readonly class SignatureStorageService
{
    private const string FILENAME_PATTERN = '/^sig-[a-f0-9]{32}\.png$/';
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";

    public function __construct(
        #[Autowire(param: 'app.signature_storage_dir')]
        private string $storageDirectory,
        private SignatureImageProcessor $imageProcessor = new SignatureImageProcessor(),
    ) {
    }

    public function storeFromDataUri(string $dataUri): string
    {
        $processed = $this->imageProcessor->processDataUri($dataUri);

        $this->ensureStorageDirectoryExists();

        $filename = sprintf('sig-%s.png', bin2hex(random_bytes(16)));
        $targetPath = $this->buildSafePath($filename);
        if ($targetPath === null) {
            throw new \RuntimeException('Interner Fehler beim Speichern der Unterschrift.');
        }

        if (@file_put_contents($targetPath, $processed->bytes) === false) {
            throw new \RuntimeException('Die Unterschrift konnte nicht gespeichert werden.');
        }

        return $filename;
    }

    public function resolvePath(?string $filename): ?string
    {
        $path = $this->buildSafePath($filename);
        if ($path === null || !is_file($path)) {
            return null;
        }

        return $path;
    }

    public function readDataUri(?string $filename): ?string
    {
        $path = $this->resolvePath($filename);
        if ($path === null) {
            return null;
        }

        $bytes = @file_get_contents($path);
        if (!is_string($bytes) || !str_starts_with($bytes, self::PNG_SIGNATURE)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($bytes);
    }

    /**
     * Deletes an uncommitted freshly generated PNG file when a concurrent signing attempt
     * loses a unique-revision race before the database row is persisted.
     */
    public function deleteOrphanFile(?string $filename): void
    {
        $path = $this->resolvePath($filename);
        if ($path !== null) {
            @unlink($path);
        }
    }

    private function ensureStorageDirectoryExists(): void
    {
        if (!is_dir($this->storageDirectory) && !@mkdir($this->storageDirectory, 0755, true) && !is_dir($this->storageDirectory)) {
            throw new \RuntimeException(sprintf('Speicherverzeichnis fuer Unterschriften "%s" konnte nicht erstellt werden.', $this->storageDirectory));
        }
    }

    private function buildSafePath(?string $filename): ?string
    {
        if ($filename === null) {
            return null;
        }

        $trimmed = trim($filename);
        if (
            $trimmed === ''
            || str_contains($trimmed, '/')
            || str_contains($trimmed, '\\')
            || str_contains($trimmed, '..')
            || str_contains($trimmed, "\0")
        ) {
            return null;
        }

        if (preg_match(self::FILENAME_PATTERN, $trimmed) !== 1) {
            return null;
        }

        return rtrim($this->storageDirectory, '/\\').\DIRECTORY_SEPARATOR.$trimmed;
    }
}
