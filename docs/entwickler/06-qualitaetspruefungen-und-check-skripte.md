# 06 - Qualitaetspruefungen & Check-Skripte

Dieses Kapitel dokumentiert die dreistufige lokale Qualitaetssicherung des Projekts (`composer check-fast`, `composer check-all` und `composer check-release`), alle enthaltenen Pruefschritte, saemtliche CLI-Flags, Log-Dateien sowie klare Empfehlungen, wann welche Pruefstufe eingesetzt wird. Fuer den Gesamtkontext zu Setup, Testarchitektur und CI-Workflows siehe [05 - Entwicklung, Tests, Migrationen & Deployment](05-entwicklung-tests-migrationen-und-deployment.md).

---

## 1. Kompakter Vergleich der drei Pruefstufen

| Pruefstufe / Befehl      | Skript                      | Umfang (Standard)                                                                                          | Zweck & typische Einsatzsituation                                                                       | Wichtige Flags                                                                | Log-Datei                   |
| :----------------------- | :-------------------------- | :--------------------------------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------ | :---------------------------------------------------------------------------- | :-------------------------- |
| `composer check-fast`    | `scripts/check-all.php`     | **17 schnelle Schritte** (5 Frontend + 12 Backend, ohne Vite-Build und ohne ParaTest)                      | Schnelle Zwischenpruefung waehrend der Entwicklung (Linting, Typen, PHPStan, Deptrac, Rector, CS-Fixer) | `--only=frontend`, `--only=backend`, `--audit`, `--help`                      | `var/log/check-all.log`     |
| `composer check-all`     | `scripts/check-all.php`     | **19 Schritte (19/19 OK)**: 6 Frontend (inkl. Vite-Build) + 13 Backend (inkl. ParaTest mit 8 Prozessen)    | Verpflichtendes taegliches Qualitaetsgate vor jedem Commit sowie Grundlage der CI-Quality-Checks        | `--only=frontend`, `--only=backend`, `--fast`, `--audit`, `--ci`, `--help`    | `var/log/check-all.log`     |
| `composer check-release` | `scripts/check-release.php` | **8 sequenzielle Stufen**: Cache-Resets, `check-all`, MariaDB-Paritaet, Playwright E2E, Coverage, Mutation | Vollstaendiger End-to-End-Abnahmelauf vor Push, Merge oder Release ohne Parallel-Kollisionen            | `--audit`, `--skip-mariadb`, `--skip-mutation`, `--stop-on-failure`, `--help` | `var/log/check-release.log` |

> **Hinweis zu Composer-Flags:** Composer reicht Optionen hinter `--` direkt an das zugrundeliegende PHP-Skript weiter (z. B. `composer check-all -- --audit` oder `composer check-release -- --skip-mutation`). Alternativ koennen die Skripte immer auch direkt ueber `php scripts/check-all.php ...` bzw. `php scripts/check-release.php ...` gestartet werden.

---

## 2. `composer check-fast` (Schnelle statische Zwischenpruefung)

`composer check-fast` ist eine vorkonfigurierte Kurzform fuer `php scripts/check-all.php --fast`. Es prueft alle statischen Frontend- und Backend-Regeln sowie die schnellen Node-TypeScript-Unit-Tests, laesst jedoch den produktiven Vite-Build und die vollstaendige PHPUnit-/ParaTest-Suite bewusst aus.

### Enthaltene Schritte (17 Schritte)

- **Frontend (5 Schritte):**
  1. `Biome (JS/TS/CSS/JSON)` - `npx biome check --error-on-warnings --colors=off .` (0 Warnungen Toleranz)
  2. `CSS Token Guardrails` - `php scripts/check-css-tokens.php` (0 `!important`, 0 hartcodierte Hex-Farben in Komponenten-CSS, nur definierte Variante-A-Tokens)
  3. `TypeScript (tsc --noEmit)` - `npm run typecheck` (`assets/`, `tests/Frontend/tsconfig.json`, `tests/E2E/tsconfig.json`)
  4. `TypeScript Unit Tests (node --test)` - `npm run test:unit`
  5. `Knip (Unused Code/Deps)` - `npm run chk:unused`
- **Backend (12 Schritte):**
  6. `Composer validate` - `composer validate --strict --no-interaction`
  7. `Composer Dependency Analyser` - `php vendor/bin/composer-dependency-analyser --config=composer-dependency-analyser.php`
  8. `Apache .htaccess (Statisch)` - `php scripts/check-htaccess.php`
  9. `Symfony lint:yaml` - `php bin/console lint:yaml config deptrac.yaml ... --parse-tags --no-ansi --no-interaction`
  10. `Symfony lint:twig` - `php bin/console lint:twig templates --show-deprecations --no-ansi --no-interaction`
  11. `Symfony lint:container` - `php bin/console lint:container --no-ansi --no-interaction`
  12. `Doctrine schema:validate (--skip-sync)` - `php bin/console doctrine:schema:validate --skip-sync --no-ansi --no-interaction`
  13. `Twig CS Fixer` - `php vendor/bin/twig-cs-fixer lint templates --no-ansi`
  14. `PHPStan` - `php vendor/bin/phpstan analyse --no-progress --no-interaction --error-format=raw --memory-limit=1G` (Level 8, 0 Baseline, inkl. `phpstan-deprecation-rules`, Doctrine/Symfony/PHPUnit/Disallowed-Calls und `shipmonk/dead-code-detector`)
  15. `Deptrac (VSA/DDD-Grenzen)` - `php vendor/bin/deptrac analyse --config-file=deptrac.yaml --no-progress --no-ansi --no-interaction`
  16. `PHP-CS-Fixer (--dry-run)` - `php vendor/bin/php-cs-fixer fix --dry-run --diff --show-progress=none --no-ansi --no-interaction`
  17. `Rector (--dry-run)` - `php vendor/bin/rector process --dry-run --no-progress-bar --no-ansi` (PHP-8.3-Zielversion)

---

## 3. `composer check-all` (Taegliches 19-Schritte-Qualitaetsgate)

`composer check-all` startet `php scripts/check-all.php` und bildet das zentrale Qualitaetsgate fuer Entwicklung und CI. Es fuehrt alle Schritte ohne Frueh-Abbruch aus, damit in einem Durchlauf saemtliche Frontend-, Architektur-, Typ-, Stil- und Testfehler sichtbar werden.

### Enthaltene Schritte (19 Schritte / 19/19 OK)

Zusaetzlich zu allen 17 Schritten aus `composer check-fast` fuehrt `composer check-all` zwei weitere produktions- und laufzeitrelevante Pruefschritte aus:

- **Frontend (Schritt 6 von 19):**
  - `Vite Build (Prod-Bundle & Manifest)` - `npm run build` (erzeugt `public/build/.vite/manifest.json` und `entrypoints.json` gezielt **vor** ParaTest, damit alle Symfony-Funktionaltests gegen aktuelle Assets laufen).
- **Backend (Schritt 19 von 19):**
  - `ParaTest (PHPUnit, 8 Prozesse)` - `php bin/paratest --processes=8 --no-coverage --colors=never --no-progress` (mit `--ci` auf `4` Prozesse begrenzt; jeder Worker laeuft per `TEST_TOKEN` in eigenem Cache-Verzeichnis und eigener SQLite-Datenbank).

### Optionale Zusatzschritte in `scripts/check-all.php`

- Mit `--audit`: ergaenzt zusaetzlich `npm audit --audit-level=moderate` (am Ende der Frontend-Phase) und `composer audit --no-interaction` (am Ende der Backend-Phase), also **21 Schritte**.
- Bedingte Schritte: Falls spaeter installiert oder angelegt, erkennt `scripts/check-all.php` automatisch `Stylelint`, `Vitest`, `parallel-lint` sowie `translations/` (`lint:xliff`). Im aktuellen Projektstand sind diese nicht vorhanden, weshalb der Standardlauf exakt **19 Schritte** umfasst.
- Teil-Aliases in `composer.json` / `package.json`:
  - `composer check-backend` -> `php scripts/check-all.php --only=backend`
  - `npm run chk:frontend` -> `php scripts/check-all.php --only=frontend`

### Sicherheits- & Ausfuehrungsverhalten

- Fuehrt niemals automatische Code-Modifikationen aus (Rector, PHP-CS-Fixer, Biome und Twig CS Fixer laufen strikt im Pruefmodus; bewusstes Auto-Formatting erfolgt vorab separat ueber `composer fix-all` bzw. `composer twig-cs-fix`).
- Schreibt die vollstaendige ungekuerzte Ausgabe nach `var/log/check-all.log` und zeigt bei Fehlern maximal 200 Zeilen pro fehlgeschlagenem Schritt in der Konsole an.
- Exit-Code `0` genau dann, wenn alle ausgefuehrten Schritte bestanden sind (sonst `1`).

---

## 4. `composer check-release` (Sequenzieller 8-Stufen-Abnahmelauf)

`composer check-release` startet `php scripts/check-release.php` und verbindet alle Einzel-Suites des Projekts zu einem vollstaendigen, streng sequenziellen Abnahmelauf vor Push oder Release.

### Enthaltene Stufen (8 Stufen, streng nacheinander)

| Stufe | Bezeichnung                                       | Ausgefuehrter Befehl                                                              | Steuerbar ueber Flag |
| :---- | :------------------------------------------------ | :-------------------------------------------------------------------------------- | :------------------- |
| 1     | **Test-Cache leeren (vor check-all)**             | `php bin/console cache:clear --env=test --no-debug --no-ansi --no-interaction`    | immer aktiv          |
| 2     | **Qualitaetsgate (`scripts/check-all.php`)**      | `php scripts/check-all.php` (mit `--audit`, falls uebergeben)                     | `--audit`            |
| 3     | **MariaDB-Paritaet (`scripts/test-mariadb.php`)** | `php scripts/test-mariadb.php` (Migrationen, Full Schema Validate, 5-Test-Smoke)  | `--skip-mariadb`     |
| 4     | **Test-Cache leeren (vor Playwright E2E)**        | `php bin/console cache:clear --env=test --no-debug --no-ansi --no-interaction`    | immer aktiv          |
| 5     | **Playwright Browser-E2E & WCAG 2.1 AA**          | `npm run test:e2e` (Chromium + `@axe-core/playwright` gegen `var/e2e/e2e.sqlite`) | immer aktiv          |
| 6     | **Domain-Layer Coverage >= 90 %**                 | `php scripts/check-domain-coverage.php --min=90` (PCOV auf `src/*/Domain/`)       | immer aktiv          |
| 7     | **Mutation-Testing (`composer test-mutation`)**   | `composer test-mutation` (`infection/infection`, 25 Kerne, MSI >= 80 / Cov >= 85) | `--skip-mutation`    |
| 8     | **Dev-Cache leeren (Abschluss)**                  | `php bin/console cache:clear --no-ansi --no-interaction`                          | immer aktiv          |

### Umgebung, Ausgabe & Protokollierung

- Setzt `set_time_limit(0)`, `ob_implicit_flush(true)` sowie die Umgebungsvariablen `COMPOSER_PROCESS_TIMEOUT=0`, `COMPOSER_NO_INTERACTION=1`, `NO_COLOR=1`, `FORCE_COLOR=0` und `XDEBUG_MODE=off` (sodass PCOV in Stufe 6 und Stufe 7 ohne Xdebug-Konflikt laeuft).
- Leitet `stdout` und `stderr` jeder Stufe ueber temporaere Dateien um (verhindert Pipe-Deadlocks unter Windows bei langen Ausgaben) und gibt waehrend der Laufzeit pro Stufe eine Live-Zeile `[1/N] [OK] / [FAIL:x]  12.3s  <Stufe>` aus.
- Standardmaessig laufen alle ausgewaehlten Stufen durch (mit konsolidierter Zusammenfassung am Ende); mit `--stop-on-failure` wird sofort nach dem ersten Fehler abgebrochen.
- Schreibt die komplette ungekuerzte Ausgabe aller Stufen nach `var/log/check-release.log` und zeigt bei Fehlern maximal 200 Zeilen pro fehlgeschlagener Stufe im Terminal an.
- Voraussetzungen fuer den Komplettlauf ohne Skip-Flags:
  - Lokaler MariaDB-Dienst laeuft und `.env.test.local` enthaelt `MARIADB_TEST_DATABASE_URL` mit `_tests`-Datenbank (andernfalls `--skip-mariadb` nutzen).
  - Playwright Chromium ist lokal installiert (siehe [Playwright & Chromium Setup](playwright-chromium-setup.md)).
  - PCOV-Extension ist fuer CLI-PHP verfuegbar (fuer Stufe 6 und Stufe 7).

---

## 5. Alle CLI-Flags & konkrete Aufrufbeispiele

### Flag-Referenz

| Flag                | Unterstuetzt von                     | Wirkung                                                                                         |
| :------------------ | :----------------------------------- | :---------------------------------------------------------------------------------------------- |
| `--help`            | `check-all.php`, `check-release.php` | Gibt die Verwendung samt Optionen aus und beendet mit Exit-Code `0`.                            |
| `--fast`            | `check-all.php`                      | Ueberspringt Vite-Build und ParaTest (entspricht `composer check-fast`).                        |
| `--only=frontend`   | `check-all.php`                      | Fuehrt ausschliesslich die Frontend-Schritte aus (entspricht `npm run chk:frontend`).           |
| `--only=backend`    | `check-all.php`                      | Fuehrt ausschliesslich die Backend-Schritte aus (entspricht `composer check-backend`).          |
| `--ci`              | `check-all.php`                      | Begrenzt ParaTest von `8` auf `4` parallele Prozesse fuer CI-Runner.                            |
| `--audit`           | `check-all.php`, `check-release.php` | Aktiviert zusaetzlich `npm audit --audit-level=moderate` und `composer audit --no-interaction`. |
| `--skip-mariadb`    | `check-release.php`                  | Ueberspringt Stufe 3 (`scripts/test-mariadb.php`), z. B. wenn MariaDB lokal gestoppt ist.       |
| `--skip-mutation`   | `check-release.php`                  | Ueberspringt Stufe 7 (`composer test-mutation`) fuer deutlich schnellere Pre-Push-Laeufe.       |
| `--stop-on-failure` | `check-release.php`                  | Bricht den Release-Lauf direkt nach der ersten fehlgeschlagenen Stufe ab.                       |

### Aufrufbeispiele

```bash
# 1. Schnelle Zwischenpruefung beim Entwickeln (17 Schritte)
composer check-fast

# Nur Frontend oder nur Backend pruefen
npm run chk:frontend
composer check-backend
php scripts/check-all.php --only=backend --fast

# 2. Vollstaendiges taegliches Qualitaetsgate (19/19 OK)
composer check-all

# Qualitaetsgate inkl. npm audit und composer audit (21 Schritte)
composer check-all -- --audit
php scripts/check-all.php --audit

# 3. Schneller Pre-Push-Abnahmelauf ohne Mutation-Testing (Stufen 1-6 + 8)
composer check-release -- --skip-mutation
php scripts/check-release.php --skip-mutation

# Abnahmelauf ohne lokale MariaDB, mit sofortigem Abbruch bei Fehler
composer check-release -- --skip-mariadb --skip-mutation --stop-on-failure

# Vollstaendiger Release-Abnahmelauf inkl. Security-Audits und Mutation-Testing (alle 8 Stufen)
composer check-release -- --audit
php scripts/check-release.php --audit

# Hilfe der Skripte anzeigen
php scripts/check-all.php --help
php scripts/check-release.php --help
composer check-release -- --help
```

---

## 6. Wann nutze ich was?

1. **Waehrend der Entwicklung (Iterationen):**
   - Gezielte Einzeltests ueber `composer test-single <pfad>` oder `npm run test:unit`.
   - Kurze statische Gesamtpruefung zwischendurch ueber `composer check-fast` (oder `npm run chk:frontend` / `composer check-backend`).
2. **Vor jedem Commit:**
   - Optional vorab Formatierung/Refactoring mit `composer fix-all` (Diffs auf PHP-8.3-Kompatibilitaet pruefen) und bei Twig-Aenderungen `composer twig-cs-fix`.
   - Verpflichtend **`composer check-all`** (muss **19/19 OK** erreichen).
   - Bei neuen Migrationen zusaetzlich `composer db-migrate` und zum Abschluss `composer cache-clear`.
3. **Vor Push / Pull Request (groessere Features oder Refactorings):**
   - **`composer check-release -- --skip-mutation`** prueft zusaetzlich MariaDB-Paritaet, echte Browser-E2E-/WCAG-Tests und die `>= 90 %` Domain-Coverage in einem Rutsch.
4. **Vor Release, nach `composer update` / `npm update` oder vor FTPS-Deployment:**
   - **`composer check-release -- --audit`** fuehrt alle 8 Stufen vollstaendig inklusive `npm audit`, `composer audit` und `infection` Mutation-Testing aus.

---

## 7. Log-Dateien & Hinweis zur parallelen Ausfuehrung

### Log- und Report-Dateien (alle unter `var/` bzw. gitignoriert)

- `var/log/check-all.log` - Vollstaendiges ungekuerztes Protokoll des letzten `check-all`- bzw. `check-fast`-Laufs (wird bei Stufe 2 von `check-release` ebenfalls aktualisiert).
- `var/log/check-release.log` - Vollstaendiges ungekuerztes Gesamtprotokoll aller ausgefuehrten Stufen von `composer check-release` inkl. Einzellaufzeiten.
- `var/log/coverage-domain.xml` - Clover-XML-Coverage-Report aus `scripts/check-domain-coverage.php`.
- `var/log/infection.log` und `var/log/infection-summary.log` - Detail- und Zusammenfassungs-Logs von `composer test-mutation`.
- `playwright-report/` und `test-results/` - HTML-Bericht, Traces und Failure-Screenshots von `npm run test:e2e`.

### Warum `check-release` streng sequenziell laeuft

Die einzelnen Test-Suites nutzen innerhalb ihrer eigenen Stufe kontrollierte Parallelitaet (z. B. 8 isolierte `TEST_TOKEN`-Worker in ParaTest oder 8 Threads in Infection). **Stufenuebergreifend** duerfen diese Suites jedoch niemals parallel gestartet werden:

- **Geteilter Symfony-Test-Cache (`var/cache/test`):** `cache:clear --env=test`, `test-mariadb.php` und `e2e-bootstrap.php` leeren und kompilieren denselben Test-Cache; parallele Laeufe fuehren unter Windows zu Dateisperrfehlern und korrupten Container-Dateien.
- **Fester E2E-Port (`127.0.0.1:8089`) & `var/e2e/e2e.sqlite`:** Der Playwright-Starter `scripts/e2e-start.php` setzt `reuseExistingServer: false` und legt die isolierte E2E-Datenbank frisch an.
- **Dedizierte MariaDB-Testdatenbank (`*_tests`):** `scripts/test-mariadb.php` leert alle Tabellen der `_tests`-Datenbank vor den Migrationen.
- **Vite-Build vor Tests:** `scripts/check-all.php` baut `public/build/` vor ParaTest und Playwright, sodass Browser-E2E-Tests stets gegen den aktuellen Bundle-Stand laufen.
- **Deterministische Timeouts:** PCOV-Coverage, Playwright-Browser und Mutation-Testing konkurrieren bei paralleler Ausfuehrung um CPU und Festplatten-I/O, was besonders bei Infection (`timeout: 10`) zu falschen Timeout-Mutanten fuehren wuerde.

---

**Zurueck:** [05 - Entwicklung, Tests, Migrationen & Deployment](05-entwicklung-tests-migrationen-und-deployment.md) | **Startseite:** [Dokumentations-Uebersicht](../README.md)
