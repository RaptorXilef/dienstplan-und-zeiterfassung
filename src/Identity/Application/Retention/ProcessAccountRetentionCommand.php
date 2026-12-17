<?php

declare(strict_types=1);

namespace App\Identity\Application\Retention;

use App\Contracts\Security\AuthenticatedActorInterface;

final readonly class ProcessAccountRetentionCommand
{
    public function __construct(
        public bool $dryRun = false,
        public string $source = 'cron_api',
        public ?AuthenticatedActorInterface $actor = null,
        public ?string $clientIp = null,
    ) {
    }
}
