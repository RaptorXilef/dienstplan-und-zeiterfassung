<?php

declare(strict_types=1);

namespace App\Reporting\Application\Signature;

final readonly class TimesheetSnapshotResult
{
    public function __construct(
        public string $version,
        public string $canonicalJson,
        public string $sha256Hash,
    ) {
    }
}
