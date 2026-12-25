<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Application\Export;

final readonly class FacilityExportResult
{
    public function __construct(
        public string $zipBinary,
        public string $filename,
    ) {
    }
}
