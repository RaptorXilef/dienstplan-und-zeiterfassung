# Benachrichtigungen (Glocke) & Multi-Provider-E-Mail-Versand (Phasen 10B & 11)

## 1. Phase 10B [Umgesetzt] - In-App-Benachrichtigungszentrum (`src/Notifications/`)

- **Isolierter Vertical Slice `src/Notifications/`** (Deptrac-geschuetzt), erreichbar ueber schlanken Contract `NotificationDispatcherInterface` in `src/Contracts/Notifications/`.
- **Glocke im Header:** Zeigt bei ungelesenen Mitteilungen einen kompakten Zaehler-Badge und oeffnet die Benachrichtigungs-Uebersicht (`/notifications`) fuer verpasste und aktuelle Meldungen.
- **Funktionen:** Als gelesen markieren (einzeln & alle), Filter (Ungelesen / Alle), Direkt-Link zur jeweiligen Aktion (z. B. Tauschanfrage annehmen/ablehnen, Zeitanpassung pruefen, eigener Dienstplan).
- **Unterstuetzte Ereignisse (ab 10B):**
  - Eingehende Tauschanfrage (an Tauschpartner)
  - Entscheidung ueber Tauschanfrage: angenommen oder abgelehnt inkl. Tauschzeiten und optionalem Grund (an Antragsteller)
  - Eingehender Antrag "Zeit anpassen" (an zustaendige Dienstplaner & Leitung)
  - Entscheidung ueber "Zeit anpassen": angenommen oder abgelehnt inkl. Zeiten und optionalem Grund (an Mitarbeiter)
  - Entscheidungen ueber Abwesenheits- und Zeitkorrektur-Antraege (an Mitarbeiter)

## 2. Phase 11A [Umgesetzt] - Multi-Provider-E-Mail-Infrastruktur, 3-Stufen-Hierarchie & Test-Mail

### 2.1 3-Stufen-Konfigurationshierarchie (`src/Notifications/` + `NotificationsDomain`)

- [x] **Einrichtung (Tier 1, optional, `/facilities/{facilityId}/mail-settings`):** Kann bei Bedarf einen eigenen E-Mail-Ausgang hinterlegen (ueberschreibt Traeger). Geschuetzt ueber `Permission::FacilityManageSettings`.
- [x] **Traeger (Tier 2, Primaer-Ebene, `/carriers/{carrierId}/mail-settings`):** Konfiguriert den E-Mail-Ausgang fuer alle zugehoerigen Einrichtungen (`ROLE_SUPER_ADMIN`, `ROLE_ADMIN`, eigener `ROLE_CARRIER`).
- [x] **Globaler Fallback (Tier 3, optional, `/admin/mail-settings`):** Exklusiv durch `ROLE_SUPER_ADMIN` pflegbar inkl. Master-Schalter (`globalFallbackAllowed`), um den globalen Fallback systemweit vollstaendig zu sperren.
- [x] **Verschluesselung & Schluesselrotation:** Alle Mail-Secrets (`smtpPassword`, `oauthClientSecret`, `oauthRefreshToken`, `apiKey`) werden ueber das gemeinsame `SecretEncryptorInterface` (AES-256-GCM `v2:` mit `APP_ENCRYPTION_KEY` / `APP_ENCRYPTION_KEY_PREVIOUS`) verschluesselt gespeichert, niemals im HTML zurueckgegeben und ueber `MailSecretRotationParticipant` automatisch bei Schluesselrotation mitrotiert.
- [x] **Verbindungstest ("Test-Mail senden"):** CSRF- und Voter-geschuetzte Test-Mail-Aktion auf allen drei Ebenen mit Secret-Bereinigung (`SecretSanitizer`) in Fehlermeldungen, DB-Status (`last_test_*`) und Audit-Log (`mail.config_test_sent`).
- [x] **SSRF- & Fiktiv-Adress-Schutz:** OAuth2-Token-URLs akzeptieren ausschliesslich oeffentliche HTTPS-Endpunkte (`MailConfigurationValidator`). `FictionalEmailGuard` erkennt und ueberspringt fiktive Traeger-Login-Adressen (`*@{shortCode}.{suffix}`, `.local`, `.invalid`, `.test`).

### 2.2 Unterstuetzte Versand-Schnittstellen (Ausgang)

Umgesetzt mit `symfony/mailer`, `symfony/http-client` und `symfony/html-sanitizer` (PHP 8.3 & Shared-Hosting-kompatibel):

- [x] **SMTP (`smtp`):** STARTTLS / SMTPS / lokales Relay mit Benutzername + Passwort
- [x] **SMTP mit OAuth2 (`smtp_oauth2`):** XOAUTH2-Access-Token via Refresh-Token- oder Client-Credentials-Flow (Microsoft 365 / Google Workspace)
- [x] **Microsoft Graph API (`microsoft_graph`):** Azure AD / Entra ID OAuth2 Client Credentials -> `sendMail`-Endpunkt (ohne SMTP AUTH)
- [x] **Brevo REST API (`brevo_api`):** Transaktionaler Versand ueber `https://api.brevo.com/v3/smtp/email`
- [x] **Resend REST API (`resend_api`):** Transaktionaler Versand ueber `https://api.resend.com/emails`
- [x] **Sendmail (`sendmail`):** Optionaler lokaler MTA mit festem sicherem Kommando (`/usr/sbin/sendmail -bs`)
- Hinweis: IMAP und POP3 sind reine Abruf-Protokolle (kein Versand) und werden fuer den E-Mail-Ausgang nicht benoetigt.

## 3. Phase 11B [Umgesetzt] - Ereignisgesteuerter Mail-Versand, "Fertigstellen & Senden" & Passwort-Reset

Aufbauend auf `OutboundMailerPortInterface`, `MailTriggerType` und `MailTriggerSettings` aus Phase 11A (inkl. persoenlichem Nutzer-Opt-In unter `/account/security` ueber `UserMailPreferences` & `MailRecipientLookupInterface`; fiktive Login-Adressen werden ueber `FictionalEmailGuard` sauber uebersprungen; Ausfall des Mailservers blockiert oder rollt niemals Fachworkflows zurueck):

- [x] **Benachrichtigungen (`Notifications`):** Eingehende Tauschanfragen, Zeitanpassungs-Antraege und nachtraegliche Stempelzeit-Korrekturen im Vier-Augen-Prinzip (`TimeRecordEditConfirmationRequired`).
- [x] **Antrags-Entscheidungen (`RequestDecisions`):** Annahme oder Ablehnung (Diensttausch, Zeitanpassung, Urlaub, AZV, RT, Mehrzeitabbau, Zeitkorrektur) inkl. optionalem Grund.
- [x] **Eigene Dienstplanaenderungen (`OwnScheduleChanges`):** Automatischer Diff pro Mitarbeiter (`EmployeeWeekChangeDetector`) beim Speichern des Wochenplans mit Benachrichtigung ausschliesslich an betroffene Mitarbeitende.
- [x] **Dienstplan "Fertigstellen & Senden" (`SchedulePublish`):** Button + `<dialog>` (inkl. Hinweis bei ungespeicherten Aenderungen und optionaler Team-Nachricht) im Wochenplan fuer Planer/Leitung (`POST /facilities/{facilityId}/schedule/{year}/{week}/publish`) -> alle aktiven verknuepften Mitarbeitenden im Planungsbereich erhalten eine Glocke-Benachrichtigung; Mitarbeitende mit aktiviertem persoenlichem Opt-In erhalten zusaetzlich ausschliesslich ihre eigenen Dienstzeiten per E-Mail.
- [x] **Passwort vergessen (`PasswordReset`, optional):** Selbstbedienungs-Passwort-Reset (`/forgot-password` & `/reset-password/{token}`) mit 60-Minuten-Einmal-Token (nur SHA-256-Hash in `password_reset_tokens`), IP-/E-Mail-Rate-Limiting, strenger Non-Enumeration, vollstaendiger Erhaltung bestehender MFA (TOTP/Passkeys) und bedingtem Link auf `/login` ueber `PasswordResetAvailabilityInterface`.
