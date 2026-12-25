<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\MailTriggerType;
use App\Notifications\Domain\Mail\MailConfigurationResolver;
use App\Notifications\Domain\Mail\MailConfigurationSnapshot;
use App\Notifications\Domain\Mail\MailTransportSettings;
use PHPUnit\Framework\TestCase;

final class MailConfigurationResolverTest extends TestCase
{
    private MailConfigurationResolver $resolver;

    protected function setUp(): void
    {
        $this->resolver = new MailConfigurationResolver();
    }

    public function testActiveFacilityOverridesCarrierAndGlobal(): void
    {
        $facility = $this->snapshot(MailScopeType::Facility, true, MailDriverType::ResendApi, 'kita@example.org');
        $carrier = $this->snapshot(MailScopeType::Carrier, true, MailDriverType::MicrosoftGraph, 'carrier@example.org');
        $global = $this->snapshot(MailScopeType::GlobalFallback, true, MailDriverType::Smtp, 'global@example.org');

        $resolved = $this->resolver->resolve($facility, $carrier, $global, true, tenantFallbackAllowed: true);
        self::assertNotNull($resolved);
        self::assertSame(MailScopeType::Facility, $resolved->scopeType);
        self::assertSame(MailDriverType::ResendApi, $resolved->driver);

        $status = $this->resolver->resolveStatus($facility, $carrier, $global, true, 'Traeger Nord', tenantFallbackAllowed: true);
        self::assertTrue($status->enabled);
        self::assertSame(MailScopeType::Facility, $status->effectiveScope);
        self::assertSame('kita@example.org', $status->fromEmail);
        self::assertTrue($status->triggers->isEnabled(MailTriggerType::Notifications));
    }

    public function testInactiveOrMissingFacilityFallsBackToCarrier(): void
    {
        $inactiveFacility = $this->snapshot(MailScopeType::Facility, false, MailDriverType::ResendApi, 'kita@example.org');
        $carrier = $this->snapshot(MailScopeType::Carrier, true, MailDriverType::BrevoApi, 'carrier@example.org');
        $global = $this->snapshot(MailScopeType::GlobalFallback, true, MailDriverType::Smtp, 'global@example.org');

        $resolvedWithInactive = $this->resolver->resolve($inactiveFacility, $carrier, $global, true, tenantFallbackAllowed: true);
        self::assertNotNull($resolvedWithInactive);
        self::assertSame(MailScopeType::Carrier, $resolvedWithInactive->scopeType);

        $resolvedWithNull = $this->resolver->resolve(null, $carrier, $global, false, tenantFallbackAllowed: false);
        self::assertNotNull($resolvedWithNull);
        self::assertSame(MailScopeType::Carrier, $resolvedWithNull->scopeType);
        self::assertSame(MailDriverType::BrevoApi, $resolvedWithNull->driver);
    }

    public function testMissingCarrierFallsBackToGlobalOnlyWhenBothGlobalAndTenantFallbackAreAllowed(): void
    {
        $global = $this->snapshot(MailScopeType::GlobalFallback, true, MailDriverType::Smtp, 'global@example.org');

        // Global ON + Tenant OFF -> blocked (null)
        self::assertNull($this->resolver->resolve(null, null, $global, globalFallbackAllowed: true, tenantFallbackAllowed: false));
        $statusTenantBlocked = $this->resolver->resolveStatus(null, null, $global, globalFallbackAllowed: true, tenantFallbackAllowed: false);
        self::assertFalse($statusTenantBlocked->enabled);
        self::assertTrue($statusTenantBlocked->globalFallbackAllowed);
        self::assertFalse($statusTenantBlocked->tenantFallbackAllowed);

        // Global OFF + Tenant ON -> blocked (null)
        self::assertNull($this->resolver->resolve(null, null, $global, globalFallbackAllowed: false, tenantFallbackAllowed: true));

        // Global ON + Tenant ON -> GlobalFallback
        $resolvedAllowed = $this->resolver->resolve(null, null, $global, globalFallbackAllowed: true, tenantFallbackAllowed: true);
        self::assertNotNull($resolvedAllowed);
        self::assertSame(MailScopeType::GlobalFallback, $resolvedAllowed->scopeType);
        self::assertSame('global@example.org', $resolvedAllowed->fromEmail);

        $statusAllowed = $this->resolver->resolveStatus(null, null, $global, globalFallbackAllowed: true, tenantFallbackAllowed: true);
        self::assertTrue($statusAllowed->enabled);
        self::assertTrue($statusAllowed->globalFallbackAllowed);
        self::assertTrue($statusAllowed->tenantFallbackAllowed);
        self::assertSame(MailScopeType::GlobalFallback, $statusAllowed->effectiveScope);
    }

    public function testDisabledGlobalFallbackPreventsTenantFallbackButAllowsSystemLevelMail(): void
    {
        $inactiveCarrier = $this->snapshot(MailScopeType::Carrier, false, MailDriverType::BrevoApi, 'carrier@example.org');
        $activeGlobal = $this->snapshot(MailScopeType::GlobalFallback, true, MailDriverType::Smtp, 'global@example.org');

        $resolved = $this->resolver->resolve(null, $inactiveCarrier, $activeGlobal, globalFallbackAllowed: false, tenantFallbackAllowed: true);
        self::assertNull($resolved);

        $status = $this->resolver->resolveStatus(null, $inactiveCarrier, $activeGlobal, globalFallbackAllowed: false, tenantFallbackAllowed: true);
        self::assertFalse($status->enabled);
        self::assertNull($status->effectiveScope);
        self::assertNull($status->driver);
        self::assertFalse($status->globalFallbackAllowed);
        self::assertFalse($status->triggers->isEnabled(MailTriggerType::Notifications));

        // System-level mail STILL resolves directly to active global config even when globalFallbackAllowed=false
        $resolvedSystem = $this->resolver->resolve(null, $inactiveCarrier, $activeGlobal, globalFallbackAllowed: false, tenantFallbackAllowed: false, isSystemLevelMail: true);
        self::assertNotNull($resolvedSystem);
        self::assertSame(MailScopeType::GlobalFallback, $resolvedSystem->scopeType);
        self::assertSame('global@example.org', $resolvedSystem->fromEmail);

        $statusSystem = $this->resolver->resolveStatus(null, $inactiveCarrier, $activeGlobal, globalFallbackAllowed: false, tenantFallbackAllowed: false, isSystemLevelMail: true);
        self::assertTrue($statusSystem->enabled);
        self::assertSame(MailScopeType::GlobalFallback, $statusSystem->effectiveScope);
    }

    private function snapshot(
        MailScopeType $scopeType,
        bool $isActive,
        MailDriverType $driver,
        string $fromEmail,
    ): MailConfigurationSnapshot {
        return new MailConfigurationSnapshot(
            scopeType: $scopeType,
            scopeTargetId: $scopeType === MailScopeType::GlobalFallback ? null : '019b1000-0000-7000-8000-000000000001',
            isActive: $isActive,
            globalFallbackAllowed: false,
            driver: $driver,
            fromEmail: $fromEmail,
            fromName: 'Dienstplan Test',
            replyToEmail: null,
            settings: new MailTransportSettings(smtpHost: 'smtp.example.org', smtpPort: 587),
            triggers: new MailTriggerSettings(notifications: true),
        );
    }
}
