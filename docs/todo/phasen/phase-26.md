# Phase 26: Projektweiter UX-, Schutznetz- & Intuitivitaets-Feinschliff (Pre-1.0)

**Status:** `[ ]` Offen (finale Qualitaets- & UX-Phase vor Release v1.0.0)
**Fokus:** Umsetzung aller `[P1]`- und wirkungsvollen `[P2]`-Befunde aus dem vollstaendigen 98-Routen-UX-Audit (`.cache/antigravity/26-audit-cluster-{a,b,c}.md`). Einheitliche Schutznetze (Ungespeichert-Warnungen, `<dialog class="app-dialog">`-Bestaetigungen, Step-Up-Luecke schliessen), konsequentes Progressive Disclosure, Abbau von Doppelungen, leicht auffindbare Kernfunktionen und ruhige `(i)`-Klartext-Hilfen - bei 0 Funktionsverlust. Alle `[P3]`-Punkte bleiben bewusst fuer `v1.1.0` geparkt.

---

## Uebergreifende Leitprinzipien (verbindlich fuer 26A, 26B, 26C)

- **Ein gemeinsamer Ungespeichert-Wachter:** Wiederverwendbares Strict-CSP-Modul `assets/ui/unsaved-changes.ts` (Baseline-FormData-Diff, `beforeunload`, `section-tab:before-change` + `<dialog class="app-dialog">`, keine Fehlwarnungen bei Sofort-JSON-Aktionen oder echten Submits).
- **Konsequentes Progressive Disclosure:** Sich gegenseitig ausschliessende Optionen blenden inaktive Zweige inkl. aller Unterfelder per `hidden` (+ `disabled` wo noetig) sauber aus.
- **Keine riskanten Ein-Klick-Sofortaktionen:** Destruktive oder weitreichende Aktionen nutzen durchgaengig `<dialog class="app-dialog">` mit 1-Satz-Folgehinweis (kein `confirm()`/`alert()`, 0 `innerHTML`).
- **Klartext statt Fachchinesisch:** Einheitliche `_info_tip.html.twig` `(i)`-Popovers fuer Fachbegriffe und einheitliche Button-Sprache (`Drucken` vs. `Als PDF speichern`).
- **O(1)-Performance & Null Regression:** Bestehende URLs/Bookmarks, `NPlusOneQueryGuardTest`-Budgets (`delta === 0`), Strict CSP, Variant-A-Tokens (0 Biome-Warnungen), WCAG 2.1 AA (Light/Dark) und 360px-Mobilansicht bleiben 100 % gruen.

---

## Checkliste

- [ ] **26A - App-Shell, Dashboard, Traeger, Einrichtungen & Mitarbeiter-Stammdaten (inkl. gemeinsamem `unsaved-changes.ts`)**
- [ ] **26B - Zeiterfassung, Monats-/Sammelansicht, EES, Abwesenheiten, Tausch, Termine, Freigaben & Kiosk**
- [ ] **26C - Admin, Step-Up-Sicherheit, Benutzer/Rollen, Profil, Mail, Support, Berichte & Exporte**

---

## Detailanforderungen

### 26A: App-Shell, Dashboard, Traeger, Einrichtungen & Mitarbeiter-Stammdaten

- **Gemeinsamer Ungespeichert-Schutz (`assets/ui/unsaved-changes.ts`):**
  - Auslagerung des Phase-25B-Musters in ein wiederverwendbares UI-Modul (inkl. Weiterbetrieb im Regel-Studio) und Aktivierung auf `settings.html.twig`, `staff/form.html.twig`, `carriers.html.twig`, `carrier_*`, `schedule_codes_*` und `mobility.html.twig`.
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
  - **Stammdaten-Konsistenz & Klartext:** Im Mitarbeiter-Edit `Eintritts-/Austrittsdatum` (Tab 1) und `Vertragsphasen` (Tab 2) an den Create-Wizard angleichen; `default_view_detail_level` als beschriftetes `<select>`; Live-`h:mm`-Vorschau bei Minuten-Uebertraegen; `Kataloge` klar von `Export-ZIP-Passwort` trennen/verlinken.
  - **App-Shell & Dashboard:** Dreifach-Links (`Benachrichtigungen`, `Konto & Sicherheit`, `Support`) zwischen Sidebar-Footer und Topbar bereinigen; auf dem Dashboard `Stempeluhr-Kiosk oeffnen` fuer `ROLE_MITARBEITER` ausblenden, fuer Leitungen/Planer das Aktionszentrum vor `Mein Tag` setzen, Schnellstart-Deep-Links (`#tab-bereiche`, `app_staff_create`) korrigieren und `Freigabekette`-Button auf `/facilities`-Karten konsistent zeigen.
- **Bestaetigungsdialoge (`<dialog class="app-dialog">`):**
  - Fuer dauerhafte Versetzung (`mobility.html.twig`), Abordnung stornieren/verkuerzen, Bereich entfernen und Mitarbeiter deaktivieren.

- **Klare Trennung "Einsicht" vs. "Planung & Verwaltung" in der Sidebar (Additives Rollen-Menue):**
  - Linke Navigation konsequent in getrennte Abschnitte gliedern: **1. Mein Bereich** (persoenliche Einsicht & Selbstbedienung: eigener Dienstplan `?view=personal`, eigene Stempeluhr/Monatsbogen, eigene Antraege/Tausch/Termine - fuer unverknuepfte Admins/Traeger sauber ausgeblendet), **2. Planung & Team** (kommt fuer Planer/Leitung/Admin unveraendert zusaetzlich hinzu: Team-Dienstplan im Planungsmodus, Freigaben, Regel-Studio, Team-Genehmigungen `?tab=approvals`, Team-Zeiterfassung, Mitarbeitende, Berichte) und **3. Einrichtung / Organisation / System**.
  - Bei Rollen-Aufstieg (z. B. Mitarbeitende -> Dienstplaner) bleibt der gewohnte persoenliche Abschnitt an derselben Stelle erhalten; neue Planungs-Eintraege kommen lediglich klar getrennt hinzu.
  - Dreifach-Links (`Benachrichtigungen`, `Konto & Sicherheit`, `Support`) zwischen Sidebar-Footer und Topbar bereinigen; auf dem Dashboard `Stempeluhr-Kiosk oeffnen` fuer `ROLE_MITARBEITER` ausblenden, fuer Leitungen/Planer das Aktionszentrum vor `Mein Tag` setzen, Schnellstart-Deep-Links (`#tab-bereiche`, `app_staff_create`) korrigieren und `Freigabekette`-Button auf `/facilities`-Karten konsistent zeigen.

### 26B: Zeiterfassung, Monats-/Sammelansicht, EES, Abwesenheiten, Tausch, Termine, Freigaben & Kiosk

- **Kritische Sicherheits- & Datenverlust-Fixes:**
  - **Kiosk-PIN-Setup Sicherheit & Progressive Disclosure (`KioskController::pinSetup()`):** Weiterleitung nach PIN-Einrichtung auf die isolierte `app_kiosk_punch` statt ins volle `app_time_tracking_dashboard`; neue PIN-Felder bei aktivem `use_existing_pin` dynamisch ausblenden/deaktivieren.
  - **Kiosk-PIN-Dialog Tablet-Tastatur:** Doppel-Tastatur auf iPads/Android verhindern (`inputmode="none"` / Touch-sicheres Fokus-Handling + dezenter Tastatur-Umschalter fuer Hardware-Tastaturen); E-Mail/Passwort-Login sauber unterhalb des PIN-Rasters trennen und `Karte entfernen` sicher von `Abbrechen` abruecken.
  - **Kiosk-Stempeluhr Konsistenz:** Arbeitsort-Leiste ueber dem 4-Button-Raster anordnen und `defaultWorkLocation` respektieren.
  - **EES-Unterschrift schuetzt ungespeicherte Bemerkungen:** `timesheet-remarks.ts` faengt `[data-signature-pad-form]` bei Dirty-State ueber `#timesheet-unsaved-dialog` ab; im `drawn_canvas`-Modus das optionale Namensfeld klar kennzeichnen und technische Hash-/Revision-Daten hinter `(i)` / `<details>` einordnen.
  - **Wochenplan-Freigaben (`release-calendar.ts`):** Kein heimlicher Fallback auf ausgeblendete Wochen bei `visibleCheckboxes.length === 0`; Button deaktivieren und sichtbare Anzahl im Label zeigen.
  - **Kalender & Phase-25A-Kontinuitaet:** Im Monatskalender-Tagesdialog (`#calendar-day-dialog-*`) `view: 'personal'` und `staff` mitgeben; `ReportingController::$canPlanTeamSchedule` aus echter Berechtigung statt Rollen-Ungleichheit ableiten; Sidebar-Link `Mitarbeiter-Kalender` direkt auf `app_calendar_default` fuehren.
- **Ablaeufe entdoppeln & bedienbar machen:**
  - **Einheitliche Freigabe-Warteschlange:** `app_absence_requests_hub?tab=approvals` als zentrale Genehmigungsstelle fuer Zeitkorrekturen & `KO -> KA`-Attestforderungen (von `app_schedule_changes` dorthin verlinken statt Karten zu duplizieren; in `tab=requests` direkter Shortcut `Zeitkorrektur beantragen` + Sprung-Pills zu Homeoffice & eigenen Antraegen). Einheitliche Sidebar-Bezeichnung `Tausch & Zeitkorrektur`.
  - **Quoten-Tab (`tab=quotas`):** Progressive Disclosure (`Ganzjaehrige Standardregel` vs. `Zeitraum / Ferienregel`), `Bearbeiten`-Button (nutzt bestehende `rule_id`-Logik) und `<dialog class="app-dialog">` beim Loeschen.
  - **Tausch- & Vertretungsformular (`changes.html.twig`):** `#cov-partner` bei `shift_adjustment` ausblenden, Zeit-Normalisierung fuer alle Zeitfelder, praezise Planer-Labels und optionaler Schalter fuer taguebergreifenden Tausch (`partner_work_date`).
  - **Monats- & Sammel-Zeiterfassung:** Kryptisches `"x" = ausblenden` durch verstaendliche Hilfe/Steuerung ersetzen, Doppel-Bemerkungsformular fuer Leitungen auf eigenem Bogen entschaerfen, einheitliche Buttons `Drucken` / `Als PDF speichern` und einheitliche Filter-Navigation; in `timesheet_bulk` klickbare EES-Status-Filterpills + Sprung-Index (im Druck ausgeblendet).
  - **Stempeluhr & Meine Termine:** Toten `Eigene Stempeluhr`-Button in `overview.html.twig` fuer unverknuepfte Rollen ausblenden und `Mehrzeit-Gutschriften`-Link in `dashboard.html.twig` anzeigen; in `my_events.html.twig` `Zum Wochenplan`, `Ganztags`-Toggle (blendet Zeiten aus), Wochenendtage und Direktlink zu Tab 4 bei leerer Vorlagenliste ergaenzen.
- **Durchgaengige `(i)`-Tooltips (`_info_tip.html.twig`):**
  - Verstaendliche Klartext-Hilfen fuer `EES`, `SHA-256`, `Karenztage`, `AZV`, `RT`, `BU`, `KO/KA/KK`, `Altbestand`, `eAU`, `MPA`, `ArbZG/JArbSchG`, `Vier-Augen-Prinzip`, `Abweichungsschwellenwert` und Saldo-Berechnungsgrundlage.

### 26C: Admin, Step-Up-Sicherheit, Benutzer/Rollen, Profil, Mail, Support, Berichte & Exporte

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

_(Eintraege werden nach Abschluss von 26A, 26B und 26C hier angehaengt.)_
