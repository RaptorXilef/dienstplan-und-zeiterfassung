# Phase 24: Dienstplanung & Automatisierung 2.0 (Pre-1.0)

**Status:** `[x]` Abgeschlossen
**Fokus:** Moderne, extrem intuitive Dienstplanung mit minimalen Klicks (ohne zusaetzliche Untermenues): Drag & Drop, Stempel-/Pinsel-Werkzeuge, automatische Arbeitszeit-/Pausen-Ergaenzung, Undo/Redo, zentrales Regel-Studio mit Regelvorlagen, rollender Dienstplan und Live-Anpassungs-Modus. Beide bestehenden Ansichtsmodi (Planungsmodus und vereinfachter Aushangmodus) bleiben erhalten und werden optimiert.

---

## Checkliste

- [x] **24A - Planungs-Fundament: Zell-Status, Wochentags-Soll-Profile, Auto-Dauer mit Pflichtpause, 3-Werkzeug-Leiste, Undo/Redo & Live-Warnpanel**
- [x] **24B - Visuelle Direkt-Planung: Drag-&-Drop-Diensttausch (4 Modi inkl. Kernzeit-Mitte), Zeitvorlagen-Stempel, Besetzungs-Ampel & Schnellhilfen**
- [x] **24C - Regel-Studio: Zentrale Uebersicht fuer Einrichtungs- & Mitarbeiterregeln, Drag-&-Drop-Regelvorlagen & flexible Regel-Zeitraeume**
- [x] **24D - Automatisierung 2.0: Neu-Auswuerfeln, Rollender Dienstplan, Live-Anpassungs-Modus & finale Pre-1.0-Haertung**

---

## Detailanforderungen

### 24A: Planungs-Fundament, Auto-Dauer & Undo/Redo

- **Zell-Status pro Dienst (`manual` / `pinned` / `auto`):**
  - Manuell eingetragene oder getauschte Dienste gelten automatisch als `manual` (geschuetzt vor Automatik und Neu-Auswuerfeln).
  - Automatisch erzeugte Dienste sind `auto` und koennen per Pin-Pinsel auf `pinned` eingefroren (oder wieder geloest) werden; optionaler Sammel-Knopf "Alle Auto-Dienste fixieren / loesen".
  - Das Leeren einer manuellen/fixierten Zelle gibt sie sofort wieder als `auto` fuer die Automatik frei.
  - Abwesenheits-, Krankheits- und fremde Abordnungszellen sind automatisch schreibgeschuetzt und optisch klar erkennbar.
- **Wochentags-Soll-Profil & Auto-Dauer mit Pflichtpause:**
  - Pro Mitarbeiter konfigurierbar: gleichmaessige Verteilung auf Arbeitstage oder individuelles Tagessoll je Wochentag (z. B. 4 Tage 6 h, 1 Tag 8 h).
  - Beim Eintragen oder Aendern von Start- oder Endzeit wird die jeweils andere Zeit automatisch anhand des Tagessolls **inkl. gesetzlicher Pflichtpause** (ArbZG/JArbSchG) ergaenzt.
  - Ein direkter Schalter **Auto-Dauer** in der Planungsleiste deaktiviert die automatische Anpassung voruebergehend fuer bewusste Verlaengerungen/Kuerzungen.
- **3-Werkzeug-Leiste (Pinsel-Prinzip):**
  - Kompakte Leiste direkt ueber dem Plan: **Auswaehlen/Ziehen** (Standard), **Pin-Pinsel** (Klick fixiert/loest Zelle), **Radierer** (Klick leert Zelle und gibt sie fuer Autoplanung frei). `Esc` schaltet immer auf Standard zurueck.
- **Undo / Redo (bis 100 Schritte):**
  - Buttons **Rueckgaengig** und **Wiederholen** sowie `Strg+Z` / `Strg+Y` fuer die letzten 100 Aenderungen (manuelle Eingaben, Drag & Drop, Stempeln, Auto-Fill und Live-Anpassungen als atomare Schritte).
  - Bei Freigabe einer Woche wird der zugehoerige Undo-/Redo-Verlauf sauber verworfen.
- **Festes Live-Warnpanel, Wochen-Uebergang & Freigabe-Rueckfrage:**
  - Regelverstoesse (Mitarbeiter-, Einrichtungs- und Ruhezeit-Regeln inkl. < 11 h Uebergang zur Vorwoche) erscheinen an einer festen, ruhigen Stelle als klar verstaendliche Hinweise ohne Blockade waehrend der Planung.
  - Vor dem Freigeben oeffnet sich bei offenen Warnungen/Fehlern ein expliziter `<dialog>` mit allen Punkten und der Rueckfrage **"Trotzdem freigeben?"**.
- **Live-Stundenbalken am Mitarbeiternamen:**
  - Dezenter Fortschrittsbalken (`Ist / Soll h`, grau/gruen/bernstein) aktualisiert sich live bei jeder Planungsaktion.

### 24B: Visuelle Direkt-Planung, Zeitvorlagen & Schnellhilfen

- **Drag & Drop Diensttausch (mit 4 Optionen bei ungleichem Soll):**
  - Dienste per Drag & Drop zwischen Tagen desselben Mitarbeiters oder zwischen zwei Mitarbeitenden tauschen.
  - Bei unterschiedlichem Tagessoll oeffnet sich ein kompaktes Auswahl-Popover mit 4 klaren Optionen:
    1. **Startzeit uebernehmen** (Endzeit passt sich je Soll inkl. Pause an)
    2. **Endzeit uebernehmen** (Startzeit passt sich je Soll inkl. Pause an)
    3. **Mitte / Kernzeit beibehalten** (zeitliche Mitte der getauschten Schicht als Anker, sauber ins Planungsraster gerundet, z. B. 8 h `07:30-16:00` <-> 6 h `08:45-14:45` / `08:30-14:30`)
    4. **Exakte Zeiten 1:1 tauschen** (ignoriert das Tagessoll einmalig)
  - Vollstaendige Tastatur-/Klick-Alternative fuer alle Drag-&-Drop-Aktionen (WCAG 2.1 AA, 360px-tauglich).
- **Zeitvorlagen (Einrichtungs-Standard + Mitarbeiter) & Stempel-Pinsel:**
  - Einrichtungsweite Standard-Zeitvorlagen plus mitarbeiterindividuelle Vorlagen/Ergaenzungen (nur Startzeit, nur Endzeit oder beides fest; fehlende Zeit wird automatisch inkl. Pflichtpause ergaenzt).
  - Beim Markieren einer Mitarbeiterzeile erscheinen die passenden Zeitvorlagen kontextuell am oberen Rand: per Drag & Drop auf einen Tag ziehen **oder** einmal anklicken (Stempel-/Pinsel-Modus) und beliebig viele Tage direkt antippen.
- **Besetzungs-Ampel, Fairness & Schnellhilfen:**
  - Kompakte **Besetzungs-Ampel** (Frueh / Kern / Spaet) in jedem Tageskopf; Klick auf eine Unterdeckung hebt sofort passende, verfuegbare Mitarbeitende ohne Regelkonflikt hervor.
  - Dezenter Fairness-Indikator (`F / S`-Zaehler im Zeitraum) am Mitarbeiternamen.
  - Optionaler **Vorwochen-Geisterhinweis** in leeren Zellen inkl. 1-Klick-Uebernahme (Zeile oder Woche, ueberspringt automatisch Urlaub/Krankheit/Abordnung).
  - **1-Klick-Ersatzsuche** bei kurzfristigem Ausfall (kompakte Rangliste der 3-5 geeignetsten Vertretungen nach freien Stunden, Fairness und geringsten Konflikten).
  - Beide Ansichtsmodi (Planungsmodus & vereinfachter Aushangmodus) visuell und bedientechnisch aufeinander abgestimmt.

### 24C: Regel-Studio & Flexible Regel-Zeitraeume

- **Eine gemeinsame Regel-Studio-Seite:**
  - Einrichtungsregeln und alle Mitarbeiterregeln direkt nebeneinander sichtbar und verwaltbar (kein Umweg mehr ueber einzelne Mitarbeiterstammdaten).
  - Klare, selbsterklaerende Unterscheidung zwischen harten Regeln (Muss) und weichen Regeln (Soll/Kann) mit direkt lesbaren Beispielsaetzen.
- **Wiederverwendbare Regelvorlagen per Drag & Drop:**
  - Regelvorlagen einmal definieren, per Drag & Drop auf Mitarbeitende ziehen und per Drag & Drop (oder `x`-Button als Tastatur-/Klick-Alternative) wieder entfernen.
- **Flexible rollierende Regel-Zeitraeume:**
  - Zaehl- und Limit-Regeln (z. B. max. Frueh-/Spaetdienste) nicht mehr starr an Woche/Monat gebunden, sondern frei konfigurierbar in **Tagen** (z. B. 14 / 30 / 60 Tage), **Wochen** (z. B. 1 / 2 / 4 Wochen) oder **Monaten** (z. B. 1 / 2 / 3 Monate).

### 24D: Automatisierung 2.0 (Neu-Auswuerfeln, Rollender Dienstplan & Live-Modus)

- **Auto-Vervollstaendigung & "Noch mal neu vervollstaendigen":**
  - Ergaenzt alle offenen/`auto`-Zellen nach dem Regelwerk ohne `manual`- oder `pinned`-Dienste anzutasten.
  - Klick auf **"Noch mal neu vervollstaendigen"** berechnet ausschliesslich die `auto`-Zellen mit hochzaehlendem deterministischem Variations-Seed neu, bis ein passender Vorschlag gefunden ist.
- **Rollender Dienstplan (Rotations-Modus):**
  - Definierte Dienst-Arten/Positionen (z. B. Fruehdienst, Spaetdienst) wandern jede Woche in einer festen Mitarbeiter-Reihenfolge einen Platz weiter.
  - Bei Abwesenheit, Krankheit, Muss-Regel-Ausschluss oder bereits erreichtem Zeitraum-Limit wird der betreffende Mitarbeiter sauber uebersprungen; in der Folgewoche laeuft die Rotation regulaer weiter (ohne Doppelbelastung).
- **Zwei Auto-Planungsmodi:**
  - **Modus 1 (Standard / Auf Knopfdruck):** Optional vorplanen, Button druecken, Rest wird vervollstaendigt.
  - **Modus 2 (Live-Anpassungs-Modus):** Alle Dienste stehen nach Regeln; aendert der Planer einen Dienst manuell, berechnet der Solver asynchron alle unfixierten `auto`-Dienste so nach, dass Besetzung und Regeln wieder passen (`manual` und `pinned` bleiben unberuehrt; neu angepasste Zellen leuchten 2-3 Sekunden sanft zur Orientierung auf).
- **Pre-1.0-Qualitaetsabschluss ueber Phase 24:**
  - Volle Verifikation inkl. PHPStan Level 8, N+1-Query-Guard fuer Regel-Studio & Wochenplan, Domain-Coverage >= 90 %, Infection-Mutationstests auf neuen Planungs-/Rotations-Kernen und `composer check-release`.

---

## Umsetzungsprotokoll (append-only)

_(Eintraege werden nach Abschluss der Teilphasen hier angehaengt.)_

### Phase 24A (abgeschlossen)

- **Zell-Status & Schutz:** `PlanningCellState` (`auto`, `manual`, `pinned`) in `src/Contracts/Workspace/` sowie Persistierung in `DayEntryRecord`, `WorkspaceSnapshotSerializer`, `SaveWeekScheduleHandler` und `FillRemainingWeekScheduleHandler`; Schutz von `manual`-/`pinned`-Zellen in `AutoScheduleSolver` und `AdoptAutoScheduleDraftHandler`, Sammel-Fixierung (`Alle Auto-Dienste fixieren` / `Fixierungen loesen`) und automatischer Schutz von Abwesenheits-/Inaktiv-/Abordnungszellen (`data-cell-locked="1"`).
- **Wochentags-Soll-Profile & Auto-Dauer:** Standard-Verteilungsprofil (`default_distribution_mode`, `default_fixed_weekday_hours`) in `StaffMemberRecord`, `StaffEmploymentResolver`, `StaffExtendedProfileCodec`, `StaffController`, `templates/staff/form.html.twig` und `assets/staff/staff-form.ts` (inkl. Live-Summenpruefung); gesetzliche Auto-Dauer mit ArbZG-/JArbSchG-Pflichtpausen in `AutoShiftDurationCalculator` (PHP) und `assets/schedule/auto-duration.ts` (TS) inkl. `Auto-Dauer`-Schalter (`localStorage`).
- **Planungs-Werkzeugleiste, Undo/Redo, Stundenbalken & Warnpanel:** 3-Werkzeug-Leiste (`Auswaehlen / Ziehen`, `Pin-Pinsel`, `Radierer`, `Esc`-Reset via `assets/schedule/planning-tools.ts`), 100-Schritt-Undo/Redo (`assets/schedule/undo-history.ts`, `Strg+Z` / `Strg+Y` / `Strg+Umschalt+Z`, `sessionStorage`-Bereinigung bei Freigabe), nativer `<progress>`-Stundenbalken (`Ist / Soll h`), festes Live-Warnpanel inkl. jahresuebergreifender Ruhezeitpruefung (`CrossWeekRestPeriodChecker`, `< 11 h` ArbZG / `< 12 h` JArbSchG) und `#schedule-publish-warnings-dialog` (`"Trotzdem freigeben?"`, optionales `confirm_warnings`-Feld).
- **Styling, Print & Tests:** Variante-A-Erweiterungen in `assets/styles/schedule.css` und Print-Ausblendung in `assets/styles/print.css`; keine neue Migration und keine neue Route. Tests: `AutoShiftDurationCalculatorTest`, `CrossWeekRestPeriodCheckerTest`, `PlanningCellStateTest`, `ScheduleWorkflowTest` sowie `tests/Frontend/{auto-duration,planning-tools,undo-history}.test.ts`.
- **Doku-Sync:** Aktualisiert in `docs/benutzerhandbuch/03-stammdaten-und-arbeitszeitmodelle.md`, `docs/benutzerhandbuch/04-dienstplanung-und-automatisierung.md`, `docs/entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md` und `docs/entwickler/04-frontend-styling-und-csp.md` (`docs/url-uebersicht.md` unveraendert, da keine neue Route).

### Phase 24B-1 (Diensttausch mit 4 Modi & Zeitvorlagen-Stempel)

- **Drag-&-Drop-Diensttausch & Tastatur-Alternative:** Reine Tausch-Engine `assets/schedule/shift-swap.ts` (`evaluateShiftSwap`, `computeIncomingShiftPlacement`, `buildShiftSwapOptionPreviews`, `resolveShiftSwapPlacements`) und `<dialog>`-Controller `assets/schedule/swap-mode-dialog.ts` (`#schedule-swap-mode-dialog`) fuer Zelltausch (selbe Person, mitarbeiteruebergreifend), Verschieben auf leere Zelle (Quellzelle wird `auto`) und Sperrschutz (`data-cell-locked="1"`). 4 Modi bei unterschiedlichem Tagessoll oder Minderjaehrigen-Pausenregel (`keep_start`, `keep_end`, `keep_midpoint` im 15-Min.-Raster mit `00:00-23:59`-Clamping und Live-Vorschau, `exact_1to1` inkl. Zusatzbloecken `Block 2+`). Barrierefreie Tastatur-/Klick-Alternative via `[data-cell-swap-btn]` (`<->`, `toggleKeyboardSwapSource`, `Esc`-Abbruch) und atomare 100-Schritt-Undo-/Redo-Integration.
- **Zeitvorlagen-Backend, Migration & API-Guards:** Multi-Plattform-Migration `migrations/Version20270103100000.php` (`facility.shift_time_templates_json`), Contracts `ShiftTimeTemplateMode`, `ShiftTimeTemplateRecord` (max. 12/Bereich, Label max. 32 Zeichen, `start_only` / `end_only` / `fixed_range`) und `FacilityShiftTimeTemplatesUpdaterInterface` -> `FacilityShiftTimeTemplatesUpdater`; persoenliche Vorlagen im bestehenden `#[EncryptedField]`-Feld `staff_members.extended_profile_json` (`StaffExtendedProfileCodec`, Erhalt in `UpdateStaffMemberHandler`/`TransferStaffMemberHandler`, Export in `FacilityDataExporter`). 4 CSRF-geschuetzte `POST`-JSON-Routen in `ShiftTimeTemplateController` (`app_schedule_time_templates_{facility,staff}_{save,delete}`) mit strikter RBAC-, Bereichs-, Mandanten- und Kiosk-Isolation (`403`/`422`/`404`/`409`).
- **Kontextuelle Zeitvorlagen-Leiste, Stempel-Pinsel & Styling:** `assets/schedule/time-templates.ts`, `assets/schedule/time-templates-panel.ts` (`[data-time-template-bar]`, `#schedule-templates-dialog`), erweiterte `assets/schedule/planning-tools.ts` (`stamp` & `swapSource`), `assets/schedule/schedule-matrix.ts`, `assets/schedule/types.ts` und `templates/schedule/week.html.twig` (sauber ausgeblendet fuer `ROLE_MITARBEITER`, `?view=simple` und `@media print` in `assets/styles/print.css`). Variante-A-CSS in `assets/styles/schedule.css` (0 Hex-Farben, 0 `!important`, `>= 44px` Touch-Ziele, 0 Biome-Warnungen).
- **Tests:** `tests/Unit/Contracts/Workspace/ShiftTimeTemplateRecordTest.php`, `tests/Functional/ShiftPlanning/ShiftTimeTemplateWorkflowTest.php` sowie `tests/Frontend/{shift-swap,time-templates,planning-tools}.test.ts`.
- **Doku-Sync:** Aktualisiert in `docs/benutzerhandbuch/04-dienstplanung-und-automatisierung.md`, `docs/entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md`, `docs/entwickler/04-frontend-styling-und-csp.md` und `docs/url-uebersicht.md` (Punkt **24B** bleibt `[ ]` offen fuer 24B-2).

### Phase 24B-2 (Besetzungs-Ampel, Fairness-Zaehler, Vorwochen-Geisterhinweis & 1-Klick-Ersatzsuche)

- **Backend-Domain & O(1)-Datenbereitstellung:** `CoverageSlotDefinitionResolver` (`early`/`core`/`late`-Zeitfenster & `SchedulingProfileMeta`), `FairnessCounterCalculator` (rollierendes 4-Wochen-Fenster `W-3..W-1` + Live-Entwurf, historische Ist-Korrektur, DSGVO-sparsame `extractPreviousWeekGhostShift()` ohne Notizen/Abwesenheiten/Gleitzeit/Ereignisse), `MultiYearScheduleWorkspaceResolver` (O(1)-Vorladen des `W-3`-Jahres beim Jahreswechsel) sowie optionale, rollengegatete DTO-Erweiterungen in `WeekScheduleView`, `EmployeeWeekView`, `DayScheduleView` und `WeekScheduleCalculatorService` (keine neue Route, keine neue Migration).
- **Klickbare Besetzungs-Ampel (`F / K / S`), Fairness-Zaehler & Vorwochen-Schnellhilfe:** Reine TS-Module `assets/schedule/coverage-traffic-light.ts`, `assets/schedule/fairness-counter.ts` und `assets/schedule/ghost-hints.ts` plus Live-Orchestrierung in `assets/schedule/schedule-matrix.ts` und `assets/schedule/types.ts` (Ampel-Zustaende `ok`/`tight`/`under`/`holiday`/`inactive`, Klick-Highlight konfliktfreier Mitarbeitender inkl. Ruhezeit `11 h`/`12 h` ueber Wochenuebergang & `Esc`-Reset, live `F: X / S: Y`-Badge, `localStorage`-Toggle `schedule_ghost_hints_enabled` sowie atomare 1-Klick-Uebernahme pro Zeile/Woche unter Uebersprung gesperrter/belegter Zellen).
- **1-Klick-Ersatzsuche & Dialog:** Reiner Rankingkern `assets/schedule/replacement-finder.ts` (Top 5 nach Konfliktfreiheit, freien Reststunden, Bereich/Zweitbereich, Restminuten, Fairness-Last und Name inkl. Ausschluss-Zusammenfassung) und CSP-konformer `<dialog>`-Controller `assets/schedule/replacement-dialog.ts` (`#schedule-replacement-dialog`, 0 `innerHTML`, 0 Inline-`style=`, optionales Leeren ungesperrter Quellzellen, atomares Undo/Redo).
- **Styling, Print & Rollentrennung:** Variante-A-CSS in `assets/styles/schedule.css` (0 Hex-Farben, 0 `!important`, `>= 44px` Touch-Ziele, `360px`-tauglich, 0 Biome-Warnungen), explizite Ausblendung in `assets/styles/print.css` und strikter serverseitiger Ausschluss in `?view=simple` (`_schedule_simple_view.html.twig`) sowie fuer `ROLE_MITARBEITER` / schreibgeschuetzte Ansichten.
- **Tests:** `tests/Unit/ShiftPlanning/Domain/{CoverageSlotDefinitionResolverTest,FairnessCounterCalculatorTest}.php`, `tests/Functional/ShiftPlanning/ScheduleWorkflowTest.php` (`testPlanningIntelligenceCoverageFairnessGhostHintsAndRoleIsolation`) sowie `tests/Frontend/{coverage-traffic-light,fairness-counter,ghost-hints,replacement-finder}.test.ts`.
- **Doku-Sync:** Aktualisiert in `docs/benutzerhandbuch/04-dienstplanung-und-automatisierung.md` und `docs/entwickler/04-frontend-styling-und-csp.md` (`docs/url-uebersicht.md` unveraendert, da 0 neue Routen). Punkt **24B** ist damit vollstaendig abgeschlossen (`[x]`).

### Phase 24C (Regel-Studio, Regelvorlagen & flexible Zeitraeume)

- **Zentrales Regel-Studio & Direktlink aus Stammdaten:** `templates/automation/index.html.twig` buendelt das Regel-Studio als ersten Standard-Reiter **`Regel-Studio`** (insgesamt 4 Tabs) mit `templates/automation/_rule_studio.html.twig`, `_staffing_rules.html.twig` und `_fairness_and_profiles.html.twig` (Einrichtungsregeln & alle aktiven Mitarbeiterregeln nebeneinander, klare `Muss`- vs. `Soll/Kann`-Kennzeichnung mit Klartext-Beispielsaetzen, Sofortfilter nach Suche/Bereich/Typ/Abweichungen). `templates/staff/form.html.twig` verlinkt beim Bearbeiten direkt via `?staff=<staffId>#regel-studio` ins Regel-Studio.
- **Wiederverwendbare Regelvorlagen, Migration & JSON-API-Guards:** Multi-Plattform-Migration `migrations/Version20270104100000.php` (`facility.rule_templates_json`), Contracts `RulePriority`, `RuleTemplateRecord` (max. 24/Einrichtung, Widerspruchspruefung) und `FacilityRuleTemplatesUpdaterInterface` -> `FacilityRuleTemplatesUpdater`, Domain-Services `EffectiveEmployeeRulesResolver`, `EffectiveRollingLimit`, `ResolvedEmployeeRules` und `RuleTemplateService` (nicht-destruktives Zuweisen/Entfernen ohne Verlust persoenlicher Einzelregeln). Vier CSRF-geschuetzte `POST`-JSON-Routen in `RuleStudioController` (`app_automation_rule_template_{save,delete,assign,unassign}`, Token `automation_rule_studio_<facilityId>`, `Cache-Control: no-store, private`, strikte RBAC-/Bereichs-/Mandanten-/Kiosk-Isolation).
- **Flexible rollierende Zeitraeume & Jahreswechsel:** `RollingRulePeriod` / `RollingRulePeriodUnit` (`days` `1..365`, `weeks` `1..52`, `months` `1..12`) in Regelvorlagen, Fairness-Richtlinie (`FairnessPolicyRecord`) und Mitarbeiter-Einzelregeln (`EmployeeShiftAllowanceRecord`); jahresuebergreifende Auswertung in `RollingShiftCountEvaluator`, `GenerateAutoScheduleDraftHandler` (`priorYearWeeks` + `ruleTemplates`) und `AutoScheduleSolver` (Pass 1 `Muss`, Pass 2 `Soll/Kann`). Persistenz in `facility_automation_configs.auto_scheduler_json` (`WorkspaceSnapshotSerializer`) und Export-Paritaet in `FacilityDataExporter`.
- **Frontend, Barrierefreiheit & Styling:** CSP-konformes Vanilla-TS (`assets/automation/rule-studio-model.ts`, `assets/automation/rule-studio.ts`, 0 `innerHTML`, 0 Inline-`style=`, 4 `<dialog class="app-dialog">`-Modale), Drag & Drop (`application/x-dp-rule-studio` inkl. Entfernen-Dropzone) plus gleichwertige Klick-/Tastatur-Alternativen (Zuweisungs-Pinsel mit `Esc`, `+ Vorlage`-Dialog, `>= 44px` `x`-Button), Variante-A-CSS `assets/styles/rule-studio.css` (0 Hex-Farben, 0 `!important`, `360px`-tauglich) und Print-Ausblendung in `assets/styles/print.css`.
- **Tests & N+1-Guard:** `tests/Unit/Contracts/Workspace/{RollingRulePeriodTest,RuleTemplateRecordTest}.php`, `tests/Unit/Automation/Domain/Rules/{EffectiveEmployeeRulesResolverTest,RollingShiftCountEvaluatorTest}.php`, `tests/Functional/Automation/RuleStudioWorkflowTest.php`, `tests/Functional/MigrationsSchemaSyncTest.php`, `tests/Functional/Performance/NPlusOneQueryGuardTest.php` (`testRegelStudioScalesInConstantQueriesWithStaffAndRuleTemplates`, Budget `<= 55`) sowie `tests/Frontend/rule-studio-model.test.ts`.
- **Doku-Sync:** Aktualisiert in `docs/benutzerhandbuch/{03-stammdaten-und-arbeitszeitmodelle,04-dienstplanung-und-automatisierung}.md`, `docs/entwickler/{03-sicherheit-authentifizierung-und-verschluesselung,04-frontend-styling-und-csp,05-entwicklung-tests-migrationen-und-deployment}.md` und `docs/url-uebersicht.md`. Punkt **24C** ist damit vollstaendig abgeschlossen (`[x]`); Punkt **24D** bleibt `[ ]` offen.

### Phase 24D (Automatisierung 2.0: Neu-Auswuerfeln, Rollender Dienstplan, Live-Modus & Pre-1.0-Haertung)

- **Deterministisches Neu-Auswuerfeln & Auto-Planungsmodi:** `AutoPlanningMode` (`rules` | `rolling`), `variationSeed`-Erkundung fuer unfixierte `auto`-Zellen unter striktem Schutz aller `manual`- und `pinned`-Dienste (`"Noch mal neu vervollstaendigen"` in `Weitere Aktionen` und Planungs-Werkzeugleiste, `noAlternativeFound`-Info-Toast ohne Entwurfsverlust), sowie persistierbarer Einrichtungs-Standard (`default_planning_mode` via `POST /facilities/{facilityId}/automation/planning-mode/save`, CSRF `automation_planning_mode_save_<facilityId>`, keine neue DB-Migration).
- **Rollender Dienstplan (Rotations-Modus):** `RollingRosterResolver` (`src/Automation/Domain/AutoSchedule/RollingRosterResolver.php`), `anchor_year` in `RollingRotationRecord` (`2000..2100` fuer jahresuebergreifende Rotation ueber `KW 52/53 -> KW 01`), Phase-0-Zuteilung in `AutoScheduleSolver`, automatischer Wochen-Fortschritt strikt nach Anker-Formel (kein Doppel-Aussetzen in der Folgewoche), faires Ueberspringen bei Abwesenheit/Krankheit/Muss-Regel/Limit/Ruhezeit/Terminkonflikt und transparente `infoNotes` in `[data-schedule-auto-info-notes]` (`aria-live="polite"`).
- **Zustandsloser Live-Anpassungs-Modus & Frontend:** `POST /facilities/{facilityId}/schedule/{year}/{week}/live-recalculate` (`app_schedule_live_recalculate`, In-Memory via `FillRemainingWeekScheduleHandler` mit `replaceAutoGenerated: true`, 0 DB-Schreibzugriffe, `Cache-Control: no-store, private`, CSRF `403`, Kiosk-Hard-Firewall `403`, `422`-Validierung, Bereichs-Isolation fuer `ROLE_PLANER`). Vanilla-TS-Modul `assets/schedule/live-auto-mode.ts` (`400 ms`-Debounce, `AbortController`-Race-Condition-Schutz, `localStorage`-Keys `schedule_live_auto_mode_enabled`/`schedule_planning_mode`, atomares Undo/Redo), CSP-konforme `2.5s`-`.cell-live-updated`-Pulse-Animation (`prefers-reduced-motion`-respektierend, 0 Hex-Farben, 0 `!important`, 0 Biome-Warnungen) und saubere Ausblendung in `?view=simple`, Leseansicht, `ROLE_MITARBEITER` und `@media print`.
- **Tests & Pre-1.0-Qualitaetsmetriken:** `RollingRosterResolverTest`, `AutoScheduleSolverTest`, `AutomationModeAndLiveRecalcWorkflowTest`, `tests/Frontend/live-auto-mode.test.ts` (Gesamtlauf `composer check-all`: `19/19 OK`, `1598` PHP-Tests / `17941` Assertions, `123` TS-Unit-Tests in `50` Suiten, PHPStan Level 8 0 Baseline, Deptrac 0 Violations).
- **Domain-Coverage (`composer test-coverage-domain`, PCOV):** **`10218 / 11199 = 91.24%`** (`1332` Unit-Tests, `7578` Assertions, `200` Domain-Dateien; Ziel `>= 90%`).
- **Mutation-Testing (`infection/infection`, `infection.json5`):** Scope auf **11 Verzeichnisse / 31 kritische Kerne** erweitert (inkl. `AutoShiftDurationCalculator`, `CrossWeekRestPeriodChecker`, `RollingRulePeriod`, `EffectiveEmployeeRulesResolver`, `RollingShiftCountEvaluator`, `RollingRosterResolver`); **`2165`** Mutanten (`1841` killed, `6` timed out, `318` escaped, `0` not covered) -> **MSI `85.31%` / Covered Code MSI `85.31%`** (`1847 / 2165`).
- **Doku-Sync:** Aktualisiert in `docs/benutzerhandbuch/04-dienstplanung-und-automatisierung.md`, `docs/entwickler/{03-sicherheit-authentifizierung-und-verschluesselung,04-frontend-styling-und-csp,05-entwicklung-tests-migrationen-und-deployment}.md`, `docs/url-uebersicht.md` und `docs/todo/04-roadmap-und-workflow.md`. Punkt **24D** und Gesamtstatus **Phase 24** sind damit vollstaendig abgeschlossen (`[x]`).
