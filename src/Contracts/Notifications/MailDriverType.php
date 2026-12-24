<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

enum MailDriverType: string
{
    case Smtp = 'smtp';
    case SmtpOauth2 = 'smtp_oauth2';
    case MicrosoftGraph = 'microsoft_graph';
    case BrevoApi = 'brevo_api';
    case ResendApi = 'resend_api';
    case Sendmail = 'sendmail';

    public function label(): string
    {
        return match ($this) {
            self::Smtp => 'SMTP (Benutzername & Passwort)',
            self::SmtpOauth2 => 'SMTP mit OAuth2 (XOAUTH2)',
            self::MicrosoftGraph => 'Microsoft Graph API (Microsoft 365 / Entra ID)',
            self::BrevoApi => 'Brevo REST API',
            self::ResendApi => 'Resend REST API',
            self::Sendmail => 'Sendmail (lokaler Server-MTA)',
        };
    }

    public function shortDescription(): string
    {
        return match ($this) {
            self::Smtp => 'Klassischer SMTP-Versand ueber STARTTLS oder SMTPS (z. B. Webhosting-Anbieter oder eigener Mailserver).',
            self::SmtpOauth2 => 'SMTP-Versand mit XOAUTH2-Access-Token ueber einen OAuth2-Token-Endpunkt (z. B. Microsoft 365 oder Google Workspace).',
            self::MicrosoftGraph => 'Versand ueber Microsoft Graph sendMail mit OAuth2 Client Credentials - ideal, wenn SMTP AUTH in Microsoft 365 deaktiviert ist.',
            self::BrevoApi => 'Transaktionaler E-Mail-Versand ueber die Brevo HTTP-API mit API-Schluessel.',
            self::ResendApi => 'Transaktionaler E-Mail-Versand ueber die Resend HTTP-API mit API-Schluessel.',
            self::Sendmail => 'Lokaler Server-Versand ueber /usr/sbin/sendmail -bs ohne externe Zugangsdaten (nur wenn vom Hoster freigegeben).',
        };
    }
}
