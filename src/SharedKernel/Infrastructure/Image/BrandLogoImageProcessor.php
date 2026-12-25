<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Image;

/**
 * Hardened PHP GD brand logo processor for organization (carrier) and facility logos.
 *
 * Security & normalization pipeline:
 * 1. Enforces raw upload size ceiling (2 MiB) before decoding.
 * 2. Strictly rejects SVG, HTML, PHP, XML, script payloads, JPEG, GIF, BMP, AVIF, ICO,
 *    corrupted files and animated WebP.
 * 3. Allows ONLY genuine PNG and static WebP verified via magic bytes, finfo MIME sniffing
 *    and getimagesizefromstring().
 * 4. Enforces safe dimension bounds (32x32 to 2048x2048, max 4.19 MP) before pixel allocation.
 * 5. Decodes via GD (imagecreatefrompng / imagecreatefromwebp), proportionally scales to fit
 *    within 600x240 px (never upscaling), preserves 100% alpha transparency, strips metadata/polyglots
 *    and re-encodes to canonical lossless PNG (guaranteed Dompdf & browser compatible).
 */
final readonly class BrandLogoImageProcessor
{
    public const int MAX_RAW_UPLOAD_BYTES = 2_097_152; // 2 MiB
    public const int MIN_SOURCE_DIMENSION_PX = 32;
    public const int MAX_SOURCE_DIMENSION_PX = 2_048;
    public const int MAX_SOURCE_PIXELS = 4_194_304;
    public const int MAX_TARGET_WIDTH_PX = 600;
    public const int MAX_TARGET_HEIGHT_PX = 240;

    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";
    private const int PNG_COMPRESSION_LEVEL = 6;

    public function process(string $rawBytes): ProcessedBrandLogo
    {
        if ($rawBytes === '') {
            throw new \InvalidArgumentException('Die hochgeladene Logo-Datei ist leer.');
        }

        if (strlen($rawBytes) > self::MAX_RAW_UPLOAD_BYTES) {
            throw new \InvalidArgumentException('Die hochgeladene Logo-Datei ist zu gross (maximal 2 MB erlaubt).');
        }

        $detectedMime = $this->validateAndDetectFormat($rawBytes);

        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng') || !function_exists('imagecreatefrompng')) {
            throw new \RuntimeException('Die serverseitige Bildverarbeitung (PHP GD mit PNG-Unterstuetzung) ist nicht verfuegbar.');
        }

        $source = match ($detectedMime) {
            'image/png' => $this->decodePng($rawBytes),
            'image/webp' => $this->decodeWebp($rawBytes),
            default => throw new \InvalidArgumentException('Es sind ausschliesslich PNG- und WebP-Logos erlaubt.'),
        };

        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $this->assertSafeDimensions($sourceWidth, $sourceHeight);

        if (!imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }

        [$targetWidth, $targetHeight] = $this->calculateTargetDimensions($sourceWidth, $sourceHeight);

        $canvas = $this->createTransparentCanvas($targetWidth, $targetHeight);
        $copied = imagecopyresampled(
            $canvas,
            $source,
            0,
            0,
            0,
            0,
            $targetWidth,
            $targetHeight,
            $sourceWidth,
            $sourceHeight,
        );

        if (!$copied) {
            throw new \RuntimeException('Das Logo konnte nicht neu skaliert werden.');
        }

        $pngBytes = $this->encodePng($canvas);

        return new ProcessedBrandLogo(
            bytes: $pngBytes,
            width: $targetWidth,
            height: $targetHeight,
        );
    }

    private function validateAndDetectFormat(string $rawBytes): string
    {
        $prefix = substr($rawBytes, 0, 2048);
        $normalizedPrefix = ltrim($prefix, "\xEF\xBB\xBF\x00\x09\x0A\x0D\x20");

        if (preg_match('/^(?:<\?xml\b[^>]*>\s*)*(?:<!doctype\s+svg\b|<svg\b)/i', $normalizedPrefix) === 1) {
            throw new \InvalidArgumentException('SVG-Dateien sind fuer Logos aus Sicherheitsgruenden nicht erlaubt. Bitte verwenden Sie PNG oder WebP mit Transparenz.');
        }

        if (preg_match('/^(?:<\?php\b|<!doctype\s+html\b|<html\b|<script\b)/i', $normalizedPrefix) === 1) {
            throw new \InvalidArgumentException('Die hochgeladene Datei ist kein gueltiges Logo-Format (erlaubt: PNG oder WebP).');
        }

        $finfo = new \finfo(\FILEINFO_MIME_TYPE);
        $detectedMime = strtolower(trim((string) $finfo->buffer($rawBytes)));

        if ($detectedMime === 'image/svg+xml' || $detectedMime === 'image/svg') {
            throw new \InvalidArgumentException('SVG-Dateien sind fuer Logos aus Sicherheitsgruenden nicht erlaubt. Bitte verwenden Sie PNG oder WebP mit Transparenz.');
        }

        $isPngMagic = str_starts_with($rawBytes, self::PNG_SIGNATURE);
        $isWebpMagic = strlen($rawBytes) >= 12 && str_starts_with($rawBytes, 'RIFF') && substr($rawBytes, 8, 4) === 'WEBP';

        if ($isPngMagic && $detectedMime === 'image/png') {
            $this->assertHeaderMatchesType($rawBytes, \IMAGETYPE_PNG);

            return 'image/png';
        }

        if ($isWebpMagic && $detectedMime === 'image/webp') {
            $this->assertNotAnimatedWebp($rawBytes);
            $this->assertHeaderMatchesType($rawBytes, \IMAGETYPE_WEBP);

            return 'image/webp';
        }

        throw new \InvalidArgumentException('Es sind ausschliesslich PNG- und WebP-Dateien als Logo erlaubt (JPEG, GIF, SVG und andere Formate werden abgewiesen).');
    }

    private function assertNotAnimatedWebp(string $rawBytes): void
    {
        $length = strlen($rawBytes);
        $offset = 12;

        while (($offset + 8) <= $length) {
            $fourCc = substr($rawBytes, $offset, 4);
            $sizeData = unpack('Vsize', substr($rawBytes, $offset + 4, 4));
            if ($sizeData === false || !isset($sizeData['size']) || !is_int($sizeData['size'])) {
                throw new \InvalidArgumentException('Die hochgeladene WebP-Datei ist beschaedigt.');
            }

            $chunkSize = $sizeData['size'];
            if ($fourCc === 'ANIM' || $fourCc === 'ANMF') {
                throw new \InvalidArgumentException('Animierte WebP-Dateien sind fuer Logos nicht erlaubt. Bitte nutzen Sie ein statisches PNG- oder WebP-Bild.');
            }

            if ($fourCc === 'VP8X' && ($offset + 9) <= $length) {
                $flags = ord($rawBytes[$offset + 8]);
                if (($flags & 0x02) !== 0) {
                    throw new \InvalidArgumentException('Animierte WebP-Dateien sind fuer Logos nicht erlaubt. Bitte nutzen Sie ein statisches PNG- oder WebP-Bild.');
                }
            }

            $paddedSize = $chunkSize + ($chunkSize % 2);
            if ($paddedSize < 0 || ($offset + 8 + $paddedSize) > $length) {
                break;
            }

            $offset += 8 + $paddedSize;
        }
    }

    private function assertHeaderMatchesType(string $rawBytes, int $expectedType): void
    {
        $imageInfo = @getimagesizefromstring($rawBytes);
        if ($imageInfo === false) {
            throw new \InvalidArgumentException('Die hochgeladene Logo-Datei ist beschaedigt oder kein gueltiges Rasterbild.');
        }

        $width = $imageInfo[0];
        $height = $imageInfo[1];
        $detectedType = $imageInfo[2];

        if ($detectedType !== $expectedType) {
            throw new \InvalidArgumentException('Die hochgeladene Datei enthaelt kein gueltiges PNG- oder WebP-Logo.');
        }

        $this->assertSafeDimensions($width, $height);
    }

    private function assertSafeDimensions(int $width, int $height): void
    {
        if ($width < self::MIN_SOURCE_DIMENSION_PX || $height < self::MIN_SOURCE_DIMENSION_PX) {
            throw new \InvalidArgumentException(sprintf('Das Logo ist zu klein (%dx%d Pixel; mindestens %dx%d Pixel erforderlich).', $width, $height, self::MIN_SOURCE_DIMENSION_PX, self::MIN_SOURCE_DIMENSION_PX));
        }

        if (
            $width > self::MAX_SOURCE_DIMENSION_PX
            || $height > self::MAX_SOURCE_DIMENSION_PX
        ) {
            throw new \InvalidArgumentException(sprintf('Die Logo-Aufloesung ist zu gross (%dx%d Pixel; maximal %dx%d Pixel erlaubt).', $width, $height, self::MAX_SOURCE_DIMENSION_PX, self::MAX_SOURCE_DIMENSION_PX));
        }
    }

    private function decodePng(string $rawBytes): \GdImage
    {
        return $this->decodeViaTempFile(
            $rawBytes,
            static fn (string $path): \GdImage|false => @imagecreatefrompng($path),
            'Die hochgeladene PNG-Datei ist beschaedigt und konnte nicht dekodiert werden.',
        );
    }

    private function decodeWebp(string $rawBytes): \GdImage
    {
        if (!function_exists('imagecreatefromwebp')) {
            throw new \InvalidArgumentException('WebP-Logos werden in dieser Server-Konfiguration nicht unterstuetzt. Bitte laden Sie das Logo als PNG mit Transparenz hoch.');
        }

        return $this->decodeViaTempFile(
            $rawBytes,
            static fn (string $path): \GdImage|false => @imagecreatefromwebp($path),
            'Die hochgeladene WebP-Datei ist beschaedigt und konnte nicht dekodiert werden.',
        );
    }

    /**
     * @param callable(string): (\GdImage|false) $decoder
     */
    private function decodeViaTempFile(string $rawBytes, callable $decoder, string $errorMessage): \GdImage
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'dpz_logo_');
        if ($tempPath === false) {
            throw new \RuntimeException('Temporaere Logo-Datei konnte nicht angelegt werden.');
        }

        try {
            if (@file_put_contents($tempPath, $rawBytes) === false) {
                throw new \RuntimeException('Temporaere Logo-Datei konnte nicht geschrieben werden.');
            }

            $image = $decoder($tempPath);
            if (!$image instanceof \GdImage) {
                throw new \InvalidArgumentException($errorMessage);
            }

            return $image;
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function calculateTargetDimensions(int $sourceWidth, int $sourceHeight): array
    {
        if ($sourceWidth <= self::MAX_TARGET_WIDTH_PX && $sourceHeight <= self::MAX_TARGET_HEIGHT_PX) {
            return [$sourceWidth, $sourceHeight];
        }

        $scale = min(
            self::MAX_TARGET_WIDTH_PX / $sourceWidth,
            self::MAX_TARGET_HEIGHT_PX / $sourceHeight,
        );

        $targetWidth = max(1, min(self::MAX_TARGET_WIDTH_PX, (int) round($sourceWidth * $scale)));
        $targetHeight = max(1, min(self::MAX_TARGET_HEIGHT_PX, (int) round($sourceHeight * $scale)));

        return [$targetWidth, $targetHeight];
    }

    private function createTransparentCanvas(int $width, int $height): \GdImage
    {
        $canvas = imagecreatetruecolor(max(1, $width), max(1, $height));
        if (!$canvas instanceof \GdImage) {
            throw new \RuntimeException('Interner Fehler beim Anlegen der Logo-Bildflaeche.');
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefilledrectangle($canvas, 0, 0, $width, $height, $transparent);
        }

        return $canvas;
    }

    private function encodePng(\GdImage $canvas): string
    {
        ob_start();
        $ok = imagepng($canvas, null, self::PNG_COMPRESSION_LEVEL);
        $bytes = ob_get_clean();

        if (!$ok || !is_string($bytes) || !str_starts_with($bytes, self::PNG_SIGNATURE)) {
            throw new \RuntimeException('Das Logo konnte nicht als PNG kodiert werden.');
        }

        return $bytes;
    }
}
