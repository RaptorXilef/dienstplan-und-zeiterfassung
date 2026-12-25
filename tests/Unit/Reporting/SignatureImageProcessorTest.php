<?php

declare(strict_types=1);

namespace App\Tests\Unit\Reporting;

use App\SharedKernel\Infrastructure\Image\SignatureImageProcessor;
use PHPUnit\Framework\TestCase;

final class SignatureImageProcessorTest extends TestCase
{
    private SignatureImageProcessor $processor;

    protected function setUp(): void
    {
        $this->processor = new SignatureImageProcessor();
    }

    public function testProcessesValidDrawnPngPreservingAlphaAndDownscalingToMax600x200(): void
    {
        $rawPng = $this->createPngBytes(1200, 400, drawStroke: true, opaqueWhiteBackground: false);
        $dataUri = 'data:image/png;base64,'.base64_encode($rawPng);

        $processed = $this->processor->processDataUri($dataUri);

        self::assertSame('image/png', $processed->mimeType);
        self::assertSame('png', $processed->extension);
        self::assertSame(600, $processed->width);
        self::assertSame(200, $processed->height);
        self::assertStringStartsWith("\x89PNG\r\n\x1A\n", $processed->bytes);

        $decoded = imagecreatefromstring($processed->bytes);
        self::assertInstanceOf(\GdImage::class, $decoded);
        self::assertSame(600, imagesx($decoded));
        self::assertSame(200, imagesy($decoded));

        // Top-left corner stays transparent (alpha == 127)
        $cornerRgba = imagecolorat($decoded, 0, 0);
        self::assertIsInt($cornerRgba);
        self::assertSame(127, ($cornerRgba >> 24) & 0x7F);
    }

    public function testRejectsBlankTransparentCanvas(): void
    {
        $blankPng = $this->createPngBytes(400, 150, drawStroke: false, opaqueWhiteBackground: false);
        $dataUri = 'data:image/png;base64,'.base64_encode($blankPng);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('leer');

        $this->processor->processDataUri($dataUri);
    }

    public function testRejectsBlankOpaqueWhiteCanvas(): void
    {
        $whitePng = $this->createPngBytes(400, 150, drawStroke: false, opaqueWhiteBackground: true);
        $dataUri = 'data:image/png;base64,'.base64_encode($whitePng);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('leer');

        $this->processor->processDataUri($dataUri);
    }

    public function testRejectsSvgAndHtmlAndPhpPayloads(): void
    {
        $payloads = [
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>',
            '<?php echo "owned"; ?>',
        ];

        foreach ($payloads as $payload) {
            $dataUri = 'data:image/png;base64,'.base64_encode($payload);

            try {
                $this->processor->processDataUri($dataUri);
                self::fail('Expected InvalidArgumentException for payload: '.$payload);
            } catch (\InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }

    public function testRejectsOversizedPayloadOver256KiB(): void
    {
        $oversized = "\x89PNG\r\n\x1A\n".str_repeat('A', SignatureImageProcessor::MAX_RAW_BYTES + 1024);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('256 KB');

        $this->processor->processRawPng($oversized);
    }

    public function testRejectsCorruptBase64AndWrongPrefix(): void
    {
        try {
            $this->processor->processDataUri('data:image/svg+xml;base64,PHN2Zz48L3N2Zz4=');
            self::fail('Expected wrong prefix rejection.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('PNG-Daten-URI', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Base64');
        $this->processor->processDataUri('data:image/png;base64,!!!not-valid-base64!!!');
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function createPngBytes(int $width, int $height, bool $drawStroke, bool $opaqueWhiteBackground): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertInstanceOf(\GdImage::class, $image);

        imagealphablending($image, false);
        imagesavealpha($image, true);

        if ($opaqueWhiteBackground) {
            $bg = imagecolorallocate($image, 255, 255, 255);
        } else {
            $bg = imagecolorallocatealpha($image, 0, 0, 0, 127);
        }
        self::assertIsInt($bg);
        imagefilledrectangle($image, 0, 0, $width, $height, $bg);

        if ($drawStroke) {
            imagealphablending($image, true);
            $ink = imagecolorallocatealpha($image, 15, 23, 42, 0);
            self::assertIsInt($ink);
            imagesetthickness($image, 4);
            imageline($image, 40, (int) ($height / 2), $width - 40, (int) ($height / 2), $ink);
        }

        ob_start();
        imagepng($image, null, 6);
        $bytes = ob_get_clean();
        self::assertIsString($bytes);

        return $bytes;
    }
}
