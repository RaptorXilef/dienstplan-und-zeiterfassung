# Roadmap, Meilensteine & Arbeitsablauf (Antigravity / Chat)

## 1. Phasenplan

### Phase 0: Spezifikation & Repo-Setup

- [x] Symfony 7.4 LTS + Vite 8 + Strict TypeScript + Quality Gates (PHPStan, PHPUnit, CS-Fixer, Rector, Biome, Knip, CI/CD) eingerichtet
- [x] Excel-Analyse (`Teil1` bis `Teil5_2`) ausgewertet und in `docs/todo/` strukturiert
- [x] Fehlende 3 Excel-Blaetter (`Listen`, `Zeiterfassung`, `Jahreszusammenfassung`) nachgeprueft und in `01-fachlogik-und-rechenkern.md` ergaenzt
- [x] `deptrac.yaml` aus `deptrac.yaml.txt` auf die neuen Slices angepasst und in CI aufgenommen
- [x] `.antigravityignore` angelegt, um Kontext zu sparen

### Phase 1: Domain Core & Rechenkern

- [x] `SharedKernel/Domain/` Value Objects: `TimeOfDay`, `TimeRange`, `Minutes`, `IsoWeek`, UUID-IDs, `ClockInterface`
- [x] `ShiftPlanning/Domain/`:
  - `AbsenceCodeCatalog` (normalisiert, Ausschreibungen, Sensitivitaets- & Krank-Pruefung)
  - `BreakCalculator` (Variante 1 & 2, ArbZG & JArbSchG, geteilte Dienste, 14:30-Schwelle / 870s, `ohnePause`/`oP`, manuelle Korrektur)
  - `DailyWorkTimeCalculator` (Einrichtungs-Feiertag, Voll-/Teil-Abwesenheiten 0,25/0,5/0,75, 0h-Codes)
  - `WeeklyBalanceCalculator` (Soll-Reduktion bei `Schule`/`S`/`Frei`, rollierende Konten `Ueberstunden`, `Urlaub`, `AZV`, `RT`, Teil-Arbeit-Sonderregel, Zaehler `BU`/`K`/`KK`/`KA`/`KO`)
  - `ShiftValidator` (alle 6 Plausibilitaetsregeln aus Excel `V10`)
- [x] Umfangreiche PHPUnit-Testsuite mit konkreten Referenzfaellen gegen die Excel-Formeln (inkl. Edge Cases: 6h/4,5h-Grenzen, 14:29 vs. 14:30 Pause, Teilurlaub mit gearbeiteten Stunden, KW 53)

### Phase 2A & 2B: Mandanten, Accounts, Mitarbeiter & Dual-Storage

- [x] `symfony/security-bundle`, `symfony/uid`, `doctrine/doctrine-migrations-bundle` installiert
- [x] `Facility/` Slice: Einrichtungs-CRUD, Bereiche/Etagen, Einstellungen, `storageMode` (`database` vs. `file_zip`)
- [x] `Identity/` Slice: Benutzerkonten, Login, Rollen, Security Voter, Mandanten-Isolation
- [x] `StaffManagement/` Slice: Mitarbeiter-Stammdaten, Vertragsstunden, Startkonten (persistenzentkoppelt)
- [x] `WorkspaceStorage/` Slice:
  - `PlanningWorkspaceRepositoryInterface`
  - `DatabaseWorkspaceAdapter` (Doctrine + Multi-Plattform-Migrationen)
  - `FileSessionWorkspaceAdapter` (JSON/ZIP Export & Import inkl. Schema-Validierung, SHA-256, Zip-Slip-/Groessenschutz + Roundtrip-Tests)
  - Modus-Wechsel pro Einrichtung (`DB <-> ZIP` inkl. optionalem Loeschen operativer DB-Daten)

### Phase 3: Interaktiver Dienstplan

- [x] Wochen-Planungsmatrix in Twig + striktem TypeScript (`assets/`) + nativem CSS (`@layer`)
- [x] Tastaturfreundliche Zeiteingabe, Live-Berechnung (`/preview`, `/save` fuer Pause, Netto, Saldo) und Live-Konflikthinweise
- [x] Keyword-Farbgruppen, Bereichs-/Etagenfilter, 6 Detailstufen (rollengefiltert)
- [x] Zugaengliche `<dialog>`-Modals fuer Tagesdetails/Korrekturen und Toast-Feedback

### Phase 4: Reports, Zeiterfassung & Druck/PDF

- [x] `Reporting/` Slice mit dedizierten Read-DTOs (DSGVO-Filterung serverseitig)
- [x] Ansichten: Etagen-/Bereichsplan, Einzel-MA-Zeitraum, monatliche Zeiterfassung (dynamischer Monatsstatus + Bemerkungs-Override), Jahreszusammenfassung
- [x] Print-CSS (`@media print`) fuer sauberen DIN-A4 Quer-/Hochformat-Druck
- [x] Jahreswechsel-Assistent (Salden-Uebertrag ins Folgejahr fuer DB- und FileZip-Modus)

### Phase 4.5A - 4.5D: 6-Stufen-RBAC, Traeger, Pflicht-MFA, Self-Service & No-CLI-Betrieb

- [x] **4.5A:** 6-stufiges RBAC (`SuperAdmin`, `Admin`, `Carrier`, `Leitung`, `Planer`, `Mitarbeiter`), Traeger-Hierarchie, anpassbare `PermissionGroup`s, Delegationsgrenzen, Superadmin-Schutz, Last-Superadmin-Guard & Sicherheits-Audit-Log
- [x] **4.5B:** Pflicht-MFA fuer Superadmin & Admin (optional fuer alle anderen): TOTP, gehashte Einmal-Recovery-Codes & WebAuthn-Passkeys (passwortlos + Zweitfaktor)
- [x] **4.5C:** TOTP-Konfiguration (RFC 6238 Hinweis, Algorithmus SHA-1/SHA-256/SHA-512, Codelaenge 6/8, Periode 30s/60s; global konfigurierbar durch Superadmin, pro Nutzer bei Einrichtung gespeichert), Self-Service Passwort-/E-Mail-Aenderung, Trennung `APP_ENCRYPTION_KEY` von `APP_SECRET` (versioniert `v2:`) + Rotations- & Notfall-Breach-Reset
- [x] **4.5D:** Automatisches Erkennen fehlender DB-Tabellen / fehlendem Superadmin (saubere Meldung auf `/login`, selbstsperrendes `/setup` mit `APP_SETUP_TOKEN`-Schutz in `prod`), Superadmin-Wartungsbereich (`/admin/system`) fuer DB-Migrationen, Cache-Leerung, Schluesselrotation und Notfall-Breach-Reset mit verpflichtender Step-Up-Authentifizierung (Passwort + TOTP ODER Passkey)

### Phase 5A - 5C: Automatisierung, Auto-Scheduler & Post-Deploy-Migration

- [x] **5A:** Schichttypen, Qualifikationen/Springer, Wochenvorlagen, wiederkehrende Muster, rollende Dienste & Live-Besetzungspruefung (siehe `05-automatisierung-und-stempeluhr.md` Abschnitt 1)
- [x] **5B:** Regelbasierter Auto-Scheduler (Entwurfs-Generator mit ArbZG/JArbSchG-Pausen, 11h/12h-Ruhezeit, 4-Wochen-Freitags-Fairness, Ampelbericht) + `AutomationDomain`-Deptrac-Guard (siehe `05-automatisierung-und-stempeluhr.md` Abschnitt 2)
- [x] **5C:** Isolierte `deploy`-Firewall (`security: false` vor `main`), `DeployTokenPolicy`, DB-unabhaengiger `CacheDeployRateLimiter`, automatisierte Post-Deploy-Migrations-API (`POST /deploy/migrate` in `release.yml`) & manueller Browser-Fallback (`GET/POST /deploy`)

### Phase 6: Optionale Ist-Zeiterfassung (Stempeluhr) & Mitarbeiter-Bestaetigung

- [x] `TimeTracking/` Slice mit `TimeTrackingDomain`-Guard, Check-in/Pause/Check-out, ArbZG/JArbSchG-Mindestpausen-Pruefung, unveraenderlicher Revisionshistorie, verpflichtender Mitarbeiter-Bestaetigung/Einspruch & optionaler Ist-Zeit-Auswertung in Berichten (siehe `05-automatisierung-und-stempeluhr.md` Abschnitt 3)

### Phase 7A - 7C: Antraege, Diensttausch & 3-Ebenen-Zeitmodell

- [x] **7A:** `AbsenceRequests/` Slice mit `AbsenceRequestsDomain`-Guard: Urlaubs-/AZV-/RT-/Mehrzeitabbau-Antraege (tage-/stundenweise), Ferien-/Haus-Kontingente, datenschutzkonformer Kapazitaetskalender, Krankmeldungs-Assistent (`von - bis`), 1-Klick-Zeitkorrektur-Antraege & visuelle Abwesenheits-Badges im Wochenplan (siehe `05-automatisierung-und-stempeluhr.md` Abschnitt 4)
- [x] **7B:** Diensttausch mit individuellen Zeiten, Krankheitsvertretung & Schichtverlaengerung, nicht-blockierende Besetzungswarnungen, 1-Klick "Rest automatisch ergaenzen" direkt im Wochenplan & Monats-/Wochentags-Monatslimits im Auto-Scheduler (siehe `05-automatisierung-und-stempeluhr.md` Abschnitt 5)
- [x] **7C:** 3-Ebenen-Zeitmodell (Originalplan unangetastet + manuelle Ist-Korrektur im Plan-Modus + physisches Anwesenheitsprotokoll vs. Abrechnungszeit), Check-in/Check-out-Rueckfragen (inkl. aller 4 Kombinationen), Grund bei spontaner Mehrzeit, Pausen-Karenzzeit & Leitungs-Alarme (siehe `05-automatisierung-und-stempeluhr.md` Abschnitt 6)

### Phase 8A & 8B: Erweiterte Stammdaten, Flexible Arbeitswoche & Tagesereignisse

- [x] **8A:** Zeitraum-Vertragsphasen (`von - bis`), ungleichmaessige Tagesstunden-Verteilung (z. B. 4x 6h + 1x 8h), flexible 3-/4-Tage-Woche (fest, automatisch optimal oder aus Auswahl + `Frei` vs. externer Arbeitstag wie `IT-Tag`), Live-Restzeit-/Ueberplanungs-Anzeige im manuellen Wochenplan, Geburtsdatum (auto ArbZG/JArbSchG), Bildungsstand + Fachkraft-Flag, Kita-Zusatzfunktionen, Zusatzurlaub, Plan-Kuerzel & Ein-/Austritt inkl. anteiligem Urlaubsrechner (siehe `06-stammdaten-und-tagesereignisse.md` Abschnitt 1)
- [x] **8B:** Strukturierte Tagesereignisse & Vorlagen (`Springen` in Zielgruppe, `MPA`, `Homeoffice`, `Elterngespraech`, `Etagenbesprechung`, `Dienstberatung`, `Jour-Fixe`, Freitext), Mitarbeiter-Selbst-Eintragung (inkl. spontanes Aushelfen in anderer Gruppe) & exakte Gruppenabdeckungs-Wirkung im `StaffingCoverageEvaluator` (siehe `06-stammdaten-und-tagesereignisse.md` Abschnitt 2)

### Phase 9A & 9B: Heute-Dashboard, Onboarding, Mobile-UX & Produktions-Haertung

- [x] **9A:** Rollenabhaengiges Einrichtungs-Heute-Dashboard (`/facilities/{id}/dashboard`) ueber schlanke `Contracts`-Ports, intelligentes Post-Login-Routing fuer Einzel-Einrichtungs-Rollen, gefuehrte Schnellstart-Checkliste fuer neue Einrichtungen, Mobile-First-Navigation/Touch-Ziele (`44px`), gestapelte Responsive-Tabellen (`<= 768px`), mobile-sichere `<dialog>`-Modals, Skip-Link & `aria-current="page"` sowie eigene CSP-konforme Produktions-Fehlerseiten (`403`, `404`, `500`)
- [x] **9B:** IONOS Produktions- & Sicherheits-Haertung (strikte CSP & HTTP-Security-Header, `Cache-Control: no-store, private` fuer authentifizierte Seiten, Session-/Cookie-Haertung, konfigurierbarer Idle-Session-Timeout, `TRUSTED_PROXIES`, gehaertete `public/.htaccess`, rotierende Produktions-Logs via Monolog & IONOS Go-Live-/Backup-Checkliste in `docs/go-live-ionos.md`)

### Phase 10A: DB-Migrations-Fix, UX-Aufraeumen, Dynamische Einrichtungstypen, Info-Icons & Konten-UX

- [x] Kritischer Fix fuer `staff_members.staff_id` + automatischer `MigrationsSchemaSyncTest`
- [x] Doppelte Einrichtungs-Menueleiste bereinigen & Reihenfolge `Traeger` vor `Einrichtungen`
- [x] Dynamische Einrichtungstypen (Admin/Superadmin) inkl. Fallback-Typ beim Loeschen
- [x] Stempeluhr-Berechnungsgrundlage Standard `TrackedTime` (bei aktiver Stempeluhr) & CSP-sichere `(i)`-Info-Icons
- [x] Rollenabhaengige Konten-/Berechtigungsgruppen-Formulare & fiktive Traeger-Login-E-Mails (`[Personalnummer]@[Kuerzel].[Endung]`)
- [x] Siehe `docs/todo/07-ux-feinschliff-und-kiosk-login.md` Abschnitt 1

### Phase 10A.2: Zentrale Einrichtungs-Subnav, Card-/Badge-Overflow-Fix & Erweiterbare Multi-Qualifikationen

- [x] Zentraler `FacilitySubnavExtension` (`facility_subnav_context`) fuer lueckenlose, rollengenaue Einrichtungsnavigation auf allen Einrichtungs- und Unterseiten
- [x] Globale CSS-Fixes fuer Card-Header-, Titel- und Badge-Umbruch auf Berichte, Dashboard, Einrichtungen und mobilen Breakpoints
- [x] Einrichtungsspezifische eigene Qualifikationen (mit Fachkraft-Vorgabe) & eigene Kita-Zusatzfunktionen unter Einstellungen + dynamische Mehrfachzuordnung von Qualifikationen/Fachrichtungen & Zusatzfunktionen pro Mitarbeiter (DB & FileZip abwaertskompatibel)
- [x] Siehe `docs/todo/07-ux-feinschliff-und-kiosk-login.md` Abschnitt 1b

### Phase 10B: Praxis-Feinschliff, Mehrfach-Zeitbloecke, Direkt-Tausch/-Anpassung & Benachrichtigungs-Glocke

- [x] Eigene Mitarbeiter-Bemerkungen in der monatlichen Zeiterfassung
- [x] Beliebig viele Arbeitsbloecke / Unterbrechungen pro Tag (`Block 1`, `Block 2`, `Block 3+`, z. B. `07:30-13:30`, `14:00-16:00`, `16:15-17:30`) in Berechnung, Dienstplan, Stempeluhr & Zeiterfassung
- [x] Klare Trennung DB- vs. ZIP-Modus: ZIP-Import ("ZIP hochladen & weiterarbeiten") jederzeit prominent im ZIP-Modus; im DB-Modus kein verwirrender ZIP-Menuepunkt (Backup/Wechsel nur in Einstellungen)
- [x] Einrichtungs-Freigabe fuer Gesamtplan-Einsicht durch Mitarbeitende + strikte Beschraenkung auf den oeffentlichen Anzeigenamen (`shortName` / `displayName`) ohne persoenliche Details
- [x] Direkt-Interaktion im Wochenplan: Dienste anhaken -> **"Tauschen"** (mit Zeitvorschlag & Grund) oder **"Zeit anpassen"** (eigene Dienstzeit verschieben mit Grund -> Freigabe durch Planer/Leitung)
- [x] In-App-Benachrichtigungszentrum (**Glocke** im Header inkl. Ungelesen-Zaehler, Verlauf & Direktlinks)
- [x] Siehe `docs/todo/07-ux-feinschliff-und-kiosk-login.md` Abschnitt 2 & `docs/todo/08-benachrichtigungen-und-mailversand.md` Abschnitt 1

### Phase 10B.2: Kombi-Tagesnotizen (`|`), geraeumiges Tagesdetails-`<dialog>` & beliebige Ist-Korrektur-Bloecke (`3+`)

- [x] Multi-Token `|`-getrennte Tagesnotizen/Codes (`"W1 | Urlaub"`, `"Springer Mitte | Krank"`, `"MPA | DB | Jour-Fixe"`, `"ohnePause | Dienstberatung"`) durchgaengig in Rechenkern, Pausen, Konten/Zaehlern, DSGVO-Maskierung, Zeiterfassung, Gruppenabdeckung, Auto-Scheduler-Schutz & Keyword-Farben
- [x] Geraeumiges, 5-teiliges "Tagesdetails"-`<dialog>` mit Sticky-Header/-Footer, 2-Spalten-Desktop-Grid, Quick-Append-Code-Helfer & `timesheetRemarkOverride`
- [x] Beliebig viele (`3+`) Ist-Korrektur-Zeitbloecke (`actualAdditionalBlocks`) End-to-End inkl. `ShiftValidator`-Pruefung, Matrix-Badge (`+1`), DB-/FileZip-Roundtrip & Zeiterfassung
- [x] Siehe `docs/todo/07-ux-feinschliff-und-kiosk-login.md` Abschnitt 2b

### Phase 10C: Einrichtungs-Kiosk- / Karten-Login mit PIN & 1:1-Profilbildern

- [x] Dedizierte Einrichtungs-Loginseite mit Mehrspalten-Karten-Grid (alphabetisch / zuletzt eingeloggt, letzte Karte = normaler Login)
- [x] Optionaler, gehashter PIN-Login (mind. 4 Stellen) mit pro Traeger konfigurierbarer Merkdauer (Standard 30 Tage / unbegrenzt), strikt auf Ein-/Auschecken (Arbeitszeit + Pause) begrenzt
- [x] Optionale quadratische 1:1-Profilbilder pro Mitarbeiter (mit Initialen-Fallback)
- [x] Siehe `docs/todo/07-ux-feinschliff-und-kiosk-login.md` Abschnitt 3

### Phase 11A & 11B: Multi-Provider-E-Mail-Versand & Automatisierte Dienstplan-Zusendung

- [x] **11A:** Multi-Provider-E-Mail-Infrastruktur (`symfony/mailer`, `symfony/http-client`, `symfony/html-sanitizer`), `NotificationsDomain`-Guard, 3-Stufen-Konfigurationshierarchie (Einrichtung -> Traeger -> optionaler, durch Superadmin sperrbarer globaler Fallback), 6 Treiber (`smtp`, `smtp_oauth2`, `microsoft_graph`, `brevo_api`, `resend_api`, `sendmail`), AES-256-GCM-Verschluesselung aller Mail-Secrets inkl. automatischer Schluesselrotation (`SecretEncryptorInterface` & `SecretRotationParticipantInterface`), SSRF-/Fiktiv-Adress-Schutz sowie CSRF-/Voter-geschuetzter Test-Mail-Diagnose
- [x] **11B:** Ereignisgesteuerter Mail-Versand ueber die 5 Trigger (Benachrichtigungen inkl. Vier-Augen-Zeitkorrektur, Antragsentscheidungen, eigene Dienstplanaenderungen per Diff, Dienstplan "Fertigstellen & Senden" mit Nutzer-Opt-In unter `/account/security` und strenger Datenisolation, optionales Self-Service "Passwort vergessen" mit 60-Min-SHA-256-Einmal-Token, Rate-Limiting, Non-Enumeration & MFA-Erhalt)
- [x] Spezifikation & Fortschritt siehe `docs/todo/08-benachrichtigungen-und-mailversand.md` Abschnitte 2 & 3

### Go-Live Pre-Flight Hardening & Vollstaendige Dokumentation

- [x] Oeffentliche Pflichtseiten `/impressum` (DDG) & `/datenschutz` (DSGVO, IONOS-AVV, Cookies/Sessions, Sec. 16 Abs. 2 ArbZG) inkl. Footer-Links und Superadmin-Editor (`/admin/legal`)
- [x] Durchgaengiges Brute-Force-Throttling (`CacheAuthRateLimiter`) fuer `/login`, `/kiosk/{facilityId}/password-login` und `/mfa/verify`
- [x] Verbindliche Anwendungs-Zeitzone `APP_TIMEZONE=Europe/Berlin` in `Kernel::boot()` & `SystemClock` sowie einheitliche UTC-Normalisierung fuer Ablauf-Zeitstempel
- [x] Strukturiertes deutsches Benutzerhandbuch (`docs/benutzerhandbuch/`), Entwickler-Dokumentation (`docs/entwickler/`) und gegen `debug:router` verifizierte `docs/url-uebersicht.md`

### Phase 10C.2: Kiosk-Feinschliff (Brutto/Netto/Live-Mehrzeit, `/kiosk`-Einstieg, Logout-Redirect & PWA)

- [x] Vollstaendige Live-Anzeige auf `/kiosk/{facilityId}/punch` & Stempeluhr: geplanter Dienst, Brutto-Anwesenheit, alle Pausen (gestempelt & wirksam), Netto-Arbeitszeit und Live-Mehrzeit (`+/-`) in ruhiger 5-Spalten-Kennzahlenleiste (`.punch-metrics-bar`)
- [x] Datenschutzsicherer `/kiosk`-Einstieg (Auto-Redirect fuer gemerkte Geraete/eingeloggte Nutzer + merkbarer `kioskCode`), Link auf `/login` & Dashboard-Shortcut
- [x] Kiosk-Origin-Logout-Redirect (Ruecksprung auf `/kiosk/{facilityId}` auch nach normalem E-Mail/Passwort-Login ueber die Kiosk-Seite) & Einstellungs-Hinweis
- [x] Installierbare Kiosk-PWA (dynamisches Manifest, datenschutzkonformer Network-Only Service Worker unter isolierter `kiosk_pwa`-Firewall, 20 eigene App-/Kiosk-Icons unter `public/brand-icons/` ohne Apache-`/icons/`-Kollision, CSP `manifest-src`/`worker-src`)

### Phase 10C.3 [Umgesetzt]: Kiosk-Logout-Garantie, Login-/Passkey-CSRF-Resilienz, Fruehstart-Gruende, Tagesgleiche Eigenanpassung & ParaTest

- [x] Kiosk-Origin-Logout-Garantie fuer alle Kiosk-Anmeldungen (PIN & E-Mail/Passwort inkl. MFA, abgelaufenem CSRF-Token und Inaktivitaets-Timeout) mit expliziter Bindung an `security.event_dispatcher.main` und Bereinigung bei normalem `/login`
- [x] Klar sichtbarer Link/Button **"Zur normalen Anmeldung"** (`/login`) auf `/kiosk` und `/kiosk/{facilityId}`
- [x] Graceful Expired-CSRF-Wiederherstellung (deutscher Hinweis, kein Brute-Force-Zaehler), automatischer Passkey-CSRF-Refresh (`GET /login/csrf-refresh`) & gemeinsamer CSP-sicherer 20-Minuten-Idle-Auto-Refresh fuer `/kiosk/{facilityId}` und `/login` (`docs/todo/07-ux-feinschliff-und-kiosk-login.md` Abschnitt 3.4)
- [x] Kita-Begruendungskatalog (`TimeTrackingReasonPresets`) fuer fruehen Check-in, spaeten Check-out, ungeplante >6h/4,5h-Mehrzeit ohne Pause & tagesgleiche Eigenanpassung (Freitextfeld nur bei `"Sonstiges"` sichtbar & Pflicht)
- [x] Revisionssichere tagesgleiche Abrechnungsanpassung (`SameDayBillingAdjustmentPolicy`) innerhalb unveraenderlicher physischer Stempelgrenzen mit Pflichtgrund, Wahrheitsbestaetigung, ArbZG-Neuberechnung, `TimeRecordRevisionEntity` (`employee_same_day_adjustment`) & smartem Check-out-Hinweis bei frueher Ankunft + Minus-Saldo
- [x] Rector-Audit (`rector.php` PHP-8.3-/Symfony-7.4-/ORM-3.3-sicher), Vite-IPv4-Binding (`127.0.0.1`) & parallele Testausfuehrung mit `brianium/paratest` inkl. vollstaendiger `TEST_TOKEN`-Isolation (`composer test`, `test-single`, `test-debug`, `test-coverage`)

### Spaetere optionale Ausbaustufen (Backlog)

- [ ] Eigenes Arbeitsdateiformat `.dpz` im Datei-Modus inkl. optionaler AES-256-GCM-Verschluesselung und abwaertskompatiblem `.zip`-Import
- [ ] Serverseitiger PDF-Export (`dompdf/dompdf`) zusaetzlich zum DIN-A4-Browser-Print-CSS
- [ ] PHPStan-Upgrade von Level 6 auf Level 8 (Spaetphase nach Feature-Abschluss)

## 2. Arbeitsregeln fuer Antigravity & neue Chats

1. **Kontext klein halten:** Pro Aufgabe immer einen frischen Chat fuer genau einen Meilenstein / einen Vertical Slice starten und nur die relevanten `docs/todo/*.md` einbinden.
2. **Kein Over-Engineering:** Erst wenn Fachlogik stabil und getestet ist, UI und Komfortfunktionen ausbauen.
3. **Alle Qualitaetschecks nach jeder Aufgabe (einzeln nacheinander, niemals verkettet):**
   1. `composer rector-check` (bei Funden vorsichtig `composer rector-fix` und PHP-8.3-Kompatibilitaet pruefen)
   2. `composer cs-fix`
   3. `composer cs-check`
   4. `composer analyse`
   5. `composer deptrac`
   6. `composer lint-twig`
   7. `composer lint-yaml`
   8. `composer test-8` (paralleler ParaTest-Lauf ohne Xdebug/Coverage; `composer test-single` fuer Einzelfiles, `composer test-debug` fuer Xdebug, `composer test-coverage` nur bei Bedarf)
   9. `npm run fix:biome`
   10. `npm run chk:biome`
   11. `npm run typecheck`
   12. `npm run chk:unused`
   13. `npm run build`
   14. Zum Abschluss: `composer db-migrate` und `composer cache-clear`
4. **Commit-Format:** Conventional Commits (`feat(shift-planning): ...`, `fix(...)`, `refactor(...)`) mit `[EN]` und `[DE]` Erklaerung, ausschliesslich ASCII-`-` und gerade Anfuehrungszeichen.

### Phase 12A [Umgesetzt]: Fortlaufende Mehrjahresplanung ohne Einzeljahr-Lock & konfigurierbarer Jahresabschluss-Stichtag (`31.12.` / `31.07.` Kita-Jahr)

- [x] **Pure Domain (`SharedKernel\Domain`):** `AnnualCutoffDate` und `AnnualSummaryPeriod` (Default `31.12.`, Kita-Jahr `31.07.` sowie beliebige gueltige Stichtage inkl. Schaltjahr-Klemmung fuer `29.02.`, Ablehnung unmoeglicher Daten, lueckenlose ISO-8601-Wochenpartitionierung ueber Donnerstag)
- [x] **Traeger-Standard & Einrichtungs-Ueberschreibung:** `annual_summary_cutoff_month` / `annual_summary_cutoff_day` auf `carriers` (Default `12`/`31`) und nullable auf `facility`, Multi-Plattform-Migration `Version20261217160000` (MariaDB/MySQL & SQLite, 0 Schema-Diff), Vererbung ueber `DoctrineFacilityDirectory` -> `FacilitySummary` sowie CSP-sichere UI-Steuerung (`cutoff-controls.ts`) unter `/carriers` und `/facilities/{id}/settings`
- [x] **Fortlaufende Mehrjahresplanung & Dual-Storage:** Einstieg `/schedule` ueber `ClockInterface::now()`, nahtlose KW-/Jahresgrenzen-Navigation (`KW 53/2026 <-> KW 01/2027`) inkl. Jahres-Wahlschalter, `MultiYearWorkspaceCatalogInterface`, automatische Personal-Uebernahme beim Vorplanen neuer Jahre, durchgaengige laufende Salden ueber Dezember -> Januar innerhalb eines Kita-Jahres (`31.07.`) sowie Mehrjahres-`.zip`-Buendelung (`additional_years`) in `FileSessionWorkspaceAdapter` / `ZipWorkspaceArchiveCodec` bei 100 % Abwaertskompatibilitaet zu Einzeljahr-`.zip`-Dateien
- [x] **Periodenbasierte Berichte & nicht-destruktiver Jahreswechsel:** `AnnualWorkspaceProjectionService::projectPeriod()`, `/reports/annual-summary` + `/reports/annual/{year}` mit Perioden-Auswahl und Stichtag-Anzeige, Monats-Zeiterfassung & Bereichsplan mit freier Jahreswahl und Stichtags-Uebertrag, sowie nicht-destruktiver Jahreswechsel-Assistent (erhaelt abgeschlossene Perioden dauerhaft lesbar und bewahrt bereits vorgeplante Wochen im Zieljahr)
- [x] **Testabdeckung:** `AnnualCutoffDateTest`, `MultiYearRollingBalanceTest`, `ContinuousMultiYearAndCutoffWorkflowTest` sowie erweiterter `MigrationsSchemaSyncTest`

### Phase 12B [Umgesetzt]: Optionale Wochenend-Eventplanung (Sa/So, strikt manuell als Standard) & Lese-Vorschau "Heute & Naechster Dienst" auf Kiosk & Stempeluhr

- [x] **7-Tage-Domain & Rechenkern (`SharedKernel`, `Contracts`, `ShiftPlanning`):** `IsoWeek::saturday()` / `sunday()` / `dayDate()` / `allDays()`, abwaertskompatible 5-/7-Tage-Unterstuetzung in `DayEntryRecord`, `WeekScheduleRecord::hasWeekendEntries()`, `WeeklyCalculationInput`, `EmployeeWeekDraft`, `StaffEmploymentResolver` und `WeeklyBalanceCalculator` (Wochen-Soll bleibt strikt Mo-Fr; Samstags-/Sonntags-Nettostunden inkl. gesetzlicher ArbZG-/JArbSchG-Pausen fliessen direkt als Ist/Ueberstunden ein) sowie erweiterte 11h-/12h-Ruhezeitpruefung (`ShiftValidationErrorCode::RestPeriodViolation`) ueber `Fr -> Sa -> So -> Mo` in `ShiftValidator`
- [x] **Strikte Automatisierungs-Leitplanke (`Automation`, `ShiftPlanning`):** `AutoScheduleSolver`, `"Rest automatisch ergaenzen"`, Wochenvorlagen (`saveWeekAsTemplate` / `applyWeekTemplate`), wiederkehrende Muster und rollende Dienste bleiben standardmaessig strikt auf **Montag bis Freitag (`1..5`)** beschraenkt, schuetzen manuelle Sa/So-Schichten vor Ueberschreibung und respektieren deren Ruhezeiten (`So -> Mo`, `Fr -> Sa`). Nur ueber eine standardmaessig deaktivierte Einzel-Opt-In-Checkbox (`includeWeekend: bool = false`, `"Wochenende (Sa/So) ausnahmsweise automatisch mitplanen"`) darf der Auto-Scheduler / `"Rest automatisch ergaenzen"` offene Wochenend-Bedarfe fuer diesen Lauf ergaenzen
- [x] **Wochenplan-UI, Berichte & Dual-Storage (`ShiftPlanning`, `Reporting`, `WorkspaceStorage`):** Standardmaessig schlanke Mo-Fr-Matrix mit Toolbar-Schalter `"Wochenende (Sa/So) einblenden"`, automatischem Aufklappen & Schutz bei vorhandenen Sa/So-Eintraegen, nativer CSS-Wochenend-Toenung (`color-mix()`), 7-Tage-Unterstuetzung in Bereichsplan (auto-expand bei Wochenend-Eintraegen oder `?weekend=1`), Einzel-Zeitraumplan, Monats-Zeiterfassung (volle Ausweisung gearbeiteter Wochenendtage mit `00:00` Soll und `+Delta`, freie Wochenenden bleiben kompakt), Jahreszusammenfassung sowie abwaertskompatiblem DB- und `FileZip`-Roundtrip ohne DB-Schema-Migration
- [x] **Reine Lese-Vorschau "Heute & Naechster Dienst" auf Kiosk & Stempeluhr (`Contracts`, `ShiftPlanning`, `WorkspaceStorage`, `TimeTracking`):** Neue reine DTOs (`PlannedShiftPreview`, `EmployeeUpcomingScheduleSummary`), `NextPlannedShiftResolver` (21-Tage-Vorausschau ueber Wochen- und Jahresgrenzen, wochenend-bewusst: Freitag -> Montag oder Samstag/Sonntag bei Event-Schicht, Hinweis `"Dazwischen: Urlaub"`, strikte Filterung privater/sensibler Notizen), 7-Tage-Unterstuetzung inkl. `additionalBlocks` in `WorkspacePlannedShiftLookup` und `LiveDayWorkSummaryCalculator`, sowie strikt schreibgeschuetzte 2-Spalten-Leiste (`_upcoming_schedule_strip.html.twig`, null Links auf `/schedule` -> 100 % Kiosk-Firewall-konform) auf `/kiosk/{facilityId}/punch` und `/facilities/{facilityId}/time-tracking`
- [x] **Testabdeckung:** `NextPlannedShiftResolverTest`, erweiterte `WeeklyBalanceCalculatorTest`, `ShiftValidatorTest`, `AutoScheduleSolverTest` sowie End-to-End-Funktionaltest `WeekendPlanningAndKioskSchedulePreviewTest` (DB-Wochenendplanung, Ueberstunden/Berichte, Automatisierungs-Guardrail, FileZip-Roundtrip mit 0 DB-Zeilen, Kiosk-Lese-Vorschau Freitag -> Montag vs. Samstag Sommerfest & Samstags-Check-in)

### Phase 13A [Umgesetzt]: Admin/SuperAdmin E-Mail-Aenderung, 3-Wege-Dienstplaner-Modell & Vollstaendiger Konten-Offboarding-Lebenszyklus mit Cron-Aufbewahrung (8-10 Jahre)

- [x] **Admin-/SuperAdmin-E-Mail-Aenderung (`Identity`):** Unter `/accounts/{id}/edit` koennen `ROLE_ADMIN` und `ROLE_SUPER_ADMIN` (unter strenger Rollenhierarchie: `Admin` kann niemals `SuperAdmin` bearbeiten; `Leitung`/`Traeger` erhalten `403`) die Login-E-Mail-Adresse normalisiert und eindeutig aktualisieren. Die interne Benutzer-UUID bleibt erhalten, sodass bestehende TOTP-Secrets, Wiederherstellungscodes und WebAuthn-Passkeys nahtlos weiterfunktionieren; jede Aenderung wird unveraenderlich im Sicherheits-Audit-Log (`user.email_changed_by_admin`) protokolliert
- [x] **Sauberes 3-Wege-"Dienstplaner"-Modell (`Contracts`, `SharedKernel`, `Reporting`, `Identity`):** Klare Trennung zwischen Rolle (`ROLE_PLANER`/`ROLE_LEITUNG`/`ROLE_MITARBEITER`) und optionaler `linkedStaffId` mit explizitem Hilfetext in den Konten-Formularen (`"Leer lassen fuer externe Planer oder reine Verwaltungs-Leitung ohne eigene Schichten/Stempeluhr."`). Externe Planer (`linkedStaffId = null`) planen ohne persoenliche Stempeluhr-/Antrags-/Kiosk-Eintraege; verknuepfte Planer (`linkedStaffId != null`) nutzen eigene Stempeluhr, Kiosk-PIN, eigene Antraege und eigene Monats-Zeiterfassung (`EmployeeViewOwnRecords` fuer `ROLE_PLANER` auf eigenes Konto begrenzt); reine Verwaltungs-Leitungen gelangen ueber `Stempeluhr` direkt auf `/time-tracking/overview` statt auf einen leeren Mitarbeiter-Hinweis
- [x] **Konten-Offboarding-Lebenszyklus & sofortige Read-Only-Sperre (`AccountLifecyclePolicy`, `Version20261217190000`, `ActiveAccountEnforcementSubscriber`):** Erweiterung von `app_user` um `access_end_date`, `deactivated_at`, `deactivation_reason`, `scheduled_deletion_at` und `anonymized_at` (Multi-Plattform-Migration MariaDB/MySQL & SQLite mit 0 Schema-Diff). Am Austrittsdatum selbst bleibt der Zugang bis `23:59 Uhr` aktiv; ab dem Folgetag blockieren `ActiveUserChecker`, `ActiveAccountEnforcementSubscriber` (sofortige Session-Invalidierung ohne DB-Schreibzugriff), `KioskController` (Kartenraster + PIN + Passwort ohne DB-Mutation), `PasskeyLoginController`, `PasswordResetService`, `DoctrineMailRecipientLookup` und alle Voter lueckenlos. Schutz des letzten aktiven Superadmins gegen Sperrung und Austritts-/Loeschdaten sowie saubere Reaktivierung vor Anonymisierung
- [x] **Professionelle Cron-gesteuerte 8-10-Jahre-Aufbewahrung (kein Poor-Man's-Cron):** `ProcessAccountRetentionHandler` (Finalisierung abgelaufener Austrittsdaten + DSGVO-Anonymisierung faelliger Nicht-Superadmin-Konten auf `deleted-<uuid>@anonymized.invalid` / `"Geloeschtes Konto"` inkl. Loeschung von Passkeys, TOTP, Recovery-Codes, Reset-Tokens, Kiosk-PINs/Enrollments & Avataren bei vollstaendigem Erhalt historischer FK-Integritaet). Ausfuehrbar ueber: (1) isolierten `cron`-Firewall-Endpunkt `POST /cron/account-retention` (`CronTokenPolicy` >= 32 Zeichen, fail-closed `503`, strikt Header-basiert `Authorization: Bearer` / `X-Cron-Token`, Query-Tokens ignoriert, `CacheCronRateLimiter` 10/15 Min. -> `429`, `dry_run=1` fuer `cron-job.org`), (2) Symfony CLI `app:identity:process-retention` (`--dry-run`), und (3) Superadmin-Karte **"5. Konten-Aufbewahrung & Cron-Status"** unter `/admin/system` mit Dry-Run-Vorschau und CSRF-geschuetztem manuellem Ausloeser (`POST /admin/system/account-retention/run`)
- [x] **Dokumentation & Testabdeckung:** Neues Benutzerhandbuch-Kapitel `docs/benutzerhandbuch/07-rollen-dienstplaner-und-kontenlebenszyklus.md`, aktualisierte `docs/README.md`, `docs/benutzerhandbuch/02-admin-traeger-und-einrichtungen.md`, `docs/entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md`, `docs/go-live-ionos.md` (inkl. `cron-job.org`-Anleitung) und `docs/url-uebersicht.md` sowie Unit- und End-to-End-Tests (`AccountLifecyclePolicyTest`, `CronTokenPolicyTest`, `UserLifecycleAndPlannerModelWorkflowTest`, erweiterter `MigrationsSchemaSyncTest`)

### Phase 13B [Umgesetzt]: Revisionssichere manuelle Mehrzeit-Gutschriften durch Einrichtungsleitung (z. B. nachgearbeitete MPA / Heimvorbereitung / Sonderarbeit)

- [x] **Pure Domain & Kita-Vorlagen (`Contracts\Workspace`, `TimeTracking\Domain`):** Unveraenderliches `OvertimeCreditRecord` (`id`, `facilityId`, `staffId`, `creditDate`, `minutes` `1..1440`, `reasonPreset`, `reason`, `grantedByUserId`, `grantedByName`-Snapshot, UTC-`grantedAt`, optionale Stornierungsfelder `revokedAt`/`revokedByUserId`/`revokedByName`/`revocationReason`, `isActive()`, `effectiveMinutes()`, `isoYear()`, `isoWeek()`) sowie `OvertimeCreditPolicy` & `OvertimeCreditReasonPresets` (6 Kita-1-Klick-Vorlagen, Freitextpflicht `>= 3` Zeichen ausschliesslich bei `"Sonstiges"`, Verbot von `00:00` / `> 24:00`, Pflicht-Stornierungsgrund ohne stilles Hard-Delete)
- [x] **Dual-Storage Persistenz & Multi-Plattform-Migration (`WorkspaceStorage`, `migrations/Version20261217200000.php`):** Doctrine-Entity `OvertimeCreditEntity` (Tabelle `overtime_credits` mit Indizes `(facility_id, credit_date)` und `(facility_id, staff_id, credit_date)`, 0 Schema-Diff auf SQLite & MariaDB/MySQL), `DelegatingOvertimeCreditRepository` (`DoctrineOvertimeCreditRepository` + `FileSessionOvertimeCreditRepository`), revisionssicheres Upsert in `DatabaseWorkspaceAdapter` sowie vollstaendige Mehrjahres-`FileZip`-Serialisierung (`overtime_credits` in Root & `additional_years`, 100 % abwaertskompatibel zu Bestands-`.zip`-Archiven ohne `overtime_credits`, erhalten bei `DB <-> FileZip`-Moduswechseln)
- [x] **Minutengenaue Salden-Integration ohne Soll-Verfaelschung (`ShiftPlanning`, `Reporting`, `TimeTracking`):** Reine Netto-Mehrzeit (`+HH:MM`) direkt in `WeeklyBalanceCalculator` (`WeeklyCalculationInput::$overtimeCreditMinutes`), `WeekScheduleCalculatorService` (dezent angezeigter Hinweis `+HH:MM h Mehrzeit-Gutschrift`), `AnnualWorkspaceProjectionService::projectPeriod()` (strikte Stichtags-Abgrenzung `period.startDate <= creditDate <= period.endDate` fuer `31.12.` und `31.07.` Kita-Jahr), Monats-Zeiterfassung (`BuildEmployeeTimesheetHandler` inkl. druckfreundlichem Abschnitt), Jahreszusammenfassung (eigene Spalte `Gutschriften`), Jahreswechsel (`ExecuteYearRolloverHandler`) sowie persoenlicher Mitarbeiter-Stempeluhr (`/facilities/{facilityId}/time-tracking` mit strenger DSGVO-Isolation)
- [x] **RBAC, Audit-Log, Benachrichtigungen & CSP-sichere Verwaltungs-UI:** Neue facility-bezogene Berechtigung `Permission::OvertimeCreditManage` (ausschliesslich `SuperAdmin`, `Admin`, `Carrier`, `Leitung`; `Planer` und `Mitarbeiter` erhalten stets `403 Forbidden`), Sicherheits-Audit-Log-Aktionen (`overtime_credit.granted`, `overtime_credit.revoked`), In-App- & E-Mail-Benachrichtigungen (`NotificationType::OvertimeCreditGranted` / `OvertimeCreditRevoked`), Verwaltungsseite `/facilities/{facilityId}/overtime-credits` (Subnav + Link aus Team-Stempelzeiten), CSP-sicheres TypeScript (`assets/time-tracking/overtime-credits.ts`, verstecktes Freitextfeld bis `"Sonstiges"`, `<dialog>`-Stornierungsmodal) und natives CSS
- [x] **Dokumentation & Testabdeckung:** Aktualisierte Handbuecher (`05-stempeluhr-kiosk-und-antraege.md`, `06-berichte-zeiterfassung-und-jahreswechsel.md`), Entwickler-Doku (`02-domain-rechenkern-und-datenmodell.md`) und `url-uebersicht.md` sowie `OvertimeCreditPolicyTest`, erweiterte `WeeklyBalanceCalculatorTest`, `FacilitySubnavConsistencyTest`, `MigrationsSchemaSyncTest` und End-to-End-Funktionaltest `OvertimeCreditWorkflowTest`

### Phase 13C [Umgesetzt]: Konfigurierbarer E-Mail-Versandumfang fuer "Fertigstellen & Senden" (Eigener Plan / Eigener Bereich / Gesamte Einrichtung), Traeger-Sperre, strikte DSGVO-Maskierung & 1-zu-1-Einzel-E-Mails

- [x] **Pure Domain Enum & Aufloesungspolicy (`SharedKernel\Domain\SchedulePublishEmailScope`):** String-backed PHP-8.3-Enum mit `OwnOnly` (`'own_only'`, Datenschutz-Standard), `OwnArea` (`'own_area'`) und `EntireFacility` (`'entire_facility'`), Klartext-Labels, Planer-Badge-Hinweisen sowie reiner Aufloesungslogik `resolveEffectiveSchedulePublishEmailScope()` (Traeger-Sperre `allowFacilityScheduleEmailScopeOverride = false` ueberschreibt stets veraltete Einrichtungs-Overrides; sonst greift optionaler Einrichtungs-Override vor Traeger-Standard bzw. `OwnOnly` ohne Traeger)
- [x] **Persistenz, Contracts, Multi-Plattform-Migration & Settings-UI (`Facility`, `Contracts`, `migrations/Version20261217210000.php`):** Neue Spalten `carriers.schedule_publish_email_scope` (`VARCHAR(32) DEFAULT 'own_only' NOT NULL`), `carriers.allow_facility_schedule_email_scope_override` (`BOOLEAN`/`TINYINT(1) DEFAULT 1 NOT NULL`) und `facility.schedule_publish_email_scope_override` (`VARCHAR(32) DEFAULT NULL`) inkl. MariaDB/MySQL- & SQLite-Migration (0 Mapping-Fehler, 0 Schema-Diff), vollstaendiger Exposition ueber `CarrierSummary` / `FacilitySummary`, Traeger-Verwaltungs-UI (`/carriers`), Einrichtungs-Einstellungen (`/facilities/{id}/settings` mit Schreibschutz-Anzeige & serverseitiger Ablehnung manipulierter POST-Overrides bei Traeger-Sperre) sowie aktivem Versandumfangs-Badge im Wochenplan & im "Fertigstellen & Senden"-Dialog (`templates/schedule/week.html.twig`)
- [x] **DSGVO-maskierter Mail-Content-Builder & 1-zu-1-Einzel-E-Mail-Privatsphaere (`ShiftPlanning\Domain`, `ShiftPlanning\Application\PublishWeekSchedule`, `Notifications`):** Neuer reiner Domain-Builder `PublishedScheduleEmailContentBuilder` + `PublishedScheduleEmailContent` fuer `OwnOnly`, `OwnArea` (mit datenschutzsicherem Fallback auf `OwnOnly` bei fehlender Bereichszuordnung) und `EntireFacility` (nach Bereichen gruppiert inkl. `"Ohne Bereich"`, `Mo-Fr` plus `Sa/So` nur bei vorhandenen Wochenend-Eintraegen). Harte DSGVO-Maskierung in HTML & Reintext: Kolleginnen ausschliesslich unter `publicScheduleName()`, nur geplante Arbeitszeitfenster + operatives `Springen -> Bereich`, einheitlich neutrales `"Abwesend"` fuer alle Krankheits- und Urlaubs-/Abwesenheitsarten, keinerlei private Notizen, Zeiterfassungs-Overrides, MPA-Notizen, Salden oder E-Mail-Adressen. Strikt 1-zu-1-Einzel-E-Mail pro berechtigtem aktivem Konto (ohne `Cc`/`Bcc`, deaktivierte/abgelaufene Konten aus Phase 13A ausgeschlossen)
- [x] **Dokumentation & Testabdeckung:** Aktualisierte Handbuecher (`02-admin-traeger-und-einrichtungen.md`, `04-dienstplanung-und-automatisierung.md`) und Entwickler-Doku (`02-domain-rechenkern-und-datenmodell.md`, `03-sicherheit-authentifizierung-und-verschluesselung.md`) sowie `SchedulePublishEmailScopeTest`, `PublishedScheduleEmailContentBuilderTest` (inkl. umfassender DSGVO-Negativ- und XSS-Escaping-Pruefungen), erweiterter `MigrationsSchemaSyncTest` und End-to-End-Funktionaltest `SchedulePublishEmailScopeWorkflowTest`

### Phase 13D [Umgesetzt]: Interaktiver CSP-konformer 1:1-Profilbild-Cropper im Browser, automatische Verkleinerung (> 2 MB) & einheitliche serverseitige WebP-Konvertierung mit Sicherheits-Haertung

- [x] **Einheitliche Profilbild-Upload-Stellen (`Identity`, `templates/components/`):** Vollstaendiger Audit aller Profilbild-Upload- und Auslieferungsstellen (`/account/security`, `/accounts/{id}/edit`, `GET /account/avatar/{userId}`, `GET /kiosk/{facilityId}/avatar/{userId}`, `DeleteUserHandler`, `ProcessAccountRetentionHandler`). Vereinheitlichung auf zwei wiederverwendbare CSP-konforme Twig-Partials (`templates/components/_avatar_crop_dialog.html.twig` zentral in `templates/base.html.twig` und `templates/components/_avatar_upload_card.html.twig` fuer Self-Service und Kontoverwaltung)
- [x] **Nativer CSP-sicherer 1:1-Browser-Cropper (`assets/avatar-cropper.ts`, `assets/app.ts`, `assets/styles/app.css`):** Leichtgewichtiger Vanilla-TypeScript-Cropper ohne externe npm-Abhaengigkeiten mit `<dialog>`, `<canvas>`, Pointer Events (`touch-action: none`), Zoom-Slider (`100 %-400 %`), Mausrad, Tastatursteuerung (`Pfeiltasten`, `+`/`-`, `0`), Kreis-Hilfslinie fuer Kiosk-Karten, Sofort-Vorschau-`<canvas>` und **"Ausschnitt anpassen"**-Nachbearbeitung. Vollstaendig kompatibel mit striktem `img-src 'self'` ohne `blob:`- oder `data:`-Bild-URLs (`createImageBitmap()` fuer Rasterbilder, eigener binaerer ICO-Decoder fuer PNG-/DIB-Frames, isolierter `DOMParser` + nativer `Path2D`-SVG-Rasterizer ohne DOM-Injection/`innerHTML`). Adaptiver `512 x 512 px`-WebP-Export (`0.86 -> 0.76 -> 0.66 -> 0.56`, garantiert `<= 2 MB`, PNG-Fallback) mit direkter Rueckuebergabe an `<input type="file">` ueber `new DataTransfer()`
- [x] **Einheitliche serverseitige PHP-8.3-`ext-gd`-WebP-Pipeline & Sicherheits-Haertung (`SharedKernel\Infrastructure\Image\AvatarImageProcessor`, `ProcessedAvatar`, `AvatarStorageService`):** IONOS-Shared-Hosting-kompatible Bildverarbeitung ohne Imagick/CLI-Binaries: 12-MB-Rohupload-Obergrenze inkl. `UPLOAD_ERR_INI_SIZE`/`UPLOAD_ERR_FORM_SIZE`-Behandlung, Decompression-Bomb-Schutz (`<= 8000 px`, `<= 25 MP` vor Pixelpuffer-Allokation), strikte Magic-Byte-Erkennung (JPEG inkl. EXIF-Orientierungskorrektur via `php://temp`, PNG, GIF, WebP, BMP, AVIF, ICO inkl. eingebettetem PNG & 24-/32-Bit-DIB), harte Ablehnung serverseitig eingereichter Roh-SVGs/Skripte, automatischer 1:1-Mittelzuschnitt, Alpha-erhaltendes Resampling auf `<= 512 x 512 px`, automatisches DSGVO-EXIF-/GPS-Stripping, adaptive WebP-Kompression garantiert `<= 2 MB`, einheitliche `.webp`-Speicherung ausserhalb `public/` sowie automatische Bereinigung aller Alt-/Legacy-Dateien (`.jpg`, `.jpeg`, `.png`, `.gif`) bei Ersetzung/Loeschung unter Erhalt der Auslieferung bestehender Altbilder bis zur Ersetzung
- [x] **Test-Runner, Tests & Dokumentation:** Automatische `gd`-Extension-Aktivierung in `bin/phpunit` und `bin/paratest`, umfassende Unit-Tests (`AvatarImageProcessorTest`: JPEG/PNG-Alpha/GIF/BMP/WebP/ICO-PNG/ICO-DIB32, >2-MB-Auto-Resize-Nachweis, SVG-/PHP-/HTML-/Corrupt-/12-MB-/Decompression-Bomb-Negativtests), End-to-End-Funktionaltests (`AvatarUploadWebpAndCropperWorkflowTest` ueber `/account/security` und `/accounts/{id}/edit`) sowie vollstaendige Aktualisierung von Benutzer- und Entwickler-Dokumentation (`03-stammdaten-und-arbeitszeitmodelle.md`, `05-stempeluhr-kiosk-und-antraege.md`, `03-sicherheit-authentifizierung-und-verschluesselung.md`, `04-frontend-styling-und-csp.md`)

### Phase 14A [Umgesetzt]: Fix Mail-Statusanzeige auf `/admin/mail-settings` + vollstaendiger Entwurf-/Freigabe-Workflow ("Woche speichern" privat ohne Benachrichtigungen vs. "Freigeben & Benachrichtigen" mit Zellen-Diff-Highlighting & strikter Mitarbeiter-Sichtbarkeitstrennung)

- [x] **Bugfix `/admin/mail-settings` "Aktiver Versandstatus (3-Stufen-Hierarchie)" (`Notifications`):** Neue globale Statusaufloesung `MailConfigurationResolver::resolveGlobalPageStatus()` fuer `MailSettingsController::globalIndex()` und ueberarbeitete Statuskarte in `templates/notifications/mail_settings.html.twig`: Zeigt auf `/admin/mail-settings` nun korrekt `"Globaler E-Mail-Ausgang aktiv"` samt Treiber, Absender und Fallback-Status (`globalFallbackAllowed` erlaubt vs. fuer Traeger/Einrichtungen gesperrt), statt bei gesperrtem Mandanten-Fallback faelschlicherweise `"E-Mail-Versand deaktiviert"` anzuzeigen; `"E-Mail-Versand deaktiviert"` erscheint ausschliesslich bei tatsaechlich deaktiviertem globalem Versand. Mandanten-3-Stufen-Aufloesung auf Traeger-/Einrichtungsebene bleibt unberuehrt. Abgesichert durch Regressionstest in `MailConfigurationWorkflowTest`
- [x] **Reines Entwurf- vs. Freigabe-Datenmodell & Zellen-Diff-Engine (`Contracts\Workspace`, `ShiftPlanning\Domain`):** Neues unveraenderliches Wertobjekt `PublishedWeekSnapshot` und Erweiterung von `WeekScheduleRecord` (`publishedAt`, `publishedByUserId`, `publishedSnapshot`, `isPublished()`, `publishedAsWeekRecord()`, `withDraftContent()`, `withPublicationMetadata()`, `markPublished()`). Neue Domain-Typen `WeekPublicationStatus` (`Empty`, `Draft`, `ModifiedAfterPublish`, `Published`), `WeekCellDiffKind` (`Draft`, `Changed`), `WeekDraftDiffResult` und `WeekDraftDiffEvaluator` (exakte 7-Tage-Zellen-Differenz fuer Entwurf und Aenderungen gegenueber dem letzten freigegebenen Stand sowie Mitarbeiter-Release-Diff)
- [x] **Dual-Storage-Persistenz, sichere Backfill-Migration & FileZip-Kompatibilitaet (`WorkspaceStorage`, `migrations/Version20261218100000.php`):** Neue Spalten `week_schedules.published_at`, `published_by_user_id` und `published_snapshot_json` (MariaDB/MySQL `JSON` & SQLite `CLOB`, 0 Mapping-/Schema-Diff in `MigrationsSchemaSyncTest`). Automatisches `postUp()`-Backfill markiert vorbestehende DB-Wochenplaene sicher als bereits freigegeben, waehrend neu angelegte Wochen als `Draft` starten. Vollstaendige Mehrjahres-Serialisierung in `WorkspaceSnapshotSerializer` inkl. Abwaertskompatibilitaet fuer Legacy-`.zip`-Archive ohne Freigabe-Metadaten
- [x] **Strikte 2-Stufen-Aktionen ("Woche speichern" vs. "Freigeben & Benachrichtigen") & UI-Diff-Highlighting (`ShiftPlanning`, `Automation`, `Reporting`, `assets/`):** `"Woche speichern"` (sowie Auto-Scheduler, Vorlagen, Muster und Rotationen) schreibt ausschliesslich in den Arbeitsentwurf und sendet **0** Glocken-Benachrichtigungen und **0** E-Mails. Umbenennung von `"Fertigstellen & Senden"` auf `"Freigeben & Benachrichtigen"` durchgaengig in UI, Einstellungen, Mail-Triggern und Handbuechern. `PublishWeekScheduleHandler` friert den Entwurf in `publishedSnapshot` ein, bietet einen No-Op-Guard (mit optionaler expliziter `force_resend`-Checkbox) und versendet bei Erst-Freigabe oder erneuter Freigabe diff-aware Benachrichtigungen und 1-zu-1-E-Mails gemaess Phase 13C & 13A. Planer-Matrix zeigt Wochen-Status-Badge, Zellen-Highlighting (`.cell-unpublished-draft`, `.cell-unpublished-change`, `color-mix()`, ohne `!important` / Inline-Styles) und Live-Diff-Aktualisierung in `schedule-matrix.ts`
- [x] **Strikte Sichtbarkeitstrennung fuer Mitarbeitende, Berichte & Kiosk (`WorkspacePlannedShiftLookup`, `WeekScheduleCalculatorService`, `Reporting`):** Mitarbeitende (`ROLE_MITARBEITER`) und Kiosk/Stempeluhr (inkl. 21-Tage-Vorschau `"Heute & Naechster Dienst"`) lesen strikt ausschliesslich aus `publishedSnapshot` und erhalten bei unveroeffentlichten Wochen den ruhigen Hinweis `"Fuer diese Woche wurde noch kein Dienstplan freigegeben."`. Punktgenaue Freigabe-Synchronisation fuer genehmigte Abwesenheiten, freigegebene Diensttausche, Mitarbeiter-Selbsteintragungen und Zeiterfassungs-Bemerkungen auf bereits freigegebenen Wochen
- [x] **Tests & Dokumentation:** Neue Unit- und End-to-End-Funktionaltests (`WeekDraftDiffEvaluatorTest`, `ScheduleDraftAndReleaseWorkflowTest` inkl. DB-Lebenszyklus & FileZip-Roundtrip/Legacy-Import, Regressionstest in `MailConfigurationWorkflowTest`) sowie vollstaendige Aktualisierung der Handbuecher (`04-dienstplanung-und-automatisierung.md`, `05-stempeluhr-kiosk-und-antraege.md`) und Entwickler-Dokumentation (`02-domain-rechenkern-und-datenmodell.md`)

### Phase 14B [Umgesetzt]: Behebung der 3 Linux-CI-Testfehler + aufgeraeumte Wochenplan-Toolbar + visuelle Jahres-Freigabe-Uebersicht mit Sammel-Freigabe & Direkt-Bearbeitung + Legenden fuer Freigabe-Uebersicht & Wochenplan

- [x] **Behebung aller 3 GitHub-Actions-Linux-CI-Fehler (`.github/workflows/ci.yml`, `.github/workflows/release.yml`, `AvatarStorageService`, `AvatarUploadWebpAndCropperWorkflowTest`, `UserLifecycleAndPlannerModelWorkflowTest`):** Explizite Aktivierung von `gd` sowie `ini-values: upload_max_filesize=16M, post_max_size=16M` in `shivammathur/setup-php@v2` (da `HttpKernelBrowser::filterFiles()` Uploads oberhalb von `UploadedFile::getMaxFilesize()` unter Linux-Standard `2M`/`8M` auf `UPLOAD_ERR_INI_SIZE` umschreibt). Praezise Server-Limit-Ausgabe in `AvatarStorageService::store()`, schlankerer >2-MB-Test-BMP (`1200 x 900`, ~3,24 MB) samt expliziter Limit-Pruefung in `AvatarUploadWebpAndCropperWorkflowTest` sowie Whitespace-Normalisierung (`preg_replace('/\s+/', ' ', ...)`) fuer die 80-Spalten-CLI-Umbruch-Pruefung in `UserLifecycleAndPlannerModelWorkflowTest`
- [x] **Neuordnung der Wochenplan-Werkzeugleiste & umfassende Wochenplan-Legende (`templates/schedule/week.html.twig`, `assets/styles/schedule.css`):** Saubere Trennung der Planungs-Toolbar in eine Navigations-/Filterzeile, eine dedizierte **Speichern- & Freigabe-Zeile** (`Woche speichern` zuerst, direkt danach `Freigeben & Benachrichtigen`, Versandumfang-Badge und Live-Status `Bereit`) sowie eine dedizierte **Automatisierungs-Zeile** (`Rest automatisch ergaenzen` inkl. optionaler Wochenend-Checkbox + `Auto-Planer`). Neue ein-/ausklappbare Legende direkt unter der Matrix fuer alle Abkuerzungen (`P:`, `Netto`, `Soll`, `Ist`, `+/-`, `U`, `K`/`KA`/`KO`, `KK`, `AZV`, `RT`, `BU`, `oP`/`ohnePause`, `MPA`, `DB`, `B2`/`+1`/`+2`), Zell-/Statusmarkierungen (`Entwurf`, `Unveroeffentlichte Aenderung`, `Sa/So`, Konflikte, Ist-Abweichung, Springen) und Tagesnotiz-Farbcodes
- [x] **Visuelle Jahres-Freigabe-Uebersicht & Sammel-Freigabe mit Anti-Spam-Buendelung (`ShiftPlanning`, `FacilitySubnavExtension`, `templates/schedule/releases.html.twig`, `assets/schedule/release-calendar.ts`):** Neue Routen `GET /facilities/{facilityId}/schedule/releases` (`app_schedule_releases`) und `POST /facilities/{facilityId}/schedule/releases/publish` (`app_schedule_releases_publish`) fuer alle Rollen mit `schedule.edit` (`403 Forbidden` fuer `Mitarbeiter`), verlinkt im Wochenplan-Header und in der zentralen Einrichtungs-Subnavigation. Monatsweise Kalenderkarten fuer alle 52/53 ISO-Wochen mit Mehrjahreswechsel, 4 semantischen Statusfarben (`Freigegeben`, `Entwurf`, `Geaendert` inkl. Aenderungszaehler, `Nicht geplant`), Schnellfilter-Pills (`Alle`, `Offen`, `Entwuerfe`, `Geaenderte`, `Freigegeben`), barrierefreiem Stift-Direktlink (`/schedule?year=JJJJ&week=KW`), Mehrfachauswahl samt `<dialog>`-Bestaetigung und eigener Legende. `PublishMultipleWeeksHandler` + `PublishedScheduleEmailContentBuilder::buildBundled()` + `PublishedWeekEmailSection` arbeiten im Datenbank- und Datei-/ZIP-Modus und versenden im DB-Modus genau **eine gebuendelte In-App-Benachrichtigung** sowie **eine gebuendelte 1-zu-1-Einzel-E-Mail** je berechtigtem aktivem Konto in chronologischer Reihenfolge unter strikter 13C-DSGVO-Kollegenmaskierung
- [x] **Tests & Dokumentation:** Neue Unit-Tests fuer gebuendelte Mehrwochen-E-Mails inkl. chronologischer Sortierung und DSGVO-Maskierung (`PublishedScheduleEmailContentBuilderTest`), umfassender E2E-Funktionaltest (`ScheduleReleaseCalendarAndBulkPublishWorkflowTest` fuer DB- & Datei-/ZIP-Modus, RBAC, Kiosk-Sichtbarkeit, Toolbar-Reihenfolge, Legenden und Anti-Spam-Buendelung) sowie vollstaendige Aktualisierung von `docs/benutzerhandbuch/04-dienstplanung-und-automatisierung.md` und `docs/url-uebersicht.md`
