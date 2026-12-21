<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

enum StartPagePreference: string
{
    case RoleDefault = 'role_default';
    case Carriers = 'carriers';
    case Facilities = 'facilities';
    case FacilityDashboard = 'facility_dashboard';
    case ScheduleWeek = 'schedule_week';
    case ScheduleReleases = 'schedule_releases';
    case TimeTracking = 'time_tracking';
    case AbsenceRequests = 'absence_requests';
    case PersonalCalendar = 'personal_calendar';
    case Reports = 'reports';

    public function label(): string
    {
        return match ($this) {
            self::RoleDefault => 'Rollen-Standard',
            self::Carriers => 'Traeger-Verwaltung',
            self::Facilities => 'Einrichtungen',
            self::FacilityDashboard => 'Einrichtungs-Dashboard / Mein Tag',
            self::ScheduleWeek => 'Wochenplan',
            self::ScheduleReleases => 'Freigabe-Uebersicht',
            self::TimeTracking => 'Stempeluhr',
            self::AbsenceRequests => 'Antraege & Freie Zeitraeume',
            self::PersonalCalendar => 'Mein Kalender (Jahr / Monat)',
            self::Reports => 'Berichte & Zeiterfassung',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::RoleDefault => 'Verwendet die automatische Standard-Startseite Ihrer Rolle.',
            self::Carriers => 'Oeffnet direkt die globale Traeger-Uebersicht (/carriers).',
            self::Facilities => 'Oeffnet direkt die Uebersicht der Einrichtungen (/facilities).',
            self::FacilityDashboard => 'Oeffnet das Einrichtungs-Dashboard bzw. Ihre persoenliche "Mein Tag"-Uebersicht.',
            self::ScheduleWeek => 'Oeffnet direkt den Wochenplan der aktuellen Kalenderwoche.',
            self::ScheduleReleases => 'Oeffnet die Jahres-Freigabe-Uebersicht aller Kalenderwochen.',
            self::TimeTracking => 'Oeffnet direkt die persoenliche Live-Stempeluhr.',
            self::AbsenceRequests => 'Oeffnet direkt Antraege, Kontingente und freie Zeitraeume.',
            self::PersonalCalendar => 'Oeffnet direkt Ihren persoenlichen Monats- und Jahreskalender.',
            self::Reports => 'Oeffnet direkt den Berichte-Hub mit Zeiterfassung und Auswertungen.',
        };
    }

    public static function fromNullableString(?string $value): self
    {
        if ($value === null || trim($value) === '') {
            return self::RoleDefault;
        }

        return self::tryFrom(trim($value)) ?? self::RoleDefault;
    }
}
