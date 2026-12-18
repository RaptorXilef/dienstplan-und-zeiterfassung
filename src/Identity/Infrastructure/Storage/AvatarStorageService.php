<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Storage;

use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Infrastructure\Image\AvatarImageProcessor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class AvatarStorageService
{
    public const int MAX_FILE_SIZE_BYTES = AvatarImageProcessor::MAX_OUTPUT_BYTES;
    public const int MAX_RAW_UPLOAD_BYTES = AvatarImageProcessor::MAX_RAW_UPLOAD_BYTES;
    public const int TARGET_SIZE_PX = AvatarImageProcessor::TARGET_SIZE_PX;

    public function __construct(
        #[Autowire(param: 'app.avatar_storage_dir')]
        private string $storageDirectory,
        private AvatarImageProcessor $imageProcessor = new AvatarImageProcessor(),
    ) {
    }

    public function store(UserId $userId, UploadedFile $file, ?string $previousFilename = null): string
    {
        $uploadError = $file->getError();
        if ($uploadError === \UPLOAD_ERR_INI_SIZE || $uploadError === \UPLOAD_ERR_FORM_SIZE) {
            $serverLimitBytes = UploadedFile::getMaxFilesize();
            $serverLimitLabel = $serverLimitBytes > 0
                ? sprintf('%.1f MB', $serverLimitBytes / 1_048_576)
                : 'unbekannt';

            throw new \InvalidArgumentException(sprintf('Die hochgeladene Bilddatei ueberschreitet das Upload-Limit (Server-Limit: %s; Anwendung: maximal 12 MB vor automatischer Optimierung).', $serverLimitLabel));
        }

        if (!$file->isValid()) {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei konnte nicht verarbeitet werden.');
        }

        $fileSize = $file->getSize();
        if ($fileSize === false || $fileSize <= 0) {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei ist leer.');
        }

        if ($fileSize > self::MAX_RAW_UPLOAD_BYTES) {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei ist zu gross (maximal 12 MB vor automatischer Optimierung).');
        }

        $sourcePath = $file->getPathname();
        $rawBytes = @file_get_contents($sourcePath);
        if (!is_string($rawBytes) || $rawBytes === '') {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei konnte nicht gelesen werden.');
        }

        $processed = $this->imageProcessor->process($rawBytes);

        $this->ensureStorageDirectoryExists();

        $newFilename = sprintf('%s-%s.%s', $userId->toString(), bin2hex(random_bytes(8)), $processed->extension);
        $targetPath = $this->buildSafePath($newFilename);
        if ($targetPath === null) {
            throw new \RuntimeException('Interner Fehler beim Speichern des Profilbilds.');
        }

        if (@file_put_contents($targetPath, $processed->bytes) === false) {
            throw new \RuntimeException('Das Profilbild konnte nicht gespeichert werden.');
        }

        if ($previousFilename !== null && $previousFilename !== $newFilename) {
            $this->delete($previousFilename);
        }

        $this->deleteStaleFilesForUser($userId, $newFilename);

        return $newFilename;
    }

    public function delete(?string $filename): void
    {
        $path = $this->buildSafePath($filename);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    public function deleteAllForUser(UserId $userId): void
    {
        $this->deleteStaleFilesForUser($userId, null);
    }

    /**
     * @return ?array{path: string, mimeType: string}
     */
    public function resolvePath(?string $filename): ?array
    {
        $path = $this->buildSafePath($filename);
        if ($path === null || !is_file($path)) {
            return null;
        }

        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));
        $mimeType = match ($extension) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            default => null,
        };

        if ($mimeType === null) {
            return null;
        }

        return [
            'path' => $path,
            'mimeType' => $mimeType,
        ];
    }

    private function deleteStaleFilesForUser(UserId $userId, ?string $keepFilename): void
    {
        if (!is_dir($this->storageDirectory)) {
            return;
        }

        $prefix = $userId->toString().'-';
        $entries = @scandir($this->storageDirectory);
        if (!is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if (in_array($entry, ['.', '..', $keepFilename], true)) {
                continue;
            }

            if (!str_starts_with($entry, $prefix)) {
                continue;
            }

            $candidatePath = $this->buildSafePath($entry);
            if ($candidatePath !== null && is_file($candidatePath)) {
                @unlink($candidatePath);
            }
        }
    }

    private function ensureStorageDirectoryExists(): void
    {
        if (!is_dir($this->storageDirectory) && !@mkdir($this->storageDirectory, 0755, true) && !is_dir($this->storageDirectory)) {
            throw new \RuntimeException(sprintf('Avatar-Speicherverzeichnis "%s" konnte nicht erstellt werden.', $this->storageDirectory));
        }
    }

    private function buildSafePath(?string $filename): ?string
    {
        if ($filename === null) {
            return null;
        }

        $trimmed = trim($filename);
        if ($trimmed === '' || str_contains($trimmed, '/') || str_contains($trimmed, '\\') || str_contains($trimmed, '..')) {
            return null;
        }

        if (preg_match('/^[a-z0-9-]+\.(?:jpg|jpeg|png|gif|webp)$/i', $trimmed) !== 1) {
            return null;
        }

        return rtrim($this->storageDirectory, '/\\').\DIRECTORY_SEPARATOR.$trimmed;
    }
}
