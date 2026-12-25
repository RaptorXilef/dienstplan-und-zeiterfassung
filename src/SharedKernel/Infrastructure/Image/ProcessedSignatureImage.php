<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Image;

final readonly class ProcessedSignatureImage
{
    public int $sizeBytes;

    public function __construct(
        public string $bytes,
        public int $width,
        public int $height,
        public string $mimeType = 'image/png',
        public string $extension = 'png',
    ) {
        $this->sizeBytes = strlen($bytes);
    }
}
