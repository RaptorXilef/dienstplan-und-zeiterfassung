<?php

declare(strict_types=1);

namespace App\Contracts\Security;

enum Permission: string
{
    // System & Identity (global)
    case SystemManageSuperAdmins = 'system.manage_super_admins';
    case SystemManagePermissionGroups = 'system.manage_permission_groups';
    case SystemViewAuditLog = 'system.view_audit_log';
    case FacilityCreate = 'facility.create';
    case CarrierManage = 'carrier.manage';

    // Facility & Accounts (facility-scoped)
    case FacilityView = 'facility.view';
    case FacilityManageSettings = 'facility.manage_settings';
    case FacilityManageMailSettings = 'facility.manage_mail_settings';
    case FacilityExportData = 'facility.export_data';
    case AccountManageLeitung = 'account.manage_leitung';
    case AccountManageFacilityUsers = 'account.manage_facility_users';

    // Staff (facility-scoped, granular CRUD)
    case StaffViewPlanningData = 'staff.view_planning_data';
    case StaffViewSensitiveData = 'staff.view_sensitive_data';
    case StaffCreate = 'staff.create';
    case StaffEdit = 'staff.edit';
    case StaffDelete = 'staff.delete';

    // Schedule & Reporting (facility-scoped)
    case ScheduleViewPublic = 'schedule.view_public';
    case ScheduleViewSensitive = 'schedule.view_sensitive';
    case ScheduleEdit = 'schedule.edit';
    case EmployeeViewOwnRecords = 'employee.view_own_records';
    case ReportViewAnnual = 'report.view_annual';
    case ReportRunYearRollover = 'report.run_year_rollover';

    // Time Tracking / Live Punch Clock (facility-scoped)
    case TimeTrackingClockOwn = 'time_tracking.clock_own';
    case TimeTrackingViewAll = 'time_tracking.view_all';
    case TimeTrackingEditRetroactive = 'time_tracking.edit_retroactive';
    case OvertimeCreditManage = 'overtime_credit.manage';

    // Absence Requests, Quotas, Sick-Leave Wizard & Correction Requests (facility-scoped)
    case AbsenceRequestSubmitOwn = 'absence_request.submit_own';
    case AbsenceRequestManage = 'absence_request.manage';

    // Structured Day Events (facility-scoped)
    case DayEventSubmitOwn = 'day_event.submit_own';

    public function label(): string
    {
        return match ($this) {
            self::SystemManageSuperAdmins => 'Superadmins verwalten',
            self::SystemManagePermissionGroups => 'Berechtigungsgruppen verwalten',
            self::SystemViewAuditLog => 'Sicherheits-Audit-Log einsehen',
            self::FacilityCreate => 'Neue Einrichtungen anlegen',
            self::CarrierManage => 'Traeger verwalten',
            self::FacilityView => 'Einrichtung anzeigen',
            self::FacilityManageSettings => 'Einrichtungseinstellungen bearbeiten',
            self::FacilityManageMailSettings => 'Einrichtungs-E-Mail-Ausgang verwalten',
            self::FacilityExportData => 'Verschluesselten Datenexport erstellen',
            self::AccountManageLeitung => 'Leitungs-Konten verwalten',
            self::AccountManageFacilityUsers => 'Einrichtungs-Konten (Planer / MA) verwalten',
            self::StaffViewPlanningData => 'Mitarbeitende (Planungsdaten) einsehen',
            self::StaffViewSensitiveData => 'Mitarbeitende (sensible Konten/Salden) einsehen',
            self::StaffCreate => 'Mitarbeitende anlegen',
            self::StaffEdit => 'Mitarbeitende bearbeiten',
            self::StaffDelete => 'Mitarbeitende loeschen',
            self::ScheduleViewPublic => 'Dienstplan oeffentlich einsehen',
            self::ScheduleViewSensitive => 'Dienstplan mit sensiblen Daten/Salden einsehen',
            self::ScheduleEdit => 'Dienstplan bearbeiten',
            self::EmployeeViewOwnRecords => 'Eigene Zeiterfassung einsehen',
            self::ReportViewAnnual => 'Jahreszusammenfassung einsehen',
            self::ReportRunYearRollover => 'Jahreswechsel durchfuehren',
            self::TimeTrackingClockOwn => 'Eigene Arbeitszeit stempeln (Stempeluhr)',
            self::TimeTrackingViewAll => 'Stempelzeiten aller Mitarbeitenden einsehen',
            self::TimeTrackingEditRetroactive => 'Stempelzeiten nachtraeglich korrigieren',
            self::OvertimeCreditManage => 'Mehrzeit-Gutschriften verwalten',
            self::AbsenceRequestSubmitOwn => 'Eigene Abwesenheits- und Korrekturantraege stellen',
            self::AbsenceRequestManage => 'Antraege genehmigen, Kontingente und Krankmeldungen verwalten',
            self::DayEventSubmitOwn => 'Eigene Tagesereignisse eintragen (Elterngespraech / Springen)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::SystemManageSuperAdmins => 'Erlaubt das Anlegen, Bearbeiten, Loeschen und MFA-Zuruecksetzen von Superadmin-Konten sowie Systemwartung unter /admin/system.',
            self::SystemManagePermissionGroups => 'Erlaubt das Erstellen, Bearbeiten und Loeschen von wiederverwendbaren Berechtigungsgruppen fuer alle Rollen.',
            self::SystemViewAuditLog => 'Erlaubt die Einsicht in das unveraenderliche Sicherheits-Audit-Log (Login-/Konten-/MFA-/Wartungsereignisse).',
            self::FacilityCreate => 'Erlaubt das Anlegen neuer Einrichtungen (Mandanten) inkl. Wahl von Typ und Traeger.',
            self::CarrierManage => 'Erlaubt das Verwalten von Traegern, Traegerkuerzeln, Zuordnungen und dynamischen Einrichtungstypen.',
            self::FacilityView => 'Grundrecht zum Oeffnen des Dashboards und der Basis-Ansicht einer zugewiesenen Einrichtung.',
            self::FacilityManageSettings => 'Erlaubt Aenderungen an Einrichtungsname, Typ, Planungsjahr, Pausenberechnung, Bereichen, Stempeluhr- und Antrags-Optionen.',
            self::FacilityManageMailSettings => 'Erlaubt das Konfigurieren, Testen und Zuruecksetzen des eigenen E-Mail-Ausgangs einer Einrichtung. Standardmaessig nur fuer Traeger, Admin und Superadmin aktiviert; fuer Regionalleitung und Einrichtungsleitung optional delegierbar.',
            self::FacilityExportData => 'Erlaubt den Download AES-256-passwortgeschuetzter ZIP-Datenexporte (Gesamtpaket, DSGVO-Einzelauskunft Art. 15/20, Jahreszusammenfassungen). Standardmaessig nur fuer Traeger/Administration aktiviert.',
            self::AccountManageLeitung => 'Erlaubt das Anlegen und Verwalten von Einrichtungsleitungs-Konten im jeweiligen Zustaendigkeitsbereich.',
            self::AccountManageFacilityUsers => 'Erlaubt das Anlegen, Bearbeiten, Deaktivieren und Loeschen von Dienstplaner- und Mitarbeiter-Konten der Einrichtung.',
            self::StaffViewPlanningData => 'Erlaubt die Einsicht in planungsrelevante Mitarbeiterdaten (Name, Bereich, Sollstunden, Qualifikation, Jugendlich).',
            self::StaffViewSensitiveData => 'Erlaubt die Einsicht in sensible HR-Daten (Urlaubs-/AZV-/RT-Konten, Krankheitszaehler, Geburtsdatum, Zusatzurlaub).',
            self::StaffCreate => 'Erlaubt das Neuanlegen von Mitarbeitenden in der Mitarbeiterliste der Einrichtung.',
            self::StaffEdit => 'Erlaubt das Bearbeiten bestehender Mitarbeiter-Stammdaten, Vertraege, Phasen und Qualifikationen.',
            self::StaffDelete => 'Erlaubt das endgueltige Entfernen von Mitarbeitenden aus dem Arbeitsbereich (fuer Dienstplaner stets gesperrt).',
            self::ScheduleViewPublic => 'Erlaubt die oeffentliche Einsicht in Einsatzzeiten und Bereiche des Wochenplans (Krankheiten fuer MA datenschutzmaskiert).',
            self::ScheduleViewSensitive => 'Erlaubt die Einsicht in vollstaendige Abwesenheitsgruende, Salden, Detailgrade 4-6 und Besetzungsberichte.',
            self::ScheduleEdit => 'Erlaubt das Planen und Aendern von Diensten, Tagesnotizen, Ist-Korrekturen sowie Diensttausch-Freigaben.',
            self::EmployeeViewOwnRecords => 'Erlaubt Mitarbeitenden die Einsicht in die eigene Monats-Zeiterfassung und den persoenlichen Dienstplan.',
            self::ReportViewAnnual => 'Erlaubt die Einsicht in die Jahreszusammenfassung aller Mitarbeitenden (Resturlaub, Ueberstunden, Ausfalltage).',
            self::ReportRunYearRollover => 'Erlaubt die Durchfuehrung des Jahreswechsels (Uebernahme von Endsalden als Startwerte fuer das Folgejahr).',
            self::TimeTrackingClockOwn => 'Erlaubt das eigene Ein-/Ausstempeln von Arbeitszeit und Pausen sowie die Vier-Augen-Bestaetigung eigener Zeiten.',
            self::TimeTrackingViewAll => 'Erlaubt die Team-Uebersicht aller Stempelzeiten, Leitungs-Alarme und Revisionsverlaeufe der Einrichtung.',
            self::TimeTrackingEditRetroactive => 'Erlaubt das nachtraegliche Korrigieren oder Nachtragen von Stempelzeiten mit Pflichtbegruendung und Vier-Augen-Pruefung.',
            self::OvertimeCreditManage => 'Erlaubt der Einrichtungsleitung das revisionssichere Gutschreiben und Stornieren manueller Mehrzeit (z. B. nachgearbeitete MPA oder Heimvorbereitung).',
            self::AbsenceRequestSubmitOwn => 'Erlaubt das Einreichen eigener Urlaubs-, Mehrzeitabbau- und Zeitkorrektur-Antraege.',
            self::AbsenceRequestManage => 'Erlaubt das Genehmigen/Ablehnen von Antraegen, Pflegen von Abwesenheits-Kontingenten und Erfassen von Krankmeldungen.',
            self::DayEventSubmitOwn => 'Erlaubt das Eintragen freigegebener eigener Tagesereignisse (z. B. Elterngespraech, Aushelfen/Springen).',
        };
    }

    public function isGlobalPermission(): bool
    {
        return match ($this) {
            self::SystemManageSuperAdmins,
            self::SystemManagePermissionGroups,
            self::SystemViewAuditLog,
            self::FacilityCreate,
            self::CarrierManage => true,
            default => false,
        };
    }

    public function isFacilityScopedPermission(): bool
    {
        return !$this->isGlobalPermission();
    }

    /**
     * @return list<self>
     */
    public static function globalPermissions(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $permission): bool => $permission->isGlobalPermission(),
        ));
    }

    /**
     * @return list<string>
     */
    public static function globalPermissionValues(): array
    {
        return array_map(
            static fn (self $permission): string => $permission->value,
            self::globalPermissions(),
        );
    }

    /**
     * @return list<self>
     */
    public static function facilityScopedPermissions(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $permission): bool => $permission->isFacilityScopedPermission(),
        ));
    }

    /**
     * @return list<string>
     */
    public static function facilityScopedPermissionValues(): array
    {
        return array_map(
            static fn (self $permission): string => $permission->value,
            self::facilityScopedPermissions(),
        );
    }

    /**
     * @param list<string> $values
     *
     * @return list<self>
     */
    public static function fromStrings(array $values): array
    {
        $resolved = [];
        foreach ($values as $value) {
            $permission = self::tryFrom($value);
            if ($permission !== null) {
                $resolved[$permission->value] = $permission;
            }
        }

        return array_values($resolved);
    }

    /**
     * @param list<self> $permissions
     *
     * @return list<string>
     */
    public static function toStrings(array $permissions): array
    {
        $unique = [];
        foreach ($permissions as $permission) {
            $unique[$permission->value] = $permission->value;
        }

        return array_values($unique);
    }
}
