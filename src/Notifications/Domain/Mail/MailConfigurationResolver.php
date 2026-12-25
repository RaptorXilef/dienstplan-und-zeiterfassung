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
        bool $tenantFallbackAllowed = false,
        bool $isSystemLevelMail = false,
    ): ?MailConfigurationSnapshot {
        if ($isSystemLevelMail) {
            return ($globalConfig !== null && $globalConfig->isActive) ? $globalConfig : null;
        }

        if ($facilityConfig !== null && $facilityConfig->isActive) {
            return $facilityConfig;
        }

        if ($carrierConfig !== null && $carrierConfig->isActive) {
            return $carrierConfig;
        }

        if ($globalFallbackAllowed && $tenantFallbackAllowed && $globalConfig !== null && $globalConfig->isActive) {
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
        bool $tenantFallbackAllowed = false,
        bool $isSystemLevelMail = false,
    ): EffectiveMailConfigStatus {
        $resolved = $this->resolve(
            facilityConfig: $facilityConfig,
            carrierConfig: $carrierConfig,
            globalConfig: $globalConfig,
            globalFallbackAllowed: $globalFallbackAllowed,
            tenantFallbackAllowed: $tenantFallbackAllowed,
            isSystemLevelMail: $isSystemLevelMail,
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
                tenantFallbackAllowed: $tenantFallbackAllowed,
            );
        }

        $sourceLabel = match ($resolved->scopeType) {
            MailScopeType::Facility => 'Eigener Einrichtungs-Ausgang',
            MailScopeType::Carrier => $carrierName !== null && trim($carrierName) !== ''
                ? sprintf('Traeger "%s"', trim($carrierName))
                : 'Traeger-Ausgang',
            MailScopeType::GlobalFallback => $isSystemLevelMail
                ? 'System-E-Mail-Ausgang'
                : 'Globaler System-Fallback',
        };

        return new EffectiveMailConfigStatus(
            enabled: true,
            effectiveScope: $resolved->scopeType,
            driver: $resolved->driver,
            fromEmail: $resolved->fromEmail,
            triggers: $resolved->triggers,
            globalFallbackAllowed: $globalFallbackAllowed,
            sourceLabel: $sourceLabel,
            tenantFallbackAllowed: $tenantFallbackAllowed,
        );
    }

    /**
     * Resolves the status displayed on the SuperAdmin global mail settings page (/admin/mail-settings).
     *
     * Unlike carrier/facility resolution (which treats globalFallbackAllowed=false as disabled for tenants),
     * the global configuration itself is active whenever globalConfig->isActive is true, while explicitly
     * reporting whether carrier/facility fallback is allowed or locked.
     */
    public function resolveGlobalPageStatus(
        ?MailConfigurationSnapshot $globalConfig,
        bool $globalFallbackAllowed,
    ): EffectiveMailConfigStatus {
        if ($globalConfig === null || !$globalConfig->isActive) {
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

        $sourceLabel = $globalFallbackAllowed
            ? 'Globaler System-Fallback'
            : 'Globaler E-Mail-Ausgang (Fallback fuer Traeger/Einrichtungen gesperrt)';

        return new EffectiveMailConfigStatus(
            enabled: true,
            effectiveScope: MailScopeType::GlobalFallback,
            driver: $globalConfig->driver,
            fromEmail: $globalConfig->fromEmail,
            triggers: $globalConfig->triggers,
            globalFallbackAllowed: $globalFallbackAllowed,
            sourceLabel: $sourceLabel,
        );
    }
}
