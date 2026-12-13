# Roadmap, Meilensteine & Arbeitsablauf (Antigravity / Chat)

## 1. Phasenplan

### Phase 0: Spezifikation & Repo-Setup (aktuell)

- [x] Symfony 7.4 LTS + Vite 8 + Strict TypeScript + Quality Gates (PHPStan, PHPUnit, CS-Fixer, Rector, Biome, Knip, CI/CD) eingerichtet
- [x] Excel-Analyse (`Teil1` bis `Teil5_2`) ausgewertet und in `docs/todo/` strukturiert
- [ ] Fehlende 3 Excel-Blaetter (`Listen`, `Zeiterfassung`, `Jahreszusammenfassung`) nachpruefen und in `01-fachlogik-und-rechenkern.md` ergaenzen
- [ ] `deptrac.yaml` aus `deptrac.yaml.txt` auf die neuen Slices anpassen und in CI aufnehmen
- [ ] `.antigravityignore` anlegen, um Kontext zu sparen

### Phase 1: Domain Core & Rechenkern (Antigravity Meilenstein 1)

- [ ] `SharedKernel/` Value Objects: `TimeOfDay`, `TimeRange`, `Minutes`, `IsoWeek`, `AbsenceCode`
- [ ] `ShiftPlanning/Domain/`:
  - `BreakCalculator` (Variante 1 & 2, ArbZG & JArbSchG, geteilte Dienste, 14:30-Schwelle, `ohnePause`/`oP`, manuelle Korrektur)
  - `DailyWorkTimeCalculator` (Einrichtungs-Feiertag, Voll-/Teil-Abwesenheiten 0,25/0,5/0,75, 0h-Codes)
  - `WeeklyBalanceCalculator` (Soll-Reduktion bei `Schule`/`S`/`Frei`, rollierende Konten `Ueberstunden`, `Urlaub`, `AZV`, `RT`, Teil-Arbeit-Sonderregel, Zaehler `BU`/`K`/`KK`/`KA`/`KO`)
  - `ShiftValidator` (alle 6 Plausibilitaetsregeln aus Excel `V10`)
- [ ] Umfangreiche PHPUnit-Testsuite mit konkreten Referenzfaellen gegen die Excel-Formeln (inkl. Edge Cases: 6h/4,5h-Grenzen, 14:29 vs. 14:30 Pause, Teilurlaub mit gearbeiteten Stunden, KW 53)

### Phase 2: Mandanten, Accounts & Dual-Storage (Antigravity Meilenstein 2)

- [ ] `symfony/security-bundle`, `symfony/uid`, `doctrine/doctrine-migrations-bundle` installieren
- [ ] `Facility/` Slice: Einrichtungs-CRUD, Bereiche/Etagen, Einstellungen, `storageMode` (`database` vs. `file_zip`)
- [ ] `Identity/` Slice: Benutzerkonten, Login, Rollen (`ADMIN`, `LEITUNG`, `PLANER`, `MITARBEITER`), Security Voter
- [ ] `StaffManagement/` Slice: Mitarbeiter-Stammdaten, Vertragsstunden, Startkonten
- [ ] `WorkspaceStorage/` Slice:
  - `PlanningWorkspaceRepositoryInterface`
  - `DatabaseWorkspaceAdapter` (Doctrine + Migrationen)
  - `FileSessionWorkspaceAdapter` (JSON/ZIP Export & Import inkl. Schema-Validierung + Roundtrip-Tests)
  - Modus-Wechsel pro Einrichtung (DB <-> ZIP)

### Phase 3: Interaktiver Dienstplan (Antigravity Meilenstein 3)

- [ ] Wochen-Planungsmatrix in Twig + striktem TypeScript (`assets/`) + nativem CSS (`@layer`)
- [ ] Tastaturfreundliche Zeiteingabe, Live-Berechnung (Pause, Netto, Saldo) und Live-Konflikthinweise
- [ ] Keyword-Farbgruppen, Bereichs-/Etagenfilter, 6 Detailstufen (rollengefiltert)
- [ ] Zugängliche `<dialog>`-Modals fuer Tagesdetails/Korrekturen und Toast-Feedback

### Phase 4: Reports, Zeiterfassung & Druck/PDF (Antigravity Meilenstein 4)

- [ ] `Reporting/` Slice mit dedizierten Read-DTOs (DSGVO-Filterung serverseitig)
- [ ] Ansichten: Etagen-/Bereichsplan, Einzel-MA-Zeitraum, monatliche Zeiterfassung, Jahreszusammenfassung
- [ ] Print-CSS (`@media print`) fuer sauberen Quer-/Hochformat-Druck + optional PDF-Download
- [ ] Jahreswechsel-Assistent (Salden-Uebertrag ins Folgejahr)

### Phase 4.5C: Account Self-Service, TOTP-Optionen & Key-Rotation

- [ ] TOTP-Konfiguration (RFC 6238 Hinweis, Algorithmus SHA-1/SHA-256/SHA-512, Codelänge 6/8, Periode 30s; global konfigurierbar durch Superadmin, pro Nutzer bei Einrichtung gespeichert)
- [ ] Self-Service unter `/account/security`: eigenes Passwort aendern & eigene E-Mail-Adresse aendern
- [ ] Trennung `APP_ENCRYPTION_KEY` von `APP_SECRET`, versionierter Ciphertext (`v1:`) + CLI `app:security:rotate-encryption-key` und `app:security:emergency-breach-reset`

### Phase 5A: Schichttypen, Vorlagen, Muster, Rollende Dienste & Besetzungspruefung

- [x] Siehe `docs/todo/05-automatisierung-und-stempeluhr.md` Abschnitt 1

### Phase 5B: Regelbasierter Auto-Scheduler (Automatische Dienstplan-Generierung)

- [x] Siehe `docs/todo/05-automatisierung-und-stempeluhr.md` Abschnitt 2

### Phase 5C: Automatisierte Post-Deploy-Migrations-API & Token-geschuetzter Browser-Fallback (`/deploy`)

- [x] Isolierte `deploy`-Firewall (`security: false` vor `main`), `DeployTokenPolicy`, DB-unabhaengiger `CacheDeployRateLimiter` und Audit-Log-Erweiterungen
- [x] Automatisierter Endpunkt `POST /deploy/migrate` (inkl. `X-Deploy-Token` / `Authorization: Bearer`, `dry_run`, `skip_cache_clear`) und optionaler Post-FTPS-Schritt in `.github/workflows/release.yml`
- [x] Manueller Browser-Fallback `GET/POST /deploy` mit eigenstaendigem CSP-konformem Template ohne `app_user`-Zugriff

### Phase 4.5D: Browser-Erstinstallation & Superadmin-Wartungsbereich (No-CLI / FTP-Betrieb)

- [x] Automatisches Erkennen fehlender DB-Tabellen / fehlendem Superadmin (saubere Meldung auf `/login`, gefuehrtes `/setup` mit `APP_SETUP_TOKEN`-Schutz in `prod` und harter Auto-Sperre nach Abschluss)
- [x] Superadmin-Wartungsbereich (`/admin/system`) fuer DB-Migrationen, Cache-Leerung, Schluesselrotation (Dry-Run + Ausfuehren) und Notfall-Breach-Reset
- [x] Verpflichtende Step-Up-Authentifizierung (Passwort + frischer TOTP-Code ODER frische Passkey-Assertion) fuer jede kritische Wartungsaktion inkl. Audit-Log

### Phase 6: Optionale Ist-Zeiterfassung (Stempeluhr) & Mitarbeiter-Bestaetigung

- [ ] Siehe `docs/todo/05-automatisierung-und-stempeluhr.md` Abschnitt 3

### Phase 7: Self-Service Antraege (Zeitkorrektur, Urlaub) & Krankmeldungs-Assistent

- [ ] Siehe `docs/todo/05-automatisierung-und-stempeluhr.md` Abschnitt 4

## 2. Arbeitsregeln fuer Antigravity & neue Chats

1. **Kontext klein halten:** Pro Aufgabe immer nur an einem Meilenstein / einem Vertical Slice arbeiten und nur die relevanten `docs/todo/*.md` einbinden.
2. **Kein Over-Engineering:** Erst wenn Fachlogik stabil und getestet ist, UI und Komfortfunktionen ausbauen.
3. **Qualitaetschecks nach jeder Aufgabe (einzeln nacheinander, niemals verkettet):**
   1. `composer cs-fix`
   2. `composer cs-check`
   3. `composer analyse`
   4. `composer test`
   5. `npm run fix:biome`
   6. `npm run chk:biome`
   7. `npm run typecheck`
   8. `npm run chk:unused`
   9. `npm run build`
4. **Commit-Format:** Conventional Commits (`feat(shift-planning): ...`, `fix(...)`, `refactor(...)`) mit `[EN]` und `[DE]` Erklaerung, ausschliesslich ASCII-`-` und gerade Anfuehrungszeichen.
