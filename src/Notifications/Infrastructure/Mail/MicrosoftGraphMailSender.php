<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Notifications\Domain\Mail\MailConfigurationSnapshot;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\SecretSanitizer;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class MicrosoftGraphMailSender implements MailDriverSenderInterface
{
    private const string DEFAULT_SCOPE = 'https://graph.microsoft.com/.default';
    private const float TIMEOUT_SECONDS = 15.0;

    public function __construct(
        private HttpClientInterface $httpClient,
        private OAuth2AccessTokenFetcher $tokenFetcher,
        private HtmlEmailSanitizer $htmlSanitizer,
        private SecretSanitizer $sanitizer,
    ) {
    }

    public function supports(MailDriverType $driver): bool
    {
        return $driver === MailDriverType::MicrosoftGraph;
    }

    public function send(
        MailConfigurationSnapshot $config,
        MailSecretCredentials $secrets,
        OutboundEmailMessage $message,
    ): void {
        $tokenUrl = $config->settings->oauthTokenUrl !== null && trim($config->settings->oauthTokenUrl) !== ''
            ? trim($config->settings->oauthTokenUrl)
            : sprintf(
                'https://login.microsoftonline.com/%s/oauth2/v2.0/token',
                rawurlencode(trim((string) $config->settings->oauthTenantId)),
            );

        $scope = $config->settings->oauthScope !== null && trim($config->settings->oauthScope) !== ''
            ? trim($config->settings->oauthScope)
            : self::DEFAULT_SCOPE;

        $accessToken = $this->tokenFetcher->fetchAccessToken(
            tokenUrl: $tokenUrl,
            clientId: (string) $config->settings->oauthClientId,
            clientSecret: (string) $secrets->oauthClientSecret,
            refreshToken: null,
            scope: $scope,
        );

        $secretsToScrub = $secrets->nonEmptySecretValues();
        $secretsToScrub[] = $accessToken;

        $senderUser = $config->settings->graphSenderUser !== null && trim($config->settings->graphSenderUser) !== ''
            ? trim($config->settings->graphSenderUser)
            : $config->fromEmail;

        $endpoint = sprintf('https://graph.microsoft.com/v1.0/users/%s/sendMail', rawurlencode($senderUser));

        $hasHtml = $message->htmlBody !== null && trim($message->htmlBody) !== '';
        $recipientAddress = ['address' => $message->toEmail];
        if ($message->toName !== null && trim($message->toName) !== '') {
            $recipientAddress['name'] = trim($message->toName);
        }

        $graphMessage = [
            'subject' => $message->subject,
            'body' => [
                'contentType' => $hasHtml ? 'HTML' : 'Text',
                'content' => $hasHtml
                    ? $this->htmlSanitizer->sanitize((string) $message->htmlBody)
                    : $message->textBody,
            ],
            'toRecipients' => [
                ['emailAddress' => $recipientAddress],
            ],
        ];

        $replyTo = $message->replyTo ?? $config->replyToEmail;
        if ($replyTo !== null && trim($replyTo) !== '') {
            $graphMessage['replyTo'] = [
                ['emailAddress' => ['address' => trim($replyTo)]],
            ];
        }

        $payload = [
            'message' => $graphMessage,
            'saveToSentItems' => false,
        ];

        try {
            $response = $this->httpClient->request('POST', $endpoint, [
                'headers' => [
                    'Authorization' => 'Bearer '.$accessToken,
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                'json' => $payload,
                'timeout' => self::TIMEOUT_SECONDS,
                'max_redirects' => 0,
            ]);

            $statusCode = $response->getStatusCode();
            $rawContent = $response->getContent(false);
        } catch (\Throwable $exception) {
            $safeMessage = $this->sanitizer->sanitizeErrorMessage($exception->getMessage(), $secretsToScrub);

            throw new \RuntimeException(sprintf('Microsoft Graph sendMail fehlgeschlagen: %s', $safeMessage), 0, $exception);
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $errorDetail = $this->extractGraphError($rawContent, $statusCode);
            $safeDetail = $this->sanitizer->sanitizeErrorMessage($errorDetail, $secretsToScrub);

            throw new \RuntimeException(sprintf('Microsoft Graph antwortete mit HTTP %d: %s', $statusCode, $safeDetail));
        }
    }

    private function extractGraphError(string $rawContent, int $statusCode): string
    {
        $decoded = json_decode($rawContent, true);
        if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
            $code = is_string($decoded['error']['code'] ?? null) ? $decoded['error']['code'] : '';
            $msg = is_string($decoded['error']['message'] ?? null) ? $decoded['error']['message'] : '';
            $combined = trim($code.': '.$msg, ': ');
            if ($combined !== '') {
                return $combined;
            }
        }

        return sprintf('HTTP-Status %d', $statusCode);
    }
}
