<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\Contracts\Security\AuthenticatedActorInterface;

final readonly class EncryptLegacyDatabaseFieldsCommand
{
    public function __construct(
        public ?AuthenticatedActorInterface $actor = null,
        public bool $dryRun = false,
        public string $source = 'browser',
    ) {
    }
}
