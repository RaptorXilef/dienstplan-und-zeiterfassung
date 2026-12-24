# Phase 18: QA Wave 2 & Wave 3 - Browser-, Barrierefreiheits- & Backend-Haertung

Diese Phase baut auf den in **Phase 17B-QA (Welle 1)** eingefuehrten statischen Guardrails, Dependency-Analysen, MariaDB-Paritaetstests und CI-Security-Audits auf. Sie startet bewusst **nach Abschluss von Phase 17E** (sobald Einstellungs-Redesign, Wochenplan-Redesign und Dark Mode stabil stehen), damit Browser-, WCAG-Kontrast- und E2E-Tests nicht waehrend laufender UI-Umbauten doppelt gepflegt werden muessen.

## Geplante Meilensteine

- [ ] **Phase 18A (Welle 2A - TS Unit Tests):** Native `node --test`-Unit-Tests fuer reine TypeScript-Logik ohne zusaetzliche npm-Testframeworks
- [ ] **Phase 18B (Welle 2B - Playwright & Accessibility):** Schlanke Chromium-E2E-Smoke-Suite inkl. `@axe-core/playwright` WCAG-AA-Checks (Light Mode & Dark Mode) und echter Browser-CSP-Verifikation
- [ ] **Phase 18C (Welle 3 - Backend Hardening & Pre-1.0 Polish):** PHPStan-Deprecation- & Dead-Code-Regeln, schrittweises Level-Upgrade `6 -> 7 -> 8` (0 Baseline), Doctrine-N+1-Assertions, Domain-Coverage `>= 90 %` und On-Demand-Mutation-Testing

---

## Detailplan

### Phase 18A: Welle 2A - Native TypeScript Unit Tests (`node --test`)

- **Ziel:** Deterministische Absicherung reiner clientseitiger Berechnungs- und Zustandslogik ohne neue Abhaengigkeiten (0 extra npm-Testframeworks wie Vitest oder Jest).
- **Kandidaten-Module:**
  - `assets/session/idle-timeout.ts`: Clock-Skew-Kompensation (`clockOffsetMs`), Formatierung `MM:SS`, Warning-/Critical-Zustaende, Throttle-Intervall-Berechnung (`5-15 s`) und Multi-Tab-Merge-Logik (`expiresAtMs`-Monotonie).
  - `assets/time-tracking/clock-ui.ts`: Live-Brutto-/Pausen-/Netto-/Mehrzeit-Fortschreibung, Nachtschicht-Ende-Folgetag-Synchronisierung und Block-3+-Zeilenlogik.
  - `assets/avatar-cropper.ts`: Zuschnitt-/Zoom-Begrenzungen (`100-400 %`), Koordinaten-Clamping sowie reine Binaer-Parsing-Hilfsfunktionen fuer ICO/SVG-Vorpruefung.
  - `assets/absence-requests/requests-ui.ts`: Datumsbereichs-Auswahlzustande (1. Klick / 2. Klick / 3. Klick), Doppelantrags-Sperre (`data-has-occupied-absence`), Titelaufloesung und Karenztag-Limit-Guard.
- **Architektur & Integration:**
  - Reine Logik bei Bedarf in testbare Pure-Helper-Funktionen ohne direkte DOM-Seiteneffekte herausziehen (KISS).
  - Ausfuehrung direkt mit der vorhandenen Node-Laufzeit (`node --test`; bereits in `docs/antigravity-terminal-rules.md` freigegeben).
  - Aufnahme als fester Schritt in `scripts/check-all.php` (`composer check-all`) und `.github/workflows/ci.yml`.

### Phase 18B: Welle 2B - Playwright Chromium Smoke Suite & Accessibility (`@axe-core/playwright`)

- **Ziel:** Schlanke, stabile End-to-End-Verifikation im echten Chromium-Browser inklusive realer CSP-Pruefung und WCAG-2.1-AA-Pruefung in **beiden** Farbschemata.
- **Umfang (bewusst kompakt: 8-10 E2E-Smoke-Tests):**
  1. Login-Flow (Anmeldung, Weiterleitung auf rollenspezifisches Dashboard, sauberer Logout).
  2. Idle-Timeout-Countdown & Multi-Tab-Synchronisation (inkl. nicht abweisbarem `#idle-timeout-warning-dialog`).
  3. Kiosk-Flow (`/kiosk/{facilityId}` -> PIN-Login -> `/kiosk/{facilityId}/punch`, Hard-Firewall ohne externe App-Links).
  4. Mobile `360px` Zero-Overflow-Pruefung (App Shell, Slide-Over-Drawer, Stempeluhr, Antrags-Hub, Wochenplan/Mein Dienstplan).
  5. Echte Browser-CSP-Verifikation (`securitypolicyviolation`-Listener & Konsolenfehler-Check: 0 Verstoesse bei `script-src 'self'`, `style-src 'self'`, `img-src 'self'`).
  6. `@axe-core/playwright` WCAG-AA-Kontrast- und ARIA-Checks sowohl im **Light Mode** als auch im **Dark Mode** (ab Phase 17E) auf den wichtigsten Ansichten.
- **Einbindung:**
  - Eigenes NPM-Skript `npm run test:e2e` und separater CI-Job in `.github/workflows/ci.yml`.
  - Bewusst **ausserhalb** des schnellen lokalen `composer check-all`-Sammelbefehls, damit der taegliche Entwicklungszyklus schlank bleibt.

### Phase 18C: Welle 3 - Backend Hardening & Pre-1.0 Polish

- **Statische Analyse & Code-Qualitaet:**
  - `phpstan/phpstan-deprecation-rules` einbinden, um veraltete Symfony-/Doctrine-/PHP-APIs fruehzeitig vor Minor-/Major-Upgrades abzufangen.
  - `shipmonk/dead-code-detector` pruefen und gezielt fuer verwaiste Klassen/Methoden einsetzen.
  - Schrittweises PHPStan-Upgrade von **Level 6 -> Level 7 -> Level 8** bei weiterhin strikt leerer `phpstan-baseline.neon` (0 Baseline).
- **Performance & Datenbank-Guardrails:**
  - Doctrine-Query-Count-Assertions (Schutz gegen N+1-Abfragen) auf den drei kritischsten Lese-Workflows:
    - Wochenplan-Matrix (`week schedule`)
    - Sammel-Zeiterfassung (`bulk timesheet`)
    - Jahreszusammenfassung (`annual summary`)
- **Testtiefe & Mutations-Tests:**
  - Testabdeckungsziel fuer alle `Domain/`-Schichten: **`>= 90 %`** (gemessen ueber `composer test-coverage`).
  - On-Demand Mutation-Testing mit `infection/infection` (nicht Teil des schnellen `check-all`) auf den rechenkritischen Domaenen `src/ShiftPlanning/Domain/` und `src/TimeTracking/Domain/`.

---

## Umsetzungsprotokoll (append-only)
