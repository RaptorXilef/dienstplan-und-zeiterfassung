<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Storage;

use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Infrastructure\Image\BrandLogoImageProcessor;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class BrandLogoStorageService
{
    public const int MAX_RAW_UPLOAD_BYTES = BrandLogoImageProcessor::MAX_RAW_UPLOAD_BYTES;
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";

    public function __construct(
        #[Autowire(param: 'app.logo_storage_dir')]
        private string $storageDirectory,
        private BrandLogoImageProcessor $imageProcessor = new BrandLogoImageProcessor(),
    ) {
    }

    public function storeForCarrier(CarrierId $carrierId, UploadedFile $file, ?string $previousFilename = null): string
    {
        return $this->storeWithPrefix('carrier-'.$carrierId->toString(), $file, $previousFilename);
    }

    public function storeForFacility(FacilityId $facilityId, UploadedFile $file, ?string $previousFilename = null): string
    {
        return $this->storeWithPrefix('facility-'.$facilityId->toString(), $file, $previousFilename);
    }

    public function delete(?string $filename): void
    {
        $path = $this->buildSafePath($filename);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
    }

    public function deleteAllForCarrier(CarrierId $carrierId): void
    {
        $this->deleteStaleFiles('carrier-'.$carrierId->toString(), null);
    }

    public function deleteAllForFacility(FacilityId $facilityId): void
    {
        $this->deleteStaleFiles('facility-'.$facilityId->toString(), null);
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

    private function storeWithPrefix(string $prefix, UploadedFile $file, ?string $previousFilename): string
    {
        $uploadError = $file->getError();
        if ($uploadError === \UPLOAD_ERR_INI_SIZE || $uploadError === \UPLOAD_ERR_FORM_SIZE) {
            $serverLimitBytes = UploadedFile::getMaxFilesize();
            $serverLimitLabel = $serverLimitBytes > 0
                ? sprintf('%.1f MB', $serverLimitBytes / 1_048_576)
                : 'unbekannt';

            throw new \InvalidArgumentException(sprintf('Die hochgeladene Logo-Datei ueberschreitet das Upload-Limit (Server-Limit: %s; Anwendung: maximal 2 MB).', $serverLimitLabel));
        }

        if (!$file->isValid()) {
            throw new \InvalidArgumentException('Die hochgeladene Logo-Datei konnte nicht verarbeitet werden.');
        }

        $fileSize = $file->getSize();
        if ($fileSize === false || $fileSize <= 0) {
            throw new \InvalidArgumentException('Die hochgeladene Logo-Datei ist leer.');
        }

        if ($fileSize > self::MAX_RAW_UPLOAD_BYTES) {
            throw new \InvalidArgumentException('Die hochgeladene Logo-Datei ist zu gross (maximal 2 MB erlaubt).');
        }

        $sourcePath = $file->getPathname();
        $rawBytes = @file_get_contents($sourcePath);
        if (!is_string($rawBytes) || $rawBytes === '') {
            throw new \InvalidArgumentException('Die hochgeladene Logo-Datei konnte nicht gelesen werden.');
        }

        $processed = $this->imageProcessor->process($rawBytes);

        $this->ensureStorageDirectoryExists();

        $newFilename = sprintf('%s-%s.%s', $prefix, bin2hex(random_bytes(8)), $processed->extension);
        $targetPath = $this->buildSafePath($newFilename);
        if ($targetPath === null) {
            throw new \RuntimeException('Interner Fehler beim Speichern des Logos.');
        }

        if (@file_put_contents($targetPath, $processed->bytes) === false) {
            throw new \RuntimeException('Das Logo konnte nicht gespeichert werden.');
        }

        if ($previousFilename !== null && $previousFilename !== $newFilename) {
            $this->delete($previousFilename);
        }

        $this->deleteStaleFiles($prefix, $newFilename);

        return $newFilename;
    }

    private function deleteStaleFiles(string $prefix, ?string $keepFilename): void
    {
        if (!is_dir($this->storageDirectory)) {
            return;
        }

        $filePrefix = $prefix.'-';
        $entries = @scandir($this->storageDirectory);
        if (!is_array($entries)) {
            return;
        }

        foreach ($entries as $entry) {
            if (in_array($entry, ['.', '..', $keepFilename], true)) {
                continue;
            }

            if (!str_starts_with($entry, $filePrefix)) {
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
            throw new \RuntimeException(sprintf('Logo-Speicherverzeichnis "%s" konnte nicht erstellt werden.', $this->storageDirectory));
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

        if (preg_match('/^(?:carrier|facility)-[a-f0-9-]+\.png$/i', $trimmed) !== 1) {
            return null;
        }

        return rtrim($this->storageDirectory, '/\\').\DIRECTORY_SEPARATOR.$trimmed;
    }
}
