# 02 - Administration: Traeger, Einrichtungen, Konten, E-Mail & Systemwartung

Dieses Kapitel richtet sich an **Superadmins**, **System-Admins**, **Traeger** und (im jeweiligen Zustaendigkeitsbereich) **Regionalleitungen** (fuer Benutzerkonten auf Einrichtungsebene zusaetzlich an **Einrichtungsleitungen**). Einen kompakten Ueberblick ueber das 7-stufige Rollen- und Delegationsmodell findest du ausserdem in [Rollen, Berechtigungsgruppen & Delegationen](../rollen-und-berechtigungsgruppen.md).

---

## 1. Traeger verwalten (`/carriers`)

Traeger buendeln mehrere Kitas, Horte oder Schulen unter einem gemeinsamen Dach. Superadmins und System-Admins verwalten Traeger unter `/carriers`:

- **Neuen Traeger anlegen:** Vergib den Traegernamen sowie optional:
  - **Traegerkuerzel** (z. B. `jus`, eindeutig im System) und **Domain-Endung** (Standard: `de`). Beides dient zur automatischen Erzeugung fiktiver Login-Adressen nach dem Schema `[Personalnummer]@[Kuerzel].[Endung]` (z. B. `1234@jus.de`).
  - **Kiosk-PIN-Merkdauer:** Legt fest, wie lange sich ein gemeinsames Einrichtungs-Tablet eine Mitarbeiter-Karte merkt (waehlbar zwischen **1 und 3650 Tagen** oder **unbegrenzt**; Standard: **30 Tage**).
  - **Jahresabschluss-Stichtag (Standard fuer Einrichtungen):** Definiert zentral den jaehrlichen Abrechnungs- und Abschluss-Stichtag fuer alle zugeordneten Einrichtungen - zum Beispiel **`31.12.` (Kalenderjahr: `01.01. - 31.12.`)** oder **`31.07.` (Kita-Jahr: `01.08. - 31.07.`)** sowie beliebige andere gueltige Kalendertage (z. B. `31.03.` oder `31.08.`). Schnellauswahl-Buttons (`31.12.`, `31.07.`) erleichtern die Eingabe.
  - **Maximale Karenztage pro Jahr (`KO`, Standard fuer Einrichtungen):** Legt zentral fest, wie viele Karenztage ohne aerztliches Attest (`KO`) Mitarbeitende pro Kalenderjahr selbst melden duerfen (waehlbar zwischen **`0` und `30` Tagen**, Standard: **`3` Tage**). Bei **`0`** sind selbst gemeldete Karenztage ohne Attest deaktiviert, sodass Krankmeldungen ausschliesslich als **`Krank (Attest)` (`KA`)** oder **`Krank (Kind)` (`KK`)** moeglich sind.
  - **Optionale Abwesenheitskonten (`AZV`, `RT`, `BU` - Standard fuer Einrichtungen):** Legt zentral fuer alle zugeordneten Einrichtungen fest, ob die drei optionalen Konten bzw. Antragsarten **AZV (Arbeitszeitverkuerzung)**, **RT (Regenerationstage)** und **BU (Bildungsurlaub)** standardmaessig aktiviert sind (Standard: alle drei aktiv fuer volle Abwaertskompatibilitaet). Alle fest verankerten Kernarten (**Urlaub (`U`)**, **Mehrzeitabbau** ganztags & stundenweise, **Krank (Attest / `KA`)**, **Krank (Kind / `KK`)**, **Krank (Karenz / `KO`)**) bleiben immer dauerhaft aktiv. Einzelne Einrichtungen koennen `AZV`, `RT` und `BU` unter `/facilities/{id}/settings` unabhaengig vom Traeger-Standard ueberschreiben; bestehende Altbestaende und historische Eintraege bleiben in jedem Fall vollstaendig geschuetzt.
  - **Versandumfang bei Dienstplan "Fertigstellen & Senden" (Standard & Einrichtungs-Freigabe):** Legt zentral fest, welchen Ausschnitt des Wochenplans aktive Mitarbeitende mit persoenlichem E-Mail-Opt-In per 1-zu-1-Einzel-E-Mail erhalten:
    - **`Nur eigener Dienstplan (Datenschutz-Standard)`** (Voreinstellung): Ausschliesslich die eigenen Schichten, Tagesereignisse und Hinweise der jeweiligen Person.
    - **`Eigener Bereich / Etage (Kolleginnen nur mit Kurznamen)`:** Eigene Schichten plus eine kompakte, DSGVO-anonymisierte Wochenuebersicht des eigenen Stammbereichs.
    - **`Gesamte Einrichtung (alle Bereiche, Kolleginnen nur mit Kurznamen)`:** Eigene Schichten plus nach Bereichen gruppierte, DSGVO-anonymisierte Wochenuebersicht der gesamten Einrichtung.
    - Ueber die Checkbox **"Einrichtungsleitung darf den Versandumfang pro Einrichtung optional abweichend festlegen"** (Standard: aktiviert) entscheidet der Traeger, ob einzelne Einrichtungsleitungen den Versandumfang pro Haus ueberschreiben duerfen oder ob die Traeger-Vorgabe verbindlich fuer alle zugeordneten Einrichtungen gesperrt wird.
  - **System-E-Mail als Fallback erlauben (Standard: AUS):** Steuert pro Traeger (Badge `System-Mail-Fallback: Erlaubt` / `Aus`), ob dieser Traeger und seine zugeordneten Einrichtungen ohne eigenen aktiven E-Mail-Ausgang den globalen System-E-Mail-Ausgang mitbenutzen duerfen. Die Freigabe ist nur durch **Admin** oder **Superadmin** setzbar und wirkt ausschliesslich, wenn zusaetzlich der globale Master-Schalter durch den Superadmin aktiviert ist.
- **Traeger umbenennen & anpassen:** Kuerzel, Domain-Endung, Kiosk-Merkdauer, Jahresabschluss-Stichtag, maximale Karenztage pro Jahr (`KO`), System-Mail-Fallback-Freigabe, 3-Ebenen-Bezeichnungen (`term_org_*`, `term_region_*`, `term_unit_*`) sowie Versandumfang und Einrichtungs-Abweichungsrecht fuer "Freigeben & Benachrichtigen" koennen jederzeit ueber den Button **"Bearbeiten"** in einem aufgeraeumten Bearbeiten-Dialog (`<dialog>`) pro Traeger aktualisiert werden. Alle Formulare auf `/carriers` (Neuanlage, Bearbeiten-Dialog und Einrichtungs-Zuordnung) nutzen das einheitliche Einstellungs-Layout (`.settings-list` / `.setting-row`) mit direkten Wirkungsbeschreibungen (`Auswirkung: ...`) und konkreten Kita-/Traeger-`(i)`-Praxisbeispielen (z. B. Karenztage, Versandumfang, optionale Abwesenheitskonten, 3-Ebenen-Bezeichnungen, Traegerkuerzel, Domain-Endung, Kiosk-PIN-Speicherdauer). Optionale Felder zur Terminologie liegen im einklappbaren Bereich **`Bezeichnungen (3-Ebenen-Terminologie, optional)`** (im Bearbeiten-Dialog automatisch aufgeklappt, sobald individuelle Bezeichnungen gesetzt sind); optionale Felder zu Kuerzel, Domain-Endung und Kiosk-PIN-Speicherdauer liegen im einklappbaren Expertenbereich **`Erweiterte Login-Domain & Kiosk-PIN-Richtlinie (optional)`** (`details.settings-advanced`; im Bearbeiten-Dialog automatisch aufgeklappt, sobald Kuerzel, Domain-Endung oder eine von `30 Tagen` abweichende PIN-Speicherdauer hinterlegt ist).
- **Flexible 3-Ebenen-Bezeichnungen pro Organisation (Neuanlage, Bearbeitung & Self-Service unter `/carriers/{id}/terminology`):**
  - **Drei frei anpassbare Ebenen (jeweils Singular & Plural, max. 60 Zeichen):** Ebene 1 (**Organisation**, Standard: `Traeger` / `Traeger`), Ebene 2 (**Region / Zwischenebene**, Standard: `Regionalbuero` / `Regionalbueros`) und Ebene 3 (**Standort / Einheit**, Standard: `Einrichtung` / `Einrichtungen`).
  - **1-Klick-Branchenvorlagen, Katalog-Vorschlaege & freie Eingabe:** Sowohl bei der Neuanlage und im Bearbeiten-Dialog auf `/carriers` (Superadmin/Admin) als auch im Mandanten-Self-Service unter `/carriers/{id}/terminology` (Button **"Bezeichnungen"** in der Traeger-Tabelle bzw. Seitenleiste; zugaenglich fuer Superadmin, Admin sowie `ROLE_CARRIER` strikt begrenzt auf den eigenen Traeger) stehen alle global gepflegten Branchen-Vorlagen als 1-Klick-Schaltflaechen (**`Vorlage: ...`**), eine Live-Vorschau (`Ebenen 1 / 2 / 3`), ein Button **`Standard zuruecksetzen`** sowie browsernative `<datalist>`-Vorschlaege aus dem Begriffs-Katalog bereit. Eigene freie Begriffe koennen jederzeit direkt eingetippt werden; leere Felder fallen automatisch auf den System-Standard (`Traeger / Regionalbuero / Einrichtung`) zurueck.
  - **Validierung & Sicherheit:** Die serverseitige Normalisierung (`OrganizationTerminology`) entfernt fuehrende/nachfolgende Leerzeichen und lehnt Steuerzeichen, spitze Klammern (`<`, `>`) sowie Eingaben ueber 60 Zeichen mit klarer Fehlermeldung ab. Alle Aenderungen werden im Sicherheits-Audit-Log als `carrier.terminology_updated` protokolliert.
  - **Rueckwirkende Umbenennung ohne Bruch von URLs oder Daten:** Interne Datenbanktabellen, IDs, Routen (`/carriers/...`, `/facilities/...`), Rollen-Konstanten (`ROLE_CARRIER`, etc.) und Berechtigungen bleiben vollstaendig unveraendert. Wird eine Organisation nachtraeglich umbenannt (z. B. von `Unternehmen / Bezirk / Heizwerk` auf `Firma / Region / Filiale`), greifen die neuen Begriffe sofort und durchgaengig in Seitenleiste, Topbar-Einrichtungs-Switcher, Einrichtungs-Uebersicht, Einstellungen, Wochenplan-Hinweisen (`<Einheit>-Info`), Mail-/Code-/Export-Passwort-Seiten, Konten-Uebersicht sowie in allen Dompdf-Ausdrucken (Monats-Zeiterfassung, Jahreszusammenfassung, Bereichsplan, Wochenplan Normal & Aushang) - saemtliche Links, Benutzerkonten, Dienstplaene und historischen Berichte bleiben ohne Migration oder Datenverlust voll funktionsfaehig. Eigenstaendige Einrichtungen ohne zugeordneten Traeger behalten automatisch den System-Standard (`Traeger / Regionalbuero / Einrichtung`).
- **Einrichtungen zuordnen:** Bestehende Einrichtungen lassen sich ueber die Zuordnung (ebenfalls mit klaren `Auswirkung:`-Hinweisen) einem Traeger anschliessen oder wieder eigenstaendig schalten.
  - **Export-ZIP-Passwort (Traeger-Standard unter `/carriers/{id}/export-password`):** Ueber den Button **"Export-Passwort"** am Traeger koennen Traeger, System-Admins und Superadmins ein zentrales Standard-Passwort (mindestens 12 Zeichen) fuer AES-256-passwortgeschuetzte ZIP-Datenexporte hinterlegen oder wieder entfernen. Das Passwort wird verschluesselt (`v2:` AES-256-GCM) in der Datenbank gespeichert, niemals im Klartext zurueckgespielt und bei jeder Aenderung revisionssicher im Sicherheits-Audit-Log protokolliert (ohne Passwort). Die Seite nutzt ebenfalls das harmonisierte Einstellungs-Layout mit `Auswirkung:`-Zeilen und zwei **`(i)`-Info-Popovers** (**`Status & Vererbung`** zur 3-Stufen-Regel inkl. DSGVO-Art.-15/20-Sonderregel sowie **`AES-256 ZIP-Schutz`**; bewusst ohne `.settings-advanced`-Bereich, da nur Passwort und Bestaetigung benoetigt werden).
  - **Traeger-Vorlagen fuer "Notiz / Code" & Farben (`/carriers/{carrierId}/schedule-codes`):** Ueber den Button **"Notiz- / Code-Vorlagen"** direkt an jedem Traeger koennen Traeger, System-Admins und Superadmins verbindliche Kuerzel-, Rechen- und Farbvorlagen fuer alle zugeordneten Einrichtungen definieren (einheitliches Formular-Partial mit `Auswirkung:`-Beschreibungen, konkreten Kita-/Traeger-`(i)`-Beispielen und eindeutigen Info-Tip-IDs pro Bearbeiten-Dialog sowie einklappbarem Expertenbereich **`Erweiterte Optionen (Aliase, Sortierreihenfolge & eigene Badge-Farben)`**, der beim Bearbeiten automatisch oeffnet, sobald Aliase, `Sortierreihenfolge > 0` oder eigene Farben gesetzt sind):
  - **System-Standards (Referenz):** Zeigt alle eingebauten Excel- und Kita-Standardcodes (`U`, `U0,5`, `U0,25`, `U0,75`, `AZV`, `AZV 0,5`, `RT`, `RT 0,5`, `BU`, `K`, `KK`, `KA`, `KO`, `Fortbildung`, `Homeoffice`, `Feiertag`, `Frei`, `Schule`, `ohnePause`, `DB`, `MPA`, `Elterngespraech`, `Jour-Fixe`, `Etagenbesprechung`) samt voller Bedeutung, Rechenwirkung und Sensibilitaetsstatus.
  - **Verbindliche Traeger-Vorgaben (nicht durch Einrichtungen loeschbar):** Traeger koennen eigene Vorlagen anlegen, bearbeiten, aktivieren/deaktivieren oder loeschen (z. B. `FOBI` = `"Fortbildung extern"`, `KONZ` = `"Konzeptionstag"`, `DB` mit eigenem Farbschema). Alle aktiven Traeger-Vorgaben werden automatisch an jede zugeordnete Einrichtung vererbt und sind auf Einrichtungsebene verbindlich gegen Loeschen, Deaktivieren und Ueberschreiben gesperrt.
  - **Konfigurierbare Felder pro Vorlage:**
    - **Kuerzel** (`1-32` Zeichen, ohne `|`), **Voller Name / Bedeutung** (`1-100` Zeichen fuer Legende & Tooltips) und optionale **Aliase** (kommagetrennt, z. B. `Fobi, Fortb`).
    - **Rechenwirkung:**
      1. `Keine Rechenwirkung (nur Hinweis / Badge)` (z. B. `DB`, `MPA`, `Team-Nachmittag`)
      2. `Bezahlter Tag, Mehrzeit +/- 0` (volles Tages-Soll als Ist gutgeschrieben; zusaetzlich erfasste Arbeitszeiten addieren sich sauber obenauf)
      3. `Anteilige Abwesenheit` (rechnet den konfigurierten Anteil `0,25` / `0,50` / `0,75` / `1,00` als bezahlte Abwesenheit an; z. B. `0,5` ohne Arbeitszeit = `-0,5` Tag, mit halbem Arbeitstag = `+/- 0`)
      4. `Soll-Reduktion / Freier Tag` (reduziert das Wochen-Soll analog zu `Frei` / `Schule`)
      5. `Ohne automatischen Pausenabzug` (analog zu `ohnePause` / `oP`)
    - **Zaehler / Konto & Anteil / Faktor:** Optional verknuepfbar mit `Urlaub`, `AZV`, `RT` (rollierender Abzug `-Anteil`) oder den Jahreszaehlern `K` (Krank), `KK` (Kind krank), `KA` (Krank mit Attest), `KO` (Karenztag / ohne Attest) bzw. `BU` (Bildungsurlaub, `+Anteil`) mit waehlbarem Faktor (`1,00`, `0,75`, `0,50`, `0,25`, `0,00`).
    - **Sensibel / DSGVO-geschuetzt:** Aktiviert die automatische Neutralisierung als `"Abwesend"` fuer Kolleginnen im freigegebenen Gesamtplan, in der dynamischen Wochenplan-Legende sowie in 1-zu-1-Dienstplan-E-Mails (Phase 13C).
    - **Auf der Antragsseite als Button anbieten (`requestable_on_absence_hub`):** Blendet fuer diese aktive Traeger- oder Einrichtungs-Vorlage automatisch einen eigenen Button direkt in der Aktionsleiste des 12-Monate-Kapazitaetskalenders (`/facilities/{id}/requests`) sowie im Auswahlfeld von `#calendar-action-dialog` ein. Mitarbeitende koennen den Code dort reguliert beantragen; nach Genehmigung durch die Leitung wird der Code automatisch in den Wochenplan eingetragen (bei `HintOnly`/`NoBreakOverride` bleiben bestehende Schichtbloecke erhalten; bei genehmigter Ruecknahme wird der Code wieder sauber entfernt).
    - **Als optionalen Jahreszaehler in der Jahreszusammenfassung anzeigen (`show_in_annual_summary`):** Fuegt fuer diese Vorlage (ohne eigenes Vorjahres-Uebertragskonto) eine eigene Jahreszaehler-Spalte in der HTML- und DIN-A4-PDF-Jahreszusammenfassung hinzu (z. B. `SU` = `"Sonderurlaub"` oder `FOBI` = `"Fortbildung"`).
    - **Individuelle Schrift- & Badge-Hintergrundfarbe (CSP-sicher):** Frei waehlbare Hex-Farben (`<input type="color">` mit Aktivieren/Zuruecksetzen-Schalter) inklusive direkter **Live-Badge-Vorschau** im Formular.

### Einrichtungs-Einstellungen (4 fokussierte Sub-Tabs), Vererbung & fortlaufende Mehrjahresplanung (`/facilities/{id}/settings`)

Die Einrichtungs-Einstellungen unter `/facilities/{id}/settings` sind fuer klare Lesbarkeit (auch auf grossen UHD-/4K-Monitoren) in **vier fokussierte In-Page-Sub-Tabs** gegliedert: **`Allgemein & Planjahr`**, **`Zeiterfassung & Kiosk`**, **`Bereiche`** und **`Kataloge & Export`**. Direkt ueber den Reitern bietet eine kompakte Schnellzugriffsleiste direkte Verknuepfungen zu **`Notiz- & Code-Vorlagen`**, **`E-Mail-Ausgang`** sowie (bei erteilter Export-Berechtigung) **`Datenexport`**. Jede Einstellungszeile enthaelt eine direkte Wirkungsbeschreibung (`Auswirkung: ...`), erlaeutert Fachbegriffe ueber laienverstaendliche **`(i)`-Info-Popovers mit Kita-/Praxis-Beispielen** (z. B. Einrichtungstyp, Referenz-Startjahr, Pausenberechnung bei 6:10 Std., empfohlener Detailgrad, AZV/RT/BU, Pausen-Toleranz, Bereiche und Export-Passwort) und kennzeichnet geerbte bzw. gesperrte Vorgaben unmissverstaendlich ueber die Badges **`Vom Traeger vorgegeben`** (mit Schloss-Symbol) bzw. **`Einrichtungs-Ueberschreibung`**. Fuer mehr Uebersicht im Alltag liegen nachgelagerte Expertenwerte im Reiter `Zeiterfassung & Kiosk` in zwei **einklappbaren Bereichen** (`details.settings-advanced`):

- **"Erweiterte Schwellenwerte & Leitungs-Alarme (Standardwerte meist ausreichend)"** (`Alarm-Zeitfenster`, `Schwelle fuer Pausen-Hinweise`, `Schwelle fuer spontane Mehrzeit`).
- **"Erweiterte Kiosk-Sitzungseinstellungen (Automatische Abmeldung)"** (`Automatische Abmeldung am Kiosk (Sekunden, optional)` - klappt automatisch auf, sobald ein eigener Einrichtungs-Override gespeichert ist).

- **Vererbung mit optionaler Ueberschreibung (Jahresabschluss-Stichtag, Karenztage pro Jahr & optionale Abwesenheitskonten `AZV`, `RT`, `BU`):**
  - Jede Einrichtung uebernimmt standardmaessig den **Jahresabschluss-Stichtag** ihres zugeordneten Traegers (bei eigenstaendigen Einrichtungen gilt standardmaessig `31.12.`). In den Einrichtungs-Einstellungen unter `/facilities/{id}/settings` kann bei Bedarf die Option **"Eigenen Stichtag fuer diese Einrichtung festlegen"** aktiviert werden, sodass einzelne Kitas (z. B. mit `31.12.`) vom Traeger-Standard (z. B. `31.07.`) abweichen koennen, waehrend alle uebrigen Einrichtungen des Traegers weiterhin den zentralen Traeger-Stichtag erben.
  - Nach demselben Prinzip uebernimmt jede Einrichtung standardmaessig die **maximalen Karenztage pro Jahr (`KO`, ohne Attest)** ihres Traegers (Standard: `3` Tage bei eigenstaendigen Einrichtungen) und zeigt den aktuellen Traeger-Standard direkt an. Ueber **"Eigenes Karenztag-Limit fuer diese Einrichtung festlegen"** (`0..30` Tage; Badge **`Einrichtungs-Ueberschreibung`**) kann eine Einrichtung das Limit bei Bedarf individuell anpassen oder fuer dieses Haus auf `0` begrenzen.
  - Ebenso vererbt der Traeger die Aktivierung der drei optionalen Abwesenheitskonten **AZV**, **RT (Regenerationstage)** und **BU (Bildungsurlaub)**. In `/facilities/{id}/settings` (Karte **"Optionale Abwesenheitskonten & Antragsarten (AZV, RT, BU)"**) kann fuer jedes der drei Konten einzeln zwischen **`Vom Traeger uebernehmen (aktuell: Aktiv/Deaktiviert)`**, **`Aktiv`** und **`Deaktiviert`** gewaehlt werden (inkl. klarem Status-Badge **`Vom Traeger vorgegeben`** vs. **`Einrichtungs-Ueberschreibung`**). Wird ein Konto deaktiviert, verschwinden neue Antrags-Buttons, leere Stammdaten-Eingabefelder (`0,0`), ungenutzte Jahresuebersichts-/Jahreswechsel-Spalten sowie Wochenplan-Schnellauswahl-Vorschlaege - **bei 100 % Bestandsschutz**: Bestehende historische Eintraege, laufende Antraege/Ruecknahmen und Altbestaende ungleich `0` bleiben jederzeit sichtbar, bearbeitbar und vollstaendig berechenbar.
- **Notiz- / Code-Vorlagen & Farben auf Einrichtungsebene (`/facilities/{facilityId}/settings/schedule-codes`):** Ueber die Karte **"Notiz- / Code-Vorlagen & Farben"** in `/facilities/{id}/settings` verwalten Einrichtungsleitungen (sowie Traeger, Admin und Superadmin; Mitarbeitende und Dienstplaner erhalten `403 Forbidden`) die 3-stufige Code-Hierarchie der Einrichtung. Das Anlage- und Bearbeitungsformular nutzt exakt dasselbe harmonisierte Partial wie auf Traegerebene (`Auswirkung:`-Zeilen, `(i)`-Kita-Beispiele z. B. zu `ELTERNG`/`KONZ`, `FOBI`/`TEAM`, Rechenwirkung, Konto-Verknuepfung, Sensibilitaet, Antrags-Button und Jahreszaehler sowie einklappbarer Expertenbereich **`Erweiterte Optionen (Aliase, Sortierreihenfolge & eigene Badge-Farben)`**):
  1. **System-Standards:** Schreibgeschuetzte Uebersicht der eingebauten Standardcodes (Badge `"System-Standard"`).
  2. **Traeger-Vorgaben:** Schreibgeschuetzt vererbte Vorlagen des zugeordneten Traegers (Badge `"Vom Traeger vorgegeben - nicht loeschbar"`). Weder Loeschen noch Aendern noch Anlegen eines kollidierenden Einrichtungs-Kuerzels ist erlaubt (serverseitige Ablehnung mit `403 Forbidden` bzw. eindeutiger Meldung `"Dieses Kuerzel ist bereits durch den Traeger vorgegeben."`).
  3. **Eigene Einrichtungs-Vorlagen:** Vollstaendiges Anlegen, Bearbeiten, Aktivieren/Deaktivieren und Loeschen eigener Haus-Codes (z. B. `TEAM` = `"Team-Nachmittag"` oder `PROJEKT` = `"Projekttag"`). Eigene Einrichtungs-Vorlagen und vererbte Traeger-Vorlagen werden beim verschluesselten Gesamtpaket-Export vollstaendig in `facility.json` mitdokumentiert.
- **Versandumfang bei "Fertigstellen & Senden" unter `/facilities/{id}/settings`:** Im Abschnitt **Datenschutz & Dienstplan-Sichtbarkeit** wird der aktuell wirksame Versandumfang angezeigt:
  - **Abweichung durch Traeger erlaubt (oder eigenstaendige Einrichtung):** Die Einrichtungsleitung kann im Auswahlfeld **"Versandumfang bei 'Fertigstellen & Senden'"** zwischen `"Vom Traeger uebernehmen (aktuell: ...)"` (bzw. Datenschutz-Standard) sowie den drei Stufen `"Nur eigener Dienstplan"`, `"Eigener Bereich / Etage"` und `"Gesamte Einrichtung"` waehlen.
  - **Abweichung durch Traeger deaktiviert:** Das Auswahlfeld wird durch einen eindeutigen Schreibschutz-Hinweis ersetzt (`"Festgelegt durch Traeger: <Stufe> (Abweichung durch Traeger deaktiviert)"`); manipulierte POST-Anfragen werden serverseitig abgelehnt und fruehere Einrichtungs-Abweichungen beim Versand strikt ignoriert.
- **Kein Einzeljahr-Lock mehr:** Das Feld **"Standard-Startjahr (optional)"** dient nur noch als Referenz- bzw. Fallback-Jahr fuer neue Arbeitsbereiche. Dienstplanung, Bereichsplaene, Zeiterfassung, Jahreszusammenfassungen und Jahreswechsel arbeiten jederzeit fortlaufend ueber beliebige Jahre hinweg (`2025`, `2026`, `2027`, ...), ohne dass das Startjahr in den Einstellungen umgestellt werden muss.
- **Automatische Berechnungsgrundlage, Startdatum `"Stempeluhr aktiv ab"` & optionaler Kiosk-Idle-Timeout (Reiter `Zeiterfassung & Kiosk`):** Das fruehere separate Auswahlfeld _"Berechnungsgrundlage fuer Ist-Stunden & Ueberstunden"_ entfiel ersatzlos zugunsten einer eindeutigen automatischen Regel (sichtbar als schreibgeschuetztes Status-Badge) in Verbindung mit dem optionalen Schutz-Startdatum **`Stempeluhr aktiv ab`** (`time_tracking_enabled_from`):
  - **Kiosk-Idle-Timeout (Sekunden, optional):** Im Feld `kiosk_idle_timeout_seconds_override` kann eine Einrichtung (oder der Traeger/Admin) optional eine eigene automatische Abmeldezeit fuer Kiosk-PIN-Sitzungen an der Stempeluhr dieser Einrichtung festlegen. Bleibt das Feld leer, greift automatisch der globale Kiosk-Systemstandard (Standard: `60` Sekunden, gekennzeichnet durch das Badge **`Systemstandard (60 s)`**). Ein eingetragener Wert muss innerhalb der vom Superadmin festgelegten Systemgrenzen (`30` bis `1800` Sekunden im Standard, ggf. bis maximal `14400` Sekunden konfigurierbar) liegen; wird die globale Obergrenze spaeter abgesenkt, wird ein hoeherer gespeicherter Wert zur Laufzeit automatisch auf die gueltige Grenze reduziert.
  - **Live-Stempeluhr aktiv (`Stempeluhr aktiv`):** Ab dem hinterlegten Startdatum **`Stempeluhr aktiv ab`** (oder fuer alle Tage, wenn das Datum bewusst leer gelassen wird) sind echte gestempelte Arbeits- und Pausenzeiten verbindlich fuer Monats-Zeiterfassung, Jahreszusammenfassung, persoenlichen Kalender und Jahreswechsel. Vergangene unbestempelte regulaere Arbeitstage ab diesem Datum erscheinen ehrlich als **`Nicht gestempelt`** (`00:00` Ist, `-Tagessoll`) statt stillschweigend geplante Dienstzeiten gutzuschreiben.
  - **Historischer Saldenschutz (`Stempeluhr aktiv ab`):** Tage streng **vor** dem eingestellten Startdatum werden weiterhin unveraendert nach dem geplanten Dienstplan berechnet, sodass historische Monate und bestehende Ueberstunden-Salden beim erstmaligen Aktivieren der Stempeluhr niemals rueckwirkend zerstoert werden. Wird die Live-Stempeluhr erstmals von `aus` auf `an` geschaltet und kein Datum eingegeben, belegt das System **`Stempeluhr aktiv ab`** automatisch mit dem heutigen Datum (`Europe/Berlin`) vor; Einrichtungsleitung, Traeger und Administration koennen das Datum jederzeit anpassen oder leeren.
  - **Live-Stempeluhr deaktiviert (`Stempeluhr inaktiv`):** Es gelten automatisch die geplanten Dienstzeiten inklusive manueller `Ist-Korrekturen` (Ebene 2).

---

## 2. Einrichtungen anlegen (`/facilities`, `/facilities/new`)

Unter `/facilities` sehen Superadmin und System-Admin alle Einrichtungen des Systems; Traeger sehen alle ihrem Traeger zugeordneten Einrichtungen; **`Regionalleitung` (`ROLE_REGIONAL_LEAD`)** sieht ausschliesslich die ihrem Regionalbereich zugewiesenen **1..n Einrichtungen**. Jede Einrichtungskarte fasst die wichtigsten Eckdaten (Typ, Traeger, Planjahr, Bereiche, Stempeluhr-Status) kompakt zusammen und bietet 2-3 klare Kernaktionen (**"Einrichtung oeffnen"**, **"Wochenplan"**, sowie optional **"Kiosk"** bzw. **"Einstellungen"**) - saemtliche weiteren Unterbereiche stehen uebersichtlich in der linken Seitennavigation bereit und lassen sich ueber den **Einrichtungs-Switcher** oben links jederzeit direkt wechseln.

Beim Anlegen einer neuen Einrichtung unter `/facilities/new` legst du fest:

1. **Name der Einrichtung** (z. B. `Kita Sonnenblume`).
2. **Traeger-Zuordnung (gesperrt fuer Traeger & Regionalleitung):**
   - **Superadmin / System-Admin:** Waehlen den Traeger frei aus oder legen eine **eigenstaendige Einrichtung** ohne Traeger an.
   - **Traeger (`ROLE_CARRIER`):** Die eigene Organisation wird schreibgeschuetzt als **`Fest zugeordnet`** angezeigt (kein Auswahlfeld; kein Wechsel zu einem anderen Traeger oder eigenstaendigem Betrieb moeglich). Auch manipulierte POST-Werte fuer `carrier_id` werden serverseitig strikt mit `HTTP 403 Forbidden` abgelehnt.
   - **Regionalleitung (`ROLE_REGIONAL_LEAD`):** Die eigene Organisation ist ebenso im UI und serverseitig fest gesperrt (`Fest zugeordnet`; fremde `carrier_id` -> `HTTP 403 Forbidden`). Zusaetzlich wird die neu angelegte Einrichtung **automatisch** dem eigenen Zustaendigkeitsbereich (`user_regional_facilities`) zugeordnet, sodass sie sofort in `/facilities` und im Einrichtungs-Switcher erscheint (Audit-Log `facility.created` mit `carrier_locked` und `auto_assigned_regional_lead`).
3. **Einrichtungstyp:** Auswahl aus den dynamisch gepflegten Einrichtungstypen (z. B. Kita, Hort, Schule).
4. **Standard-Startjahr (optional):** Referenz- bzw. Fallback-Jahr fuer den ersten Arbeitsbereich (z. B. `2026`); die spaetere Wochenplanung und alle Berichte sind nicht auf dieses Jahr beschraenkt. Alle Einrichtungen arbeiten einheitlich im **Datenbank-Modus** (MariaDB/MySQL); fuer lokale Archive, Traeger-Sicherungen und DSGVO-Auskuenfte steht der AES-256-passwortgeschuetzte Datenexport bereit.

Das Formular unter `/facilities/new` folgt dem einheitlichen Einstellungs-Muster (`.settings-container` / `.settings-list` / `.setting-row`): Jede Zeile zeigt eine `Auswirkung:`-Erklaerung sowie laienverstaendliche **`(i)`-Beispiele** (Traeger-Zuordnung, Einrichtungstyp, Pausenberechnung anhand von `6:10 Std.` Arbeitszeit). Die beiden seltener angepassten Startwerte (**`Standard-Startjahr (optional)`** und **`Standard-Detailgrad (1 bis 6)`** mit Beispiel-Erlaeuterung pro Detailstufe) liegen ruhig im einklappbaren Bereich **`Erweiterte Start-Einstellungen (Startjahr & Standard-Detailgrad)`** (`details.settings-advanced`).

---

## 3. Dynamische Einrichtungstypen (`/admin/facility-types`)

Superadmins und System-Admins verwalten unter `/admin/facility-types` die verfuegbaren Einrichtungstypen (ebenfalls mit `Auswirkung:`-Zeilen und `(i)`-Beispielen zu **`Technischer Code / Slug`**, **`Sortierreihenfolge`** und **`Standard- und Fallback-Typ`**):

- **Anlegen & Bearbeiten:** Jeder Typ besitzt einen Anzeigenamen, einen eindeutigen technischen Code (wird leer automatisch aus dem Namen erzeugt) und eine Sortierreihenfolge. Im Anlageformular sind die beiden technischen Felder ruhig im einklappbaren Bereich **`Erweiterte Einstellungen (Technischer Code & Sortierreihenfolge)`** (`details.settings-advanced`) gebuendelt.
- **Fallback-/Standard-Typ:** Genau ein Typ ist als Standard markiert. Er wird beim Neuanlegen einer Einrichtung vorausgewaehlt und dient als sicherer Auffangtyp.
- **Sicheres Loeschen:** Wird ein Einrichtungstyp geloescht, der noch Einrichtungen zugeordnet ist, verhindert das System Datenverlust und weist betroffene Einrichtungen kontrolliert dem Fallback-Typ zu (der aktive Standard-Typ selbst kann nicht geloescht werden).

### Globaler Begriffs-Katalog & Branchen-Vorlagen (`/admin/terminology`, nur Superadmin)

Ausschliesslich **Superadmins** (`ROLE_SUPER_ADMIN`, Menuepunkt **`Begriffs-Katalog`** unter `Systemkonfiguration`; alle anderen Rollen inklusive `Admin` erhalten `HTTP 403 Forbidden` und sehen keinen Navigationslink) pflegen unter `/admin/terminology` die zentralen 3-Ebenen-Vorlagen und Vorschlags-Begriffe fuer branchenuebergreifende Mandanten:

- **Vorinstallierte 3-Ebenen-Branchenvorlagen (Seeds):**
  1. **`Kita / Soziales` (`kita_soziales`, System-Standard, geschuetzt):** `Traeger / Traeger`, `Regionalbuero / Regionalbueros`, `Einrichtung / Einrichtungen`.
  2. **`Unternehmen` (`unternehmen`):** `Unternehmen / Unternehmen`, `Region / Regionen`, `Standort / Standorte`.
  3. **`Handel / Handwerk` (`handel_handwerk`):** `Firma / Firmen`, `Bezirk / Bezirke`, `Filiale / Filialen`.
- **Vorinstallierte Vorschlags-Begriffe je Ebene (19 Eintraege):**
  - **Ebene 1 (Organisation):** `Traeger / Traeger` (geschuetzt), `Unternehmen / Unternehmen`, `Firma / Firmen`, `Organisation / Organisationen`, `Verbund / Verbuende`.
  - **Ebene 2 (Region):** `Regionalbuero / Regionalbueros` (geschuetzt), `Region / Regionen`, `Bezirk / Bezirke`, `Niederlassung / Niederlassungen`, `Bereich / Bereiche`.
  - **Ebene 3 (Standort / Einheit):** `Einrichtung / Einrichtungen` (geschuetzt), `Kita / Kitas`, `Hort / Horte`, `Schule / Schulen`, `Standort / Standorte`, `Filiale / Filialen`, `Buero / Bueros`, `Baustelle / Baustellen`, `Heizwerk / Heizwerke`.
- **Eigene Vorlagen & Einzel-Begriffe verwalten:** Superadmins koennen jederzeit neue 3-Ebenen-Vorlagen (Anzeigename, Singular/Plural fuer Ebene 1-3 sowie im Bereich `Erweiterte Vorlagen-Optionen` optional technischer Code und Sortierreihenfolge) und neue Einzel-Begriffe (Ebene `1`, `2` oder `3`, Singular, Plural, Sortierung) anlegen, per Bearbeiten-Dialog bzw. Inline-Formular anpassen oder ueber einen `<dialog>`-Bestaetigungsdialog loeschen.
- **Schutzregeln & Entkopplung:** Die System-Standardvorlage (`is_system_default`) sowie die drei Standard-Begriffe (`is_protected`: `Traeger`, `Regionalbuero`, `Einrichtung`) sind serverseitig gegen Loeschen geschuetzt (`DomainException`). Wird eine benutzerdefinierte Vorlage oder ein Katalog-Begriff geaendert oder geloescht, bleiben bereits gespeicherte Bezeichnungen bestehender Mandanten vollstaendig erhalten, da jeder Mandant seine wirksamen Begriffe direkt an der eigenen Organisation (`carriers.term_*`) speichert.
- **Audit-Logging:** Jede Katalog-Aenderung wird im Sicherheits-Audit-Log festgehalten (`terminology.preset_created`, `terminology.preset_updated`, `terminology.preset_deleted`, `terminology.term_created`, `terminology.term_updated`, `terminology.term_deleted`).

---

## 4. Datenbank-Betrieb, Export-Governance (`facility.export_data`) & Export-ZIP-Passwoerter

Alle Einrichtungen arbeiten einheitlich im **Datenbank-Modus** (MariaDB/MySQL im Produktivbetrieb). Der fruehere Live-Datei-/Sitzungsmodus (`file_zip`) wurde vollstaendig entfernt, damit Live-Stempeluhr, Kiosk, Antraege, Diensttausch, In-App-Benachrichtigungen, Mehrbenutzer-Parallelbetrieb und Revisionssicherheit ohne Sonderfaelle und ohne Risiko ungesicherter Browser-Sitzungen fuer jede Einrichtung bereitstehen.

### Governance fuer verschluesselte Datenexporte (`facility.export_data`)

- **Standard-Freischaltung (Least Privilege):** Die Berechtigung `facility.export_data` (**Verschluesselten Datenexport erstellen**) ist standardmaessig **ausschliesslich** fuer **Superadmin**, **System-Admin** und **Traeger** aktiviert.
- **Standard-Sperre fuer Einrichtungsrollen:** **Einrichtungsleitung**, **Dienstplaner** und **Mitarbeitende** sehen den Menuepunkt **"Datenexport"** in der linken Seitennavigation (Gruppe **"Einrichtung & Personal"**) standardmaessig nicht und erhalten beim direkten Aufruf von `/facilities/{facilityId}/export` ein serverseitiges `HTTP 403 Forbidden`.
- **Gezielte Delegation durch Traeger / Admin / Superadmin:** Ueber `/accounts/{id}/edit` (oder ueber eine eigene Berechtigungsgruppe unter `/admin/permission-groups`) kann ein Traeger das Recht `facility.export_data` gezielt fuer einzelne **Einrichtungsleitungen** (oder delegierte **Dienstplaner**) freischalten und jederzeit wieder entziehen.

### Passwort-Hierarchie & Fail-Closed fuer AES-256-ZIP-Exporte

Fuer die beiden Einrichtungs-Exportmodi (**Gesamtpaket Einrichtung** und **Jahreszusammenfassungen**) greift eine klare Passwort-Hierarchie:

1. **Optionales Einmal-Passwort im Export-Formular:** Wird beim Download explizit ein Einmal-Passwort (mind. 12 Zeichen + Bestaetigung) eingegeben, verschluesselt dieses das heruntergeladene ZIP-Archiv.
2. **Eigenes Einrichtungs-Passwort (Override unter `/facilities/{id}/settings`):** Ueberschreibt den Traeger-Standard fuer diese konkrete Einrichtung (`POST /facilities/{id}/export-password`).
3. **Traeger-Standard-Passwort (`/carriers/{id}/export-password`):** Gilt automatisch fuer alle zugeordneten Einrichtungen ohne eigenes Einrichtungs-Passwort.
4. **Fail-Closed ohne Passwort:** Ist weder ein Einrichtungs- noch ein Traeger-Passwort hinterlegt und wurde kein Einmal-Passwort eingegeben, lehnt der Server den Export mit einer klaren Fehlermeldung ab - **unverschluesselte ZIP-Exporte sind technisch ausgeschlossen**.

**Sonderregel fuer Einzelmitarbeiter-Exporte (DSGVO Art. 15/20):** Fuer den Modus **"Einzelner Mitarbeiter (Zeitraum von-bis)"** ist **immer** ein eigenes, frisches Einmal-Passwort (mind. 12 Zeichen) Pflicht. Ein hinterlegtes Traeger- oder Einrichtungs-Masterpasswort wird fuer Einzelauskuenfte aus Sicherheitsgruenden niemals verwendet, damit bei Weitergabe der Datei an die betroffene Person kein Organisations-Passwort preisgegeben wird.

Details zu den drei Export-Modi und dem Aufbau der `manifest.json` stehen in [Kapitel 06 - Berichte, Zeiterfassung, Jahreswechsel & Datenexport](06-berichte-zeiterfassung-und-jahreswechsel.md#7-verschluesselter-datenexport-aes-256-zip-facilitiesfacilityidexport).

---

## 5. Benutzerkonten verwalten (`/accounts` und `/accounts/{id}/edit`)

Das Konten-Formular unter `/accounts` passt sich automatisch an deine Rolle an (vollstaendige Anlage-Hierarchie, Phase 20-2):

- **Superadmin:** Kann Konten fuer alle 7 Rollen anlegen und verwalten (inkl. weiterer Superadmins).
- **System-Admin:** Kann Konten bis einschliesslich `ROLE_CARRIER` anlegen und verwalten (`ROLE_CARRIER`, `ROLE_REGIONAL_LEAD`, `ROLE_LEITUNG`, `ROLE_PLANER`, `ROLE_MITARBEITER`); andere System-Admins und Superadmins sind fuer System-Admins gesperrt.
- **Traeger:** Kann **`Regionalleitung`**, **`Einrichtungsleitung`**, **`Dienstplaner`** und **`Mitarbeiter`** fuer den eigenen Traeger bzw. seine eigenen Einrichtungen anlegen und verwalten (bei `Regionalleitung` ist `carrier_id` serverseitig fest gesperrt).
- **Regionalleitung (optional):** Kann **`Einrichtungsleitung`**, **`Dienstplaner`** und **`Mitarbeiter`** ausschliesslich in den eigenen **1..n zugewiesenen Einrichtungen** anlegen und verwalten.
- **Einrichtungsleitung:** Kann **`Dienstplaner`** und **`Mitarbeiter`** fuer die eigene Einrichtung anlegen und verwalten.

### Wichtige Funktionen in der Kontoverwaltung

- **Rollenabhaengige Felder & optionale Mitarbeiter-Verknuepfung (`linkedStaffId`):** Je nach Zielrolle blendet das Formular nur relevante Zuordnungen ein (z. B. Traeger fuer `ROLE_CARRIER`, Einrichtung fuer `ROLE_LEITUNG`/`ROLE_PLANER`/`ROLE_MITARBEITER`, optionaler Bereichs-Fokus fuer Planer). Das Feld **Verknuepfter Mitarbeiter (optional)** steht fuer `Einrichtungsleitung`, `Dienstplaner` und `Mitarbeiter` bereit und trennt sauber zwischen Planungs-/Verwaltungsrolle und eigenem Gruppendienst: Bleibt es leer, erhaelt das Konto keine persoenlichen Stempeluhr-/Kiosk-/Antrags-Eintraege; ist es verknuepft, stehen eigene Stempeluhr, Kiosk-PIN, eigene Antraege und die eigene Monats-Zeiterfassung vollstaendig zur Verfuegung. Details zum 3-Wege-Modell stehen in [Kapitel 07 - Rollen, 3-Wege-Dienstplaner-Modell & Kontenlebenszyklus](07-rollen-dienstplaner-und-kontenlebenszyklus.md).
- **Fiktive Traeger-Login-Adresse erzeugen:** Ist die gewaehlte Einrichtung einem Traeger mit Kuerzel zugeordnet, bietet das Formular einen Generator, der aus Personalnummer + Traegerkuerzel + Domain-Endung automatisch die Login-Adresse bildet (z. B. `1234@jus.de`).
- **Bearbeiten (`/accounts/{id}/edit`):** Passwort neu setzen, Berechtigungsgruppe zuweisen, einzelne Delegationen aktivieren/entfernen, 1:1-Profilbild hochladen oder loeschen. Zusaetzlich duerfen **System-Admins und Superadmins** (unter Wahrung der Rollenhierarchie: niemals bei `Superadmin`-Konten durch einen `Admin`) die **E-Mail-Adresse (Login-Name)** eines Kontos aendern - die interne Konto-UUID bleibt identisch, sodass bestehende TOTP-Secrets, Wiederherstellungscodes und WebAuthn-Passkeys ohne Neueinrichtung weiterfunktionieren (inkl. Eintrag im Sicherheits-Audit-Log).
- **Offboarding, Austrittsdatum, Sperren, Reaktivieren & Loeschen:** Konten koennen sofort gesperrt (mit optionalem Grund und Loeschdatum via `+ 8 Jahre` / `+ 10 Jahre` / Wunschdatum) oder mit einem **Austritts-/Enddatum** versehen werden. Am Austrittsdatum selbst bleibt der Zugang bis `23:59 Uhr` aktiv (Ausstempeln am letzten Arbeitstag); ab dem Folgetag wird der Zugang automatisch auf allen Eingaengen (Login, Passkey, Kiosk, laufende Sitzungen, Passwort-Reset, Benachrichtigungs-Mails) blockiert. Vor dem hinterlegten Loeschdatum koennen gesperrte Konten jederzeit reaktiviert werden. Nach Ablauf der 8-10-jaehrigen Aufbewahrungsfrist anonymisiert der geplante Cron-Job das Konto DSGVO-konform unter Erhalt aller historischen Berichte und Audit-Logs. Das letzte aktive Superadmin-Konto ist dabei systemseitig gegen Deaktivierung, Austritts-/Loeschdatum, Herabstufung und Loeschung geschuetzt.
- **MFA zuruecksetzen:** Verliert eine Person ihr Smartphone oder ihren Passkey, kann eine uebergeordnete Rolle unter `/accounts` MFA gezielt zuruecksetzen (wird im Sicherheits-Audit-Log festgehalten).

---

## 6. Berechtigungsgruppen (`/admin/permission-groups`) & Delegationen

Statt Rechte fuer jedes Konto einzeln anzuklicken, nutzt die Anwendung das **3-Schichten-Prinzip**:

1. **Basis-Rolle** (z. B. Traeger oder Dienstplaner) liefert das Grundpaket an Rechten.
2. **Berechtigungsgruppe** (nur durch Superadmins unter `/admin/permission-groups` pflegbar) buendelt ein wiederverwendbares Rechteprofil fuer eine Zielrolle (z. B. `"Stellvertretende Leitung"` fuer Dienstplaner oder `"Traeger - Vollverwaltung"` fuer Traeger).
3. **Optionale Einzel-Delegation** ergaenzt pro Konto gezielt einzelne Rechte - immer streng begrenzt durch die rollenabhaengige Obergrenze (`DelegationCeiling`).

**Feste Sicherheitsgrenzen:** Ein Dienstplaner kann zum Beispiel ueber Gruppe oder Delegation das Anlegen/Bearbeiten von Mitarbeitenden sowie nachtraegliche Stempeluhr-Korrekturen erhalten, **niemals** jedoch das endgueltige Loeschen von Mitarbeitenden oder den Zugriff auf globale Admin-Bereiche.

---

## 7. Multi-Provider-E-Mail-Ausgang

E-Mail-Benachrichtigungen und optionales "Passwort vergessen" folgen einer strengen **3-Stufen-Hierarchie mit garantierter 1-aus-3-Absenderaufloesung** (kein Doppelversand):

1. **Einrichtungs-Ebene** (`/facilities/{facilityId}/mail-settings`) - hoechste Prioritaet; ist hier ein aktiver Ausgang hinterlegt, wird ausschliesslich dieser genutzt (Traeger- und System-Ausgang werden niemals zusaetzlich verwendet).
2. **Traeger-Ebene** (`/carriers/{carrierId}/mail-settings`) - greift nur, wenn die Einrichtung keinen eigenen aktiven Ausgang hat; ist der Traeger-Ausgang aktiv, wird ausschliesslich dieser genutzt.
3. **Globaler System-Fallback** (`/admin/mail-settings`, nur Superadmin) - greift **ausschliesslich dann**, wenn weder Einrichtung noch Traeger einen aktiven Ausgang besitzen **und** sowohl der globale Master-Schalter durch den Superadmin **als auch** die Freigabe **"System-E-Mail als Fallback erlauben"** fuer den jeweiligen Traeger (bzw. fuer eine eigenstaendige Einrichtung ohne Traeger) durch Admin/Superadmin aktiviert sind.
4. **Sonst sauberer Verzicht ohne Fehler:** Ist keine der drei Stufen wirksam, bleiben ausgehende E-Mails sauber deaktiviert; In-App-Benachrichtigungen in der Glocke bleiben davon unberuehrt voll aktiv.

### Strenge Fallback-Richtlinie (Standard: AUS) & Berechtigungen (`facility.manage_mail_settings`)

- **Globaler System-Fallback standardmaessig AUS:** Unter `/admin/mail-settings` steht der Master-Schalter **"Globalen E-Mail-Fallback fuer alle Traeger und Einrichtungen erlauben"** (`POST /admin/mail-settings/fallback-toggle`) ab Installation bzw. Migration auf **AUS**. Der globale Ausgang dient im Standard ausschliesslich reinen System-E-Mails (z. B. Konten auf Systemebene ohne Traeger-/Einrichtungszuordnung).
- **Pro-Traeger- und Pro-Einzel-Einrichtungs-Opt-In (nur Admin/Superadmin):**
  - Fuer Traeger schalten **Admin** oder **Superadmin** die Mitnutzung ueber **"System-E-Mail als Fallback erlauben"** entweder direkt in `/carriers` (Neuanlage/Bearbeiten-Dialog) oder unter `/carriers/{carrierId}/mail-settings` (`POST .../fallback-toggle`) frei. Traeger selbst sehen diesen Status schreibgeschuetzt.
  - Fuer **eigenstaendige Einrichtungen ohne Traeger** setzen **Admin** oder **Superadmin** dieselbe Opt-In-Freigabe unter `/facilities/{facilityId}/mail-settings` (`POST .../fallback-toggle`). Fuer Einrichtungen **mit** Traeger wird der Fallback ausschliesslich ueber den zugeordneten Traeger gesteuert.
  - Jede Aenderung an der Fallback-Freigabe wird im Sicherheits-Audit-Log (`mail.global_fallback_toggled` bzw. `mail.tenant_fallback_toggled`) festgehalten.
- **Zugriffsbeschraenkung fuer `ROLE_REGIONAL_LEAD` und `ROLE_LEITUNG` (Standard: gesperrt):** Das Recht `facility.manage_mail_settings` (**Einrichtungs-E-Mail-Ausgang verwalten**) ist standardmaessig **nur** fuer **Superadmin**, **System-Admin** und **Traeger** aktiviert. Sowohl **Regionalleitungen** (`ROLE_REGIONAL_LEAD`) als auch **Einrichtungsleitungen** (`ROLE_LEITUNG`) haben standardmaessig **keinen Zugriff** auf `/facilities/{facilityId}/mail-settings` (der Link **"E-Mail-Ausgang"** unter `Einstellungen` und in der Sidebar wird ausgeblendet; ein direkter Aufruf liefert `HTTP 403 Forbidden`). Bei Bedarf kann ein Traeger, Admin oder Superadmin das Recht gezielt als delegierbares Zusatzrecht ueber `/accounts/{id}/edit` (oder eine Berechtigungsgruppe unter `/admin/permission-groups`) fuer einzelne Regionalleitungen bzw. Einrichtungsleitungen freischalten.

### Unterstuetzte 6 Mail-Treiber

Auf jeder der drei Ebenen steht derselbe Baukasten mit sechs Treibern bereit:

1. **SMTP (Benutzername & Passwort):** Klassischer Versand ueber STARTTLS/SMTPS (z. B. Webhosting-Anbieter oder eigener Mailserver).
2. **SMTP mit OAuth2 (`XOAUTH2`):** Token-basierter SMTP-Versand ueber einen OAuth2-Endpunkt (z. B. Microsoft 365 oder Google Workspace).
3. **Microsoft Graph API:** Versand ueber `sendMail` mit OAuth2 Client Credentials - ideal, wenn SMTP AUTH in Microsoft 365 abgeschaltet ist.
4. **Brevo REST API:** Transaktionaler Versand per API-Schluessel.
5. **Resend REST API:** Transaktionaler Versand per API-Schluessel.
6. **Sendmail:** Lokaler Server-MTA (`/usr/sbin/sendmail -bs`), sofern vom Hoster erlaubt.

Alle Zugangsdaten (Passwoerter, Client Secrets, API-Keys) werden verschluesselt (AES-256-GCM) in der Datenbank gespeichert und im Formular niemals im Klartext zurueckgespielt.

### Mail-Ausloeser, Test-Mail, harmonisierte Bedienfuehrung & Schutz vor fiktiven Adressen

- **5 einzeln schaltbare Ausloeser:** Benachrichtigungen (Tausch/Zeitanpassung/Vier-Augen), Antrags-Entscheidungen, eigene Dienstplanaenderungen, Dienstplan "Fertigstellen & Senden" sowie "Passwort vergessen".
- **Einheitliches Einstellungs-Muster auf allen 3 Ebenen (`/admin/mail-settings`, `/carriers/{carrierId}/mail-settings`, `/facilities/{facilityId}/mail-settings`):** Jede Option (Status, Master-Schalter, Treiber, Absender, Trigger, Test-Mail und Zuruecksetzen) nutzt `.settings-list`/`.setting-row` mit klaren **`Auswirkung:`-Zeilen**, Vererbungs-Badges (`Vom Traeger vorgegeben` / `Einrichtungs-Ueberschreibung`) sowie **`(i)`-Praxisbeispielen** (z. B. 3-Stufen-Hierarchie, `dienstplan@kita-beispiel.de`, `Reply-To`, `STARTTLS`/`SMTPS`, OAuth2/Microsoft Graph, Test-Mail). Selten benoetigte Detailfelder sind in drei einklappbaren Expertenbereichen (`details.settings-advanced`, automatisch aufgeklappt bei gesetzten abweichenden Werten) gebuendelt:
  1. **`Erweiterte Absender-Optionen (Antwort-Adresse / Reply-To)`**,
  2. **`Erweiterte SMTP-Verbindungsparameter (Port & Verschluesselung)`** (oeffnet automatisch bei Port ungleich `587` oder Verschluesselung ungleich `tls`),
  3. **`Erweiterte OAuth2-Optionen (Scope & abweichendes Absenderpostfach)`** (oeffnet automatisch bei gesetztem Graph-Absenderpostfach oder OAuth2-Scope).
- **Test-Mail:** Auf jeder Mail-Einstellungsseite kannst du nach dem Speichern eine Test-E-Mail an eine reale Zieladresse senden und die Verbindung sofort pruefen.
- **Schutz vor Irrlaeufern:** Der integrierte `FictionalEmailGuard` blockiert zuverlaessig jeden Versandversuch an fiktive Traeger-Login-Adressen (z. B. `1234@jus.de`) sowie an reservierte Endungen (`.local`, `.invalid`, `.test`, `.localhost`).

### Outbox-Status, Versand-Limits & optionaler eigener Mail-Cronjob

Alle ausgehenden E-Mails (ausgenommen synchrone Test-Mails) werden ueber die Datenbank-Warteschlange **`mail_outbox`** priorisiert, gedrosselt und mit automatischem Retry verarbeitet. Auf allen drei Mail-Einstellungsseiten stehen dafuer folgende Bereiche bereit:

- **Outbox-Status in der Uebersichtskarte:** Sobald eine Konfiguration gespeichert ist, zeigen kompakte Badges den aktuellen Stand: **`Outbox wartend`**, **`Heute gesendet (24 h)`**, **`Fehlgeschlagen`** sowie den Versandmodus (**`Versand ueber globalen Mail-Cron`** oder **`Eigener Mail-Cron aktiv`** inkl. **`Letzter eigener Cron-Lauf`** in UTC).
- **Konfigurierbare Versand-Limits (`Versand-Limits anpassen`):** Im einklappbaren Bereich (`details.settings-advanced`) koennen die Limits je Postfach an den gebuchten Mail-Tarif angepasst werden (schuetzt vor Provider-Sperren und Shared-Hosting-Timeouts):
  - **Max. E-Mails pro Cron-Lauf** (`rate_limit_per_run`, Standard **`20`**, Bereich `1..500`),
  - **Max. E-Mails pro Stunde** (`rate_limit_per_hour`, Standard **`60`**, `0` = unbegrenzt),
  - **Max. E-Mails pro 24 Stunden** (`rate_limit_per_day`, Standard **`300`**, `0` = unbegrenzt; mindestens so gross wie das Stundenlimit, sofern beide `> 0`).
  - Sicherheitsrelevante E-Mails (Passwort-Reset, Double-Opt-In-Bestaetigung) haben immer **hohe Prioritaet** vor regulaeren Benachrichtigungen und Sammel-Dienstplanmails.
- **Optionaler eigener Mail-Cronjob (Opt-In, Standard: AUS, nur Traeger & Einrichtung):**
  - Standardmaessig versendet der **zentrale globale Mail-Cronjob** auch die E-Mails von Traegern und Einrichtungen mit eigenem Mail-Anbieter automatisch mit.
  - Erst wenn die Checkbox **"Eigenen Mail-Cronjob aktivieren (globaler Cron ueberspringt dann diese Ebene)"** bewusst aktiviert **und** ein **Cron-Geheimnis (mind. 32 Zeichen)** eingegeben oder per Button **"Geheimnis generieren"** erzeugt und gespeichert wird, ueberspringt der globale Cronjob diese Konfiguration. Das Geheimnis wird AES-256-GCM-verschluesselt gespeichert und niemals direkt im Seiten-HTML ausgegeben.
- **Step-Up-geschuetzte Anzeige & `cron-job.org`-Vorlage (60 Sekunden):**
  - Nach dem Speichern eines eigenen Cron-Geheimnisses erscheint die Karte **"Cron-URL & Geheimnis anzeigen (Step-Up-geschuetzt)"**.
  - Ein Klick auf **"URL & Geheimnis anzeigen"** oeffnet einen `<dialog>`-Dialog mit **Step-Up-Bestaetigung** (Passwort + TOTP oder Passkey bei aktivem MFA; ohne MFA das aktuelle Passwort). Erst danach werden einmalig und ohne Browser-Cache (`Cache-Control: no-store, private`) die persoenliche URL (`POST /cron/mail-outbox/{configId}`), das entschluesselte Geheimnis, die fertige Header-Zeile **`X-Mail-Cron-Token: ...`** sowie eine kopierfertige **Standardeinstellung fuer `cron-job.org`** angezeigt:
    - Methode: **`POST`**
    - URL: die angezeigte Ziel-URL (ohne URL-Token-Parameter)
    - Ausfuehrungsplan: **Jede Minute (alle 60 Sekunden)**
    - Erweitert -> Header: Name **`X-Mail-Cron-Token`**, Wert = Cron-Geheimnis
    - Erweitert -> Timeout: **`30` Sekunden**
- **Vollstaendiges Betriebshandbuch & Provider-Spam-Guide:** Alle drei Cronjobs im System, `crontab`-Beispiele fuer VServer, DNS-Grundlagen (SPF, DKIM, DMARC) sowie Praxis-Anleitungen fuer **IONOS**, **Strato**, **Google Mail / Workspace**, **Microsoft 365 / Exchange** und **Brevo / Resend** sind zentral in [Betrieb, Cronjobs & E-Mail-Zustellbarkeit](../betrieb-und-cronjobs.md) dokumentiert.

---

## 8. Globale Sicherheit, Systemwartung & Audit-Log (nur Superadmin)

### Globale Sicherheitsrichtlinie: TOTP & Automatische Abmeldung bei Inaktivitaet (`/admin/security-settings`)

Unter `/admin/security-settings` legt der Superadmin in einem gemeinsamen Formular sowohl die globalen TOTP-Parameter als auch die verbindlichen Grenzen und Standardwerte fuer den serverseitig durchgesetzten Idle-Timeout fest. Alle Zeilen nutzen das harmonisierte Einstellungs-Muster (`Auswirkung:`-Erklaerungen und konkrete Kita-/Buero-`(i)`-Beispiele, z. B. `900 s` im Leitungsbuero und `60 s` am Kita-Flur-Tablet). Fuer eine ruhige Uebersicht sind nachgelagerte Expertenparameter in zwei einklappbaren Bereichen (`details.settings-advanced`) gebuendelt:

- **`Erweiterte TOTP-Parameter (Algorithmus, Codelaenge, Intervall)`** (`Standard-Algorithmus`, `Standard-Codelaenge`, `Standard-Intervall`),
- **`Erweiterte Timeout-Grenzen & Vorwarnzeit`** (`Untergrenze`, `Obergrenze`, `Standard-Vorwarnzeit`).

#### 1. Standard-Parameter fuer neue TOTP-Einrichtungen (RFC 6238)

- **Hash-Algorithmus:** `SHA-1` (maximale App-Kompatibilitaet), `SHA-256` oder `SHA-512`.
- **Codelaenge:** `6` oder `8` Ziffern.
- **Zeitfenster (Periode):** Standard `30` Sekunden.

Bestehende Nutzer behalten die Parameter, mit denen ihre App eingerichtet wurde; neue TOTP-Setups verwenden automatisch die aktuellen Vorgaben.

#### 2. Automatische Abmeldung bei Inaktivitaet (Idle-Timeout)

Alle Zeiten werden in Sekunden gepflegt und serverseitig gegen feste Sicherheitsgrenzen geprueft (`IdleTimeoutPolicy`):

| Einstellung (Formularfeld)                                                        | Zulaessiger Bereich                   | Systemstandard          | Wirkung                                                                                                                                                                 |
| :-------------------------------------------------------------------------------- | :------------------------------------ | :---------------------- | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Untergrenze Idle-Timeout** (`idle_timeout_min_seconds`)                         | `30` - `1800` s (`<=` Obergrenze)     | **`30` s**              | Kleinster erlaubter Wert fuer persoenliche Sitzungs-Timeouts und Einrichtungs-Kiosk-Overrides.                                                                          |
| **Obergrenze Idle-Timeout** (`idle_timeout_max_seconds`)                          | `30` - `14400` s (`>=` Untergrenze)   | **`1800` s** (`30 min`) | Groesster erlaubter Wert im gesamten System. Bereits gespeicherte hoehere Benutzer- oder Kiosk-Werte werden zur Laufzeit automatisch auf diese Obergrenze gekappt.      |
| **Standard-Timeout fuer normale Sitzungen** (`idle_timeout_default_seconds`)      | innerhalb `[Untergrenze, Obergrenze]` | **`900` s** (`15 min`)  | Gilt fuer alle angemeldeten Konten ohne eigene persoenliche Einstellung unter `/account/security`.                                                                      |
| **Standard-Timeout fuer Kiosk-Stempeluhr** (`kiosk_idle_timeout_default_seconds`) | innerhalb `[Untergrenze, Obergrenze]` | **`60` s**              | Gilt fuer alle Kiosk-PIN-Sitzungen an gemeinsamen Stempelgeraeten ohne Einrichtungs-Ueberschreibung.                                                                    |
| **Standard-Vorwarnzeit vor Abmeldung** (`idle_warning_default_seconds`)           | `5` - `300` s                         | **`30` s**              | Bestimmt, wie viele Sekunden vor Ablauf der Warndialog erscheint. Zur Laufzeit automatisch auf hoechstens die Haelfte des aktiven Timeouts (mindestens `5` s) begrenzt. |

Die Karte **"Aktuelle Richtlinie im Ueberblick"** unterhalb des Formulars zeigt die aktuell wirksamen Werte direkt im Ueberblick. Wird eine Grenze oder ein Standardwert geaendert, greift die neue Begrenzung (Clamping) sofort fuer alle aktiven Benutzer- und Kiosk-Sitzungen, ohne bestehende gespeicherte Praeferenzen stillschweigend zu ueberschreiben.

### Rechtliche Angaben (`/admin/legal`)

Unter `/admin/legal` (Navigation: **Rechtliches**) pflegt der Superadmin die Betreiber-, Kontakt-, Register-, Datenschutzbeauftragten-, Hosting-/AVV- und Aufbewahrungsangaben fuer die jederzeit oeffentlich abrufbaren Seiten `/impressum` (Sec. 5 DDG) und `/datenschutz` (DSGVO / Sec. 26 BDSG / Sec. 16 Abs. 2 ArbZG). Alle Felder werden als reiner Text mit striktem Auto-Escaping gespeichert und jede Aktualisierung wird im Sicherheits-Audit-Log protokolliert. Das Formular nutzt durchgaengig `.settings-list`/`.setting-row`, `Auswirkung:`-Erklaerungen sowie **`(i)`-Beispiele** (z. B. Sichtbarkeit ohne Login, vollstaendiger Betreibername, Datenschutzbeauftragter bei Traegern/Kommunen, Hosting-Details/AVV nach Art. 28 DSGVO und Aufbewahrungsfristen). Die optionalen Zusatztexte fuer Impressum und Datenschutzerklaerung liegen im einklappbaren Bereich **`Erweiterte Zusatztexte (Impressum & Datenschutzerklaerung)`** (`details.settings-advanced`, automatisch aufgeklappt, sobald einer der beiden Zusatztexte ausgefuellt ist).

### Systemwartung ohne CLI (`/admin/system`)

Speziell fuer Shared Hosting ohne SSH-Zugang bietet `/admin/system` fuenf Wartungsbereiche - durchgaengig mit **`Auswirkung:`-Erklaerungen** auf jeder Karte und in den Step-Up-Bestaetigungsdialogen sowie mit **`(i)`-Praxisbeispielen** (z. B. Trennung von `APP_ENCRYPTION_KEY` und `APP_SECRET`, Migrationslauf nach Updates, Cache-Leeren ohne Sitzungsabbruch, Dry-Run vor Schluesselwechsel, Incident-Response beim Notfall-MFA-Reset, Ausscheiden von Fachkraeften bei der Konten-Aufbewahrung):

1. **Ausstehende DB-Migrationen ausfuehren:** Prueft den Migrationsstatus und fuehrt offene Migrationen direkt im Browser aus.
2. **App-Cache leeren:** Leert den Symfony-Cache nach Code-Updates.
3. **Verschluesselung, Klartext-Altdaten & Schluesselrotation (`APP_ENCRYPTION_KEY`):** Zeigt den aktuellen Status der selektiven AES-256-GCM-Feldverschluesselung (`"Alle sensiblen Datenbankfelder vollstaendig v2-verschluesselt"` bzw. `"X Alt-Felder im Klartext gefunden"`). Ueber **"Klartext-Altdaten jetzt nachverschluesseln"** lassen sich bestehende Klartext-Altdaten (vor Meilenstein 14F) per 1-Klick mit Step-Up-Bestaetigung ohne SSH/CLI in das `v2:`-Format ueberfuehren (alternativ per CLI `php bin/console app:security:encrypt-legacy-fields [--dry-run]`). Ueber **"Schluesselrotation konfigurieren..."** werden alle gespeicherten Secrets (TOTP-Secrets, Mail-Zugangsdaten, Export-ZIP-Passwoerter) **sowie** alle selektiv verschluesselten Datenbankfelder atomar mit dem neuen `APP_ENCRYPTION_KEY` neu verschluesselt - inklusive verpflichtender **Dry-Run-Vorschau**. Details zum Ablauf mit `APP_ENCRYPTION_KEY_PREVIOUS` stehen in [Installation & Setup](../setup-und-installation.md#4-laufende-updates--wartung-ohne-konsole-adminsystem).
   - **Wichtiger Backup-Hinweis:** Bewahren Sie `APP_ENCRYPTION_KEY` zwingend getrennt von Datenbank-Backups sicher auf, da verschluesselte Datenbankfelder ohne diesen Schluessel nicht wiederhergestellt werden koennen.
4. **Notfall-Breach-Reset:** Setzt bei Verdacht auf eine Serverkompromittierung alle TOTP-Secrets und Wiederherstellungscodes (optional inklusive Passkeys) zurueck.
5. **Konten-Aufbewahrung & Cron-Status:** Zeigt Kennzahlen zu hinterlegten Austritts- und Loeschdaten, eine reine Dry-Run-Vorschau faelliger Konten, den Konfigurationsstatus von `APP_CRON_TOKEN` sowie einen CSRF-geschuetzten Button **"Aufbewahrungspruefung jetzt manuell ausfuehren"**. Die technischen Aufrufdetails (`POST /cron/account-retention` mit `Authorization: Bearer <APP_CRON_TOKEN>` oder `X-Cron-Token` fuer einen externen HTTPS-Cron-Dienst oder Server-Cron sowie CLI `php bin/console app:identity:process-retention`) liegen aufgeraeumt im einklappbaren Bereich **`Technische Cron-Einrichtung (HTTP-Endpoint & CLI)`** (`details.settings-advanced`).

**Step-Up-Pflicht:** Die kritischen Systemaktionen 1 bis 4 auf `/admin/system` verlangen eine frische **Step-Up-Authentifizierung** (aktuelles Passwort **plus** frischer TOTP-Code oder frische Passkey-Bestaetigung). Die idempotente Konten-Aufbewahrungspruefung (Punkt 5) ist ueber die Superadmin-Berechtigung und ein eigenes CSRF-Token abgesichert.

### Sicherheits-Audit-Log (`/admin/audit-log`)

Das unveraenderliche Audit-Log protokolliert alle sicherheitsrelevanten Ereignisse mit Zeitstempel, ausloesender Person, Zielobjekt und Details - darunter erfolgreiche/fehlgeschlagene Logins, MFA-Einrichtungen und -Resets, Kontoaenderungen, Kiosk-PIN-Aktionen, Aenderungen an Mail-Konfigurationen, saemtliche AES-256-Datenexporte (`facility.data_exported`), Aenderungen an Export-ZIP-Passwoertern (`facility.export_password_updated`, jeweils ohne Passwort), Schluesselrotationen (`security.encryption_key_rotated`), Nachverschluesselungen von Klartext-Altdaten (`security.legacy_fields_encrypted`) und Wartungsaktionen aus `/admin/system` und `/deploy`.

---

**Zurueck:** [01 - Erste Schritte & Login](01-erste-schritte-und-login.md) | **Weiter:** [03 - Stammdaten & Arbeitszeitmodelle](03-stammdaten-und-arbeitszeitmodelle.md)
