# 05 - Entwicklung, Tests, Migrationen & Deployment

Dieses Kapitel dokumentiert das lokale Entwicklungs-Setup, alle Composer- und NPM-Skripte, die Testarchitektur, Regeln fuer Multi-Plattform-Migrationen sowie die CI- und IONOS-Release-Pipeline. Fuer die reine Inbetriebnahme ohne Entwickler-Tooling siehe zusaetzlich [Installation & Setup](../setup-und-installation.md) und [IONOS Go-Live-Checkliste](../go-live-ionos.md).

---

## 1. Lokales Setup (XAMPP / PHP 8.3 Target)

### Voraussetzungen

- **PHP:** Lokale Entwicklung laeuft auf PHP `8.3+` (u. a. PHP `8.6` unter XAMPP); `composer.json` erzwingt ueber `"platform": { "php": "8.3.0" }` strikte PHP-8.3-Kompatibilitaet fuer IONOS Shared Hosting. Benoetigte Extensions: `ctype`, `gd`, `iconv`, `intl`, `mbstring`, `openssl`, `pdo_mysql`, `pdo_sqlite`, `zip`.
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

| Befehl                        | Funktion                                                                                                                                                                             |
| :---------------------------- | :----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `composer check-all`          | Zentrale Sammelpruefung (`scripts/check-all.php`): fuehrt alle Frontend- und Backend-Checks sowie ParaTest (8 Prozesse) ohne Frueh-Abbruch aus; Voll-Log in `var/log/check-all.log`. |
| `composer check-fast`         | Schneller Sammel-Check ohne Vite-Build und ParaTest fuer kurze Lint-/Typ-Zwischenpruefungen.                                                                                         |
| `composer check-backend`      | Fuehrt ausschliesslich alle Backend-Checks (Composer, `.htaccess`, Symfony, Doctrine, PHPStan, Deptrac, CS-Fixer, Rector, ParaTest) gesammelt aus.                                   |
| `composer check-htaccess`     | Statische Pruefung aller `.htaccess`-Dateien (`scripts/check-htaccess.php`: BOM, CRLF, Block-Tags, `php_flag`/`php_value`, Regexes & Flags).                                         |
| `composer fix-all`            | Fuehrt bewusst `rector-fix`, `cs-fix` und `npm run fix:biome` nacheinander aus (niemals automatisch in `check-all`; danach PHP-8.3-Kompatibilitaet pruefen).                         |
| `composer rector-check`       | Prueft automatisierte PHP-8.3-/Symfony-7.4-/Doctrine-Modernisierungen im Dry-Run gegen `rector.php`.                                                                                 |
| `composer rector-fix`         | Wendet sichere Rector-Modernisierungen in `src/` und `tests/` an (nur nach Pruefung der Diffs).                                                                                      |
| `composer cs-fix`             | Formatiert PHP-Code automatisch nach `.php-cs-fixer.dist.php`.                                                                                                                       |
| `composer cs-check`           | Prueft PHP-Code-Stil im Dry-Run mit Diff (CI-Check).                                                                                                                                 |
| `composer analyse`            | Statische Analyse mit **PHPStan** auf `src/` und `tests/` (`phpstan.dist.neon` inkl. Doctrine-, Symfony-, PHPUnit- und Disallowed-Calls-Extension).                                  |
| `composer deptrac`            | Prueft alle VSA- und DDD-Layer-Grenzen gegen `deptrac.yaml`.                                                                                                                         |
| `composer lint-twig`          | Prueft alle Twig-Templates unter `templates/` auf Syntax-, Filterfehler und Deprecations (`--show-deprecations`).                                                                    |
| `composer lint-yaml`          | Prueft alle YAML-Dateien unter `config/` sowie `deptrac.yaml` inkl. Symfony-Tags (`--parse-tags`).                                                                                   |
| `composer lint-container`     | Prueft die vollstaendige Symfony DI-Container-Konfiguration.                                                                                                                         |
| `composer test`               | Fuehrt die vollstaendige **PHPUnit 12**-Testsuite parallel ueber **ParaTest** (`bin/paratest --processes=4 --no-coverage`, `XDEBUG_MODE=off`) aus (auch im CI).                      |
| `composer test-8`             | Paralleler ParaTest-Lauf mit 8 Prozessen (`bin/paratest --processes=8 --no-coverage`, `XDEBUG_MODE=off`) fuer die lokale Entwicklung.                                                |
| `composer test-single`        | Klassischer Einzelprozess-Lauf mit PHPUnit 12 (`bin/phpunit --no-coverage`, `XDEBUG_MODE=off`) fuer gezieltes Debugging oder einzelne Testdateien.                                   |
| `composer test-debug`         | Einzelprozess-PHPUnit mit aktiviertem Xdebug (`XDEBUG_MODE=debug`, `--order-by=defects --stop-on-defect`) fuer IDE-Breakpoints.                                                      |
| `composer test-coverage`      | Paralleler ParaTest-Coverage-Lauf mit Xdebug (`XDEBUG_MODE=coverage`, `bin/paratest --processes=12`) fuer lokale Coverage-Analysen (bei Bedarf).                                     |
| `composer db-migrate`         | Fuehrt alle offenen Doctrine-Migrationen nicht-interaktiv aus (`--no-interaction`).                                                                                                  |
| `composer db-migrate-dry-run` | Zeigt auszufuehrende Migrations-SQLs ohne Aenderungen an der DB (`--dry-run --no-interaction`).                                                                                      |
| `composer db-migrate-status`  | Zeigt aktuellen Migrationsstatus und offene Migrationen.                                                                                                                             |
| `composer cache-clear`        | Leert den Symfony-Cache (`php bin/console cache:clear`).                                                                                                                             |

### NPM-Skripte (`package.json`)

| Befehl                 | Funktion                                                                          |
| :--------------------- | :-------------------------------------------------------------------------------- |
| `npm run dev`          | Startet den Vite 8 Dev-Server mit HMR.                                            |
| `npm run build`        | Baut Production-Assets nach `public/build/`.                                      |
| `npm run preview`      | Lokale Vorschau des Vite-Builds.                                                  |
| `npm run fix:biome`    | Formatiert und korrigiert Frontend-Dateien mit Biome.                             |
| `npm run chk:biome`    | Prueft Formatierung und Linter-Regeln (`biome.json`).                             |
| `npm run typecheck`    | Fuehrt strikte TypeScript-Pruefung (`tsc --noEmit --pretty false`) aus.           |
| `npm run chk:unused`   | Sucht ungenutzten Frontend-Code und ungenutzte Abhaengigkeiten (`knip`).          |
| `npm run chk:frontend` | Fuehrt alle Frontend-Checks (Biome, TypeScript, Knip, Vite-Build) gebuendelt aus. |
| `npm run release`      | Erstellt Releases inkl. Changelog ueber `release-it` und Conventional Commits.    |

### Verpflichtende Qualitaetssicherung vor jedem Commit

Fuer die taegliche Arbeit (und limit-optimiert fuer Antigravity) genuegt standardmaessig **ein einziger Sammelaufruf**:

1. Optional vorab bei Formatierungs-/Refactoring-Bedarf: `composer fix-all` (Diffs auf PHP-8.3-Kompatibilitaet pruefen)
2. Vollstaendiges Quality Gate: `composer check-all` (bricht bei Fehlern nicht ab, zeigt alle Fehler kompakt gebuendelt und schreibt das volle Log nach `var/log/check-all.log`)
3. Fuer schnelle Zwischenpruefungen ohne Vite-Build/ParaTest: `composer check-fast`
4. Zum Abschluss bei lokalen DB-/Code-Updates: `composer db-migrate` und `composer cache-clear`
5. Vor Releases oder nach `composer update`: `composer check-all -- --audit`

### Rector-Sicherheitskonfiguration (`rector.php`)

Rector (`rector/rector ^2.9`) ist in `rector.php` bewusst defensiv fuer **PHP 8.3 (IONOS-Zielumgebung)**, **Symfony 7.4 LTS**, **Doctrine ORM 3.3+** und **Deptrac** konfiguriert:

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

- **`tests/Unit/`:**
  - Testet alle reinen Domain-Klassen (`BreakCalculatorTest`, `AbsenceCodeCatalogTest`, `DailyWorkTimeCalculatorTest`, `WeeklyBalanceCalculatorTest`, `AutoScheduleSolverTest`, `CoverageIntervalSplitterTest`, `BillingTimeChoiceEvaluatorTest`, `ManagementAlertEvaluatorTest`, `PunchStateMachineTest`, `AbsenceQuotaEvaluatorTest`, `SecurityHeadersPolicyTest`, `TotpServiceTest`, `FictionalEmailGuardTest`, `MailConfigurationResolverTest`, `ExportPasswordPolicyTest`, `EncryptedZipArchiveBuilderTest` u. v. m.) vollstaendig isoliert ohne Datenbank.
- **`tests/Functional/`:**
  - Baut auf `tests/Functional/DatabaseWebTestCase.php` auf, die fuer jeden Test ueber Doctrines `SchemaTool` ein sauberes SQLite-Testschema erstellt und echte HTTP-Requests ueber `KernelBrowser` durchfuehrt.
  - Deckt saemtliche Workflows und Zugriffsgrenzen ab (RBAC/Access-Control pro Slice, `ThreeTierTimeTrackingWorkflowTest`, `KioskLoginAndAvatarWorkflowTest`, `MailConfigurationWorkflowTest`, `MailWorkflowsAndPasswordResetTest`, `FacilityEncryptedExportWorkflowTest`, `BrowserSetupWorkflowTest`, `DeployMigrationEndpointTest`, `SystemMaintenanceWorkflowTest`).
- **Wichtige Querschnitts-Tests:**
  - `MigrationsSchemaSyncTest`: Fuehrt alle Migrationen auf einer leeren DB aus und prueft die vollstaendige Deckungsgleichheit mit den Doctrine-Entity-Metadaten.
  - `SecurityHardeningTest`: Verifiziert CSP-Header, HSTS, `Cache-Control: no-store`, CSRF-Schutz, Session-Idle-Timeout, Kiosk-Isolation und fehlende Inline-Handler.
  - `FacilitySubnavConsistencyTest`: Stellt konsistente Einrichtungs-Navigation je Rolle sicher.
- **Test-Hilfsklassen (`tests/Support/`):**
  - `MutableClock`: Implementiert `ClockInterface` fuer deterministische Zeit-, Pausen-, TTL- und Idle-Timeout-Tests.
  - `CapturingMailSender`: Faengt ausgehende E-Mails im Test ohne echten SMTP-/API-Netzwerkverkehr ab.
  - `SoftwareWebAuthnAuthenticator`: Simuliert kryptografisch gueltige WebAuthn-Passkey-Registrierungen und -Assertions in Funktionaltests.

### Parallele Testausfuehrung mit ParaTest & Worker-Isolation (`TEST_TOKEN`)

Um die ueber 1.100 PHPUnit-Tests lokal unter Windows/Linux sowie in GitHub Actions deutlich schneller und dennoch 100 % deterministisch auszufuehren, ist **`brianium/paratest`** als reine Dev-Abhaengigkeit (`require-dev`, kein Einfluss auf produktive IONOS-`--no-dev`-Deployments) integriert:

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
  - **SQLite-Datenbank pro Worker (`.env.test` & `config/packages/doctrine.yaml`):** `.env.test` setzt `DATABASE_URL="sqlite:///%kernel.cache_dir%/data_test.db"`. Da DoctrineBundle `dbname_suffix` nur auf `dbname` (MySQL/PostgreSQL), nicht aber auf SQLite-`path`-Parameter anwendet, stellt die Ablage im isolierten `%kernel.cache_dir%` sicher, dass jeder Worker eine eigene SQLite-Datei (`var/cache/test_w<token>/data_test.db`) nutzt. Damit laufen `DatabaseWebTestCase`, `MigrationsSchemaSyncTest`, `BrowserSetupWorkflowTest` und `DeployMigrationEndpointTest` konfliktfrei parallel. `dbname_suffix: '_test%env(default::TEST_TOKEN)%'` bleibt fuer optionale MySQL-/PostgreSQL-Testdatenbanken zusaetzlich aktiv.
  - **Cache-Prefix-Seed (`config/packages/cache.yaml`):** Unter `when@test` setzt `prefix_seed: 'dienstplan_%kernel.cache_dir%'` einen zusaetzlichen worker-eindeutigen Praefix fuer Cache-Schluessel.
  - **Test-Logs (`config/packages/monolog.yaml`):** Unter `when@test` schreibt jeder Worker in seine eigene Logdatei (`%kernel.logs_dir%/%kernel.environment%%env(default::TEST_TOKEN)%.log`), um Dateisperrkonflikte unter Windows auszuschliessen.
  - **PHPUnit-Cache (`phpunit.dist.xml`):** `cacheDirectory=".phpunit.cache"` beschleunigt wiederholte Laeufe und statische Coverage-Analysen; langsames `branchCoverage` / `pathCoverage` bleibt deaktiviert. Alle erzeugten Worker-Verzeichnisse und SQLite-Dateien liegen unter `var/` bzw. `.phpunit.cache/` (in `.gitignore`).
- **Performance-Tipp fuer Windows (Microsoft Defender Ausschluesse):**
  - Waehrend paralleler ParaTest-Laeufe erzeugen die Worker viele kleine SQLite-, Twig- und Cache-Dateien. Das Hinzufuegen von Ausschlussen im **Microsoft Defender Antivirus** fuer das Projektverzeichnis (mindestens `var/cache/`, `vendor/` und `.phpunit.cache/`) sowie die XAMPP-`php.exe` reduziert I/O-Wartezeiten unter Windows deutlich.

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

---

## 5. GitHub Actions CI & IONOS-Deployment

### Continuous Integration (`.github/workflows/ci.yml`)

Bei jedem Push und Pull Request auf `main` laeuft das vollstaendige Quality Gate auf Ubuntu mit **PHP 8.3** und **Node 26**:

- `composer validate --strict`, `composer check-htaccess`, `composer lint-yaml`, `composer lint-twig`, `composer lint-container`, `composer cs-check`, `composer rector-check`, `composer analyse`, `composer deptrac`, `composer test`
- `npm run chk:biome`, `npm run typecheck`, `npm run chk:unused`, `npm run build`

### Release & IONOS FTPS-Deployment (`.github/workflows/release.yml`)

Ausgeloest bei einem veroeffentlichten GitHub Release oder manuell per `workflow_dispatch`:

1. Fuehrt alle PHP- und Frontend-Qualitaetspruefungen erneut aus (inkl. `deptrac`, `lint-twig`, `lint-yaml`, `lint-container`, `check-htaccess`).
2. Baut die produktiven Vite-Assets (`npm run build` -> `public/build/`).
3. Installiert Production-Vendor fuer PHP 8.3 ohne Dev-Abhaengigkeiten (`composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-scripts`) und `php bin/console assets:install public --env=prod`.
4. Uebertraegt die Anwendung per **FTPS** (`SamKirkland/FTP-Deploy-Action`, `dangerous-clean-slate: false`) auf IONOS. Bestehende `.env.prod.local`, `var/`, `data/` sowie Dev-/Test-/Skript-Dateien (`scripts/`, `docs/`, `.cache/`, `GEMINI.md`, `deptrac.yaml`, `rector.php` usw.) bleiben konsequent ausgeschlossen und unberuehrt.
5. **Post-Deploy-Migration:** Sind die GitHub Secrets `DEPLOY_MIGRATE_URL` und `DEPLOY_TOKEN` gesetzt, ruft der Workflow automatisch `POST /deploy/migrate` mit dem Header `X-Deploy-Token` auf, fuehrt alle ausstehenden Migrationen aus und leert den App-Cache. Als manueller Notfall-Fallback steht zusaetzlich `/deploy` im Browser zur Verfuegung.

### Commit- & Stilkonventionen

- Commit-Messages folgen **Conventional Commits** (`feat(scope): ...`, `fix(scope): ...`, `refactor(scope): ...`, `docs(scope): ...`), geprueft durch Husky + Commitlint (`commitlint.config.cjs`), mit `[EN]`- und `[DE]`-Erklaerung im Body.
- In Code, Kommentaren, UI-Texten, Dokumentation und Commit-Messages ausschliesslich **ASCII-Bindestriche (`-`)** und **gerade Anfuehrungszeichen (`"` oder `'`)** verwenden.

---

**Zurueck:** [04 - Frontend, Styling & CSP](04-frontend-styling-und-csp.md) | **Startseite:** [Dokumentations-Uebersicht](../README.md)
