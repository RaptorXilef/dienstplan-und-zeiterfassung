<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Infrastructure\Persistence\Entity\SystemSecuritySettingsEntity;

interface SystemSecuritySettingsRepositoryInterface
{
    public function get(): SystemSecuritySettingsEntity;

    public function save(SystemSecuritySettingsEntity $settings): void;
}
