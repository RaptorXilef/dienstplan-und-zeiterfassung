<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Mail;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Notifications\MailOutboxPriority;
use App\Contracts\Notifications\MailRecipientLookupInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Contracts\Notifications\OutboundMailerPortInterface;
use App\Notifications\Domain\Mail\NotificationMailPolicy;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class NotificationEmailBridge
{
    public function __construct(
        private MailRecipientLookupInterface $recipientLookup,
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private OutboundMailerPortInterface $outboundMailer,
        private RequestStack $requestStack,
        private LoggerInterface $logger,
        private NotificationMailPolicy $mailPolicy = new NotificationMailPolicy(),
    ) {
    }

    public function deliverForItem(NotificationDispatchItem $item): bool
    {
        try {
            $recipient = $this->recipientLookup->findByUserId($item->recipientUserId);
            if ($recipient === null) {
                return false;
            }

            $trigger = $this->mailPolicy->triggerForNotificationType($item->type);
            $facilityId = $item->facilityId ?? $recipient->facilityId;
            $carrierId = $recipient->carrierId;

            if ($carrierId === null && $facilityId !== null) {
                $carrierId = $this->facilityDirectory->findSummaryById($facilityId)?->carrierId;
            }

            $carrierSummary = $carrierId !== null
                ? $this->carrierDirectory->findById($carrierId)
                : null;

            $scopeTriggerEnabled = $this->outboundMailer->isTriggerEnabledForScope(
                facilityId: $facilityId,
                carrierId: $carrierId,
                trigger: $trigger,
                isSystemLevelMail: $item->isSystemLevelMail,
            );

            $shouldSend = $this->mailPolicy->shouldSendEmail(
                recipient: $recipient,
                trigger: $trigger,
                scopeTriggerEnabled: $scopeTriggerEnabled,
                carrierShortCode: $carrierSummary?->shortCode,
                carrierDomainSuffix: $carrierSummary?->loginDomainSuffix,
                notificationType: $item->type,
            );

            if (!$shouldSend) {
                return false;
            }

            $resolvedActionUrl = $this->resolveActionUrl($item->actionUrl);
            $subject = $this->resolveEmailSubject($item);
            $textBody = $this->buildTextBody($recipient->displayName, $item, $resolvedActionUrl);
            $htmlBody = $this->buildHtmlBody($recipient->displayName, $item, $resolvedActionUrl);

            $priority = $item->type === NotificationType::SchedulePublished
                ? MailOutboxPriority::Low
                : MailOutboxPriority::Normal;

            $result = $this->outboundMailer->sendForScope(
                facilityId: $facilityId,
                carrierId: $carrierId,
                trigger: $trigger,
                message: new OutboundEmailMessage(
                    toEmail: $recipient->email,
                    toName: $recipient->displayName,
                    subject: $subject,
                    textBody: $textBody,
                    htmlBody: $htmlBody,
                ),
                isSystemLevelMail: $item->isSystemLevelMail,
                priority: $priority,
            );

            return $result->success;
        } catch (\Throwable $exception) {
            $this->logger->warning('Fail-safe notification email delivery caught an exception.', [
                'notification_type' => $item->type->value,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function resolveEmailSubject(NotificationDispatchItem $item): string
    {
        return match ($item->type) {
            NotificationType::SickReportSubmitted => '[Dienstplan] Neue Meldung in Ihrer Einrichtung',
            NotificationType::SickCertificateRequested => '[Dienstplan] Neuer Hinweis zu einer Meldung',
            NotificationType::AbsenceRecordedConfirmationRequired => '[Dienstplan] Neuer Eintrag zur Bestaetigung',
            NotificationType::AbsenceRecordedDisputed => '[Dienstplan] Rueckfrage zu einem eingetragenen Zeitraum',
            NotificationType::AbsenceRecordedConfirmed => '[Dienstplan] Eingetragene Abwesenheit bestaetigt',
            default => sprintf('[Dienstplan] %s', $item->title),
        };
    }

    /**
     * Returns neutral Art. 9 DSGVO-safe title + body for sensitive/free-text notification types so
     * external email servers never receive employee sick codes, medical wording, or free-text notes.
     *
     * @return ?array{title: string, body: string}
     */
    private function neutralHealthEmailCopy(NotificationType $type): ?array
    {
        return match ($type) {
            NotificationType::SickReportSubmitted => [
                'title' => 'Neue Meldung in Ihrer Einrichtung',
                'body' => 'In Ihrer Einrichtung liegt eine neue Meldung vor. Bitte pruefen Sie die Details nach der Anmeldung im Portal.',
            ],
            NotificationType::SickCertificateRequested => [
                'title' => 'Neuer Hinweis zu einer Meldung',
                'body' => 'Zu einer Ihrer Meldungen liegt ein neuer Hinweis vor. Bitte pruefen Sie die Details nach der Anmeldung im Portal.',
            ],
            NotificationType::AbsenceRecordedConfirmationRequired => [
                'title' => 'Neuer Eintrag zur Bestaetigung',
                'body' => 'Fuer Ihr Mitarbeiterkonto wurde eine neue Abwesenheit eingetragen. Bitte pruefen und bestaetigen Sie den Eintrag nach der Anmeldung im Portal.',
            ],
            NotificationType::AbsenceRecordedDisputed => [
                'title' => 'Rueckfrage zu einem eingetragenen Zeitraum',
                'body' => 'Zu einer eingetragenen Abwesenheit liegt eine Rueckfrage vor. Bitte pruefen Sie die Details nach der Anmeldung im Portal.',
            ],
            NotificationType::AbsenceRecordedConfirmed => [
                'title' => 'Eingetragene Abwesenheit bestaetigt',
                'body' => 'Eine direkt eingetragene Abwesenheit wurde im Portal bestaetigt.',
            ],
            default => null,
        };
    }

    private function buildTextBody(string $displayName, NotificationDispatchItem $item, ?string $actionUrl): string
    {
        $neutralCopy = $this->neutralHealthEmailCopy($item->type);
        if ($neutralCopy !== null) {
            $lines = [
                sprintf('Hallo %s,', $displayName),
                '',
                $neutralCopy['body'],
            ];

            if ($actionUrl !== null) {
                $lines[] = '';
                $lines[] = 'Direkt in der Anwendung oeffnen:';
                $lines[] = $actionUrl;
            }

            $lines[] = '';
            $lines[] = '--';
            $lines[] = 'Diese E-Mail wurde automatisch von Dienstplan & Zeiterfassung versendet.';
            $lines[] = 'Ihre persoenlichen E-Mail-Einstellungen koennen Sie jederzeit unter Mein Konto > Sicherheit anpassen.';

            return implode("\n", $lines);
        }

        if ($item->emailTextBody !== null) {
            $base = $item->emailTextBody;
            if ($actionUrl !== null && !str_contains($base, $actionUrl)) {
                $base .= "\n\nDirekt in der Anwendung oeffnen:\n".$actionUrl;
            }

            return $base;
        }

        $lines = [
            sprintf('Hallo %s,', $displayName),
            '',
            $item->title,
            '',
            $item->body,
        ];

        if ($actionUrl !== null) {
            $lines[] = '';
            $lines[] = 'Direkt in der Anwendung oeffnen:';
            $lines[] = $actionUrl;
        }

        $lines[] = '';
        $lines[] = '--';
        $lines[] = 'Diese E-Mail wurde automatisch von Dienstplan & Zeiterfassung versendet.';
        $lines[] = 'Ihre persoenlichen E-Mail-Einstellungen koennen Sie jederzeit unter Mein Konto > Sicherheit anpassen.';

        return implode("\n", $lines);
    }

    private function buildHtmlBody(string $displayName, NotificationDispatchItem $item, ?string $actionUrl): string
    {
        $actionHtml = '';
        if ($actionUrl !== null) {
            $escapedUrl = $this->escapeHtml($actionUrl);
            if (str_starts_with($actionUrl, 'https://')) {
                $actionHtml = sprintf('<p><a href="%s">Direkt in der Anwendung oeffnen</a></p>', $escapedUrl);
            } else {
                $actionHtml = sprintf('<p>Direkt in der Anwendung: <code>%s</code></p>', $escapedUrl);
            }
        }

        $neutralCopy = $this->neutralHealthEmailCopy($item->type);
        if ($neutralCopy !== null) {
            $escapedName = $this->escapeHtml($displayName);
            $escapedTitle = $this->escapeHtml($neutralCopy['title']);
            $escapedBody = nl2br($this->escapeHtml($neutralCopy['body']), false);

            return sprintf(
                '<h2>%s</h2><p>Hallo %s,</p><p>%s</p>%s<hr><p>Diese E-Mail wurde automatisch von Dienstplan &amp; Zeiterfassung versendet. Ihre E-Mail-Einstellungen koennen Sie unter Mein Konto &gt; Sicherheit anpassen.</p>',
                $escapedTitle,
                $escapedName,
                $escapedBody,
                $actionHtml,
            );
        }

        if ($item->emailHtmlBody !== null) {
            return $item->emailHtmlBody.$actionHtml;
        }

        $escapedName = $this->escapeHtml($displayName);
        $escapedTitle = $this->escapeHtml($item->title);
        $escapedBody = nl2br($this->escapeHtml($item->body), false);

        return sprintf(
            '<h2>%s</h2><p>Hallo %s,</p><p>%s</p>%s<hr><p>Diese E-Mail wurde automatisch von Dienstplan &amp; Zeiterfassung versendet. Ihre E-Mail-Einstellungen koennen Sie unter Mein Konto &gt; Sicherheit anpassen.</p>',
            $escapedTitle,
            $escapedName,
            $escapedBody,
            $actionHtml,
        );
    }

    private function resolveActionUrl(?string $actionUrl): ?string
    {
        if ($actionUrl === null || trim($actionUrl) === '') {
            return null;
        }

        $trimmed = trim($actionUrl);
        if (str_starts_with($trimmed, 'https://') || str_starts_with($trimmed, 'http://')) {
            return $trimmed;
        }

        if (!str_starts_with($trimmed, '/')) {
            return null;
        }

        $baseUrl = $this->resolveBaseUrl();
        if ($baseUrl !== null) {
            return rtrim($baseUrl, '/').$trimmed;
        }

        return $trimmed;
    }

    private function resolveBaseUrl(): ?string
    {
        $envBaseUrl = $_ENV['APP_BASE_URL'] ?? $_SERVER['APP_BASE_URL'] ?? null;
        if (is_string($envBaseUrl)) {
            $trimmed = rtrim(trim($envBaseUrl), '/');
            if (str_starts_with($trimmed, 'https://') || str_starts_with($trimmed, 'http://')) {
                return $trimmed;
            }
        }

        $request = $this->requestStack->getMainRequest();
        if ($request !== null) {
            $schemeAndHost = rtrim($request->getSchemeAndHttpHost(), '/');
            if ($schemeAndHost !== '' && (str_starts_with($schemeAndHost, 'https://') || str_starts_with($schemeAndHost, 'http://'))) {
                return $schemeAndHost;
            }
        }

        return null;
    }

    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
