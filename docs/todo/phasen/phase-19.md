# Phase 19: Mail-System 2.0, Outbox-Queue, Mandanten-Cronjobs & Double-Opt-In

**Status:** `[ ]` Geplant (nach Phase 17E und Phase 18A/18B)
**Fokus:** Zuverlaessiger, gedrosselter E-Mail-Versand ohne Provider-Limit-Abbrueche, garantierte 1-aus-3-Absenderaufloesung ohne Doppelversand, optionaler eigener Mail-Cronjob je Organisation/Einrichtung mit Step-Up-Schutz, Double-Opt-In bei Eigen-Aenderung der E-Mail-Adresse sowie zentrale Cronjob- und Spam-Schutz-Dokumentation.

---

## Checkliste

- [x] **19A - E-Mail-Aenderung mit Double-Opt-In & Fake-zu-Echt-Upgrade**
- [x] **19B - Strenger System-Fallback (Standard AUS) & garantierte 1-aus-3-Absenderaufloesung**
- [x] **19C - Datenbank-Outbox (`mail_outbox`), Rate-Limits, Prioritaeten & globaler Mail-Cron**
- [x] **19D - Optionaler eigener Mail-Cronjob pro Organisation/Einrichtung (Step-Up & `cron-job.org`-Vorlage)**
- [x] **19E - Zentrale Cronjob-Doku (`docs/betrieb-und-cronjobs.md`) & Provider-Spam-Guide**

---

## Detailanforderungen

### 19A: Double-Opt-In bei Eigen-Aenderung & Fake-zu-Echt-Upgrade

- **Geltungsbereich (wichtige Ausnahme):**
  - Legt Einrichtungsleitung, Regionalleitung, Organisation oder Admin ein Konto mit **echter E-Mail-Adresse** an, ist diese **sofort aktiv ohne Bestaetigungslink**.
  - Das Double-Opt-In greift ausschliesslich, wenn ein Benutzer unter `/account/security` **selbst** seine E-Mail-Adresse aendert - sowohl bei `Echt -> Neue Echt` als auch beim Wechsel von einer fiktiven Login-Adresse (`is_fictional_email = true`) auf eine echte E-Mail-Adresse.
- **Ablauf & Sicherheit:**
  - Speicherung auf `app_user` (`pending_email`, `pending_email_token_hash` via SHA-256, `pending_email_expires_at`, z. B. 24 Stunden gueltig; Multi-Plattform-Migration MariaDB/MySQL + SQLite).
  - Bis zur Bestaetigung bleibt die bisherige Login-Adresse unveraendert gueltig.
  - Erst nach Klick auf den Bestaetigungslink in der neuen Mailbox wird die neue E-Mail uebernommen, `is_fictional_email` automatisch auf `false` gesetzt (Mail-Versand damit freigeschaltet), `pending_*` geleert und ein Audit-Log-Eintrag geschrieben.
  - Abbruch-/Neu-Senden-Option direkt in `/account/security`, geschuetzt gegen Spam-Missbrauch (Rate-Limit).

### 19B: System-Mail-Fallback & Garantierter Schutz vor Doppelversand

- **System-Mail-Fallback standardmaessig AUS:**
  - Der globale Schalter ("Globalen E-Mail-Fallback fuer alle Organisationen/Einrichtungen erlauben") bleibt erhalten, steht aber standardmaessig auf **AUS**.
  - Die System-E-Mail-Adresse dient im Standard ausschliesslich System- und Erst-Bestaetigungen (z. B. Anlage eines Organisations-/Traegerkontos).
  - Zusaetzlicher Schalter **pro Organisation** (nur durch Admin/SuperAdmin setzbar, Standard **AUS**): _"Darf System-Mail als Fallback mitbenutzen"_.
- **Strenge 1-aus-3-Absenderaufloesung (0 Doppelversand):**
  - Beim Einreihen jeder Mail wird **einmalig** exakt **eine** zustaendige `mail_config_id` bestimmt:
    1. Aktive Einrichtungs-Mailkonfiguration -> fertig (Organisations-Mail wird NIEMALS zusaetzlich genutzt).
    2. Sonst aktive Organisations-Mailkonfiguration -> fertig.
    3. Sonst System-Fallback nur dann, wenn global UND fuer diese Organisation freigegeben.
    4. Sonst sauberer Verzicht ohne Fehler (In-App-Glocke bleibt aktiv).
- **Berechtigungen fuer Einrichtungsmail & Mail-Cron:**
  - Einrichtungs-E-Mail-Einstellungen und eigener Einrichtungs-Mail-Cron duerfen standardmaessig nur von der **Organisation** (sowie **Regionalleitung**, falls ihr dieses Recht vergeben wurde) und Admin/SuperAdmin bearbeitet werden.
  - **Einrichtungsleitung** hat standardmaessig **keinen Zugriff** auf Einrichtungs-Mailanbieter oder Mail-Cron (nur wenn ihr explizit eine delegierbare Berechtigung dafuer erteilt wurde).
- **Antwort-Adresse (`Reply-To`):**
  - Bestehende `Reply-To`-Konfiguration bleibt vollstaendig erhalten und wird unveraendert ueber die Outbox mitgesendet.

### 19C: Datenbank-Outbox (`mail_outbox`), Rate-Limits & Globaler Mail-Cron

- Neue Multi-Plattform-Tabelle `mail_outbox` (Status `pending`, `processing`, `sent`, `failed`; Prioritaet; `mail_config_id`; `attempts`; `next_attempt_at`; `locked_at`; sanitized `last_error` ohne Secrets/Passwoerter).
- **Prioritaeten:** Sicherheits- und Einzelmails (E-Mail-Bestaetigung, Passwort-Reset, Test-Mail) erhalten hohe Prioritaet vor Sammel-Dienstplanmails.
- **Konfigurierbare Versand-Limits je Mail-Konfiguration:**
  - Max. Mails pro Cron-Lauf (Batch-Groesse), max. Mails pro Stunde und max. Mails pro Tag (Schutz gegen Limits kostenloser oder guenstiger Mail-Tarife).
  - Automatisches Retry mit exponentiellem Backoff bei temporaeren `4xx`-Fehlern; atomarer `locked_at`-Claim verhindert parallele Doppelverarbeitung.
- **Globaler Mail-Cron (CLI + token-geschuetzter HTTP-Endpunkt):**
  - Verarbeitet alle System-Mails sowie die Outbox aller Organisationen und Einrichtungen, die **keinen** eigenen Mail-Cron aktiviert haben.

### 19D: Optionaler Eigener Mail-Cronjob pro Organisation & Einrichtung

- **Explizit Opt-In (Standard AUS):**
  - Selbst wenn eine Organisation oder Einrichtung einen eigenen Mailanbieter konfiguriert hat, ist der eigene Mail-Cron standardmaessig **deaktiviert** (der globale System-Cron versendet deren Outbox regulaer mit).
  - Erst wenn der Schalter _"Eigenen Mail-Cronjob aktivieren"_ bewusst eingeschaltet wird, ueberspringt der globale System-Cron diese `mail_config_id` und die eigene Cron-API uebernimmt den Versand (z. B. alle 60 Sekunden statt alle 10 Minuten).
- **Geheimnis & Step-Up-Schutz:**
  - Das Cron-Geheimnis kann in den Mail-Einstellungen selbst festgelegt oder sicher generiert werden und wird mit `APP_ENCRYPTION_KEY` verschluesselt in der Datenbank gespeichert (timing-safe Vergleich beim Aufruf).
  - Das **Anzeigen von Cron-URL und Geheimnis** ist ausschliesslich nach frischer **Step-Up-Bestaetigung** (Passwort bzw. Passwort + TOTP oder Passkey) moeglich.
- **Fertige `cron-job.org`-Vorlage direkt im UI:**
  - Neben URL und Geheimnis erscheint eine kopierfertige Standard-Anleitung (z. B. fuer `cron-job.org`: Methode `POST`, Ziel-URL, Header `X-Mail-Cron-Token`, empfohlenes Intervall alle 60 Sekunden, Timeout 30 s).

### 19E: Zentrale Cronjob-Dokumentation & Spam-Schutz-Guide

- Neue Datei **`docs/betrieb-und-cronjobs.md`**:
  - Vollstaendige Uebersicht aller Cronjobs im System (Systemwartung/DSGVO-Aufbewahrung, globaler Mail-Cron, optionale Mandanten-/Einrichtungs-Mail-Crons) inkl. CLI-Befehlen fuer VServer, HTTP-Endpunkten fuer Shared Hosting und `cron-job.org`-Beispielen.
- **Spam-Schutz-Guide** (in `docs/betrieb-und-cronjobs.md` sowie als laienverstaendliche `(i)`-Hilfen in den Mail-Einstellungen):
  - Software-Regeln (`From`-Abgleich, `Reply-To`, 1-zu-1-Versand ohne Massen-BCC, Multipart `text/plain` + `text/html`, Drosselung) und DNS-Grundlagen (SPF, DKIM, DMARC).
  - Konkrete Praxis-Anleitungen fuer **IONOS Mail**, **Strato Mail**, **Google Mail / Google Workspace** (App-Passwort / OAuth2), **Microsoft 365 / Exchange Online & Exchange Server** (Graph API / SMTP AUTH / OAuth2 / Sende-Limits) sowie **Brevo / Resend**.

---

## Umsetzungsprotokoll (append-only)

_(Eintraege werden nach Abschluss der Teilphasen hier angehaengt.)_ .

### Phase 19-1 (19A + 19B) - Abgeschlossen (2026-12-25)

- **19A (Double-Opt-In & `Fake -> Real`-Upgrade):**
  - Multi-Plattform-Migration `migrations/Version20261225120000.php` (MariaDB/MySQL & SQLite) fuer `app_user.pending_email`, `pending_email_token_hash` (Index `idx_app_user_pending_email_token`), `pending_email_expires_at`.
  - `EmailChangeTokenPolicy` (32 Zufallsbytes / SHA-256-Hash / `hash_equals` / 24h TTL / Einmalverwendung), `EmailChangeRateLimiter` (max. 3 Anfragen / 15 Min., 60s Resend-Cooldown), `ChangeOwnEmailHandler` (`handle`, `resend`, `cancel`, `findValidPendingUser`, `confirm`) und `AccountSecurityController`-Routen (`POST /account/security/email`, `/email/resend`, `/email/cancel`, `GET|POST /account/email-confirm/{token}` mit 2-Schritt-Bestaetigung, `PUBLIC_ACCESS`, `Referrer-Policy: no-referrer`, `Cache-Control: no-store`).
  - Bei Bestaetigung automatisches Upgrade von fiktiver Login-Adresse auf echte E-Mail (`is_fictional_email = false`), Audit-Events (`account.email_change_requested`, `account.email_change_cancelled`, `account.email_changed`). Administrative Kontoanlage mit echter E-Mail bleibt ohne DOI sofort aktiv; Admin-E-Mail-Aenderung leert offene `pending_email*`-Felder.
- **19B (Strenger System-Fallback & 1-aus-3-Absenderaufloesung):**
  - Migration `Version20261225120000` ergaenzt `allow_system_mail_fallback` (`DEFAULT 0`) auf `carriers` und `facility` und stellt `mail_configurations.global_fallback_allowed` standardmaessig auf `0` um (`MailConfigurationEntity`, `DoctrinePasswordResetAvailability`).
  - `MailConfigurationResolver` und `OutboundMailerService` erzwingen strikte 1-aus-3-Aufloesung ohne Doppelversand (Einrichtung > Traeger > System-Fallback nur bei `global_fallback_allowed && tenantFallbackAllowed`; reine System-Mails separat ueber `$isSystemLevelMail`).
  - `TenantMailFallbackPolicyUpdaterInterface` (`DoctrineTenantMailFallbackPolicyUpdater`), Opt-In-Toggles in `/carriers`, `/carriers/{carrierId}/mail-settings/fallback-toggle` und `/facilities/{facilityId}/mail-settings/fallback-toggle` (nur Admin/SuperAdmin; eigenstaendige Einrichtungen ohne Traeger) inkl. Audit-Event `mail.tenant_fallback_toggled`.
  - Neues Recht `Permission::FacilityManageMailSettings` (`facility.manage_mail_settings`): standardmaessig nur `SuperAdmin`, `Admin`, `Carrier`; fuer `ROLE_LEITUNG` standardmaessig gesperrt (`403`, Navigation/Button ausgeblendet) und ueber `DelegationCeiling` gezielt delegierbar.
- **Tests & Doku-Sync:** Unit- und Funktionaltests u. a. in `MailDoubleOptInAndFallbackWorkflowTest`, `MailConfigurationResolverTest`, `MailConfigurationWorkflowTest`, `AccountSelfServiceTest`, `MigrationsSchemaSyncTest`, `FacilitySubnavConsistencyTest`, `FacilityAccessVoterTest`, `EffectivePermissionResolverTest`, `AppShellNavigationBuilderTest` sowie Doku-Sync in `docs/benutzerhandbuch/01-...`, `02-...`, `07-...`, `docs/entwickler/03-...`, `docs/url-uebersicht.md` und `docs/todo/phasen/phase-19.md`.

### Phase 19-2 (19C + 19D + 19E) - Abgeschlossen (2026-12-25)

- **19C (Datenbank-Outbox, Rate-Limits & globaler Mail-Cron):**
  - Multi-Plattform-Migration `migrations/Version20261226100000.php` (MariaDB/MySQL & SQLite) fuer `mail_outbox` (`status`, `priority`, `attempts`, `max_attempts`, `next_attempt_at`, `locked_at`, `sent_at`, `last_error`, `#[EncryptedField]` auf `body_text`/`body_html`, 4 Indizes) sowie `mail_configurations` (`rate_limit_per_run` Default `20`, `rate_limit_per_hour` Default `60`, `rate_limit_per_day` Default `300`, `custom_cron_enabled` Default `0`, `custom_cron_secret_encrypted`, `custom_cron_last_run_at`, Index `idx_mail_config_custom_cron`).
  - `MailOutboxProcessor`, `MailOutboxBackoffPolicy` (Stale-Lock `300 s`, Retention `30` Tage, exponentielles Backoff `+120 s / +600 s / +1800 s / +7200 s`, sofortiges `failed` bei permanenten SMTP/HTTP-Fehlern, Body-Scrubbing nach Versand bei `priority >= High`), `MailOutboxPriority` (`High = 100` fuer Passwort-Reset/DOI, `Normal = 50`, `Low = 10` fuer `SchedulePublished`), `SecretSanitizer` sowie CLI `app:mail:process-outbox` (`--config-id`, `--limit`, `--dry-run`, `--no-purge`).
  - Globaler Endpunkt `POST /cron/mail-outbox` (`CronMailOutboxController`, `APP_CRON_TOKEN`, timing-safe `CronTokenHeaderMatcher`, Rate-Limit via `CronFailureRateLimiterAdapter`, `Cache-Control: no-store, private`, `Referrer-Policy: no-referrer`, rein numerisches JSON ohne PII; ueberspringt `custom_cron_enabled = true`).
- **19D (Optionaler eigener Mail-Cronjob & Step-Up-Reveal):**
  - Mandanten-Endpunkt `POST /cron/mail-outbox/{configId}` (Opt-In, Standard AUS; `custom_cron_secret_encrypted` via `APP_ENCRYPTION_KEY` und in `NotificationsFieldEncryptionRotationParticipant` registriert; timing-safe `X-Mail-Cron-Token`/`Authorization: Bearer`, Query-Tokens ignoriert, Rate-Limit pro `configId` + IP).
  - Step-Up-Reveal via `POST /carriers/{carrierId}/mail-settings/cron/reveal` und `POST /facilities/{facilityId}/mail-settings/cron/reveal` (`TenantStepUpVerifier`, `TenantStepUpPasskeyController` unter `/security/step-up/passkey/options|verify`, `ACTION_MAIL_CRON_REVEAL`, `Cache-Control: no-store, private`, Audit-Events `mail.custom_cron_*` & `mail.step_up_failed`) inkl. UI-Outbox-Badges, Limit-Einstellungen, Geheimnis-Generator und kopierfertiger `cron-job.org`-60s-Vorlage in `templates/notifications/mail_settings.html.twig` / `assets/notifications/mail-settings.ts`.
- **19E (Zentrale Cronjob-Doku, Spam-Schutz-Guide & Doku-Sync):**
  - Neu erstellt: `docs/betrieb-und-cronjobs.md` (vollstaendige Uebersicht aller 3 Cronjobs, `cron-job.org` & `crontab`/`systemd`-Anleitungen, Prioritaeten/Rate-Limits/Backoff, SPF/DKIM/DMARC sowie Praxis-Guides fuer IONOS, Strato, Google Mail / Workspace, Microsoft 365 / Exchange Online & Server sowie Brevo / Resend).
  - Aktualisiert: `docs/benutzerhandbuch/02-admin-traeger-und-einrichtungen.md`, `docs/entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md`, `docs/entwickler/05-entwicklung-tests-migrationen-und-deployment.md`, `docs/url-uebersicht.md` und `docs/todo/phasen/phase-19.md`. Phase 19 ist damit zu 100 % abgeschlossen.
