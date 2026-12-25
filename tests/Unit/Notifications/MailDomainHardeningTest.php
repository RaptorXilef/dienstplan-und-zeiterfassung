<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Notifications\Domain\Mail\MailConfigurationResolver;
use App\Notifications\Domain\Mail\MailConfigurationSnapshot;
use App\Notifications\Domain\Mail\MailConfigurationValidator;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use PHPUnit\Framework\TestCase;

final class MailDomainHardeningTest extends TestCase
{
    public function testValidatorCoversAllDriversSsrfProtectionAndRateLimits(): void
    {
        $validator = new MailConfigurationValidator();

        // Invalid common headers
        $headerRes = $validator->validate(
            MailDriverType::Sendmail,
            'not-an-email',
            "Bad\r\nName",
            'bad-reply',
            new MailTransportSettings(),
            MailSecretCredentials::empty(),
        );
        self::assertFalse($headerRes->isValid());
        self::assertCount(3, $headerRes->errors);

        // SMTP missing password / missing username / invalid port / invalid encryption
        $smtpBad = $validator->validate(
            MailDriverType::Smtp,
            'noreply@example.org',
            'Kita Dienstplan',
            'reply@example.org',
            new MailTransportSettings(smtpHost: 'bad host', smtpPort: 70000, smtpEncryption: 'rot13', smtpUsername: 'user'),
            MailSecretCredentials::empty(),
        );
        self::assertFalse($smtpBad->isValid());
        self::assertCount(4, $smtpBad->errors);

        $smtpPassOnly = $validator->validate(
            MailDriverType::Smtp,
            'noreply@example.org',
            'Kita Dienstplan',
            null,
            new MailTransportSettings(smtpHost: 'smtp.example.org', smtpPort: 587, smtpEncryption: 'tls'),
            new MailSecretCredentials(smtpPassword: 'secret'),
        );
        self::assertFalse($smtpPassOnly->isValid());
        self::assertCount(1, $smtpPassOnly->errors);

        // SMTP OAuth2 missing fields & SSRF URL
        $oauthBad = $validator->validate(
            MailDriverType::SmtpOauth2,
            'noreply@example.org',
            'Kita Dienstplan',
            null,
            new MailTransportSettings(smtpHost: 'smtp.office365.com', smtpPort: 587, smtpEncryption: 'tls', oauthTokenUrl: 'http://127.0.0.1/token'),
            MailSecretCredentials::empty(),
        );
        self::assertFalse($oauthBad->isValid());
        self::assertCount(5, $oauthBad->errors);

        // Microsoft Graph validation
        $graphBad = $validator->validate(
            MailDriverType::MicrosoftGraph,
            'noreply@example.org',
            'Kita Dienstplan',
            null,
            new MailTransportSettings(oauthTenantId: 'bad tenant!', oauthTokenUrl: 'https://localhost/token', graphSenderUser: 'not-email'),
            MailSecretCredentials::empty(),
        );
        self::assertFalse($graphBad->isValid());
        self::assertGreaterThanOrEqual(4, count($graphBad->errors));

        $graphMissingBoth = $validator->validate(
            MailDriverType::MicrosoftGraph,
            'noreply@example.org',
            'Kita Dienstplan',
            null,
            new MailTransportSettings(oauthClientId: 'client-1'),
            new MailSecretCredentials(oauthClientSecret: 'secret-1'),
        );
        self::assertFalse($graphMissingBoth->isValid());

        // API key drivers
        $brevoMissing = $validator->validate(
            MailDriverType::BrevoApi,
            'noreply@example.org',
            'Kita Dienstplan',
            null,
            new MailTransportSettings(),
            MailSecretCredentials::empty(),
        );
        self::assertFalse($brevoMissing->isValid());
        self::assertTrue($validator->validate(
            MailDriverType::ResendApi,
            'noreply@example.org',
            'Kita Dienstplan',
            null,
            new MailTransportSettings(),
            new MailSecretCredentials(apiKey: 're_live_12345'),
        )->isValid());

        // SSRF URL checks
        self::assertTrue($validator->isSafeHttpsEndpointUrl('https://login.microsoftonline.com/tenant/oauth2/v2.0/token'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl(''));
        self::assertFalse($validator->isSafeHttpsEndpointUrl('http://login.microsoftonline.com/token'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl('https://user:pass@example.com/token'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl('https://localhost/token'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl('https://foo.localhost/token'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl('https://mail.local/token'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl('https://svc.internal/token'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl('https://127.0.0.1/token'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl('https://10.0.0.5/token'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl('https://169.254.169.254/latest'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl('https://intranet/token'));
        self::assertFalse($validator->isSafeHttpsEndpointUrl("https://example.com/\nfoo"));

        // Rate limits & custom cron validation
        $rateErrors = $validator->validateRateLimitsAndCustomCron(
            MailScopeType::Facility,
            rateLimitPerRun: 0,
            rateLimitPerHour: 200,
            rateLimitPerDay: 100,
            customCronEnabled: true,
            newCustomCronSecret: 'short secret',
            hasEffectiveCustomCronSecret: false,
        );
        self::assertCount(4, $rateErrors);

        $boundErrors = $validator->validateRateLimitsAndCustomCron(
            MailScopeType::Carrier,
            rateLimitPerRun: 501,
            rateLimitPerHour: 100001,
            rateLimitPerDay: 500001,
            customCronEnabled: false,
            newCustomCronSecret: null,
            hasEffectiveCustomCronSecret: false,
        );
        self::assertCount(3, $boundErrors);

        self::assertSame([], $validator->validateRateLimitsAndCustomCron(
            MailScopeType::Facility,
            rateLimitPerRun: 50,
            rateLimitPerHour: 100,
            rateLimitPerDay: 1000,
            customCronEnabled: true,
            newCustomCronSecret: str_repeat('a', 32),
            hasEffectiveCustomCronSecret: true,
        ));
    }

    public function testMailSecretCredentialsAndTransportSettingsRoundTripAndMerge(): void
    {
        $empty = MailSecretCredentials::empty();
        self::assertTrue($empty->isEmpty());
        self::assertSame([], $empty->nonEmptySecretValues());
        self::assertSame([
            'smtpPassword' => false,
            'oauthClientSecret' => false,
            'oauthRefreshToken' => false,
            'apiKey' => false,
        ], $empty->presenceFlags());

        $loaded = MailSecretCredentials::fromArray([
            'smtpPassword' => 'pw-1',
            'oauthClientSecret' => '',
            'oauthRefreshToken' => 123,
            'apiKey' => 'api-1',
        ]);
        self::assertFalse($loaded->isEmpty());
        self::assertSame(['pw-1', 'api-1'], $loaded->nonEmptySecretValues());
        self::assertSame([
            'smtpPassword' => 'pw-1',
            'oauthClientSecret' => null,
            'oauthRefreshToken' => null,
            'apiKey' => 'api-1',
        ], $loaded->toArray());

        $merged = $loaded->mergeWithInput(
            newSmtpPassword: null,
            clearSmtpPassword: true,
            newOauthClientSecret: 'cs-new',
            clearOauthClientSecret: false,
            newOauthRefreshToken: null,
            clearOauthRefreshToken: false,
            newApiKey: '',
            clearApiKey: false,
        );
        self::assertNull($merged->smtpPassword);
        self::assertSame('cs-new', $merged->oauthClientSecret);
        self::assertSame('api-1', $merged->apiKey);

        $settings = MailTransportSettings::fromArray([
            'smtpHost' => '  smtp.example.org  ',
            'smtpPort' => '587',
            'smtpEncryption' => '  SSL ',
            'smtpUsername' => '  ',
            'oauthTokenUrl' => 'https://example.org/token',
            'oauthTenantId' => 42,
            'oauthClientId' => 'cid',
            'oauthScope' => 'scope',
            'graphSenderUser' => 'sender@example.org',
        ]);
        self::assertSame('smtp.example.org', $settings->smtpHost);
        self::assertSame(587, $settings->smtpPort);
        self::assertSame('ssl', $settings->smtpEncryption);
        self::assertNull($settings->smtpUsername);
        self::assertNull($settings->oauthTenantId);
        self::assertSame('smtp.example.org', $settings->toArray()['smtpHost']);
    }

    public function testMailConfigurationResolverHandlesPrecedenceAndGlobalStatus(): void
    {
        $resolver = new MailConfigurationResolver();
        $facility = $this->makeSnapshot(MailScopeType::Facility, true);
        $carrier = $this->makeSnapshot(MailScopeType::Carrier, true);
        $global = $this->makeSnapshot(MailScopeType::GlobalFallback, true);
        $inactive = $this->makeSnapshot(MailScopeType::Facility, false);

        // System-level mail always uses global only
        self::assertSame($global, $resolver->resolve($facility, $carrier, $global, false, false, true));
        self::assertNull($resolver->resolve($facility, $carrier, $this->makeSnapshot(MailScopeType::GlobalFallback, false), true, true, true));

        // Precedence Facility > Carrier > Global (requires both globalFallbackAllowed && tenantFallbackAllowed)
        self::assertSame('Eigener Einrichtungs-Ausgang', $resolver->resolveStatus($facility, $carrier, $global, true, 'Traeger Nord', true)->sourceLabel);
        self::assertSame('Traeger "Traeger Nord"', $resolver->resolveStatus($inactive, $carrier, $global, true, 'Traeger Nord', true)->sourceLabel);
        self::assertSame('Traeger-Ausgang', $resolver->resolveStatus(null, $carrier, $global, true, '   ', true)->sourceLabel);
        self::assertSame('Globaler System-Fallback', $resolver->resolveStatus(null, null, $global, true, null, true)->sourceLabel);
        self::assertSame('System-E-Mail-Ausgang', $resolver->resolveStatus(null, null, $global, false, null, false, true)->sourceLabel);
        self::assertFalse($resolver->resolveStatus(null, null, $global, true, null, false)->enabled);

        // Global page status
        self::assertFalse($resolver->resolveGlobalPageStatus(null, true)->enabled);
        self::assertStringContainsString('gesperrt', (string) $resolver->resolveGlobalPageStatus($global, false)->sourceLabel);
        self::assertSame('Globaler System-Fallback', $resolver->resolveGlobalPageStatus($global, true)->sourceLabel);
    }

    private function makeSnapshot(MailScopeType $scope, bool $isActive): MailConfigurationSnapshot
    {
        return new MailConfigurationSnapshot(
            scopeType: $scope,
            scopeTargetId: null,
            isActive: $isActive,
            globalFallbackAllowed: true,
            driver: MailDriverType::Smtp,
            fromEmail: 'noreply@example.org',
            fromName: 'Kita',
            replyToEmail: null,
            settings: new MailTransportSettings(),
            triggers: MailTriggerSettings::allDisabled(),
        );
    }
}
