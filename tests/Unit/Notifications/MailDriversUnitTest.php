<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Notifications\Domain\Mail\HostDnsResolverInterface;
use App\Notifications\Domain\Mail\MailConfigurationSnapshot;
use App\Notifications\Domain\Mail\MailConfigurationValidator;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Domain\Mail\SecretSanitizer;
use App\Notifications\Infrastructure\Mail\BrevoApiMailSender;
use App\Notifications\Infrastructure\Mail\HtmlEmailSanitizer;
use App\Notifications\Infrastructure\Mail\MicrosoftGraphMailSender;
use App\Notifications\Infrastructure\Mail\OAuth2AccessTokenFetcher;
use App\Notifications\Infrastructure\Mail\ResendApiMailSender;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MailDriversUnitTest extends TestCase
{
    public function testMicrosoftGraphMailSenderFetchesTokenAndCallsSendMail(): void
    {
        /** @var list<array{method: string, url: string, options: array<string, mixed>}> $capturedRequests */
        $capturedRequests = [];

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$capturedRequests): MockResponse {
            $capturedRequests[] = [
                'method' => $method,
                'url' => $url,
                'options' => $options,
            ];

            if (count($capturedRequests) === 1) {
                return new MockResponse(json_encode([
                    'access_token' => 'eyJ-graph-token-abc',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                ], JSON_THROW_ON_ERROR), ['http_code' => 200]);
            }

            return new MockResponse('', ['http_code' => 202]);
        });

        $sanitizer = new SecretSanitizer();
        $tokenFetcher = new OAuth2AccessTokenFetcher($httpClient, new MailConfigurationValidator(), $sanitizer, self::publicStubDnsResolver());
        $sender = new MicrosoftGraphMailSender($httpClient, $tokenFetcher, new HtmlEmailSanitizer(), $sanitizer);

        $config = new MailConfigurationSnapshot(
            scopeType: MailScopeType::Carrier,
            scopeTargetId: '019b1000-0000-7000-8000-000000000010',
            isActive: true,
            globalFallbackAllowed: true,
            driver: MailDriverType::MicrosoftGraph,
            fromEmail: 'plan@example.org',
            fromName: 'Traeger Nord',
            replyToEmail: 'reply@example.org',
            settings: new MailTransportSettings(
                oauthTenantId: 'tenant-xyz-123',
                oauthClientId: 'azure-client-456',
                graphSenderUser: 'mailbox@example.org',
            ),
            triggers: MailTriggerSettings::allDisabled(),
        );

        $secrets = new MailSecretCredentials(oauthClientSecret: 'super-secret-azure-value');
        $message = new OutboundEmailMessage(
            toEmail: 'anna@example.org',
            toName: 'Anna Muster',
            subject: 'Test Dienstplan',
            textBody: 'Hallo Anna',
            htmlBody: '<p>Hallo <strong>Anna</strong></p><script>alert(1)</script>',
        );

        $sender->send($config, $secrets, $message);

        self::assertCount(2, $capturedRequests);

        // 1. Token request
        self::assertSame('POST', $capturedRequests[0]['method']);
        self::assertSame('https://login.microsoftonline.com/tenant-xyz-123/oauth2/v2.0/token', $capturedRequests[0]['url']);
        $tokenBody = (string) ($capturedRequests[0]['options']['body'] ?? '');
        self::assertStringContainsString('grant_type=client_credentials', $tokenBody);
        self::assertStringContainsString('client_id=azure-client-456', $tokenBody);
        self::assertStringContainsString('client_secret=super-secret-azure-value', $tokenBody);
        self::assertStringContainsString('scope=https%3A%2F%2Fgraph.microsoft.com%2F.default', $tokenBody);

        // 2. Graph sendMail request
        self::assertSame('POST', $capturedRequests[1]['method']);
        self::assertSame('https://graph.microsoft.com/v1.0/users/mailbox%40example.org/sendMail', $capturedRequests[1]['url']);
        $headers = $capturedRequests[1]['options']['normalized_headers'] ?? [];
        self::assertContains('Authorization: Bearer eyJ-graph-token-abc', $headers['authorization'] ?? []);

        /** @var array<string, mixed> $graphPayload */
        $graphPayload = json_decode((string) ($capturedRequests[1]['options']['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($graphPayload['saveToSentItems'] ?? true);
        self::assertSame('Test Dienstplan', $graphPayload['message']['subject'] ?? null);
        self::assertSame('HTML', $graphPayload['message']['body']['contentType'] ?? null);
        self::assertStringContainsString('<p>Hallo <strong>Anna</strong></p>', (string) ($graphPayload['message']['body']['content'] ?? ''));
        self::assertStringNotContainsString('<script>', (string) ($graphPayload['message']['body']['content'] ?? ''));
        self::assertSame('anna@example.org', $graphPayload['message']['toRecipients'][0]['emailAddress']['address'] ?? null);
        self::assertSame('reply@example.org', $graphPayload['message']['replyTo'][0]['emailAddress']['address'] ?? null);
    }

    public function testBrevoApiMailSenderSendsExpectedRequestAndSanitizesErrors(): void
    {
        /** @var list<array{method: string, url: string, options: array<string, mixed>}> $captured */
        $captured = [];
        $secretKey = 'xkeysib-top-secret-brevo-9999';

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, $secretKey): MockResponse {
            $captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
            if (count($captured) === 1) {
                return new MockResponse('{"messageId":"<msg-1>"}', ['http_code' => 201]);
            }

            return new MockResponse(json_encode([
                'message' => 'Unauthorized api-key='.$secretKey.' Bearer leak-token-123',
            ], JSON_THROW_ON_ERROR), ['http_code' => 401]);
        });

        $sender = new BrevoApiMailSender($httpClient, new HtmlEmailSanitizer(), new SecretSanitizer());
        $config = new MailConfigurationSnapshot(
            scopeType: MailScopeType::Facility,
            scopeTargetId: '019b1000-0000-7000-8000-000000000011',
            isActive: true,
            globalFallbackAllowed: true,
            driver: MailDriverType::BrevoApi,
            fromEmail: 'kita@example.org',
            fromName: 'Kita Nord',
            replyToEmail: null,
            settings: new MailTransportSettings(),
            triggers: MailTriggerSettings::allDisabled(),
        );
        $secrets = new MailSecretCredentials(apiKey: $secretKey);
        $message = new OutboundEmailMessage(
            toEmail: 'anna@example.org',
            toName: 'Anna',
            subject: 'Brevo Test',
            textBody: 'Plain text',
            htmlBody: '<p>Hi</p><iframe src="https://evil.test"></iframe>',
        );

        // Success call
        $sender->send($config, $secrets, $message);
        self::assertCount(1, $captured);
        self::assertSame('https://api.brevo.com/v3/smtp/email', $captured[0]['url']);
        $headers = $captured[0]['options']['normalized_headers'] ?? [];
        self::assertContains('api-key: '.$secretKey, $headers['api-key'] ?? []);
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) ($captured[0]['options']['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('kita@example.org', $payload['sender']['email'] ?? null);
        self::assertStringNotContainsString('<iframe', (string) ($payload['htmlContent'] ?? ''));

        // Failure call must scrub secret
        try {
            $sender->send($config, $secrets, $message);
            self::fail('Expected RuntimeException on HTTP 401');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('HTTP 401', $exception->getMessage());
            self::assertStringNotContainsString($secretKey, $exception->getMessage());
            self::assertStringNotContainsString('leak-token-123', $exception->getMessage());
            self::assertStringContainsString('[REDACTED]', $exception->getMessage());
        }
    }

    public function testResendApiMailSenderSendsExpectedRequestAndSanitizesErrors(): void
    {
        /** @var list<array{method: string, url: string, options: array<string, mixed>}> $captured */
        $captured = [];
        $secretKey = 're_super_secret_resend_8888';

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, $secretKey): MockResponse {
            $captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
            if (count($captured) === 1) {
                return new MockResponse('{"id":"email_123"}', ['http_code' => 200]);
            }

            return new MockResponse(json_encode([
                'message' => 'Server failed with key '.$secretKey,
            ], JSON_THROW_ON_ERROR), ['http_code' => 500]);
        });

        $sender = new ResendApiMailSender($httpClient, new HtmlEmailSanitizer(), new SecretSanitizer());
        $config = new MailConfigurationSnapshot(
            scopeType: MailScopeType::GlobalFallback,
            scopeTargetId: null,
            isActive: true,
            globalFallbackAllowed: true,
            driver: MailDriverType::ResendApi,
            fromEmail: 'system@example.org',
            fromName: 'Dienstplan System',
            replyToEmail: 'support@example.org',
            settings: new MailTransportSettings(),
            triggers: MailTriggerSettings::allDisabled(),
        );
        $secrets = new MailSecretCredentials(apiKey: $secretKey);
        $message = new OutboundEmailMessage(
            toEmail: 'anna@example.org',
            toName: null,
            subject: 'Resend Test',
            textBody: 'Hello Resend',
        );

        $sender->send($config, $secrets, $message);
        self::assertCount(1, $captured);
        self::assertSame('https://api.resend.com/emails', $captured[0]['url']);
        $headers = $captured[0]['options']['normalized_headers'] ?? [];
        self::assertContains('Authorization: Bearer '.$secretKey, $headers['authorization'] ?? []);
        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) ($captured[0]['options']['body'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Dienstplan System <system@example.org>', $payload['from'] ?? null);
        self::assertSame(['anna@example.org'], $payload['to'] ?? null);
        self::assertSame('support@example.org', $payload['reply_to'] ?? null);

        try {
            $sender->send($config, $secrets, $message);
            self::fail('Expected RuntimeException on HTTP 500');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('HTTP 500', $exception->getMessage());
            self::assertStringNotContainsString($secretKey, $exception->getMessage());
            self::assertStringContainsString('[REDACTED]', $exception->getMessage());
        }
    }

    public function testOAuth2TokenFetcherSupportsRefreshTokenAndScrubsSecretsOnFailure(): void
    {
        /** @var list<array{method: string, url: string, options: array<string, mixed>}> $captured */
        $captured = [];
        $clientSecret = 'oauth-client-secret-topsecret';
        $refreshToken = 'oauth-refresh-token-topsecret';

        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$captured, $clientSecret, $refreshToken): MockResponse {
            $captured[] = ['method' => $method, 'url' => $url, 'options' => $options];
            if (count($captured) === 1) {
                return new MockResponse('{"access_token":"fresh-xoauth2-token"}', ['http_code' => 200]);
            }

            return new MockResponse(json_encode([
                'error' => 'invalid_grant',
                'error_description' => sprintf('Rejected secret=%s token=%s', $clientSecret, $refreshToken),
            ], JSON_THROW_ON_ERROR), ['http_code' => 400]);
        });

        $fetcher = new OAuth2AccessTokenFetcher($httpClient, new MailConfigurationValidator(), new SecretSanitizer(), self::publicStubDnsResolver());

        $token = $fetcher->fetchAccessToken(
            tokenUrl: 'https://oauth2.googleapis.com/token',
            clientId: 'google-client-id',
            clientSecret: $clientSecret,
            refreshToken: $refreshToken,
        );

        self::assertSame('fresh-xoauth2-token', $token);
        self::assertCount(1, $captured);
        $body = (string) ($captured[0]['options']['body'] ?? '');
        self::assertStringContainsString('grant_type=refresh_token', $body);
        self::assertStringContainsString('refresh_token='.$refreshToken, $body);

        // Failure scrubs both client_secret and refresh_token
        try {
            $fetcher->fetchAccessToken(
                tokenUrl: 'https://oauth2.googleapis.com/token',
                clientId: 'google-client-id',
                clientSecret: $clientSecret,
                refreshToken: $refreshToken,
            );
            self::fail('Expected RuntimeException on HTTP 400');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('HTTP 400', $exception->getMessage());
            self::assertStringNotContainsString($clientSecret, $exception->getMessage());
            self::assertStringNotContainsString($refreshToken, $exception->getMessage());
            self::assertStringContainsString('[REDACTED]', $exception->getMessage());
        }

        // SSRF URL rejected before any HTTP call
        try {
            $fetcher->fetchAccessToken(
                tokenUrl: 'https://127.0.0.1/token',
                clientId: 'id',
                clientSecret: 'secret',
            );
            self::fail('Expected RuntimeException for localhost SSRF URL');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Sicherheitsgruenden abgelehnt', $exception->getMessage());
        }
    }

    private static function publicStubDnsResolver(): HostDnsResolverInterface
    {
        return new class implements HostDnsResolverInterface {
            public function resolveIps(string $host): array
            {
                return ['93.184.216.34'];
            }
        };
    }
}
