# Antigravity Terminal-Regeln (Allow- & Deny-List)

Diese Datei dokumentiert die konfigurierten Terminal-Berechtigungen in Antigravity (`Settings -> Agent -> Terminal commands`).

## Setup-Hinweis

- **Modus:** `Request Review` (oder `Default`) verwenden - niemals `Auto / Turbo`.
- **Doppelpunkt-Workaround:** Antigravity nutzt `regex:` selbst als Trennzeichen. Zusaetzliche Doppelpunkte innerhalb einer `regex:`-Regel werden durch einen Punkt `.` ersetzt (z. B. `fix.biome` statt `fix:biome` oder `test.unit` statt `test:unit` fuer `npm run test:unit`), damit der Parser zuverlaessig matcht.
- **Direkte Test-Ausfuehrung:** Sowohl `npm run test:unit` (ueber `test.unit`), `npm run test:e2e` (ueber `test.e2e`) in der `regex:npm`-Regel als auch direkte `node --test`-Aufrufe sind explizit freigegeben.
- **Phasen-Runner (`composer verify-phase`):** Ueber `verify-phase` in der `regex:composer`-Regel und `verify-[a-z0-9-]+\.php` in der `regex:php scripts`-Regel freigegeben. Fuehrt `composer check-all`, `composer test-coverage-domain` und `npm run test:e2e` sowie bedingt `composer test-mariadb` (`migrations/` oder `Infrastructure/Persistence/`) und `composer test-mutation-diff` (`infection.json5`-Scope) aus; Optionen: `--with-mariadb`, `--with-mutation`, `--skip-e2e`. Kompaktes Fehler-Handover landet in `var/log/verify-phase-failures.log`.
- **Auto-Fix-Runner (`composer fix`):** Ueber `fix` in der `regex:composer`-Regel und `fix-[a-z0-9-]+\.php` in der `regex:php scripts`-Regel freigegeben. Fuehrt im Standardmodus nur geaenderte/ungetrackte Dateien in der Reihenfolge Rector -> PHP-CS-Fixer -> Twig CS Fixer -> Biome (mit `XDEBUG_MODE=off`) aus; Optionen: `--all` (Basis von `composer fix-all`), `--no-rector`, `--with-twig`, `--help`.
- Nach Aenderungen an den Allow-/Deny-Regeln in den Antigravity-Settings einmal `Strg + Shift + P` -> **Developer: Reload Window** ausfuehren, damit die aktualisierte Allowlist sofort aktiv wird.

---

## Allow specific terminal commands

Jede Zeile einzeln in das **Allow**-Feld eintragen:

```text
node -v
npm run dev
regex:composer cache-clear(\s+.*)?
regex:composer db-migrate(\s+.*)?
regex:composer (analyse|audit|check-[a-z0-9-]+|db-migrate-[a-z0-9-]+|deptrac|fix|fix-[a-z0-9-]+|lint-[a-z0-9-]+|[a-z0-9-]+-(check|fix)|show|test|test-[a-z0-9-]+|validate|verify-phase|update --lock --no-interaction)(\s+.*)?
regex:(php\s+)?bin[/\\](phpunit|paratest)(\s+.*)?
regex:(php\s+)?vendor[/\\]bin[/\\](phpunit|paratest)(\s+.*)?
regex:php(\s+-d\s+[a-zA-Z0-9_.-]+=[^\s;|&`<>()$"']+)+\s+(vendor[/\\])?bin[/\\](phpunit|paratest)(\s+.*)?
regex:(php\s+)?bin[/\\]console (about|cache.clear|debug.[a-z0-9.-]+|lint.[a-z0-9.-]+)(\s+.*)?
regex:(php\s+)?(vendor[/\\])?bin[/\\]composer-dependency-analyser(\s+.*)?
regex:php scripts[/\\](check|fix|verify)-[a-z0-9-]+\.php(\s+.*)?
regex:php -(l|m|v|i)(\s+.*)?
regex:npm (test|run (build|build.[a-z0-9-]+|chk.[a-z0-9-]+|fix|fix.[a-z0-9-]+|test|test.unit|test.e2e|test.[a-z0-9-]+|typecheck|typecheck.[a-z0-9-]+))(\s+.*)?

regex:node(\s+--throw-deprecation)?\s+--test(\s+.*)?
regex:npx tsc(\s+--ignoreConfig)?(\s+--noEmit|\s+-p\s+tsconfig\.(strict|renderer)\.json)(\s+.*)?
regex:npx biome check(\s+--write|\s+--apply)?(\s+.*)?
regex:git (diff|grep|log|ls-files|show|status)(\s+.*)?
regex:(rg|Get-ChildItem|Get-Content|Select-Object|Select-String|Test-Path)(\s+.*)?
```

## Allow Dateizugriffe

```text
.cache\antigravity\**
C:\xampp\htdocs\dienstplan-und-zeiterfassung\.cache\antigravity\**
```

### Temporaere Regeln (bei Bedarf wieder entfernen)

```text
`npm run dev` (blockierender Dev-Server)
`regex:composer cache-clear(\s+.*)?`
`regex:composer db-migrate(\s+.*)?`
```

---

## DENY specific terminal commands

Diese Befehle bleiben dauerhaft gesperrt bzw. erzwingen immer eine manuelle Bestaetigung:

```text
choco
Remove-Item
Start-Process
winget
```
