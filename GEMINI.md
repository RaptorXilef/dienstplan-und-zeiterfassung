# Projektregeln: Dienstplan & Zeiterfassung

## Stack, Architektur & Hosting

- **Backend:** Symfony 7.4 LTS, PHP 8.3 kompatibel (`config.platform.php: 8.3.0`, lokal PHP 8.5/8.6). Jede PHP-Datei beginnt mit `declare(strict_types=1);`.
- **Frontend:** Vite 8 (`pentatrion/vite-bundle`, `vite-plugin-symfony`), striktes TypeScript unter `assets/` (`erasableSyntaxOnly: true`, kein `any`, kein React/Vue/SCSS).
- **Web-CSS:** Natives CSS (`@layer base, layout, components, modals;`, Nesting, `color-mix()`). Kein `!important`, keine absteigende Spezifitaet, **0 hartcodierte Hex-Farben** ausserhalb `assets/styles/tokens.css` (nur Variante-A-Tokens).
- **PDF-CSS:** `src/Reporting/Infrastructure/Pdf/pdf-document.css` nutzt reines CSS 2.1 (kein `var()`, `color-mix()`, `@layer`).
- **Architektur:** KISS, Vertical Slice Architecture unter `src/`, Cross-Slice strikt ueber `src/Contracts/` (`deptrac.yaml`). DDD nur fuer echte Geschaeftsregeln.
- **Persistenz & Export:** Fachlogik ueber Ports/Interfaces entkoppelt. Produktiv MariaDB/MySQL, Tests SQLite - **jede Migration muss MariaDB/MySQL und SQLite unterstuetzen**. Datenexporte (`WorkspaceStorage`) sind strikt AES-256-passwortgeschuetzt (Fail-Closed, ohne Secrets).
- **Hosting:** Shared Webhosting/VServer (PHP 8.3+, MariaDB/MySQL; kein Node.js/Docker auf dem Server), Document Root `public/`. CI baut `public/build/` + `--no-dev` Vendor (FTPS via `workflow_dispatch`). Bestehende `.env.prod.local` auf dem Server niemals ueberschreiben.

## Sicherheit, Datenschutz & UX

- **Strikte CSP (Twig & TS):** Keine Inline-Handler (`on*=`), kein Inline-`style=`, keine `<style>`/`<script>`-Tags, kein `|raw`, kein `innerHTML` (stattdessen `createElement`/`textContent`).
- **Dialoge:** Kein `alert()`/`confirm()`/`prompt()` - immer `<dialog class="app-dialog">` oder Toasts.
- **Kiosk-Hard-Firewall:** Kiosk-Sitzungen strikt auf `/kiosk/{facilityId}/...` isoliert; auf `/kiosk/{facilityId}/punch` **0 externe `<a href>`-Links** in die Hauptanwendung.
- **Datenschutz & Secrets:** Keine echten PII in Tests/Fixtures/Logs/Repo. Keine Secrets in `.env`, `.env.dev` oder `.env.test` (nur `.env.prod.local` oder GitHub Secrets).
- **UX:** Tastatur- & Mausbedienung, Touch-Ziele `>= 44px`, klare Konflikthinweise, druck-/exportfreundliche Zeiterfassung.

## Qualitaetssicherung

- **Waehrend der Entwicklung:** Gezielt `composer test-single <pfad>` (bei Schema-Aenderungen inkl. `MigrationsSchemaSyncTest`, bei Sicherheit `SecurityHardeningTest`), dann `composer check-fast` vor dem Gesamt-Gate.
- **Auto-Format vor Abschluss:** Fuer geaenderte Dateien `composer fix` bevorzugen (Rector -> PHP-CS-Fixer -> Twig CS Fixer -> Biome, `XDEBUG_MODE=off`; Optionen `--no-rector`, `--all`, `--with-twig`, `--help`) statt blind `composer fix-all` (`composer fix -- --all`; danach PHP-8.3-Kompatibilitaet pruefen). Twig nutzt 2 Leerzeichen Einrueckung (`composer twig-cs-check`; `composer twig-cs-fix` separat).
- **Pflicht-Gate:** `composer check-all` (**19/19 OK**, Log in `var/log/check-all.log`). **Keine PHPStan-Baseline anlegen/erweitern** (`phpstan-baseline.neon` bleibt leer/unveraendert) und **keine Pruefungen aufweichen**.
- **Gezielte Zusatz-Gates:** `composer verify-phase` (automatischer Phasen-Runner: `check-all`, `test-coverage-domain`, `npm run test:e2e` sowie bedingt `test-mariadb` bei `migrations/` oder `Infrastructure/Persistence/` und `test-mutation-diff` bei `infection.json5`-Scope; Optionen `--with-mariadb`, `--with-mutation`, `--skip-e2e`; kompakte Fehlerausgabe in `var/log/verify-phase-failures.log`), `composer test-mariadb` (bei Migrationen/Queries/Locks), `npm run test:e2e` (bei UI/Auth/Kiosk), `composer test-mutation-diff` (bzw. `test-mutation` vor Releases bei Dateien in `infection.json5`), `composer test-coverage-domain` (`>= 90%`), vor Releases `composer check-all -- --audit`.
- **Abschluss:** Bei neuen Migrationen `composer db-migrate`, danach `composer cache-clear`. Neue Domaenen-/Sicherheits-/Exportlogik immer mit PHPUnit absichern.
- **Typografie & Commit:** In Code, Kommentaren, UI, Doku und Commits nur ASCII-Bindestriche (`-`) und gerade Anfuehrungszeichen (`"`/`'`). Am Ende Conventional Commit (`feat/fix/refactor(scope): ...`) mit `[EN]` und `[DE]` vorschlagen.

## Terminal, Tools & Kontext-Effizienz

- **Serena Multi-Projekt:** Pruefe vor der ersten `s.lsp`-Nutzung, ob dieses Repo aktiv ist - falls nicht, rufe zuerst `activate_project` fuer `C:/xampp/htdocs/dienstplan-und-zeiterfassung` auf.
- **Serena MCP (LSP):** Fuer Symbol-, Referenz- und Implementierungssuchen in `src/`, `tests/`, `assets/` bevorzugt `s.lsp` nutzen (via `serena_repl`: `get_symbols_overview`, `find_symbol`, `find_referencing_symbols`, `find_implementations`).
- **Sparsames Lesen:** Dateien `> 400 Zeilen` bei bekannten Zeilenbereichen (z. B. aus Briefings) nicht komplett einlesen, sondern gezielt `+/-40` Zeilen um die Zielstellen.
- **Integrierte Datei-Tools:** Immer `find_by_name`, `view_file`, `grep_search` statt Shell-Befehlen (`dir`, `ls`, `cat`, `Get-Content`, `Select-String`, `node -e`) - Ausnahme: Dateien in `.gitignore`.
- **Ein Befehl pro Aufruf:** Terminal-Befehle niemals mit `;`, `&&`, `||` oder `|` verketten. Allow-/Deny-Regeln stehen in `docs/antigravity-terminal-rules.md` (bei neuen Skripten mitpflegen). Laufende Hintergrund-Tasks nicht wiederholt pollen.

## 3-Teile-Workflow & Dokumentation

- Niemals Dateien aus `.notizen/` oder `_Notizen` lesen. `.cache/` und `.serena/` bleiben in `.gitignore`.
- **3-Teile-Workflow:** (1) Read-Only-Briefing nach `.cache/antigravity/<phase>-briefing.md`; (2) Implementierung liest nur `GEMINI.md` + das aktuelle Briefing und aendert nur Code/Migration/Tests (keine `docs/`-Edits); (3) Doku-Sync aktualisiert `docs/` anhand `git status`/`git diff`.
- **`docs/todo/`:** `docs/todo/archiv/` ist unveraenderlich. Aktive Phasen nur append-only in `docs/todo/phasen/<phase>.md` ergaenzen.
- **Lebende Doku:** `docs/benutzerhandbuch/`, `docs/entwickler/` und `docs/url-uebersicht.md` detailliert aktuell halten - keine Kuerzungen.
