# Projektregeln: Dienstplan & Zeiterfassung

## Tech-Stack & Architektur

- Backend: Symfony 7.4 LTS mit PHP 8.3 Kompatibilitaet (`config.platform.php: 8.3.0` fuer IONOS Webhosting, lokale Entwicklung auf PHP 8.6). Jede PHP-Datei beginnt zwingend mit `declare(strict_types=1);`.
- Frontend: Vite 8 + `pentatrion/vite-bundle` + `vite-plugin-symfony` mit striktem TypeScript unter `assets/` (`erasableSyntaxOnly: true`, kein `any`, kein React/Vue/SCSS).
- Styling: Natives CSS mit `@layer base, layout, components, modals;`, CSS-Nesting und `color-mix()`. Kein `!important` und keine absteigende Selektor-Spezifitaet.
- Architekturprinzipien: KISS-Prinzip, Vertical Slice Architecture (VSA) und gezieltes Domain-Driven Design (DDD).
- Vertical Slices unter `src/` nach Fachbereich gliedern (z. B. `src/StaffManagement/`, `src/ShiftPlanning/`, `src/TimeTracking/`, `src/Reporting/`, `src/WorkspaceStorage/`). Jeder Slice buendelt seine Use-Cases, DTOs, Controller und Validierung nah beieinander.
- DDD nur dort einsetzen, wo echte Geschaeftsregeln stecken (z. B. Vertragsstunden, Schichten, Pausen, Ruhezeiten, Abwesenheiten, Soll-/Ist-Abgleich). Kein Over-Engineering fuer einfache CRUD-Masken.
- Datenbank-Persistenz & modularer Datenexport: Geschaeftslogik bleibt strikt von der Persistenz entkoppelt (Ports/Interfaces). Der produktive Betrieb laeuft einheitlich im Datenbank-Modus (Doctrine ORM / MariaDB oder MySQL auf IONOS, SQLite/PostgreSQL lokal fuer Entwicklung und Tests). Zusaetzlich bietet `WorkspaceStorage` einen modularen, strikt AES-256-passwortgeschuetzten ZIP-Datenexport (Gesamtpaket Einrichtung, Einzelmitarbeiter-DSGVO-Auskunft Art. 15/20 mit Einmal-Passwort-Zwang, Jahreszusammenfassungen inkl. SHA-256-`manifest.json`, ohne Zugangsdaten/Secrets).

## Sicherheit, Datenschutz & UX

- Strikte CSP: Niemals Inline-Event-Handler (`onclick=`, `oninput=`) in Twig-Templates oder dynamischem HTML verwenden.
- Ausgabe in Twig immer ueber Standard-Auto-Escaping laufen lassen (`|raw` vermeiden).
- Keine blockierenden `alert()`, `confirm()` oder `prompt()` verwenden - stattdessen zugangliche In-App-Dialoge (`<dialog>`) oder Toast-Meldungen einsetzen.
- Datenschutz by Design: Keine echten personenbezogenen Mitarbeiterdaten in Tests, Fixtures, Logs oder im Repository speichern. Datenexporte sind immer AES-256-passwortgeschuetzt (Fail-Closed) und enthalten niemals Authentifizierungs-Secrets.
- Keine Secrets, Passwoerter oder Server-Zugangsdaten in `.env`, `.env.dev` oder `.env.test` ablegen. Produktionswerte liegen ausschliesslich in `.env.prod.local` auf dem Server oder in GitHub Secrets.
- Intuitive Nutzbarkeit fuer Kita, Hort und Schule: Klare Tastatur- und Mausbedienung, eindeutige Status- und Konflikthinweise, druck- und exportfreundliche Mitarbeiter-Zeiterfassung.

## Hosting & Deployment (IONOS Webhosting)

- Zielumgebung ist Shared Webhosting bei IONOS mit PHP 8.3 (kein Node.js auf dem Server, kein Docker auf dem Server).
- Vite-Assets (`public/build/`) und Production-Vendor (`composer install --no-dev --optimize-autoloader`) werden vollstaendig in GitHub Actions gebaut und per FTPS/SFTP ausgerollt.
- Der Document Root zeigt auf `public/`. Bestehende `.env.prod.local` auf dem Server darf durch Deployments niemals ueberschrieben oder geloescht werden.

## Qualitaetssicherung nach jeder Aufgabe (limit-optimiert fuer Antigravity)

- Nach Codeaenderungen standardmaessig **nur einen einzelnen Sammelbefehl** ausfuehren, damit alle Fehler ohne Frueh-Abbruch gebuendelt in einer Antwort landen:
  1. `composer check-all` (fuehrt `scripts/check-all.php` aus: Biome, TypeScript `--pretty false`, Knip, optional Stylelint/Vitest, Vite-Build, Composer validate, optional Parallel-Lint, `.htaccess`-Check, `lint:yaml`, `lint:twig --show-deprecations`, optional `lint:xliff`, `lint:container`, `doctrine:schema:validate --skip-sync`, PHPStan auf `src/` und `tests/` inkl. Extensions, Deptrac, PHP-CS-Fixer `--dry-run`, Rector `--dry-run` und ParaTest `--processes=8` ohne Xdebug/Coverage; Voll-Log in `var/log/check-all.log`).
- Fuer schnelle Zwischenpruefungen ohne Vite-Build und ParaTest:
  - `composer check-fast`
- Fuer gezielte Teil-Laeufe bei Bedarf:
  - `composer check-backend`, `composer check-htaccess` bzw. `npm run chk:frontend`
  - `composer test-single` (einzelne PHPUnit-Datei), `composer test-debug` (Xdebug), `composer test-coverage` (nur wenn Coverage-Daten gezielt benoetigt werden)
- Fuer bewusstes Auto-Formatting / Refactoring **vor** einem Check (niemals stillschweigend innerhalb von `check-all`):
  - `composer fix-all` (fuehrt `rector-fix`, `cs-fix` und `npm run fix:biome` aus; danach PHP-8.3-Kompatibilitaet pruefen!)
- Wenn alle Pruefungen fehlerfrei sind, zum Abschluss des Updates einzeln ausfuehren:
  - `composer db-migrate`
  - `composer cache-clear`
- Vor einem Release oder nach `composer update` zusaetzlich pruefen:
  - `composer check-all -- --audit` (inkl. `composer audit` & `npm audit`)
- Neue Domaenenlogik (insbesondere Zeit-, Pausen-, Ueberstunden- und Schichtregeln) sowie Export-/Import-Roundtrips immer mit PHPUnit-Tests in `tests/` absichern.
- Am Ende jeder Aufgabe eine Git-Commit-Message im Format `feat/fix/refactor(scope): ...` mit `[EN]`- und `[DE]`-Erklaerung vorschlagen.
- Verwende in Code, Kommentaren, UI-Texten und Commit-Messages ausschliesslich ASCII-Bindestriche (`-`) statt typografischer Gedankenstriche.
- Verwende in Code, Kommentaren, UI-Texten und Commit-Messages ausschliesslich gerade Anfuehrungszeichen (`"` oder `'`) statt typografischer Anfuehrungszeichen.

## Console und Terminal

- **Integrierte Tools bevorzugen:** Nutze fuer das Auflisten von Verzeichnissen, Lesen von Dateien und Durchsuchen von Code ausschliesslich deine integrierten Such- und Lese-Tools (`find_by_name`, `view_file`, `grep_search`) - niemals Terminal-Befehle wie `Get-ChildItem`, `Select-String`, `Get-Content`, `cmd /c`, `dir`, `findstr`, `cat`, `ls` oder `node -e`. *(Ausnahme: Nur wenn du gezielt auf Dateien oder Ordner zugreifen musst, die in der `.gitignore` stehen.)*
- **Keine Befehlsverkettung:** Fuehre im Terminal immer nur **einen einzelnen Befehl pro Aufruf** aus. Verkette Befehle niemals mit `;`, `&&`, `||` oder Pipes (`|`), damit die Sicherheits-Allowlist zuverlaessig greift.
- **Erlaubte & gesperrte Terminal-Befehle:** Die aktiven Allow-/Deny-Regeln fuer Antigravity sind in `docs/antigravity-terminal-rules.md` dokumentiert. Nutze bevorzugt die dort freigegebenen Projekt-Skripte (`composer ...`, `npm run ...`) und halte diese Doku bei neuen Skripten aktuell.

## Hinweis

- Lies niemals Dateien aus `.notizen/` oder `_Notizen`.
- Dateien in `docs/todo/` sind das historische Projektarchiv:
  - Neue Punkte oder Dateien duerfen bei Bedarf ergaenzt werden.
  - Bestehende Inhalte duerfen niemals ohne ausdrueckliche Erlaubnis veraendert oder geloescht werden. Falls etwas durch ein Update nicht mehr stimmt, frage mich explizit um Erlaubnis und nenne genau, was du aendern moechtest. Aktualitaet ist hier sehr wichtig.
- Halte bei Aenderungen die Dokumentation in `docs/` auf dem Laufenden. Kuerzungen sind unerwuenscht, eine detaillierte Dokumentation wird bevorzugt.
- Arbeitsbriefings in `.cache/antigravity/`: Vor groesseren Aufgaben erstellt ein leichtes Recherche-Modell ggf. eine Meilenstein-Briefing-Datei (z. B. `.cache/antigravity/14H-dompdf-briefing.md`). Lies bei Umsetzung nur die explizit genannte Briefing-Datei und ignoriere aeltere Dateien im Ordner; `.cache/` bleibt strikt in `.gitignore` und wird niemals committet oder deployed.
