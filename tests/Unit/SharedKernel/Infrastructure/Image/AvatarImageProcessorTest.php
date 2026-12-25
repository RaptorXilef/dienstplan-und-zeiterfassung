<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel\Infrastructure\Image;

use App\SharedKernel\Infrastructure\Image\AvatarImageProcessor;
use App\SharedKernel\Infrastructure\Image\ProcessedAvatar;
use PHPUnit\Framework\TestCase;

final class AvatarImageProcessorTest extends TestCase
{
    private AvatarImageProcessor $processor;

    protected function setUp(): void
    {
        $this->processor = new AvatarImageProcessor();
    }

    public function testConvertsJpegPngGifBmpWebpAndIcoToSquareWebp(): void
    {
        $samples = [
            'jpeg' => $this->createGdImageBytes('jpeg', 640, 480, false),
            'png_alpha' => $this->createGdImageBytes('png', 300, 200, true),
            'gif' => $this->createGdImageBytes('gif', 180, 240, false),
            'bmp' => $this->createUncompressedBmp(320, 200),
            'webp' => $this->createGdImageBytes('webp', 400, 400, true),
            'ico_png' => $this->createIcoWithEmbeddedPng(128, 128),
            'ico_dib32' => $this->createIcoWith32BitDib(32, 32),
        ];

        foreach ($samples as $label => $rawBytes) {
            $processed = $this->processor->process($rawBytes);

            $this->assertValidWebpAvatar($processed, $label);
            self::assertLessThanOrEqual(AvatarImageProcessor::TARGET_SIZE_PX, $processed->width, $label);
            self::assertSame($processed->width, $processed->height, $label);
        }
    }

    public function testPreservesAlphaTransparencyFromPngAndIco(): void
    {
        $pngBytes = $this->createGdImageBytes('png', 120, 120, true);
        $processed = $this->processor->process($pngBytes);

        $this->assertValidWebpAvatar($processed, 'png_alpha_preservation');

        $decoded = imagecreatefromstring($processed->bytes);
        self::assertInstanceOf(\GdImage::class, $decoded);

        // Top-left corner was left transparent in createGdImageBytes(..., true)
        $colorIndex = imagecolorat($decoded, 2, 2);
        self::assertIsInt($colorIndex);
        $rgba = imagecolorsforindex($decoded, $colorIndex);
        self::assertGreaterThan(100, $rgba['alpha'], 'Expected transparent corner pixel to remain transparent in WebP output.');
    }

    public function testAutomaticallyDownscalesAndCenterCropsOverTwoMegabyteRasterImageToCompactWebp(): void
    {
        // 2000 x 1500 x 3 bytes/pixel ~= 9.0 MB raw BMP (> 2.1 MB, <= 12 MB raw upload ceiling)
        $largeBmpBytes = $this->createUncompressedBmp(2000, 1500);
        self::assertGreaterThan(2_100_000, strlen($largeBmpBytes));
        self::assertLessThan(AvatarImageProcessor::MAX_RAW_UPLOAD_BYTES, strlen($largeBmpBytes));

        $processed = $this->processor->process($largeBmpBytes);

        $this->assertValidWebpAvatar($processed, 'large_2mb_plus_bmp');
        self::assertSame(AvatarImageProcessor::TARGET_SIZE_PX, $processed->width);
        self::assertSame(AvatarImageProcessor::TARGET_SIZE_PX, $processed->height);
        self::assertLessThanOrEqual(AvatarImageProcessor::MAX_OUTPUT_BYTES, $processed->sizeBytes);
    }

    public function testRejectsRawSvgPayloadsStrictly(): void
    {
        $svgPayloads = [
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"64\" height=\"64\"><circle cx=\"32\" cy=\"32\" r=\"30\"/></svg>",
            "   \xEF\xBB\xBF<!DOCTYPE svg PUBLIC \"-//W3C//DTD SVG 1.1//EN\"><svg><rect width=\"10\" height=\"10\"/></svg>",
        ];

        foreach ($svgPayloads as $svg) {
            try {
                $this->processor->process($svg);
                self::fail('Expected raw SVG payload to be rejected.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('SVG-Dateien', $exception->getMessage());
                self::assertStringContainsString('WebP', $exception->getMessage());
            }
        }
    }

    public function testRejectsNonImageTextPhpHtmlAndCorruptedBinaries(): void
    {
        $invalidPayloads = [
            'empty' => '',
            'php_script' => '<?php echo "owned"; ?>',
            'html_doc' => '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>',
            'plain_text' => 'This is definitely not a JPEG or WebP file.',
            'corrupted_png' => "\x89PNG\r\n\x1A\nnot-a-valid-png-body",
            'corrupted_jpeg' => "\xFF\xD8\xFF\xE0corrupt-jpeg-data",
            'corrupted_ico' => "\x00\x00\x01\x00\x01\x00\x10\x10\x00\x00\x01\x00\x20\x00\xFF\x00\x00\x00\x16\x00\x00\x00broken",
        ];

        foreach ($invalidPayloads as $label => $payload) {
            try {
                $this->processor->process($payload);
                self::fail(sprintf('Expected payload "%s" to be rejected.', $label));
            } catch (\InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function testRejectsUploadsExceedingRawTwelveMegabyteLimit(): void
    {
        $oversized = str_repeat('A', AvatarImageProcessor::MAX_RAW_UPLOAD_BYTES + 1);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('maximal 12 MB');

        $this->processor->process($oversized);
    }

    public function testRejectsDecompressionBombDimensionsBeforePixelAllocation(): void
    {
        // Minimal PNG header claiming 20000 x 20000 pixels (400 MP > 25 MP & > 8000 px limit)
        $ihdrData = pack('NNCCCCC', 20_000, 20_000, 8, 6, 0, 0, 0);
        $ihdrChunk = pack('N', 13).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
        $iendChunk = pack('N', 0).'IEND'.pack('N', crc32('IEND'));
        $fakeBombPng = "\x89PNG\r\n\x1A\n".$ihdrChunk.$iendChunk;

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Bildaufloesung ist zu gross');

        $this->processor->process($fakeBombPng);
    }

    private function assertValidWebpAvatar(ProcessedAvatar $processed, string $context): void
    {
        self::assertSame('image/webp', $processed->mimeType, $context);
        self::assertSame('webp', $processed->extension, $context);
        self::assertGreaterThan(12, $processed->sizeBytes, $context);
        self::assertLessThanOrEqual(AvatarImageProcessor::MAX_OUTPUT_BYTES, $processed->sizeBytes, $context);
        self::assertSame('RIFF', substr($processed->bytes, 0, 4), $context);
        self::assertSame('WEBP', substr($processed->bytes, 8, 4), $context);

        $info = getimagesizefromstring($processed->bytes);
        self::assertIsArray($info, $context);
        self::assertSame(\IMAGETYPE_WEBP, $info[2], $context);
        self::assertSame($processed->width, $info[0], $context);
        self::assertSame($processed->height, $info[1], $context);
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function createGdImageBytes(string $format, int $width, int $height, bool $withAlpha): string
    {
        $img = imagecreatetruecolor($width, $height);
        self::assertInstanceOf(\GdImage::class, $img);

        if ($withAlpha) {
            imagealphablending($img, false);
            imagesavealpha($img, true);
            $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
            self::assertIsInt($transparent);
            imagefilledrectangle($img, 0, 0, $width, $height, $transparent);

            $accent = imagecolorallocatealpha($img, 15, 118, 110, 0);
            self::assertIsInt($accent);
            imagefilledellipse($img, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), $accent);
        } else {
            $bg = imagecolorallocate($img, 240, 248, 255);
            $fg = imagecolorallocate($img, 15, 118, 110);
            self::assertIsInt($bg);
            self::assertIsInt($fg);
            imagefilledrectangle($img, 0, 0, $width, $height, $bg);
            imagefilledrectangle($img, 10, 10, max(12, $width - 10), max(12, $height - 10), $fg);
        }

        ob_start();
        $ok = match ($format) {
            'jpeg' => imagejpeg($img, null, 90),
            'png' => imagepng($img, null, 6),
            'gif' => imagegif($img),
            'webp' => imagewebp($img, null, 85),
            default => false,
        };
        $bytes = ob_get_clean();

        self::assertTrue($ok);
        self::assertIsString($bytes);
        self::assertNotSame('', $bytes);

        return $bytes;
    }

    private function createUncompressedBmp(int $width, int $height): string
    {
        $rowStride = intdiv(($width * 24) + 31, 32) * 4;
        $pixelArraySize = $rowStride * $height;
        $fileSize = 14 + 40 + $pixelArraySize;

        $fileHeader = 'BM'.pack('VvvV', $fileSize, 0, 0, 54);
        $dibHeader = pack('VVVvvVVVVVV', 40, $width, $height, 1, 24, 0, $pixelArraySize, 2835, 2835, 0, 0);

        $rowTemplate = '';
        for ($x = 0; $x < $width; ++$x) {
            $rowTemplate .= chr(($x * 7) & 0xFF).chr(($x * 13) & 0xFF).chr(($x * 29) & 0xFF);
        }
        $padding = str_repeat("\x00", $rowStride - ($width * 3));
        $rowBytes = $rowTemplate.$padding;

        return $fileHeader.$dibHeader.str_repeat($rowBytes, $height);
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function createIcoWithEmbeddedPng(int $width, int $height): string
    {
        $pngBytes = $this->createGdImageBytes('png', $width, $height, true);
        $iconDir = pack('vvv', 0, 1, 1);
        $wByte = $width >= 256 ? 0 : $width;
        $hByte = $height >= 256 ? 0 : $height;
        $entry = pack('CCCCvvVV', $wByte, $hByte, 0, 0, 1, 32, strlen($pngBytes), 22);

        return $iconDir.$entry.$pngBytes;
    }

    private function createIcoWith32BitDib(int $width, int $height): string
    {
        $dibHeader = pack('VVVvvVVVVVV', 40, $width, $height * 2, 1, 32, 0, $width * $height * 4, 0, 0, 0, 0);
        $xorPixels = str_repeat("\x6E\x76\x0F\xFF", $width * $height);
        $andRowStride = intdiv($width + 31, 32) * 4;
        $andMask = str_repeat("\x00", $andRowStride * $height);
        $dibPayload = $dibHeader.$xorPixels.$andMask;

        $iconDir = pack('vvv', 0, 1, 1);
        $entry = pack('CCCCvvVV', $width, $height, 0, 0, 1, 32, strlen($dibPayload), 22);

        return $iconDir.$entry.$dibPayload;
    }
}
