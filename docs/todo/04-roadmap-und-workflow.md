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

### Phase 5: Vorlagen & Planungsautomatisierung (Antigravity Meilenstein 5+)

- [ ] `Automation/` Slice (nutzt dieselben Domain-Validatoren aus `ShiftPlanning/Domain/`)
- [ ] Wochenvorlagen speichern und auf Zielwochen kopieren
- [ ] Wiederkehrende Mitarbeiter-Muster (z. B. feste Tage/Zeiten)
- [ ] Rollende Dienste (z. B. rotierender Frueh- und Spaetdienst ueber Kalenderwochen)
- [ ] Mindestbesetzungs-Pruefung pro Zeitfenster und Bereich/Etage (Ampel/Warnung bei Unterdeckung)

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
