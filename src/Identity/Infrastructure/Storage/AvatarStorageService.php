<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Storage;

use App\SharedKernel\Domain\UserId;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class AvatarStorageService
{
    public const int MAX_FILE_SIZE_BYTES = 2_097_152;
    public const int TARGET_SIZE_PX = 256;

    /**
     * @var array<string, string>
     */
    private const array ALLOWED_MIME_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * @var list<int>
     */
    private const array ALLOWED_IMAGE_TYPES = [
        \IMAGETYPE_JPEG,
        \IMAGETYPE_PNG,
        \IMAGETYPE_WEBP,
    ];

    public function __construct(
        #[Autowire(param: 'app.avatar_storage_dir')]
        private string $storageDirectory,
    ) {
    }

    public function store(UserId $userId, UploadedFile $file, ?string $previousFilename = null): string
    {
        if (!$file->isValid()) {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei konnte nicht verarbeitet werden.');
        }

        $fileSize = $file->getSize();
        if ($fileSize === false || $fileSize <= 0 || $fileSize > self::MAX_FILE_SIZE_BYTES) {
            throw new \InvalidArgumentException('Das Profilbild darf maximal 2 MB gross sein.');
        }

        $sourcePath = $file->getPathname();
        $rawBytes = @file_get_contents($sourcePath);
        if (!is_string($rawBytes) || $rawBytes === '') {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei konnte nicht gelesen werden.');
        }

        if (strlen($rawBytes) > self::MAX_FILE_SIZE_BYTES) {
            throw new \InvalidArgumentException('Das Profilbild darf maximal 2 MB gross sein.');
        }

        $finfo = new \finfo(\FILEINFO_MIME_TYPE);
        $detectedMime = strtolower(trim((string) $finfo->buffer($rawBytes)));

        if (!isset(self::ALLOWED_MIME_EXTENSIONS[$detectedMime])) {
            throw new \InvalidArgumentException('Nur Bilddateien im Format JPEG, PNG oder WebP (max. 2 MB) sind zulaessig. SVG-Dateien sind aus Sicherheitsgruenden nicht erlaubt.');
        }

        $imageInfo = @getimagesizefromstring($rawBytes);
        if ($imageInfo === false) {
            throw new \InvalidArgumentException('Die hochgeladene Datei ist kein gueltiges Rasterbild.');
        }

        $width = $imageInfo[0];
        $height = $imageInfo[1];
        $imageType = $imageInfo[2];

        if ($width < 1 || $height < 1 || !in_array($imageType, self::ALLOWED_IMAGE_TYPES, true)) {
            throw new \InvalidArgumentException('Die hochgeladene Datei ist kein unterstuetztes JPEG-, PNG- oder WebP-Bild.');
        }

        $this->ensureStorageDirectoryExists();

        $encoded = $this->tryCropAndReencode($rawBytes, $width, $height);
        if ($encoded !== null) {
            $extension = $encoded['extension'];
            $outputBytes = $encoded['bytes'];
        } else {
            $extension = self::ALLOWED_MIME_EXTENSIONS[$detectedMime];
            $outputBytes = $rawBytes;
        }

        $newFilename = sprintf('%s-%s.%s', $userId->toString(), bin2hex(random_bytes(8)), $extension);
        $targetPath = $this->buildSafePath($newFilename);
        if ($targetPath === null) {
            throw new \RuntimeException('Interner Fehler beim Speichern des Profilbilds.');
        }

        if (@file_put_contents($targetPath, $outputBytes) === false) {
            throw new \RuntimeException('Das Profilbild konnte nicht gespeichert werden.');
        }

        if ($previousFilename !== null && $previousFilename !== $newFilename) {
            $this->delete($previousFilename);
        }

        return $newFilename;
    }

    public function delete(?string $filename): void
    {
        $path = $this->buildSafePath($filename);
        if ($path !== null && is_file($path)) {
            @unlink($path);
        }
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

    /**
     * @return ?array{bytes: string, extension: string}
     */
    private function tryCropAndReencode(string $rawBytes, int $width, int $height): ?array
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')) {
            return null;
        }

        $source = @imagecreatefromstring($rawBytes);
        if ($source === false) {
            throw new \InvalidArgumentException('Die Bilddatei konnte nicht dekodiert werden.');
        }

        $side = min($width, $height);
        $srcX = intdiv($width - $side, 2);
        $srcY = intdiv($height - $side, 2);

        $canvas = imagecreatetruecolor(self::TARGET_SIZE_PX, self::TARGET_SIZE_PX);
        if ($canvas === false) {
            return null;
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefilledrectangle($canvas, 0, 0, self::TARGET_SIZE_PX, self::TARGET_SIZE_PX, $transparent);
        }

        $copied = imagecopyresampled(
            $canvas,
            $source,
            0,
            0,
            $srcX,
            $srcY,
            self::TARGET_SIZE_PX,
            self::TARGET_SIZE_PX,
            $side,
            $side,
        );

        if (!$copied) {
            return null;
        }

        $useWebp = function_exists('imagewebp');
        ob_start();
        $ok = $useWebp
            ? imagewebp($canvas, null, 85)
            : imagepng($canvas, null, 6);
        $bytes = ob_get_clean();

        if (!$ok || !is_string($bytes) || $bytes === '') {
            return null;
        }

        return [
            'bytes' => $bytes,
            'extension' => $useWebp ? 'webp' : 'png',
        ];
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

        if (preg_match('/^[a-z0-9-]+\.(?:jpg|png|webp)$/i', $trimmed) !== 1) {
            return null;
        }

        return rtrim($this->storageDirectory, '/\\').\DIRECTORY_SEPARATOR.$trimmed;
    }
}
