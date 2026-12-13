<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

interface ApplicationCacheClearerInterface
{
    public function clear(): CacheClearResult;
}
