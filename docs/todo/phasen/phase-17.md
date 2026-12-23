# Phase 17: Sicherheit, UX-Feinschliff, Redesign & Dark Mode

## Geplante Meilensteine

- [x] **Phase 17A:** Automatischer Idle-Timeout (Normal-Login & Kiosk) mit serverseitiger Durchsetzung, sichtbarem Live-Countdown, Tab-Wakeup-Resync, gedrosseltem Aktivitaets-Heartbeat, Multi-Tab-Sync, Vorwarn-`<dialog>`, SuperAdmin-Grenzen/Standards und Benutzereinstellungen
- [ ] **Phase 17B:** Ehrliche, intuitive Sidebar-Menuefuehrung (aufklappbare Untermenues, Oberpunkte als Uebersichtsseiten, direkte Unterpunkte inkl. direkter "Meine Zeiterfassung" fuer Mitarbeitende)
- [ ] **Phase 17C:** Einheitliches, laienverstaendliches Einstellungs- & `(i)`-Hilfe-Konzept (Sortierung, Tabs, klare Wirkungsbeschreibungen & Kita-Praxisbeispiele auf allen Einstellungsseiten)
- [ ] **Phase 17D:** Modernes Redesign fuer "Wochenplan" & "Mein Dienstplan" (Fokus-Wochenkarte fuer Mitarbeitende, entschlackte Planer-Werkzeugleiste, ruhige rahmenfreie Zellen im Variante-A-Design)
- [ ] **Phase 17E:** Dark Mode (1-Klick-Umschalter im Header, Speicherung im Benutzerprofil + Cookie vor dem Login, 100 % CSP- & FOUC-frei, garantierter Hell-Druck in `@media print` & Dompdf)

---

## Umsetzungsprotokoll (append-only)

### Phase 17A: Automatischer Idle-Timeout (Normal-Login & Kiosk)

- **Datum:** 2026-12-24
- **Status:** Abgeschlossen (Code + Migration + Tests + Doku-Sync)
- **Contracts & Policy (`src/Contracts/Security/`):**
  - `IdleTimeoutPolicy`, `IdleTimeoutSessionKeys` (`_identity.idle_expires_at`, `_kiosk_idle_expires_at`), `IdleTimeoutSettingsDto`, `IdleTimeoutViewContext`, `IdleTimeoutClockInterface`, `IdleTimeoutContextProviderInterface`, `SystemIdleTimeoutSettingsProviderInterface`.
  - Grenzen & Defaults: Min `30-1800s` (Default `30s`), Max `30-14400s` (Default `1800s` / `30 min`), Normal-Standard `900s` (`15 min`), Kiosk-Standard `60s`, Vorwarnzeit `5-300s` (Default `30s`).
  - Dynamisches Laufzeit-Clamping: Timeout auf `[min, max]`, Vorwarnzeit `Y` auf `[5, min(300, max(5, floor(effectiveTimeout / 2)))]`.
- **Datenbank & Migration (`migrations/Version20261223234500.php`):**
  - MariaDB/MySQL- und SQLite-kompatible Erweiterung von `system_security_settings` (5 Spalten), `app_user` (`idle_timeout_seconds`, `idle_warning_seconds` nullable) und `facility` (`kiosk_idle_timeout_seconds_override` nullable).
- **Backend, Sicherheit & Routen:**
  - `SessionIdleTimeoutController`: `GET /session/idle-status` (`app_session_idle_status`), `POST /session/keepalive` (`app_session_keepalive`), `GET /kiosk/{facilityId}/session/idle-status` (`app_kiosk_session_idle_status`), `POST /kiosk/{facilityId}/session/keepalive` (`app_kiosk_session_keepalive`). Non-extending Status vs. CSRF-geschuetzter Keepalive ohne Wiederbelebung abgelaufener Sitzungen; strikte Kiosk-Hard-Firewall-Isolation (`403` bei Scope-Verletzung, `Cache-Control: no-store, private`).
  - `SessionIdleTimeoutSubscriber`, `KioskSessionRestrictionSubscriber`, `KioskLogoutRedirectSubscriber`, `MfaEnforcementSubscriber`, `SessionIdleTimeoutContextProvider`, `SystemIdleTimeoutClock`, `IdleTimeoutExtension` (`idle_timeout_context()`).
  - `SystemSecuritySettingsController` (`/admin/security-settings`) fuer globale Grenzen/Standards; `FacilityController` (`/facilities/{id}/settings`) fuer optionales Kiosk-Override; `AccountSecurityController` (`POST /account/security/session-timeout`, `identity_security_session_timeout_save`, Audit-Action `account.idle_timeout_preferences_updated`).
  - `LoginController` (`/login?reason=timeout`) und `KioskController` (`/kiosk/{facilityId}?reason=timeout`) mit `timeoutNotice`-Warnbanner.
- **Frontend & CSP (`assets/session/idle-timeout.ts`, `templates/components/_idle_timeout_dialog.html.twig`, `assets/styles/app.css`):**
  - Clock-Skew-Kompensation (`serverNowMs - Date.now()`), Live-Countdown-Pill (`[data-idle-countdown]`) in Topbar und Kiosk, passive Aktivitaets-Listener, gedrosselter Keepalive (`5-15s`), `500 ms` Tab-Wakeup-Resync (`visibilitychange`/`focus`/`online`), Multi-Tab-Sync (`BroadcastChannel` + `localStorage`-Fallback), Ablauf-Verifikation vor Redirect sowie `#idle-timeout-warning-dialog` (kein Escape-/Backdrop-Close).
- **Tests:**
  - Neu: `tests/Unit/Security/IdleTimeoutPolicyTest.php`, `tests/Functional/Security/IdleTimeoutWorkflowTest.php`, `tests/Support/MutableIdleTimeoutClock.php`.
  - Aktualisiert: `tests/Unit/Identity/SessionIdleTimeoutSubscriberTest.php`, `tests/Functional/SecurityHardeningTest.php`, `tests/Functional/MigrationsSchemaSyncTest.php`, `tests/Functional/DatabaseWebTestCase.php`, `tests/Functional/Identity/AccountSelfServiceTest.php`, `tests/Functional/KioskLoginAndAvatarWorkflowTest.php`, `tests/Functional/KioskUxAndPwaWorkflowTest.php`, `tests/Functional/Milestone10C3TimeTrackingWorkflowTest.php`.
- **Doku-Sync:**
  - `docs/benutzerhandbuch/01-erste-schritte-und-login.md`, `02-admin-traeger-und-einrichtungen.md`, `05-stempeluhr-kiosk-und-antraege.md`
  - `docs/entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md`, `04-frontend-styling-und-csp.md`
  - `docs/url-uebersicht.md`, `docs/todo/phasen/phase-17.md`
