<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence;

use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\IdleTimeoutSettingsDto;
use App\Contracts\Security\SystemIdleTimeoutSettingsProviderInterface;
use App\Identity\Application\Port\SystemSecuritySettingsRepositoryInterface;

final readonly class DoctrineSystemIdleTimeoutSettingsProvider implements SystemIdleTimeoutSettingsProviderInterface
{
    public function __construct(
        private SystemSecuritySettingsRepositoryInterface $settingsRepository,
    ) {
    }

    public function getSettings(): IdleTimeoutSettingsDto
    {
        try {
            return $this->settingsRepository->get()->getIdleTimeoutSettings();
        } catch (\Throwable) {
            return IdleTimeoutPolicy::defaultSettings();
        }
    }
}
