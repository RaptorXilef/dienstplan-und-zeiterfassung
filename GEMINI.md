# Projektregeln: Dienstplan & Zeiterfassung

## Tech-Stack & Architektur

- Backend: Symfony 7.4 LTS mit PHP 8.3 Kompatibilitaet (`config.platform.php: 8.3.0` fuer Shared Webhosting oder VServer, lokale Entwicklung auf PHP 8.5/8.6). Jede PHP-Datei beginnt zwingend mit `declare(strict_types=1);`.
- Frontend: Vite 8 + `pentatrion/vite-bundle` + `vite-plugin-symfony` mit striktem TypeScript unter `assets/` (`erasableSyntaxOnly: true`, kein `any`, kein React/Vue/SCSS).
- Styling (Web): Natives CSS mit `@layer base, layout, components, modals;`, CSS-Nesting und `color-mix()`. Kein `!important`, keine absteigende Selektor-Spezifitaet und **0 hartcodierte Hex-Farben** in Komponenten-Stylesheets (ausschliesslich semantische Variante-A-Tokens aus `assets/styles/tokens.css`).
- Styling (PDF / Dompdf): `src/Reporting/Infrastructure/Pdf/pdf-document.css` nutzt reines CSS 2.1 **ohne** `var()`, `color-mix()` oder `@layer`.
- Architekturprinzipien: KISS-Prinzip, Vertical Slice Architecture (VSA) und gezieltes Domain-Driven Design (DDD).
- Vertical Slices unter `src/` nach Fachbereich gliedern (z. B. `src/StaffManagement/`, `src/ShiftPlanning/`, `src/TimeTracking/`, `src/Reporting/`, `src/WorkspaceStorage/`). Jeder Slice buendelt seine Use-Cases, DTOs, Controller und Validierung nah beieinander; Cross-Slice-Kommunikation laeuft strikt ueber `src/Contracts/` (durch `deptrac.yaml` erzwungen).
- DDD nur dort einsetzen, wo echte Geschaeftsregeln stecken (z. B. Vertragsstunden, Schichten, Pausen, Ruhezeiten, Abwesenheiten, Soll-/Ist-Abgleich). Kein Over-Engineering fuer einfache CRUD-Masken.
- Datenbank-Persistenz & modularer Datenexport: Geschaeftslogik bleibt strikt von der Persistenz entkoppelt (Ports/Interfaces). Der produktive Betrieb laeuft einheitlich im Datenbank-Modus (Doctrine ORM / MariaDB oder MySQL im Produktivbetrieb, SQLite lokal fuer Tests; Multi-Plattform-Migrationen muessen immer MariaDB/MySQL **und** SQLite unterstuetzen). Zusaetzlich bietet `WorkspaceStorage` einen modularen, strikt AES-256-passwortgeschuetzten ZIP-Datenexport (Gesamtpaket Einrichtung, Einzelmitarbeiter-DSGVO-Auskunft Art. 15/20 mit Einmal-Passwort-Zwang, Jahreszusammenfassungen inkl. SHA-256-`manifest.json`, ohne Zugangsdaten/Secrets).

## Sicherheit, Datenschutz & UX

- **Strikte CSP in allen Twig-Templates & dynamischem HTML:**
  - Niemals Inline-Event-Handler (`onclick=`, `oninput=`, `onchange=`, `onsubmit=`) verwenden.
  - Niemals Inline-`style="..."`-Attribute, Inline-`<style>`-Tags oder Inline-`<script>`-Tags in Twig-Templates verwenden.
  - Ausgabe in Twig immer ueber Standard-Auto-Escaping laufen lassen (kein `|raw`).
  - Dynamische DOM-Updates in TypeScript sicher ueber `createElement`/`textContent` statt `innerHTML` aufbauen.
- Keine blockierenden `alert()`, `confirm()` oder `prompt()` verwenden - stattdessen zugaengliche In-App-Dialoge (`<dialog class="app-dialog">`) oder Toast-Meldungen einsetzen.
- **Kiosk-Hard-Firewall:** Kiosk-PIN-Sitzungen sind strikt auf `/kiosk/{facilityId}/...` isoliert; auf `/kiosk/{facilityId}/punch` duerfen niemals externe `<a href>`-Links in die Hauptanwendung stehen.
- Datenschutz by Design: Keine echten personenbezogenen Mitarbeiterdaten in Tests, Fixtures, Logs oder im Repository speichern. Datenexporte sind immer AES-256-passwortgeschuetzt (Fail-Closed) und enthalten niemals Authentifizierungs-Secrets.
- Keine Secrets, Passwoerter oder Server-Zugangsdaten in `.env`, `.env.dev` oder `.env.test` ablegen. Produktionswerte liegen ausschliesslich in `.env.prod.local` auf dem Server oder in GitHub Secrets.
- Intuitive Nutzbarkeit fuer Kita, Hort und Schule: Klare Tastatur- und Mausbedienung, Touch-Ziele `>= 44px`, eindeutige Status- und Konflikthinweise, druck- und exportfreundliche Mitarbeiter-Zeiterfassung.

## Hosting & Deployment

- Zielumgebung ist Shared Webhosting oder VServer mit PHP 8.3+ und MariaDB/MySQL (kein Node.js auf dem Server, kein Docker auf dem Server).
- Vite-Assets (`public/build/`) und Production-Vendor (`composer install --no-dev --optimize-autoloader`) werden vollstaendig in GitHub Actions gebaut und manuell per `workflow_dispatch` via FTPS ausgerollt.
- Der Document Root zeigt auf `public/`. Bestehende `.env.prod.local` auf dem Server darf durch Deployments niemals ueberschrieben oder geloescht werden.

## Qualitaetssicherung nach jeder Aufgabe (limit-optimiert fuer Antigravity)

- Waehrend der Entwicklung gezielt einzelne betroffene Testdateien ueber `composer test-single <pfad>` (inkl. `MigrationsSchemaSyncTest` bei Schema-Aenderungen und `SecurityHardeningTest`) pruefen.
- Fuer bewusstes Auto-Formatting / Refactoring **vor** dem Abschluss-Check (niemals stillschweigend innerhalb von `check-all`):
  - `composer fix-all` (fuehrt `rector-fix`, `cs-fix` und `npm run fix:biome` aus; danach PHP-8.3-Kompatibilitaet pruefen!)
- Twig-Templates nutzen **2 Leerzeichen Einrueckung** (`.editorconfig`, `.twig-cs-fixer.dist.php`) und werden ueber `composer lint-twig` sowie `composer twig-cs-check` (automatisch Teil von `check-all.php`) geprueft; `composer twig-cs-fix` bleibt bewusst ausserhalb von `composer fix-all`.
- Zum Abschluss **einen einzelnen Sammelbefehl** ausfuehren, der **19/19 OK** liefern muss - **keine PHPStan-Baseline anlegen/erweitern** (`phpstan-baseline.neon` bleibt leer) und **keine Pruefungen aufweichen**:
  1. `composer check-all` (fuehrt `scripts/check-all.php` aus: Biome, CSS Token Guardrails via `scripts/check-css-tokens.php`, TypeScript via `npm run typecheck` inkl. `tests/Frontend/tsconfig.json`, TypeScript Unit Tests via `npm run test:unit` (`node --test`), Knip, Vite-Build, Composer validate, Composer Dependency Analyser via `composer check-deps`, `.htaccess`-Check, `lint:yaml`, `lint:twig --show-deprecations`, `lint:container`, `doctrine:schema:validate --skip-sync`, Twig CS Fixer, PHPStan auf `src/` und `tests/` inkl. Extensions, Deptrac, PHP-CS-Fixer `--dry-run`, Rector `--dry-run` und ParaTest `--processes=8` ohne Xdebug/Coverage; Voll-Log in `var/log/check-all.log`).
- Fuer schnelle Zwischenpruefungen ohne Vite-Build und ParaTest: `composer check-fast` (bzw. `composer check-backend`, `composer check-css-tokens`, `composer check-deps`, `composer check-htaccess`, `npm run chk:frontend`).
- Optional fuer lokale MariaDB-Paritaet (Migrationen, voller Schema-Sync & Smoke-Suite gegen dedizierte Datenbank `dienstplan_zeiterfassung_tests` via `.env.test.local` mit Fail-Closed-Guard): `composer test-mariadb`.
- Optional/CI Browser-E2E- & Barrierefreiheits-Suite (Playwright Chromium + `@axe-core/playwright`, WCAG 2.1 AA in Light & Dark Mode, CSP-/Console-Guard, `360px`-Mobile-Check, Kiosk-Hard-Firewall, Idle-Timeout-Sync) ausserhalb des schnellen `19/19 OK`-`composer check-all` gegen isolierte `var/e2e/e2e.sqlite`: `npm run test:e2e` (vorab einmalig `npm run build`).
- Wenn alle Pruefungen fehlerfrei sind, zum Abschluss einzeln ausfuehren:
  - `composer db-migrate` (falls eine neue Migration erstellt wurde)
  - `composer cache-clear`
- Vor einem Release oder nach `composer update` zusaetzlich pruefen: `composer check-all -- --audit`.
- Neue Domaenenlogik (insbesondere Zeit-, Pausen-, Ueberstunden- und Schichtregeln) sowie Export-/Sicherheitsregeln immer mit PHPUnit-Tests in `tests/` absichern.
- Am Ende jeder Aufgabe eine Git-Commit-Message im Format `feat/fix/refactor(scope): ...` mit `[EN]`- und `[DE]`-Erklaerung vorschlagen.
- Verwende in Code, Kommentaren, UI-Texten, Dokumentation und Commit-Messages ausschliesslich ASCII-Bindestriche (`-`) statt typografischer Gedankenstriche und ausschliesslich gerade Anfuehrungszeichen (`"` oder `'`) statt typografischer Anfuehrungszeichen.

## Console und Terminal

- **Serena MCP (LSP) fuer PHP & TypeScript:** Nutze fuer Klassen-, Interface-, Methoden-, Referenz- und Implementierungssuchen in `src/`, `tests/` und `assets/` bevorzugt die Serena-LSP-Funktionen (`s.lsp` via `serena_repl`: `get_symbols_overview`, `find_symbol`, `find_referencing_symbols`, `find_implementations`) statt ganze Dateien einzulesen.
- **Integrierte Tools bevorzugen:** Nutze fuer das Auflisten von Verzeichnissen, Lesen von Dateien und Durchsuchen von Code ausschliesslich deine integrierten Such- und Lese-Tools (`find_by_name`, `view_file`, `grep_search`) - niemals Terminal-Befehle wie `Get-ChildItem`, `Select-String`, `Get-Content`, `cmd /c`, `dir`, `findstr`, `cat`, `ls` oder `node -e`. *(Ausnahme: Nur wenn du gezielt auf Dateien oder Ordner zugreifen musst, die in der `.gitignore` stehen.)*
- **Keine Befehlsverkettung:** Fuehre im Terminal immer nur **einen einzelnen Befehl pro Aufruf** aus. Verkette Befehle niemals mit `;`, `&&`, `||` oder Pipes (`|`), damit die Sicherheits-Allowlist zuverlaessig greift.
- **Erlaubte & gesperrte Terminal-Befehle:** Die aktiven Allow-/Deny-Regeln fuer Antigravity sind in `docs/antigravity-terminal-rules.md` dokumentiert. Nutze bevorzugt die dort freigegebenen Projekt-Skripte (`composer ...`, `npm run ...`) und halte diese Doku bei neuen Skripten aktuell.

## 3-Teile-Workflow, Briefings & Dokumentation

- Lies niemals Dateien aus `.notizen/` oder `_Notizen`.
- **3-Teile-Workflow fuer Meilensteine:**
  1. **Teil 1 (Read-Only-Briefing):** Recherche-Modell schreibt eine kompakte Briefing-Datei nach `.cache/antigravity/<phase>-briefing.md`.
  2. **Teil 2 (Implementierung):** Liest nur `GEMINI.md` und die explizit genannte Briefing-Datei (ignoriert aeltere Dateien in `.cache/antigravity/`) und erledigt ausschliesslich Code, Migration, Tests, `composer check-all` (19/19 OK), `composer db-migrate` und `composer cache-clear`.
  3. **Teil 3 (Doku-Sync):** Aktualisiert alle betroffenen Handbuecher in `docs/` (`benutzerhandbuch/`, `entwickler/`, `url-uebersicht.md`) und haengt die abgeschlossene Phase in `docs/todo/phasen/` an (anhand von `git status` / `git diff`).
- **Regeln fuer `docs/todo/`:**
  - `docs/todo/archiv/` enthaelt abgeschlossene historische Phasen und darf niemals veraendert oder geloescht werden.
  - Laufende Phasen werden ausschliesslich in der aktuellen Phasen-Datei unter `docs/todo/phasen/` (z. B. `phase-18.md`) ergaenzt; bestehende Inhalte duerfen niemals ohne ausdrueckliche Erlaubnis veraendert oder geloescht werden.
- Halte bei Aenderungen die lebende Dokumentation in `docs/benutzerhandbuch/`, `docs/entwickler/` und `docs/url-uebersicht.md` detailliert auf dem Laufenden - Kuerzungen sind unerwuenscht.
- `.cache/` und `.serena/` bleiben strikt in `.gitignore` und werden niemals committet oder deployed.
