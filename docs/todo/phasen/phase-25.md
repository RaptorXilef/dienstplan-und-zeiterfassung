# Phase 25: Dienstplan & Regel-Studio UX-Entruempelung (Pre-1.0)

**Status:** `[ ]` Offen (vor Release v1.0.0)
**Fokus:** Radikale Vereinfachung, Klarheit und Ausfallsicherheit in Wochenplan, Ansichtsmodi und Regel-Studio/Automatisierung - ohne Funktionsverlust. Historisch gewachsene Doppelungen (Live-Abdeckung vs. Ampeln, Tages- vs. Zeitvorlagen, verschachtelte Fairness-Felder) werden zusammengefasst und fuer Erstnutzer selbsterklaerend aufgebaut.

---

## Uebergreifende UX-Leitprinzipien (verbindlich fuer 25A, 25B & Folgearbeiten)

- **Flache Navigation ohne unnoetige Verschachtelung (CSS/SCSS-Prinzip):** Menues, Tabs, Dialoge und Einstellungsbereiche werden nur dann verschachtelt, wenn die Struktur dadurch nachweislich uebersichtlicher wird - niemals aus technischer Gewohnheit.
- **Konsequentes Ein-/Ausblenden sich ausschliessender Einstellungen (Progressive Disclosure):** Sobald eine Auswahl einen anderen Zweig fachlich ausschliesst (z. B. Schichttyp vs. manuelle Zeitspanne, gleichmaessige vs. individuelle Verteilung, Regelwerk vs. rollender Dienstplan, "kleiner als X" vs. "groesser als X"), werden die inaktiven Optionen **inkl. all ihrer Untereinstellungen** vollstaendig ausgeblendet (kein visueller Ballast durch ausgegraute Formularbloecke).
- **Ruhige Standardansicht, Details auf Abruf:** Im Alltag stehen nur relevante Handlungs- und Problemhinweise im Blickfeld; volle Regelaufschluesselungen und Erklaerungen oeffnen sich gezielt per Klick oder `(i)`-Tooltip.

---

## Checkliste

- [x] **25A - Wochenplan-UX, problemorientierte Ampeln, klare 3 Ansichtsmodi, vereinte Live-Besetzungspruefung & Ausfallschutz (Auto-Draft)**
- [ ] **25B - Regel-Studio & Automatisierung aufraeumen: 5 ruhige Tabs, "Jeder Bereich einzeln", Sa/So, einheitliche Fairness-Limits mit dynamischem Ausblenden, vereinte Tagesvorlagen & Ungespeichert-Schutz**

---

## Detailanforderungen

### 25A: Wochenplan-UX, Ansichtsmodi, vereinte Live-Besetzung & Ausfallschutz

- **Problemorientierte, kompakte Besetzungs-Ampeln im Tageskopf:**
  - Maximal **3-4 kurze Badges** gleichzeitig pro Tag, ohne doppeltes `(-1)`/`(-2)` (nur z. B. `F 0/1`, `K 0/2`, `S 0/1`; volle Erklaerung im Tooltip und `aria-label`).
  - **Priorisierte Anzeige offener Regeln:** Es werden bevorzugt nicht erfuellte Regeln gezeigt (zuerst **Rot / Muss-Verstoesse**, danach **Gelb / Ideal-Hinweise**). Sobald eine Regel durch eine Planungsaktion erfuellt wird, verschwindet ihr Badge automatisch und die naechste offene Regel rueckt nach (bei mehr als 3-4 offenen Regeln zusaetzliches `+N`-Badge).
  - **Alles erfuellt = ein gruener Haken:** Sind alle Besetzungsregeln eines Tages erfuellt, erscheinen keine Einzel-Badges mehr, sondern ein einzelner ruhiger gruener Haken (klickbar fuer die Detailpruefung).
- **Vereinte Live-Besetzungspruefung direkt im Wochenplan (ersetzt Extratab/Extraseite):**
  - Klick auf ein offenes Badge hebt weiterhin sofort konfliktfreie verfuegbare Mitarbeitende hervor; Klick auf den gruenen Haken, das `+N`-Badge oder **"Alle Regeln live pruefen"** oeffnet direkt im Wochenplan ein kompaktes `<dialog class="app-dialog">` mit minutengenauer Live-Aufschluesselung jeder einzelnen Besetzungsregel (Haus, Bereich, Jeder Bereich einzeln, Min/Ideal/Max, Fachkraft- & Schluesselpflicht) fuer den aktuellen Entwurf.
- **Entschlackte Code-Legende:**
  - Kurze, sofort lesbare Badges wie `U = Urlaub` statt kryptischer Zusatz-Kurzschrift (`Urlaub -1 | +/- 0`).
  - Verstaendliche Auswirkung auf Urlaubs- und Stundenkonto per Hover-/Fokus-Tooltip (`(i)`), z. B. _"Urlaubskonto: -1 Tag · Stundenkonto: +/- 0 h (wird als Sollzeit gutgeschrieben)"_.
- **3 klare, flache Ansichtsmodi (statt gemischter Zeile):**
  - Fuer Dienstplaner/Leitungen oben klar getrennt ohne Untermenue-Verschachtelung:
    1. **Planungsmodus** (Team-Woche mit allen Mitarbeitenden, Werkzeugen, Ampeln & Automatik)
    2. **Einzelansicht** (identisch zur normalen Mitarbeiteransicht - **erst hier** erscheint der Umschalter `Woche | Monat | Jahr` samt Personenauswahl fuer Leitungen)
    3. **Druck & Aushang** (aufgeraeumte Druck- und Aushangansicht mit klar sichtbaren Buttons fuer Drucken und PDF speichern sowie Umschalter zwischen Kompakt/Aushang und Detail-Plan)
  - Direkter, klar erkennbarer Button **"Drucken / PDF"** auch direkt im Planungsmodus.
  - Normale Mitarbeitende (`ROLE_MITARBEITER`) behalten unveraendert ihre gewohnte Einzelansicht (`Woche | Monat | Jahr` + Drucken/PDF).
- **Ausfallschutz bei Strom- oder Internetausfall (Lokale Auto-Sicherung):**
  - Aenderungen im Planungsmodus werden automatisch lokal im Browser (`localStorage`, schluesselbasiert pro Einrichtung, Woche & Nutzer inkl. Server-Zeitstempel) zwischengespeichert, mit ruhiger Statusanzeige (`Lokal gesichert · HH:MM`) und Offline-Hinweis bei Verbindungsverlust.
  - Beim erneuten Oeffnen erscheint bei vorhandenem neueren Entwurf ein klares Banner (**"Nicht gespeicherten Entwurf von HH:MM gefunden - Wiederherstellen / Verwerfen"**) inkl. Konfliktwarnung, falls auf dem Server zwischenzeitlich neu gespeichert wurde.
  - Nach erfolgreichem Speichern oder Freigeben wird der lokale Entwurf sauber bereinigt.
  - Zusaetzlich `beforeunload`-Warnung beim Verlassen mit ungespeicherten Aenderungen.

### 25B: Regel-Studio & Automatisierung aufraeumen

- **5 ruhige, flache Konfigurations-Tabs (alte "Live-Abdeckung" als Extratab entfernt):**
  1. **Mitarbeiter-Regeln** (Regel-Studio: Regelvorlagen per Drag & Drop + Mitarbeiterkarten in voller Breite)
  2. **Besetzungsregeln** (Haus, einzelner Bereich & neu: Jeder Bereich einzeln)
  3. **Fairness & Grenzen** (einheitliche Schicht-Limit-Regeln + Ruhezeit)
  4. **Schichttypen & Ereignisse** (Frueh/Kern/Spaet + wiederkehrende Termine)
  5. **Vorlagen & Rotationen** (vereinte Tagesvorlagen, Wochenmuster, rollende Dienstplaene & Standard-Planungsmodus)
- **Besetzungsregeln vervollstaendigen & reparieren:**
  - **Schichttyp-Vorlage (optional) Autofill-Fix:** Auswahl eines Schichttyps fuellt Name, Start- und Endzeit sowie sinnvolle Defaults sofort automatisch aus und bleibt frei anpassbar.
  - **3. Geltungsbereich "Jeder aktive Bereich einzeln":** Eine einzige Regel (z. B. ab 08:00 mind. 1 Fachkraft) gilt automatisch fuer jede aktive Etage/jeden aktiven Bereich separat - durchgaengig in Solver, Warnungen, Live-Besetzungspruefung und Ampeln.
  - **Optionale Wochenendtage (Sa / So):** Standardmaessig Mo-Fr vorausgewaehlt, Samstag und Sonntag per Klick zuschaltbar - sowohl bei Besetzungsregeln als auch bei Mitarbeiter-Planungsprofilen (Einzelregeln).
  - **Eigene `(i)`-Tooltips fuer Min / Ideal / Max:** Jedes Feld erhaelt eine eigene praegnante Erklaerung zu Bedeutung und konkreter Auswirkung (rote Warnung / gelber Hinweis / Obergrenze).
  - **Kontextabhaengige Ein-/Ausblendung:** Bei Wahl von "Ganzes Haus" oder "Jeder aktive Bereich einzeln" wird die einzelne Bereichs-Auswahl vollstaendig ausgeblendet (und umgekehrt nur bei "Ein bestimmter Bereich" sichtbar).
- **Einheitliche "Fairness- & Ruhezeit-Regeln" ohne Dopplung:**
  - Statt verstreuter Sonderfelder eine klare Liste konfigurierbarer Limit-Regeln mit konsequentem Ein-/Ausblenden sich ausschliessender Optionen:
    - Bezug: **Schichttyp** (z. B. Spaetdienst) **oder** **Manuelle Zeitspanne** (jeweils nur der gewaehlte Zweig inkl. seiner Unterfelder sichtbar)
    - Optionale **Wochentags-Einschraenkung** (Mo-So, leer = alle Tage)
    - **Max. Muss (hart)** und/oder **Max. Soll/Kann (weich)** ohne widerspruechliche Dopplung
    - Flexibler Zeitraum (**Zahl + Tage / Wochen / Monate**)
  - Verlustfreie Rueckwaertskompatibilitaet fuer alle bestehenden Fairness-Daten.
- **Tagesvorlagen & Zeitvorlagen vereinen:**
  - Einrichtungs- und Mitarbeiter-Zeitvorlagen aus Phase 24B-1 sind zentral im Tab **Vorlagen & Rotationen** als **Tagesvorlagen** pflegbar (identische Datenquelle wie der Inline-Dialog im Dienstplan - sofort per Drag & Drop und Stempel nutzbar, null Dopplung).
- **Schutz vor Datenverlust beim Verlassen ungespeicherter Einstellungen:**
  - Erkennung ungespeicherter Formularaenderungen im gesamten Regel-Studio: `beforeunload`-Warnung beim Seitenwechsel sowie bestaetigter `<dialog class="app-dialog">` beim Tab-Wechsel (sofort per JSON gespeicherte Drag-&-Drop-Aktionen loesen keine Fehlwarnung aus).

---

## Umsetzungsprotokoll (append-only)

_(Eintraege werden nach Abschluss der Teilphasen hier angehaengt.)_

### Phase 25A (Wochenplan-UX, problemorientierte Ampeln, 3 Ansichtsmodi, vereinte Live-Besetzungspruefung & Auto-Draft)

- **Problemorientierte Ampeln im Tageskopf (`CoverageSlotDefinitionResolver::resolveRuleDefinitions()`, `assets/schedule/coverage-traffic-light.ts`):** Bewertet alle aktiven Besetzungsregeln inkl. Bereichsregeln und Zweitbereichen (`allowSecondaryAreas`), kompaktes Format ohne doppeltes `(-N)` (z. B. `F 0/1`, `KrK 1/2`), Prioritaet Rot (`under`) -> Gelb (`tight`), max. 3-4 Badges (bei > 4: Top 3 + `+N`), automatisches Verschwinden/Nachruecken nach Erfuellung, einzelner gruener Haken (`OK`) bei voller Erfuellung sowie neutrales `Frei` bei Feiertag/Einrichtungsfrei. WCAG-2.5.3-konformes `aria-label`-Prefix.
- **Vereinte Live-Besetzungspruefung direkt im Wochenplan (`assets/schedule/live-coverage-dialog.ts`, `#schedule-live-coverage-dialog`):** Oeffnet per `Alle Regeln live pruefen`, gruenem `OK`-Haken, `Frei` oder `+N`-Badge als `<dialog class="app-dialog">` mit Wochen-Summen-Pills, `Live-Entwurf`-Badge, Tages-Tabs, Min-/Ideal-/Max-/Fachkraft-/Schluessel-Aufschluesselung, Zeitfenster-Luecken und 1-Klick-Button `Einspringer zeigen`.
- **Entschlackte Code-Legende (`ScheduleCodeDefinition::effectExplanationText()`, `ScheduleCodeBadgeView::$effectExplanation`, `assets/ui/info-popover.ts`):** Ruhige Badges (`U = Urlaub`) mit `(i)`-Hover-/Fokus-/Klick-Popover fuer Klartext-Auswirkungen auf Urlaubs- und Stundenkonto. `bindInfoPopover()` bindet dynamisch nach Live-Previews erzeugte Popovers zentral inkl. `pruneDetachedControllers()`.
- **3 flache Ansichtsmodi (`ScheduleController::week()`, `templates/schedule/_schedule_mode_switcher.html.twig`, `_schedule_personal_view.html.twig`, `_schedule_simple_view.html.twig`, `ReportingController`):** Fuer Planung/Leitung getrennt in `Planungsmodus` (inkl. Direktlink `Drucken / PDF`), `Einzelansicht` (`?view=personal&staff=...`, mit Personenauswahl & `Woche | Monat | Jahr`-Umschalter; auch aus `calendar_month`/`calendar_year` verlinkt) und `Druck & Aushang` (`?view=simple&layout=compact|detail` mit `Kompakt (Aushang)` vs. `Detail-Plan` und direkten `Drucken`-/`PDF speichern`-Buttons). `ROLE_MITARBEITER` behaelt unveraendert seine gewohnte Einzelansicht.
- **Lokaler Ausfallschutz / Auto-Draft (`assets/schedule/local-draft-recovery.ts`, `schedule-matrix.ts`, `schedule-actions.ts`, `WeekScheduleCalculatorService::computeServerRevision()`):** DSGVO-minimales `localStorage`-Schema (`schedule_autodraft_v1:<userKey>:<facilityId>:<year>:<week>`, ausschliesslich Schichtbloecke, `planningStatus` und Gleitzeit-Flag/Label; 0 Namen/Notizen/Ereignisse), `1200 ms`-Debounce, Statuspille `Lokal gesichert · HH:MM`, Offline-Pille, Wiederherstellungs-/Verwerfen-Banner mit `hasServerConflict`-Warnung, automatische Bereinigung bei Speichern/Freigeben sowie `beforeunload`-Schutz (ausgesetzt waehrend Freigabe-Submit).
- **CSP, Print & Tests:** 0 neue Routen, 0 neue Migrationen, 0 `innerHTML`, 0 Inline-`style=`, `@media print` blendet Mode-Switcher, Auto-Draft-/Offline-UI, `Alle Regeln live pruefen` und `.info-tip` aus. Abgesichert durch `tests/Frontend/coverage-traffic-light.test.ts`, `tests/Frontend/local-draft-recovery.test.ts`, `tests/Unit/SharedKernel/Domain/ScheduleCodeCatalogTest.php`, `tests/Unit/ShiftPlanning/Domain/CoverageSlotDefinitionResolverTest.php`, `tests/Functional/ShiftPlanning/ScheduleWorkflowTest.php` und `tests/E2E/schedule.spec.ts`.
