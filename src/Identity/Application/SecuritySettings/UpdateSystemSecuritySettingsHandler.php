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
        $previousIdle = $settings->getIdleTimeoutSettings();

        $settings->update(
            defaultTotpConfig: $command->defaultTotpConfig,
            allowUserTotpOverride: $command->allowUserTotpOverride,
            idleTimeoutSettings: $command->idleTimeoutSettings,
        );
        $this->settingsRepository->save($settings);

        $currentIdle = $settings->getIdleTimeoutSettings();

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
                    'idle_timeout_min_seconds' => $previousIdle->minSeconds,
                    'idle_timeout_max_seconds' => $previousIdle->maxSeconds,
                    'idle_timeout_default_seconds' => $previousIdle->normalDefaultSeconds,
                    'kiosk_idle_timeout_default_seconds' => $previousIdle->kioskDefaultSeconds,
                    'idle_warning_default_seconds' => $previousIdle->warningDefaultSeconds,
                ],
                'current' => [
                    'default_totp_algorithm' => $command->defaultTotpConfig->algorithm->value,
                    'default_totp_digits' => $command->defaultTotpConfig->digits,
                    'default_totp_period' => $command->defaultTotpConfig->period,
                    'allow_user_totp_override' => $command->allowUserTotpOverride,
                    'idle_timeout_min_seconds' => $currentIdle->minSeconds,
                    'idle_timeout_max_seconds' => $currentIdle->maxSeconds,
                    'idle_timeout_default_seconds' => $currentIdle->normalDefaultSeconds,
                    'kiosk_idle_timeout_default_seconds' => $currentIdle->kioskDefaultSeconds,
                    'idle_warning_default_seconds' => $currentIdle->warningDefaultSeconds,
                ],
            ],
        );

        return $settings;
    }
}
