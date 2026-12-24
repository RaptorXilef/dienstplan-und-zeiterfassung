<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Image;

/**
 * Unified, shared-hosting-compatible PHP GD avatar processor.
 *
 * Security & normalization pipeline:
 * 1. Enforces raw upload size ceiling (12 MB) before decoding.
 * 2. Strictly rejects raw SVG, HTML, PHP and script payloads (magic bytes + prefix sniff).
 * 3. Detects real binary format via magic bytes only (never trusts client MIME or filename).
 * 4. Enforces decompression-bomb dimension and megapixel limits before allocating pixel buffers.
 * 5. Decodes JPEG (with EXIF orientation auto-fix), PNG, GIF, WebP, BMP, AVIF and ICO.
 * 6. Center-crops to 1:1, resamples smoothly onto a <= 512x512 alpha-preserving canvas,
 *    strips all EXIF/GPS/IPTC metadata via fresh GD pixel re-encoding, and adaptively compresses
 *    to WebP guaranteed <= 2 MB.
 */
final readonly class AvatarImageProcessor
{
    public const int MAX_RAW_UPLOAD_BYTES = 12_582_912; // 12 MiB
    public const int MAX_OUTPUT_BYTES = 2_097_152; // 2 MiB
    public const int TARGET_SIZE_PX = 512;
    public const int MAX_SOURCE_DIMENSION_PX = 8_000;
    public const int MAX_SOURCE_PIXELS = 25_000_000;

    /**
     * @var list<int>
     */
    private const array WEBP_QUALITY_STEPS = [85, 75, 65, 55, 45];

    /**
     * @var list<int>
     */
    private const array FALLBACK_DIMENSIONS_PX = [384, 256, 192, 128, 64];

    private const int MAX_ICO_ENTRIES = 64;
    private const string PNG_SIGNATURE = "\x89PNG\r\n\x1A\n";

    public function process(string $rawBytes): ProcessedAvatar
    {
        if ($rawBytes === '') {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei ist leer.');
        }

        if (strlen($rawBytes) > self::MAX_RAW_UPLOAD_BYTES) {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei ist zu gross (maximal 12 MB vor automatischer Optimierung).');
        }

        $this->rejectDangerousTextOrSvgPayload($rawBytes);

        if (!function_exists('imagecreatetruecolor') || !function_exists('imagewebp')) {
            throw new \RuntimeException('Die serverseitige Bildverarbeitung (PHP GD mit WebP-Unterstuetzung) ist nicht verfuegbar.');
        }

        $source = $this->decodeByMagicBytes($rawBytes);
        $sourceWidth = imagesx($source);
        $sourceHeight = imagesy($source);
        $this->assertSafeDimensions($sourceWidth, $sourceHeight);

        if (!imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }

        return $this->cropResizeAndEncodeWebp($source, $sourceWidth, $sourceHeight);
    }

    private function rejectDangerousTextOrSvgPayload(string $rawBytes): void
    {
        $finfo = new \finfo(\FILEINFO_MIME_TYPE);
        $detectedMime = strtolower(trim((string) $finfo->buffer($rawBytes)));

        if ($detectedMime === 'image/svg+xml' || $detectedMime === 'image/svg') {
            throw new \InvalidArgumentException('SVG-Dateien sind aus Sicherheitsgruenden nicht erlaubt und muessen im Browser ueber den Bildzuschnitt in ein sicheres WebP-Bild umgewandelt werden.');
        }

        $prefix = substr($rawBytes, 0, 2048);
        $normalizedPrefix = ltrim($prefix, "\xEF\xBB\xBF\x00\x09\x0A\x0D\x20");

        if (preg_match('/^(?:<\?xml\b[^>]*>\s*)*(?:<!doctype\s+svg\b|<svg\b)/i', $normalizedPrefix) === 1) {
            throw new \InvalidArgumentException('SVG-Dateien sind aus Sicherheitsgruenden nicht erlaubt und muessen im Browser ueber den Bildzuschnitt in ein sicheres WebP-Bild umgewandelt werden.');
        }

        if (preg_match('/^(?:<\?php\b|<!doctype\s+html\b|<html\b|<script\b)/i', $normalizedPrefix) === 1) {
            throw new \InvalidArgumentException('Die hochgeladene Datei ist kein gueltiges Bildformat (JPEG, PNG, GIF, WebP, BMP, AVIF oder ICO).');
        }
    }

    private function decodeByMagicBytes(string $rawBytes): \GdImage
    {
        if (str_starts_with($rawBytes, "\x00\x00\x01\x00")) {
            return $this->decodeIco($rawBytes);
        }

        if (str_starts_with($rawBytes, "\xFF\xD8\xFF")) {
            $this->assertHeaderMatchesType($rawBytes, \IMAGETYPE_JPEG);
            $image = $this->decodeWithGdString($rawBytes);

            return $this->applyExifOrientation($image, $rawBytes);
        }

        if (str_starts_with($rawBytes, self::PNG_SIGNATURE)) {
            $this->assertHeaderMatchesType($rawBytes, \IMAGETYPE_PNG);

            return $this->decodeWithGdString($rawBytes);
        }

        if (str_starts_with($rawBytes, 'GIF87a') || str_starts_with($rawBytes, 'GIF89a')) {
            $this->assertHeaderMatchesType($rawBytes, \IMAGETYPE_GIF);

            return $this->decodeWithGdString($rawBytes);
        }

        if (strlen($rawBytes) >= 12 && str_starts_with($rawBytes, 'RIFF') && substr($rawBytes, 8, 4) === 'WEBP') {
            $this->assertHeaderMatchesType($rawBytes, \IMAGETYPE_WEBP);

            return $this->decodeWithGdString($rawBytes);
        }

        if (str_starts_with($rawBytes, 'BM')) {
            $this->assertHeaderMatchesType($rawBytes, \IMAGETYPE_BMP);

            return $this->decodeBmp($rawBytes);
        }

        if ($this->isAvifMagic($rawBytes)) {
            return $this->decodeAvif($rawBytes);
        }

        throw new \InvalidArgumentException('Die hochgeladene Datei ist kein unterstuetztes Bildformat (JPEG, PNG, GIF, WebP, BMP, AVIF oder ICO).');
    }

    private function assertHeaderMatchesType(string $rawBytes, int $expectedType): void
    {
        $imageInfo = @getimagesizefromstring($rawBytes);
        if ($imageInfo === false) {
            throw new \InvalidArgumentException('Die hochgeladene Datei ist beschaedigt oder kein gueltiges Rasterbild.');
        }

        $width = $imageInfo[0];
        $height = $imageInfo[1];
        $detectedType = $imageInfo[2];

        if ($detectedType !== $expectedType) {
            throw new \InvalidArgumentException('Die hochgeladene Datei enthaelt kein gueltiges oder unterstuetztes Bildformat.');
        }

        $this->assertSafeDimensions($width, $height);
    }

    private function assertSafeDimensions(int $width, int $height): void
    {
        if ($width < 1 || $height < 1) {
            throw new \InvalidArgumentException('Die hochgeladene Datei ist kein gueltiges Rasterbild.');
        }

        if (
            $width > self::MAX_SOURCE_DIMENSION_PX
            || $height > self::MAX_SOURCE_DIMENSION_PX
            || ($width * $height) > self::MAX_SOURCE_PIXELS
        ) {
            throw new \InvalidArgumentException(sprintf('Die Bildaufloesung ist zu gross (%dx%d Pixel; maximal %d px Kantenlaenge bzw. %d Megapixel).', $width, $height, self::MAX_SOURCE_DIMENSION_PX, intdiv(self::MAX_SOURCE_PIXELS, 1_000_000)));
        }
    }

    private function decodeWithGdString(string $rawBytes): \GdImage
    {
        $image = @imagecreatefromstring($rawBytes);
        if (!$image instanceof \GdImage) {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei ist beschaedigt und konnte nicht dekodiert werden.');
        }

        return $image;
    }

    private function decodeBmp(string $rawBytes): \GdImage
    {
        $image = @imagecreatefromstring($rawBytes);
        if ($image instanceof \GdImage) {
            return $image;
        }

        if (!function_exists('imagecreatefrombmp')) {
            throw new \InvalidArgumentException('BMP-Bilder werden in dieser PHP-Umgebung nicht unterstuetzt.');
        }

        return $this->decodeViaTempFile(
            $rawBytes,
            static fn (string $path): \GdImage|false => @imagecreatefrombmp($path),
            'Die hochgeladene BMP-Datei konnte nicht dekodiert werden.',
        );
    }

    private function isAvifMagic(string $rawBytes): bool
    {
        if (strlen($rawBytes) < 12 || substr($rawBytes, 4, 4) !== 'ftyp') {
            return false;
        }

        $majorBrand = substr($rawBytes, 8, 4);
        if (in_array($majorBrand, ['avif', 'avis'], true)) {
            return true;
        }

        if ($majorBrand === 'mif1' || $majorBrand === 'msf1') {
            $boxSize = $this->readUint32Be($rawBytes, 0);
            $headerLimit = min(strlen($rawBytes), max(16, min($boxSize, 128)));
            $compatibleBrands = substr($rawBytes, 16, $headerLimit - 16);

            return str_contains($compatibleBrands, 'avif') || str_contains($compatibleBrands, 'avis');
        }

        return false;
    }

    private function decodeAvif(string $rawBytes): \GdImage
    {
        if (!function_exists('imagecreatefromavif')) {
            throw new \InvalidArgumentException('AVIF-Bilder werden auf diesem Server nicht unterstuetzt. Bitte nutzen Sie den Browser-Zuschnitt oder JPEG/PNG/WebP.');
        }

        $imageInfo = @getimagesizefromstring($rawBytes);
        if ($imageInfo !== false) {
            $this->assertSafeDimensions($imageInfo[0], $imageInfo[1]);
        }

        return $this->decodeViaTempFile(
            $rawBytes,
            static fn (string $path): \GdImage|false => @imagecreatefromavif($path),
            'Die hochgeladene AVIF-Datei konnte nicht dekodiert werden.',
        );
    }

    /**
     * @param callable(string): (\GdImage|false) $decoder
     */
    private function decodeViaTempFile(string $rawBytes, callable $decoder, string $errorMessage): \GdImage
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'dpz_avatar_');
        if ($tempPath === false) {
            throw new \RuntimeException('Temporaere Bilddatei konnte nicht angelegt werden.');
        }

        try {
            if (@file_put_contents($tempPath, $rawBytes) === false) {
                throw new \RuntimeException('Temporaere Bilddatei konnte nicht geschrieben werden.');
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

    private function decodeIco(string $rawBytes): \GdImage
    {
        $totalLen = strlen($rawBytes);
        if ($totalLen < 22) {
            throw new \InvalidArgumentException('Die hochgeladene ICO-Datei ist unvollstaendig oder beschaedigt.');
        }

        $entryCount = $this->readUint16Le($rawBytes, 4);
        if ($entryCount < 1 || $entryCount > self::MAX_ICO_ENTRIES) {
            throw new \InvalidArgumentException('Die hochgeladene ICO-Datei enthaelt eine ungueltige Anzahl an Einzelbildern.');
        }

        $directoryEnd = 6 + ($entryCount * 16);
        if ($directoryEnd > $totalLen) {
            throw new \InvalidArgumentException('Die hochgeladene ICO-Datei ist beschaedigt.');
        }

        $bestEntry = null;
        $bestScore = -1;

        for ($i = 0; $i < $entryCount; ++$i) {
            $entryOffset = 6 + ($i * 16);
            $width = ord($rawBytes[$entryOffset]);
            $height = ord($rawBytes[$entryOffset + 1]);
            $width = $width === 0 ? 256 : $width;
            $height = $height === 0 ? 256 : $height;
            $bitCount = $this->readUint16Le($rawBytes, $entryOffset + 6);
            $bytesInRes = $this->readUint32Le($rawBytes, $entryOffset + 8);
            $imageOffset = $this->readUint32Le($rawBytes, $entryOffset + 12);

            if ($bytesInRes < 8 || $imageOffset < $directoryEnd || ($imageOffset + $bytesInRes) > $totalLen) {
                continue;
            }

            $score = ($width * $height * 64) + $bitCount;
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestEntry = [
                    'offset' => $imageOffset,
                    'length' => $bytesInRes,
                ];
            }
        }

        if ($bestEntry === null) {
            throw new \InvalidArgumentException('Die hochgeladene ICO-Datei enthaelt kein lesbares Bild.');
        }

        $frameBytes = substr($rawBytes, $bestEntry['offset'], $bestEntry['length']);

        if (str_starts_with($frameBytes, self::PNG_SIGNATURE)) {
            $this->assertHeaderMatchesType($frameBytes, \IMAGETYPE_PNG);

            return $this->decodeWithGdString($frameBytes);
        }

        return $this->decodeIcoDibFrame($frameBytes);
    }

    private function decodeIcoDibFrame(string $frameBytes): \GdImage
    {
        $frameLen = strlen($frameBytes);
        if ($frameLen < 40) {
            throw new \InvalidArgumentException('Die hochgeladene ICO-Datei enthaelt ein beschaedigtes Bitmap-Segment.');
        }

        $headerSize = $this->readUint32Le($frameBytes, 0);
        $width = $this->readInt32Le($frameBytes, 4);
        $rawHeight = $this->readInt32Le($frameBytes, 8);
        $planes = $this->readUint16Le($frameBytes, 12);
        $bitCount = $this->readUint16Le($frameBytes, 14);
        $compression = $this->readUint32Le($frameBytes, 16);

        $topDown = $rawHeight < 0;
        $height = intdiv(abs($rawHeight), 2);

        if ($headerSize < 40 || $headerSize >= $frameLen || $planes !== 1 || $compression !== 0) {
            throw new \InvalidArgumentException('Die hochgeladene ICO-Datei nutzt ein nicht unterstuetztes Bitmap-Format.');
        }

        if ($bitCount !== 32 && $bitCount !== 24) {
            throw new \InvalidArgumentException('Die hochgeladene ICO-Datei nutzt ein nicht unterstuetztes Farbformat (unterstuetzt: PNG-ICO, 24-Bit/32-Bit-ICO).');
        }

        $this->assertSafeDimensions($width, $height);

        $bytesPerPixel = intdiv($bitCount, 8);
        $xorRowStride = intdiv(($width * $bitCount) + 31, 32) * 4;
        $xorSize = $xorRowStride * $height;
        $pixelOffset = $headerSize;

        if (($pixelOffset + $xorSize) > $frameLen) {
            throw new \InvalidArgumentException('Die hochgeladene ICO-Datei ist unvollstaendig.');
        }

        $andOffset = $pixelOffset + $xorSize;
        $andRowStride = intdiv($width + 31, 32) * 4;
        $hasAndMask = ($andOffset + ($andRowStride * $height)) <= $frameLen;

        $hasExplicitAlpha = false;
        if ($bitCount === 32) {
            for ($y = 0; $y < $height && !$hasExplicitAlpha; ++$y) {
                $rowStart = $pixelOffset + ($y * $xorRowStride);
                for ($x = 0; $x < $width; ++$x) {
                    if (ord($frameBytes[$rowStart + ($x * 4) + 3]) > 0) {
                        $hasExplicitAlpha = true;
                        break;
                    }
                }
            }
        }

        $canvas = $this->createTransparentCanvas($width, $height);

        for ($y = 0; $y < $height; ++$y) {
            $srcRow = $topDown ? $y : ($height - 1 - $y);
            $rowStart = $pixelOffset + ($srcRow * $xorRowStride);
            $andRowStart = $andOffset + ($srcRow * $andRowStride);

            for ($x = 0; $x < $width; ++$x) {
                $pxOffset = $rowStart + ($x * $bytesPerPixel);
                $blue = ord($frameBytes[$pxOffset]);
                $green = ord($frameBytes[$pxOffset + 1]);
                $red = ord($frameBytes[$pxOffset + 2]);

                if ($bitCount === 32 && $hasExplicitAlpha) {
                    $alpha8 = ord($frameBytes[$pxOffset + 3]);
                    $gdAlpha = intdiv((255 - $alpha8) * 127, 255);
                } elseif ($hasAndMask) {
                    $maskByte = ord($frameBytes[$andRowStart + intdiv($x, 8)]);
                    $maskBit = ($maskByte >> (7 - ($x % 8))) & 1;
                    $gdAlpha = $maskBit === 1 ? 127 : 0;
                } else {
                    $gdAlpha = 0;
                }

                $color = imagecolorallocatealpha($canvas, $red, $green, $blue, $gdAlpha);
                if ($color !== false) {
                    imagesetpixel($canvas, $x, $y, $color);
                }
            }
        }

        return $canvas;
    }

    private function applyExifOrientation(\GdImage $image, string $rawBytes): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }

        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            return $image;
        }

        try {
            fwrite($stream, $rawBytes);
            rewind($stream);
            $exif = @exif_read_data($stream, 'IFD0');
        } finally {
            fclose($stream);
        }

        if (!is_array($exif) || !isset($exif['Orientation']) || !is_int($exif['Orientation'])) {
            return $image;
        }

        return match ($exif['Orientation']) {
            2 => $this->flipImage($image, \IMG_FLIP_HORIZONTAL),
            3 => $this->rotateImage($image, 180.0),
            4 => $this->flipImage($image, \IMG_FLIP_VERTICAL),
            5 => $this->rotateImage($this->flipImage($image, \IMG_FLIP_HORIZONTAL), 90.0),
            6 => $this->rotateImage($image, 270.0),
            7 => $this->rotateImage($this->flipImage($image, \IMG_FLIP_HORIZONTAL), 270.0),
            8 => $this->rotateImage($image, 90.0),
            default => $image,
        };
    }

    private function flipImage(\GdImage $image, int $mode): \GdImage
    {
        imageflip($image, $mode);

        return $image;
    }

    private function rotateImage(\GdImage $image, float $angle): \GdImage
    {
        $rotated = @imagerotate($image, $angle, 0);

        return $rotated instanceof \GdImage ? $rotated : $image;
    }

    private function cropResizeAndEncodeWebp(\GdImage $source, int $width, int $height): ProcessedAvatar
    {
        $side = min($width, $height);
        $srcX = intdiv($width - $side, 2);
        $srcY = intdiv($height - $side, 2);

        $initialTarget = min(self::TARGET_SIZE_PX, $side);
        $dimensionSteps = [$initialTarget];
        foreach (self::FALLBACK_DIMENSIONS_PX as $fallbackDimension) {
            if ($fallbackDimension < $initialTarget) {
                $dimensionSteps[] = $fallbackDimension;
            }
        }

        foreach ($dimensionSteps as $targetDimension) {
            $canvas = $this->createTransparentCanvas($targetDimension, $targetDimension);

            $copied = imagecopyresampled(
                $canvas,
                $source,
                0,
                0,
                $srcX,
                $srcY,
                $targetDimension,
                $targetDimension,
                $side,
                $side,
            );

            if (!$copied) {
                throw new \RuntimeException('Das Profilbild konnte nicht neu skaliert werden.');
            }

            foreach (self::WEBP_QUALITY_STEPS as $quality) {
                $webpBytes = $this->encodeWebp($canvas, $quality);
                if (strlen($webpBytes) <= self::MAX_OUTPUT_BYTES) {
                    return new ProcessedAvatar(
                        bytes: $webpBytes,
                        width: $targetDimension,
                        height: $targetDimension,
                    );
                }
            }
        }

        throw new \RuntimeException('Das Profilbild konnte nicht unter die maximale Dateigroesse von 2 MB komprimiert werden.');
    }

    private function createTransparentCanvas(int $width, int $height): \GdImage
    {
        $canvas = imagecreatetruecolor(max(1, $width), max(1, $height));
        if (!$canvas instanceof \GdImage) {
            throw new \RuntimeException('Interner Fehler beim Anlegen der Bildflaeche.');
        }

        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefilledrectangle($canvas, 0, 0, $width, $height, $transparent);
        }

        return $canvas;
    }

    private function encodeWebp(\GdImage $canvas, int $quality): string
    {
        ob_start();
        $ok = imagewebp($canvas, null, $quality);
        $bytes = ob_get_clean();

        if (!$ok || !is_string($bytes) || strlen($bytes) < 12 || !str_starts_with($bytes, 'RIFF') || substr($bytes, 8, 4) !== 'WEBP') {
            throw new \RuntimeException('Das Profilbild konnte nicht als WebP kodiert werden.');
        }

        return $bytes;
    }

    private function readUint16Le(string $bytes, int $offset): int
    {
        $unpacked = unpack('vvalue', substr($bytes, $offset, 2));
        if ($unpacked === false || !isset($unpacked['value']) || !is_int($unpacked['value'])) {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei ist beschaedigt.');
        }

        return $unpacked['value'];
    }

    private function readUint32Le(string $bytes, int $offset): int
    {
        $unpacked = unpack('Vvalue', substr($bytes, $offset, 4));
        if ($unpacked === false || !isset($unpacked['value']) || !is_int($unpacked['value'])) {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei ist beschaedigt.');
        }

        return $unpacked['value'];
    }

    private function readUint32Be(string $bytes, int $offset): int
    {
        $unpacked = unpack('Nvalue', substr($bytes, $offset, 4));
        if ($unpacked === false || !isset($unpacked['value']) || !is_int($unpacked['value'])) {
            throw new \InvalidArgumentException('Die hochgeladene Bilddatei ist beschaedigt.');
        }

        return $unpacked['value'];
    }

    private function readInt32Le(string $bytes, int $offset): int
    {
        $unsigned = $this->readUint32Le($bytes, $offset);

        return $unsigned >= 0x80000000 ? ($unsigned - 0x100000000) : $unsigned;
    }
}
