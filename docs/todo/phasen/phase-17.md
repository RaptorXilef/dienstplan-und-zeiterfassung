# Phase 17: Sicherheit, UX-Feinschliff, Redesign & Dark Mode

## Geplante Meilensteine

- [x] **Phase 17A:** Automatischer Idle-Timeout (Normal-Login & Kiosk) mit serverseitiger Durchsetzung, sichtbarem Live-Countdown, Tab-Wakeup-Resync, gedrosseltem Aktivitaets-Heartbeat, Multi-Tab-Sync, Vorwarn-`<dialog>`, SuperAdmin-Grenzen/Standards und Benutzereinstellungen
- [x] **Phase 17B:** Ehrliche, intuitive Sidebar-Menuefuehrung (aufklappbare Untermenues, Oberpunkte als Uebersichtsseiten, direkte Unterpunkte inkl. direkter "Meine Zeiterfassung" fuer Mitarbeitende)
- [x] **Phase 17C:** Einheitliches, laienverstaendliches Einstellungs- & `(i)`-Hilfe-Konzept (Sortierung, Tabs, klare Wirkungsbeschreibungen & Kita-Praxisbeispiele auf allen Einstellungsseiten)
- [x] **Phase 17D:** Modernes Redesign fuer "Wochenplan" & "Mein Dienstplan" (Fokus-Wochenkarte fuer Mitarbeitende, entschlackte Planer-Werkzeugleiste, ruhige rahmenfreie Zellen im Variante-A-Design)
- [x] **Phase 17E:** Dark Mode (1-Klick-Umschalter im Header, Speicherung im Benutzerprofil + Cookie vor dem Login, 100 % CSP- & FOUC-frei, garantierter Hell-Druck in `@media print` & Dompdf)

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

### Phase 17B: Ehrliche, intuitive Sidebar-Menuefuehrung (2-stufige Untermenues)

- **Datum:** 2026-12-24
- **Status:** Abgeschlossen (Code + PHPStan-Fixes + Tests + Doku-Sync)
- **Navigation-DTO & Builder (`src/SharedKernel/Infrastructure/Twig/Navigation/`):**
  - `NavItem`: erweitert um `children` (`list<NavItem>`, strikt 2-stufig), `hasActiveChild` (`bool`), `subKey` (`?string`) sowie `hasChildren(): bool`.
  - `AppShellNavigationBuilder` (inkl. injizierter `ClockInterface` fuer aktuelle Monats-/Jahres-Links wie `Sammel-Zeiterfassung` und `Jahreswechsel` nach `annualSummaryCutoffDate`): Helper `withChildren()` setzt `isActive: $hasActiveChild ? false : $parent->isActive` (Single-`aria-current="page"`-Invariante). `finalizeGroup()` und `build()` beruecksichtigen `hasActiveChild` bzw. aktive Kind-Eintraege fuer Gruppen-Auto-Expansion und Topbar-Breadcrumb.
  - Neue aufklappbare 2-stufige Untermenues:
    - `reporting` (`Berichte & Jahresabschluss` / `Team-Berichte`): `Monats-Zeiterfassung`, `Sammel-Zeiterfassung`, `Bereichs- & Etagenplan`, `Mitarbeiter-Kalender` (bei verknuepfter `Leitung`/`Planer` ueber `/reports#calendar` mit `id="calendar"` in `templates/reporting/index.html.twig` ohne doppelte Hrefs), `Jahreszusammenfassung`, `Jahreswechsel`.
    - `facility_settings` (`Einstellungen`): `Notiz- & Code-Vorlagen`, `E-Mail-Ausgang`, optional `Datenexport`.
    - `automation` (`Automatisierung`): `Auto-Planer`.
    - `my_schedule` (`Mein Dienstplan`, verknuepfte `Mitarbeiter`): `Mein Kalender`, `Tausch & Zeit anpassen`, `Meine Tagesereignisse`.
    - `my_reporting` (`Meine Zeiterfassung`, verknuepfte `Mitarbeiter`, Elternlink direkt auf eigene aktuelle Monats-Zeiterfassung): `Mein Zeitraumplan`, optional `Bereichsplan`, optional `Berichte-Uebersicht`.
- **Frontend, Split-Row-Markup & Styling:**
  - `templates/_partials/_app_sidebar.html.twig`: Split-Row `<div class="app-nav-item-row">` mit `<a class="app-sidebar-link">` (Uebersicht / Hub / eigene Zeiterfassung) und separatem `<button class="app-nav-sub-toggle">` (`aria-expanded`, `aria-controls`, `data-nav-sub-toggle`, `data-has-active-child`), zugehoerige `<ul class="app-nav-sublist">` (`hidden` bei `!hasActiveChild`) und kompakte `.app-sidebar-sublink`.
  - `assets/ui/app-shell.ts`: `initNavSubitems()` mit `localStorage`-Persistenz unter `dp_nav_subitems`, Auto-Aufklappen bei `data-has-active-child="true"` (ohne Ueberschreiben der gespeicherten Praeferenz) sowie Tastatursteuerung (`ArrowRight`, `ArrowLeft`, `Escape`).
  - `assets/styles/shell.css`: Variante-A-Styling fuer `.app-nav-item-row`, `.is-ancestor-active` (`color-mix()`), `.app-nav-sub-toggle`, `.app-nav-sublist` und `.app-sidebar-sublink` (0 Hex-Farben, 0 `!important`), `>= 44px` Touch-Ziele unter `@media (pointer: coarse)` / `@media (max-width: 1023px)`, Ausblenden von Toggle/Subliste im Desktop-Icon-Rail (`.is-sidebar-collapsed`) mit vollstaendiger Hervorhebung aktiver Elternzeilen sowie sauberer Wiederherstellung im mobilen Slide-Over-Drawer.
- **2 PHPStan-Fixes:**
  - `src/TimeTracking/Application/Dashboard/LoadEmployeeClockDashboardHandler.php`: redundante Pruefung `$activeEntity !== null` in `if ($canCheckOut && $plannedShift !== null)` entfernt.
  - `src/TimeTracking/Domain/BillingTimeChoiceEvaluator.php`: erwartete Abrechnungsendwahl ueber typensicheres `match ($endDeviated)` in `$expectedEndChoice` aufgeloest (`true => BillingTimeChoice::Planned`, `false => BillingTimeChoice::Physical`).
- **Tests:**
  - `tests/Unit/SharedKernel/AppShellNavigationBuilderTest.php` (erweitert um `assertValidSubmenuInvariants()`, Rollen- & Verknuepfungsfaelle, `ClockInterface`-Stub)
  - `tests/Functional/FacilitySubnavConsistencyTest.php` (erweitert um Untermenue-Struktur, Href-Eindeutigkeit, direkten Klick-Test bis `200 OK`, `aria-expanded="true"` und `.is-ancestor-active`)
- **Doku-Sync:**
  - `docs/benutzerhandbuch/01-erste-schritte-und-login.md`, `07-rollen-dienstplaner-und-kontenlebenszyklus.md`
  - `docs/entwickler/04-frontend-styling-und-csp.md`
  - `docs/todo/phasen/phase-17.md`

### Phase 17B-QA (Welle 1): CSS-Token-Guardrails, Dependency-Analyser, MariaDB-Paritaet & CI-Security-Audits

- **Datum:** 2026-12-24
- **Status:** Abgeschlossen (Tooling + CI + Tests + Doku-Sync + Phase-18-Anker)
- **CSS-Token-Guardrails (`scripts/check-css-tokens.php`, `composer check-css-tokens`):**
  - Statische Pruefung fuer `assets/styles/*.css`: 0 `!important`, 0 hartcodierte Hex-Farben ausserhalb `tokens.css` (Print-Ausnahme `#ffffff`, `#000000`, `#94a3b8` nur in `@media print` in `print.css`), alle `var(--...)` in `tokens.css` oder Runtime-Allowlist (`--code-fg`, `--code-bg`, `--note-tint`), keine neuen `--*`-Definitionen ausserhalb `tokens.css`; Dompdf-CSS bleibt ausgeschlossen.
- **Composer Dependency Analyser (`composer-dependency-analyser.php`, `composer check-deps`):**
  - `shipmonk/composer-dependency-analyser ^1.8` (`require-dev`) scannt zusaetzlich `migrations/` (`isDev: false`), schliesst `scripts/` aus und dokumentiert laufzeitbedingte Bundles/Extensions explizit.
- **Quality Gate erweitert (`scripts/check-all.php`, `composer.json`):**
  - `composer check-all` umfasst nun **18 Schritte (18/18 OK)** durch Integration von `CSS Token Guardrails` und `Composer Dependency Analyser`.
- **Fail-Closed MariaDB-Paritaets-Runner (`scripts/test-mariadb.php`, `composer test-mariadb`, `.env.test.local.example`):**
  - Harter Fail-Closed-Guard (`mysql`/`mariadb`, nur `127.0.0.1`/`localhost`, Datenbankname `^[a-zA-Z0-9_]+$` mit zwingendem Suffix `_tests`, zweite Pruefung per `SELECT DATABASE()` vor jedem `DROP`).
  - `config/packages/doctrine.yaml` (`when@test`): `dbname_suffix: '%env(default::DOCTRINE_TEST_DBNAME_SUFFIX)%'`.
  - `tests/Support/TestDatabaseCleaner.php` (`withForeignKeysDisabled()`, `dropAllTables()`) fuer SQLite und MySQL/MariaDB in `DatabaseWebTestCase`, `BrowserSetupWorkflowTest`, `DeployMigrationEndpointTest`, `SystemMaintenanceWorkflowTest` und `MigrationsSchemaSyncTest`.
  - Runner fuehrt `doctrine:migrations:migrate`, volles `doctrine:schema:validate` und die kuratierte 5-Test-Smoke-Suite aus.
- **CI & Release-Workflows (`.github/workflows/ci.yml`, `.github/workflows/release.yml`):**
  - `quality` und `release.yml` pruefen zusaetzlich `composer check-css-tokens` und `composer check-deps` (FTPS-Exclude fuer `.env.test.local*` und `composer-dependency-analyser.php`).
  - Neuer CI-Job `mariadb-parity` (`mariadb:10.11`-Service-Container mit `composer test-mariadb`).
  - Neuer CI-Job `security-audit` (`composer audit`, `npm audit --audit-level=high`, Gitleaks `v8.24.2` mit SHA-256-Pruefung).
- **Doku-Sync & Roadmap-Anker:**
  - `GEMINI.md`, `docs/antigravity-terminal-rules.md`, `docs/entwickler/04-frontend-styling-und-csp.md`, `docs/entwickler/05-entwicklung-tests-migrationen-und-deployment.md`, `docs/todo/04-roadmap-und-workflow.md`, `docs/todo/phasen/phase-17.md` sowie neu `docs/todo/phasen/phase-18.md` (Welle 2A, 2B & 3 nach Phase 17E).

### Phase 17C-1: Gefuehrter Mitarbeiter-Wizard, Edit-Tabs & harmonisierte Einstellungen (Teil 1 von 17C)

- **Datum:** 2026-12-24
- **Status:** Abgeschlossen (Code + Wizard + Tests + Doku-Sync; Phase 17C bleibt offen bis Teil 17C-2 abgeschlossen ist)
- **Gefuehrter 4-Schritte-Onboarding-Wizard & Edit-Tabs (`templates/staff/form.html.twig`, `assets/ui/staff-wizard.ts`, `assets/staff/staff-form.ts`, `assets/app.ts`):**
  - Neuanlage (`/facilities/{id}/staff/new`): Single-`<form>` progressive Enhancement mit `Gefuehrter Modus` (4 Schritte: `Wer ist die Person?`, `Wie arbeitet die Person?`, `Qualifikation & Schutz`, `Urlaub, Salden & Pruefung`), 6 Klartext-Entscheidungsfragen (`even-hours`, `flextime`, `remote-work`, `non-facility`, `kita-roles`, `start-balances`), 1-Klick-Umschaltung auf `Alle Felder (Expertenansicht)`, bidirektionaler Synchronisation (ohne Deaktivieren von `[data-wizard-balances-panel]`, damit `0.0`/`0`-Defaults immer im POST landen), reiner `createElement`/`DocumentFragment`/`textContent`-Live-Zusammenfassung (`0` `innerHTML`), Schritt-Validierung (`checkValidity()` + `openEnclosingDetails()`), `invalid`-Submit-Sprung sowie serverseitiger Keyword-Fehlernavigation (`detectErrorTarget()`).
  - Bearbeiten (`/facilities/{id}/staff/{staffId}/edit`): 4 WAI-ARIA-Reiter (`Stammdaten & Arbeitsschutz`, `Vertrag & Arbeitsmodell`, `Qualifikationen & Funktionen` mit Zaehler-Badge, `Urlaub, Salden & Phasen`) inkl. gemeinsamer `.settings-save-bar` und automatischem Reiter-Wechsel bei Validierungsfehlern.
  - `assets/staff/staff-form.ts`: Progressive Freischaltung fuer `#staff-nf-enabled` / `[data-non-facility-fields]` via `setSectionDisabled()`.
- **Harmonisierte `"Auswirkung:"`-Erklaerungen, `(i)`-Kita-Beispiele & einklappbare Expertenbereiche:**
  - `templates/identity/security.html.twig` (`/account/security`): Durchgaengige `"Auswirkung:"`-Texte, laienverstaendliche `(i)`-Tipps auf allen 4 Reitern (inkl. 4 E-Mail-Optionen) und 3 `details.settings-advanced`-Sektionen (TOTP-App-Optionen, Gefahrenbereich TOTP deaktivieren, Vorwarnzeit).
  - `templates/automation/index.html.twig` (`/facilities/{id}/automation`): Durchgaengige `"Auswirkung:"`-Texte, `(i)`-Kita-Beispiele in allen 5 Reitern und 4 `details.settings-advanced`-Sektionen (Schichttyp-Sortierung, Ereignis-Kurzcode/Sortierung, Monatsgrenzen/Schichttyp-Codes, Feinsteuerung pro Schichttyp).
  - `templates/facility/settings.html.twig` (`/facilities/{id}/settings`): Ergaenzte `(i)`-Praxisbeispiele und `"Auswirkung:"`-Hinweise sowie 2 `details.settings-advanced`-Sektionen (Leitungs-Alarm-Schwellenwerte, Kiosk-Idle-Timeout-Override).
- **Wiederverwendbares Variante-A-CSS (`assets/styles/app.css`):**
  - `.settings-advanced` / `.settings-advanced-body` sowie `.wizard-*`-Komponenten (`0` Hex-Farben, `0` `!important`, `>= 44px` Touch-Ziele, responsive Breakpoints `767px` / `639px`).
- **Tests:**
  - Neu: `tests/Functional/StaffManagement/StaffWizardAndSettingsUxTest.php` (4-Schritte-Wizard + POST-Persistenz, 4-Tab-Edit + POST-Persistenz, eindeutige `(i)`-IDs und `"Auswirkung:"`-Texte auf `/account/security`, `/facilities/{id}/automation` und `/facilities/{id}/settings`).
- **Doku-Sync:**
  - `docs/benutzerhandbuch/01-erste-schritte-und-login.md`, `02-admin-traeger-und-einrichtungen.md`, `03-stammdaten-und-arbeitszeitmodelle.md`, `04-dienstplanung-und-automatisierung.md`
  - `docs/entwickler/04-frontend-styling-und-csp.md`
  - `docs/todo/phasen/phase-17.md`

### Phase 17C-2: Harmonisierte Einstellungs-UX fuer Admin-, Traeger-, Konten-, Mail- & Code-Seiten (Teil 2 von 17C - Abschluss)

- **Datum:** 2026-12-24
- **Status:** Abgeschlossen (14 Twig-Templates + Functional-Test + Doku-Sync; Phase 17C damit vollstaendig abgeschlossen)
- **Identitaet, Sicherheit, Rechtliches, Systemwartung & Konten (`templates/identity/`):**
  - `security_settings.html.twig` (`/admin/security-settings`): `.settings-list`/`.setting-row`, `"Auswirkung:"`-Zeilen, anbieterneutrale Kita-/Buero-`(i)`-Beispiele (`900 s` Leitungsbuero, `60 s` Kita-Flur-Tablet) und 2 `details.settings-advanced`-Sektionen (TOTP-Parameter, Timeout-Grenzen & Vorwarnzeit).
  - `legal_settings.html.twig` (`/admin/legal`): `.settings-list`/`.setting-row` (inkl. `.setting-row-stacked`), `"Auswirkung:"`-Erklaerungen, `(i)`-Beispiele (Sichtbarkeit, Betreibername, DSB, Hosting/AVV Art. 28 DSGVO, Aufbewahrungsfristen) und `details.settings-advanced` fuer Zusatztexte (auto-offen bei Inhalt).
  - `system_maintenance.html.twig` (`/admin/system`): `"Auswirkung:"`-Zeilen auf allen 5 Wartungskarten sowie in den Step-Up-Dialogen, `(i)`-Beispiele fuer alle Wartungsbereiche und `details.settings-advanced` fuer die technische Cron-Einrichtung (anbieterneutrales Wording fuer externen HTTPS-Cron-Dienst/Server-Cron & CLI).
  - `users.html.twig` (`/accounts`): `.settings-list`/`.setting-row` mit `"Auswirkung:"`-Zeilen und Kita-`(i)`-Beispielen (Rollen, fiktive Login-Adresse, Gruppen, Deaktivierungs-Dialog mit Aufbewahrungsfrist-Tipp) sowie einklappbaren `details.settings-advanced`-Delegationsbloecken je Rolle.
  - `user_edit.html.twig` (`/accounts/{id}/edit`): `.settings-list`/`.setting-row`, `"Auswirkung:"`-Erklaerungen (inkl. Sofort-Sperre/Reaktivierung), `(i)`-Hilfen (inkl. UUID-Stabilitaet bei E-Mail-Aenderung) sowie `details.settings-advanced` fuer optionale Delegationen (auto-offen bei aktiver Delegation) und `Offboarding, Austrittsdatum & Aufbewahrungsfrist (DSGVO)` (auto-offen bei hinterlegtem Datum/Grund).
  - `permission_groups.html.twig` (`/admin/permission-groups`): `.settings-container`, `.settings-list`/`.setting-row`, `"Auswirkung:"`-Texte, isolierte `with_context: false`-Einbindungen mit eindeutigen `(i)`-IDs (`pg-edit-scope-<id>`, `pg-edit-<id>-<perm>`) sowie `details.settings-advanced` fuer Code/Slug & Beschreibung in bestehenden Gruppen-Karten (auto-offen bei Beschreibung).
- **Mail-Ausgang (`templates/notifications/mail_settings.html.twig`):**
  - Einheitliche UX auf allen 3 Ebenen (`/admin/mail-settings`, `/carriers/{carrierId}/mail-settings`, `/facilities/{facilityId}/mail-settings`) mit `.settings-list`/`.setting-row`, `"Auswirkung:"`-Erklaerungen, Vererbungs-/Override-Badges, `(i)`-Beispielen und 3 `details.settings-advanced`-Sektionen (Reply-To, SMTP-Port/Verschluesselung, OAuth2-Scope/Graph-Absenderpostfach; jeweils auto-offen bei gesetzten abweichenden Werten).
- **Traeger, Einrichtungen, Typen, Codes & Export-Passwort (`templates/facility/`):**
  - `carriers.html.twig` (`/carriers`): Harmonisierte Neuanlage, Einrichtungs-Zuordnung und Bearbeiten-Dialoge mit `"Auswirkung:"`, Kita-/Traeger-`(i)`-Beispielen und `details.settings-advanced` fuer Login-Domain & Kiosk-PIN-Speicherdauer (im Dialog auto-offen bei gesetzten/abweichenden Werten).
  - `create.html.twig` (`/facilities/new`): `.settings-container`, `.settings-list`/`.setting-row`, `"Auswirkung:"`, `(i)`-Beispiele (inkl. `6:10 Std.`-Pausenbeispiel & Detailgrad `1-6`) und `details.settings-advanced` fuer Startjahr & Standard-Detailgrad.
  - `types.html.twig` (`/admin/facility-types`): `"Auswirkung:"`, `(i)`-Beispiele (Slug, Sortierreihenfolge, Fallback-Typ) und `details.settings-advanced` fuer Code & Sortierreihenfolge bei Neuanlage.
  - `carrier_export_password.html.twig` (`/carriers/{id}/export-password`): `.settings-container`, `.settings-list`/`.setting-row`, `"Auswirkung:"`-Erklaerungen und `(i)`-Tips zur 3-Stufen-Vererbung (inkl. DSGVO-Art.-15/20-Einmal-Passwort-Regel) und AES-256-ZIP-Schutz.
  - `_schedule_code_form.html.twig`, `schedule_codes_carrier.html.twig`, `schedule_codes_facility.html.twig`: Harmonisierte Formularzeilen mit `"Auswirkung:"`, Kita-/Traeger-`(i)`-Beispielen, eindeutigen `(i)`-IDs per `form_prefix` sowie `details.settings-advanced` fuer Aliase, Sortierreihenfolge & eigene Badge-Farben (auto-offen bei gesetzten Werten).
- **Tests:**
  - Neu: `tests/Functional/Admin/AdminAndManagementSettingsUxTest.php` (prueft 15 Admin-/Verwaltungs-Routen inkl. mehrfach angelegter Traeger-/Einrichtungs-Codes und Berechtigungsgruppen auf `200 OK`, `.setting-effect` / `"Auswirkung:"`, `[data-info-tip-trigger]`, `details.settings-advanced`, 0 doppelte HTML-`id`-Attribute, 1:1-`aria-controls`-Zuordnung, strikte CSP-Hygiene ohne Inline-`style`/`<script>` sowie anbieterneutrales Wording).
- **Doku-Sync:**
  - `docs/benutzerhandbuch/02-admin-traeger-und-einrichtungen.md`, `07-rollen-dienstplaner-und-kontenlebenszyklus.md`
  - `docs/entwickler/04-frontend-styling-und-csp.md`
  - `docs/todo/phasen/phase-17.md`

### Phase 17C-3: Direktes Login-Konto-Onboarding im Mitarbeiter-Wizard & expliziter Fiktiv-E-Mail-Schalter

- **Datum:** 2026-12-24
- **Status:** Abgeschlossen (Code + Migration + Tests + Doku-Sync)
- **Datenbank & Migration (`migrations/Version20261224170000.php`):**
  - Multi-Plattform-Migration (MariaDB/MySQL `TINYINT(1)` & SQLite `BOOLEAN`, `DEFAULT 0 NOT NULL`, inkl. `down()`): ergaenzt `app_user` um `is_fictional_email` und `must_change_password` samt automatischem Backfill fuer anonymisierte sowie `.local`- und `.invalid`-Adressen.
  - `UserEntity::anonymize()` setzt `isFictionalEmail = true` und `mustChangePassword = false`; `ChangeOwnEmailHandler` berechnet `isFictionalEmail` bei eigener E-Mail-Aenderung neu.
- **Deptrac-konformer Onboarding-Vertrag & RBAC (`src/Contracts/Identity/`, `src/Identity/Infrastructure/Onboarding/`):**
  - `StaffAccountOnboardingProvisionerInterface`, `StaffAccountOnboardingContext`, `StaffAccountOnboardingDraft`, `AccountOnboardingForbiddenException` (DI-Bindung auf `StaffAccountOnboardingProvisioner` in `config/services.yaml`).
  - Strikt auf `ROLE_MITARBEITER` und `ROLE_PLANER` sowie aktive `ROLE_SUPER_ADMIN`, `ROLE_ADMIN`, `ROLE_CARRIER` (eigener Traeger) und `ROLE_LEITUNG` (eigene Einrichtung) begrenzt; delegierte `Planer` (`staff.create`) sehen keinen Konto-Abschnitt und erhalten bei manipuliertem POST `HTTP 403`.
  - Atomare Vorab-Validierung in `StaffController::create()` vor dem Speichern des Mitarbeiters (0 verwaiste Datensaetze, kein Passwort-Echo im Fehlerfall, Audit-Metadaten `source: 'staff_onboarding'`, `isFictionalEmail`, `mustChangePassword`, `linkedStaffId`).
  - `PasswordChangeEnforcementSubscriber` (`KernelEvents::REQUEST`, Prioritaet `4`) erzwingt nach Erst-Login mit Initialpasswort die Passwortaenderung (mind. 12 Zeichen) unter `/account/security#zugangsdaten` (`ChangeOwnPasswordHandler` und `PasswordResetService` setzen `mustChangePassword = false`).
- **Zentraler Hard Mail-Skip Guard (`src/Contracts/Notifications/`, `src/Notifications/`, `src/Identity/`):**
  - `FictionalEmailAccountLookupInterface` -> `DoctrineFictionalEmailAccountLookup`; `MailRecipientProfile::$isFictionalEmail` via `DoctrineMailRecipientLookup`.
  - `OutboundMailerService` (`sendForScope()` und `sendWithEntity()`), `NotificationMailPolicy::shouldSendEmail()`, `PasswordResetService::requestReset()` und `AccountSecurityController::isUserEmailFictional()` pruefen verbindlich das persistierte Flag `is_fictional_email` (0 SMTP-Fehler, 0 Reset-Tokens, In-App-Glocke bleibt aktiv, auch auf nicht reservierten Domains ohne Traeger).
- **Frontend, Templates & CSP (`templates/`, `assets/`):**
  - `templates/staff/form.html.twig` & `assets/ui/staff-wizard.ts`: optionales Login-Konto-Panel in Schritt 4 (auto-vorbefuellter Anzeigename, Rollen-Whitelist, `Echte E-Mail-Adresse` vs. `Fiktive Login-Adresse (kein E-Mail-Versand)`, 1-Klick-Generator, Live-Zusammenfassung inkl. `Login-Konto`, erweiterte Fehler-Sprungregeln).
  - `templates/identity/users.html.twig`, `user_edit.html.twig`, `security.html.twig`, `assets/identity/account-form.ts` & neu `assets/identity/email-mode-helper.ts`: expliziter `email_mode`-Umschalter auch ohne Traeger (`einrichtung.local`), Badge `Kein E-Mail-Versand`, Info-Hinweis unter `/account/security` (`Benachrichtigungen`) und CSP-konformer `window.crypto.getRandomValues`-Passwortgenerator (`Anzeigen`/`Verbergen` + `Sicheres Passwort erzeugen`, 16 Zeichen).
- **Tests:**
  - Neu: `tests/Functional/StaffManagement/StaffAccountOnboardingWorkflowTest.php`.
  - Aktualisiert: `tests/Unit/Notifications/Domain/Mail/NotificationMailPolicyTest.php`, `tests/Functional/MailWorkflowsAndPasswordResetTest.php`.
- **Doku-Sync:**
  - `docs/benutzerhandbuch/01-erste-schritte-und-login.md`, `03-stammdaten-und-arbeitszeitmodelle.md`, `07-rollen-dienstplaner-und-kontenlebenszyklus.md`
  - `docs/entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md`, `04-frontend-styling-und-csp.md`
  - `docs/todo/phasen/phase-17.md`

### Phase 17D: Modernes Redesign fuer "Wochenplan" & "Mein Dienstplan"

- **Datum:** 2026-12-24
- **Status:** Abgeschlossen (Templates + Backend-View-Flags + CSS/TS + Tests + Doku-Sync)
- **Backend-View-Helper & Controller-Flags (`src/ShiftPlanning/`):**
  - `src/ShiftPlanning/Application/View/WeekScheduleView.php`: neue Methode `ownRow(): ?EmployeeWeekView`; `hasAnyOwnRow()` delegiert sauber auf `$this->ownRow() !== null`.
  - `src/ShiftPlanning/Infrastructure/Controller/ScheduleController.php`: uebergibt explizite View-Flags (`todayIso` in `Europe/Berlin`, `todayYear`, `todayWeek`, `isEmployeeViewer`, `employeesCanViewTeamSchedule`, `canViewTimeTracking`, `canViewShiftChanges`, `canViewAreaReport`) an `schedule/week.html.twig`.
- **Templates (`templates/schedule/`):**
  - Neu `templates/schedule/_employee_week_cards.html.twig` (`with_context: false`): fokussierter **7-Tage-Kartenstreifen (`Meine Woche`)** fuer Mitarbeitende bei freigegebenen Wochen mit Wochen-Kennzahlen (`Geplant / Soll`, `Saldo`, `Pause`), rechtegeprueften Schnellzugriffen (`Stempeluhr`, `Tausch & Zeit anpassen`, `Meine Ereignisse`), hervorgehobener `Heute`-Karte (`data-is-today="1"`, `[data-today-marker]`), Schichtzeiten (`Block 1`, `B2`, `+N Bloecke`) bzw. `Frei`, Abwesenheits-/Gleitzeit-/Code-Badges, Tagesereignissen und Fusszeile.
  - `templates/schedule/week.html.twig`: unterscheidet `Wochenplan` vs. `Mein Dienstplan`, ersetzt die 3-zeilige Planer-Werkzeugleiste durch eine **entschlackte 2-Zonen-Toolbar** (Primaerzeile inkl. `Heute`-Sprunglink, Bereichsfilter & Detailgrad 1-6; Sekundaerzeile mit `Woche speichern`, `Freigeben & Benachrichtigen`, Status-Pill & aufklappbarem Menue **`Weitere Aktionen`** in den Gruppen `Automatisierung & Vorlagen` und `Ansicht & Ausgaben`), rendert fuer Planer/Leitung mit verknuepftem Datensatz einen kompakten persoenlichen Streifen (`[data-planner-personal-strip]`), markiert die aktuelle Tagesspalte (`schedule-col-today`, `Heute`-Badge) und trennt fuer Mitarbeitende sauber zwischen **`Team-Uebersicht`** (`[data-team-schedule-section]`, datenschutzmaskiert) und **`Meine Wochenuebersicht (Detailtabelle)`** (`[data-own-schedule-table-section]`, ohne `Tauschen`-Button und ohne Kolleginnendaten).
- **CSS, Print-Safety & CSP-sicheres TypeScript (`assets/`):**
  - `assets/styles/schedule.css` (100 % Variante-A-Tokens, 0 Hex-Farben, 0 `!important`): 2-Zonen-Toolbar & `.schedule-actions-*`-Popover (mobil statisch vollbreit, `>= 44px` Touch-Ziele), `.schedule-personal-strip*`, ruhige rahmenfreie Matrix (`border-right: 0`, weicher Sticky-Schatten, `1px`-Trennlinie vor Summenspalten, rahmenfreie Inputs auf `--surface-subtle` mit Hover-/Fokus-Kontur, `.schedule-readonly-time`-Pill, `.schedule-col-today`/`.schedule-today-badge`), `.schedule-my-week-section` & responsives `.my-week-grid` (`1 -> 2 @640px -> 4 @900px -> 7 @1280px`).
  - `assets/styles/print.css`: blendet `.schedule-actions-menu`, `.schedule-my-week-section`, `.schedule-personal-strip`, `.schedule-team-section-header` und `.schedule-today-badge` im Druck aus und setzt `.schedule-col-today` auf `#ffffff` zurueck.
  - `assets/schedule/schedule-actions.ts`: `initScheduleActionsMenu()` (`aria-expanded`-Sync auf `toggle`, Klick-ausserhalb- & `Escape`-Close mit Fokus-Rueckkehr, `[data-schedule-legend-jump]` oeffnet/scrollt `#schedule-legend`, Schliessen bei `[data-print-trigger]`).
- **Tests:**
  - Neu `tests/Functional/ShiftPlanning/ScheduleRedesignUxTest.php`: deckt Mitarbeiteransicht mit aktivierter Team-Sicht (7-Tage-Karten + Datenschutzmaskierung in `Team-Uebersicht`), Mitarbeiteransicht mit deaktivierter Team-Sicht (0 Kolleginnendaten, kein `Stempeluhr`-Link bei deaktivierter Zeiterfassung) sowie Planer-/Leitungsansicht (kompakter Streifen, 2-Zonen-Toolbar, `Weitere Aktionen`-Menue, `Heute`-Spalte, Detailgrade 1 und 6) ab.
- **Doku-Sync:**
  - `docs/benutzerhandbuch/01-erste-schritte-und-login.md`, `04-dienstplanung-und-automatisierung.md`
  - `docs/entwickler/04-frontend-styling-und-csp.md`
  - `docs/todo/phasen/phase-17.md`

### Phase 17D-2: Ansicht "Schlicht (Aushang)", Dompdf-Wochenplan-PDF & Export-Buttons in der Freigabe-Uebersicht

- **Datum:** 2026-12-24
- **Status:** Abgeschlossen (Domain + Application + Dompdf-Templates + Web-Partial + CSS/Print + Tests + Doku-Sync)
- **Fail-Closed-Domain & Projektion (`src/ShiftPlanning/`):**
  - Neu `SimpleScheduleCell`, `SimpleScheduleCellFormatter` (reine DSGVO-Neutralisierung: inaktive Tage, Abwesenheits-Badges, Notizen ohne Schichten ausser `oP`/`ohne Pause` sowie ganztaegige/sensible Abwesenheiten mit veralteten Schichtbloecken kippen Fail-Closed auf `Abwesend`; nur geplante `HH:MM - HH:MM`-Zeilen, `Gleitzeit` oder `-`).
  - Neu `SimpleScheduleViewBuilder` sowie View-DTOs `SimpleScheduleView`, `SimpleScheduleGroupView`, `SimpleScheduleRowView` (Gruppierung nach Bereichen inkl. `Ohne Bereich`, Kurznamen-Option fuer Nicht-Mitarbeitende, Bereichsgrenzen fuer eingeschraenkte `Planer`).
  - `ScheduleController`: erweitert `app_schedule_week` um `view=standard|simple`, `compact`, `canDownloadWeeklyPdf` sowie Bereichs-`403`-Check im `simple`-Modus und liefert `canDownloadWeeklyPdf` an `releases.html.twig`.
- **Dompdf-Wochenplan-PDF (`src/Reporting/`):**
  - Neu `BuildWeeklySchedulePdfQuery` (`mode=normal|simple`, `source=draft|published`), `BuildWeeklySchedulePdfHandler` und View-DTOs (`WeeklySchedulePdfView`, `WeeklySchedulePdfAreaGroupView`, `WeeklySchedulePdfRowView`, `WeeklySchedulePdfCellView`).
  - `ReportingAccessPolicy`: neu `canExportWeeklySchedulePdf()` (`Planer`, `Leitung`, `Carrier`, `Admin`, `SuperAdmin`; `ROLE_MITARBEITER` -> `403`) und `maxWeeklySchedulePdfDetailLevel()` (`6` mit `schedule.view_sensitive`, `3` mit `staff.view_planning_data`, sonst `1`).
  - `ReportingController`: neue Route `GET /facilities/{facilityId}/reports/weekly-schedule/{year}/{week}/pdf` (`app_reporting_weekly_schedule_pdf`, DIN A4 Querformat, `Cache-Control: no-store, private`, `X-Content-Type-Options: nosniff`, `dienstplan-kwXX-YYYY-normal.pdf` bzw. `-aushang.pdf`).
  - `templates/reporting/pdf/weekly_schedule_normal.html.twig` und `weekly_schedule_simple.html.twig` sowie reines CSS 2.1 in `src/Reporting/Infrastructure/Pdf/pdf-document.css` (`.pdf-table-weekly`, `.col-wk-*`, `.pdf-table-weekly-simple`, `.col-wk-simple-*`, `.pdf-weekly-*`).
- **Web-Templates & Styling (`templates/schedule/`, `assets/styles/`):**
  - Neu `templates/schedule/_schedule_simple_view.html.twig` (`with_context: false`): Aushang-Ansicht mit Umschalter `Standard | Schlicht (Aushang)`, direktem **`Drucken`**-Button, **`PDF (Aushang)`** und **`PDF (Normal)`** (ohne Pausen, Netto, Soll/Ist, Salden, Zaehler, Notizen oder Einrichtungs-Hinweise).
  - `templates/schedule/week.html.twig`: Umschalter `Standard | Schlicht (Aushang)` im Seitenkopf sowie Links `PDF (Normal)` und `PDF (Schlicht / Aushang)` unter `Weitere Aktionen`.
  - `templates/schedule/releases.html.twig`: direkte Buttons `PDF (Normal)` und `PDF (Aushang)` (`source=published`) auf freigegebenen Wochenkarten inkl. Legenden-Eintrag.
  - `assets/styles/schedule.css` (`.schedule-simple-*`, `.release-week-pdf-*`, 0 Hex-Farben, 0 `!important`) und `assets/styles/print.css` (A4-Querformat-Regeln fuer `.schedule-simple-page`, Ausblendung von `.schedule-simple-toolbar` und `.release-week-pdf-actions`).
- **Tests:**
  - Neu `tests/Unit/ShiftPlanning/SimpleScheduleCellFormatterTest.php`
  - Neu `tests/Functional/ShiftPlanning/ScheduleSimpleViewAndPdfExportTest.php`
- **Doku-Sync:**
  - `docs/benutzerhandbuch/04-dienstplanung-und-automatisierung.md`
  - `docs/entwickler/04-frontend-styling-und-csp.md`
  - `docs/url-uebersicht.md`
  - `docs/todo/phasen/phase-17.md`

### Phase 17E: Dark Mode (3-Wege-Umschalter, DB-Persistenz, Cookie Zero-FOUC & Garantierter Hell-Druck)

- **Datum:** 2026-12-25
- **Status:** Abgeschlossen (Domain + Migration + Controller/Twig + CSS/TS + Tests + Doku-Sync; Phase 17A-17E vollstaendig abgeschlossen)
- **Domain, Contract & Provider (`src/SharedKernel/`, `src/Contracts/`, `src/Identity/`):**
  - Neu `src/SharedKernel/Domain/ThemePreference.php`: Enum `System` (`system`, Standard), `Light` (`light`), `Dark` (`dark`) mit `COOKIE_NAME = 'dp_theme'`, `COOKIE_MAX_AGE_SECONDS = 31_536_000`, `label()`, `settingsLabel()`, `description()`, `icon()` (`monitor`, `sun`, `moon`), `tryFromInput()` und sicherem Fallback `fromNullableString()` -> `System`.
  - Neu `src/Contracts/Security/ThemePreferenceProviderInterface.php`, gebunden in `config/services.yaml` auf `src/Identity/Infrastructure/Security/SecurityThemePreferenceProvider.php` (Kiosk-PIN-Sitzungen strikt geraetelokal ueber `dp_theme`-Cookie/System; eingeloggte Nutzer ueber `UserEntity::getThemePreference()`; ausgeloggte, Fehler-, `/setup`- und `/deploy`-Seiten ueber `dp_theme`-Cookie/System).
  - Neu `src/SharedKernel/Infrastructure/Twig/ThemeExtension.php`: Twig-Funktion `active_theme()` mit fehlertolerantem Fallback auf `system`.
- **Datenbank & Migration (`migrations/Version20261225100000.php`, `UserEntity.php`):**
  - Multi-Plattform-Migration (MariaDB/MySQL und SQLite, inkl. `down()`): ergaenzt `app_user` um `theme_preference VARCHAR(16) DEFAULT 'system' NOT NULL`.
  - `UserEntity`: Spalte `theme_preference` (Default `system`), Getter/Setter sowie Reset auf `system` in `anonymizeForRetention()`.
- **HTTP-Endpunkt (`src/Identity/Infrastructure/Http/AccountSecurityController.php`):**
  - Neue Route `POST /account/security/theme` (`identity_security_theme_save`, `updateTheme()`): CSRF-Pruefung (`identity_security_theme_save`, `_token` oder `X-CSRF-Token`), strikte Whitelist-Validierung (`403`/`400` JSON oder `BadRequestHttpException`), Unterstuetzung fuer Form-POST (Redirect + Flash) und JSON-/AJAX-Antworten (`Cache-Control: no-store, private`), DB-Speicherung, Token-User-Aktualisierung sowie Setzen des Cookies `dp_theme` (`Path=/`, `Max-Age=31536000`, `SameSite=Lax`, `Secure` bei HTTPS, `HttpOnly=false`). Im Kiosk-PIN-Modus durch die Hard-Firewall mit `403` gesperrt.
- **Templates & Icons (`templates/`):**
  - `<html lang="de" data-theme="{{ active_theme() }}">` in `base.html.twig`, `bundles/TwigBundle/Exception/_error_layout.html.twig` und `identity/deploy.html.twig` (Zero-FOUC ohne Inline-`<script>`).
  - Neu `_partials/_theme_switcher.html.twig` (`with_context: false`, Varianten `popover`, `auth`, `kiosk`) inkl. neuer SVG-Icons `monitor`, `sun` und `moon` in `_partials/_nav_icon.html.twig`.
  - Einbindung in `_partials/_app_topbar.html.twig` (Profilmenue mit `saveUrl` + `csrfToken`), `identity/login.html.twig`, `identity/kiosk_login.html.twig` und `time_tracking/kiosk_punch.html.twig` (jeweils geraetelokal ohne `saveUrl`/`csrfToken`, 0 externe Links im Kiosk).
  - `identity/security.html.twig`: neuer Abschnitt **"Erscheinungsbild / Design-Modus"** im Reiter `Profil & Kiosk-PIN` mit `select[data-theme-select]`, `[data-theme-active-badge]`, `(i)`-Kita-Beispiel und Button **"Erscheinungsbild speichern"**.
- **CSS & TypeScript (`assets/`):**
  - `assets/styles/tokens.css`: Dark-Tokenbloecke strikt innerhalb `@media screen` (`:root[data-theme="dark"]`) und `@media screen and (prefers-color-scheme: dark)` (`:root[data-theme="system"]`), `:root[data-theme="light"] { color-scheme: light; }`, `:root[data-theme="system"] { color-scheme: light dark; }`, `--qr-quiet-zone: #ffffff`, `--backdrop-scrim` sowie `@media print`-Light-Reset (`color-scheme: light;`).
  - `assets/styles/shell.css`: `.theme-switcher*`-Styling inkl. `>= 44px` Touch-Zielen und Backdrop ueber `--backdrop-scrim`.
  - `assets/styles/app.css`: `.mfa-qr-image` nutzt `--qr-quiet-zone`, `dialog::backdrop` nutzt `--backdrop-scrim`.
  - `assets/styles/schedule.css`: `[data-note-color]`- und `.schedule-code-badge`-Dark-Mode-Regeln auf `@media screen` (`data-theme="dark"`) und `@media screen and (prefers-color-scheme: dark)` (`data-theme="system"`) erweitert (Textkontrast ueber `--text-primary`).
  - Neu `assets/ui/theme-switcher.ts` (`initThemeSwitcher()`, registriert in `assets/app.ts`): sofortige `dataset.theme`-Umschaltung, Synchronisation von `aria-pressed`, `select[data-theme-select]` und `[data-theme-active-badge]`, synchrones `dp_theme`-Cookie-Update und asynchroner `fetch`-Persist mit nicht-blockierendem Statushinweis.
- **Tests:**
  - Neu `tests/Unit/SharedKernel/ThemePreferenceTest.php`
  - Neu `tests/Functional/Identity/ThemePreferenceAndDarkModeWorkflowTest.php`
  - Aktualisiert `tests/Functional/MigrationsSchemaSyncTest.php`
- **Doku-Sync:**
  - `docs/benutzerhandbuch/01-erste-schritte-und-login.md`
  - `docs/entwickler/04-frontend-styling-und-csp.md`
  - `docs/url-uebersicht.md`
  - `docs/todo/phasen/phase-17.md`
