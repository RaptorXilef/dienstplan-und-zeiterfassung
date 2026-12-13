<?php

declare(strict_types=1);

namespace App\Identity\Application\SecuritySettings;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SystemSecuritySettingsRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\SystemSecuritySettingsEntity;

final readonly class UpdateSystemSecuritySettingsHandler
{
    public function __construct(
        private SystemSecuritySettingsRepositoryInterface $settingsRepository,
        private SecurityAuditLogger $auditLogger,
    ) {
    }

    public function handle(UpdateSystemSecuritySettingsCommand $command): SystemSecuritySettingsEntity
    {
        $settings = $this->settingsRepository->get();
        $previousConfig = $settings->getDefaultTotpConfig();
        $previousOverride = $settings->isAllowUserTotpOverride();

        $settings->update(
            defaultTotpConfig: $command->defaultTotpConfig,
            allowUserTotpOverride: $command->allowUserTotpOverride,
        );
        $this->settingsRepository->save($settings);

        $this->auditLogger->record(
            actor: $command->actor,
            action: SecurityAuditAction::SystemSecuritySettingsUpdated,
            targetType: 'system_security_settings',
            targetId: $settings->getId(),
            metadata: [
                'previous' => [
                    'default_totp_algorithm' => $previousConfig->algorithm->value,
                    'default_totp_digits' => $previousConfig->digits,
                    'default_totp_period' => $previousConfig->period,
                    'allow_user_totp_override' => $previousOverride,
                ],
                'current' => [
                    'default_totp_algorithm' => $command->defaultTotpConfig->algorithm->value,
                    'default_totp_digits' => $command->defaultTotpConfig->digits,
                    'default_totp_period' => $command->defaultTotpConfig->period,
                    'allow_user_totp_override' => $command->allowUserTotpOverride,
                ],
            ],
        );

        return $settings;
    }
}
