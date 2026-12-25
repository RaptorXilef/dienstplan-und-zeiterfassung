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

    public function shortHash(): string
    {
        return substr($this->sha256Hash, 0, 12);
    }
}
