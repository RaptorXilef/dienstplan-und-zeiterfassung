<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Notifications\Domain\Mail\MailConfigurationSnapshot;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\SecretSanitizer;
use Symfony\Component\Mailer\Transport\SendmailTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final readonly class SendmailMailSender implements MailDriverSenderInterface
{
    private const string FIXED_SENDMAIL_COMMAND = '/usr/sbin/sendmail -bs';

    public function __construct(
        private HtmlEmailSanitizer $htmlSanitizer,
        private SecretSanitizer $sanitizer,
    ) {
    }

    public function supports(MailDriverType $driver): bool
    {
        return $driver === MailDriverType::Sendmail;
    }

    public function send(
        MailConfigurationSnapshot $config,
        MailSecretCredentials $secrets,
        OutboundEmailMessage $message,
    ): void {
        $transport = new SendmailTransport(self::FIXED_SENDMAIL_COMMAND);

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

        try {
            $transport->send($email);
        } catch (\Throwable $exception) {
            $safeMessage = $this->sanitizer->sanitizeErrorMessage($exception->getMessage(), $secrets->nonEmptySecretValues());

            throw new \RuntimeException(sprintf('Sendmail-Versand fehlgeschlagen: %s', $safeMessage), 0, $exception);
        }
    }
}
