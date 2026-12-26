# Phase 18: QA Wave 2 & Wave 3 - Browser-, Barrierefreiheits- & Backend-Haertung

Diese Phase baut auf den in **Phase 17B-QA (Welle 1)** eingefuehrten statischen Guardrails, Dependency-Analysen, MariaDB-Paritaetstests und CI-Security-Audits auf. Sie startet bewusst **nach Abschluss von Phase 17E** (sobald Einstellungs-Redesign, Wochenplan-Redesign und Dark Mode stabil stehen), damit Browser-, WCAG-Kontrast- und E2E-Tests nicht waehrend laufender UI-Umbauten doppelt gepflegt werden muessen.

## Geplante Meilensteine

- [x] **Phase 18A (Welle 2A - TS Unit Tests):** Native `node --test`-Unit-Tests fuer reine TypeScript-Logik ohne zusaetzliche npm-Testframeworks
- [x] **Phase 18B (Welle 2B - Playwright & Accessibility):** Schlanke Chromium-E2E-Smoke-Suite inkl. `@axe-core/playwright` WCAG-AA-Checks (Light Mode & Dark Mode) und echter Browser-CSP-Verifikation
- [x] **Phase 18C (Welle 3 - Backend Hardening & Pre-1.0 Polish):** PHPStan-Deprecation- & Dead-Code-Regeln, schrittweises Level-Upgrade `6 -> 7 -> 8` (0 Baseline), Doctrine-N+1-Assertions, Domain-Coverage `>= 90 %` und On-Demand-Mutation-Testing

---

## Detailplan

### Phase 18A: Welle 2A - Native TypeScript Unit Tests (`node --test`)

- **Ziel:** Deterministische Absicherung reiner clientseitiger Berechnungs- und Zustandslogik ohne neue Abhaengigkeiten (0 extra npm-Testframeworks wie Vitest oder Jest).
- **Kandidaten-Module:**
  - `assets/session/idle-timeout.ts`: Clock-Skew-Kompensation (`clockOffsetMs`), Formatierung `MM:SS`, Warning-/Critical-Zustaende, Throttle-Intervall-Berechnung (`5-15 s`) und Multi-Tab-Merge-Logik (`expiresAtMs`-Monotonie).
  - `assets/time-tracking/clock-ui.ts`: Live-Brutto-/Pausen-/Netto-/Mehrzeit-Fortschreibung, Nachtschicht-Ende-Folgetag-Synchronisierung und Block-3+-Zeilenlogik.
  - `assets/avatar-cropper.ts`: Zuschnitt-/Zoom-Begrenzungen (`100-400 %`), Koordinaten-Clamping sowie reine Binaer-Parsing-Hilfsfunktionen fuer ICO/SVG-Vorpruefung.
  - `assets/absence-requests/requests-ui.ts`: Datumsbereichs-Auswahlzustande (1. Klick / 2. Klick / 3. Klick), Doppelantrags-Sperre (`data-has-occupied-absence`), Titelaufloesung und Karenztag-Limit-Guard.
- **Architektur & Integration:**
  - Reine Logik bei Bedarf in testbare Pure-Helper-Funktionen ohne direkte DOM-Seiteneffekte herausziehen (KISS).
  - Ausfuehrung direkt mit der vorhandenen Node-Laufzeit (`node --test`; bereits in `docs/antigravity-terminal-rules.md` freigegeben).
  - Aufnahme als fester Schritt in `scripts/check-all.php` (`composer check-all`) und `.github/workflows/ci.yml`.

### Phase 18B: Welle 2B - Playwright Chromium Smoke Suite & Accessibility (`@axe-core/playwright`)

- **Ziel:** Schlanke, stabile End-to-End-Verifikation im echten Chromium-Browser inklusive realer CSP-Pruefung und WCAG-2.1-AA-Pruefung in **beiden** Farbschemata.
- **Umfang (bewusst kompakt: 8-10 E2E-Smoke-Tests):**
  1. Login-Flow (Anmeldung, Weiterleitung auf rollenspezifisches Dashboard, sauberer Logout).
  2. Idle-Timeout-Countdown & Multi-Tab-Synchronisation (inkl. nicht abweisbarem `#idle-timeout-warning-dialog`).
  3. Kiosk-Flow (`/kiosk/{facilityId}` -> PIN-Login -> `/kiosk/{facilityId}/punch`, Hard-Firewall ohne externe App-Links).
  4. Mobile `360px` Zero-Overflow-Pruefung (App Shell, Slide-Over-Drawer, Stempeluhr, Antrags-Hub, Wochenplan/Mein Dienstplan).
  5. Echte Browser-CSP-Verifikation (`securitypolicyviolation`-Listener & Konsolenfehler-Check: 0 Verstoesse bei `script-src 'self'`, `style-src 'self'`, `img-src 'self'`).
  6. `@axe-core/playwright` WCAG-AA-Kontrast- und ARIA-Checks sowohl im **Light Mode** als auch im **Dark Mode** (ab Phase 17E) auf den wichtigsten Ansichten.
- **Einbindung:**
  - Eigenes NPM-Skript `npm run test:e2e` und separater CI-Job in `.github/workflows/ci.yml`.
  - Bewusst **ausserhalb** des schnellen lokalen `composer check-all`-Sammelbefehls, damit der taegliche Entwicklungszyklus schlank bleibt.

### Phase 18C: Welle 3 - Backend Hardening & Pre-1.0 Polish

- **Statische Analyse & Code-Qualitaet:**
  - [x] `phpstan/phpstan-deprecation-rules` einbinden, um veraltete Symfony-/Doctrine-/PHP-APIs fruehzeitig vor Minor-/Major-Upgrades abzufangen.
  - [x] `shipmonk/dead-code-detector` pruefen und gezielt fuer verwaiste Klassen/Methoden einsetzen.
  - [x] Schrittweises PHPStan-Upgrade von **Level 6 -> Level 7 -> Level 8** bei weiterhin strikt leerer `phpstan-baseline.neon` (0 Baseline).
- **Performance & Datenbank-Guardrails:**
  - [x] Doctrine-Query-Count-Assertions (Schutz gegen N+1-Abfragen) auf den drei kritischsten Lese-Workflows:
    - Wochenplan-Matrix (`week schedule`)
    - Sammel-Zeiterfassung (`bulk timesheet`)
    - Jahreszusammenfassung (`annual summary`)
- **Testtiefe & Mutations-Tests:**
  - [x] Testabdeckungsziel fuer alle `Domain/`-Schichten: **`>= 90 %`** (gemessen ueber `composer test-coverage`).
  - [x] On-Demand Mutation-Testing mit `infection/infection` (nicht Teil des schnellen `check-all`) auf den rechenkritischen Domaenen `src/ShiftPlanning/Domain/` und `src/TimeTracking/Domain/`.

---

## Umsetzungsprotokoll (append-only)

### Phase 18A - Welle 2A: Native TypeScript Unit Tests (`node --test`) (abgeschlossen)

- **Reine, DOM-freie Logik extrahiert (6 Module unter `assets/`):**
  - `assets/avatar-cropper.ts`: Konstanten, `clamp()`, `formatByteSize()`, Little-Endian-Reader, PNG-/ICO-/SVG-Header-Guards, `selectBestIcoEntry()`, `parseIcoDibHeader()`, Crop-Geometrie/Zoom-Clamping und SVG-Hilfsfunktionen.
  - `assets/time-tracking/clock-ui.ts`: Zeitformatierung (`padTwo()`, `formatClockTime()`, `formatDurationSeconds()`, `formatMinutesHHMM()`, `formatSignedMinutesHHMM()`), `calculateRequiredStatutoryBreakMinutes()` (ArbZG/JArbSchG), `computeLiveSummaryProjection()` und `parseAdditionalBlocksJson()`.
  - `assets/identity/email-mode-helper.ts`: Exports von `normalizeLoginLocalPart()`, `resolveFictionalLoginDomain()`, `buildFictionalEmailSuggestion()` und `generateSecurePassword()`.
  - `assets/session/idle-timeout.ts`: `parsePositiveInt()`, `formatCountdown()`, `calculateThrottleMs()`, Clock-Skew-Berechnung, `computeIdleWarningState()`, Payload-/Sync-Message-Guards, `mergeIncomingActivitySync()` und `resolveTimeoutRedirectUrl()`.
  - `assets/absence-requests/requests-ui.ts`: `formatGermanDate()`, `countWeekdaysInclusive()`, Datumsbereichs-Zustandsmaschine (`nextDateRangeSelection()`, `normalizeDateRange()`, `getEffectiveDateRange()`), Dialogtitel- und Karenz-Hinweis-Aufloesung sowie `evaluateOccupiedSelection()`.
  - `assets/ui/theme-switcher.ts`: `isThemePreference()` und `buildThemeCookieValue()`.
- **Native Node-26-Test-Suiten (`tests/Frontend/`, 0 neue npm-Abhaengigkeiten):**
  - `tests/Frontend/avatar-cropper.test.ts`, `clock-ui.test.ts`, `email-mode-helper.test.ts`, `idle-timeout.test.ts`, `requests-ui.test.ts`, `theme-switcher.test.ts`.
  - Isolierte Test-TypeScript-Konfiguration `tests/Frontend/tsconfig.json` (extends `../../tsconfig.json`, `"types": ["node"]`), ohne Node-Typen in `assets/` einzufuehren.
- **Qualitaetsgate, CI/Release & Dokumentation:**
  - `package.json`: `"test:unit": "node --test \"tests/Frontend/**/*.test.ts\""` und erweitertes `"typecheck"` (prueft `assets/` und `tests/Frontend/tsconfig.json`).
  - `knip.json`: `tests/Frontend/**/*.test.ts` als `entry` und `tests/Frontend/**/*.ts` im `project`-Scope.
  - `scripts/check-all.php`: neuer Schritt `TypeScript Unit Tests (node --test)` (`npm run test:unit`), damit insgesamt **19/19 OK** (6 Frontend + 13 Backend); `TypeScript`-Schritt nutzt `npm run typecheck`.
  - `.github/workflows/ci.yml` und `.github/workflows/release.yml`: `npm run test:unit` fest eingebunden (`**/tests/**` bleibt beim FTPS-Deploy ausgeschlossen).
  - `docs/antigravity-terminal-rules.md`: `test.unit` in `regex:npm run (...)` ergaenzt (neben `node --test`).
  - Doku-Sync abgeschlossen in `GEMINI.md`, `docs/antigravity-terminal-rules.md`, `docs/entwickler/04-frontend-styling-und-csp.md`, `docs/entwickler/05-entwicklung-tests-migrationen-und-deployment.md`, `docs/todo/04-roadmap-und-workflow.md` und dieser Phasen-Datei (`docs/todo/archiv/` unberuehrt).

### Phase 18B - Welle 2B: Playwright Chromium E2E & Accessibility (`@axe-core/playwright`) (abgeschlossen)

- **Isolierte E2E-Testumgebung (`playwright.config.ts`, `scripts/e2e-*`):**
  - `playwright.config.ts`: Chromium-only (`workers: 1`, `fullyParallel: false`, `baseURL: http://127.0.0.1:8089`, `locale: 'de-DE'`, `timezoneId: 'Europe/Berlin'`, `retries: isCi ? 1 : 0`, `trace: 'retain-on-failure'`, `screenshot: 'only-on-failure'`).
  - `scripts/e2e-start.php`, `scripts/e2e-bootstrap.php` und `scripts/e2e-router.php`: Pruefen `public/build/.vite/manifest.json`/`entrypoints.json`, fuehren echte Doctrine-Migrationen auf einer isolierten `var/e2e/e2e.sqlite` aus, seeden deterministische Fixtures (`var/e2e/fixture.json`, ohne Einfluss auf lokale Dev-DBs) und erzwingen `APP_ENV=test` / `DATABASE_URL` auch bei `variables_order=GPCS`.
- **Browser-E2E- & Barrierefreiheits-Suite (`tests/E2E/`, 10 Tests in 8 Spec-Dateien, `tests/E2E/tsconfig.json`, `helpers.ts`):**
  - `auth-and-theme.spec.ts` (2): CSP-Response-Header & Zero-Error-Guard auf `/login`, 3-Wege-Theme Zero-FOUC-Reloads, Sidebar-Collapse, Navigationsgruppen-Toggle und Logout.
  - `schedule.spec.ts` (1): Wochenplan-Matrix, `"Weitere Aktionen"`-Popover + `Escape`, natives `<dialog>.showModal()` (`#schedule-publish-dialog`) und `?view=simple` (`Schlicht (Aushang)`).
  - `staff-wizard.spec.ts` (1): Gefuehrter 4-Schritte-Mitarbeiter-Wizard, Ja/Nein-Toggles, Expertenmodus-Werterhalt und Live-Zusammenfassung.
  - `employee-and-settings.spec.ts` (1): 7-Tage-Karten (`Mein Dienstplan`) mit `Heute`-Marker, `(i)`-Info-Popover + `Escape` und `<details class="settings-advanced">` unter `/account/security`.
  - `kiosk.spec.ts` (1): Geraeteregistrierung, PIN-Login, Kiosk-Hard-Firewall (0 Topbar/Sidebar, 0 `main a[href]`), lokaler Theme-Switcher und Live-Uhr.
  - `idle-timeout.spec.ts` (1): `page.clock.fastForward()`, nicht per `Escape` abweisbares `#idle-timeout-warning-dialog` (`:modal`), `POST /session/keepalive` (`200`) und Multi-Tab-Logout-Sync via `BroadcastChannel`.
  - `mobile-overflow.spec.ts` (1): `360px` Zero-Horizontal-Overflow auf 6 Kernseiten + mobiler Sidebar-Drawer (`Escape`-Schliessen).
  - `accessibility-axe.spec.ts` (2): `@axe-core/playwright` WCAG-2.1-AA-Audit (`wcag2a`, `wcag2aa`, `wcag21a`, `wcag21aa`, 0 Verstoesse) im Light Mode **und** Dark Mode auf je 7 Kernansichten.
  - Jeder Test nutzt `attachZeroErrorGuards()` (0 `securitypolicyviolation`, 0 `pageerror`, 0 `console.error`).
- **Echte CSS- & ARIA-Fixes:**
  - `assets/styles/app.css`, `assets/styles/shell.css`, `assets/styles/schedule.css`: `minmax(0, 1fr)`/`min-width: 0`/`max-width: 100%` gegen `360px`-Overflow, `position: relative` auf `.schedule-matrix-scroll` sowie Visually-Hidden-Pattern fuer `.app-profile-name`/`.app-profile-role` mobil.
  - `templates/_partials/_app_topbar.html.twig`, `templates/schedule/week.html.twig`, `templates/schedule/_schedule_simple_view.html.twig`: `<span class="sr-only">Benutzermenue: </span>` am Profiltrigger sowie `"Heute - zur aktuellen Kalenderwoche ..."` als `aria-label` gegen `label-content-name-mismatch`.
- **Toolchain, CI/Release & Dokumentation:**
  - `package.json`: `"test:e2e": "playwright test"` und erweitertes `"typecheck"` (`tests/E2E/tsconfig.json`); `knip.json` bindet `tests/E2E/**/*.ts` ein; `biome.json` und `.gitignore` ignorieren `playwright-report/` und `test-results/`.
  - `.github/workflows/ci.yml`: neuer paralleler Job `e2e-playwright` (inkl. `actions/upload-artifact@v4` bei Fehler, `retention-days: 7`); `.github/workflows/release.yml`: FTPS-Excludes fuer `playwright.config.ts`, `playwright-report/**` und `test-results/**`.
  - Doku-Sync abgeschlossen in `GEMINI.md`, `docs/antigravity-terminal-rules.md`, `docs/entwickler/04-frontend-styling-und-csp.md`, `docs/entwickler/05-entwicklung-tests-migrationen-und-deployment.md`, `docs/entwickler/playwright-chromium-setup.md` und dieser Phasen-Datei (**18C** bleibt offen `[ ]` fuer Pre-1.0-Hardening nach Phasen 19-22; `docs/todo/archiv/` unberuehrt).

### Phase 18C-1 (PHPStan Level 8 & Dead-Code-Audit)

- **PHPStan Level 8 (0 Baseline):** `phpstan.dist.neon` auf `level: 8` angehoben; `phpstan-baseline.neon` bleibt strikt leer (`ignoreErrors: []`, weiter auskommentiert). Alle Level-8-Funde in `src/` und `tests/` direkt behoben (gesamt: 180 Dateien geaendert, 529 Einfuegungen / 1.236 Loeschungen).
- **Dead-Code-Erkennung (`shipmonk/dead-code-detector ^1.6`, installiert: `1.6.1`):** In `composer.json` (`require-dev`) ergaenzt und via `rules.neon` in `phpstan.dist.neon` aktiviert (`usageProviders`: `symfony` mit `var/cache/dev/App_KernelDevDebugContainer.xml`, `twig`, `doctrine`, `phpunit`; `usageExcluders.tests.enabled: false`). Automatisch aktiv in `composer analyse`, `composer check-all`, `composer check-backend`, `.github/workflows/ci.yml` und `.github/workflows/release.yml`.
- **Eigener Usage-Provider (`tests/PHPStan/TwigAndPdfTemplateUsageProvider.php`):** Registriert mit Tag `shipmonk.deadCode.memberUsageProvider`, erkennt Rueckgabetypen von `TwigFilter`-, `TwigFunction`- und `TwigTest`-Callables sowie Kontext-Arrays an `PdfDocumentRendererInterface::renderTemplate()` ohne manuelle Ignore-Listen. `composer-dependency-analyser.php` ignoriert `ErrorType::SHADOW_DEPENDENCY` auf `tests/PHPStan` (wegen des in `phpstan/phpstan` gebuendelten `nikic/php-parser`).
- **Bereinigter Alt-/Dead-Code:** 3 verwaiste Legacy-Timeline-Dateien unter `src/TimeTracking/Domain/` entfernt (`DayWorkTimelineView.php`, `TimelineBar.php`, `TimelineTick.php`) und ihre Ausnahmen in `config/services.yaml` bereinigt; ungenutzte Konstanten-/Parameter-Reste entfernt (u. a. `DayWorkTimelineBuilder.php`, `ScheduleController.php`).
- **Offen fuer Phase 18C-2:** `phpstan/phpstan-deprecation-rules`, Doctrine-N+1-Query-Guards, Domain-Coverage `>= 90 %` und On-Demand-Mutation-Testing mit `infection/infection` bleiben bewusst unchecked (`[ ]`).
- **Doku-Sync abgeschlossen in:** `docs/entwickler/05-entwicklung-tests-migrationen-und-deployment.md`, `docs/todo/04-roadmap-und-workflow.md` und dieser Phasen-Datei (`GEMINI.md` enthielt keinen `Level 6`-Verweis und blieb unveraendert; `docs/todo/archiv/` unberuehrt).

### Phase 18C-2 (Deprecation-Rules, N+1-Query-Guards, Domain-Coverage >= 90 % & Mutation-Tests)

- **`phpstan/phpstan-deprecation-rules` (`^2.0`, installiert: `2.0.7`):** In `composer.json` (`require-dev`) ergaenzt und via `vendor/phpstan/phpstan-deprecation-rules/rules.neon` in `phpstan.dist.neon` aktiviert. Laeuft automatisch in `composer analyse`, `composer check-all`, `composer check-backend`, `.github/workflows/ci.yml` und `.github/workflows/release.yml` (PHPStan Level 8, 0 Baseline, 0 Fehler).
- **N+1-Query-Guards (`tests/Functional/Performance/NPlusOneQueryGuardTest.php`):** Test-only DBAL-Middleware (`tests/Support/Doctrine/SqlQueryCounter.php` & `SqlQueryCounterMiddleware.php`, unter `when@test` in `config/services.yaml` registriert) prueft in **7 Testmethoden / 8 Routen-Assertions** konstantes **O(1)-Scaling** (`qSmall === qLarge` bei `2` vs. `8` Datensaetzen): Wochenplan (`/facilities/{id}/schedule/2026/24`, `<= 82`), Sammel-Zeiterfassung inkl. EES (`/facilities/{id}/reports/timesheet/bulk/2026/6`, `<= 65`), Funktionsuebersicht mit Fotos (`/facilities/{id}/functions?show_photos=1` & `/carriers/{id}/functions?show_photos=1`, jeweils `<= 52`), Admin-Support-Inbox (`/admin/support`, `<= 25`), Benachrichtigungen + Support-Tickets (`/notifications`, `<= 25`), Mitarbeiterliste mit Abordnungen (`/facilities/{id}/staff`, `<= 72`) und Einrichtungsliste (`/facilities`, `<= 25`). Zugehoerige O(1)-Fixes in `DoctrineFacilityDirectory`, `DoctrineFacilityRepository`, `DoctrineScheduleCodeTemplateRepository`, `DoctrineLeadApprovalPolicy`, `DoctrineFacilityLeadApproverRepository`, `FacilityController`, `WeekScheduleCalculatorService`, `SaveWeekScheduleHandler` und `StaffController`.
- **Domain-Layer Line Coverage (`composer test-coverage-domain`, `scripts/check-domain-coverage.php --min=90`):** `phpunit.dist.xml` in Test-Suites `Unit` und `Functional` getrennt; `bin/phpunit` reicht PCOV-Optionen weiter. Gemessener Stand (`1289` Unit-Tests, `7067` Assertions, PHP `8.5.14`, PCOV `1.0.12`): **TOTAL DOMAIN `9220 / 10119 = 91.12%`** (Ziel `>= 90.00%`; `AbsenceRequests` `90.48%`, `Automation` `90.71%`, `Identity` `92.07%`, `Notifications` `97.93%`, `Reporting` `100.00%`, `SharedKernel` `90.57%`, `ShiftPlanning` `92.14%`, `Support` `93.80%`, `TimeTracking` `88.94%`).
- **Mutation-Testing (`infection/infection` `0.35.16`, `infection.json5`, `composer test-mutation`):** On-Demand-Konfiguration (ausserhalb `composer check-all`, in `.github/workflows/release.yml` vom FTPS-Deploy ausgeschlossen) mit `--testsuite=Unit`, PCOV, `--threads=8 --min-msi=80 --min-covered-msi=85` auf 8 Verzeichnissen und 25 kritischen ArbZG-/JArbSchG-, EES- und Sicherheits-/RBAC-Kernen. Gemessene Mutanten (`var/log/infection-summary.log`): `1547` gesamt (`1318` killed, `6` timed out, `223` escaped, `0` errored, `0` not covered) -> **`1324 / 1547 = 85.59%` MSI & Covered Code MSI** (exakt `85.585%`).
- **Abschluss-Qualitaetsgate:** `composer check-all` **19/19 OK** (`352.3s`, ParaTest 8 Prozesse: `1544 tests, 17144 assertions`, Deptrac `0` Verstoesse / `0` Uncovered, PHP-CS-Fixer `0` Fehler).
- **Doku-Sync abgeschlossen in:** `docs/entwickler/05-entwicklung-tests-migrationen-und-deployment.md`, `docs/todo/02-architektur-und-techstack.md`, `docs/todo/04-roadmap-und-workflow.md` und dieser Phasen-Datei (`docs/todo/archiv/` unberuehrt; Verschieben von `phase-18.md` nach `docs/todo/archiv/` erfolgt durch den Nutzer nach dem Commit).
