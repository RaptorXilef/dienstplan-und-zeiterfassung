<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

enum DeployMaintenanceSource: string
{
    case Api = 'api';
    case Browser = 'browser';
}
