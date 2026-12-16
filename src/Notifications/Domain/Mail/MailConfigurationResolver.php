<?php

declare(strict_types=1);

namespace App\Notifications\Domain\Mail;

use App\Contracts\Notifications\EffectiveMailConfigStatus;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;

final readonly class MailConfigurationResolver
{
    public function resolve(
        ?MailConfigurationSnapshot $facilityConfig,
        ?MailConfigurationSnapshot $carrierConfig,
        ?MailConfigurationSnapshot $globalConfig,
        bool $globalFallbackAllowed,
    ): ?MailConfigurationSnapshot {
        if ($facilityConfig !== null && $facilityConfig->isActive) {
            return $facilityConfig;
        }

        if ($carrierConfig !== null && $carrierConfig->isActive) {
            return $carrierConfig;
        }

        if ($globalFallbackAllowed && $globalConfig !== null && $globalConfig->isActive) {
            return $globalConfig;
        }

        return null;
    }

    public function resolveStatus(
        ?MailConfigurationSnapshot $facilityConfig,
        ?MailConfigurationSnapshot $carrierConfig,
        ?MailConfigurationSnapshot $globalConfig,
        bool $globalFallbackAllowed,
        ?string $carrierName = null,
    ): EffectiveMailConfigStatus {
        $resolved = $this->resolve(
            facilityConfig: $facilityConfig,
            carrierConfig: $carrierConfig,
            globalConfig: $globalConfig,
            globalFallbackAllowed: $globalFallbackAllowed,
        );

        if ($resolved === null) {
            return new EffectiveMailConfigStatus(
                enabled: false,
                effectiveScope: null,
                driver: null,
                fromEmail: null,
                triggers: MailTriggerSettings::allDisabled(),
                globalFallbackAllowed: $globalFallbackAllowed,
                sourceLabel: null,
            );
        }

        $sourceLabel = match ($resolved->scopeType) {
            MailScopeType::Facility => 'Eigener Einrichtungs-Ausgang',
            MailScopeType::Carrier => $carrierName !== null && trim($carrierName) !== ''
                ? sprintf('Traeger "%s"', trim($carrierName))
                : 'Traeger-Ausgang',
            MailScopeType::GlobalFallback => 'Globaler System-Fallback',
        };

        return new EffectiveMailConfigStatus(
            enabled: true,
            effectiveScope: $resolved->scopeType,
            driver: $resolved->driver,
            fromEmail: $resolved->fromEmail,
            triggers: $resolved->triggers,
            globalFallbackAllowed: $globalFallbackAllowed,
            sourceLabel: $sourceLabel,
        );
    }
}
