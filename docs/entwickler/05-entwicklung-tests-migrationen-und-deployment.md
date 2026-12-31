# 05 - Entwicklung, Tests, Migrationen & Deployment

Dieses Kapitel dokumentiert das lokale Entwicklungs-Setup, alle Composer- und NPM-Skripte, die Testarchitektur, Regeln fuer Multi-Plattform-Migrationen sowie die CI- und FTPS-Release-Pipeline. Fuer die reine Inbetriebnahme ohne Entwickler-Tooling siehe zusaetzlich [Installation & Setup](../setup-und-installation.md) und [Go-Live-Checkliste](../go-live.md).

---

## 1. Lokales Setup (XAMPP / PHP 8.3 Target)

### Voraussetzungen

- **PHP:** Lokale Entwicklung laeuft auf PHP `8.3+` (u. a. PHP `8.6` unter XAMPP); `composer.json` erzwingt ueber `"platform": { "php": "8.3.0" }` strikte PHP-8.3-Kompatibilitaet fuer Shared Webhosting oder VServer. Benoetigte Extensions: `ctype`, `gd`, `iconv`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `zip`.
- **Datenbank:** MariaDB (z. B. XAMPP) fuer den lokalen Betrieb; SQLite (`pdo_sqlite`) fuer die automatisierte PHPUnit-Testsuite.
- **Node.js & npm:** `node >= 26.0.0`, `npm >= 11.0.0` (laut `package.json`).

### Erststart fuer Entwickler

1. `.env.local` anlegen (wird nicht eingecheckt; `APP_ENV=dev`, `APP_DEBUG=1`, `DATABASE_URL`, `APP_ENCRYPTION_KEY`, `DEFAULT_URI`).
2. Abhaengigkeiten installieren: `composer install` und `npm ci`.
3. Datenbank anlegen und migrieren:
   - `php bin/console doctrine:database:create --if-not-exists`
   - `composer db-migrate`
4. Ersten Superadmin anlegen: `php bin/console app:user:create-superadmin`.
5. Frontend-Assets bauen (`npm run build`) oder im Dev-Modus starten (`npm run dev`).

---

## 2. Alle Composer- & NPM-Skripte

### Composer-Skripte (`composer.json`)

| Befehl                          | Funktion                                                                                                                                                                                                                                                                                                                                                                                                                       |
| :------------------------------ | :----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `composer check-all`            | Zentrale Sammelpruefung (`scripts/check-all.php`, **19 Schritte / 19/19 OK**): fuehrt alle Frontend- und Backend-Checks (inkl. `CSS Token Guardrails`, `TypeScript Unit Tests (node --test)` und `Composer Dependency Analyser`) sowie ParaTest (8 Prozesse) ohne Frueh-Abbruch aus; Voll-Log in `var/log/check-all.log`.                                                                                                      |
| `composer check-release`        | Sequenzieller 8-Stufen-Abnahmelauf vor Push/Release (`scripts/check-release.php`): fuehrt Test-Cache-Reset, `check-all`, MariaDB-Paritaet, Test-Cache-Reset, Playwright E2E & WCAG, Domain-Coverage (`>= 90 %`), Mutation-Testing und Dev-Cache-Reset streng nacheinander aus; Voll-Log in `var/log/check-release.log` (Details in [06 - Qualitaetspruefungen & Check-Skripte](06-qualitaetspruefungen-und-check-skripte.md)). |
| `composer check-fast`           | Schneller Sammel-Check ohne Vite-Build und ParaTest fuer kurze Lint-/Typ-Zwischenpruefungen.                                                                                                                                                                                                                                                                                                                                   |
| `composer check-backend`        | Fuehrt ausschliesslich alle Backend-Checks (Composer, Dependency Analyser, `.htaccess`, Symfony, Doctrine, Twig CS Fixer, PHPStan, Deptrac, CS-Fixer, Rector, ParaTest) gesammelt aus.                                                                                                                                                                                                                                         |
| `composer check-css-tokens`     | Statische CSS-Token-Guardrails fuer `assets/styles/*.css` (`scripts/check-css-tokens.php`: 0 `!important`, 0 Hex-Farben ausserhalb `tokens.css`/Print-Ausnahme, definierte `var(--...)`).                                                                                                                                                                                                                                      |
| `composer check-deps`           | Prueft `composer.json`-Abhaengigkeiten via `shipmonk/composer-dependency-analyser` (`composer-dependency-analyser.php`: ungenutzte, Schatten- und Dev-/Prod-Fehlzuordnungen).                                                                                                                                                                                                                                                  |
| `composer check-htaccess`       | Statische Pruefung aller `.htaccess`-Dateien (`scripts/check-htaccess.php`: BOM, CRLF, Block-Tags, `php_flag`/`php_value`, Regexes & Flags).                                                                                                                                                                                                                                                                                   |
| `composer audit`                | Prueft installierte Composer-Pakete auf bekannte Sicherheitsluecken (Security Advisories; auch ueber `composer check-all -- --audit` sowie im CI-Job `security-audit`).                                                                                                                                                                                                                                                        |
| `composer fix-all`              | Fuehrt bewusst `rector-fix`, `cs-fix` und `npm run fix:biome` nacheinander aus (niemals automatisch in `check-all`; danach PHP-8.3-Kompatibilitaet pruefen).                                                                                                                                                                                                                                                                   |
| `composer rector-check`         | Prueft automatisierte PHP-8.3-/Symfony-7.4-/Doctrine-Modernisierungen im Dry-Run gegen `rector.php`.                                                                                                                                                                                                                                                                                                                           |
| `composer rector-fix`           | Wendet sichere Rector-Modernisierungen in `src/` und `tests/` an (nur nach Pruefung der Diffs).                                                                                                                                                                                                                                                                                                                                |
| `composer cs-fix`               | Formatiert PHP-Code automatisch nach `.php-cs-fixer.dist.php`.                                                                                                                                                                                                                                                                                                                                                                 |
| `composer cs-check`             | Prueft PHP-Code-Stil im Dry-Run mit Diff (CI-Check).                                                                                                                                                                                                                                                                                                                                                                           |
| `composer analyse`              | Statische Analyse mit **PHPStan Level 8 (0 Baseline)** auf `src/` und `tests/` (`phpstan.dist.neon` inkl. `phpstan/phpstan-deprecation-rules`, Doctrine-, Symfony-, PHPUnit-, Disallowed-Calls-Extension und `shipmonk/dead-code-detector`).                                                                                                                                                                                   |
| `composer deptrac`              | Prueft alle VSA- und DDD-Layer-Grenzen gegen `deptrac.yaml`.                                                                                                                                                                                                                                                                                                                                                                   |
| `composer lint-twig`            | Prueft alle Twig-Templates unter `templates/` auf Syntax-, Filterfehler und Deprecations (`--show-deprecations`).                                                                                                                                                                                                                                                                                                              |
| `composer lint-yaml`            | Prueft alle YAML-Dateien unter `config/` sowie `deptrac.yaml` inkl. Symfony-Tags (`--parse-tags`).                                                                                                                                                                                                                                                                                                                             |
| `composer lint-container`       | Prueft die vollstaendige Symfony DI-Container-Konfiguration.                                                                                                                                                                                                                                                                                                                                                                   |
| `composer test`                 | Fuehrt die vollstaendige **PHPUnit 12**-Testsuite parallel ueber **ParaTest** (`bin/paratest --processes=4 --no-coverage`, `XDEBUG_MODE=off`) aus (auch im CI).                                                                                                                                                                                                                                                                |
| `composer test-8`               | Paralleler ParaTest-Lauf mit 8 Prozessen (`bin/paratest --processes=8 --no-coverage`, `XDEBUG_MODE=off`) fuer die lokale Entwicklung.                                                                                                                                                                                                                                                                                          |
| `composer test-mariadb`         | Optionaler Fail-Closed MariaDB-Paritaets-Runner (`scripts/test-mariadb.php`): Migrationen, voller `doctrine:schema:validate` und kuratierte 5-Test-Smoke-Suite gegen dedizierte `_tests`-DB.                                                                                                                                                                                                                                   |
| `composer test-single`          | Klassischer Einzelprozess-Lauf mit PHPUnit 12 (`bin/phpunit --no-coverage`, `XDEBUG_MODE=off`) fuer gezieltes Debugging oder einzelne Testdateien.                                                                                                                                                                                                                                                                             |
| `composer test-debug`           | Einzelprozess-PHPUnit mit aktiviertem Xdebug (`XDEBUG_MODE=debug`, `--order-by=defects --stop-on-defect`) fuer IDE-Breakpoints.                                                                                                                                                                                                                                                                                                |
| `composer test-coverage`        | Paralleler ParaTest-Coverage-Lauf mit Xdebug (`XDEBUG_MODE=coverage`, `bin/paratest --processes=12`) fuer lokale Coverage-Analysen (bei Bedarf).                                                                                                                                                                                                                                                                               |
| `composer test-coverage-domain` | Misst per PCOV die exakte Zeilenabdeckung aller Domain-Klassen unter `src/*/Domain/` (`scripts/check-domain-coverage.php --min=90`, Report in `var/log/coverage-domain.xml`; aktuell **91.24 %**).                                                                                                                                                                                                                             |
| `composer test-mutation`        | On-Demand-Mutation-Testing mit `infection/infection` (`0.35.16`) via PCOV gegen `infection.json5` (`--threads=8 --min-msi=80 --min-covered-msi=85 --show-mutations=0`, 31 kritische Kerne; bewusst ausserhalb von `composer check-all`).                                                                                                                                                                                       |
| `composer db-migrate`           | Fuehrt alle offenen Doctrine-Migrationen nicht-interaktiv aus (`--no-interaction`).                                                                                                                                                                                                                                                                                                                                            |
| `composer db-migrate-dry-run`   | Zeigt auszufuehrende Migrations-SQLs ohne Aenderungen an der DB (`--dry-run --no-interaction`).                                                                                                                                                                                                                                                                                                                                |
| `composer db-migrate-status`    | Zeigt aktuellen Migrationsstatus und offene Migrationen.                                                                                                                                                                                                                                                                                                                                                                       |
| `composer cache-clear`          | Leert den Symfony-Cache (`php bin/console cache:clear`).                                                                                                                                                                                                                                                                                                                                                                       |

### NPM-Skripte (`package.json`)

| Befehl                 | Funktion                                                                                                                                                                                                                                              |
| :--------------------- | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `npm run dev`          | Startet den Vite 8 Dev-Server mit HMR.                                                                                                                                                                                                                |
| `npm run build`        | Baut Production-Assets nach `public/build/`.                                                                                                                                                                                                          |
| `npm run preview`      | Lokale Vorschau des Vite-Builds.                                                                                                                                                                                                                      |
| `npm run fix:biome`    | Formatiert und korrigiert Frontend-Dateien mit Biome.                                                                                                                                                                                                 |
| `npm run chk:biome`    | Prueft Formatierung und Linter-Regeln strikt mit **`biome check --error-on-warnings .`** (`biome.json`; **0 Warnungen Toleranz**).                                                                                                                    |
| `npm run typecheck`    | Fuehrt strikte TypeScript-Pruefung fuer `assets/` (`tsc --noEmit --pretty false`), `tests/Frontend/` (`tsc -p tests/Frontend/tsconfig.json --noEmit --pretty false`) und `tests/E2E/` (`tsc -p tests/E2E/tsconfig.json --noEmit --pretty false`) aus. |
| `npm run test:unit`    | Fuehrt alle nativen Node-26-TypeScript-Unit-Tests unter `tests/Frontend/**/*.test.ts` via `node --test` aus (0 extra npm-Testframeworks).                                                                                                             |
| `npm run test:e2e`     | Startet den isolierten E2E-Testserver (`scripts/e2e-start.php`) und fuehrt die Playwright-Chromium- & `@axe-core/playwright`-Suite unter `tests/E2E/` aus (bewusst ausserhalb von `composer check-all`, eigener CI-Job `e2e-playwright`).             |
| `npm run chk:unused`   | Sucht ungenutzten Frontend-Code und ungenutzte Abhaengigkeiten (`knip`, inkl. `tests/Frontend/` als Entrypoints sowie `tests/Frontend/**/*.ts` und `tests/E2E/**/*.ts` im `project`-Scope).                                                           |
| `npm run chk:frontend` | Fuehrt alle Frontend-Checks (Biome, CSS Token Guardrails, TypeScript, TypeScript Unit Tests, Knip, Vite-Build) gebuendelt aus.                                                                                                                        |
| `npm run release`      | Erstellt Releases inkl. Changelog ueber `release-it` und Conventional Commits.                                                                                                                                                                        |

### Betriebs- & Wartungs-CLI-Befehle (`bin/console`)

| Befehl                                                                                                | Funktion                                                                                                                                                                                                                                                                  |
| :---------------------------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| `php bin/console app:mail:process-outbox [--config-id=<UUID>] [--limit=<N>] [--dry-run] [--no-purge]` | Verarbeitet die Datenbank-Mail-Outbox (`mail_outbox`) mit Prioritaeten, Rate-Limits, exponentiellem Retry/Backoff, Lock-Wiederherstellung (`300 s`) und 30-Tage-Bereinigung. Ohne `--config-id` werden nur Konfigurationen mit `custom_cron_enabled = false` verarbeitet. |
| `php bin/console app:identity:process-retention [--dry-run]`                                          | Finalisiert abgelaufene Austrittsdaten (`access_end_date`) und anonymisiert faellige Nicht-Superadmin-Konten nach Ablauf der Aufbewahrungsfrist.                                                                                                                          |
| `php bin/console app:security:encrypt-legacy-fields [--dry-run]`                                      | Nachverschluesselung bestehender Klartext-Altdaten in das `v2:` AES-256-GCM-Format.                                                                                                                                                                                       |
| `php bin/console app:security:rotate-encryption-key [--dry-run]`                                      | Rotiert alle gespeicherten Secrets (TOTP, Mail, Export-ZIP, Cron-Secrets) und selektiv verschluesselten Datenbankfelder (inkl. `mail_outbox`) auf den aktuellen `APP_ENCRYPTION_KEY`.                                                                                     |

Fuer produktive `crontab`-/`systemd`-Beispiele, Shared-Hosting-Einrichtung (`cron-job.org`), HTTP-Cron-Endpunkte, Versand-Limits sowie Provider- und Spam-Schutz-Anleitungen siehe das zentrale Handbuch [Betrieb, Cronjobs & E-Mail-Zustellbarkeit](../betrieb-und-cronjobs.md).

### Verpflichtende Qualitaetssicherung vor jedem Commit

Fuer die taegliche Arbeit (und limit-optimiert fuer Antigravity) genuegt standardmaessig **ein einziger Sammelaufruf**:

1. Optional vorab bei Formatierungs-/Refactoring-Bedarf: `composer fix-all` (Diffs auf PHP-8.3-Kompatibilitaet pruefen)
2. Vollstaendiges Quality Gate: `composer check-all` (**19/19 OK**; bricht bei Fehlern nicht ab, zeigt alle Fehler kompakt gebuendelt und schreibt das volle Log nach `var/log/check-all.log`). Schritte im Komplettlauf:
   - Frontend (6): Biome (`npx biome check --error-on-warnings --colors=off .`, **0 Warnungen Toleranz**), CSS Token Guardrails (`scripts/check-css-tokens.php`), TypeScript (`npm run typecheck` inkl. `tests/Frontend/tsconfig.json` & `tests/E2E/tsconfig.json`), TypeScript Unit Tests (`npm run test:unit` / `node --test`), Knip, Vite Production Build.
   - Backend (13): Composer validate, Composer Dependency Analyser (`composer check-deps`), Apache `.htaccess` (`scripts/check-htaccess.php`), `lint:yaml`, `lint:twig --show-deprecations`, `lint:container`, `doctrine:schema:validate --skip-sync`, Twig CS Fixer, PHPStan Level 8 (0 Baseline, inkl. `phpstan/phpstan-deprecation-rules` & `shipmonk/dead-code-detector`), Deptrac, PHP-CS-Fixer `--dry-run`, Rector `--dry-run`, ParaTest (8 Prozesse).
3. Fuer schnelle Zwischenpruefungen ohne Vite-Build/ParaTest: `composer check-fast`
4. Optional bei Datenbank-, Entity- oder Migrationsaenderungen: `composer test-mariadb` (MariaDB-Paritaet gegen lokale `_tests`-Datenbank)
5. Optional / On-Demand zur Testtiefen-Pruefung (bewusst ausserhalb des schnellen `composer check-all`): `composer test-coverage-domain` (`>= 90 %` Domain-Line-Coverage via PCOV) und `composer test-mutation` (gezielte `infection/infection`-Mutation-Tests auf 31 kritischen Kernen)
6. Zum Abschluss bei lokalen DB-/Code-Updates: `composer db-migrate` und `composer cache-clear`
7. Vor Push/Release oder nach `composer update`: `composer check-release -- --skip-mutation` (Pre-Push ohne Mutation-Testing) bzw. `composer check-release -- --audit` (kompletter 8-Stufen-Abnahmelauf inkl. Security-Audits und Mutation-Testing; oder gezielt `composer check-all -- --audit`).

Fuer den vollstaendigen Vergleich von `composer check-fast`, `composer check-all` und `composer check-release`, alle CLI-Flags und Log-Dateien siehe die dedizierte Referenz [06 - Qualitaetspruefungen & Check-Skripte](06-qualitaetspruefungen-und-check-skripte.md).

### Composer Dependency Analyser (`composer-dependency-analyser.php`)

Mit `shipmonk/composer-dependency-analyser ^1.8` (`require-dev`) prueft `composer check-deps` (fest in `composer check-all`, `.github/workflows/ci.yml` und `.github/workflows/release.yml` verankert) alle deklarierten PHP-Pakete und Extensions:

- **Scan-Umfang:** Scannt `migrations/` zusaetzlich als Nicht-Dev-Pfad (`isDev: false`); `scripts/` ist bewusst ausgeschlossen, da dort nur lokale Entwickler-/QA-Skripte liegen.
- **Dokumentierte Ausnahmen:** Nur laufzeitbedingte Bundles, Plugins und Konfigurationspakete ohne direkte PHP-Symbolimporte in `src/` (z. B. `doctrine/doctrine-migrations-bundle`, `pentatrion/vite-bundle`, `symfony/apache-pack`, `symfony/flex`, `symfony/monolog-bundle`, `symfony/runtime`, `symfony/twig-bundle`, `symfony/validator`, `symfony/yaml`), optionale bzw. indirekt benoetigte Extensions (`ext-exif` mit `function_exists`-Guard, `ext-dom` fuer Dompdf, `ext-iconv` fuer Symfony-Transliteration) sowie `symfony/dotenv` und `symfony/http-client` (direkte Symbolimporte nur in Tests/Bootstrap) sind explizit kommentiert. `tests/PHPStan` ignoriert `ErrorType::SHADOW_DEPENDENCY`, weil der eigene Usage-Provider auf das in `phpstan/phpstan` gebuendelte `nikic/php-parser` zugreift.

### PHPStan Level 8, Deprecation- & Dead-Code-Erkennung (`phpstan.dist.neon`)

Die statische Backend-Analyse laeuft auf **PHPStan Level 8 (0 Baseline)** ueber `src/` und `tests/` (`phpstan-baseline.neon` bleibt strikt leer mit `ignoreErrors: []` und ist in `phpstan.dist.neon` auskommentiert). Sie ist fest in `composer analyse`, `composer check-all`, `composer check-backend`, `.github/workflows/ci.yml` (`quality`) und `.github/workflows/release.yml` eingebunden:

- **Eingebundene Extensions:** **`phpstan/phpstan-deprecation-rules ^2.0`** (`rules.neon`, installiert: `2.0.7`; meldet veraltete PHP-, Symfony-, Doctrine- und Bibliotheks-APIs vor Minor-/Major-Upgrades), `phpstan/phpstan-doctrine`, `phpstan/phpstan-phpunit`, `phpstan/phpstan-symfony`, `spaze/phpstan-disallowed-calls` (sperrt `var_dump()`, `print_r()`, `dump()`, `dd()` und `eval()`) sowie **`shipmonk/dead-code-detector ^1.6`** (`rules.neon`, installiert: `1.6.1`).
- **Dead-Code-Konfiguration (`shipmonkDeadCode`):** Aktiviert die Usage-Provider `symfony` (`containerXmlPaths: var/cache/dev/App_KernelDevDebugContainer.xml`), `twig`, `doctrine` und `phpunit`. `usageExcluders.tests.enabled` ist auf `false` gesetzt.
- **Eigener Usage-Provider (`tests/PHPStan/TwigAndPdfTemplateUsageProvider.php`):** Als `shipmonk.deadCode.memberUsageProvider` registriert; erweitert die Twig-Analyse um Rueckgabetypen von `TwigFilter`-, `TwigFunction`- und `TwigTest`-Callables (inkl. First-Class-Callables) sowie um Kontext-Arrays, die an `PdfDocumentRendererInterface::renderTemplate()` uebergeben werden, damit Twig- und PDF-ViewModels ohne manuelle Ignore-Listen automatisch als genutzt erkannt werden.

### Rector-Sicherheitskonfiguration (`rector.php`)

Rector (`rector/rector ^2.9`) ist in `rector.php` bewusst defensiv fuer **PHP 8.3 (Produktion: Shared Webhosting / VServer)**, **Symfony 7.4 LTS**, **Doctrine ORM 3.3+** und **Deptrac** konfiguriert:

- **Explizite Zielversion:** `->withPhpVersion(PhpVersion::PHP_83)` und `->withPhpSets(php83: true)` verhindern zu neue PHP-8.4+/8.5+/8.6-Syntax, auch wenn lokal auf neueren PHP-Versionen entwickelt wird.
- **Eingeschraenkte Pfade:** Rector analysiert ausschliesslich `src/` und `tests/` (und ueberspringt `tests/bootstrap.php`), sodass Symfony-Flex-Dateien unter `config/` und `public/` unberuehrt bleiben.
- **Cache-Isolation:** Der Rector-Cache liegt in `.cache/rector` (ueber `.cache/` in `.gitignore` ausgeschlossen).
- **Sicherheits-Skips (`withSkip`):**
  - `DoctrineQueryBuilderSortDirectionRector`: Verhindert das Umschreiben von `'ASC'`/`'DESC'` in Doctrine-QueryBuildern auf PHP-8.6-`\SortDirection` (erfordert ORM 3.7+ inkl. `symfony/polyfill-php86` und gefaehrdet die Kompatibilitaet zu `doctrine/orm ^3.3`).
  - `RemoveDefaultValueFromAssignedPropertyRector`: Bewahrt explizite `= null`-Initialwerte auf nullable Doctrine-ORM-Entity-Properties (Proxy-/Hydration-Sicherheit).
  - `ExplicitNullableObjectInstanceRector`: Belaesst idiomatische `$x !== null`-Pruefungen statt massenhafter `instanceof`-Umschreibungen mit neuen Cross-Layer-`use`-Imports (schuetzt Deptrac-Schichtgrenzen).
  - `NarrowObjectReturnTypeRector`: Belaesst Symfony-Controller-Rueckgabetypen bei `: Response` statt starrem `: RedirectResponse`.
  - `EventSubscriberToAttributeRector` & `GetFiltersAndFunctionsToAsTwigAttributeRector`: Bewahren explizite `EventSubscriberInterface::getSubscribedEvents()`-Prioritaetstabellen sowie klassische `AbstractExtension`-Twig-Erweiterungen.
  - `RemoveUnusedPromotedPropertyRector`, `UnusedImportRemovingPostRector`, `ConvertStaticToSelfRector` und `SortCallLikeNamedArgsRector`: Schuetzen benannte Konstruktor-Parameter, Docblock-Imports (Bereinigung uebernimmt `php-cs-fixer`), `static::getContainer()` in Symfony-Tests und lesbare Argument-Reihenfolgen.

---

## 3. Testarchitektur (`tests/`)

Die Testsuite basiert auf **PHPUnit 12** und trennt konsequent zwischen schnellen Unit-Tests und realitaetsnahen Ende-zu-Ende-Funktionaltests:

- **`tests/Frontend/` (TypeScript Unit Tests via Node 26 `node --test`):**
  - 6 eigenstaendige Test-Suiten (`avatar-cropper.test.ts`, `clock-ui.test.ts`, `email-mode-helper.test.ts`, `idle-timeout.test.ts`, `requests-ui.test.ts`, `theme-switcher.test.ts`) testen alle reinen, DOM-freien Hilfsfunktionen der zugehoerigen `assets/`-Module direkt per `npm run test:unit` ohne zusaetzliche npm-Testframeworks (Details in [04 - Frontend, Styling & CSP](04-frontend-styling-und-csp.md#native-typescript-unit-tests-testsfrontend-node-26-node---test)).
- **`tests/E2E/` (Playwright Chromium E2E & `@axe-core/playwright`, Phase 18B):**
  - **10 Tests in 8 Spec-Dateien** (`auth-and-theme.spec.ts`, `schedule.spec.ts`, `staff-wizard.spec.ts`, `employee-and-settings.spec.ts`, `kiosk.spec.ts`, `idle-timeout.spec.ts`, `mobile-overflow.spec.ts`, `accessibility-axe.spec.ts`) plus `helpers.ts` und `tsconfig.json` (Details in [04 - Frontend, Styling & CSP](04-frontend-styling-und-csp.md#playwright-e2e--barrierefreiheits-suite-testse2e-phase-18b)).
  - **Konfiguration (`playwright.config.ts`):** Ausschliesslich `chromium`, `baseURL: 'http://127.0.0.1:8089'`, `workers: 1`, `fullyParallel: false`, `forbidOnly: isCi`, `retries: isCi ? 1 : 0`, `timeout: 30_000`, `expect.timeout: 10_000`, `locale: 'de-DE'`, `timezoneId: 'Europe/Berlin'`, `trace: 'retain-on-failure'`, `screenshot: 'only-on-failure'`, Reporter `list` + `html` (`open: 'never'`).
  - **Isolierter Bootstrap & Server (`scripts/e2e-*`):** Playwright startet automatisch `php scripts/e2e-start.php` (`reuseExistingServer: false`, `timeout: 60_000`), ohne lokale Entwicklungsdatenbanken (SQLite/MariaDB) zu beruehren:
    - `scripts/e2e-start.php`: Loest unter Windows-XAMPP ggf. fehlende CLI-Extensions (`pdo_sqlite`, `sqlite3`, `intl`, `mbstring`, `openssl`, `gd`, `zip`, `fileinfo`) via `-d extension=...` auf, ruft `scripts/e2e-bootstrap.php` auf und startet den PHP-Built-in-Server mit `-d variables_order=EGPCS` auf `127.0.0.1:8089` samt Router `scripts/e2e-router.php`.
    - `scripts/e2e-bootstrap.php`: Prueft `public/build/.vite/manifest.json` sowie `entrypoints.json` und `vendor/autoload.php`, entfernt alte Dateien unter `var/e2e/`, leert `var/cache/test/sessions` und `var/cache/test/twig`, fuehrt echte Doctrine-Migrationen (`doctrine:migrations:migrate --no-interaction --env=test`) auf der isolierten Datei `var/e2e/e2e.sqlite` aus und legt deterministische Test-Fixtures an (`E2E Traeger`, `Kita Sonnenschein E2E`, Kiosk-Code `e2e-kita`, Bereiche `Krippe` & `Elementar`, veroeffentlichte aktuelle KW mit `Lena Leitung` und `Mila Mitarbeiter`, Passwort-Konten & Kiosk-PIN `2468`, gespeichert in `var/e2e/fixture.json`).
    - `scripts/e2e-router.php`: Erzwingt `APP_ENV=test`, `APP_DEBUG=0`, `DATABASE_URL=sqlite:///.../var/e2e/e2e.sqlite` und `DOCTRINE_TEST_DBNAME_SUFFIX=''` selbst bei `variables_order=GPCS`, liefert statische Dateien aus `public/` mit korrektem `Content-Type` und `X-Content-Type-Options: nosniff` aus und routet alle uebrigen Anfragen an `public/index.php`.
  - **Ausfuehrung & Fehlerberichte:** Vorab einmalig `npm run build`, dann `npm run test:e2e`. Bei Fehlern landen HTML-Bericht, Traces und Screenshots in `playwright-report/` bzw. `test-results/` (beide in `.gitignore` und `biome.json` ausgeschlossen; Setup-Anleitung in [Playwright & Chromium Setup](playwright-chromium-setup.md)).
- **`tests/Unit/`:**
  - Testet alle reinen Domain-Klassen (`BreakCalculatorTest`, `AbsenceCodeCatalogTest`, `DailyWorkTimeCalculatorTest`, `WeeklyBalanceCalculatorTest`, `AutoScheduleSolverTest`, `CoverageIntervalSplitterTest`, `BillingTimeChoiceEvaluatorTest`, `ManagementAlertEvaluatorTest`, `PunchStateMachineTest`, `AbsenceQuotaEvaluatorTest`, `SecurityHeadersPolicyTest`, `TotpServiceTest`, `FictionalEmailGuardTest`, `MailConfigurationResolverTest`, `ExportPasswordPolicyTest`, `EncryptedZipArchiveBuilderTest` u. v. m.) vollstaendig isoliert ohne Datenbank.
- **`tests/Functional/`:**
  - Baut auf `tests/Functional/DatabaseWebTestCase.php` auf, die fuer jeden Test ueber Doctrines `SchemaTool` ein sauberes SQLite-Testschema erstellt und echte HTTP-Requests ueber `KernelBrowser` durchfuehrt.
  - Deckt saemtliche Workflows und Zugriffsgrenzen ab (RBAC/Access-Control pro Slice, `ThreeTierTimeTrackingWorkflowTest`, `KioskLoginAndAvatarWorkflowTest`, `MailConfigurationWorkflowTest`, `MailWorkflowsAndPasswordResetTest`, `FacilityEncryptedExportWorkflowTest`, `BrowserSetupWorkflowTest`, `DeployMigrationEndpointTest`, `SystemMaintenanceWorkflowTest`).
- **Wichtige Querschnitts-Tests:**
  - `MigrationsSchemaSyncTest`: Fuehrt alle Migrationen auf einer leeren DB aus und prueft die vollstaendige Deckungsgleichheit mit den Doctrine-Entity-Metadaten.
  - `SecurityHardeningTest`: Verifiziert CSP-Header, HSTS, `Cache-Control: no-store`, CSRF-Schutz, Session-Idle-Timeout, Kiosk-Isolation und fehlende Inline-Handler.
  - `FacilitySubnavConsistencyTest`: Stellt konsistente Einrichtungs-Navigation je Rolle sicher.
  - `NPlusOneQueryGuardTest` (`tests/Functional/Performance/NPlusOneQueryGuardTest.php`): Misst per test-exklusiver DBAL-Middleware echte SQL-Abfragezahlen bei kleinem vs. grossem Datensatz (`2` vs. `8` Datensaetze) und erzwingt striktes **O(1)-Query-Scaling** (`qSmall === qLarge`) samt hartem Budget-Limit.
- **Test-Hilfsklassen (`tests/Support/`):**
  - `MutableClock`: Implementiert `ClockInterface` fuer deterministische Zeit-, Pausen-, TTL- und Idle-Timeout-Tests.
  - `CapturingMailSender`: Faengt ausgehende E-Mails im Test ohne echten SMTP-/API-Netzwerkverkehr ab.
  - `SoftwareWebAuthnAuthenticator`: Simuliert kryptografisch gueltige WebAuthn-Passkey-Registrierungen und -Assertions in Funktionaltests.
  - `Doctrine\SqlQueryCounter` & `Doctrine\SqlQueryCounterMiddleware`: Test-only DBAL-Driver-Middleware (ausschliesslich unter `when@test` in `config/services.yaml` mit Tag `doctrine.middleware` registriert, `SqlQueryCounter` als `public: true`), die im aktivierten Messfenster jede vorbereitete/ausgefuehrte SQL-Anweisung (`prepare()->execute()`, `query()`, `exec()`) zaehlt und protokolliert.

### N+1-Query-Guards (`NPlusOneQueryGuardTest`)

Die Testklasse `tests/Functional/Performance/NPlusOneQueryGuardTest.php` laeuft regulaer innerhalb von `composer test` / `composer check-all` mit `disableReboot()` und prueft in **11 Testmethoden / 12 Routen-Assertions**, dass die SQL-Query-Anzahl beim Wachstum von `2` auf `8` Datensaetze exakt konstant bleibt (`qSmall === qLarge`):

| Testmethode                                                                  | Gepruefter Endpunkt (Hotspot)                                                                                 | Max. Query-Budget |
| :--------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------ | :---------------- |
| `testWeeklyScheduleScalesInConstantQueriesWithStaffAndSecondments`           | `GET /facilities/{id}/schedule/2026/24` (Mitarbeitende + eingehende Abordnungen)                              | `<= 42`           |
| `testBulkMonthlyTimesheetWithSignaturesScalesInConstantQueries`              | `GET /facilities/{id}/reports/timesheet/bulk/2026/6` (Sammel-Zeiterfassung inkl. EES-Unterschriften)          | `<= 36`           |
| `testFunctionOverviewWithPhotosScalesInConstantQueriesForFacilityAndCarrier` | `GET /facilities/{id}/functions?show_photos=1` und `GET /carriers/{id}/functions?show_photos=1`               | `<= 26` / `<= 25` |
| `testAdminSupportInboxWithTagsAndMessagesScalesInConstantQueries`            | `GET /admin/support` (Tickets + Tags + Nachrichten)                                                           | `<= 20`           |
| `testAdminNotificationsWithAssignedSupportTicketsScalesInConstantQueries`    | `GET /notifications` (Benachrichtigungen + zugewiesene Support-Tickets)                                       | `<= 18`           |
| `testStaffListWithIncomingSecondmentsScalesInConstantQueries`                | `GET /facilities/{id}/staff` (eigene Mitarbeitende + eingehende Abordnungen)                                  | `<= 33`           |
| `testFacilityListScalesInConstantQueriesForCarrierAndAdmin`                  | `GET /facilities` (Einrichtungsliste inkl. Leitungsfreigabe-Policy)                                           | `<= 20`           |
| `testRegelStudioScalesInConstantQueriesWithStaffAndRuleTemplates`            | `GET /facilities/{id}/automation` (Regel-Studio: Mitarbeitende + Regelvorlagen + effektive Profile)           | `<= 25`           |
| `testFacilityDashboardScalesInConstantQueries`                               | `GET /facilities/{id}/dashboard` (verknuepfte Leitung + Live-Anwesenheit + EES-Erinnerung + Wochenuebersicht) | `<= 32`           |
| `testRegionalDashboardScalesInConstantQueries`                               | `GET /region/dashboard` (zugewiesene Einrichtungen + Leitungen + Batch-Rollups)                               | `<= 25`           |
| `testCarrierDashboardScalesInConstantQueries`                                | `GET /carriers/{id}/dashboard` (Einrichtungen + Regionalleitungen + Batch-Rollups)                            | `<= 28`           |

Zugehoerige O(1)-Optimierungen in `src/` (Phase 18C-2, Request-Scoped Memoization & Phase 26A-2 Cockpit-Batches):

- **Batch-Rollups fuer die Rollen-Cockpits (Phase 26A-2):** `DoctrineFacilityRollupStatsLookup` (`FacilityRollupStatsLookupInterface`), `DoctrineMultiFacilityAbsenceRequestsSummary` (`MultiFacilityAbsenceRequestsSummaryInterface`), `DoctrineMultiFacilityShiftChangeSummary` (`MultiFacilityShiftChangeSummaryInterface`) und `DoctrineFacilityLeadershipLookup` (`FacilityLeadershipLookupInterface`) aggregieren aktive Mitarbeitende, unveroeffentlichte Wochen, offene Antraege/Karenztage, Diensttausche sowie Einrichtungs- und Regionalleitungen ueber beliebig viele Einrichtungen hinweg in konstanter Query-Anzahl. `DoctrineTimesheetSignatureRepository::findActiveForStaffMonths()` laedt die aktiven EES-Signaturen fuer den 3-Monats-Erinnerungsblick auf `/facilities/{id}/dashboard` in einer einzelnen Batch-Abfrage.

- **Batch-Hydration in `DoctrineFacilityDirectory::toSummaries()`:** Laedt Traeger, Einrichtungsarten (direkt ueber `FacilityTypeRepositoryInterface::findAllOrdered()` ohne unnoetigen `GROUP BY`-Zaehler), `ScheduleCodeTemplate`-Eintraege (`DoctrineScheduleCodeTemplateRepository::findByCarrierIds()` / `findByFacilityIds()`) sowie Einrichtungsbereiche (`leftJoin('f.areas', 'a')` in `DoctrineFacilityRepository`) gebuendelt in konstanter Query-Anzahl.
- **Request-Scoped Repository-Memoization (`ResetInterface` + Write-/Lifecycle-Invalidierung):** `DoctrineFacilityTypeRepository`, `DoctrineScheduleCodeTemplateRepository` (inkl. bidirektionalem Single-/Batch-Cache-Sharing), `DoctrineCarrierRepository` (`findAllOrdered()`) und `DoctrineSystemSecuritySettingsRepository` (inkl. Null-Singleton-Cache) memoizen wiederholte Leseabfragen innerhalb eines HTTP-Requests. Jede Klasse implementiert `Symfony\Contracts\Service\ResetInterface` (automatischer Reset ueber `services_resetter` zwischen Requests/CLI-Laeufen), invalidiert bei allen Schreibmethoden (`save`, `remove`, `setAsDefault`, `deleteAndReassignFacilities`) sofort und reagiert zusaetzlich ueber `#[AsDoctrineListener(event: Events::onClear)]` und `#[AsDoctrineListener(event: Events::postFlush)]` auf `EntityManager::clear()` und direkte Flushes.
- **Batch-Berechtigungspruefung auf `/facilities`:** `LeadApprovalPolicyInterface::evaluatePermissionsForFacilities()` (`DoctrineLeadApprovalPolicy`) und `LeadApproverManagerInterface::findActiveApproverFacilityIdsForUser()` (`DoctrineFacilityLeadApproverRepository`) ersetzen per-Einrichtung-Einzelabfragen in `FacilityController`.
- **Per-Request-Snapshot-Cache bei Abordnungen:** `WeekScheduleCalculatorService`, `SaveWeekScheduleHandler` und `StaffController` cachen Quell-Workspaces pro Request in `$sourceSnapshotsByFacilityId`, sodass mehrere eingehende Abordnungen aus derselben Quelle nur einmal geladen werden.

### Domain-Layer Line Coverage (`composer test-coverage-domain`)

`scripts/check-domain-coverage.php` (aufgerufen via `composer test-coverage-domain`, Ziel `--min=90`) startet `bin/phpunit tests/Unit --coverage-clover=var/log/coverage-domain.xml` mit aktiviertem PCOV (`-d pcov.enabled=1 -d pcov.directory=src`, `xdebug.mode=off`) und wertet alle Dateien unter `src/*/Domain/` aus. `phpunit.dist.xml` trennt dafuer zwei benannte Test-Suites (`Unit` fuer `tests/Unit` und `Functional` fuer `tests/Functional`); `bin/phpunit` reicht gesetzte `pcov.enabled`/`pcov.directory`-Flags automatisch weiter. Optionales `--details` listet die Top-Dateien mit ungetesteten Zeilen.

Gemessener Stand nach Abschluss von Phase 24D (`1332` Unit-Tests, `7578` Assertions, PHP `8.5.14` mit PCOV `1.0.12`):

| Slice (`src/<Slice>/Domain/`) | Abgedeckte Statements | Line Coverage | Dateien   |
| :---------------------------- | :-------------------- | :------------ | :-------- |
| `AbsenceRequests`             | `798 / 882`           | `90.48%`      | `17`      |
| `Automation`                  | `3218 / 3553`         | `90.57%`      | `20`      |
| `Identity`                    | `615 / 668`           | `92.07%`      | `27`      |
| `Notifications`               | `378 / 386`           | `97.93%`      | `10`      |
| `Reporting`                   | `14 / 14`             | `100.00%`     | `2`       |
| `SharedKernel`                | `1518 / 1676`         | `90.57%`      | `41`      |
| `ShiftPlanning`               | `2245 / 2417`         | `92.88%`      | `41`      |
| `Support`                     | `121 / 129`           | `93.80%`      | `6`       |
| `TimeTracking`                | `1311 / 1474`         | `88.94%`      | `36`      |
| **TOTAL DOMAIN**              | **`10218 / 11199`**   | **`91.24%`**  | **`200`** |

### Gezieltes Mutation-Testing (`infection/infection`, `composer test-mutation`)

Zur Verifikation der echten Fehlererkennung (nicht nur Zeilenabdeckung) ist **`infection/infection` (`0.35.16`)** als On-Demand-Werkzeug (`require-dev`, bewusst ausserhalb von `composer check-all`) konfiguriert:

- **Befehl:** `composer test-mutation` fuehrt `vendor/bin/infection --configuration=infection.json5 --threads=8 --min-msi=80 --min-covered-msi=85 --show-mutations=0` mit PCOV (`pcov.enabled=1`, `pcov.directory=src`, `XDEBUG_MODE=off`) aus.
- **Konfiguration (`infection.json5`):** Nutzt `@default`-Mutatoren, `--testsuite=Unit`, `timeout: 10`, Cache in `.cache/infection`, Logs in `var/log/infection.log` und `var/log/infection-summary.log` (`infection.json5` ist beim FTPS-Deploy in `.github/workflows/release.yml` ausgeschlossen).
- **Fokussierter Scope (11 Verzeichnisse, 31 kritische Kerne):**
  - Verzeichnisse: `src/Reporting/Application/Signature`, `src/Reporting/Application/Security`, `src/SharedKernel/Domain/Security`, `src/Contracts/Security`, `src/Contracts/Workspace`, `src/Identity/Domain`, `src/Support/Domain`, `src/ShiftPlanning/Domain`, `src/TimeTracking/Domain`, `src/Automation/Domain/Rules`, `src/Automation/Domain/AutoSchedule`.
  - 31 ausgewaehlte ArbZG-/JArbSchG-Berechnungs-, Phase-24-Automatisierungs-, EES- und Sicherheits-/RBAC-Kerne: `TimesheetSnapshotHasher`, `TimesheetSignatureVisibilityPolicy`, `CronTokenHeaderMatcher`, `ExportPasswordPolicy`, `DelegationCeiling`, `RoleDefaultPermissions`, `IdleTimeoutPolicy`, `AccountLifecyclePolicy`, `EffectivePermissionResolver`, `EmailChangeTokenPolicy`, `PasswordResetTokenPolicy`, `RoleAllowedPermissionsPolicy`, `UserManagementPolicy`, `KioskPinPolicy`, `MfaEnforcementPolicy`, `RecoveryCodeGenerator`, `TotpService`, `CronTokenPolicy`, `DeployTokenPolicy`, `SupportContextRouteSanitizer`, `SupportTagNormalizer`, `BreakCalculator`, `TrackedWorkTimeCalculator`, `RestPeriodEvaluator`, `OvernightShiftPolicy` sowie die 6 Phase-24-Kerne `AutoShiftDurationCalculator`, `CrossWeekRestPeriodChecker`, `RollingRulePeriod`, `EffectiveEmployeeRulesResolver`, `RollingShiftCountEvaluator`, `RollingRosterResolver`.
- **Schwellenwerte & gemessener Stand (`var/log/infection-summary.log`, Phase 24D):**
  - Ziel-Schwellenwerte: **`--min-msi=80`** (`MSI >= 80 %`) und **`--min-covered-msi=85`** (`Covered Code MSI >= 85 %`).
  - Gemessene Mutanten: `2165` gesamt (`1841` killed by test framework, `6` timed out, `318` escaped, `0` killed by static analysis, `0` errored, `0` syntax errors, `0` skipped, `0` ignored, `0` not covered).
  - Berechneter Score: **`1847 / 2165 = 85.31%`** (exakt `85.312%`) sowohl fuer **MSI** als auch fuer **Covered Code MSI** (da `0` ungedeckte Mutanten).
  - Zum Vergleich (vorheriger Phase-18C-2-Stand mit 25 Kernen / 8 Verzeichnissen): `1547` Mutanten, `1324 / 1547 = 85.59%` MSI / Covered Code MSI.
  - **Aktueller Stand nach Phase 29C (`TimesheetSnapshotHasher` `v2` & Domain-Haertung):** `2287` Mutanten (`1970` killed, `6` timed out, `311` escaped, `100 %` Mutation Code Coverage), **`86.4%` MSI** (`Covered Code MSI: 86%`); Domain-Layer Line Coverage (`composer test-coverage-domain`): **`90.72%`** (`11377 / 12541` Zeilen).

### Parallele Testausfuehrung mit ParaTest & Worker-Isolation (`TEST_TOKEN`)

Um die ueber 1.500 PHPUnit-Tests (aktuell `1.544 Tests / 17.144 Assertions`) lokal unter Windows/Linux sowie in GitHub Actions deutlich schneller und dennoch 100 % deterministisch auszufuehren, ist **`brianium/paratest`** als reine Dev-Abhaengigkeit (`require-dev`, kein Einfluss auf produktive `--no-dev`-Deployments) integriert:

- **Skripte & Einsatz:**
  - `composer test`: Startet `bin/paratest --processes=4 --no-coverage` mit `XDEBUG_MODE=off` und ohne `--stop-on-defect`, sodass das Qualitaets-Gate lokal und in GitHub Actions (`.github/workflows/ci.yml` und `.github/workflows/release.yml`) stets die komplette Testsuite verifiziert.
  - `composer test-8`: Startet `bin/paratest --processes=8 --no-coverage` fuer schnelle lokale Komplettlaeufe (wird auch von `composer check-all` genutzt).
  - `composer test-single`: Fuehrt klassisches Einzelprozess-PHPUnit (`bin/phpunit --no-coverage`, `XDEBUG_MODE=off`) aus - ideal fuer schnelle Einzeldatei-Filter (z. B. `php bin/phpunit tests/Functional/Milestone10C3TimeTrackingWorkflowTest.php`).
  - `composer test-debug`: Aktiviert `XDEBUG_MODE=debug` im Einzelprozess mit `--order-by=defects --stop-on-defect` fuer schrittweises Debuggen mit IDE-Breakpoints.
  - `composer test-coverage`: Aktiviert `XDEBUG_MODE=coverage` ueber `bin/paratest --processes=12` (paralleler Xdebug-Coverage-Merge ueber ParaTest-Worker verifiziert; in GitHub Actions laeuft weiterhin `composer test` mit `--processes=4`).
- **Plattform-Wrapper (`bin/phpunit` & `bin/paratest`):**
  - Unter lokalem Windows-XAMPP sind `pdo_sqlite`, `zip` oder `gd` in der Standard-`php.ini` teilweise nicht dauerhaft aktiviert. Beide Wrapper pruefen die geladenen Extensions zur Laufzeit und reichen fehlende DLLs/SOs automatisch per `-d extension=...` (bei `bin/paratest` zusaetzlich ueber `--passthru-php` an jeden Worker) weiter. Auf Linux/CI mit vorinstallierten Extensions bleiben die Wrapper neutral.
- **Vollstaendige Worker-Isolation ueber `TEST_TOKEN`:**
  - **Symfony Cache-Dir & Container (`src/Kernel.php`):** `Kernel::getCacheDir()` haengt in der `test`-Umgebung den bereinigten `TEST_TOKEN` als Suffix an (`var/cache/test_w<token>` statt gemeinsamem `var/cache/test`). Dadurch erhaelt jeder ParaTest-Worker seinen eigenen kompilierten DI-Container, eigenen Twig- und HTTP-Cache (entscheidend fuer `DeployMigrationEndpointTest` und `SystemMaintenanceWorkflowTest`, die `SymfonyCacheClearer::clear()` ausfuehren), eigenen `cache.app`-Pool (entscheidend fuer `DatabaseWebTestCase::setUp()` und alle Rate-Limiter-Tests), eigenes Avatar-Testverzeichnis (`%kernel.cache_dir%/test_avatars` in `KioskLoginAndAvatarWorkflowTest`) sowie eigene `mock_file`-Sessions.
  - **SQLite-Datenbank pro Worker (`.env.test` & `config/packages/doctrine.yaml`):** `.env.test` setzt `DATABASE_URL="sqlite:///%kernel.cache_dir%/data_test.db"`. Da DoctrineBundle `dbname_suffix` nur auf `dbname` (MySQL/PostgreSQL), nicht aber auf SQLite-`path`-Parameter anwendet, stellt die Ablage im isolierten `%kernel.cache_dir%` sicher, dass jeder Worker eine eigene SQLite-Datei (`var/cache/test_w<token>/data_test.db`) nutzt. Damit laufen `DatabaseWebTestCase`, `MigrationsSchemaSyncTest`, `BrowserSetupWorkflowTest` und `DeployMigrationEndpointTest` konfliktfrei parallel. `config/packages/doctrine.yaml` setzt unter `when@test` `dbname_suffix: '%env(default::DOCTRINE_TEST_DBNAME_SUFFIX)%'`, damit optionale MariaDB-Testlaeufe (via `composer test-mariadb`) exakt den geprueften `_tests`-Datenbanknamen verwenden koennen.
  - **Cache-Prefix-Seed (`config/packages/cache.yaml`):** Unter `when@test` setzt `prefix_seed: 'dienstplan_%kernel.cache_dir%'` einen zusaetzlichen worker-eindeutigen Praefix fuer Cache-Schluessel.
  - **Test-Logs (`config/packages/monolog.yaml`):** Unter `when@test` schreibt jeder Worker in seine eigene Logdatei (`%kernel.logs_dir%/%kernel.environment%%env(default::TEST_TOKEN)%.log`), um Dateisperrkonflikte unter Windows auszuschliessen.
  - **PHPUnit-Cache (`phpunit.dist.xml`):** `cacheDirectory=".phpunit.cache"` beschleunigt wiederholte Laeufe und statische Coverage-Analysen; langsames `branchCoverage` / `pathCoverage` bleibt deaktiviert. Alle erzeugten Worker-Verzeichnisse und SQLite-Dateien liegen unter `var/` bzw. `.phpunit.cache/` (in `.gitignore`).
- **Performance-Tipp fuer Windows (Microsoft Defender Ausschluesse):**
  - Waehrend paralleler ParaTest-Laeufe erzeugen die Worker viele kleine SQLite-, Twig- und Cache-Dateien. Das Hinzufuegen von Ausschlussen im **Microsoft Defender Antivirus** fuer das Projektverzeichnis (mindestens `var/cache/`, `vendor/` und `.phpunit.cache/`) sowie die XAMPP-`php.exe` reduziert I/O-Wartezeiten unter Windows deutlich.

### Lokale MariaDB-Paritaetstests (`composer test-mariadb`, Opt-in)

SQLite bleibt der schnelle Standard-Testtreiber fuer `composer check-all` und ParaTest. Um echte **MariaDB/MySQL-Kompatibilitaet** (Migrationen, Indizes, Feldtypen, Fremdschluessel und `doctrine:schema:validate` ohne `--skip-sync`) lokal gegen XAMPP MariaDB `10.4.32` sowie in CI gegen MariaDB `10.11` zu verifizieren, existiert der eigenstaendige Opt-in-Runner `scripts/test-mariadb.php` (`composer test-mariadb`).

**Lokales XAMPP-Setup (Opt-in):**

1. Vorlage `.env.test.local.example` als gitignorierte Datei `.env.test.local` im Projektstamm kopieren.
2. Darin die dedizierte Test-Datenbank URL setzen:

   ```dotenv
   MARIADB_TEST_DATABASE_URL="mysql://root:@127.0.0.1:3306/dienstplan_zeiterfassung_tests?serverVersion=10.4.32-MariaDB&charset=utf8mb4"
   ```

3. Sicherstellen, dass der lokale MariaDB-Dienst laeuft, und `composer test-mariadb` ausfuehren. Falls `pdo_mysql` im lokalen CLI-PHP nicht vorab geladen ist, startet sich `scripts/test-mariadb.php` unter Windows-XAMPP einmalig sauber mit `-d extension=pdo_mysql` neu und reicht `pdo_mysql`, `pdo_sqlite`, `zip` und `gd` an die Kindprozesse weiter.

**Fail-Closed Sicherheits-Guard (Isolation anderer lokaler XAMPP-Projekte):**

Vor jeder Datenbankverbindung und vor jedem `DROP` erzwingt `scripts/test-mariadb.php` vier harte Sperren (bei Verstoss sofortiger Abbruch mit Exit-Code `1`):

- **Schema:** Ausschliesslich `mysql` oder `mariadb`.
- **Host:** Ausschliesslich `127.0.0.1` oder `localhost` (niemals entfernte Produktiv-Hosts).
- **Datenbankname:** Ausschliesslich alphanumerische Zeichen und Unterstrich (`^[a-zA-Z0-9_]+$`), muss zwingend auf `_tests` enden und darf nicht allein `_tests` heissen (z. B. `dienstplan_zeiterfassung_tests`).
- **Zweite Pruefung vor jedem Reset:** Vor `DROP VIEW` / `DROP TABLE` wird per `SELECT DATABASE()` verifiziert, dass die aktive Verbindung exakt mit dem freigegebenen Zielnamen uebereinstimmt.

Die gemeinsame Hilfsklasse `tests/Support/TestDatabaseCleaner.php` (`withForeignKeysDisabled()`, `dropAllTables()`) abstrahiert das plattformsichere Zuruecksetzen zwischen Tests fuer SQLite (`PRAGMA foreign_keys`) und MySQL/MariaDB (`SET FOREIGN_KEY_CHECKS`).

**Ablauf der 3 Runner-Schritte (`DOCTRINE_TEST_DBNAME_SUFFIX=""`):**

1. **Doctrine Migrations (MariaDB):** `bin/console doctrine:migrations:migrate --no-interaction --no-ansi` auf der frisch geleerten Testdatenbank.
2. **Doctrine Schema Validate (Full DB Sync):** `bin/console doctrine:schema:validate --no-ansi` (ohne `--skip-sync`).
3. **MariaDB Parity Smoke Suite (PHPUnit):** Ausfuehrung von 5 zentralen Funktionaltests:
   - `tests/Functional/MigrationsSchemaSyncTest.php`
   - `tests/Functional/SelectiveDatabaseFieldEncryptionWorkflowTest.php`
   - `tests/Functional/Security/IdleTimeoutWorkflowTest.php`
   - `tests/Functional/ShiftPlanning/ScheduleWorkflowTest.php`
   - `tests/Functional/TimeTrackingWorkflowTest.php`

---

## 4. Multi-Plattform-Migrations-Regeln

Bei jeder Aenderung an Doctrine-Entities unter `src/*/Infrastructure/Persistence/Entity/`:

1. Neue Migrationsklasse unter `migrations/VersionYYYYMMDDHHMMSS.php` anlegen.
2. Sowohl **MariaDB/MySQL** (Produktion/XAMPP) als auch **SQLite** (PHPUnit) explizit unterstuetzen:
   - Plattformweiche ueber `$isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;`.
   - Keine MySQL-spezifischen Klauseln (`AFTER ...`, `ENGINE = InnoDB`, `COLLATE`) im SQLite-Zweig.
   - `JSON` fuer MariaDB, `CLOB` fuer SQLite.
   - Defensive Pruefungen (`$schema->hasTable(...)`, `$schema->getTable(...)->hasColumn(...)`).
3. Mit `composer db-migrate-dry-run`, `composer check-all` (insbesondere `MigrationsSchemaSyncTest`) und lokal gegen XAMPP MariaDB via `composer db-migrate` verifizieren.

### Aktuelle Sicherheits-, Verschluesselungs-, Mobilitaets- & Index-Migrationen (Phase 29A, 29C & 29E)

- **`migrations/Version20270107100000.php` (Phase 29A, `S1-10`):** Verbreitert `mail_outbox.subject`, `shift_change_proposals.initiator_original_summary` und `shift_change_proposals.partner_original_summary` idempotent auf `LONGTEXT` (MariaDB/MySQL) bzw. `CLOB` (SQLite) inklusive vollstaendiger `down()`-Methode fuer die selektive AES-256-GCM-Feldverschluesselung (`v2:`). Nach dem Einspielen auf bestehenden Datenbanken empfiehlt sich `php bin/console app:security:encrypt-legacy-fields --dry-run` bzw. die Nachverschluesselung ueber CLI oder `/admin/system`.
- **`migrations/Version20270108100000.php` (Phase 29C, `S3-11`):** Fuegt der Tabelle `staff_transfers` idempotent (`hasTable`/`hasIndex`-Guards, inklusive plattformspezifischer `down()`-Methode) den eindeutigen Index `uniq_staff_transfers_source_staff` auf `(source_staff_id)` hinzu (synchronisiert mit `#[ORM\UniqueConstraint]` auf `StaffTransferEntity`). Verhindert konkurrierende doppelte Dauer-Versetzungen desselben Mitarbeitendendatensatzes sowohl auf MariaDB/MySQL als auch auf SQLite (`composer test-mariadb` 3/3 OK, `MigrationsSchemaSyncTest` OK).
- **`migrations/Version20270109100000.php` (Phase 29E, `S3-19`, `S3-20`):** Ergaenzt idempotent (`hasTable`/`hasIndex`-Guards, inklusive plattformspezifischer `down()`-Methode fuer SQLite und MariaDB/MySQL) die 5 fehlenden Composite-/Lookup-Indizes (synchronisiert 1:1 mit `#[ORM\Index]` auf den jeweiligen Entities; `uniq_staff_transfers_source_staff` aus `Version20270108100000.php` bleibt unveraendert):
  - `staff_members`: `idx_staff_members_staff_year (staff_id, planning_year)` (`StaffMemberEntity`)
  - `staff_transfers`: `idx_staff_transfers_target_staff (target_staff_id)` (`StaffTransferEntity`)
  - `app_user`: `idx_app_user_facility_linked_staff (facility_id, linked_staff_id)` (`UserEntity`)
  - `security_audit_logs`: `idx_audit_log_target (target_type, target_id)` und `idx_audit_log_actor_occurred (actor_user_id, occurred_at)` (`SecurityAuditLogEntity`)
  - Zusaetzlich hebt die Migration auf MariaDB/MySQL alle bestehenden `BASE TABLE`-Tabellen (ausser `doctrine_migration_versions`), deren Engine nicht `InnoDB` ist, per `ALTER TABLE ... ENGINE = InnoDB` an, damit Transaktionen und `FOR UPDATE`-Zeilensperren zuverlaessig greifen.
- **`migrations/Version20270110100000.php` (Phase 30B):** Erweitert die Tabelle `absence_requests` idempotent (`hasTable`/`hasColumn`/`hasIndex`-Guards, inklusive plattformspezifischer `down()`-Methode mit `__temp__`-Rebuild fuer SQLite) um die vier Spalten fuer Leitungs-Direkteintragungen und die Vier-Augen-Bestaetigung durch Mitarbeitende (`recorded_by_management` `TINYINT(1)`/`BOOLEAN DEFAULT 0 NOT NULL`, `employee_confirmation_status` `VARCHAR(32) DEFAULT 'not_required' NOT NULL`, `employee_confirmed_at` `DATETIME DEFAULT NULL`, `employee_confirmation_note` `LONGTEXT`/`CLOB DEFAULT NULL` mit `#[EncryptedField]`) sowie den Lookup-Index `idx_absence_request_emp_confirm` auf `(facility_id, staff_id, employee_confirmation_status)` (synchronisiert mit `AbsenceRequestEntity` und `AbsenceRequestsFieldEncryptionRotationParticipant`).
- **`migrations/Version20270111100000.php` (Phase 30D):** Erweitert die Tabelle `absence_quota_rules` idempotent (`hasTable`/`hasColumn`/`hasIndex`-Guards, inklusive plattformspezifischer `up()`/`down()`-Pfade fuer MariaDB/MySQL und SQLite mit `__temp__`-Rebuild) fuer die 3-stufige Kontingent-Hierarchie: `scope VARCHAR(24) DEFAULT 'legacy_combined' NOT NULL`, `target_area_id VARCHAR(36) DEFAULT NULL`, nullable `max_per_area`/`max_per_facility` (`INT DEFAULT NULL` / `INTEGER DEFAULT NULL`) sowie den Index `idx_absence_quota_facility_scope_area` auf `(facility_id, scope, target_area_id)`. Bestehende Regeln bleiben ohne Datenverlust als `legacy_combined` erhalten (synchronisiert mit `AbsenceQuotaRuleEntity` und `DoctrineAbsenceRequestsExportProvider`).
- **`migrations/Version20270112100000.php` (Phase 30G):** Dual MariaDB/MySQL + SQLite Migration mit idempotenten `hasTable()`-/`hasColumn()`-Guards und plattformspezifischen `up()`/`down()`-Pfaden: ergaenzt `facility.default_team_presence_filter VARCHAR(24) DEFAULT 'present_only' NOT NULL` (synchronisiert mit `FacilityEntity` und `FacilityDataExporter`) und erstellt die Tabelle `time_tracking_alert_acknowledgments` (`id VARCHAR(36)`, `facility_id VARCHAR(36)`, `alert_key VARCHAR(64)`, `acknowledged_by_user_id VARCHAR(36)`, `acknowledged_at_utc DATETIME`, Unique-Index `uniq_tt_alert_ack_facility_key` auf `(facility_id, alert_key)` und Index `idx_tt_alert_ack_facility` auf `(facility_id)`; `utf8mb4` auf MariaDB/MySQL, synchronisiert mit `TimeTrackingAlertAcknowledgmentEntity`).

### Multi-Plattform-Migrations-Hygiene in fruehen Migrationen (Phase 29E, `S3-20`)

- **Fehlender SQLite-Zweig in `migrations/Version20261213140000.php::down()`:** Ergaenzt um einen vollstaendigen `SQLitePlatform`-Zweig mit `DROP TABLE IF EXISTS` / `DROP INDEX IF EXISTS` sowie `hasTable()`-/`hasColumn()`-geprueften `ALTER TABLE ... DROP COLUMN`-Statements (ohne MySQL-spezifisches `DROP FOREIGN KEY` oder `DROP INDEX ... ON ...`).
- **Idempotenz- & `ENGINE = InnoDB`-Guards in den 10 fruehen Migrationen:** `Version20261213011135.php`, `Version20261213023000.php`, `Version20261213140000.php`, `Version20261213150000.php`, `Version20261213160000.php`, `Version20261213170000.php`, `Version20261213210000.php`, `Version20261213220000.php`, `Version20261213230000.php` und `Version20261214120000.php` wurden mit expliziten `ENGINE = InnoDB`-Definitionen fuer MariaDB/MySQL sowie `hasTable()`-/`hasColumn()`-/`hasIndex()`-Guards versehen, sodass frische MariaDB-Installationen und SQLite-Schema-Syncs durchgaengig deterministisch und wiederholbar durchlaufen (`composer test-mariadb` 3/3 OK, `MigrationsSchemaSyncTest` 1/1 OK / 278 Assertions).

---

## 5. GitHub Actions CI & FTPS-Deployment

### Continuous Integration (`.github/workflows/ci.yml`)

Bei jedem Push und Pull Request auf `main` laufen **vier parallele CI-Jobs** auf Ubuntu mit **PHP 8.3** und **Node 26**:

1. **`quality` (`PHP 8.3 & Vite Quality Gate`):**
   - Frontend: `npm run chk:biome` (`biome check --error-on-warnings .`, 0 Warnungen), `composer check-css-tokens`, `npm run typecheck`, `npm run test:unit` (`TypeScript Unit Tests (node --test)`), `npm run chk:unused`, `npm run build`
   - Backend & Tests: `composer validate --strict`, `composer check-deps`, `composer check-htaccess`, `composer lint-yaml`, `composer lint-twig`, `composer twig-cs-check`, `composer lint-container`, `composer cs-check`, `composer rector-check`, `composer analyse` (PHPStan Level 8, 0 Baseline, inkl. `phpstan/phpstan-deprecation-rules` & `shipmonk/dead-code-detector`), `composer deptrac`, `composer test`
2. **`mariadb-parity` (`MariaDB 10.11 Parity (Migrations & Smoke Suite)`):**
   - Startet einen `mariadb:10.11`-Service-Container (`MARIADB_ALLOW_EMPTY_ROOT_PASSWORD: "yes"`, Datenbank `dienstplan_zeiterfassung_tests`, Healthcheck via `healthcheck.sh --connect --innodb_initialized`).
   - Fuehrt `composer test-mariadb` mit `MARIADB_TEST_DATABASE_URL="mysql://root:@127.0.0.1:3306/dienstplan_zeiterfassung_tests?serverVersion=10.11-MariaDB&charset=utf8mb4"` aus (Migrationen, voller `doctrine:schema:validate` und kuratierte 5-Test-Smoke-Suite).
3. **`security-audit` (`Security Audits & Secret Scan (Gitleaks)`):**
   - Checkt die volle Git-Historie aus (`fetch-depth: 0`).
   - Fuehrt `composer audit --no-interaction` und `npm audit --audit-level=high` aus.
   - Laedt die Open-Source-CLI **Gitleaks `v8.24.2`** herunter, verifiziert das Archiv gegen `checksums.txt` per `sha256sum -c` und scannt das Repository mit `gitleaks detect --source . --no-banner --redact`.
4. **`e2e-playwright` (`Playwright E2E & WCAG 2.1 AA (Chromium)`):**
   - Installiert Composer- (mit Cache) und npm-Abhaengigkeiten (`npm ci`), baut die produktiven Vite-Assets (`npm run build`) und installiert ausschliesslich Chromium samt Systembibliotheken (`npx playwright install --with-deps chromium`).
   - Fuehrt `npm run test:e2e` gegen die isolierte `var/e2e/e2e.sqlite` aus.
   - Laedt bei Fehlschlag (`if: failure()`) per `actions/upload-artifact@v4` das Artefakt `playwright-report` (`playwright-report/` und `test-results/`, `retention-days: 7`) hoch.

### Release & FTPS-Deployment (`.github/workflows/release.yml`)

Ausgeloest manuell per `workflow_dispatch` (`release`-Trigger ist derzeit auskommentiert):

1. Fuehrt alle Frontend- und PHP-Qualitaetspruefungen erneut aus (inkl. `composer check-css-tokens`, `npm run test:unit` / `node --test`, `composer check-deps`, `deptrac`, `lint-twig`, `twig-cs-check`, `lint-yaml`, `lint-container`, `check-htaccess`).
2. Baut die produktiven Vite-Assets (`npm run build` -> `public/build/`).
3. Installiert Production-Vendor fuer PHP 8.3 ohne Dev-Abhaengigkeiten (`composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-scripts`) und `php bin/console assets:install public --env=prod`.
4. Uebertraegt die Anwendung per **FTPS** (`SamKirkland/FTP-Deploy-Action`, `dangerous-clean-slate: false`) auf den Zielserver. Bestehende `.env.prod.local`, `var/`, `data/` sowie Dev-/Test-/Skript-Dateien (`scripts/`, `docs/`, `.cache/`, `.env.test.local*`, `composer-dependency-analyser.php`, `infection.json5`, `GEMINI.md`, `deptrac.yaml`, `rector.php`, `playwright.config.ts`, `playwright-report/**`, `test-results/**` usw.) bleiben konsequent ausgeschlossen und unberuehrt.
5. **Post-Deploy-Migration:** Sind die GitHub Secrets `DEPLOY_MIGRATE_URL` und `DEPLOY_TOKEN` gesetzt, ruft der Workflow automatisch `POST /deploy/migrate` mit dem Header `X-Deploy-Token` auf, fuehrt alle ausstehenden Migrationen aus und leert den App-Cache. Als manueller Notfall-Fallback steht zusaetzlich `/deploy` im Browser zur Verfuegung.

### Reverse-Proxy-Konfiguration (`TRUSTED_PROXIES` & `trusted_headers`, Phase 29A `S1-12`)

- `config/packages/framework.yaml` akzeptiert als `trusted_headers` bewusst nur `['x-forwarded-for', 'x-forwarded-proto', 'x-forwarded-port']` - **`x-forwarded-host` ist entfernt**, damit Host-Header-Spoofing ausgeschlossen bleibt (massgeblich sind der kanonische `Host`-Header bzw. `DEFAULT_URI`).
- **Wichtiger Betriebshinweis zu `TRUSTED_PROXIES` (`.env` / `.env.prod.local`):** Trage in `TRUSTED_PROXIES` ausschliesslich die konkreten IP-Adressen oder CIDRs eines vorgeschalteten, Header-bereinigenden Reverse-Proxys ein (kommagetrennt). **Setze niemals `TRUSTED_PROXIES=REMOTE_ADDR`** auf direkt aus dem Internet erreichbarem Shared Webhosting oder VServern ohne sanitizing Reverse-Proxy, da Client-IP-basierte Rate-Limits (`/login`, `/kiosk`, `/setup/*`, `/cron/*`) sonst ueber gefaelschte `X-Forwarded-For`-Header umgangen werden koennen.

### Commit- & Stilkonventionen

- Commit-Messages folgen **Conventional Commits** (`feat(scope): ...`, `fix(scope): ...`, `refactor(scope): ...`, `docs(scope): ...`), geprueft durch Husky + Commitlint (`commitlint.config.cjs`), mit `[EN]`- und `[DE]`-Erklaerung im Body.
- In Code, Kommentaren, UI-Texten, Dokumentation und Commit-Messages ausschliesslich **ASCII-Bindestriche (`-`)** und **gerade Anfuehrungszeichen (`"` oder `'`)** verwenden.

---

**Zurueck:** [04 - Frontend, Styling & CSP](04-frontend-styling-und-csp.md) | **Weiter:** [06 - Qualitaetspruefungen & Check-Skripte](06-qualitaetspruefungen-und-check-skripte.md) | **Startseite:** [Dokumentations-Uebersicht](../README.md)
