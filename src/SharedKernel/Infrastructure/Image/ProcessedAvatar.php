<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Image;

final readonly class ProcessedAvatar
{
    public int $sizeBytes;

    public function __construct(
        public string $bytes,
        public int $width,
        public int $height,
        public string $mimeType = 'image/webp',
        public string $extension = 'webp',
    ) {
        $this->sizeBytes = strlen($bytes);
    }
}
