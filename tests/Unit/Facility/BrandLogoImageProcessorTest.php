<?php

declare(strict_types=1);

namespace App\Tests\Unit\Facility;

use App\SharedKernel\Infrastructure\Image\BrandLogoImageProcessor;
use PHPUnit\Framework\TestCase;

final class BrandLogoImageProcessorTest extends TestCase
{
    public function testProcessesValidTransparentPngAndPreservesAlphaChannel(): void
    {
        $pngBytes = $this->createTransparentPngBytes(180, 90);
        $processor = new BrandLogoImageProcessor();

        $processed = $processor->process($pngBytes);

        self::assertSame('image/png', $processed->mimeType);
        self::assertSame('png', $processed->extension);
        self::assertSame(180, $processed->width);
        self::assertSame(90, $processed->height);
        self::assertStringStartsWith("\x89PNG\r\n\x1A\n", $processed->bytes);

        $decoded = imagecreatefromstring($processed->bytes);
        self::assertInstanceOf(\GdImage::class, $decoded);

        // Top-left pixel must remain fully transparent (GD alpha = 127)
        $cornerColor = imagecolorat($decoded, 2, 2);
        self::assertIsInt($cornerColor);
        $cornerRgba = imagecolorsforindex($decoded, $cornerColor);
        self::assertSame(127, $cornerRgba['alpha']);

        // Center pixel must remain opaque (GD alpha = 0)
        $centerColor = imagecolorat($decoded, 90, 45);
        self::assertIsInt($centerColor);
        $centerRgba = imagecolorsforindex($decoded, $centerColor);
        self::assertSame(0, $centerRgba['alpha']);
    }

    public function testProcessesValidTransparentWebpAndReencodesToCanonicalTransparentPng(): void
    {
        if (!function_exists('imagewebp') || !function_exists('imagecreatefromwebp')) {
            self::markTestSkipped('PHP GD WebP support is not enabled in this runtime.');
        }

        $webpBytes = $this->createTransparentWebpBytes(200, 100);
        $processor = new BrandLogoImageProcessor();

        $processed = $processor->process($webpBytes);

        self::assertSame('image/png', $processed->mimeType);
        self::assertSame('png', $processed->extension);
        self::assertSame(200, $processed->width);
        self::assertSame(100, $processed->height);
        self::assertStringStartsWith("\x89PNG\r\n\x1A\n", $processed->bytes);

        $decoded = imagecreatefromstring($processed->bytes);
        self::assertInstanceOf(\GdImage::class, $decoded);

        $cornerColor = imagecolorat($decoded, 2, 2);
        self::assertIsInt($cornerColor);
        $cornerRgba = imagecolorsforindex($decoded, $cornerColor);
        self::assertGreaterThanOrEqual(120, $cornerRgba['alpha']);

        $centerColor = imagecolorat($decoded, 100, 50);
        self::assertIsInt($centerColor);
        $centerRgba = imagecolorsforindex($decoded, $centerColor);
        self::assertSame(0, $centerRgba['alpha']);
    }

    public function testDownscalesOversizedLogoProportionallyWithinBoundingBox(): void
    {
        $pngBytes = $this->createTransparentPngBytes(1600, 800);
        $processor = new BrandLogoImageProcessor();

        $processed = $processor->process($pngBytes);

        // 1600x800 (2:1) constrained by 600x240 -> height dominates -> 480x240
        self::assertSame(480, $processed->width);
        self::assertSame(240, $processed->height);
        self::assertLessThanOrEqual(BrandLogoImageProcessor::MAX_TARGET_WIDTH_PX, $processed->width);
        self::assertLessThanOrEqual(BrandLogoImageProcessor::MAX_TARGET_HEIGHT_PX, $processed->height);
    }

    public function testRejectsRawSvgPayload(): void
    {
        $processor = new BrandLogoImageProcessor();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SVG');

        $processor->process('<svg xmlns="http://www.w3.org/2000/svg" width="120" height="120"><script>alert(1)</script></svg>');
    }

    public function testRejectsXmlPrefixedSvgPayload(): void
    {
        $processor = new BrandLogoImageProcessor();

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('SVG');

        $processor->process("<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<svg xmlns=\"http://www.w3.org/2000/svg\"></svg>");
    }

    public function testRejectsHtmlAndPhpPolyglotPayload(): void
    {
        $processor = new BrandLogoImageProcessor();

        $this->expectException(\InvalidArgumentException::class);

        $processor->process('<?php echo "pwned"; ?><html><body><script>alert(1)</script></body></html>');
    }

    public function testRejectsJpegAndGifFormats(): void
    {
        $processor = new BrandLogoImageProcessor();

        $canvas = imagecreatetruecolor(100, 100);
        self::assertInstanceOf(\GdImage::class, $canvas);

        ob_start();
        imagejpeg($canvas, null, 85);
        $jpegBytes = (string) ob_get_clean();

        try {
            $processor->process($jpegBytes);
            self::fail('Expected JPEG to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('PNG', $exception->getMessage());
        }

        ob_start();
        imagegif($canvas);
        $gifBytes = (string) ob_get_clean();

        $this->expectException(\InvalidArgumentException::class);
        $processor->process($gifBytes);
    }

    public function testRejectsAnimatedWebpPayload(): void
    {
        $processor = new BrandLogoImageProcessor();

        // Minimal RIFF/WEBP header with VP8X chunk having animation flag bit (0x02) set
        $vp8xPayload = chr(0x02).str_repeat("\x00", 9);
        $animWebp = 'RIFF'.pack('V', 4 + 8 + strlen($vp8xPayload)).'WEBPVP8X'.pack('V', strlen($vp8xPayload)).$vp8xPayload;

        $this->expectException(\InvalidArgumentException::class);
        $processor->process($animWebp);
    }

    public function testRejectsEmptyOversizedCorruptAndOutOfBoundsDimensions(): void
    {
        $processor = new BrandLogoImageProcessor();

        // Empty
        try {
            $processor->process('');
            self::fail('Expected empty input to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('leer', $exception->getMessage());
        }

        // Oversized (> 2 MiB)
        try {
            $processor->process(str_repeat('A', BrandLogoImageProcessor::MAX_RAW_UPLOAD_BYTES + 1));
            self::fail('Expected oversized input to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('2 MB', $exception->getMessage());
        }

        // Corrupt bytes with PNG header
        try {
            $processor->process("\x89PNG\r\n\x1A\n".'corrupted-payload-bytes');
            self::fail('Expected corrupt PNG to be rejected.');
        } catch (\InvalidArgumentException) {
            // expected
        }

        // Too small (16x16 < 32x32)
        $tinyPng = $this->createTransparentPngBytes(16, 16);
        try {
            $processor->process($tinyPng);
            self::fail('Expected tiny logo to be rejected.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('zu klein', $exception->getMessage());
        }

        // Too large (2100x100 > 2048)
        $hugePng = $this->createTransparentPngBytes(2100, 100);
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('zu gross');
        $processor->process($hugePng);
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function createTransparentPngBytes(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        self::assertInstanceOf(\GdImage::class, $img);
        imagealphablending($img, false);
        imagesavealpha($img, true);

        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        self::assertIsInt($transparent);
        imagefilledrectangle($img, 0, 0, $width, $height, $transparent);

        $navy = imagecolorallocatealpha($img, 30, 58, 95, 0);
        self::assertIsInt($navy);
        imagefilledrectangle(
            $img,
            intdiv($width, 4),
            intdiv($height, 4),
            intdiv($width * 3, 4),
            intdiv($height * 3, 4),
            $navy,
        );

        ob_start();
        imagepng($img, null, 6);

        return (string) ob_get_clean();
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function createTransparentWebpBytes(int $width, int $height): string
    {
        $img = imagecreatetruecolor($width, $height);
        self::assertInstanceOf(\GdImage::class, $img);
        imagealphablending($img, false);
        imagesavealpha($img, true);

        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        self::assertIsInt($transparent);
        imagefilledrectangle($img, 0, 0, $width, $height, $transparent);

        $green = imagecolorallocatealpha($img, 47, 122, 90, 0);
        self::assertIsInt($green);
        imagefilledrectangle(
            $img,
            intdiv($width, 4),
            intdiv($height, 4),
            intdiv($width * 3, 4),
            intdiv($height * 3, 4),
            $green,
        );

        ob_start();
        imagewebp($img, null, 90);

        return (string) ob_get_clean();
    }
}
