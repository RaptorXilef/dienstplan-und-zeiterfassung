<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

enum MailTriggerType: string
{
    case Notifications = 'notifications';
    case RequestDecisions = 'request_decisions';
    case OwnScheduleChanges = 'own_schedule_changes';
    case SchedulePublish = 'schedule_publish';
    case PasswordReset = 'password_reset';

    public function label(): string
    {
        return match ($this) {
            self::Notifications => 'Benachrichtigungen (Tausch, Zeitanpassung, Vier-Augen-Korrekturen)',
            self::RequestDecisions => 'Antrags-Entscheidungen (Annahme / Ablehnung inkl. Grund)',
            self::OwnScheduleChanges => 'Eigene Dienstplanaenderungen',
            self::SchedulePublish => 'Dienstplan "Freigeben & Benachrichtigen"',
            self::PasswordReset => 'Passwort vergessen (Self-Service-Reset)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Notifications => 'Versendet E-Mails bei neuen Diensttausch-Anfragen, Zeitanpassungs-Antraegen und offenen Vier-Augen-Korrekturen.',
            self::RequestDecisions => 'Informiert Mitarbeitende per E-Mail ueber angenommene oder abgelehnte Antraege (inkl. optionalem Ablehnungsgrund).',
            self::OwnScheduleChanges => 'Benachrichtigt Mitarbeitende per E-Mail, wenn ihre eigene Dienstzeit nachtraeglich geaendert wurde.',
            self::SchedulePublish => 'Ermoeglicht das gezielte Versenden eines fertigen Wochenplans an Mitarbeitende mit aktiviertem Mail-Opt-In.',
            self::PasswordReset => 'Aktiviert optionales "Passwort vergessen" per Einmal-Link. Abschaltbar, wenn Traeger-IT Passwort-Resets zentral steuert.',
        };
    }
}
