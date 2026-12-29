<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Notifications\Domain\Mail\MailConfigurationSnapshot;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\SecretSanitizer;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ResendApiMailSender implements MailDriverSenderInterface
{
    private const string ENDPOINT = 'https://api.resend.com/emails';
    private const float TIMEOUT_SECONDS = 15.0;

    public function __construct(
        private HttpClientInterface $httpClient,
        private HtmlEmailSanitizer $htmlSanitizer,
        private SecretSanitizer $sanitizer,
    ) {
    }

    public function supports(MailDriverType $driver): bool
    {
        return $driver === MailDriverType::ResendApi;
    }

    public function send(
        MailConfigurationSnapshot $config,
        MailSecretCredentials $secrets,
        OutboundEmailMessage $message,
    ): void {
        $apiKey = (string) $secrets->apiKey;
        $secretsToScrub = $secrets->nonEmptySecretValues();

        $cleanFromName = str_replace(['"', '<', '>'], '', $config->fromName);
        $fromHeader = $cleanFromName !== ''
            ? sprintf('%s <%s>', $cleanFromName, $config->fromEmail)
            : $config->fromEmail;

        $payload = [
            'from' => $fromHeader,
            'to' => [$message->toEmail],
            'subject' => $message->subject,
            'text' => $message->textBody,
        ];

        if ($message->htmlBody !== null && trim($message->htmlBody) !== '') {
            $payload['html'] = $this->htmlSanitizer->sanitize($message->htmlBody);
        }

        $replyTo = $message->replyTo ?? $config->replyToEmail;
        if ($replyTo !== null && trim($replyTo) !== '') {
            $payload['reply_to'] = trim($replyTo);
        }

        try {
            $response = $this->httpClient->request('POST', self::ENDPOINT, [
                'headers' => [
                    'Authorization' => 'Bearer '.$apiKey,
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

            throw new \RuntimeException(sprintf('Resend API-Versand fehlgeschlagen: %s', $safeMessage), 0, $exception);
        }

        if ($statusCode < 200 || $statusCode >= 300) {
            $decoded = json_decode($rawContent, true);
            $detail = is_array($decoded) && is_string($decoded['message'] ?? null)
                ? $decoded['message']
                : sprintf('HTTP-Status %d', $statusCode);
            $safeDetail = $this->sanitizer->sanitizeErrorMessage($detail, $secretsToScrub);

            throw new \RuntimeException(sprintf('Resend API antwortete mit HTTP %d: %s', $statusCode, $safeDetail));
        }
    }
}
