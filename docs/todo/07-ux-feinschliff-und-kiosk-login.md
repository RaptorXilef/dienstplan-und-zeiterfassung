# UX-Feinschliff, Dynamische Einrichtungstypen & Kiosk-/Karten-Login (Phase 10)

## 1. Phase 10A [Umgesetzt] - Migrations-Fix, Navigation, Dynamische Einrichtungstypen, Info-Icons & Konten-UX

### 1.1 Kritischer DB-Migrations-Fix & Schema-Sync-Absicherung

- Multi-Plattform-Migration (MariaDB/MySQL & SQLite) fuer `staff_members`: fehlende Spalte `staff_id` ergaenzen (bestehende Datensaetze uebernehmen `staff_id = id`, Unique-Index `(facility_id, planning_year, staff_id)` pruefen) und saemtliche Entities gegen alle Migrationen abgleichen.
- Neuer PHPUnit-Test (`MigrationsSchemaSyncTest`): fuehrt alle Migrationen auf leerer Datenbank aus und validiert das entstandene Schema gegen die Doctrine-ORM-Metadaten, damit fehlende Migrationen kuenftig sofort erkannt werden.

### 1.2 Einheitliche Navigation & Reihenfolge Traeger -> Einrichtungen

- Doppelte Einrichtungs-Menueleiste ("Leiste 1") aus allen Einrichtungs-Templates entfernen, sodass ausschliesslich die einheitliche `_facility_subnav.html.twig` angezeigt wird (ergaenzt um `Benutzerkonten` fuer berechtigte Rollen).
- In der globalen Navigation und im Admin-/Superadmin-Einstieg steht **Traeger** vor **Einrichtungen** (zuerst Traeger anlegen, danach Einrichtungen - eigenstaendige Einrichtungen ohne Traeger bleiben unveraendert moeglich).

### 1.3 Dynamische Einrichtungstypen (Admin & Superadmin)

- Eigener Verwaltungsbereich fuer `ROLE_SUPER_ADMIN` und `ROLE_ADMIN`: Einrichtungstypen anlegen, umbenennen, sortieren, als **Standard-/Fallback-Typ** festlegen und loeschen.
- Standardwerte (Seed/Migration): `Kindertagesstaette`, `Hort`, `Schule`.
- **Sicherheitsregel beim Loeschen:** Der aktuelle Fallback-Typ ist geschuetzt (Loeschen erst nach Wahl eines anderen Fallback-Typs). Wird ein noch genutzter Typ geloescht, werden alle betroffenen Einrichtungen transaktional und fehlerfrei auf den festgelegten Fallback-Typ umgestellt (mit Vorab-Hinweis im `<dialog>`).

### 1.4 Stempeluhr-Standard & Interaktive `(i)`-Info-Hinweise

- In den Einrichtungseinstellungen unter "Optionale Live-Stempeluhr & Ist-Zeiterfassung" ist **"Gestempelte Ist-Zeiten (Stempeluhr)"** der Standardwert fuer die Berechnungsgrundlage (greift automatisch, sobald die Live-Stempeluhr aktiviert ist; bei deaktivierter Stempeluhr oder im `file_zip`-Modus bleibt der Dienstplan Berechnungsgrundlage).
- Zugaengliche, CSP-konforme `(i)`-Informations-Icons (Klick, Hover & Tastatur, mobil-tauglich) mit verstaendlicher Erklaerung der Optionen und Auswirkungen bei:
  - Einrichtung anlegen & Einstellungen: `Speichermodus`, `Pausenberechnung`, `Standard-Detailgrad (1-6)` sowie **allen** Optionen unter `Optionale Live-Stempeluhr & Ist-Zeiterfassung`.
  - Benutzerkonten anlegen/bearbeiten & Berechtigungsgruppen: alle rollenspezifischen Felder und einzelnen Berechtigungen.

### 1.5 Rollenabhaengige Konten-/Gruppenformulare & Fiktive Traeger-Login-E-Mails

- **Rolle zuerst waehlen:** Sowohl beim Anlegen/Bearbeiten von Benutzerkonten als auch bei Berechtigungsgruppen wird die Rolle als erster Punkt ausgewaehlt; nur die fuer diese Rolle gueltigen Felder, Gruppen und optionalen Rechte werden eingeblendet (z. B. kein Einrichtungsfeld bei `Traeger`, nur zulaessige Planer-Delegationen bei `Dienstplaner`).
- **Fiktive Traeger-Login-E-Mails:** Optionales `shortCode` (z. B. `jus`) und `loginDomainSuffix` (z. B. `de`) am `Carrier`. Beim Anlegen von Benutzerkonten ohne echte E-Mail-Adresse kann mit 1 Klick eine Login-Adresse im Format `[Personalnummer]@[Kuerzel].[Endung]` (z. B. `1234@jus.de`) erzeugt werden.

## 1b. Phase 10A.2 [Umgesetzt] - Zentrale Einrichtungs-Subnav, Card-/Badge-Overflow-Fix & Erweiterbare Multi-Qualifikationen

- **Zentrale Einrichtungs-Navigation (`FacilitySubnavExtension`):** Eine zentrale Twig-Extension (`facility_subnav_context(facility_id)`) berechnet saemtliche Sichtbarkeits-Flags einheitlich ueber `FacilitySummary` und `AuthorizationCheckerInterface`. Alle Einrichtungsseiten inkl. Unterseiten (Mitarbeiter-Formular, Berichte-Unterseiten, Stempeluhr-Uebersicht, Auto-Planer, Benutzerkonten) nutzen `_facility_subnav.html.twig` nur mit `facility_id` und `active_tab`.
- **Card-Header- & Badge-Overflow-Fix:** `.card-header`, `.badge`, `.coverage-pill` sowie alle Grid-Container (`card-grid`, `settings-grid`, `dashboard-grid`, `coverage-days-grid` etc.) brechen lange Titel und Badges sauber um (`flex-wrap: wrap`, `min-width: 0`, `overflow-wrap: anywhere` / `break-word`), sodass nichts ueber Kartenraender hinauslaeuft.
- **Einrichtungsspezifische Multi-Qualifikationen & eigene Kita-Zusatzfunktionen:**
  - Einrichtungen koennen unter `/facilities/{id}/settings` eigene Qualifikationen (z. B. `Betriebsrat`, inkl. Standard-Fachkraft-Flag) und eigene Kita-Zusatzfunktionen (z. B. `Hygienebeauftragter`) hinzufuegen und sicher wieder aus dem Katalog entfernen (bestehende Zuordnungen bei Mitarbeitenden bleiben erhalten).
  - Im Mitarbeiter-Formular koennen pro Person mehrere Qualifikationen und verschiedene Fachrichtungen gleichzeitig zugewiesen werden (z. B. `Facherzieher (Integration)` + `Facherzieher (Sprache)` + `Betriebsrat`) sowie Standard- und eigene Kita-Zusatzfunktionen inkl. Ablaufdatum (erscheinen auch in der Dashboard-Ablaufwarnung fuer die Leitung).
  - Vollstaendige Unterstuetzung in beiden Speichermodi (`database` inkl. Multi-Plattform-Migration fuer `facility.custom_staff_catalogs_json` sowie `file_zip` inkl. Schema-`1.0`-Abwaertskompatibilitaet).

## 2. Phase 10B [Umgesetzt] - Praxis-Feinschliff, Mehrfach-Bloecke, ZIP-UX, Datenschutz & Direkt-Aktionen

### 2.1 Eigene Mitarbeiter-Bemerkungen in der monatlichen Zeiterfassung

- In der monatlichen Zeiterfassung (`/reports/timesheet/...`) koennen Mitarbeitende bei ihren eigenen Tagen eigene Bemerkungen (z. B. Aktionen, Begruendungen) eintragen und speichern (`employeeTimesheetNote`), ohne offizielle Leitungs-Overrides oder Abwesenheitscodes zu ueberschreiben.

### 2.2 Beliebig viele Arbeitsbloecke / Unterbrechungen pro Tag (`Block 3+`)

- Beispiel aus der Praxis: `07:30-13:30` Arbeit, `30 min` Pause, `14:00-16:00` Arbeit, `16:15-17:30` Dienstberatung (oder noch weitere Unterbrechungen).
- Unterstuetzung fuer beliebig viele zusaetzliche Zeitbloecke pro Tag in:
  - Domain-Rechenkern (`BreakCalculator`, `DailyWorkTimeCalculator`, `ShiftValidator`, `CoverageIntervalSplitter`),
  - Dienstplan-Tagesdetails (`<dialog>`) inkl. abwaertskompatibler DB- und Schema-1.0-ZIP-Speicherung,
  - Live-Stempeluhr (`TimeTracking` uebergibt alle Segmente an `TrackedDaySummary`),
  - Monatlicher Zeiterfassung (alle Bloecke uebersichtlich sichtbar und druckbar).

### 2.3 Klare Trennung DB-Modus vs. Datei-/ZIP-Modus

- **DB-Modus:** Der Menuepunkt "Arbeitsbereich / ZIP" wird in der normalen Einrichtungs-Subnavigation ausgeblendet; Moduswechsel (`DB -> ZIP`) und optionaler Backup-Export bleiben klar in den Einrichtungs-Einstellungen verortet.
- **Datei-/ZIP-Modus:** Auf `/workspace` stehen **"ZIP-Datei hochladen & weiterarbeiten"** (jederzeit verfuegbar, bei ungespeicherten Aenderungen mit `<dialog>`-Bestaetigung) und **"Aktuellen Stand als ZIP herunterladen"** prominent nebeneinander.

### 2.4 Gesamtplan-Freigabe & strikte Anzeigenamen-Maskierung fuer Mitarbeitende

- Einrichtungs-Einstellung `employeesCanViewTeamSchedule` (Standard `true`, durch Leitung steuerbar): legt fest, ob `ROLE_MITARBEITER` im Wochen- und Bereichsplan die Einsatzzeiten der Kolleginnen und Kollegen sehen duerfen (oder ausschliesslich ihre eigene Zeile).
- Wenn freigegeben, sehen Mitarbeitende bei anderen Personen ausschliesslich deren **oeffentlichen Anzeigenamen** (wenn `shortName` gesetzt ist, nur diesen - niemals den vollen Namen, Personalnummer, Qualifikationen, Salden oder persoenliche Details).

### 2.5 Direkt-Tausch ("Tauschen") & Dienstzeit-Verschiebung ("Zeit anpassen") im Wochenplan

- **Direkt-Tausch:** Im Wochenplan eigene Dienstzeit + Dienstzeit einer anderen Person anhaken -> Button **"Tauschen"** -> `<dialog>` mit vorausgefuellten/anpassbaren neuen Zeiten + optionalem Grund -> Partner erhaelt Benachrichtigung (Annehmen / Ablehnen mit optionalem Grund) -> Antragsteller erhaelt Ergebnis-Benachrichtigung inkl. Zeiten und Grund.
- **Eigene Zeit anpassen:** Im Wochenplan eigene Dienstzeit anhaken -> Button **"Zeit anpassen"** -> `<dialog>` fuer neue Wunschzeit + optionalen Grund -> Dienstplaner (fuer den Bereich) und/oder Leitung erhalten Benachrichtigung (Annehmen / Ablehnen mit optionalem Grund) -> Mitarbeiter erhaelt Ergebnis-Benachrichtigung; bei Genehmigung wird der Plan automatisch aktualisiert.

### 2.6 In-App-Benachrichtigungszentrum (Glocke)

- Siehe `docs/todo/08-benachrichtigungen-und-mailversand.md` Abschnitt 1.

## 2b. Phase 10B.2 [Umgesetzt] - Kombi-Tagesnotizen (`|`), geraeumiges Tagesdetails-`<dialog>` & beliebige Ist-Korrektur-Bloecke (`3+`)

- **Mehrfach-Tagesnotizen mit `|`-Trennzeichen (`AbsenceCodeCatalog` & alle Konsumenten):**
  - Kombinierte Tagesnotizen (z. B. `"W1 | Urlaub"`, `"Springer Mitte | Krank"`, `"MPA | DB | Jour-Fixe"`, `"ohnePause | Dienstberatung"`, `"W1 | Urlaub 0,5"`) werden ueber `AbsenceCodeCatalog::splitTokens()` tokenweise mit klarer Fach-Prioritaet ausgewertet (`FullPaid` > `Partial*` > `NonWorkingDayTargetReduction` > `UnpaidNoTargetReduction` > `NoBreakOverride` > `InfoOnly`).
  - Kontenabzuege (`Urlaub`/`AZV`/`RT`), Jahreszaehler (`BU`/`K`/`KK`/`KA`/`KO`), Pausenbefreiung (`isBreakExempt`), Soll-Reduktion (`reducesWeeklyWorkDays`), Zeiterfassungs-Ausschreibung (`expandLabel` / `expandForTimesheet` pro Token mit `" | "` verbunden), Gruppenabdeckungs-Ausschluss (`CoverageIntervalSplitter` fuer `MPA`/`Homeoffice`), externe Arbeitstage (`NonFacilityDayRuleRecord`), Keyword-Farbmarkierung (Server & Client), Auto-Scheduler-Schutz sowie DSGVO-Vollmaskierung sensibler Kombi-Notizen auf `"Abwesend"` funktionieren konsistent.
- **Geraeumiges, klar gegliedertes "Tagesdetails"-`<dialog>`-Modal:**
  - Neues breites Flex-Modal (`min(96vw, 62rem)`, max. `92dvh`) mit fixiertem Header (Name, Wochentag/Datum, Schliessen-Button), scrollbarem Body und fixiertem Footer (`Abbrechen` / `Uebernehmen`).
  - Uebersichtliche 2-Spalten-Desktop-Struktur (`>= 820px`, mobil einspaltig) in 5 Bereichen: (1) Geplante Dienstzeiten inkl. Block 1, Block 2 & Block 3+, (2) Tagesnotiz / Codes inkl. Quick-Append-Helfer (`<select>` + `"Anhaengen"` + Schnellauswahl-Pills mit automatischem `" | "`), (3) Strukturierte Tagesereignisse, (4) Pausen-, Mehrzeit- & Zeiterfassungs-Korrekturen inkl. `timesheetRemarkOverride` und (5) aufklappbare Ist-Korrektur (`<details>`, automatisch aufgeklappt bei vorhandenen Ist-Daten).
- **Beliebig viele (`3+`) Ist-Korrektur-Zeitbloecke (`actualAdditionalBlocks`) End-to-End:**
  - Dynamische `+ Weiterer Ist-Zeitblock` / `Entfernen`-Steuerung im Tagesdetails-Modal, vollstaendige Serialisierung in `/preview`, `/save` und `data-actual-additional-blocks`, chronologische Ueberschneidungspruefung aller Ist-Bloecke ueber `ShiftValidator`, kompakter Matrix-Badge (`"Ist: 07:30-13:30, 14:00-16:00 +1"`), DB- & FileZip-Roundtrip sowie vollstaendige Anzeige in der monatlichen Zeiterfassung.

## 3. Phase 10C [Umgesetzt] - Einrichtungs-Kiosk- / Karten-Login mit PIN & Profilbildern

### 3.1 Spezielle Einrichtungs-Loginseite (Karten-Grid)

- Dedizierte Einrichtungs-Loginseite fuer gemeinsam genutzte Geraete / Tablets (nur im `database`-Modus bei aktiver Stempeluhr).
- **Mehrspaltiges Karten-Grid (CSS Grid, kein seitliches Scrollen):** Gemerkte Mitarbeitende erscheinen als Kacheln nebeneinander (automatischer Umbruch in weitere Reihen). Als **letzte Karte** erscheint immer der **normale Login (E-Mail & Passwort)**.
- **Sortierung:** Standardmaessig alphabetisch nach Anzeigenamen; optional umschaltbar/konfigurierbar auf "Zuletzt eingeloggt zuerst".

### 3.2 Optionaler PIN-Login (Opt-In, Browser-gebunden & Stempeluhr-only)

- Nach erfolgreichem normalen Login (E-Mail + Passwort) auf der Kiosk-Seite wird dem Mitarbeiter optional angeboten, den naechsten Login auf diesem Browser per **PIN (mind. 4 Stellen)** zu aktivieren.
- Die PIN wird ausschliesslich sicher gehasht (`password_hash`) gespeichert; der Browser merkt sich die freigeschalteten Karten ueber ein lokales Geraete-Token fuer eine pro Traeger konfigurierbare Dauer (Standard: `30 Tage`, einstellbar kuerzer, laenger oder `unbegrenzt`).
- **Strikte Rechtebegrenzung:** Ein Login ueber Karte + PIN oeffnet ausschliesslich eine eingeschraenkte Stempeluhr-Session (**nur Ein-/Auschecken fuer Arbeitszeit & Pause** inkl. 7C-Rueckfragen). Kein Zugriff auf Dienstplan, Stammdaten, Berichte, Antraege oder Einstellungen; automatischer Logout nach Stempelung oder kurzer Inaktivitaet sowie Brute-Force-Sperre nach Fehlversuchen.

### 3.3 Optionale 1:1-Profilbilder

- Mitarbeitende (bzw. Leitung fuer Mitarbeitende) koennen optional ein quadratisches Profilbild (`1:1`) hochladen und wieder loeschen (strikte Format-/Groessenpruefung ohne SVG/XSS-Risiko, quadratischer Zuschnitt, Fallback auf Initialen-Kachel).

### 3.4 Kiosk-Logout-Garantie, Login-Link & Login-CSRF-Wiederherstellung [Umgesetzt]

- **Kiosk-Origin-Logout-Garantie:** Jede Abmeldung aus einer ueber `/kiosk/{facilityId}` gestarteten Sitzung - sowohl nach **Kiosk-PIN-Login** als auch nach **E-Mail/Passwort-Login** (mit oder ohne PIN-Aktivierung, mit oder ohne MFA, ueber `/kiosk/{facilityId}/logout` oder `/logout`, inklusive abgelaufenem CSRF-Token oder abgelaufenem Timeout) - leitet verbindlich zurueck auf `/kiosk/{facilityId}` statt `/login`; normale `/login`-Sitzungen bereinigen jede alte Kiosk-Herkunft und kehren beim Abmelden nach `/login` zurueck.
- **Direkter Wechsel zur normalen Anmeldung:** Auf `/kiosk` und `/kiosk/{facilityId}` steht jederzeit ein gut sichtbarer Link/Button **"Zur normalen Anmeldung"** (`/login`) zur Verfuegung.
- **Graceful CSRF-Wiederherstellung & 20-Minuten-Idle-Auto-Refresh:** Sowohl `/kiosk/{facilityId}` als auch die normale `/login`-Seite behandeln abgelaufene CSRF-Tokens benutzerfreundlich mit deutschem Hinweis (ohne Brute-Force-Sperre) und aktualisieren sich im Leerlauf nach 20 Minuten CSP-konform automatisch, sofern kein Dialog geoeffnet ist und keine Eingaben in den Login-Feldern stehen.
