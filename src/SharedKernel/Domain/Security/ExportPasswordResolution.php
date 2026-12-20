<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain\Security;

final readonly class ExportPasswordResolution
{
    public function __construct(
        public string $password,
        public ExportPasswordSource $source,
    ) {
    }
}
