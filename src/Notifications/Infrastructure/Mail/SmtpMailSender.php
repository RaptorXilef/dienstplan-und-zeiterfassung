<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Notifications\Domain\Mail\HostDnsResolverInterface;
use App\Notifications\Domain\Mail\MailConfigurationSnapshot;
use App\Notifications\Domain\Mail\MailConfigurationValidator;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Domain\Mail\SecretSanitizer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final readonly class SmtpMailSender implements MailDriverSenderInterface
{
    public function __construct(
        private OAuth2AccessTokenFetcher $tokenFetcher,
        private HtmlEmailSanitizer $htmlSanitizer,
        private SecretSanitizer $sanitizer,
        private MailConfigurationValidator $validator = new MailConfigurationValidator(),
        private HostDnsResolverInterface $dnsResolver = new NativeHostDnsResolver(),
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function supports(MailDriverType $driver): bool
    {
        return $driver === MailDriverType::Smtp || $driver === MailDriverType::SmtpOauth2;
    }

    public function send(
        MailConfigurationSnapshot $config,
        MailSecretCredentials $secrets,
        OutboundEmailMessage $message,
    ): void {
        $host = trim((string) $config->settings->smtpHost);
        $port = $config->settings->smtpPort ?? 587;
        $encryption = $config->settings->smtpEncryption;

        if (!$this->validator->isAllowedSmtpPort($port)) {
            throw new \RuntimeException('Der konfigurierte SMTP-Port ist aus Sicherheitsgruenden nicht zulaessig (erlaubt: 25, 465, 587, 2525).');
        }

        $this->validator->assertHostResolvesToPublicIpsOnly($host, $this->dnsResolver);

        $implicitTls = $encryption === MailTransportSettings::ENCRYPTION_SSL;
        $authenticators = $config->driver === MailDriverType::SmtpOauth2
            ? [new XOAuth2Authenticator()]
            : null;

        $transport = new EsmtpTransport(
            host: $host,
            port: $port,
            tls: $implicitTls,
            authenticators: $authenticators,
        );

        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(10.0);
        }

        if (!$implicitTls) {
            if ($encryption === MailTransportSettings::ENCRYPTION_TLS) {
                $transport->setAutoTls(true);
                $transport->setRequireTls(true);
            } else {
                $transport->setAutoTls(false);
                $transport->setRequireTls(false);
            }
        }

        $secretsToScrub = $secrets->nonEmptySecretValues();

        if ($config->driver === MailDriverType::SmtpOauth2) {
            $accessToken = $this->tokenFetcher->fetchAccessToken(
                tokenUrl: (string) $config->settings->oauthTokenUrl,
                clientId: (string) $config->settings->oauthClientId,
                clientSecret: (string) $secrets->oauthClientSecret,
                refreshToken: $secrets->oauthRefreshToken,
                scope: $config->settings->oauthScope,
            );
            $secretsToScrub[] = $accessToken;

            $transport->setUsername(trim((string) $config->settings->smtpUsername));
            $transport->setPassword($accessToken);
        } elseif ($config->settings->smtpUsername !== null && trim($config->settings->smtpUsername) !== '') {
            $transport->setUsername(trim($config->settings->smtpUsername));
            $transport->setPassword((string) $secrets->smtpPassword);
        }

        $email = $this->buildMimeEmail($config, $message);

        try {
            $transport->send($email);
        } catch (\Throwable $exception) {
            $safeMessage = $this->sanitizer->sanitizeErrorMessage($exception->getMessage(), $secretsToScrub);
            $this->logger?->warning('SMTP outbound delivery failed.', [
                'host' => $host,
                'port' => $port,
                'error' => $safeMessage,
            ]);

            throw new \RuntimeException('Verbindung zum Mail-Server konnte nicht hergestellt werden. Bitte pruefen Sie Hostname, Port, Verschluesselung, Zugangsdaten und Netzwerkfreigaben.', 0, $exception);
        }
    }

    private function buildMimeEmail(
        MailConfigurationSnapshot $config,
        OutboundEmailMessage $message,
    ): Email {
        $email = (new Email())
            ->from(new Address($config->fromEmail, $config->fromName))
            ->to($message->toName !== null && trim($message->toName) !== ''
                ? new Address($message->toEmail, trim($message->toName))
                : new Address($message->toEmail))
            ->subject($message->subject)
            ->text($message->textBody);

        if ($message->htmlBody !== null && trim($message->htmlBody) !== '') {
            $email->html($this->htmlSanitizer->sanitize($message->htmlBody));
        }

        $replyTo = $message->replyTo ?? $config->replyToEmail;
        if ($replyTo !== null && trim($replyTo) !== '') {
            $email->replyTo(trim($replyTo));
        }

        return $email;
    }
}
