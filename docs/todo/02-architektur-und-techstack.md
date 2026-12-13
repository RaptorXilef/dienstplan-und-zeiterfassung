# Architektur & Tech-Stack

## 1. Vorhandener Tech-Stack (Repository-Ist-Stand)

### Backend

- **Framework:** Symfony 7.4 LTS (`symfony/framework-bundle`, `twig-bundle`, `validator`, `console`, `dotenv`, `yaml`)
- **PHP:** Zielplattform `PHP 8.3.0` (`composer.json -> config.platform.php: 8.3.0` fuer IONOS Shared Hosting), lokale Entwicklung unter PHP 8.6 / XAMPP
- **Strictness:** Jede PHP-Datei startet mit `declare(strict_types=1);`
- **Datenbank / ORM:** Doctrine ORM 3.3, Doctrine Bundle 2.18, MariaDB/MySQL (lokal XAMPP MariaDB 10.4.32, Produktion IONOS MariaDB)
- **Zusaetzlich zu installieren (ab Phase 2):** `symfony/security-bundle`, `symfony/uid` (UUIDv7), `doctrine/doctrine-migrations-bundle`, fuer PDF-Export spaeter z. B. `dompdf/dompdf` oder Browser-Print-CSS

### Frontend

- **Bundler:** Vite 8.4 + `pentatrion/vite-bundle` 8.2 + `vite-plugin-symfony` 8.2.4
- **Sprache:** Striktes TypeScript 7 (`strict: true`, `noImplicitAny`, `noUncheckedIndexedAccess`, `erasableSyntaxOnly: true`, `verbatimModuleSyntax: true`) - **kein React, kein Vue, kein SCSS**
- **Styling:** Natives CSS unter `assets/styles/` mit `@layer base, layout, components, modals;`, CSS-Nesting und `color-mix()`. Kein `!important`.

### Qualitaetssicherung & CI/CD

- **PHP:** PHP-CS-Fixer (`@Symfony`, `declare_strict_types`, `yoda_style: false`), PHPStan Level 6 (`phpstan-symfony`, `phpstan-doctrine`, `phpstan-phpunit`, `phpstan-disallowed-calls`), PHPUnit 12, Rector 2.9 (Ziel: PHP 8.3)
- **Architektur-Guard:** Deptrac (Vorlage liegt als `deptrac.yaml.txt` im Repo und wird auf die Ziel-Slices angepasst)
- **Frontend:** Biome 2.6, `tsc --noEmit`, Knip 6.48 (Unused Code)
- **Git & Release:** Husky (`pre-commit`, `commit-msg`), Commitlint (Conventional Commits), Release-it, GitHub Actions CI (`ci.yml`) + FTPS-Deployment auf IONOS (`release.yml`)

## 2. Architekturprinzipien (KISS + VSA + gezieltes DDD)

- **Vertical Slice Architecture (VSA):** Gliederung nach fachlichen Bounded Contexts. Jeder Slice kapselt seine eigenen Use Cases (Commands/Queries/Handler), DTOs, Controller, Templates und Ports.
- **Gezieltes DDD:** Reines Domain-Modell nur dort, wo echte Fachregeln liegen (insbesondere `ShiftPlanning` / `TimeTracking`). Keine ueberkonstruierten Abstraktionen fuer simples CRUD.
- **Strikte Schichtentrennung:**
  - `Domain/`: Reines PHP (Value Objects, Entities, Policies, Domain Services, Repository-Interfaces). **Null** Symfony- oder Doctrine-Imports.
  - `Application/`: Use Cases, Command/Query-DTOs, Ports.
  - `Infrastructure/`: Doctrine-Entities/Mapper/Repositories, File-/ZIP-Adapter, Security-Voter, Controller.

### Ziel-Verzeichnisstruktur unter `src/`

```text
src/
├── SharedKernel/             # Value Objects (TimeOfDay, TimeRange, Minutes, IsoWeek, FacilityId), Clock
├── Contracts/                # Schlanke Read-DTOs / Schnittstellen zwischen Slices (Deptrac-ueberwacht)
├── Identity/                 # Benutzerkonten, Authentifizierung, Rollen, Facility-Zuordnung, Voter
├── Facility/                 # Einrichtungen (Tenants), StorageMode (DB vs. File/ZIP), Bereiche/Etagen,
│                             # Pausen-Variante, Keyword-Farben, Druck-/Detailgrad-Einstellungen
├── StaffManagement/          # Mitarbeitende, Vertragsstunden-Historie, Jugendlich-Flag, Konten-Startwerte
├── ShiftPlanning/            # Kern-DDD-Slice: Wochenplaene, Dienstbloecke, Pausen-Engine,
│                             # Arbeitszeit-/Salden-Engine, Live-Plausibilitaetspruefung
├── WorkspaceStorage/         # Dual-Storage-Adapter: Doctrine-Persistenz vs. versionierter JSON/ZIP-Export/Import
├── Reporting/                # Read-Models & Projektionen: Zeiterfassung, Etagenplan, Einzel-MA-Zeitraum,
│                             # Jahreszusammenfassung, Print/PDF-Ansichten
└── Automation/               # Spaeter (Phase 5): Wochenvorlagen, feste Muster, rollende Dienste, Mindestbesetzung
```

## 3. Dual-Storage-Konzept (pro Einrichtung umschaltbar)

Das Umschalten zwischen **Datenbank-Modus** und **Datei-/Session-Modus** erfolgt **pro Einrichtung** (`Facility.storageMode`).

### 3.1 Technische Trennung ueber Ports & Adapters

- Alle Use Cases in `StaffManagement`, `ShiftPlanning` und `Reporting` arbeiten gegen ein gemeinsames Port-Interface (z. B. `PlanningWorkspaceRepositoryInterface`).
- Ein `StorageModeResolver` waehlt anhand der aktiven Einrichtung die passende Implementierung:
  - **`DatabaseWorkspaceAdapter`:** Liest und schreibt ueber Doctrine ORM in MariaDB/MySQL (Mandanten-Isolation ueber `facility_id` in jeder Query).
  - **`FileSessionWorkspaceAdapter`:** Speichert **keine** Mitarbeiter- oder Dienstplandaten in der Datenbank. Beim Oeffnen laedt die Leitung ihre lokale `.zip`-Arbeitsdatei hoch; Aenderungen werden im Client/fluechtiger Session gehalten und beim Speichern als neue, versionierte `.zip`-Datei heruntergeladen.

### 3.2 Format der Arbeitsdatei (`.zip`)

Ein ZIP-Archiv mit strukturierter JSON-Datei (kompakt, pruefbar, abwaertskompatibel):

- `manifest.json`: `schema_version` (z. B. `"1.0"`), `app_version`, `facility_type`, `exported_at`, `checksum_sha256`
- `workspace.json`:
  - `facility`: Einstellungen, Bereiche/Etagen, Pausen-Variante, Keyword-Farben, Feiertage/freie Tage
  - `staff`: Mitarbeitende, Stammdaten, Konten-Startwerte
  - `weeks`: KW 1-53 (Einrichtungs-Tagesinfos, Dienstbloecke, Tagesnotizen, Korrekturen)
- Optional: Passwort-Schutz / Verschluesselung der Arbeitsdatei als spaetere Ausbaustufe.

### 3.3 Modus-Wechsel pro Einrichtung

- **DB -&gt; Datei-Modus:** Exportiert den kompletten Einrichtungsstand als `.zip`, optional mit anschliessendem Loeschen der operativen Personal-/Plandaten aus der DB (nach expliziter Bestaetigung im `<dialog>`).
- **Datei -&gt; DB-Modus:** Importiert eine validierte `.zip`-Datei atomar in die Datenbank der Einrichtung.

## 4. Sicherheit, CSP & UX-Leitplanken (aus `GEMINI.md`)

- Strikte CSP: Keine Inline-Event-Handler (`onclick=`, `oninput=`) in Twig oder JS/TS.
- Twig Auto-Escaping immer aktiv (`|raw` vermeiden).
- Keine nativen `alert()`, `confirm()`, `prompt()` - stattdessen zugangliche `<dialog>`-Modals und Toast-Benachrichtigungen.
- Keine echten personenbezogenen Daten in Tests, Fixtures, Logs oder im Git-Repo.
- Keine Secrets in committeten `.env*`-Dateien.

## 5. Betrieb ohne CLI / SSH (IONOS Shared Hosting & Free-Hoster)

- **Kein Konsolenzwang:** Alle Erstinstallations- und Wartungsaufgaben (DB-Migrationen, ersten Superadmin anlegen, Cache leeren, Schluesselrotation, Notfall-Reset) muessen vollstaendig per FTP + Browser bedienbar sein (CLI-Befehle bleiben als optionale Alternative erhalten).
- **Erst-Setup (`/setup`):** Erkennt fehlende DB-Tabellen oder fehlenden Superadmin, fuehrt Migrationen aus und legt den ersten Superadmin an. In `prod` durch `APP_SETUP_TOKEN` (per FTP in `.env.prod.local`) geschuetzt; nach erfolgreichem Abschluss dauerhaft gesperrt (`404`).
- **Superadmin-Wartungsbereich (`/admin/system`):** Exklusiv fuer `ROLE_SUPER_ADMIN`. Jede ausfuehrende Wartungsaktion erfordert frische Step-Up-Bestaetigung (aktuelles Passwort + frischer TOTP-Code ODER frische Passkey-Bestaetigung) und schreibt einen Audit-Log-Eintrag.
