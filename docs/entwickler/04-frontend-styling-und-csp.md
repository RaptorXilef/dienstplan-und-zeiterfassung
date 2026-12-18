# 04 - Frontend, Styling & CSP

Das Frontend von **"Dienstplan & Zeiterfassung"** verzichtet bewusst auf schwere SPA-Frameworks (kein React, kein Vue, kein SCSS) und setzt auf **serverseitig gerenderte Twig-Templates**, **striktes Vanilla-TypeScript** und **modernes natives CSS** unter einer strikten Content-Security-Policy (CSP).

---

## 1. Vite 8 + Symfony-Integration

Die Asset-Pipeline besteht aus **Vite 8**, `vite-plugin-symfony` und `pentatrion/vite-bundle`:

- **Konfiguration (`vite.config.ts`):** Definiert genau einen Einstiegspunkt `./assets/app.ts`, der alle benoetigten CSS-Dateien und TypeScript-Module einbindet, sowie die explizite IPv4-Dev-Server-Bindung `server: { host: '127.0.0.1', port: 5173, strictPort: true }`.
- **Entwicklung (`npm run dev`):** Startet den Vite Dev-Server verbindlich auf IPv4 `http://127.0.0.1:5173` (`strictPort: true`) mit Hot Module Replacement. Durch die explizite IPv4-Bindung bindet Vite unter Windows niemals auf IPv6 `http://[::1]:5173`, was sonst durch die Dev-CSP in `SecurityHeadersPolicy` (`http://localhost:5173`, `http://127.0.0.1:5173` sowie `ws://...`) blockiert wuerde und lokale Stylesheets/Skripte aussperren koennte. In Produktion bleibt die CSP unveraendert strikt (`script-src 'self'`, `style-src 'self'`).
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

| Datei                                      | Aufgabe                                                                                                                                                                                                                                                                                                                                                    |
| :----------------------------------------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `assets/app.ts`                            | Zentraler Einstiegspunkt, Stylesheet-Imports, generische `<dialog class="app-dialog">`-Steuerung (`data-dialog-open` / `data-dialog-close`) und Modul-Initialisierung.                                                                                                                                                                                     |
| `assets/avatar-cropper.ts`                 | CSP-konformer nativer 1:1-Profilbild-Zuschnitt (`<dialog>` + `<canvas>` + Pointer Events, Zoom 100-400 %, ICO- & Detached-SVG-Rasterizer ohne `blob:`/`data:`-Bild-URLs, WebP-Export `512 x 512 px <= 2 MB` via `DataTransfer`).                                                                                                                           |
| `assets/schedule/schedule-matrix.ts`       | Interaktive Wochen-Planungsmatrix, Debounced Live-Preview (`POST .../preview`), Live-Restzeit, Live-Besetzungsampel, Speichern, 1-Klick "Rest automatisch ergaenzen", Keyword-Farbzuordnung per CSSOM sowie Live-Aktualisierung der farbigen Zell-Badges (`.schedule-code-badge--<slug>`) und der dynamischen Wochen-Legende (`[data-used-codes-legend]`). |
| `assets/schedule/day-detail-dialog.ts`     | Controller fuer den Tagesdetails-Dialog (3+ Zeitbloecke, manuelle Pausenkorrektur, strukturierte Tagesereignisse, Schnell-Anhaengen aller aktiven System-, Traeger- und Einrichtungs-Codes).                                                                                                                                                               |
| `assets/facility/schedule-code-form.ts`    | CSP-konforme Live-Badge-Vorschau fuer Traeger- und Einrichtungs-"Notiz / Code"-Vorlagen mittels Constructable `CSSStyleSheet` & `document.adoptedStyleSheets` (ohne Inline-`style=`) sowie Farb-Aktivierungs-/Zuruecksetzen-Steuerung.                                                                                                                     |
| `assets/schedule/schedule-actions.ts`      | Aktions-Buttons der Wochenmatrix (z. B. "Tauschen", "Zeit anpassen", "Fertigstellen & Senden").                                                                                                                                                                                                                                                            |
| `assets/schedule/my-events-form.ts`        | Selbst-Eintragung freigegebener Tagesereignisse fuer Mitarbeitende.                                                                                                                                                                                                                                                                                        |
| `assets/schedule/time-input.ts`            | Eingabe-Normalisierung und Komfort-Verhalten fuer Uhrzeitfelder (`HH:MM`).                                                                                                                                                                                                                                                                                 |
| `assets/schedule/types.ts`                 | Strikt typisierte DTOs und API-Antworttypen fuer die Planungsmatrix.                                                                                                                                                                                                                                                                                       |
| `assets/staff/staff-form.ts`               | Dynamische Vertragsphasen (`von - bis`), individuelle Tagesstunden, Nicht-Einrichtungstage, Mehrfach-Qualifikationen, Kita-Zusatzfunktionen, ruhende Phasen und anteiliger Urlaubsrechner.                                                                                                                                                                 |
| `assets/time-tracking/clock-ui.ts`         | Live-Stempeluhr, Live-Fortschreibung der Brutto-/Pausen-/Netto-/Mehrzeit-KPIs (`_live_day_summary.html.twig`), Check-in-/Check-out-Rueckfrage-Dialoge (2er- & 4er-Auswahl), Spontane-Mehrzeit-Begruendung.                                                                                                                                                 |
| `assets/absence-requests/requests-ui.ts`   | Antragsformulare (tage-/stundenweise), Kontingent-Steuerung und Kapazitaetskalender-Interaktion.                                                                                                                                                                                                                                                           |
| `assets/identity/account-form.ts`          | Rollenabhaengige Formularfelder in `/accounts` und Generator fuer fiktive Traeger-Login-Adressen.                                                                                                                                                                                                                                                          |
| `assets/identity/permission-group-form.ts` | Rollengefilterte Berechtigungsauswahl fuer `/admin/permission-groups`.                                                                                                                                                                                                                                                                                     |
| `assets/identity/auth-idle-refresh.ts`     | Proaktive Leerlauf-Aktualisierung (20 Min.) auf oeffentlichen Anmelde- und Kiosk-Seiten (`/login`, `/kiosk/{facilityId}`), solange kein Dialog geoeffnet und kein Eingabefeld befuellt ist.                                                                                                                                                                |
| `assets/identity/kiosk-login.ts`           | Kiosk-Karten-Auswahl, PIN-Dialog, Auto-Fokus, CSP-konforme Service-Worker-Registrierung (`data-sw-url`/`data-sw-scope`) und `beforeinstallprompt`-Steuerung fuer die Kiosk-PWA unter `/kiosk/{facilityId}`.                                                                                                                                                |
| `assets/notifications/mail-settings.ts`    | Treiberabhaengige Konfigurationsfelder (6 Mail-Treiber) unter `/mail-settings`.                                                                                                                                                                                                                                                                            |
| `assets/security/passkeys.ts`              | Browser WebAuthn API (`navigator.credentials.create` / `get`) fuer Passkey-Registrierung, Login und MFA inklusive automatischem einmaligem CSRF-Refresh ueber `GET /login/csrf-refresh` bei abgelaufener Sitzung (`code: "csrf_expired"`).                                                                                                                 |
| `assets/security/step-up.ts`               | Step-Up-Passkey-Bestaetigung auf `/admin/system`.                                                                                                                                                                                                                                                                                                          |
| `assets/reporting/print-controls.ts`       | Druck-Ausloeser und Bericht-Steuerung (ohne Inline-`onclick="window.print()"`).                                                                                                                                                                                                                                                                            |
| `assets/ui/mobile-nav.ts`                  | Zugaengliches mobiles Navigationsmenue (Hamburger-Toggle).                                                                                                                                                                                                                                                                                                 |
| `assets/ui/info-popover.ts`                | Interaktive Hilfe-/Info-Popovers (`_info_tip.html.twig`).                                                                                                                                                                                                                                                                                                  |

---

## 3. Natives CSS, `@layer`-Architektur, Print-CSS & `<dialog>`

### Kaskaden-Ebenen & Coding-Regeln

Alle Stylesheets befinden sich in `assets/styles/` und arbeiten mit expliziten CSS Cascade Layers:

```css
@layer base, layout, components, modals;
```

- **4 fachlich getrennte Stylesheets:**
  1. `assets/styles/app.css` - Design-Tokens (`:root`, inkl. `--color-success`), Basis-Typografie, Fokus-Ringe (`:focus-visible`), Skip-Link, App-Shell, Karten, Formulare, Tabellen, Navigation, Benachrichtigungs-Glocke, Kiosk-Karten, die neu gestaltete ruhige Stempeluhr-Hauptkarte (`.punch-surface`, `.punch-surface-header`, `.punch-actions-grid`) inklusive der horizontalen 5-Spalten-Kennzahlenleiste (`.punch-metrics-bar`, ab `< 720px` kompaktes 2-Spalten-Raster mit vollbreiter Mehrzeit-Zelle) und `<dialog>`-Modale.
  2. `assets/styles/schedule.css` - Wochen-Planungsmatrix, Zeitblock-Zellen, Keyword-Farb-Tinting via `color-mix()`, Live-Besetzungsampel und Tagesdetails-Dialog.
  3. `assets/styles/absence-requests.css` - Antrags-Hub, Kapazitaetskalender und Kontingent-Ansichten.
  4. `assets/styles/print.css` - Berichts-Toolbar, Berichts-Header und `@media print`-Regeln fuer DIN A4 (Hoch- und Querformat).

### Getrennte Favicons & Touch-Icons (App vs. Kiosk unter `public/brand-icons/`)

`templates/base.html.twig` definiert einen eigenen `{% block head_icons %}`-Block, der standardmaessig alle Icons der regulaeren Web-Anwendung einbindet. Alle Kiosk-Templates (`templates/identity/kiosk_entry.html.twig`, `kiosk_login.html.twig`, `kiosk_pin_setup.html.twig`, `kiosk_disabled.html.twig` sowie `templates/time_tracking/kiosk_punch.html.twig`) ueberschreiben `{% block head_icons %}` mit dedizierten Kiosk-Icons.

> **Wichtiger Hinweis zu Apache/XAMPP (`Alias /icons/`):** Standard-Apache-Installationen (einschliesslich XAMPP unter Windows) konfigurieren global `Alias /icons/ ".../apache/icons/"` fuer Verzeichnisauflistungen. Dateien unter `public/icons/` wuerden daher vom Webserver mit sofortigem `404` abgefangen, noch bevor Symfony oder das Projekt-Document-Root greift. Deshalb liegen saemtliche benutzerdefinierten PNG-Icons bewusst unter `public/brand-icons/`, und im gesamten Projekt existiert kein Verzeichnis `public/icons/` und keine `/icons/`-Referenz.

| Bereich            | Pfad unter `public/`                                    | Format / Groesse  | Verwendung                                                         |
| :----------------- | :------------------------------------------------------ | :---------------- | :----------------------------------------------------------------- |
| Normale Anwendung  | `public/favicon.ico`                                    | ICO (`sizes=any`) | Browser-Standard-Favicon im Webroot (verhindert 404 durch Symfony) |
| Normale Anwendung  | `public/brand-icons/app-favicon-16x16.png`              | PNG (`16x16`)     | Browser-Tab-Favicon der Hauptanwendung (klein)                     |
| Normale Anwendung  | `public/brand-icons/app-favicon-32x32.png`              | PNG (`32x32`)     | Browser-Tab-Favicon der Hauptanwendung (Standard)                  |
| Normale Anwendung  | `public/brand-icons/app-favicon-48x48.png`              | PNG (`48x48`)     | Browser-Lesezeichen- und Desktop-Icon der Hauptanwendung           |
| Normale Anwendung  | `public/brand-icons/app-favicon-96x96.png`              | PNG (`96x96`)     | Hochaufloesendes Browser-/Taskleisten-Icon der Hauptanwendung      |
| Normale Anwendung  | `public/brand-icons/app-android-chrome-192x192.png`     | PNG (`192x192`)   | Android-/Chrome-Verknuepfungs-Icon der Hauptanwendung              |
| Normale Anwendung  | `public/brand-icons/app-android-chrome-512x512.png`     | PNG (`512x512`)   | Hochaufloesendes Android-/Chrome-Icon der Hauptanwendung           |
| Normale Anwendung  | `public/brand-icons/app-apple-touch-icon.png`           | PNG (`180x180`)   | iOS / iPadOS Home-Screen-Icon der Hauptanwendung (Standard Retina) |
| Normale Anwendung  | `public/brand-icons/app-apple-touch-icon-167x167.png`   | PNG (`167x167`)   | iPad Pro Home-Screen-Icon der Hauptanwendung                       |
| Normale Anwendung  | `public/brand-icons/app-apple-touch-icon-152x152.png`   | PNG (`152x152`)   | iPad Home-Screen-Icon der Hauptanwendung                           |
| Normale Anwendung  | `public/brand-icons/app-apple-touch-icon-120x120.png`   | PNG (`120x120`)   | Kompakteres iPhone Home-Screen-Icon der Hauptanwendung             |
| Kiosk (`/kiosk*`)  | `public/brand-icons/kiosk-favicon-16x16.png`            | PNG (`16x16`)     | Browser-Tab-Favicon im Kiosk-Bereich (klein)                       |
| Kiosk (`/kiosk*`)  | `public/brand-icons/kiosk-favicon-32x32.png`            | PNG (`32x32`)     | Browser-Tab-Favicon im Kiosk-Bereich (Standard)                    |
| Kiosk (`/kiosk*`)  | `public/brand-icons/kiosk-favicon-48x48.png`            | PNG (`48x48`)     | Browser-Lesezeichen- und Desktop-Icon im Kiosk-Bereich             |
| Kiosk (`/kiosk*`)  | `public/brand-icons/kiosk-favicon-96x96.png`            | PNG (`96x96`)     | Hochaufloesendes Browser-/Taskleisten-Icon im Kiosk-Bereich        |
| Kiosk (`/kiosk*`)  | `public/brand-icons/kiosk-apple-touch-icon.png`         | PNG (`180x180`)   | iOS / iPadOS Home-Screen-Icon im Kiosk-Bereich (Standard Retina)   |
| Kiosk (`/kiosk*`)  | `public/brand-icons/kiosk-apple-touch-icon-167x167.png` | PNG (`167x167`)   | iPad Pro Home-Screen-Icon im Kiosk-Bereich                         |
| Kiosk (`/kiosk*`)  | `public/brand-icons/kiosk-apple-touch-icon-152x152.png` | PNG (`152x152`)   | iPad Home-Screen-Icon im Kiosk-Bereich                             |
| Kiosk (`/kiosk*`)  | `public/brand-icons/kiosk-apple-touch-icon-120x120.png` | PNG (`120x120`)   | Kompakteres iPhone Home-Screen-Icon im Kiosk-Bereich               |
| Kiosk-PWA-Manifest | `public/brand-icons/kiosk-android-chrome-192x192.png`   | PNG (`192x192`)   | PWA-Installations-Icon (`purpose: "any"`)                          |
| Kiosk-PWA-Manifest | `public/brand-icons/kiosk-android-chrome-512x512.png`   | PNG (`512x512`)   | Hochaufloesendes & adaptives PWA-Icon (`purpose: "any maskable"`)  |

Alle 21 Icon-Dateien (`public/favicon.ico` + 20 PNGs unter `public/brand-icons/`) liegen direkt als statische Dateien unter `public/` und koennen ohne Vite-Rebuild direkt ersetzt werden. Die Security-Subscriber (`KioskSessionRestrictionSubscriber`, `MfaEnforcementSubscriber` und `SessionIdleTimeoutSubscriber`) geben den Pfadpraefix `/brand-icons/` explizit als statischen Asset-Pfad frei. Die Kiosk-PWA-Endpunkte (`/kiosk/{facilityId}/manifest.webmanifest`, `/kiosk/{facilityId}/sw.js` und `/kiosk/{facilityId}/avatar/{userId}`) laufen in einer eigenen zustandslosen Firewall (`kiosk_pwa`, `security: false`) sowie mit `stateless: true` auf den Routen, sodass Hintergrundabrufe des Browsers niemals eine PHP-Session oeffnen oder `PHPSESSID` zuruecksetzen koennen.

### Passkey-Login & automatischer CSRF-Refresh

Bleibt `/login` in einem Browser-Tab geoeffnet, waehrend die Sitzung ablaeuft oder in einem anderen Tab abgemeldet wurde, liefert `POST /login/passkey/options` (und `/login/passkey/verify`) bei abgelaufenem CSRF-Token eine strukturierte JSON-Antwort mit HTTP `400` und `{"error": "...", "code": "csrf_expired"}`. `assets/security/passkeys.ts` erkennt diesen Fehlercode, ruft einmalig den oeffentlichen Endpunkt `GET /login/csrf-refresh` (`Cache-Control: no-store, private`, `credentials: 'same-origin'`) auf, aktualisiert die versteckten CSRF-Tokens im DOM fuer **beide** Anmeldewege (Passkey-Button `data-csrf-token` und Passwort-Formular `[data-login-csrf-input]`) und wiederholt `POST /login/passkey/options` transparent, sodass die Passkey-Anmeldung bereits beim ersten Klick ohne manuelles Neuladen gelingt. Schlaegt auch der Wiederholungsversuch fehl, erscheint eine klare deutsche Fehlermeldung mit Hinweis zum Neuladen.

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
4. **Datenuebergabe ueber `data-*` + CSSOM & dynamische CSP-konforme Stylesheet-Routen:**
   - **Keyword-Farbgruppen (`data-*` + CSSOM):** Der Server liefert strukturierte Konfiguration (wie Keyword-Farbgruppen) sauber escaped als JSON in `data-*`-Attributen aus. TypeScript validiert Hex-Farbwerte strikt gegen `/^#[0-9a-f]{6}$/i` und setzt die CSS Custom Property programmatisch ueber das **CSSOM** (`element.style.setProperty('--note-tint', colorHex)`). Das Stylesheet mischt daraus per `color-mix(in srgb, var(--note-tint) ..., var(--color-surface))` passende Hintergrund- und Rahmenfarben - vollstaendig CSP-konform.
   - **Benutzerdefinierte "Notiz / Code"-Badge-Farben via eigener CSS-Route (`style-src 'self'`):** Benutzerdefinierte Schrift- und Hintergrundfarben aus `ScheduleCodeCatalog` werden niemals ueber Inline-`style="..."` oder Inline-`<style>`-Bloecke ausgegeben. Stattdessen liefern die authentifizierten und berechtigungsgeprueften Endpunkte `GET /facilities/{facilityId}/schedule/code-styles.css` (`app_schedule_code_styles`, unterstuetzt DB- und `file_zip`-Sitzungsvorlagen) sowie `GET /carriers/{carrierId}/schedule-codes/styles.css` (`app_carrier_schedule_codes_styles`) reines CSS (`Content-Type: text/css; charset=utf-8`, `X-Content-Type-Options: nosniff`) aus `ScheduleCodeStylesheetBuilder`. Jede Regel liegt sauber in `@layer components`, verwendet deterministische Slugs (strikte Pruefung `/^[a-z0-9_-]+$/`) und strikt gegen `/^#[0-9A-Fa-f]{6}$/` validierte Hex-Farben (`color`, `background-color`, `border-color: color-mix(in srgb, ... 35%, transparent)`). Die Einbindung erfolgt ueber `<link rel="stylesheet" href="...?v=<sha256_short>">` mit deterministischem Cache-Busting-Hash (`ScheduleCodeCatalog::stylesheetVersionHash()`), sodass Farbaenderungen sofort wirksam werden.
   - **Live-Vorschau im Einstellungsformular ohne Inline-Styles:** `assets/facility/schedule-code-form.ts` nutzt `new CSSStyleSheet()` + `document.adoptedStyleSheets` (mit identischer Hex-Regex-Validierung und deterministischer ID-Klasse), sodass die Live-Badge-Vorschau beim Auswaehlen von `<input type="color">` sofort reagiert, ohne jemals ein `style="..."`-Attribut oder `<style>`-Tag im DOM zu erzeugen.
5. **Twig Auto-Escaping:** Ausgaben laufen immer ueber das Standard-Auto-Escaping von Twig; `|raw` wird vermieden.
6. **CSP-konformer 1:1-Profilbild-Cropper ohne `blob:`- oder `data:`-Aufweichung von `img-src 'self'`:**
   - **Zentrale Twig-Partials:** `templates/components/_avatar_crop_dialog.html.twig` wird einmal zentral fuer angemeldete Sitzungen in `templates/base.html.twig` eingebunden; saemtliche Upload-Masken (`/account/security` und `/accounts/{id}/edit`) nutzen das gemeinsame Partial `templates/components/_avatar_upload_card.html.twig` mit `[data-avatar-crop-input]`, `[data-avatar-preview-canvas]` und `[data-avatar-crop-status]`.
   - **Zero `blob:` / Zero `data:` auf `<img>` / Zero `innerHTML`:** `assets/avatar-cropper.ts` dekodiert Rasterbilder (JPEG, PNG, GIF, WebP, BMP, AVIF) direkt ueber `createImageBitmap(file)`, parst `.ico`-Container binaer in TypeScript (eingebettetes PNG oder 24-/32-Bit-DIB -> `ImageData` -> `createImageBitmap()`) und rastert lokale `.svg`-Dateien ohne DOM-Injection ueber einen isolierten `DOMParser` (`image/svg+xml`, ignoriert `<script>`, `<foreignObject>`, `<image>`, `<style>`) + natives Canvas-2D-`Path2D` direkt auf ein Offscreen-`<canvas>`. Auch die 1:1-Sofortvorschau neben dem Dateifeld rendert in ein `<canvas data-avatar-preview-canvas>`. Dadurch bleibt `img-src 'self'` in `SecurityHeadersPolicy` vollstaendig unangetastet und erzeugt null CSP-Verstoesse.
   - **Interaktion & WebP-Export:** Verschieben per Pointer Events (`touch-action: none` im CSS) sowie Tastatursteuerung (`Pfeiltasten`, `+`/`-`, `0`), Zoom-Slider (`100 %-400 %`) inkl. Mausrad und Reset. Beim Klick auf **"Ausschnitt uebernehmen"** rendert ein Offscreen-`<canvas>` den exakten `512 x 512 px`-Ausschnitt als `image/webp` (adaptive Qualitaetsstufen `0.86 -> 0.76 -> 0.66 -> 0.56` und bei Bedarf Kantenlaenge `384`/`256` bis garantiert `<= 2 MB`; PNG-Fallback fuer Browser ohne WebP-Canvas-Export wird serverseitig in WebP gewandelt) und weist die resultierende Datei `avatar.webp` ueber `new DataTransfer()` direkt dem `<input type="file">` fuer den regulaeren CSRF-geschuetzten Formular-Submit zu.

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
