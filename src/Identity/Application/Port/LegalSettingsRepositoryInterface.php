<?php

declare(strict_types=1);

namespace App\Identity\Application\Port;

use App\Identity\Infrastructure\Persistence\Entity\LegalSettingsEntity;

interface LegalSettingsRepositoryInterface
{
    public function get(): LegalSettingsEntity;

    public function save(LegalSettingsEntity $settings): void;
}
