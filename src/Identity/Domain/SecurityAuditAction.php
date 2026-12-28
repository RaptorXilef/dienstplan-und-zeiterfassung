<?php

declare(strict_types=1);

namespace App\Identity\Domain;

enum SecurityAuditAction: string
{
    case UserCreated = 'user.created';
    case UserUpdated = 'user.updated';
    case UserActivated = 'user.activated';
    case UserDeactivated = 'user.deactivated';
    case UserDeleted = 'user.deleted';
    case UserDelegatedPermissionsUpdated = 'user.delegated_permissions_updated';
    case PermissionGroupCreated = 'permission_group.created';
    case PermissionGroupUpdated = 'permission_group.updated';
    case PermissionGroupDeleted = 'permission_group.deleted';
    case CliSuperAdminCreated = 'cli.superadmin_created';
    case CliAdminCreated = 'cli.admin_created';
    case MfaTotpEnabled = 'mfa.totp_enabled';
    case MfaTotpDisabled = 'mfa.totp_disabled';
    case MfaRecoveryCodesRegenerated = 'mfa.recovery_codes_regenerated';
    case MfaRecoveryCodeUsed = 'mfa.recovery_code_used';
    case MfaVerificationFailed = 'mfa.verification_failed';
    case MfaAdminReset = 'mfa.admin_reset';
    case PasskeyRegistered = 'passkey.registered';
    case PasskeyDeleted = 'passkey.deleted';
    case PasskeyLoginSucceeded = 'passkey.login_succeeded';
    case PasswordChanged = 'account.password_changed';
    case EmailChanged = 'account.email_changed';
    case EmailChangeRequested = 'account.email_change_requested';
    case EmailChangeCancelled = 'account.email_change_cancelled';
    case SystemSecuritySettingsUpdated = 'security.system_settings_updated';
    case EncryptionKeyRotated = 'security.encryption_key_rotated';
    case LegacyFieldsEncrypted = 'security.legacy_fields_encrypted';
    case EmergencyBreachMfaReset = 'security.emergency_breach_mfa_reset';
    case SuperAdminCreatedViaBrowserSetup = 'setup.superadmin_created';
    case SystemMigrationsExecutedViaBrowser = 'system.migrations_executed';
    case SystemCacheClearedViaBrowser = 'system.cache_cleared';
    case SystemMaintenanceStepUpFailed = 'system.maintenance_step_up_failed';
    case DeployMigrationsExecutedViaApi = 'deploy.migrations_executed_api';
    case DeployMigrationsExecutedViaBrowser = 'deploy.migrations_executed_browser';
    case DeployCacheClearedViaBrowser = 'deploy.cache_cleared_browser';
    case DeployTokenRejected = 'deploy.token_rejected';
    case KioskPinConfigured = 'kiosk.pin_configured';
    case KioskPinRemoved = 'kiosk.pin_removed';
    case KioskPinLoginSucceeded = 'kiosk.pin_login_succeeded';
    case KioskPinLoginFailed = 'kiosk.pin_login_failed';
    case KioskCardRemoved = 'kiosk.card_removed';
    case AvatarUpdated = 'account.avatar_updated';
    case AvatarDeleted = 'account.avatar_deleted';
    case MailConfigUpdated = 'mail.config_updated';
    case MailConfigDeleted = 'mail.config_deleted';
    case MailConfigTestSent = 'mail.config_test_sent';
    case MailGlobalFallbackToggled = 'mail.global_fallback_toggled';
    case MailTenantFallbackToggled = 'mail.tenant_fallback_toggled';
    case MailCustomCronToggled = 'mail.custom_cron_toggled';
    case MailCustomCronSecretRotated = 'mail.custom_cron_secret_rotated';
    case MailCustomCronSecretRevealed = 'mail.custom_cron_secret_revealed';
    case MailCustomCronTokenRejected = 'mail.custom_cron_token_rejected';
    case MailStepUpFailed = 'mail.step_up_failed';
    case PasswordResetRequested = 'account.password_reset_requested';
    case PasswordResetCompleted = 'account.password_reset_completed';
    case MailPreferencesUpdated = 'account.mail_preferences_updated';
    case StartPagePreferenceUpdated = 'account.start_page_updated';
    case WorkLocationPreferencesUpdated = 'account.work_location_preferences_updated';
    case IdleTimeoutPreferencesUpdated = 'account.idle_timeout_preferences_updated';
    case LegalSettingsUpdated = 'legal.settings_updated';
    case LoginRateLimited = 'auth.login_rate_limited';
    case UserEmailChangedByAdmin = 'user.email_changed_by_admin';
    case UserAutoDeactivated = 'user.auto_deactivated';
    case UserRetentionAnonymized = 'user.retention_anonymized';
    case RetentionRunExecuted = 'system.retention_run_executed';
    case CronTokenRejected = 'cron.token_rejected';
    case OvertimeCreditGranted = 'overtime_credit.granted';
    case OvertimeCreditRevoked = 'overtime_credit.revoked';
    case FacilityDataExported = 'facility.data_exported';
    case ExportPasswordUpdated = 'facility.export_password_updated';
    case TerminologyPresetCreated = 'terminology.preset_created';
    case TerminologyPresetUpdated = 'terminology.preset_updated';
    case TerminologyPresetDeleted = 'terminology.preset_deleted';
    case TerminologyTermCreated = 'terminology.term_created';
    case TerminologyTermUpdated = 'terminology.term_updated';
    case TerminologyTermDeleted = 'terminology.term_deleted';
    case CarrierTerminologyUpdated = 'carrier.terminology_updated';
    case FacilityCreated = 'facility.created';
    case FacilityLeadApprovalSettingsUpdated = 'facility.lead_approval_settings_updated';
    case LeadRequestApproved = 'lead_approval.request_approved';
    case LeadRequestRejected = 'lead_approval.request_rejected';
    case StaffTransferred = 'staff.transferred';
    case StaffSecondmentCreated = 'staff.secondment_created';
    case StaffSecondmentCancelled = 'staff.secondment_cancelled';
    case UserPromoted = 'user.promoted';
    case CarrierLogoUpdated = 'carrier.logo_updated';
    case CarrierLogoDeleted = 'carrier.logo_deleted';
    case CarrierLogoPlacementUpdated = 'carrier.logo_placement_updated';
    case FacilityLogoUpdated = 'facility.logo_updated';
    case FacilityLogoDeleted = 'facility.logo_deleted';
    case SupportTicketCreated = 'support.ticket_created';
    case SupportTicketUpdated = 'support.ticket_updated';
    case SupportTicketResolved = 'support.ticket_resolved';
    case SupportTicketMessagePosted = 'support.ticket_message_posted';
    case SupportTicketSelfResolved = 'support.ticket_self_resolved';
    case SupportTagDeleted = 'support.tag_deleted';
    case TimesheetSigned = 'timesheet.signed';
    case TimesheetResignedAfterChange = 'timesheet.resigned_after_change';
    case TimesheetModifiedAfterSignature = 'timesheet.modified_after_signature';
    case CarrierEesVisibilityUpdated = 'carrier.ees_visibility_updated';
    case FacilityEesVisibilityUpdated = 'facility.ees_visibility_updated';

    public function label(): string
    {
        return match ($this) {
            self::UserCreated => 'Benutzerkonto angelegt',
            self::UserUpdated => 'Benutzerkonto bearbeitet',
            self::UserActivated => 'Benutzerkonto aktiviert',
            self::UserDeactivated => 'Benutzerkonto deaktiviert',
            self::UserDeleted => 'Benutzerkonto geloescht',
            self::UserDelegatedPermissionsUpdated => 'Delegierte Rechte geaendert',
            self::PermissionGroupCreated => 'Berechtigungsgruppe angelegt',
            self::PermissionGroupUpdated => 'Berechtigungsgruppe aktualisiert',
            self::PermissionGroupDeleted => 'Berechtigungsgruppe geloescht',
            self::CliSuperAdminCreated => 'Superadmin per CLI angelegt',
            self::CliAdminCreated => 'System-Admin per CLI angelegt',
            self::MfaTotpEnabled => 'MFA (Authenticator-App) aktiviert',
            self::MfaTotpDisabled => 'MFA (Authenticator-App) deaktiviert',
            self::MfaRecoveryCodesRegenerated => 'Wiederherstellungscodes neu erzeugt',
            self::MfaRecoveryCodeUsed => 'Wiederherstellungscode verwendet',
            self::MfaVerificationFailed => 'MFA-Pruefung fehlgeschlagen',
            self::MfaAdminReset => 'MFA durch Administration zurueckgesetzt',
            self::PasskeyRegistered => 'Passkey registriert',
            self::PasskeyDeleted => 'Passkey geloescht',
            self::PasskeyLoginSucceeded => 'Anmeldung per Passkey erfolgreich',
            self::PasswordChanged => 'Eigenes Passwort geaendert',
            self::EmailChanged => 'Eigene E-Mail-Adresse geaendert',
            self::EmailChangeRequested => 'Aenderung der eigenen E-Mail-Adresse angefragt (Double-Opt-In)',
            self::EmailChangeCancelled => 'Ausstehende E-Mail-Aenderung abgebrochen',
            self::SystemSecuritySettingsUpdated => 'Globale Sicherheitsrichtlinie aktualisiert',
            self::EncryptionKeyRotated => 'Verschluesselungsschluessel rotiert',
            self::LegacyFieldsEncrypted => 'Sensible Datenbank-Altdaten in v2-Format nachverschluesselt',
            self::EmergencyBreachMfaReset => 'Notfall-MFA-Reset ausgefuehrt',
            self::SuperAdminCreatedViaBrowserSetup => 'Superadmin per Browser-Setup angelegt',
            self::SystemMigrationsExecutedViaBrowser => 'Datenbank-Migrationen per Browser ausgefuehrt',
            self::SystemCacheClearedViaBrowser => 'Anwendungs-Cache per Browser geleert',
            self::SystemMaintenanceStepUpFailed => 'Step-Up-Bestaetigung fuer Systemwartung fehlgeschlagen',
            self::DeployMigrationsExecutedViaApi => 'Datenbank-Migrationen per Deploy-API ausgefuehrt',
            self::DeployMigrationsExecutedViaBrowser => 'Datenbank-Migrationen per Deploy-Browser-Fallback ausgefuehrt',
            self::DeployCacheClearedViaBrowser => 'Anwendungs-Cache per Deploy-Browser-Fallback geleert',
            self::DeployTokenRejected => 'Deploy-Token abgelehnt',
            self::KioskPinConfigured => 'Kiosk-PIN eingerichtet oder geaendert',
            self::KioskPinRemoved => 'Kiosk-PIN entfernt',
            self::KioskPinLoginSucceeded => 'Kiosk-Anmeldung per PIN erfolgreich',
            self::KioskPinLoginFailed => 'Kiosk-Anmeldung per PIN fehlgeschlagen',
            self::KioskCardRemoved => 'Gemerkte Kiosk-Karte entfernt',
            self::AvatarUpdated => 'Profilbild aktualisiert',
            self::AvatarDeleted => 'Profilbild entfernt',
            self::MailConfigUpdated => 'E-Mail-Ausgangskonfiguration gespeichert',
            self::MailConfigDeleted => 'E-Mail-Ausgangskonfiguration zurueckgesetzt',
            self::MailConfigTestSent => 'E-Mail-Verbindungstest ausgefuehrt',
            self::MailGlobalFallbackToggled => 'Globalen E-Mail-Fallback umgeschaltet',
            self::MailTenantFallbackToggled => 'System-E-Mail-Fallback fuer Traeger/Einrichtung umgeschaltet',
            self::MailCustomCronToggled => 'Eigenen Mail-Cronjob umgeschaltet',
            self::MailCustomCronSecretRotated => 'Geheimnis fuer eigenen Mail-Cronjob aktualisiert',
            self::MailCustomCronSecretRevealed => 'Cron-URL und Geheimnis per Step-Up angezeigt',
            self::MailCustomCronTokenRejected => 'Ungueltiges Token fuer eigenen Mail-Cronjob abgelehnt',
            self::MailStepUpFailed => 'Step-Up-Bestaetigung fuer Mail-Cron-Anzeige fehlgeschlagen',
            self::PasswordResetRequested => 'Passwort-Reset per E-Mail angefordert',
            self::PasswordResetCompleted => 'Passwort ueber Reset-Link neu gesetzt',
            self::MailPreferencesUpdated => 'Persoenliche E-Mail-Benachrichtigungen aktualisiert',
            self::StartPagePreferenceUpdated => 'Persoenliche Startseite nach dem Login aktualisiert',
            self::WorkLocationPreferencesUpdated => 'Arbeitsort-Voreinstellung (Stempeluhr & Kiosk) aktualisiert',
            self::IdleTimeoutPreferencesUpdated => 'Persoenliche Einstellungen zur automatischen Abmeldung aktualisiert',
            self::LegalSettingsUpdated => 'Rechtliche Angaben (Impressum & Datenschutz) aktualisiert',
            self::LoginRateLimited => 'Anmeldung wegen zu vieler Fehlversuche voruebergehend gesperrt',
            self::UserEmailChangedByAdmin => 'E-Mail-Adresse durch Administration geaendert',
            self::UserAutoDeactivated => 'Benutzerkonto nach Austrittsdatum automatisch deaktiviert',
            self::UserRetentionAnonymized => 'Benutzerkonto nach Aufbewahrungsfrist anonymisiert',
            self::RetentionRunExecuted => 'Aufbewahrungspruefung fuer Benutzerkonten ausgefuehrt',
            self::CronTokenRejected => 'Cron-Token abgelehnt',
            self::OvertimeCreditGranted => 'Manuelle Mehrzeit-Gutschrift durch Leitung vergeben',
            self::OvertimeCreditRevoked => 'Manuelle Mehrzeit-Gutschrift durch Leitung storniert',
            self::FacilityDataExported => 'AES-256-Datenexport heruntergeladen',
            self::ExportPasswordUpdated => 'Export-ZIP-Passwort geaendert oder entfernt',
            self::TerminologyPresetCreated => 'Terminologie-Vorlage angelegt',
            self::TerminologyPresetUpdated => 'Terminologie-Vorlage aktualisiert',
            self::TerminologyPresetDeleted => 'Terminologie-Vorlage geloescht',
            self::TerminologyTermCreated => 'Terminologie-Begriff zum Katalog hinzugefuegt',
            self::TerminologyTermUpdated => 'Terminologie-Begriff im Katalog aktualisiert',
            self::TerminologyTermDeleted => 'Terminologie-Begriff aus Katalog geloescht',
            self::CarrierTerminologyUpdated => 'Mandanten-Bezeichnungen (3-Ebenen-Terminologie) aktualisiert',
            self::FacilityCreated => 'Neue Einrichtung angelegt',
            self::FacilityLeadApprovalSettingsUpdated => 'Freigabekette fuer Einrichtungsleitung aktualisiert',
            self::LeadRequestApproved => 'Antrag der Einrichtungsleitung genehmigt',
            self::LeadRequestRejected => 'Antrag der Einrichtungsleitung abgelehnt',
            self::StaffTransferred => 'Mitarbeiter innerhalb der Organisation dauerhaft versetzt',
            self::StaffSecondmentCreated => 'Befristete Abordnung / Aushilfe angelegt',
            self::StaffSecondmentCancelled => 'Befristete Abordnung / Aushilfe beendet oder storniert',
            self::UserPromoted => 'Benutzerkonto innerhalb der Organisation aufgestuft',
            self::CarrierLogoUpdated => 'Organisations-Logo aktualisiert',
            self::CarrierLogoDeleted => 'Organisations-Logo entfernt',
            self::CarrierLogoPlacementUpdated => 'Zentrale Logo-Anordnung aktualisiert',
            self::FacilityLogoUpdated => 'Einrichtungs-Logo aktualisiert',
            self::FacilityLogoDeleted => 'Einrichtungs-Logo entfernt',
            self::SupportTicketCreated => 'Support-Meldung erstellt',
            self::SupportTicketUpdated => 'Support-Meldung aktualisiert',
            self::SupportTicketResolved => 'Support-Meldung als erledigt markiert',
            self::SupportTicketMessagePosted => 'Support-Meldung kommentiert / Rueckfrage gesendet',
            self::SupportTicketSelfResolved => 'Support-Meldung durch Melder erledigt',
            self::SupportTagDeleted => 'Support-Tag geloescht',
            self::TimesheetSigned => 'Monats-Zeiterfassung elektronisch unterschrieben (EES)',
            self::TimesheetResignedAfterChange => 'Monats-Zeiterfassung nach Aenderung erneut unterschrieben (EES)',
            self::TimesheetModifiedAfterSignature => 'Bereits unterschriebene Monats-Zeiterfassung nachtraeglich geaendert',
            self::CarrierEesVisibilityUpdated => 'Sichtbarkeitsrichtlinie fuer digitale Unterschriften (EES) aktualisiert',
            self::FacilityEesVisibilityUpdated => 'Einrichtungs-Sichtbarkeit fuer digitale Unterschriften (EES) aktualisiert',
        };
    }

    /**
     * @return list<string>
     */
    public static function eesActionValues(): array
    {
        return [
            self::TimesheetSigned->value,
            self::TimesheetResignedAfterChange->value,
            self::TimesheetModifiedAfterSignature->value,
            self::CarrierEesVisibilityUpdated->value,
            self::FacilityEesVisibilityUpdated->value,
        ];
    }

    /**
     * @return list<string>
     */
    public static function userAndRoleActionValues(): array
    {
        return [
            self::UserCreated->value,
            self::UserUpdated->value,
            self::UserActivated->value,
            self::UserDeactivated->value,
            self::UserDeleted->value,
            self::UserDelegatedPermissionsUpdated->value,
            self::UserEmailChangedByAdmin->value,
            self::UserAutoDeactivated->value,
            self::UserRetentionAnonymized->value,
            self::UserPromoted->value,
            self::PermissionGroupCreated->value,
            self::PermissionGroupUpdated->value,
            self::PermissionGroupDeleted->value,
            self::CliSuperAdminCreated->value,
            self::CliAdminCreated->value,
            self::MfaTotpEnabled->value,
            self::MfaTotpDisabled->value,
            self::MfaRecoveryCodesRegenerated->value,
            self::MfaRecoveryCodeUsed->value,
            self::MfaVerificationFailed->value,
            self::MfaAdminReset->value,
            self::PasskeyRegistered->value,
            self::PasskeyDeleted->value,
            self::PasskeyLoginSucceeded->value,
        ];
    }

    /**
     * @return list<string>
     */
    public static function exportActionValues(): array
    {
        return [
            self::FacilityDataExported->value,
            self::ExportPasswordUpdated->value,
            self::EncryptionKeyRotated->value,
            self::LegacyFieldsEncrypted->value,
        ];
    }
}
