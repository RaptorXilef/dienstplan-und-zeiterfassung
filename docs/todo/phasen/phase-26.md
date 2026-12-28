# Phase 26: Additive Rollen-Navigation, Rollen-Cockpits & Projektweiter UX-/Schutznetz-Feinschliff (Pre-1.0)

**Status:** `[ ]` Offen (vor Phase 27 & Release v1.0.0)
**Fokus:**

1. Neuaufbau der linken Navigation als **additives, relevanzsortiertes 3-Ebenen-Rollen-Menue** (von unten nach oben gedreht: persoenlicher Alltag oben -> Planung & Team -> Leitung & Einrichtung -> Region -> Organisation/Traeger -> System/Admin unten; max. 3 Ebenen inkl. Top-5 + einklappbarem `Weiteres`) sowie alle **4 Rollen-Cockpits** (Mitarbeiter inkl. "Meine Woche" & EES-Erinnerung, Leitung inkl. "Wer ist gerade da?", Regional-Cockpit und Traeger-Cockpit).
2. Vollstaendige Umsetzung aller `[P1]`- und wirkungsvollen `[P2]`-Befunde aus dem 98-Routen-UX-Audit (`.cache/antigravity/26-audit-cluster-{a,b,c}.md`): gemeinsamer Ungespeichert-Schutz, Step-Up- & Dialog-Schutznetze, Progressive Disclosure, Abbau von Doppelungen und ruhige `(i)`-Klartext-Hilfen - bei 0 Funktionsverlust.
   Alle 16 `[P3]`-Feinschliff-Punkte folgen gesammelt in `docs/todo/phasen/phase-27.md` direkt vor `v1.0.0`.

---

## Uebergreifende Leitprinzipien (verbindlich fuer 26A-1, 26A-2, 26B, 26C, 26D)

- **Additives Rollen-Menue von "Ich" nach "System":** Beim Rollen-Aufstieg (z. B. Mitarbeitende -> Dienstplaner) bleibt der persoenliche Block unveraendert ganz oben erhalten; hoehere Rollen-Bloecke kommen sauber getrennt darunter hinzu. Reine Admins/Traeger ohne verknuepften Mitarbeiterdatensatz sehen den persoenlichen Block nicht.
- **Relevanz-Sortierung & max. 3 Ebenen (CSS/SCSS-Prinzip):** Ebene 1 = Bereichs-Ueberschrift (Rolle), Ebene 2 = bis zu 5 wichtigste Alltags-Menuepunkte in Relevanz-Reihenfolge, Ebene 3 = eng zugehoerige Unterpunkte oder ein einklappbarer Block `Weiteres` (niemals tiefer als 3 Ebenen; jede relevante Seite ueber das Menue erreichbar).
- **Ein gemeinsamer Ungespeichert-Wachter:** Wiederverwendbares Strict-CSP-Modul `assets/ui/unsaved-changes.ts` (Baseline-FormData-Diff, `beforeunload`, `section-tab:before-change` + `<dialog class="app-dialog">`, keine Fehlwarnungen bei Sofort-JSON-Aktionen oder echten Submits).
- **Konsequentes Progressive Disclosure:** Sich gegenseitig ausschliessende Optionen blenden inaktive Zweige inkl. aller Unterfelder per `hidden` (+ `disabled` wo noetig) sauber aus.
- **Keine riskanten Ein-Klick-Sofortaktionen:** Destruktive oder weitreichende Aktionen nutzen durchgaengig `<dialog class="app-dialog">` mit 1-Satz-Folgehinweis (kein `confirm()`/`alert()`, 0 `innerHTML`).
- **Klartext statt Fachchinesisch:** Einheitliche `_info_tip.html.twig` `(i)`-Popovers fuer Fachbegriffe und einheitliche Button-Sprache (`Drucken` vs. `Als PDF speichern`).
- **O(1)-Performance & Null Regression:** Bestehende URLs/Bookmarks, `NPlusOneQueryGuardTest`-Budgets (`delta === 0`), Strict CSP, Variant-A-Tokens (0 Biome-Warnungen), WCAG 2.1 AA (Light/Dark) und 360px-Mobilansicht bleiben 100 % gruen.

### Praxis-Erweiterung: Zeit-only-Profile & Entkopplung Persoenlicher Bereich vs. Rolle (in 26A-1, 26A-2 & 26B)

- **Persoenliche Stamm-Einrichtung getrennt vom Verwaltungs-Kontext (26A-1 & 26B):**
  - `1. Mein Bereich` in der Sidebar verweist immer auf die **Stamm-Einrichtung des verknuepften Mitarbeiterdatensatzes** (`linkedStaffId`), unabhaengig davon, welche Einrichtung eine Leitung, Regionalleitung, Traeger-Person oder IT-Kraft gerade im Einrichtungs-Wechsler verwaltet.
  - Konten mit `ROLE_LEITUNG`, `ROLE_REGIONALLEITUNG`, `ROLE_TRAEGER` und `ROLE_ADMIN` duerfen optional mit einem Mitarbeiterdatensatz in einer beliebigen Einrichtung desselben Traegers verknuepft sein (z. B. Einrichtung vom Typ `Verwaltung / Geschaeftsstelle` mit Bereich `IT` oder `Regionalbuero`), und diese Verknuepfung bleibt beim Rollen-Aufstieg erhalten.
- **Schalter "Im Wochen-Dienstplan einplanen" (26B, Standard: Ja, abwaertskompatibel ohne Migration):**
  - Mitarbeiterdatensaetze (z. B. freigestellte Leitungen, Regionalleitungen, Traeger-Personal) koennen auf **"Nur Zeiterfassung & Abwesenheiten (kein Wochen-Dienstplan)"** gestellt werden.
  - Wirkung bei `Aus`: Stempeluhr, Monats-Zeiterfassung (Soll aus Vertrag / Ist aus Stempeluhr), EES-Unterschrift, Urlaub, Krank & Ueberstundenkonto laufen zu 100 % normal; die Person erscheint aber **nicht** im Wochen-Dienstplan, im Auto-Planer, im Regel-Studio oder in Besetzungsregeln, und `Mein Dienstplan` sowie `Meine Woche` werden in `1. Mein Bereich` bzw. im Mitarbeiter-Cockpit automatisch ausgeblendet.
- **Handbuch-Dokumentation (jeweils in Teil 3):** Antigravity dokumentiert den konkreten Einrichtungsweg (inkl. Praxisbeispielen: freigestellte Leitung, Leitung auf Regionalbuero-Plan, Regionalleitung mit/ohne Plan, Traeger-IT mit Abteilungs-Dienstplan) direkt im Benutzer- und Entwicklerhandbuch anhand der echten Implementierung.

---

## Checkliste

- [x] **26A-1 - Additive 3-Ebenen-Sidebar (alle Rollen, Relevanz-Sortierung, entkoppelter persoenlicher Kontext) & App-Shell-Entruempelung**
- [x] **26A-2 - Alle 4 Rollen-Cockpits: Mitarbeiter ("Mein Tag", "Meine Woche", EES-Erinnerung & Antraege), Leitung ("Wer ist gerade da?"), Regional-Cockpit & Traeger-Cockpit**
- [x] **26B - Traeger, Einrichtungen, Einstellungen, Zeit-only-Profile & Mitarbeiter-Stammdaten (inkl. gemeinsamem `assets/ui/unsaved-changes.ts`, Progressive Disclosure, Sortier-Buttons, Filter & Dialoge)**
- [x] **26C - Zeiterfassung, Monats-/Sammelansicht, EES, Abwesenheiten, Tausch, Termine, Freigaben & Kiosk**
- [ ] **26D - Admin, Step-Up-Sicherheit, Benutzer/Rollen, Profil, Mail, Support, Berichte & Exporte**

---

## Detailanforderungen

### 26A-1: Additive 3-Ebenen-Sidebar & App-Shell-Entruempelung

- **Zentrale Sidebar-Neuordnung (`AppShellNavigationBuilder.php`, `_app_sidebar.html.twig`, `_app_topbar.html.twig`):**
  - Reihenfolge von oben nach unten konsequent umdrehen: **1. Mein Bereich** -> **2. Planung & Team** -> **3. Leitung & Einrichtung** -> **4. Region** -> **5. Organisation / Traeger** -> **6. Verwaltung & System**.
  - Strikte Begrenzung auf **max. 3 Ebenen** (Bereichs-Ueberschrift -> max. ~5 wichtigste Punkte nach Alltags-Relevanz -> direkte Unterpunkte oder einklappbares `<details>` `Weiteres` ohne Mehrfach-Verschachtelung).
  - **Entkoppelter persoenlicher Kontext:** `1. Mein Bereich` zeigt stets auf die **Stamm-Einrichtung des verknuepften Mitarbeiterdatensatzes** (`linkedStaffId`), unabhaengig von der aktuell im Topbar-Switcher gewaehlten Verwaltungs-Einrichtung.
  - **1. Mein Bereich (nur bei verknuepftem Mitarbeiterdatensatz, strikt nach Relevanz):**
    1. `Ein- & Ausstempeln` (`app_time_tracking_dashboard`, wenn Stempeluhr aktiv)
    2. `Mein Dienstplan` (`app_schedule_week` mit `?view=personal` / Einzelansicht `Woche | Monat | Jahr`)
    3. `Meine Zeiterfassung (Monat)` (`app_reporting_timesheet_default`) -> Unterpunkt: `Archiv & unterschriebene Boegen` (schneller Einstieg in Vormonate / EES-Status)
    4. `Urlaub, Krank & freie Tage` (`app_absence_requests_hub`, buendelt Urlaub, Mehrstundenabbau, RT, AZV & Krankmeldung)
    5. `Diensttausch & Zeitkorrektur` (`app_schedule_changes`)
    - Unter `Weiteres`: `Mein Tag (Uebersicht)`, `Meine Termine` (`app_schedule_my_events`).
  - **2. Planung & Team (kommt ab Planer/Leitung/Admin zusaetzlich hinzu, keine Doppelung mit Mein Bereich):**
    1. `Dienstplan-Freigabe-Uebersicht` (`app_schedule_releases`) -> Unterpunkt: `Dienstplan erstellen / verwalten` (`app_schedule_index`, Team-Planungsmodus)
    2. `Team-Antraege & Genehmigungen` (`app_absence_requests_hub?tab=approvals`)
    3. `Regel-Studio & Automatisierung` (`app_automation_index`)
    4. `Mitarbeitende` (`app_staff_index`)
    - Unter `Weiteres`: `Auto-Planer`, `Bereichsplan`, `Mehrzeit-Gutschriften`, `Stempeluhr-Kiosk oeffnen` (fuer Planer/Leitung/Admin, nie fuer `ROLE_MITARBEITER`).
  - **3. Leitung & Einrichtung (kommt fuer Leitung & berechtigte Rollen hinzu):**
    1. `Leitungs-Uebersicht` (`app_facility_dashboard`) -> Unterpunkte fuer direkt erreichbare Handlungsbereiche
    2. `Wer ist gerade da?` (`app_time_tracking_overview`, Live-Anwesenheit heute)
    3. `Berichte & Auswertungen` (`app_reporting_index`) -> Unterpunkte: `Sammel-Zeiterfassung`, `Jahresuebersicht`, `Funktionsuebersicht`
    4. `Einrichtungs-Einstellungen` (`app_facility_settings`)
    - Unter `Weiteres`: `Code-Vorlagen`, `Freigabekette`, `E-Mail-Ausgang`, `Datenexport`.
  - **4. Region (`ROLE_REGIONALLEITUNG`):**
    1. `Regional-Uebersicht` (in `26A-1` bestehende Einrichtungs-Uebersicht, in `26A-2` eigenes Regional-Cockpit)
    2. `Meine Einrichtungen & Leitungen`
    3. `Regionale Funktionsuebersicht` (`app_reporting_functions_regional`).
  - **5. Organisation / Traeger (`ROLE_TRAEGER`, `ROLE_ADMIN`, `ROLE_SUPER_ADMIN`):**
    1. `Organisations-Uebersicht` (in `26A-1` bestehende Uebersicht, in `26A-2` eigenes Traeger-Cockpit)
    2. `Einrichtungen, Leitungen & Regionalleitungen`
    3. `Organisations-Funktionsuebersicht` (`app_reporting_functions_carrier`)
    - Unter `Weiteres`: `Logo & Branding`, `Bezeichnungen`, `Code-Vorlagen`, `EES-Einstellungen`, `E-Mail-Ausgang`, `Export-Passwort`.
  - **6. Verwaltung & System (`ROLE_ADMIN`, `ROLE_SUPER_ADMIN`):**
    - Top 4-5 nach Relevanz (`Benutzerkonten`, `Support-Postfach`, `System & Wartung`, `Sicherheit & Audit-Log`) + `Weiteres` (`Berechtigungsgruppen`, `Einrichtungstypen`, `Terminologie-Vorlagen`, `System-Mail`, `Rechtliches`).
  - **App-Shell-Entruempelung:** Dreifach-Links (`Benachrichtigungen`, `Konto & Sicherheit`, `Support`) zwischen Sidebar-Footer und Topbar auf je eine eindeutige Heimat bereinigen; Sidebar-Link `Mitarbeiter-Kalender` ohne `/reports#calendar`-Umweg direkt anbinden.

### 26A-2: Alle 4 Rollen-Cockpits (O(1) SQL-Queries, in `NPlusOneQueryGuardTest` abgesichert)

- **Mitarbeiter-Cockpit ("Mein Tag & Meine Woche" auf `dashboard.html.twig`):**
  - **EES-Unterschriften-Erinnerung nach Monatsende:** Zeigt automatisch ein ruhiges Aktionsbanner, sobald fuer einen abgeschlossenen Monat (ab `time_tracking_enabled_from`) noch keine EES-Unterschrift vorliegt oder der Monat nach einer Korrektur erneut bestaetigt werden muss - mit 1-Klick-Link direkt zum betroffenen Monatsbogen.
  - **Mein Tag heute:** Live-Stempelstatus + heutiger Dienst inkl. Bereich/Etage & Terminen (bei Zeit-only-Profilen sauber ohne Dienstplan-Kachel) mit Direkt-Einstieg zu `Ein- & Ausstempeln`.
  - **Meine Woche (aktuelle KW auf einen Blick):** Kompakte Mo-Fr/So-Uebersicht der eigenen Woche direkt im Cockpit - zeigt pro Tag Dienstzeit/Abwesenheit und hebt **Besonderheiten** sofort hervor (z. B. _andere Etage / abweichender Bereich_, _Termine & Ereignisse wie Entwicklungsgespraech / Teamsitzung_, _befristete Abordnung_ oder _Tausch_) samt 1-Klick-Link in `Mein Dienstplan`.
  - **Meine Antraege & Tausch auf einen Blick:** Kompakte Status-Kachel fuer offene Antraege sowie kuerzlich bewilligte/abgelehnte Entscheidungen (Urlaub, Zeitkorrektur, Homeoffice, Diensttausch) mit Direkt-Link.
- **Leitungs-Dashboard & "Wer ist gerade da?" (`dashboard.html.twig`, `overview.html.twig`):**
  - Fuer verknuepfte Leitungen/Planer das `Leitungs- & Planungs-Aktionszentrum` ueber `Mein Tag & Meine Woche` setzen; `Stempeluhr-Kiosk oeffnen` fuer `ROLE_MITARBEITER` ausblenden; Schnellstart-Deep-Links (`#tab-bereiche`, `app_staff_create`) korrigieren.
  - Prominente Live-Anwesenheits-Kachel **"Wer ist gerade da?"** (Anzahl & Personenliste: gerade eingestempelt / in Pause / heute geplant / abwesend; greift sauber auf bestehende Live-Stempel- und Tagesplandaten zu, ohne neue DB-Migration).
- **Regional-Cockpit (`ROLE_REGIONALLEITUNG`):**
  - Gebuendelte Uebersicht offener Aufgaben/Hinweise ueber alle zugeordneten Einrichtungen plus explizite Liste der zugeordneten Einrichtungen und deren Leitungen inkl. Direkt-Buttons (`Uebersicht`, `Dienstplan`, `Einstellungen`, `Funktionsuebersicht`).
- **Traeger-Cockpit (`ROLE_TRAEGER` / Organisationsansicht):**
  - Gebuendelte Uebersicht fuer zugeordnete Regionalleitungen (sofern vorhanden) und Einrichtungsleitungen plus explizite Zuordnungs-Uebersicht (Einrichtungen, Leitungen, Regionalleitungen) mit Direkt-Buttons in Einrichtungen und Traeger-Konfiguration.

### 26B: Traeger, Einrichtungen, Einstellungen, Zeit-only-Profile & Mitarbeiter-Stammdaten (Cluster A)

- **"Wer ist gerade da?" & Sidebar-Bezeichnung (`AppShellNavigationBuilder`, `settings.html.twig`, `dashboard.html.twig`):**
  - Sidebar-Eintrag in Block 3 von `Wer ist gerade da?` auf **`Team-Stempelzeiten`** umbenennen.
  - Cockpit-Karte **"Wer ist gerade da?"** so schaerfen, dass alle aktuell anwesenden Mitarbeitenden direkt namentlich (inkl. Bereich / Pause / Homeoffice) auf einen Blick sichtbar sind.
  - Neuer Einrichtungs-Schalter **`employees_can_view_live_presence`** (_"Mitarbeitende duerfen im Cockpit sehen, wer gerade da ist"_, Standard: **Aus**, analog zu `employees_can_view_team_schedule`): Bei `An` sehen auch `ROLE_MITARBEITER` im Cockpit eine kompakte, streng DSGVO-konforme Namensliste ausschliesslich der aktuell Anwesenden (eingestempelt / in Pause - niemals Abwesenheiten oder Fehlzeiten).
- **Zeit-only-Profile & traegerweite Mitarbeiter-Verknuepfung (0 DB-Migrationen):**
  - Schalter **"Im Wochen-Dienstplan einplanen"** (Standard: Ja, gespeichert im bestehenden `extended_profile_json`): Bei `Aus` ("Nur Zeiterfassung & Abwesenheiten") laufen Stempeluhr, Monats-Zeiterfassung, EES, Urlaub, Krank & Ueberstundenkonto normal; Wochenplan, Auto-Planer, Regel-Studio & Besetzungsregeln blenden die Person aus, ebenso `Mein Dienstplan` & `Meine Woche`.
  - Konten-Formular & Rollen-Aufstieg: `ROLE_LEITUNG`, `ROLE_REGIONALLEITUNG`, `ROLE_TRAEGER` und `ROLE_ADMIN` duerfen optional mit einem Mitarbeiterdatensatz einer beliebigen Einrichtung desselben Traegers verknuepft werden (und behalten diese Verknuepfung beim Rollen-Aufstieg).
- **Gemeinsamer Ungespeichert-Schutz (`assets/ui/unsaved-changes.ts`):**
  - Auslagerung des Phase-25B-Musters in ein wiederverwendbares UI-Modul (Weiterbetrieb im Regel-Studio) und Aktivierung auf `settings.html.twig`, `staff/form.html.twig`, `carriers.html.twig`, `carrier_*`, `schedule_codes_*` und `mobility.html.twig`.
- **Progressive Disclosure & Doppelungen bereinigen:**
  - `settings.html.twig`, `carriers.html.twig`, `_lead_approval_section.html.twig`: Bei deaktivierter Live-Stempeluhr alle Stempeluhr-/Kiosk-Unterfelder ausblenden; bei `Unbegrenzt speichern` das Tagesfeld ausblenden; bei deaktivierter `Freigabepflicht` die Freigeber-Checkboxen ausblenden.
  - `staff/form.html.twig` & `staff-wizard.ts`: Im gefuehrten Create-Wizard die doppelten Original-Steuerelemente unterhalb der Frage-Karten ausblenden (`data-wizard-only-expert`).
  - `staff-form.ts`: In Vertragsphasen nur den aktiven Verteilungs-Zweig (`fixed_weekday_hours` vs. `flexible_pool`) und bei Nicht-Einrichtungstagen nur den aktiven Auswahl-/Tagesart-Zweig zeigen; `Jugendlich (< 18)`-Fallback bei gepflegtem Geburtsdatum deaktivieren/ausblenden; Urlaubsrechner im Edit sinnvoll vorbelegen.
  - `_schedule_code_form.html.twig`: `Anteil / Faktor` und Color-Picker nur einblenden, wenn fachlich aktiv.
  - `mobility.html.twig`: Deaktivierte AZV-/RT-Felder ausblenden.
- **Auffindbarkeit, Listen & klare Struktur:**
  - **Sortier-UI aktivieren:** Bestehende Backend-Routen `app_facility_area_reorder` (`settings.html.twig`, Tab `Bereiche`) und `app_staff_reorder` (`staff/index.html.twig`) ueber tastatur-/touchfreundliche (`>= 44px`) `Hoch`-/`Runter`-Buttons nutzbar machen.
  - **Mitarbeiterliste filtern (`staff/index.html.twig`):** CSP-sichere Client-Filterleiste (Suche nach Name/Kuerzel/PNr, Bereich, Status `Alle / Aktiv / Inaktiv` + Trefferzaehler) sowie sekundarer Link zu `Mehrzeit-Gutschriften`.
  - **Traeger-Uebersicht (`/carriers`) aufraeumen:** `Vorhandene Traeger` nach oben, die 2 Anlage-/Zuordnungsformulare in `<dialog>` / `<details>`, kompakte Aktionsfuehrung pro Zeile, doppelte Terminologie-Felder im Edit-Dialog durch Link auf `/carriers/{id}/terminology` ersetzen, plus kompakte Traeger-Subnav auf `carrier_*`-Unterseiten.
  - **Stammdaten-Konsistenz & Klartext:** Im Mitarbeiter-Edit `Eintritts-/Austrittsdatum` (Tab 1) und `Vertragsphasen` (Tab 2) an den Create-Wizard angleichen; `default_view_detail_level` als beschriftetes `<select>`; Live-`h:mm`-Vorschau bei Minuten-Uebertraegen; `Kataloge` klar von `Export-ZIP-Passwort` trennen/verlinken; `Freigabekette`-Button auf `/facilities`-Karten konsistent zeigen.
- **Bestaetigungsdialoge (`<dialog class="app-dialog">`):**
  - Fuer dauerhafte Versetzung (`mobility.html.twig`), Abordnung stornieren/verkuerzen, Bereich entfernen und Mitarbeiter deaktivieren.

### 26C: Zeiterfassung, Monats-/Sammelansicht, EES, Abwesenheiten, Tausch, Termine, Freigaben & Kiosk (Cluster B)

- **Kritische Sicherheits- & Datenverlust-Fixes:**
  - **Kiosk-PIN-Setup Sicherheit & Progressive Disclosure (`KioskController::pinSetup()`):** Weiterleitung nach PIN-Einrichtung auf die isolierte `app_kiosk_punch` statt ins volle `app_time_tracking_dashboard`; neue PIN-Felder bei aktivem `use_existing_pin` dynamisch ausblenden/deaktivieren.
  - **Kiosk-PIN-Dialog Tablet-Tastatur:** Doppel-Tastatur auf iPads/Android verhindern (`inputmode="none"` / Touch-sicheres Fokus-Handling + dezenter Tastatur-Umschalter fuer Hardware-Tastaturen); E-Mail/Passwort-Login sauber unterhalb des PIN-Rasters trennen und `Karte entfernen` sicher von `Abbrechen` abruecken.
  - **Kiosk-Stempeluhr Konsistenz:** Arbeitsort-Leiste ueber dem 4-Button-Raster anordnen und `defaultWorkLocation` respektieren.
  - **EES-Unterschrift schuetzt ungespeicherte Bemerkungen:** `timesheet-remarks.ts` faengt `[data-signature-pad-form]` bei Dirty-State ueber `#timesheet-unsaved-dialog` ab; im `drawn_canvas`-Modus das optionale Namensfeld klar kennzeichnen und technische Hash-/Revision-Daten hinter `(i)` / `<details>` einordnen.
  - **Wochenplan-Freigaben (`release-calendar.ts`):** Kein heimlicher Fallback auf ausgeblendete Wochen bei `visibleCheckboxes.length === 0`; Button deaktivieren und sichtbare Anzahl im Label zeigen.
  - **Kalender & Phase-25A-Kontinuitaet:** Im Monatskalender-Tagesdialog (`#calendar-day-dialog-*`) `view: 'personal'` und `staff` mitgeben; `ReportingController::$canPlanTeamSchedule` aus echter Berechtigung statt Rollen-Ungleichheit ableiten.
- **Ablaeufe entdoppeln & bedienbar machen:**
  - **Einheitliche Freigabe-Warteschlange:** `app_absence_requests_hub?tab=approvals` als zentrale Genehmigungsstelle fuer Zeitkorrekturen & `KO -> KA`-Attestforderungen (von `app_schedule_changes` dorthin verlinken statt Karten zu duplizieren; in `tab=requests` direkter Shortcut `Zeitkorrektur beantragen` + Sprung-Pills zu Homeoffice & eigenen Antraegen).
  - **Quoten-Tab (`tab=quotas`):** Progressive Disclosure (`Ganzjaehrige Standardregel` vs. `Zeitraum / Ferienregel`), `Bearbeiten`-Button (nutzt bestehende `rule_id`-Logik) und `<dialog class="app-dialog">` beim Loeschen.
  - **Tausch- & Vertretungsformular (`changes.html.twig`):** `#cov-partner` bei `shift_adjustment` ausblenden, Zeit-Normalisierung fuer alle Zeitfelder, praezise Planer-Labels und optionaler Schalter fuer taguebergreifenden Tausch (`partner_work_date`).
  - **Monats- & Sammel-Zeiterfassung:** Kryptisches `"x" = ausblenden` durch verstaendliche Hilfe/Steuerung ersetzen, Doppel-Bemerkungsformular fuer Leitungen auf eigenem Bogen entschaerfen, einheitliche Buttons `Drucken` / `Als PDF speichern` und einheitliche Filter-Navigation; in `timesheet_bulk` klickbare EES-Status-Filterpills + Sprung-Index (im Druck ausgeblendet).
  - **Stempeluhr & Meine Termine:** Toten `Eigene Stempeluhr`-Button in `overview.html.twig` fuer unverknuepfte Rollen ausblenden und `Mehrzeit-Gutschriften`-Link in `dashboard.html.twig` anzeigen; in `my_events.html.twig` `Zum Wochenplan`, `Ganztags`-Toggle (blendet Zeiten aus), Wochenendtage und Direktlink zu Tab 4 bei leerer Vorlagenliste ergaenzen.
  - **`Team-Stempelzeiten` (`time_tracking/overview.html.twig`):** Fehleranfaelliges Monats-Textfeld durch echte **Monats- & Jahres-`<select>`-Dropdowns** ersetzen sowie Schnellfilter **`Nur gerade Anwesende`** ergaenzen.
- **Durchgaengige `(i)`-Tooltips (`_info_tip.html.twig`):**
  - Verstaendliche Klartext-Hilfen fuer `EES`, `SHA-256`, `Karenztage`, `AZV`, `RT`, `BU`, `KO/KA/KK`, `Altbestand`, `eAU`, `MPA`, `ArbZG/JArbSchG`, `Vier-Augen-Prinzip`, `Abweichungsschwellenwert` und Saldo-Berechnungsgrundlage.

### 26D: Admin, Step-Up-Sicherheit, Benutzer/Rollen, Profil, Mail, Support, Berichte & Exporte (Cluster C)

- **Kritische Sicherheits- & Konsistenz-Fixes:**
  - **`/admin/system` Aktion #5 absichern:** `Aufbewahrungspruefung jetzt manuell ausfuehren` mit `<dialog class="app-dialog">` (Vorschau betroffener Konten) + `_step_up_fields.html.twig` + `verifyStepUpOrFlash()` in `SystemMaintenanceController` absichern. Dreifache Verschluesselungs-Status-Wiederholung straffen und Schluesselrotation standardmaessig auf `Nur Dry-Run ausfuehren` vorbelegen.
  - **Jahreswechsel-Dialog korrigieren (`year_rollover.html.twig`):** Widerspruch zwischen Banner und `#rollover-overwrite-dialog` beheben (klarstellen, dass Startsalden aktualisiert werden und geplante Wochen erhalten bleiben).
  - **6 riskante Sofort-Aktionen mit `<dialog class="app-dialog">` absichern:** `Kiosk-PIN loeschen & alle Geraete widerrufen`, `Konto sofort sperren` (`user_edit`), `Rollen-Aufstieg durchfuehren`, `Passwort entfernen` (`carrier_export_password`), `Ausgewaehlte loeschen` (`notifications`) und `Profilbild entfernen`.
- **Ungespeichert-Schutz & Progressive Disclosure:**
  - Gemeinsamen `assets/ui/unsaved-changes.ts` auf `security.html.twig`, `mail_settings.html.twig` (inkl. Hinweis vor `Test-Mail senden` bei ungespeicherten Serverdaten), `user_edit.html.twig`, `users.html.twig`, `security_settings.html.twig`, `legal_settings.html.twig`, `permission_groups.html.twig` und `admin_detail.html.twig` aktivieren.
  - `mail_settings.html.twig`: Cron-Geheimnis-Felder bei deaktiviertem `#mail-custom-cron-enabled` ausblenden; gesperrten globalen Fallback klar kennzeichnen; die 1.200-Zeilen-Seite mit `section-tabs` in 3 ruhige Tabs (`Versand & Test`, `Ausloeser & Limits`, `Cron & Zuruecksetzen`) gliedern und IT-Begriffe mit Klartext + `(i)` versehen.
- **Listen, Support, Sicherheit & Berichte aufraeumen:**
  - **Benutzerkonten (`/accounts`) & Admin-Listen (`/admin/permission-groups`, `/admin/facility-types`, `/admin/terminology`):** Bestandslisten nach oben, permanente Anlageformulare in `<dialog>` / `<details>` (Berechtigungsgruppen kompakt einklappbar); auf `/accounts` CSP-sichere Client-Suche & Filter (Name/E-Mail, Rolle, Status, MFA).
  - **Support-Admin (`admin_detail.html.twig`):** Doppelten oeffentlichen Antwortkanal entfernen (Antworten einheitlich im Chat-Verlauf; altes `reporter_reply` nur noch lesend anzeigen, falls Alttext existiert).
  - **Sicherheit & Profil:** Live-Minuten-Vorschau neben Sekunden-Inputs (`/admin/security-settings`, `/account/security`), doppelte Uebersichtskarte auf `/admin/security-settings` entfernen, `/account/security` klar benennen (`Mein Konto, Einstellungen & Sicherheit`) inkl. Sprung-Badges fuer `Kiosk-PIN` und `Startseite`.
  - **Audit-Log (`/admin/audit-log`):** Suche/Akteur-/Datumsfilter, Hinweis zu Gesamtanzahl/Limit, erweiterte Bereichsfilter und deutsches Datumsformat (`d.m.Y H:i:s UTC`).
  - **Berichte, Funktionsuebersicht, Export & Auto-Planer:** `weekend`-Parameter im Bereichsplan erhalten; einheitlich `Drucken` / `Als PDF speichern`; Jahreszusammenfassung verlinkt auf den echten Startmonat des `annualPeriod` statt fest `month: 1`; `wirePasswordFieldHelpers()` + korrigierter Settings-Deep-Link auf `export.html.twig`; `Zum Wochenplan` + `(i)` auf `auto_schedule.html.twig`; einklappbare Filterzusammenfassung, Dirty-Hinweis & Ablauf-Schwellen-`(i)` auf `functions.html.twig`; flaechendeckende `_info_tip.html.twig`-Hilfen in allen genannten Cluster-C-Seiten.

---

## Umsetzungsprotokoll (append-only)

_(Eintraege werden nach Abschluss von 26A-1, 26A-2, 26B, 26C und 26D hier angehaengt.)_

### Phase 26A-1 (Additive 3-Ebenen-Rollen-Sidebar & App-Shell-Entruempelung)

- **Navigation & DTOs (`AppShellNavigation.php`, `NavGroup.php`, `AppShellNavigationBuilder.php`):** Seitennavigation auf die additive Top-Down-Reihenfolge `1. Mein Bereich` -> `2. Planung & Team` -> `3. Leitung & Einrichtung` -> `4. Region` -> `5. Organisation / Traeger` -> `6. Verwaltung & System` umgestellt. `AppShellNavigation` um `personalFacilityId`, `personalFacilityName` und `isPersonalFacilityDifferentFromActive`, `NavGroup` um `moreItems`, `hasActiveMoreItem`, `contextHint` und `hasMoreItems()` erweitert.
- **Entkoppelter persoenlicher Kontext & Deduplizierung:** `resolvePersonalHomeFacility()` bindet `1. Mein Bereich` fest an die Stamm-Einrichtung von `linkedStaffId` (Fast-Path ohne Zusatz-Query bei gleicher Einrichtung; Hinweis `Stamm: <Name>` bei Abweichung). Cross-Block-Deduplizierung verhindert doppelte `href`-Links zwischen `Mein Bereich`, `Planung & Team` und `Leitung & Einrichtung`; `Mitarbeiter-Kalender` verlinkt direkt auf `app_calendar_default` (ohne `/reports#calendar`-Umweg). `finalizeGroup()` befoerdert `moreItems` nach `items`, falls keine Hauptpunkte vorhanden sind.
- **Templates & CSS (`_app_sidebar.html.twig`, `_app_topbar.html.twig`, `base.html.twig`, `shell.css`):** Natives `<details class="app-nav-more">` fuer `Weiteres` (automatisch `open` bei aktivem Eintrag, 0 Inline-JS/Styles), `.app-nav-scope-divider`, `.app-nav-personal-hint` und `.app-nav-group-body` ergaenzt. Desktop-Rail (`1024-1440px`) und `360px` Mobile Drawer (`min-height: 2.75rem`, `display: block`/`flex`-Reset bei `.is-sidebar-collapsed`) mit Variante-A-Tokens (0 Hex-Farben, 0 `!important`) abgestimmt.
- **App-Shell-Entruempelung:** `Benachrichtigungen` nur noch in der Topbar-Glocke, `Konto & Sicherheit` nur noch im Profilmenue und `Support / Fehler melden` nur noch in der Sidebar-Fusszeile (jeweils inkl. `aria-current="page"` und Breadcrumb-Fallback `Konto / ...`).
- **Tests:** `AppShellNavigationBuilderTest`, `FacilitySubnavConsistencyTest`, `NavigationAndAccountUxTest`, `FlexibleTerminologyWorkflowTest`, `KioskUxAndPwaWorkflowTest` und `UserLifecycleAndPlannerModelWorkflowTest` angepasst.

### Phase 26A-2 (Alle 4 Rollen-Cockpits: Mitarbeiter, Leitung / Wer ist gerade da, Region & Traeger)

- **Neue Batch-Contracts & O(1)-Provider (`src/Contracts/`, `AbsenceRequests`, `ShiftPlanning`, `Identity`, `WorkspaceStorage`, `Reporting`):** `FacilityRollupStatsLookupInterface` / `DoctrineFacilityRollupStatsLookup`, `MultiFacilityAbsenceRequestsSummaryInterface` / `DoctrineMultiFacilityAbsenceRequestsSummary`, `MultiFacilityShiftChangeSummaryInterface` / `DoctrineMultiFacilityShiftChangeSummary`, `FacilityLeadershipLookupInterface` / `DoctrineFacilityLeadershipLookup` sowie `DoctrineTimesheetSignatureRepository::findActiveForStaffMonths()` und erweiterte Dashboard-DTOs (`LiveStaffPresenceEntry`, `DashboardEmployeeRequestItem`, `DashboardShiftChangeItem`).
- **Mitarbeiter-Cockpit (`BuildFacilityDashboardHandler.php`, `_dashboard_employee_section.html.twig`):** EES-Unterschriften-Erinnerungsbanner fuer abgeschlossene Monate der letzten 3 Monate (nicht unterschrieben oder nach Unterschrift geaendert, mit 1-Klick-Link zum Monatsbogen), "Mein Tag heute" inkl. Live-Stempelstatus, "Meine Woche" (Mo-Fr plus belegte Wochenendtage) mit sofort sichtbaren Badges fuer abweichende Bereiche/Etagen, Termine, Abordnungen & genehmigte Diensttausche sowie "Meine Antraege & Tausch" (offen + kuerzlich entschieden der letzten 14 Tage, je bis zu 5 Eintraege).
- **Leitungs-Cockpit (`DashboardController.php`, `dashboard.html.twig`, `BuildFacilityDashboardHandler.php`):** `Leitungs- & Planungs-Aktionszentrum` steht fuer verknuepfte Leitungen/Planer oberhalb von "Mein Tag & Meine Woche"; neue Live-Anwesenheits-Kachel **"Wer ist gerade da?"** (eingestempelt / in Pause / heute geplant / ausgestempelt / strikt DSGVO-neutral `Abwesend`, bereichsgefiltert fuer eingeschraenkte `Planer`, Fallback auf Tagesplan ohne Live-Stempeluhr); `Stempeluhr-Kiosk oeffnen` fuer `ROLE_MITARBEITER` ausgeblendet; Schnellstart-Deep-Links auf `/settings#tab-bereiche` und `/staff/new` (`app_staff_create`) korrigiert.
- **Regional- & Traeger-Cockpit (`RoleCockpitsController.php`, `BuildRegionalDashboardHandler.php`, `BuildCarrierDashboardHandler.php`, `ReportingAccessPolicy.php`, `regional_dashboard.html.twig`, `carrier_dashboard.html.twig`, `_cockpit_facilities_table.html.twig`):** Neue Routen `GET /region/dashboard` (`app_regional_dashboard`, strikt `ROLE_REGIONAL_LEAD` mit `RegionalLeadScope`- und `carrierId`-Doppelfilter) und `GET /carriers/{carrierId}/dashboard` (`app_carrier_dashboard`, `ROLE_CARRIER` der eigenen Organisation sowie `ROLE_ADMIN`/`ROLE_SUPER_ADMIN`); Kiosk-Hard-Firewall (`403`) auf allen 3 Cockpit-Routen; aggregierte KPIs, Einrichtungs-/Leitungstabellen mit Direkt-Buttons, Regionalleitungen-Liste (Traeger) und Organisations-Konfigurations-Schnellzugriffe.
- **Navigation & Startseiten (`AppShellNavigationBuilder.php`, `PostLoginStartPageResolver.php`):** Block 4 verlinkt `Regional-Uebersicht` direkt auf `app_regional_dashboard`, Block 5 verlinkt `Organisations-Uebersicht` direkt auf `app_carrier_dashboard`; Rollen-Standard-Startseite fuer `ROLE_REGIONAL_LEAD` auf `/region/dashboard` und fuer `ROLE_CARRIER` auf `/carriers/{carrierId}/dashboard` (Fallback `/facilities`) umgestellt.
- **Tests:** `RoleCockpitsWorkflowTest` (neu), `NPlusOneQueryGuardTest` (erweitert auf 11 Testmethoden / 12 Routen: `/facilities/{id}/dashboard <= 32`, `/region/dashboard <= 25`, `/carriers/{id}/dashboard <= 28`), `DashboardAndErrorPagesTest`, `FlextimeAndStartPageWorkflowTest`, `PostLoginStartPageResolverTest`, `BuildFacilityDashboardHandlerTest` und `AppShellNavigationBuilderTest`.

### Phase 26B (Zeit-only-Profile, traegerweite Verknuepfung, Wer-ist-da-Opt-in, gemeinsamer Ungespeichert-Schutz & Cluster-A-UX)

- **Live-Anwesenheit Opt-In (`migrations/Version20270105100000.php`, `FacilityEntity`, `FacilityDataExporter`, `BuildFacilityDashboardHandler`, `_dashboard_employee_section.html.twig`):** Neue Multi-Plattform-Spalte `facility.employees_can_view_live_presence` (Standard `false`, SQLite + MariaDB/MySQL, AES-256-Export-Paritaet). Bei aktiver Live-Stempeluhr sehen `ROLE_MITARBEITER` im Cockpit ausschliesslich aktuell anwesende Personen (`Working` / `OnBreak`, `publicScheduleName()`, Bereich, `Homeoffice`, `sinceFormatted: null` - niemals Abwesenheiten, Krankheiten, Geplante oder Ausgestempelte). Sidebar-Eintrag in Block 3 auf **`Team-Stempelzeiten`** umbenannt.
- **Zeit-only-Profile & traegerweite Verknuepfung (0 zusaetzliche Migrationen):** Schalter **`Im Wochen-Dienstplan einplanen`** (`is_scheduled_in_roster` in verschluesseltem `extended_profile_json`, Badge `Nur Zeiterfassung` in `/staff`): bei `Aus` volle Stempeluhr/Monatsbogen/EES/Abwesenheit, aber ausgeblendet in Wochenplan, Auto-Planer, Regel-Studio, Besetzungsregeln, `Mein Dienstplan` & `Meine Woche`. Neue Contracts/Services `StaffHomeFacilityLookupInterface` / `DoctrineStaffHomeFacilityLookup`, `StaffLinkScopeValidator` und `PersonalHomeFacilityGuard` erzwingen strikte Mandanten-/Traegertrennung (Self-Service nur fuer eigene `linkedStaffId`, keine fremden Verwaltungsrechte) und erhalten die Verknuepfung beim Rollen-Aufstieg (`STAFF_LINK_KEEP` als Standard).
- **Gemeinsamer Ungespeichert-Schutz & Cluster-A-UX (`assets/ui/unsaved-changes.ts`, `_unsaved_changes_dialog.html.twig`, `_carrier_subnav.html.twig`, `staff-list-filter.ts`, `overtime-format.ts`):** Auslagerung von `assets/automation/unsaved-changes.ts` nach `assets/ui/unsaved-changes.ts` und Aktivierung auf `settings`, `carriers`, `carrier_*`, `schedule_codes_*`, `_lead_approval_section`, `staff/form` und `staff/mobility`. Progressive Disclosure in `settings`, `carriers`, `_lead_approval_section`, `_schedule_code_form`, `staff-wizard`, `staff-form` (Vertragsphasen, Nicht-Einrichtungstage, `Jugendlich`-Fallback) und `mobility` (deaktivierte AZV/RT). Client-Filterleiste (`staff-list-filter.ts`), `Hoch`/`Runter`-Sortierbuttons (`>= 44px`, Bereiche & Mitarbeitende), `Mehrzeit-Gutschriften`-Schnelllink, Live-`h:mm`-Vorschau, angeglichene Edit-Tabs (`Eintritt`/`Austritt` in Tab 1, `Vertragsphasen` in Tab 2, Tab 4 `Urlaub & Salden`), beschriftetes `default_view_detail_level`-`<select>`, getrennte Tabs `Kataloge` vs. `Export-Passwort`, aufgeraeumtes `/carriers` inkl. 8-Seiten-Subnav, konsistenter `Freigabekette`-Button auf `/facilities` sowie `<dialog class="app-dialog">` fuer Bereich entfernen, Mitarbeiter deaktivieren, dauerhafte Versetzung und Abordnung stornieren/verkuerzen.
- **Tests:** `Phase26BWorkflowTest` (neu), `TimeOnlyStaffProfileAndHomeLookupTest` (neu), `tests/Frontend/staff-list-filter.test.ts` (neu), sowie angepasste/erweiterte Tests `MigrationsSchemaSyncTest`, `PromoteUserHandlerTest`, `BuildFacilityDashboardHandlerTest`, `TimesheetSignatureVisibilityPolicyTest`, `AppShellNavigationBuilderTest`, `FacilitySubnavConsistencyTest`, `FlexibleTerminologyWorkflowTest`, `StaffMobilityAndPromotionWorkflowTest`, `StaffWizardAndSettingsUxTest`, `UserLifecycleAndPlannerModelWorkflowTest`, `tests/Frontend/unsaved-changes.test.ts` und `tests/Frontend/account-role-visibility.test.ts`.

### Phase 26C (Team-Stempelzeiten Filter/Selects, Kiosk-Sicherheit, EES-Schutznetz, Entdoppelung & Cluster-B-UX)

- **Team-Stempelzeiten & Stempeluhr (`overview.html.twig`, `dashboard.html.twig`, `TimeTrackingController`, `LoadFacilityTimeTrackingOverviewHandler`, `overtime_credits.html.twig`):** Monats-Textfeld durch echte **`Monat`- (`m=1..12`) & `Jahr`-`<select>`-Dropdowns (`year`, Fallback `?month=JJJJ-MM`)** ersetzt; Schnellfilter **`Nur gerade Anwesende (N)`** (`status=present`, bereichsgefiltert & DSGVO-sicher fuer `Working`/`OnBreak`) ergaenzt; toten **`Eigene Stempeluhr`**-Button fuer unverknuepfte Rollen via `canClockOwn` ausgeblendet; **`Mehrzeit-Gutschriften`**-Schnelllink auf `time_tracking/dashboard.html.twig` ergaenzt.
- **Kiosk-Sicherheit & Ergonomie (`KioskController`, `KioskPunchController`, `kiosk_pin_setup.html.twig`, `kiosk_login.html.twig`, `kiosk_punch.html.twig`, `kiosk-login.ts`):** `KioskController::pinSetup()` leitet nach Aktivierung direkt auf das isolierte **`app_kiosk_punch`** statt ins volle `app_time_tracking_dashboard` weiter; **`use_existing_pin`** blendet/deaktiviert neue PIN-Felder dynamisch; Touch-sicherer PIN-Dialog mit `inputmode="none"` auf Touch-Geraeten + Umschalter **`Tastatur nutzen`** / **`Ziffernfeld nutzen`** (ohne Doppel-Tastatur); E-Mail-/Passwort-Login unterhalb des Kartenrasters getrennt (`<details class="kiosk-password-section">`); **`Karte entfernen`** in **`Geraete-Optionen`** abgerueckt; vollbreite Arbeitsort-Leiste oberhalb des 4-Button-Stempelrasters mit `defaultWorkLocation` (`isKioskRequest: true` -> sicherer Standard `Vor Ort`) sowie Shared-Device-Abmeldehinweis bei Nicht-PIN-only-Sitzungen.
- **EES-Schutznetz, Monats-/Sammel-Zeiterfassung & Kalender (`ReportingController`, `timesheet.html.twig`, `timesheet_bulk.html.twig`, `calendar_month.html.twig`, `calendar_year.html.twig`, `timesheet-remarks.ts`, `signature-pad.ts`, `bulk-timesheet-filter.ts`):** Capture-Phase-Intercept fuer `[data-signature-pad-form]` bei ungespeicherten Bemerkungen ueber **`#timesheet-unsaved-dialog`** (kontextspezifische Warnkopie, sicheres `redirect_to`-Clearing); optionaler Namenszug-Hinweis im `drawn_canvas`-Modus; eingeklappte **`Technische Pruefdaten (SHA-256, Revision, UTC)`** (`.timesheet-ees-print-proof.print-only` im Druck); einheitliche Buttons **`Drucken`** / **`Als PDF speichern`**; entschaerfte eigene Bemerkungen (`#timesheet-own-notes-panel`) + **`Ausblenden`/`Einblenden`**-Button statt kryptischem `"x"`; in `timesheet_bulk` klickbare EES-Status-Filterpills + druckfreier Schnellsprung-Index; im Monatskalender-Tagesdialog Erhalt von `view=personal&staff=...` bei berechtigungsbasiertem **`$canPlanTeamSchedule`**.
- **Entdoppelung, Freigaben, Tausch, Termine & `(i)`-Hilfen (`absence_requests/index.html.twig`, `changes.html.twig`, `my_events.html.twig`, `requests-ui.ts`, `shift-change-form.ts`, `release-calendar.ts`, `my-events-form.ts`, `EmployeeDayEventsController`, `EmployeeDayEventsService`):** Zentrale Freigabe-Warteschlange **`?tab=approvals`** als einzige Entscheidungsstelle fuer Zeitkorrekturen & `KO -> KA`-Attestforderungen (Verlinkung aus `changes.html.twig` und `sick_leave`-Tab); Sprung-Pills in `tab=requests` inkl. `Zeitkorrektur beantragen`; `tab=quotas` mit Umschalter **`Ganzjaehrige Standardregel` vs. `Zeitraum / Ferienregel`**, in-place **`Bearbeiten`** (`rule_id`) & **`<dialog class="app-dialog">`**-Loeschbestaetigung; `shift-change-form.ts` blendet `#cov-partner` bei `shift_adjustment` aus, normalisiert alle Zeitfelder und ergaenzt **`partner_work_date`** fuer taguebergreifenden Tausch; `release-calendar.ts` entfernt den heimlichen Hidden-Week-Fallback; `my_events.html.twig` ergaenzt **`Zum Wochenplan`**, **`Ganztags`**-Toggle, Wochenend-Support (`?weekend=1` / `allow_weekend=1`) & Leerzustands-Link zu Tab 4 (`#event-templates`); flaechendeckende Klartext-`(i)`-Tooltips (`_info_tip.html.twig`).
- **Tests:** `tests/Functional/Phase26CWorkflowTest.php` (neu), `tests/Frontend/bulk-timesheet-filter.test.ts` (neu), sowie angepasste/erweiterte Tests `KioskLoginAndAvatarWorkflowTest`, `PdfExportWorkflowTest`, `SwapsTimeCorrectionAndNotificationsWorkflowTest`, `UserLifecycleAndPlannerModelWorkflowTest`, `tests/E2E/helpers.ts` und `tests/Frontend/requests-ui.test.ts`.
