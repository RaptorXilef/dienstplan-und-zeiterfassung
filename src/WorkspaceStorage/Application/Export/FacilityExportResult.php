<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Application\Export;

use App\SharedKernel\Domain\Security\ExportPasswordSource;
use App\SharedKernel\Domain\Security\FacilityExportMode;

final readonly class FacilityExportResult
{
    /**
     * @param array<string, mixed> $scopeMetadata
     */
    public function __construct(
        public string $zipBinary,
        public string $filename,
        public FacilityExportMode $mode,
        public ExportPasswordSource $passwordSource,
        public array $scopeMetadata,
    ) {
    }
}
