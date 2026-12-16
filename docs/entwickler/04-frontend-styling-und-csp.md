# 04 - Frontend, Styling & CSP

Das Frontend von **"Dienstplan & Zeiterfassung"** verzichtet bewusst auf schwere SPA-Frameworks (kein React, kein Vue, kein SCSS) und setzt auf **serverseitig gerenderte Twig-Templates**, **striktes Vanilla-TypeScript** und **modernes natives CSS** unter einer strikten Content-Security-Policy (CSP).

---

## 1. Vite 8 + Symfony-Integration

Die Asset-Pipeline besteht aus **Vite 8**, `vite-plugin-symfony` und `pentatrion/vite-bundle`:

- **Konfiguration (`vite.config.ts`):** Definiert genau einen Einstiegspunkt `./assets/app.ts`, der alle benoetigten CSS-Dateien und TypeScript-Module einbindet.
- **Entwicklung (`npm run dev`):** Startet den Vite Dev-Server (Standard-Port `5173`) mit Hot Module Replacement; `SecurityHeadersPolicy` schaltet die lokalen Dev-Origins in `APP_ENV=dev` gezielt frei.
- **Produktion (`npm run build`):** Erzeugt gebuendelte, gehashte Dateien unter `public/build/` inklusive Vite-Manifest. Auf dem IONOS Shared-Hosting-Server wird daher **kein Node.js** benoetigt.

---

## 2. Striktes TypeScript & Modulstruktur unter `assets/`

### Compiler-Regeln (`tsconfig.json`)

TypeScript laeuft mit maximaler Strenge (`npm run typecheck`):

- `"strict": true`, `"noImplicitAny": true`, `"strictNullChecks": true`, `"noUncheckedIndexedAccess": true`
- `"erasableSyntaxOnly": true` (nur moderne, direkt loeschbare TS-Syntax ohne Legacy-`enum`/Parameter-Properties)
- `"verbatimModuleSyntax": true` (explizite `import type` fuer Typ-Importe)
- Kein `any` erlaubt.

### Modulstruktur (`assets/`)

Alle Module werden zentral aus `assets/app.ts` bei `DOMContentLoaded` initialisiert - jeweils nur, wenn das zugehoerige `data-*`-Root-Element auf der aktuellen Seite vorhanden ist:

| Datei                                      | Aufgabe                                                                                                                                                                                                     |
| :----------------------------------------- | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `assets/app.ts`                            | Zentraler Einstiegspunkt, Stylesheet-Imports, generische `<dialog class="app-dialog">`-Steuerung (`data-dialog-open` / `data-dialog-close`) und Modul-Initialisierung.                                      |
| `assets/schedule/schedule-matrix.ts`       | Interaktive Wochen-Planungsmatrix, Debounced Live-Preview (`POST .../preview`), Live-Restzeit, Live-Besetzungsampel, Speichern, 1-Klick "Rest automatisch ergaenzen", Keyword-Farbzuordnung per CSSOM.      |
| `assets/schedule/day-detail-dialog.ts`     | Controller fuer den Tagesdetails-Dialog (3+ Zeitbloecke, manuelle Pausenkorrektur, strukturierte Tagesereignisse).                                                                                          |
| `assets/schedule/schedule-actions.ts`      | Aktions-Buttons der Wochenmatrix (z. B. "Tauschen", "Zeit anpassen", "Fertigstellen & Senden").                                                                                                             |
| `assets/schedule/my-events-form.ts`        | Selbst-Eintragung freigegebener Tagesereignisse fuer Mitarbeitende.                                                                                                                                         |
| `assets/schedule/time-input.ts`            | Eingabe-Normalisierung und Komfort-Verhalten fuer Uhrzeitfelder (`HH:MM`).                                                                                                                                  |
| `assets/schedule/types.ts`                 | Strikt typisierte DTOs und API-Antworttypen fuer die Planungsmatrix.                                                                                                                                        |
| `assets/staff/staff-form.ts`               | Dynamische Vertragsphasen (`von - bis`), individuelle Tagesstunden, Nicht-Einrichtungstage, Mehrfach-Qualifikationen, Kita-Zusatzfunktionen, ruhende Phasen und anteiliger Urlaubsrechner.                  |
| `assets/time-tracking/clock-ui.ts`         | Live-Stempeluhr, Live-Fortschreibung der Brutto-/Pausen-/Netto-/Mehrzeit-KPIs (`_live_day_summary.html.twig`), Check-in-/Check-out-Rueckfrage-Dialoge (2er- & 4er-Auswahl), Spontane-Mehrzeit-Begruendung.  |
| `assets/absence-requests/requests-ui.ts`   | Antragsformulare (tage-/stundenweise), Kontingent-Steuerung und Kapazitaetskalender-Interaktion.                                                                                                            |
| `assets/identity/account-form.ts`          | Rollenabhaengige Formularfelder in `/accounts` und Generator fuer fiktive Traeger-Login-Adressen.                                                                                                           |
| `assets/identity/permission-group-form.ts` | Rollengefilterte Berechtigungsauswahl fuer `/admin/permission-groups`.                                                                                                                                      |
| `assets/identity/kiosk-login.ts`           | Kiosk-Karten-Auswahl, PIN-Dialog, Auto-Fokus, CSP-konforme Service-Worker-Registrierung (`data-sw-url`/`data-sw-scope`) und `beforeinstallprompt`-Steuerung fuer die Kiosk-PWA unter `/kiosk/{facilityId}`. |
| `assets/notifications/mail-settings.ts`    | Treiberabhaengige Konfigurationsfelder (6 Mail-Treiber) unter `/mail-settings`.                                                                                                                             |
| `assets/security/passkeys.ts`              | Browser WebAuthn API (`navigator.credentials.create` / `get`) fuer Passkey-Registrierung, Login und MFA.                                                                                                    |
| `assets/security/step-up.ts`               | Step-Up-Passkey-Bestaetigung auf `/admin/system`.                                                                                                                                                           |
| `assets/reporting/print-controls.ts`       | Druck-Ausloeser und Bericht-Steuerung (ohne Inline-`onclick="window.print()"`).                                                                                                                             |
| `assets/ui/mobile-nav.ts`                  | Zugaengliches mobiles Navigationsmenue (Hamburger-Toggle).                                                                                                                                                  |
| `assets/ui/info-popover.ts`                | Interaktive Hilfe-/Info-Popovers (`_info_tip.html.twig`).                                                                                                                                                   |

---

## 3. Natives CSS, `@layer`-Architektur, Print-CSS & `<dialog>`

### Kaskaden-Ebenen & Coding-Regeln

Alle Stylesheets befinden sich in `assets/styles/` und arbeiten mit expliziten CSS Cascade Layers:

```css
@layer base, layout, components, modals;
```

- **4 fachlich getrennte Stylesheets:**
  1. `assets/styles/app.css` - Design-Tokens (`:root`), Basis-Typografie, Fokus-Ringe (`:focus-visible`), Skip-Link, App-Shell, Karten, Formulare, Tabellen, Navigation, Benachrichtigungs-Glocke, Kiosk-Karten und `<dialog>`-Modale.
  2. `assets/styles/schedule.css` - Wochen-Planungsmatrix, Zeitblock-Zellen, Keyword-Farb-Tinting via `color-mix()`, Live-Besetzungsampel und Tagesdetails-Dialog.
  3. `assets/styles/absence-requests.css` - Antrags-Hub, Kapazitaetskalender und Kontingent-Ansichten.
  4. `assets/styles/print.css` - Berichts-Toolbar, Berichts-Header und `@media print`-Regeln fuer DIN A4 (Hoch- und Querformat).
- **Strikte Styling-Regeln:**
  - Natives **CSS-Nesting** (`& ...`) und **`color-mix()`** fuer konsistente Farbvarianten.
  - **Kein `!important`** und keine absteigende Selektor-Spezifitaet.
  - **Barrierefreie In-App-Dialoge:** Niemals `alert()`, `confirm()` oder `prompt()` verwenden - stattdessen native `<dialog class="app-dialog">`-Elemente mit `showModal()`, Escape-Schliessen und Backdrop-Klick.
  - **Responsive Tabellen:** Breite Planungs- und Berichtstabellen liegen in horizontal scrollbaren Containern, sodass mobile Layouts stabil bleiben.

---

## 4. Strikte CSP-Regeln (0 Inline-JS, 0 Inline-`style=`)

In Produktion sendet die Anwendung `script-src 'self'` und `style-src 'self'` ohne `'unsafe-inline'`. Daraus folgen verbindliche Regeln fuer Twig-Templates und TypeScript:

1. **Keine Inline-Event-Handler:** Niemals `onclick=`, `onchange=`, `oninput=` oder `onsubmit=` in Twig oder generiertem HTML verwenden. Alle Listener werden ueber `data-*`-Attribute in TypeScript registriert.
2. **Keine Inline-`<script>`- oder `<style>`-Bloecke:** Kein JavaScript und kein CSS direkt in `.html.twig`-Dateien.
3. **Keine HTML-`style="..."`-Attribute:** Auch dynamische Farben (z. B. benutzerdefinierte Keyword-Farben einer Einrichtung) duerfen niemals als `style="background: ..."` im Template gerendert werden.
4. **Datenuebergabe ueber `data-*` + CSSOM:**
   - Der Server liefert strukturierte Konfiguration (wie Keyword-Farbgruppen) sauber escaped als JSON in `data-*`-Attributen aus.
   - TypeScript validiert Hex-Farbwerte strikt gegen `/^#[0-9a-f]{6}$/i` und setzt die CSS Custom Property programmatisch ueber das **CSSOM** (`element.style.setProperty('--note-tint', colorHex)`).
   - Das Stylesheet mischt daraus per `color-mix(in srgb, var(--note-tint) ..., var(--color-surface))` passende Hintergrund- und Rahmenfarben - vollstaendig CSP-konform.
5. **Twig Auto-Escaping:** Ausgaben laufen immer ueber das Standard-Auto-Escaping von Twig; `|raw` wird vermieden.

---

## 5. Frontend-Qualitaetssicherung

Nach jeder Aenderung im Frontend werden folgende Pruefungen einzeln nacheinander ausgefuehrt:

1. `npm run fix:biome` - Automatische Formatierung und sichere Lint-Fixes (Regeln in `biome.json`).
2. `npm run chk:biome` - Verifizierung von Code-Stil und Linter-Regeln (`useConst`, `noVar`, `noConsole` etc.).
3. `npm run typecheck` - Vollstaendige TypeScript-Typpruefung (`tsc --noEmit`).
4. `npm run chk:unused` - Pruefung auf ungenutzte Dateien, Exports und Abhaengigkeiten via **Knip** (`knip.json`).
5. `npm run build` - Verifizierung des produktiven Vite-Builds in `public/build/`.

---

**Zurueck:** [03 - Sicherheit & Verschluesselung](03-sicherheit-authentifizierung-und-verschluesselung.md) | **Weiter:** [05 - Entwicklung, Tests, Migrationen & Deployment](05-entwicklung-tests-migrationen-und-deployment.md)
