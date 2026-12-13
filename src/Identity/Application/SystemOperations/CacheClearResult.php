<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

final readonly class CacheClearResult
{
    /**
     * @param list<string> $clearedPools
     */
    public function __construct(
        public array $clearedPools,
        public int $removedFilesCount,
    ) {
    }
}
