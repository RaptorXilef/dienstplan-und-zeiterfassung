<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Image;

/**
 * Hardened PHP GD processor for drawn EES signature PNG payloads from the browser canvas.
 *
 * Security & normalization pipeline:
 * 1. Enforces strict data:image/png;base64,... prefix and strict base64 decoding.
 * 2. Enforces raw decoded size ceiling (256 KiB) before GD decoding.
 * 3. Rejects SVG, HTML, PHP, XML, script payloads and non-PNG formats via magic bytes,
 *    finfo MIME sniffing, and getimagesizefromstring().
 * 4. Enforces safe dimension bounds (100x40 to 1600x800, max 1.28 MP).
 * 5. Rejects empty/blank canvases (must contain >= 15 visible non-white ink pixels).
 * 6. Scales proportionally to fit within 600x200 px (never upscaling), preserves alpha transparency,
 *    strips all metadata/chunks/polyglots and re-encodes as canonical lossless PNG.
 */
final readonly class SignatureImageProcessor
{
    public const int MAX_RAW_BYTES = 262_144; // 256 KiB
    public const int MAX_DATA_URI_LENGTH = 360_000;
    public const int MIN_SOURCE_WIDTH_PX = 100;
    public const int MIN_SOURCE_HEIGHT_PX = 40;
    public const int MAX_SOURCE_WIDTH_PX = 1_600;
    public const int MAX_SOURCE_HEIGHT_PX = 800;
    public const int MAX_SOURCE_PIXELS = 1_280_000;
    public const int MAX_TARGET_WIDTH_PX = 600;
    public const int MAX_TARGET_HEIGHT_PX = 200;
    public const int MIN_STROKE_PIXELS = 15;

    private const string DATA_URI_PREFIX = 'data:image/png;base64,';
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";
    private const int PNG_COMPRESSION_LEVEL = 6;

    public function processDataUri(string $dataUri): ProcessedSignatureImage
    {
        $trimmed = trim($dataUri);
        if ($trimmed === '') {
            throw new \InvalidArgumentException('Es wurde keine gezeichnete Unterschrift uebermittelt.');
        }

        if (strlen($trimmed) > self::MAX_DATA_URI_LENGTH) {
            throw new \InvalidArgumentException('Die gezeichnete Unterschrift ist zu gross (maximal 256 KB erlaubt).');
        }

        if (!str_starts_with($trimmed, self::DATA_URI_PREFIX)) {
            throw new \InvalidArgumentException('Die gezeichnete Unterschrift muss als gueltige PNG-Daten-URI uebermittelt werden.');
        }

        $base64Payload = substr($trimmed, strlen(self::DATA_URI_PREFIX));
        if ($base64Payload === '') {
            throw new \InvalidArgumentException('Die gezeichnete Unterschrift ist leer.');
        }

        $rawBytes = base64_decode($base64Payload, true);
        if (!is_string($rawBytes) || $rawBytes === '') {
            throw new \InvalidArgumentException('Die uebermittelte Unterschrift enthaelt ungueltige Base64-Daten.');
        }

        return $this->processRawPng($rawBytes);
    }

    public function processRawPng(string $rawBytes): ProcessedSignatureImage
    {
        if ($rawBytes === '') {
            throw new \InvalidArgumentException('Die gezeichnete Unterschrift ist leer.');
        }

        if (strlen($rawBytes) > self::MAX_RAW_BYTES) {
            throw new \InvalidArgumentException('Die gezeichnete Unterschrift ueberschreitet das Limit von 256 KB.');
        }

        $this->assertValidPngPayload($rawBytes);

        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng') || !function_exists('imagecreatefrompng')) {
            throw new \RuntimeException('Die serverseitige Bildverarbeitung (PHP GD mit PNG-Unterstuetzung) ist nicht verfuegbar.');
        }

        $source = $this->decodePng($rawBytes);
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $this->assertSafeDimensions($sourceWidth, $sourceHeight);

        if (!imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }

        $this->assertContainsDrawnStrokes($source, $sourceWidth, $sourceHeight);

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
            throw new \RuntimeException('Die Unterschrift konnte nicht neu skaliert werden.');
        }

        $pngBytes = $this->encodePng($canvas);

        return new ProcessedSignatureImage(
            bytes: $pngBytes,
            width: $targetWidth,
            height: $targetHeight,
        );
    }

    private function assertValidPngPayload(string $rawBytes): void
    {
        $prefix = substr($rawBytes, 0, 2048);
        $normalizedPrefix = ltrim($prefix, "\xEF\xBB\xBF\x00\x09\x0A\x0D\x20");

        if (preg_match('/^(?:<\?xml\b[^>]*>\s*)*(?:<!doctype\s+svg\b|<svg\b)/i', $normalizedPrefix) === 1) {
            throw new \InvalidArgumentException('SVG-Daten sind fuer Unterschriften nicht erlaubt.');
        }

        if (preg_match('/^(?:<\?php\b|<!doctype\s+html\b|<html\b|<script\b)/i', $normalizedPrefix) === 1) {
            throw new \InvalidArgumentException('Die uebermittelte Unterschrift ist kein gueltiges PNG-Bild.');
        }

        if (!str_starts_with($rawBytes, self::PNG_SIGNATURE)) {
            throw new \InvalidArgumentException('Die uebermittelte Unterschrift ist keine gueltige PNG-Datei.');
        }

        $finfo = new \finfo(\FILEINFO_MIME_TYPE);
        $detectedMime = strtolower(trim((string) $finfo->buffer($rawBytes)));
        if ($detectedMime !== 'image/png') {
            throw new \InvalidArgumentException('Die uebermittelte Unterschrift muss ein echtes PNG-Bild sein.');
        }

        $imageInfo = @getimagesizefromstring($rawBytes);
        if ($imageInfo === false || $imageInfo[2] !== \IMAGETYPE_PNG) {
            throw new \InvalidArgumentException('Die uebermittelte PNG-Unterschrift ist beschaedigt oder ungueltig.');
        }

        $this->assertSafeDimensions($imageInfo[0], $imageInfo[1]);
    }

    private function assertSafeDimensions(int $width, int $height): void
    {
        if ($width < self::MIN_SOURCE_WIDTH_PX || $height < self::MIN_SOURCE_HEIGHT_PX) {
            throw new \InvalidArgumentException(sprintf('Die Unterschriftsflaeche ist zu klein (%dx%d Pixel; mindestens %dx%d Pixel erforderlich).', $width, $height, self::MIN_SOURCE_WIDTH_PX, self::MIN_SOURCE_HEIGHT_PX));
        }

        if (
            $width > self::MAX_SOURCE_WIDTH_PX
            || $height > self::MAX_SOURCE_HEIGHT_PX
        ) {
            throw new \InvalidArgumentException(sprintf('Die Aufloesung der Unterschrift ist zu gross (%dx%d Pixel; maximal %dx%d Pixel erlaubt).', $width, $height, self::MAX_SOURCE_WIDTH_PX, self::MAX_SOURCE_HEIGHT_PX));
        }
    }

    private function decodePng(string $rawBytes): \GdImage
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'dpz_sig_');
        if ($tempPath === false) {
            throw new \RuntimeException('Temporaere Unterschriftsdatei konnte nicht angelegt werden.');
        }

        try {
            if (@file_put_contents($tempPath, $rawBytes) === false) {
                throw new \RuntimeException('Temporaere Unterschriftsdatei konnte nicht geschrieben werden.');
            }

            $image = @imagecreatefrompng($tempPath);
            if (!$image instanceof \GdImage) {
                throw new \InvalidArgumentException('Die uebermittelte PNG-Unterschrift ist beschaedigt und konnte nicht dekodiert werden.');
            }

            return $image;
        } finally {
            if (is_file($tempPath)) {
                @unlink($tempPath);
            }
        }
    }

    private function assertContainsDrawnStrokes(\GdImage $image, int $width, int $height): void
    {
        $strokePixels = 0;

        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $rgba = imagecolorat($image, $x, $y);
                if ($rgba === false) {
                    continue;
                }

                $alpha = ($rgba >> 24) & 0x7F;
                if ($alpha >= 120) {
                    continue;
                }

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                if ($r < 245 || $g < 245 || $b < 245) {
                    ++$strokePixels;
                    if ($strokePixels >= self::MIN_STROKE_PIXELS) {
                        return;
                    }
                }
            }
        }

        throw new \InvalidArgumentException('Die gezeichnete Unterschrift ist leer. Bitte zeichnen Sie eine sichtbare Unterschrift oder nutzen Sie die Namenszug-Bestaetigung.');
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
            throw new \RuntimeException('Interner Fehler beim Anlegen der Unterschrifts-Bildflaeche.');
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
            throw new \RuntimeException('Die Unterschrift konnte nicht als PNG kodiert werden.');
        }

        return $bytes;
    }
}
