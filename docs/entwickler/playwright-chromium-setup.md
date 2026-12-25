# Playwright & Chromium: Installation, Update und Deinstallation

Diese Anleitung beschreibt Einrichtung, Aktualisierung und rueckstandsfreie Entfernung von **Playwright** (`@playwright/test`), **`@axe-core/playwright`** (WCAG-AA-Kontrast- und ARIA-Pruefung) sowie dem zugehoerigen **Chromium-Testbrowser** fuer Phase 18B (Browser-E2E- und Dark-Mode-Tests).

## Wichtige Grundlagen

- **Speicherort ausserhalb des Repositories:** Der heruntergeladene Chromium-Browser (~150-200 MB) liegt **nicht** im Projektordner und **nicht** in Git, sondern im zentralen Benutzer-Cache des Betriebssystems:
  - **Windows:** `%LOCALAPPDATA%\ms-playwright` (z. B. `C:\Users\<Benutzername>\AppData\Local\ms-playwright`)
  - **Linux:** `~/.cache/ms-playwright`
  - **macOS:** `~/Library/Caches/ms-playwright`
- **Kein Einfluss auf den Zielserver:** Weder `node_modules/` noch der lokale Browser-Cache werden per FTPS auf Webhosting oder VServer uebertragen.
- **Nur Chromium noetig:** Fuer die geplante Smoke- und Barrierefreiheits-Suite wird bewusst nur `chromium` installiert (kein Firefox/WebKit noetig -> spart Speicherplatz und CI-Laufzeit).
- **Versionen sind gekoppelt:** Jede `@playwright/test`-Version erwartet eine exakt passende Chromium-Revision. Nach einem Update von `@playwright/test` muss daher immer erneut `npx playwright install chromium` ausgefuehrt werden.

---

## 1. Erstinstallation

### A) Lokal unter Windows (PowerShell / Terminal im Projektstamm)

1. Dev-Pakete installieren (aktualisiert `package.json` und `package-lock.json`):

```powershell
npm install -D @playwright/test @axe-core/playwright
```

2. Optional vorab pruefen, welche Revision und welcher Zielpfad genutzt werden (laedt noch nichts herunter):

```powershell
npx playwright install --dry-run chromium
```

3. Chromium-Testbrowser herunterladen:

```powershell
npx playwright install chromium
```

4. Installation kurz pruefen:

```powershell
npx playwright --version
```

### B) Linux / Ubuntu (z. B. GitHub Actions CI oder Linux-Dev-Rechner)

Unter Linux benoetigt Chromium zusaetzliche Systembibliotheken. Dort wird der Browser inklusive OS-Abhaengigkeiten ueber `--with-deps` installiert:

```bash
npm ci
npx playwright install --with-deps chromium
```

---

## 2. Update (Playwright & Chromium aktualisieren)

Wenn `@playwright/test` (z. B. manuell oder per Dependabot-PR) auf eine neuere Version angehoben wird:

1. Pakete auf den neuesten Stand bringen (oder nach einem `git pull` zuerst `npm ci` ausfuehren):

```powershell
npm install -D @playwright/test@latest @axe-core/playwright@latest
```

2. Passende neue Chromium-Revision laden:

```powershell
npx playwright install chromium
```

3. **Alte Browser-Revisionen bereinigen (Speicherplatz freigeben):**
   Playwright laesst aeltere Revisionen im Cache liegen, falls andere Projekte diese noch nutzen. Um alle veralteten Browser-Ordner auf dem Rechner sauber aufzuraeumen und nur die aktuelle Chromium-Version zu behalten:

```powershell
npx playwright uninstall --all
npx playwright install chromium
```

---

## 3. Deinstallation (Browser und/oder Pakete entfernen)

### A) Nur den Chromium-Browser dieser Projektversion entfernen

Entfernt die Browser-Binaerdateien, die zur aktuell installierten `@playwright/test`-Version gehoeren (npm-Pakete bleiben in `package.json`):

```powershell
npx playwright uninstall
```

### B) Alle Playwright-Browser aller Versionen vom Rechner entfernen

Loescht saemtliche heruntergeladenen Playwright-Browser im System-Cache (nuetzlich beim Aufraeumen oder vor vollstaendiger Entfernung):

```powershell
npx playwright uninstall --all
```

### C) Playwright komplett aus dem Projekt entfernen (inkl. npm-Pakete)

1. Zuerst alle Browser-Binaerdateien entfernen:

```powershell
npx playwright uninstall --all
```

2. Danach die Dev-Abhaengigkeiten aus `package.json` und `package-lock.json` entfernen:

```powershell
npm uninstall @playwright/test @axe-core/playwright
```

3. Optional pruefen, ob der Cache-Ordner unter Windows leer/entfernt ist (und bei Bedarf loeschen):

```powershell
# Pruefen:
Get-ChildItem "$env:LOCALAPPDATA\ms-playwright" -ErrorAction SilentlyContinue

# Falls noch Restordner vorhanden sind, komplett entfernen:
Remove-Item -Recurse -Force "$env:LOCALAPPDATA\ms-playwright" -ErrorAction SilentlyContinue
```

Unter Linux entsprechend:

```bash
rm -rf ~/.cache/ms-playwright
```

---

## 4. Kurze Fehlerbehebung

- **Meldung `Executable doesn't exist at ...`:** Die Version in `package-lock.json` wurde aktualisiert, aber `npx playwright install chromium` wurde lokal noch nicht neu ausgefuehrt -> einfach `npx playwright install chromium` starten.
- **Eigener Speicherort gewuenscht:** Ueber die Umgebungsvariable `PLAYWRIGHT_BROWSERS_PATH` kann bei Bedarf ein anderer Pfad gesetzt werden (Standard-Cache ist jedoch fuer Windows und CI empfohlen).
- **Keine Beeinflussung von `composer check-all`:** Playwright-E2E-Tests laufen bewusst separat (z. B. `npm run test:e2e` und eigener CI-Job), damit das lokale 19-Schritte-Quality-Gate schnell bleibt.

---

## 5. Tests lokal ausfuehren

Die E2E- und Barrierefreiheits-Suite (`tests/E2E/`, 10 Tests in 8 Spec-Dateien) benoetigt einen aktuellen Vite-Production-Build (`public/build/.vite/manifest.json` und `entrypoints.json`) und startet ihren eigenen isolierten PHP-Built-in-Server automatisch:

```powershell
npm run build
npm run test:e2e
```

- **Vollstaendige Daten-Isolation (`var/e2e/e2e.sqlite`):** `scripts/e2e-start.php` und `scripts/e2e-bootstrap.php` legen bei jedem Lauf eine frische SQLite-Datenbank unter `var/e2e/e2e.sqlite` samt deterministischen Test-Fixtures (`var/e2e/fixture.json`) an und starten den Testserver unter `http://127.0.0.1:8089` (`scripts/e2e-router.php`). Lokale Entwicklungsdatenbanken (SQLite oder MariaDB) bleiben davon vollstaendig unberuehrt.
- **Berichte, Traces & Screenshots bei Fehlern:** Playwright speichert den HTML-Bericht unter `playwright-report/` sowie Traces und Screenshots fehlgeschlagener Tests unter `test-results/` (beide Verzeichnisse stehen in `.gitignore`, `biome.json` und den FTPS-Excludes). Der Bericht laesst sich lokal per `npx playwright show-report` oeffnen.
- **Trennung vom schnellen Quality Gate:** `npm run test:e2e` laeuft bewusst ausserhalb von `composer check-all` (`19/19 OK`) und zusaetzlich als eigener CI-Job `e2e-playwright` in `.github/workflows/ci.yml` (inkl. Artefakt-Upload von `playwright-report/` und `test-results/` bei Fehlschlag).
