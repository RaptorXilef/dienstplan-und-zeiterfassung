<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Image;

final readonly class ProcessedSignatureImage
{
    public function __construct(
        public string $bytes,
        public int $width,
        public int $height,
        public string $mimeType = 'image/png',
        public string $extension = 'png',
    ) {
    }
}
