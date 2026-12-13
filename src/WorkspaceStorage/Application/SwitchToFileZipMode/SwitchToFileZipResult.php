<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Application\SwitchToFileZipMode;

final readonly class SwitchToFileZipResult
{
    public function __construct(
        public string $zipBinary,
        public string $filename,
        public bool $databasePurged,
    ) {
    }
}
