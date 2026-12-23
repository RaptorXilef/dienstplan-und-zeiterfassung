<?php

declare(strict_types=1);

namespace App\Contracts\Security;

final readonly class IdleTimeoutViewContext
{
    public function __construct(
        public string $scope,
        public ?string $facilityId,
        public string $statusUrl,
        public string $keepaliveUrl,
        public string $keepaliveCsrfToken,
        public string $logoutUrl,
        public string $logoutCsrfFieldName,
        public string $logoutCsrfToken,
        public string $redirectUrl,
        public int $expiresAtMs,
        public int $serverNowMs,
        public int $timeoutSeconds,
        public int $warningSeconds,
    ) {
    }
}
