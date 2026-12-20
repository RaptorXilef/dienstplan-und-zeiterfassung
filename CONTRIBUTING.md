# Contributing to Dienstplan & Zeiterfassung

Vielen Dank, dass du helfen moechtest, dieses Projekt weiterzuentwickeln.
Um die hohe Wartbarkeit, Testabdeckung und Code-Qualitaet zu erhalten, befolge bitte diesen Workflow:

## Development Setup

1. Klone das Repository lokal.
2. Stelle sicher, dass PHP (ab 8.3, Ziel-Plattform ist 8.3 fuer den Server), Composer und Node.js (ab 20 LTS / 26) installiert sind.
3. Installiere die Backend-Abhaengigkeiten:
  - `composer install`
4. Installiere die Frontend- und Workflow-Tools:
  - `npm install`
5. Erstelle bei Bedarf eine lokale `.env.local` fuer eigene Datenbank-Einstellungen (wird nicht committet).

## Coding Standards & Qualitaets-Gates

### Zentraler Komplett-Check (empfohlen vor jedem Commit)

- Alle Frontend- und Backend-Pruefungen (Biome, TypeScript, Knip, Vite-Build, Composer, `.htaccess`, Symfony-Linter, Doctrine-Mapping, PHPStan, Deptrac, PHP-CS-Fixer, Rector, ParaTest) gesammelt ausfuehren:
  - `composer check-all`
- Schnelle Zwischenpruefung ohne Vite-Build und ParaTest:
  - `composer check-fast`
- Automatisches Formatieren / Fixen (Rector, PHP-CS-Fixer, Biome):
  - `composer fix-all`

### Backend (PHP / Symfony 7.4 LTS)

- Strikte Typisierung in jeder PHP-Datei (`declare(strict_types=1);`).
- Formatierung nach Symfony-Standard mit PHP-CS-Fixer:
  - Pruefen: `composer cs-check`
  - Automatisch fixen: `composer cs-fix`
- Statische Analyse mit PHPStan (Level 6+, `src/` und `tests/`):
  - `composer analyse`
- Architektur-Grenzen pruefen (VSA/DDD):
  - `composer deptrac`
- Automatisierte Tests mit PHPUnit / ParaTest:
  - `composer test-8` (bzw. `composer test`)

### Frontend (TypeScript / CSS / Vite)

- Striktes TypeScript unter `assets/` (`erasableSyntaxOnly: true`, kein `any`).
- Formatierung und Linting mit Biome:
  - Pruefen: `npm run chk:biome`
  - Automatisch fixen: `npm run fix:biome`
- Typpruefung, Dead-Code-Check und Build:
  - `npm run typecheck`
  - `npm run chk:unused`
  - `npm run build`

## Architektur-Leitlinien

- Halte Loesungen einfach (KISS) und strukturiere neue Funktionen als Vertical Slices (VSA).
- Kapsle komplexe Fachregeln (Dienstzeiten, Pausen, Salden) als testbare Domaenenlogik (DDD) unabhaengig von Controller und Datenbank.
- Jede Aenderung an Fachlogik oder Export-/Import-Formaten benoetigt passende PHPUnit-Tests.

## Commits (Husky & Conventional Commits)

Dieses Projekt nutzt zwingend **Conventional Commits**. Husky prueft Commit-Messages automatisch.

**Erlaubte Typen:**
`feat`, `fix`, `security`, `perf`, `refactor`, `build`, `ci`, `style`, `test`, `docs`, `chore`, `revert`.

- Gueltiges Beispiel: `feat(shift-planning): add weekly shift conflict check`
- Ungueltiges Beispiel: `schichtplan angepasst`

## Mitwirkenden-Lizenzvereinbarung (CLA)

Da dieses Projekt dual-lizenziert ist, muessen alle Mitwirkenden das [Contributor License Agreement (CLA.md)](./CLA.md) akzeptieren.

**Pflicht:** Fuege in die Beschreibung deines Pull Requests zwingend den exakten Satz **"I accept the CLA"** ein.
