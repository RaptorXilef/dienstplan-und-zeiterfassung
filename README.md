<div align="center">

<img src="./public/brand-icons/app-android-chrome-192x192.png" alt="Logo von Dienstplan & Zeiterfassung" width="64" height="64">

# Dienstplan & Zeiterfassung

**Mandantenfähige Webanwendung für Dienstplanung, Arbeitszeiterfassung, Abwesenheitsmanagement und mehrstufige Trägerverwaltung - entwickelt für Kitas, Horte, Schulen und soziale Einrichtungen.**

<p>
  <a href="https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/actions/workflows/ci.yml"><img src="https://github.com/RaptorXilef/dienstplan-und-zeiterfassung/actions/workflows/ci.yml/badge.svg" alt="CI Quality Checks"></a>
  <img src="https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white" alt="PHP 8.3+">
  <img src="https://img.shields.io/badge/Symfony-7.4%20LTS-000000?logo=symfony&logoColor=white" alt="Symfony 7.4 LTS">
  <img src="https://img.shields.io/badge/TypeScript-7.x-3178C6?logo=typescript&logoColor=white" alt="TypeScript 7.x">
  <img src="https://img.shields.io/badge/Vite-8.x-646CFF?logo=vite&logoColor=white" alt="Vite 8.x">
</p>

<p>
  <img src="https://img.shields.io/badge/PHPStan-Level%208-2B7BB9" alt="PHPStan Level 8">
  <img src="https://img.shields.io/badge/WCAG-2.1%20AA-0B6E4F" alt="WCAG 2.1 AA">
  <img src="https://img.shields.io/badge/CSP-Strict-1E3A8A" alt="CSP Strict">
  <img src="https://img.shields.io/badge/Status-Hobby--Projekt%20%28Pre--1.0%29-D97706" alt="Status: Hobby-Projekt (Pre-1.0)">
  <a href="./LICENSE.md"><img src="https://img.shields.io/badge/Lizenz-All%20Rights%20Reserved-B91C1C" alt="Lizenz: All Rights Reserved"></a>
</p>

<p>
  <a href="#über-das-projekt">Überblick</a> ·
  <a href="#funktionsumfang-im-überblick">Funktionen</a> ·
  <a href="#architektur-und-tech-stack">Tech-Stack</a> ·
  <a href="#dokumentation">Dokumentation</a> ·
  <a href="#quellcode-klonen-und-in-vs-code-ansehen">Klonen &amp; VS Code</a> ·
  <a href="#lokale-testinstallation">Testinstallation</a> ·
  <a href="#lizenz-nutzungsrechte-und-anfragen">Lizenz &amp; Rechte</a> ·
  <a href="#mitwirken-und-beiträge">Mitwirken</a>
</p>

</div>

---

## Über das Projekt

**Dienstplan & Zeiterfassung** löst den typischen Tabellen- und Inselbetrieb rund um Personalplanung in Kitas, Horten, Schulen und vergleichbaren sozialen Einrichtungen ab. Die Anwendung bündelt Dienstpläne, automatisierte Schichtvorschläge, freiwillige Live-Zeiterfassung (inklusive isoliertem Einrichtungs-Kiosk), Abwesenheitsanträge, Krankmeldungen, Auswertungen und eine mehrstufige Träger-/Einrichtungs-Verwaltung in einer zentralen, selbst betreibbaren Webanwendung.

Begriffe wie Träger, Einrichtung, Gruppe oder Bereich lassen sich flexibel an die eigene Organisationsstruktur anpassen. Als Zielumgebung genügen klassisches Shared Webhosting oder ein VServer mit PHP 8.3+ und MariaDB/MySQL - ohne Node.js oder Docker auf dem Server.

> [!NOTE]
> **Ehrlicher Projektstatus (Hobby- & Einzelprojekt, Pre-1.0):**
> Dieses Repository ist ein privat entwickeltes Einzelprojekt in der Vorbereitungs- und Testphase (aktueller Stand: `v0.15.0`, Pre-`v1.0.0-rc.1`). Gleichzeitig ist es bewusst nach professionellen Architektur-, Sicherheits-, Barrierefreiheits- und Teststandards aufgebaut. Es besteht noch keine fertige Produktiv-Freigabe; die Datenschutz- und Vertragsdokumente unter [`docs/rechtliches/`](./docs/rechtliches/01-tom-technische-und-organisatorische-massnahmen.md) sind ausdrücklich **Entwürfe zur späteren juristischen Prüfung**.

---

## Funktionsumfang im Überblick

### Dienstplanung und Automatisierung
- **Interaktive Wochenmatrix:** Zweistufiger Entwurfs-/Veröffentlichungs-Workflow (`Veröffentlichen & Benachrichtigen`), mehrere Schichtblöcke pro Tag, Tagesereignisse, 100-stufiges Undo/Redo und datensparsame lokale Entwurfswiederherstellung.
- **Auto-Scheduler & Regel-Studio:** Konfigurierbares Regel-Studio (5 Tabs), Regelvorlagen, rollierende Planungszeiträume, Fairness-Richtlinien, Live-Besetzungsampel (`F`/`K`/`S`), Vorwochen-Ghost-Hinweise, 1-Klick-Ersatzsuche und Schicht-Tausch (4 Modi).
- **Flexible Arbeitszeitmodelle:** 3 Verteilungsmodi (`even`, `custom_fixed`, `custom_flexible_pool` mit `-0,50 h` bis `+1,50 h` Varianz), befristete Vertragsphasen, ISO-Jahreswechsel-Synchronisation inkl. KW 53 sowie dreistufiger Schutz der Beschäftigungszeiträume (`entryDate` bis `exitDate`).

### Zeiterfassung, Team-Übersicht und Kiosk-Modus
- **Optionale Live-Stempeluhr:** Dreistufiges Zeitmodell (`PunchStateMachine`, `BillingTimeChoiceEvaluator`, `TrackedWorkTimeCalculator`), Nacht-/Mitternachtssplits, vertraglicher Fallback ohne Dienstplan inkl. `ExtraDayOvertime`-Erkennung am 5./6. Zusatztag und Live-Wochenfortschritt.
- **Isolierter Einrichtungs-Kiosk (`/kiosk/{facilityId}/...`):** PIN-Anmeldung mit strikter Kiosk-Hard-Firewall - auf der Stempelansicht `/kiosk/{facilityId}/punch` gibt es **0 externe `<a href>`-Links** zurück in die Hauptanwendung.
- **Team-Zeiterfassung & Anwesenheitskurven:** Deterministische Bestätigung/Wiederöffnung von Leitungs-Hinweisen (SHA-256), konfigurierbarer Standardfilter (`present_only`/`all`) und bedarfsweise ladbare SVG-Anwesenheitsdiagramme mit Soll-/Ist-Vergleich und Qualifikationsfilter.

### Abwesenheiten, 3-stufige Kontingente und Jahreskalender
- **Self-Service-Workflows:** Abwesenheitsanträge (inkl. `BU` und eigener Ganztags-Codes), Stornierungen, sofortige Krankmeldungen (`KA`/`KK`/`KO`) mit Karenztagsregeln, Attest-Anforderung mit automatischer Urlaubsgutschrift, Homeoffice-Genehmigungen und nachträgliche Zeitkorrekturen.
- **Vier-Augen-Prinzip bei Direkteintragungen:** Von der Leitung direkt erfasste Abwesenheiten lassen sich durch Mitarbeitende bestätigen oder beanstanden (`confirmed`/`disputed`) - inkl. neutraler Benachrichtigungen und E-Mails.
- **3-stufige Kontingente & Jahreskalender:** Globale Pflicht-Stufe 1 plus Bereichs-Überschreibungen (`legacy_combined`-kompatibel) sowie ein performanter 12-Monats-Jahreskalender (`?tab=calendar`) mit Art.-9-DSGVO-Maskierung, Bereichsisolation und direkter Genehmigung/Ablehnung mit Live-Kontingentprüfung.

### Mandanten, 7-stufige Rollen und Governance
- **7-stufige Rollenhierarchie:** `ROLE_SUPER_ADMIN` (100), `ROLE_ADMIN` (80), `ROLE_CARRIER` (60), `ROLE_REGIONAL_LEAD` (50), `ROLE_LEITUNG` (40), `ROLE_PLANER` (20) und `ROLE_MITARBEITER` (10).
- **Feingranulare Berechtigungen:** Dreistufige Auflösung über 29 typisierte `Permission`-Fälle (Standardrolle, Berechtigungsgruppen, Einzeldelegationen), strikt gedeckelt durch `DelegationCeiling`.
- **Freigabekette & 3-Wege-Dienstplaner-Modell:** Optionale Leitungs-Freigabekette (`facility.lead_approval_required`) mit Selbstgenehmigungs- und Peer-Bypass-Sperre (`HTTP 403`), Notfall-Admin-Fallback, Trennung von externen/mitarbeitenden Planern und Leitung sowie Personalmobilität/Abordnungen.

### Sicherheit, Datenschutz (DSGVO) und Barrierefreiheit
- **Starke Authentifizierung:** Pflicht-MFA (TOTP, WebAuthn-Passkeys, Recovery-Codes) für `ROLE_SUPER_ADMIN` und `ROLE_ADMIN`, Step-up-Authentifizierung für `/admin/system`, Idle-Session-Timeout und Audit-Log.
- **Verschlüsselung & Geheimnisschutz:** AES-256-GCM-Feldverschlüsselung (`#[EncryptedField]`, Format `v2:`) mit unterbrechungsfreier Schlüsselrotation (`APP_ENCRYPTION_KEY_PREVIOUS`), verschlüsselte Mail-/TOTP-/Export-Geheimnisse sowie automatisches Gitleaks-Secret-Scanning.
- **Strikte CSP & WCAG 2.1 AA:** Keine Inline-Handler, kein Inline-`style=`, kein `|raw`, kein `innerHTML`, `<dialog class="app-dialog">` statt `alert`/`confirm`/`prompt`, neutrale E-Mail-Benachrichtigungen (6 Mail-Treiber + Outbox-Queue) sowie automatisierte Light-/Dark-Mode- und `360px`-Mobile-Prüfungen per Playwright & axe-core.

<details>
<summary><strong>Weitere Details: Berichte, Digitale Unterschrift (EES), PDF & verschlüsselte Exporte</strong></summary>

- **Ansichten & Auswertungen:** Tages-Dashboard, Mitarbeiter-Kalender im Jahr-/Monatsformat (LOGA-Stil), Bereichs- und Einzelzeitraum-Pläne, 10-spaltige Monats- und Sammel-Stundenzettel, Jahresabschluss und Jahreswechsel-Assistent.
- **Digitale Unterschrift (EES):** Kostenfreie, interne digitale Signatur für die Zeiterfassung inklusive Snapshot-Hashing zur Nachvollziehbarkeit.
- **Druck & PDF:** Serverseitiger DIN-A4-PDF-Export über Dompdf (reines CSS 2.1 ohne `var()`/`@layer`) sowie dediziertes Querformat-Druckstylesheet (`print-landscape.css`).
- **Fail-Closed AES-256-ZIP-Export (Schema `2.0`):** Modularer Export (`full_facility`, `single_employee` für Auskunft/Übertragbarkeit nach Art. 15/20 DSGVO, `annual_summaries`) mit Passwortpflicht (`>= 12` Zeichen) und SHA-256-Manifest; Authentifizierungsgeheimnisse werden grundsätzlich nicht exportiert.
- **Lebenszyklus & Hosting-Werkzeuge:** Fiktive Träger-Anmeldeadressen (`is_fictional_email`), konfigurierbare Aufbewahrungs-/Offboarding-Cronjobs und DSGVO-Anonymisierung, eigene Logos pro Organisation/Einrichtung, browserbasierter Erst-Setup-Assistent (`/setup`, sperrt sich selbst mit `HTTP 404` nach Anlage des ersten Superadmins) sowie optionale Token-geschützte Deploy-/Migrations-Endpunkte (`/deploy`, `/deploy/migrate`).

</details>

<details>
<summary><strong>Einblick in den Domain- & Architektur-Aufbau (10 Vertical Slices)</strong></summary>

Die Anwendung ist als modularer Monolith mit Vertical Slice Architecture unter `src/` aufgebaut. Cross-Slice-Abhängigkeiten laufen strikt über `src/Contracts/` und werden mit Deptrac (`deptrac.yaml`) erzwungen. Sechs fachliche Domain-Schichten bleiben vollständig frameworkfrei und rechnen mit ganzzahligen Minuten bzw. Value Objects (Pausen, ArbZG-/JArbSchG-Ruhezeiten, Nachtsplits, Wochen-/Jahressalden):

- `Identity` · `Facility` · `StaffManagement` · `ShiftPlanning` · `WorkspaceStorage`
- `Reporting` · `Automation` · `TimeTracking` · `AbsenceRequests` · `Notifications`
- Gemeinsame Basis: `SharedKernel` und `Contracts`

</details>

---

## Architektur und Tech-Stack

| Bereich | Technologien & verifizierte Versionen |
| :--- | :--- |
| **Backend** | PHP `>= 8.3` (Platform-Pin `8.3.0`), Symfony `7.4.*` LTS, Twig `^3.32`, Doctrine ORM `^3.3` / DBAL `^4.6` / Migrations `^3.10` / Bundle `^2.18` |
| **Frontend** | Node.js `>= 26.0.0`, npm `>= 11.0.0`, TypeScript `^7.0.2` (strikt, `erasableSyntaxOnly`), Vite `^8.4.0`, `vite-plugin-symfony ^8.2.4`, `pentatrion/vite-bundle ^8.2`, natives CSS (`@layer`, Nesting, `color-mix()`, Variante-A-Tokens) |
| **Datenbank & Parität** | MariaDB/MySQL (Produktiv/Lokal) und SQLite (Tests) - jede Migration unterstützt beide Systeme (`MigrationsSchemaSyncTest` + CI-Job `mariadb-parity` mit MariaDB `10.11`) |
| **PDF, QR & Auth** | `dompdf/dompdf ^3.1`, `chillerlan/php-qrcode ^6.0`, `web-auth/webauthn-lib ^5.3`, `web-auth/cose-lib ^4.9`, TOTP + Recovery-Codes |
| **Sicherheit & Datenschutz** | AES-256-GCM-Feldverschlüsselung (`v2:`) mit Key-Rotation, AES-256-ZIP-Export (Schema `2.0`), strikte CSP, Kiosk-Hard-Firewall, Gitleaks `8.24.2`, `composer audit`, `npm audit --audit-level=high` |
| **Qualitätssicherung** | PHPStan `^2.0` **Level 8** (0 Baseline) inkl. Disallowed-Calls & Dead-Code-Detector, Deptrac `^4.7`, Rector `^2.9`, PHP-CS-Fixer `^3.65`, Twig CS Fixer `^4.2`, Composer Dependency Analyser `^1.8`, Biome `^2.6.6` (0 Warnings), Knip `^6.48.0` |
| **Automatisierte Tests** | PHPUnit `^12.0` & ParaTest `^7.20`, Infection `^0.35` (31 kritische Kern-Dateien, `--min-msi=80 --min-covered-msi=85`), PCOV Domain-Coverage (`>= 90%`), Node Test Runner (`node --test`), Playwright `^1.66.1` + `@axe-core/playwright ^4.14.1` |
| **CI/CD & Git-Workflow** | GitHub Actions ([`ci.yml`](./.github/workflows/ci.yml), [`cla-check.yml`](./.github/workflows/cla-check.yml), [`release.yml`](./.github/workflows/release.yml)), Husky `^9.1.7`, Commitlint `^21.2.4` (Conventional Commits), `release-it ^21.1.2` |
| **Hosting** | Shared Webhosting / VServer mit PHP 8.3+ und MariaDB/MySQL (Document Root `public/`); kein Node.js oder Docker auf dem Server erforderlich; optionaler FTPS-Build/Deploy via `workflow_dispatch` |

---

## Dokumentation

Eine zentrale Einstiegsseite findest du unter [`docs/README.md`](./docs/README.md). Alle relevanten Handbücher und Nachschlagewerke im Überblick:

### Benutzerhandbuch (`docs/benutzerhandbuch/`)

| Datei | Inhalt |
| :--- | :--- |
| [`01-erste-schritte-und-login.md`](./docs/benutzerhandbuch/01-erste-schritte-und-login.md) | Erste Schritte, Login, Konto, Passkeys/MFA und Sicherheit |
| [`02-admin-traeger-und-einrichtungen.md`](./docs/benutzerhandbuch/02-admin-traeger-und-einrichtungen.md) | Träger, Einrichtungen, Konten, E-Mail-Versand und Systemwartung |
| [`03-stammdaten-und-arbeitszeitmodelle.md`](./docs/benutzerhandbuch/03-stammdaten-und-arbeitszeitmodelle.md) | Stammdaten, Bereiche, Qualifikationen und Arbeitszeitmodelle |
| [`04-dienstplanung-und-automatisierung.md`](./docs/benutzerhandbuch/04-dienstplanung-und-automatisierung.md) | Dienstplanung, Tagesereignisse, Vorlagen und Auto-Scheduler |
| [`05-stempeluhr-kiosk-und-antraege.md`](./docs/benutzerhandbuch/05-stempeluhr-kiosk-und-antraege.md) | Live-Stempeluhr, Einrichtungs-Kiosk, Anträge und Krankmeldungen |
| [`06-berichte-zeiterfassung-und-jahreswechsel.md`](./docs/benutzerhandbuch/06-berichte-zeiterfassung-und-jahreswechsel.md) | Berichte, Zeiterfassung, Druckansicht, Jahreswechsel und Datenexport |
| [`07-rollen-dienstplaner-und-kontenlebenszyklus.md`](./docs/benutzerhandbuch/07-rollen-dienstplaner-und-kontenlebenszyklus.md) | Rollen, 3-Wege-Dienstplaner-Modell und Kontenlebenszyklus |

### Entwickler-Dokumentation (`docs/entwickler/`)

| Datei | Inhalt |
| :--- | :--- |
| [`01-architektur-und-slices.md`](./docs/entwickler/01-architektur-und-slices.md) | Architektur, Vertical Slices und Datenpersistenz |
| [`02-domain-rechenkern-und-datenmodell.md`](./docs/entwickler/02-domain-rechenkern-und-datenmodell.md) | Domain-Rechenkern und Datenmodell |
| [`03-sicherheit-authentifizierung-und-verschluesselung.md`](./docs/entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md) | Sicherheit, Authentifizierung, Rollen und Verschlüsselung |
| [`04-frontend-styling-und-csp.md`](./docs/entwickler/04-frontend-styling-und-csp.md) | Frontend, natives CSS, Design-Tokens und CSP |
| [`05-entwicklung-tests-migrationen-und-deployment.md`](./docs/entwickler/05-entwicklung-tests-migrationen-und-deployment.md) | Entwicklung, Tests, Migrationen und Deployment |
| [`06-qualitaetspruefungen-und-check-skripte.md`](./docs/entwickler/06-qualitaetspruefungen-und-check-skripte.md) | Qualitätsprüfungen und Check-Skripte im Detail |
| [`gitleaks-secret-scan.md`](./docs/entwickler/gitleaks-secret-scan.md) | Secret-Scanning mit Gitleaks (lokal und GitHub Actions) |
| [`playwright-chromium-setup.md`](./docs/entwickler/playwright-chromium-setup.md) | Playwright & Chromium: Installation, Update und Deinstallation |
| [`twig-coding-standard.md`](./docs/entwickler/twig-coding-standard.md) | Twig Coding Standard & `twig-cs-fixer` (2 Leerzeichen Einrückung) |

### Betrieb, Einrichtung, Rechtliches und Roadmap

| Datei | Inhalt |
| :--- | :--- |
| [`docs/setup-und-installation.md`](./docs/setup-und-installation.md) | Installation, Datenbank-Setup und erster Superadmin |
| [`docs/betrieb-und-cronjobs.md`](./docs/betrieb-und-cronjobs.md) | Betrieb, Cronjobs und E-Mail-Zustellbarkeit (Spam-Schutz-Guide) |
| [`docs/go-live.md`](./docs/go-live.md) | Go-Live-, Sicherheits- und Backup-Checkliste |
| [`docs/url-uebersicht.md`](./docs/url-uebersicht.md) | Vollständige URL-Übersicht nach Rollen |
| [`docs/rollen-und-berechtigungsgruppen.md`](./docs/rollen-und-berechtigungsgruppen.md) | Rollen, Berechtigungsgruppen und Delegationen |
| [`docs/rechtliches/01-tom-technische-und-organisatorische-massnahmen.md`](./docs/rechtliches/01-tom-technische-und-organisatorische-massnahmen.md) | TOM nach Art. 32 DSGVO *(Entwurf zur juristischen Prüfung)* |
| [`docs/rechtliches/02-avv-auftragsverarbeitungsvertrag-entwurf.md`](./docs/rechtliches/02-avv-auftragsverarbeitungsvertrag-entwurf.md) | AVV-Entwurf nach Art. 28 DSGVO *(Entwurf zur juristischen Prüfung)* |
| [`docs/rechtliches/03-datenschutzhinweise-mitarbeitende-und-traeger.md`](./docs/rechtliches/03-datenschutzhinweise-mitarbeitende-und-traeger.md) | Datenschutzhinweise nach Art. 13/14 DSGVO *(Entwurf zur juristischen Prüfung)* |
| [`CHANGELOG.md`](./CHANGELOG.md) | Versionshistorie (aktuell bis `0.15.0`) |
| [`SECURITY.md`](./SECURITY.md) | Sicherheitsrichtlinie und Meldung von Schwachstellen |
| [`CONTRIBUTING.md`](./CONTRIBUTING.md) · [`CLA.md`](./CLA.md) · [`LICENSE.md`](./LICENSE.md) | Beitragsleitfaden, Contributor License Agreement und Lizenz |

<details>
<summary><strong>Konzeptdokumente und Phasen-Archiv (<code>docs/todo/</code>)</strong></summary>

- **Konzept & Planung:** [`00-projekt-ueberblick.md`](./docs/todo/00-projekt-ueberblick.md) · [`01-fachlogik-und-rechenkern.md`](./docs/todo/01-fachlogik-und-rechenkern.md) · [`02-architektur-und-techstack.md`](./docs/todo/02-architektur-und-techstack.md) · [`03-rollen-und-ansichten.md`](./docs/todo/03-rollen-und-ansichten.md) · [`04-roadmap-und-workflow.md`](./docs/todo/04-roadmap-und-workflow.md) · [`05-automatisierung-und-stempeluhr.md`](./docs/todo/05-automatisierung-und-stempeluhr.md) · [`06-stammdaten-und-tagesereignisse.md`](./docs/todo/06-stammdaten-und-tagesereignisse.md) · [`07-ux-feinschliff-und-kiosk-login.md`](./docs/todo/07-ux-feinschliff-und-kiosk-login.md) · [`08-benachrichtigungen-und-mailversand.md`](./docs/todo/08-benachrichtigungen-und-mailversand.md) · [`09-optionale-ideen.md`](./docs/todo/09-optionale-ideen.md)
- **Abgeschlossene Phasen (Archiv bis Phase 30):** [`phase-00-bis-14.md`](./docs/todo/archiv/phase-00-bis-14.md) · [`phase-15.md`](./docs/todo/archiv/phase-15.md) · [`phase-16.md`](./docs/todo/archiv/phase-16.md) · [`phase-17.md`](./docs/todo/archiv/phase-17.md) · [`phase-18.md`](./docs/todo/archiv/phase-18.md) · [`phase-19.md`](./docs/todo/archiv/phase-19.md) · [`phase-20.md`](./docs/todo/archiv/phase-20.md) · [`phase-21.md`](./docs/todo/archiv/phase-21.md) · [`phase-22.md`](./docs/todo/archiv/phase-22.md) · [`phase-23.md`](./docs/todo/archiv/phase-23.md) · [`phase-24.md`](./docs/todo/archiv/phase-24.md) · [`phase-25.md`](./docs/todo/archiv/phase-25.md) · [`phase-26.md`](./docs/todo/archiv/phase-26.md) · [`phase-27.md`](./docs/todo/archiv/phase-27.md) · [`phase-28.md`](./docs/todo/archiv/phase-28.md) · [`phase-29.md`](./docs/todo/archiv/phase-29.md) · [`phase-30.md`](./docs/todo/archiv/phase-30.md)
- **Hinweis zur Entwicklungs-Automatisierung:** [`docs/antigravity-mcp-setup.md`](./docs/antigravity-mcp-setup.md) und [`docs/antigravity-terminal-rules.md`](./docs/antigravity-terminal-rules.md) dokumentieren optionale lokale Editor-/Agenten-Konfigurationen.

</details>

---

## Quellcode klonen und in VS Code ansehen

Um das Projekt in Ruhe zu lesen oder lokal zu evaluieren, klone das Repository und öffne es direkt in Visual Studio Code:

```bash
git clone https://github.com/RaptorXilef/dienstplan-und-zeiterfassung.git
cd dienstplan-und-zeiterfassung
code .
```

**Tipps für VS Code:**
- Im Ordner [`.vscode/`](./.vscode/extensions.json) liegen bereits abgestimmte Workspace-Konfigurationen:
  - [`extensions.json`](./.vscode/extensions.json) empfiehlt u. a. **PHP Intelephense** (auf PHP `8.3.0` gepinnt), **PHP-CS-Fixer**, **Biome**, **Twig Language 2**, **PHPUnit**, **Error Lens**, **EditorConfig** und **GitLens**.
  - [`settings.json`](./.vscode/settings.json) setzt LF-Zeilenenden, ein 120-Zeichen-Lineal, `editor.formatOnSave: false`, Twig-Einrückung mit 2 Leerzeichen sowie sprachspezifische Formatter (PHP-CS-Fixer, Biome, Twig Language 2). Unter Windows ist `Git Bash` als Standard-Terminalprofil vorkonfiguriert.
  - [`tasks.json`](./.vscode/tasks.json) stellt 9 fertige Tasks bereit - darunter `composer check-fast`, `composer check-all`, `composer test`, `composer analyse`, `composer cs-check`, `npm run chk:biome`, `npm run dev`, `npm run build` und `php -S 127.0.0.1:8000 -t public`.

---

## Lokale Testinstallation

> [!WARNING]
> Eine lokale Testinstallation ist im Rahmen der Lizenz ausschließlich für **Privatpersonen** und **nur mit fiktiven Testdaten** auf eigener Hardware zulässig. Verwende niemals echte Mitarbeiter-, Dienstplan-, Abwesenheits- oder Zeiterfassungsdaten ohne vorherige schriftliche Lizenzvereinbarung.

### Voraussetzungen
- **PHP `>= 8.3`** mit den Extensions `ctype`, `dom`, `fileinfo`, `filter`, `gd`, `iconv`, `mbstring`, `openssl`, `zip`
- **Composer**
- **Node.js `>= 26.0.0`** und **npm `>= 11.0.0`**
- **Optional:** MariaDB/MySQL (z. B. über XAMPP) - alternativ funktioniert lokal auch SQLite

### Schritt-für-Schritt-Einrichtung

```bash
# 1. Abhängigkeiten installieren
composer install
npm install
# (Alternativ exakt nach Lockfile: npm ci)

# 2. Frontend-Assets einmalig bauen (optional für den Start ohne Vite-Devserver)
npm run build
```

Erstelle anschließend eine lokale `.env.local` (wird nicht versioniert). Da die eingecheckte `.env` einen PostgreSQL-Platzhalter enthält, überschreibe `DATABASE_URL` mit MariaDB/MySQL oder SQLite:

```dotenv
APP_ENV=dev
APP_DEBUG=1
DEFAULT_URI=http://127.0.0.1:8000

# Option A: MariaDB / MySQL (z. B. XAMPP)
DATABASE_URL="mysql://root:@127.0.0.1:3306/dienstplan_zeiterfassung?serverVersion=10.4.32-MariaDB&charset=utf8mb4"

# Option B: SQLite
# DATABASE_URL="sqlite:///%kernel.project_dir%/var/data_dev.db"

# Eigene Schlüssel generieren (siehe unten)
APP_SECRET="HIER_32_HEX_ZEICHEN_EINTRAGEN"
APP_ENCRYPTION_KEY="HIER_64_HEX_ZEICHEN_EINTRAGEN"
```

Passende Zufallsschlüssel kannst du lokal mit PHP erzeugen:

```bash
php -r "echo bin2hex(random_bytes(16));"
php -r "echo bin2hex(random_bytes(32));"
```

Danach Datenbank anlegen, Migrationen ausführen, ersten Superadmin erstellen und die Anwendung starten:

```bash
# 3. Datenbank anlegen & Migrationen ausführen
php bin/console doctrine:database:create --if-not-exists
composer db-migrate

# 4. Ersten Superadmin anlegen (erzwingt MFA-Einrichtung beim ersten Login)
php bin/console app:user:create-superadmin

# 5. Entwicklungsserver starten (zwei Terminals)
npm run dev
php -S 127.0.0.1:8000 -t public
```

*(Falls du die Symfony CLI installiert hast, kannst du alternativ auch `symfony server:start` nutzen. Ohne CLI auf Shared Webhosting steht nach dem Upload der gebauten Dateien und einer `.env.prod.local` mit `APP_SETUP_TOKEN` der browserbasierte Assistent `/setup` bereit; Details siehe [`docs/setup-und-installation.md`](./docs/setup-und-installation.md).)*

### Wichtige Qualitäts- und Testbefehle

| Befehl | Zweck |
| :--- | :--- |
| `composer check-fast` | Schnelle Zwischenprüfung (17 Schritte: Frontend & Backend ohne Vite-Build und ParaTest) |
| `composer fix` | Intelligentes Auto-Format für geänderte Dateien (Rector, PHP-CS-Fixer, Biome) |
| `composer check-all` | Vollständiges Pflicht-Gate (19/19 Schritte inkl. Vite-Build & ParaTest; Log in `var/log/check-all.log`) |
| `composer verify-phase` | Automatischer Phasen-Runner (Checks, Coverage, E2E sowie bedingt MariaDB/Mutation) |
| `composer test-mariadb` | MariaDB-Paritätsprüfung (Migrationen, Schema-Validierung, Smoke-Tests) |
| `npm run test:unit` | Frontend-Unit-Tests über den nativen Node Test Runner |
| `npm run test:e2e` | Playwright-End-to-End-Tests inkl. axe-core WCAG 2.1 AA & `360px`-Mobile-Check |
| `composer test-coverage-domain` | Domain-Testabdeckung via PCOV (Mindestschwelle `>= 90%`) |
| `composer test-mutation-diff` | Infection-Mutation-Testing auf geänderten Zeilen |
| `composer check-release` | Sequenzieller Release-Check (8 Stufen inkl. E2E, MariaDB, Coverage & Mutation) |

---

## Lizenz, Nutzungsrechte und Anfragen

> [!IMPORTANT]
> **All Rights Reserved - Eigentum von Felix Maywald (alias RaptorXilef).**
>
> `Copyright (c) 2026 Felix Maywald alias RaptorXilef. Alle Rechte vorbehalten / All rights reserved.`
>
> - **Kostenlos erlaubt** ist ausschließlich das **Lesen/Begutachten des Quellcodes** sowie eine **lokale Testinstallation mit fiktiven Testdaten** durch **Privatpersonen** auf eigener Hardware (außerhalb jeder beruflichen, geschäftlichen, vereinsmäßigen, kirchlichen oder dienstlichen Tätigkeit).
> - **Ausdrücklich untersagt ohne vorherige schriftliche Einwilligung / Lizenzvereinbarung** ist **jede** produktive, Pilot-, organisatorische, dienstliche oder kommerzielle Nutzung - ausdrücklich **auch für gemeinnützige Träger (`e.V.`, `gGmbH`, `gUG`, Stiftungen, Wohlfahrtsverbände), kirchliche und konfessionelle Träger, öffentliche und kommunale Einrichtungen sowie Schulen und Unternehmen**. Das gilt ebenso für jede Verarbeitung echter Mitarbeiter- oder Arbeitszeitdaten (auch intern und unentgeltlich) sowie für Weitergabe, SaaS-Hosting oder Veröffentlichung abgeleiteter Versionen.
> - Eingebundene Drittanbieter-Bibliotheken (`composer.json`, `package.json`) bleiben unter ihren jeweiligen Open-Source-Lizenzen unberührt.

- **Vollständige Lizenzbedingungen (DE & EN):** [`LICENSE.md`](./LICENSE.md)
- **Anfragen für Lizenzen, Pilotbetrieb oder Einsatz in Einrichtungen:** [felixmaywaldfotografie.myportfolio.com/lizenzen](https://felixmaywaldfotografie.myportfolio.com/lizenzen)

---

## Mitwirken und Beiträge

Feedback, Bug-Reports, Verbesserungsideen und Pull Requests sind herzlich willkommen!

- **Workflow & Standards:** Bitte lies vorab [`CONTRIBUTING.md`](./CONTRIBUTING.md) (Conventional Commits werden über Husky + Commitlint geprüft; Code-Beiträge durchlaufen `composer check-fast`, `composer fix` und `composer check-all` inkl. PHPStan Level 8 und Biome mit 0 Warnings).
- **Pflicht bei Pull Requests (CLA):** Jeder Beitrag unterliegt dem [`Contributor License Agreement (CLA.md)`](./CLA.md). Bitte füge in die Beschreibung deines Pull Requests zwingend den exakten Satz **`I accept the CLA`** ein - der Workflow [`.github/workflows/cla-check.yml`](./.github/workflows/cla-check.yml) prüft dies automatisch.
- **Sicherheitslücken melden:** Bitte eröffne für Sicherheitsprobleme **kein** öffentliches Issue. Nutze stattdessen den in [`SECURITY.md`](./SECURITY.md) beschriebenen Weg (bevorzugt GitHub Security Advisories oder das [Kontaktformular](https://felixmaywaldfotografie.myportfolio.com/lizenzen) - niemals echte Mitarbeiter- oder Produktivdaten mitsenden; Ziel für die Erstreaktion: 72 Stunden).
