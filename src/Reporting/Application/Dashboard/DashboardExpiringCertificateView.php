<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

final readonly class DashboardExpiringCertificateView
{
    public function __construct(
        public string $staffId,
        public string $staffDisplayName,
        public string $roleLabel,
        public string $validUntilIso,
        public string $validUntilLabel,
        public bool $isExpired,
    ) {
    }
}
