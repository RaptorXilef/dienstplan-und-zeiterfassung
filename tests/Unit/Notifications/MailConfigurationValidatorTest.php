<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications;

use App\Contracts\Notifications\MailDriverType;
use App\Notifications\Domain\Mail\MailConfigurationValidator;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MailConfigurationValidatorTest extends TestCase
{
    private MailConfigurationValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new MailConfigurationValidator();
    }

    public function testValidSmtpConfigurationPasses(): void
    {
        $result = $this->validator->validate(
            driver: MailDriverType::Smtp,
            fromEmail: 'dienstplan@example.org',
            fromName: 'Kita Sonnenschein',
            replyToEmail: 'leitung@example.org',
            settings: new MailTransportSettings(
                smtpHost: 'smtp.example.org',
                smtpPort: 587,
                smtpEncryption: MailTransportSettings::ENCRYPTION_TLS,
                smtpUsername: 'dienstplan@example.org',
            ),
            secrets: new MailSecretCredentials(smtpPassword: 'super-secret-smtp-password'),
        );

        self::assertTrue($result->isValid(), implode('; ', $result->errors));
    }

    public function testSmtpRejectsMissingPasswordWhenUsernameIsProvidedAndInvalidPort(): void
    {
        $result = $this->validator->validate(
            driver: MailDriverType::Smtp,
            fromEmail: 'not-an-email',
            fromName: '',
            replyToEmail: 'bad-reply',
            settings: new MailTransportSettings(
                smtpHost: '',
                smtpPort: 70000,
                smtpEncryption: 'invalid',
                smtpUsername: 'user@example.org',
            ),
            secrets: MailSecretCredentials::empty(),
        );

        self::assertFalse($result->isValid());
        self::assertGreaterThanOrEqual(6, count($result->errors));
    }

    public function testValidSmtpOauth2PassesWithRefreshTokenOrScope(): void
    {
        $withRefresh = $this->validator->validate(
            driver: MailDriverType::SmtpOauth2,
            fromEmail: 'noreply@example.org',
            fromName: 'Traeger Nord',
            replyToEmail: null,
            settings: new MailTransportSettings(
                smtpHost: 'smtp.office365.com',
                smtpPort: 587,
                smtpEncryption: MailTransportSettings::ENCRYPTION_TLS,
                smtpUsername: 'noreply@example.org',
                oauthTokenUrl: 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
                oauthClientId: 'client-123',
            ),
            secrets: new MailSecretCredentials(
                oauthClientSecret: 'secret-123',
                oauthRefreshToken: 'refresh-123',
            ),
        );
        self::assertTrue($withRefresh->isValid(), implode('; ', $withRefresh->errors));

        $missingGrant = $this->validator->validate(
            driver: MailDriverType::SmtpOauth2,
            fromEmail: 'noreply@example.org',
            fromName: 'Traeger Nord',
            replyToEmail: null,
            settings: new MailTransportSettings(
                smtpHost: 'smtp.office365.com',
                smtpPort: 587,
                smtpEncryption: MailTransportSettings::ENCRYPTION_TLS,
                smtpUsername: 'noreply@example.org',
                oauthTokenUrl: 'https://login.microsoftonline.com/common/oauth2/v2.0/token',
                oauthClientId: 'client-123',
            ),
            secrets: new MailSecretCredentials(oauthClientSecret: 'secret-123'),
        );
        self::assertFalse($missingGrant->isValid());
    }

    #[DataProvider('unsafeOauthUrlsProvider')]
    public function testSsrfGuardRejectsUnsafeOauthTokenUrls(string $unsafeUrl): void
    {
        self::assertFalse($this->validator->isSafeHttpsEndpointUrl($unsafeUrl));

        $result = $this->validator->validate(
            driver: MailDriverType::SmtpOauth2,
            fromEmail: 'noreply@example.org',
            fromName: 'Traeger Nord',
            replyToEmail: null,
            settings: new MailTransportSettings(
                smtpHost: 'smtp.example.org',
                smtpPort: 587,
                smtpEncryption: MailTransportSettings::ENCRYPTION_TLS,
                smtpUsername: 'noreply@example.org',
                oauthTokenUrl: $unsafeUrl,
                oauthClientId: 'client-123',
                oauthScope: 'https://outlook.office365.com/.default',
            ),
            secrets: new MailSecretCredentials(oauthClientSecret: 'secret-123'),
        );

        self::assertFalse($result->isValid());
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function unsafeOauthUrlsProvider(): iterable
    {
        yield 'plain http' => ['http://login.microsoftonline.com/tenant/oauth2/v2.0/token'];
        yield 'localhost' => ['https://localhost/token'];
        yield 'subdomain localhost' => ['https://auth.localhost/token'];
        yield 'ipv4 loopback' => ['https://127.0.0.1/token'];
        yield 'ipv6 loopback' => ['https://[::1]/token'];
        yield 'aws metadata link local' => ['https://169.254.169.254/latest/meta-data/'];
        yield 'private 10/8' => ['https://10.0.0.12/token'];
        yield 'private 192.168/16' => ['https://192.168.1.5/token'];
        yield 'private 172.16/12' => ['https://172.16.0.10/token'];
        yield 'local tld' => ['https://intranet.local/token'];
        yield 'embedded credentials' => ['https://user:pass@login.microsoftonline.com/token'];
        yield 'bare hostname' => ['https://metadata/token'];
    }

    public function testMicrosoftGraphAndApiDriversValidation(): void
    {
        $graphValid = $this->validator->validate(
            driver: MailDriverType::MicrosoftGraph,
            fromEmail: 'plan@example.org',
            fromName: 'Traeger Nord',
            replyToEmail: null,
            settings: new MailTransportSettings(
                oauthTenantId: '11111111-2222-3333-4444-555555555555',
                oauthClientId: 'app-client-id',
                graphSenderUser: 'plan@example.org',
            ),
            secrets: new MailSecretCredentials(oauthClientSecret: 'azure-secret'),
        );
        self::assertTrue($graphValid->isValid(), implode('; ', $graphValid->errors));

        $graphBadTenant = $this->validator->validate(
            driver: MailDriverType::MicrosoftGraph,
            fromEmail: 'plan@example.org',
            fromName: 'Traeger Nord',
            replyToEmail: null,
            settings: new MailTransportSettings(
                oauthTenantId: '../evil/path',
                oauthClientId: 'app-client-id',
            ),
            secrets: new MailSecretCredentials(oauthClientSecret: 'azure-secret'),
        );
        self::assertFalse($graphBadTenant->isValid());

        $brevoMissingKey = $this->validator->validate(
            driver: MailDriverType::BrevoApi,
            fromEmail: 'plan@example.org',
            fromName: 'Traeger Nord',
            replyToEmail: null,
            settings: new MailTransportSettings(),
            secrets: MailSecretCredentials::empty(),
        );
        self::assertFalse($brevoMissingKey->isValid());

        $resendValid = $this->validator->validate(
            driver: MailDriverType::ResendApi,
            fromEmail: 'plan@example.org',
            fromName: 'Traeger Nord',
            replyToEmail: null,
            settings: new MailTransportSettings(),
            secrets: new MailSecretCredentials(apiKey: 're_test_123456'),
        );
        self::assertTrue($resendValid->isValid(), implode('; ', $resendValid->errors));

        $sendmailValid = $this->validator->validate(
            driver: MailDriverType::Sendmail,
            fromEmail: 'plan@example.org',
            fromName: 'Traeger Nord',
            replyToEmail: null,
            settings: new MailTransportSettings(),
            secrets: MailSecretCredentials::empty(),
        );
        self::assertTrue($sendmailValid->isValid(), implode('; ', $sendmailValid->errors));
    }
}
