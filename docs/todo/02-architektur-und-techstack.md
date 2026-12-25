# Architektur & Tech-Stack

## 1. Vorhandener Tech-Stack (aktueller Projektstand)

### Backend

- **Framework:** Symfony 7.4 LTS (`symfony/framework-bundle`, `twig-bundle`, `validator`, `console`, `dotenv`, `yaml`, `security-bundle`, `uid`)
- **PHP:** Zielplattform `PHP 8.3.0` (`composer.json -> config.platform.php: 8.3.0` fuer Shared Webhosting oder VServer), lokale Entwicklung unter PHP 8.5.13 / XAMPP
- **Strictness:** Jede PHP-Datei startet mit `declare(strict_types=1);`
- **Datenbank / ORM:** Doctrine ORM 3.3, Doctrine Bundle 2.18, Doctrine Migrations Bundle, MariaDB/MySQL (lokal XAMPP MariaDB 10.4.32, Produktion MariaDB/MySQL, Tests via SQLite + Multi-Plattform-Migrationen)
- **Security & Extensions:** `ext-zip`, `ext-openssl`, `web-auth/webauthn-lib:^5.3` (Passkeys), `chillerlan/php-qrcode` (SVG-QR-Codes); fuer spaeteren serverseitigen PDF-Export optional `dompdf/dompdf` zusaetzlich zum vorhandenen DIN-A4-Browser-Print-CSS

### Frontend

- **Bundler:** Vite 8.4 + `pentatrion/vite-bundle` 8.2 + `vite-plugin-symfony` 8.2.4
- **Sprache:** Striktes TypeScript 7 (`strict: true`, `noImplicitAny`, `noUncheckedIndexedAccess`, `erasableSyntaxOnly: true`, `verbatimModuleSyntax: true`) - **kein React, kein Vue, kein SCSS**
- **Styling:** Natives CSS unter `assets/styles/` mit `@layer base, layout, components, modals;`, CSS-Nesting, `color-mix()` und DIN-A4-`@media print`. Kein `!important`.

### Qualitaetssicherung & CI/CD

- **PHP:** PHP-CS-Fixer (`@Symfony`, `declare_strict_types`, `yoda_style: false`), **PHPStan Level 8 (0 Baseline, inkl. `shipmonk/dead-code-detector` & `phpstan/phpstan-deprecation-rules`)** (`phpstan-symfony`, `phpstan-doctrine`, `phpstan-phpunit`, `phpstan-disallowed-calls`), PHPUnit 12 & ParaTest (mit `bin/phpunit`-/`bin/paratest`-Wrapper fuer SQLite/ZIP/PCOV, `NPlusOneQueryGuardTest` via `SqlQueryCounterMiddleware`, `composer test-coverage-domain` >= 90 % / aktuell `91.12%` Domain-Line-Coverage sowie On-Demand-Mutation-Testing mit `infection/infection` `0.35.16` via `composer test-mutation`), Rector 2.9 (Ziel: PHP 8.3)
- **Architektur-Guard:** Deptrac (`deptrac.yaml`, fest in `composer deptrac` und CI integriert, 0 Verstoesse, 0 Uncovered)
- **Frontend:** Biome 2.6, `tsc --noEmit`, native `node --test` TypeScript-Unit-Tests (`npm run test:unit`), Playwright Chromium E2E & `@axe-core/playwright` (`npm run test:e2e`), Knip 6.48 (Unused Code)
- **Git & Release:** Husky (`pre-commit`, `commit-msg`), Commitlint (Conventional Commits), Release-it, GitHub Actions CI (`ci.yml`) + FTPS-Deployment auf den Zielserver inkl. optionalem automatischem Post-Deploy-Migrationsaufruf (`release.yml`)

## 2. Architekturprinzipien (KISS + VSA + gezieltes DDD)

- **Vertical Slice Architecture (VSA):** Gliederung nach fachlichen Bounded Contexts. Jeder Slice kapselt seine eigenen Use Cases (Commands/Queries/Handler), DTOs, Controller, Templates und Ports.
- **Gezieltes DDD:** Reines Domain-Modell nur dort, wo echte Fachregeln liegen (insbesondere `SharedKernel/Domain`, `ShiftPlanning/Domain`, `Automation/Domain`, `TimeTracking/Domain`, `AbsenceRequests/Domain`). Keine ueberkonstruierten Abstraktionen fuer simples CRUD.
- **Strikte Schichtentrennung (durch `deptrac.yaml` erzwungen):**
  - `Domain/`: Reines PHP (Value Objects, Entities, Policies, Domain Services, Repository-Interfaces). **Null** Symfony- oder Doctrine-Imports.
  - `Application/`: Use Cases, Command/Query-DTOs, Ports.
  - `Infrastructure/`: Doctrine-Entities/Mapper/Repositories, File-/ZIP-Adapter, Security-Voter, Controller.
- **Slice-Kommunikation:** Ausschliesslich ueber schlanke Ports und immutable DTOs unter `src/Contracts/`.

### Aktuelle Verzeichnisstruktur unter `src/`

```text
src/
├── SharedKernel/             # Pure Domain Value Objects (TimeOfDay, TimeRange, Minutes, IsoWeek, UUID-IDs, ClockInterface) + Infrastructure (SystemClock, UuidV7)
├── Contracts/                # Schlanke Read-DTOs / Ports zwischen Slices (Deptrac-ueberwacht)
├── Identity/                 # 6-stufiges RBAC, PermissionGroups, Delegationen, Voter, MFA (TOTP RFC 6238 + Passkeys), Audit-Log, Setup/System/Deploy
├── Facility/                 # Traeger (Carriers), Einrichtungen (Tenants), StorageMode (DB vs. File/ZIP), Bereiche/Etagen, Pausen-Variante, Keyword-Farben, Einstellungen
├── StaffManagement/          # Mitarbeitende, Qualifikationen, Vertragsstunden, Startkonten (persistenzentkoppelt)
├── ShiftPlanning/            # Kern-DDD-Slice: Wochenplaene, Dienstbloecke, Pausen-/Arbeitszeit-/Salden-Engine, Live-Validierung, Diensttausch & Vertretung
├── WorkspaceStorage/         # Dual-Storage-Adapter: Doctrine-Persistenz vs. versionierter JSON/ZIP-Export/Import + Moduswechsel
├── Reporting/                # Read-Models & Projektionen: Monats-Zeiterfassung, Etagen-/Bereichsplan, Einzel-MA-Zeitraum, Jahreszusammenfassung, Jahreswechsel, Print-CSS
├── Automation/               # Pure Domain (Besetzungspruefung, Vorlagen, Muster, Rollende Dienste, regelbasierter Auto-Scheduler) + Automatisierungs-Hub
├── TimeTracking/             # Pure Domain (PunchStateMachine, TrackedWorkTimeCalculator, Alerts) + Optionale Live-Stempeluhr, Revisionshistorie & Vier-Augen-Freigabe
├── AbsenceRequests/          # Pure Domain (Kontingente, Zeitraum-Expander) + Urlaubs-/Mehrzeit-/Zeitkorrektur-Antraege & Krankmeldungs-Assistent
└── Notifications/            # In-App-Benachrichtigungszentrum (Glocke, Ungelesen-Zaehler, Verlauf)

```

## 3. Dual-Storage-Konzept (pro Einrichtung umschaltbar)

Das Umschalten zwischen **Datenbank-Modus** (`database`) und **Datei-/Session-Modus** (`file_zip`) erfolgt **pro Einrichtung** (`Facility.storageMode`).

### 3.1 Technische Trennung ueber Ports & Adapters

- Alle planungsbezogenen Use Cases in `StaffManagement`, `ShiftPlanning`, `Reporting` und `Automation` arbeiten gegen das gemeinsame Port-Interface `PlanningWorkspaceRepositoryInterface` in `src/Contracts/Workspace/`.
- `DelegatingWorkspaceRepository` waehlt anhand der aktiven Einrichtung automatisch die passende Implementierung:
- **`DatabaseWorkspaceAdapter`:** Liest und schreibt transaktional ueber Doctrine ORM in MariaDB/MySQL (Mandanten-Isolation ueber `facility_id` in jeder Query).
- **`FileSessionWorkspaceAdapter`:** Speichert **keine** operativen Mitarbeiter-, Plan- oder Automationsdaten in der Datenbank. Beim Oeffnen laedt die Leitung ihre lokale `.zip`-Arbeitsdatei hoch; Aenderungen werden in fluechtiger Symfony-Session gehalten (mit Dirty-Flag) und beim Speichern als neue, versionierte `.zip`-Datei heruntergeladen.

- **Guardrail fuer kollaborative Workflows:** Live-Stempeluhr (`TimeTracking`), asynchrone Abwesenheits-/Zeitkorrektur-Antraege (`AbsenceRequests`) und Diensttausch-Vorschlaege (`ShiftChangeProposal`) erfordern den Datenbank-Modus (`database`). Der Krankmeldungs-Assistent, Planung, Reports, Vorlagen und Auto-Scheduler laufen in beiden Modi.

### 3.2 Format der Arbeitsdatei (`.zip`)

Ein ZIP-Archiv mit strukturierter JSON-Datei (kompakt, pruefbar, abwaertskompatibel, inkl. Zip-Slip- und 10-MB-Groessenschutz):

- `manifest.json`: `schema_version` (`"1.0"`), `app_version`, `facility_id`, `planning_year`, `exported_at`, `checksum_sha256`
- `workspace.json`:
- `facility`: Einstellungen, Bereiche/Etagen, Pausen-Variante, Keyword-Farben, Feiertage/freie Tage
- `staff`: Mitarbeitende, Stammdaten, Qualifikationen, Konten-Startwerte
- `weeks`: KW 1-53 (Einrichtungs-Tagesinfos, Dienstbloecke, Tagesnotizen, Korrekturen, Bemerkungs-Overrides, ab Phase 7C Ist-Abweichungen)
- `automation`: Schichttypen, Besetzungsregeln, Vorlagen, Muster, Rollende Dienste, Fairness-/Monatslimits, Mitarbeiter-Planungsprofile

- Optional: Passwort-Schutz / Verschluesselung der Arbeitsdatei als spaetere Ausbaustufe.

### 3.3 Modus-Wechsel pro Einrichtung

- **DB -> Datei-Modus:** Exportiert den kompletten Einrichtungsstand als `.zip`, optional mit anschliessendem Loeschen der operativen Personal-/Plandaten aus der DB (nach expliziter Bestaetigung im `<dialog>`). Dabei werden DB-only-Funktionen wie `timeTrackingEnabled` und `autoApproveHourlyOvertimeReduction` automatisch deaktiviert.
- **Datei -> DB-Modus:** Importiert eine validierte `.zip`-Datei (oder den aktiven Session-Stand) atomar in die Datenbank der Einrichtung und leert die fluechtige Session-Kopie.

## 4. Sicherheit, CSP & UX-Leitplanken (aus `GEMINI.md`)

- Strikte CSP: Keine Inline-Event-Handler (`onclick=`, `oninput=`) in Twig oder JS/TS.
- Twig Auto-Escaping immer aktiv (`|raw` vermeiden; TOTP-QR-Codes ueber eigenen `image/svg+xml`-Endpunkt).
- Keine nativen `alert()`, `confirm()`, `prompt()` - stattdessen zugaengliche `<dialog>`-Modals und Toast-Benachrichtigungen.
- TOTP-Secrets werden mit dediziertem `APP_ENCRYPTION_KEY` (AES-256-GCM, versioniert `v2:`, Rotations-Fallback ueber `APP_ENCRYPTION_KEY_PREVIOUS`) verschluesselt.
- Keine echten personenbezogenen Daten in Tests, Fixtures, Logs oder im Git-Repo.
- Keine Secrets in committeten `.env*`-Dateien.

## 5. Betrieb ohne CLI / SSH (Shared Webhosting)

- **Kein Konsolenzwang:** Alle Erstinstallations-, Update- und Wartungsaufgaben (DB-Migrationen, ersten Superadmin anlegen, Cache leeren, Schluesselrotation, Notfall-Reset) sind vollstaendig per FTP + Browser bzw. GitHub Actions bedienbar (CLI-Befehle bleiben als optionale Alternative erhalten).
- **Erst-Setup (`/setup`):** Erkennt fehlende DB-Tabellen oder fehlenden Superadmin, fuehrt Migrationen direkt in PHP aus und legt den ersten Superadmin an. In `prod` durch `APP_SETUP_TOKEN` (per FTP in `.env.prod.local`) geschuetzt; nach erfolgreichem Abschluss dauerhaft gesperrt (`404`).
- **Superadmin-Wartungsbereich (`/admin/system`):** Exklusiv fuer `ROLE_SUPER_ADMIN`. Jede ausfuehrende Wartungsaktion erfordert frische Step-Up-Bestaetigung (aktuelles Passwort + frischer TOTP-Code ODER frische Passkey-Bestaetigung) und schreibt einen Audit-Log-Eintrag.
- **Automatisierte Post-Deploy-Migration (`/deploy/migrate` & `/deploy`):** Isolierte `deploy`-Firewall (`security: false` vor `main`, unabhaengig von `app_user`), geschuetzt durch `APP_DEPLOY_TOKEN` + DB-unabhaengiges Rate-Limit (deaktiviert = `404`). Wird von `.github/workflows/release.yml` nach FTPS-Upload automatisch aufgerufen und steht als Browser-Fallback bereit.
