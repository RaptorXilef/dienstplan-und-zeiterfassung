# 03 - Stammdaten, Bereiche, Qualifikationen & Arbeitszeitmodelle

Dieses Kapitel richtet sich an **Einrichtungsleitungen**, **Dienstplaner** (sofern entsprechend berechtigt) und **Traeger**. Eine saubere Pflege von Bereichen, Qualifikationen und Arbeitszeitmodellen ist die Grundlage fuer korrekte Soll-/Ist-Salden, automatische Pausenberechnung, Besetzungsampeln und den Auto-Scheduler.

---

## 1. Bereiche / Etagen verwalten (`/facilities/{id}/settings`)

Bereiche strukturieren deine Einrichtung - zum Beispiel `Krippe`, `Elementar`, `Hort`, `Etage 1`, `Kueche` oder `Leitung`.

Unter `/facilities/{id}/settings` im Tab **"Bereiche"** kannst du:

- **Neue Bereiche anlegen** (Name frei waehlbar).
- **Bestehende Bereiche umbenennen** (alle zugeordneten Mitarbeitenden und Besetzungsregeln uebernehmen den neuen Namen automatisch).
- **Reihenfolge anpassen:** Ueber die tastatur- und touchfreundlichen (`>= 44px`) **`Hoch`- / `Runter`-Buttons** direkt am Bereich (`POST /facilities/{id}/settings/areas/reorder`). Die Reihenfolge bestimmt die Gruppierung in der Wochen-Planungsmatrix und im gedruckten Bereichs-/Etagenplan.
- **Bereiche loeschen:** Ueber einen Bestaetigungsdialog (`<dialog class="app-dialog">`) lassen sich nicht mehr benoetigte Bereiche entfernen; dort zugeordnete Mitarbeitende werden dabei sauber auf "Ohne Bereich" umgestellt.

---

## 2. Qualifikationen & Kita-Zusatzfunktionen (`/facilities/{id}/settings`)

Neben den mitgelieferten Standard-Qualifikationen (z. B. `Paedagogische Fachkraft`, `Erzieher/in`, `Sozialpaedagogische Assistenz`, `Auszubildende/r`, `FSJ/BFD`, `Hauswirtschaft`) und Kita-Zusatzfunktionen (z. B. `Ersthelfer`, `Kinderschutzfachkraft`, `Brandschutzhelfer`, `Sicherheitsbeauftragte/r`, `Hygienebeauftragte/r`, `Praxisanleitung`) kannst du unter `/facilities/{id}/settings` **eigene Katalogeintraege** fuer deine Einrichtung pflegen:

- **Eigene Qualifikationen anlegen/entfernen:** Ergaenze einrichtungsspezifische Abschluesse oder Rollen (inkl. Einordnung, ob diese fuer Fachkraft-Besetzungsregeln zaehlen).
- **Eigene Kita-Zusatzfunktionen anlegen/entfernen:** Definiere eigene Sonderaufgaben (z. B. `Sprach-Kita-Fachkraft` oder `Medikamentengabe`) und lege fest, ob fuer den Nachweis ein Ablaufdatum verfolgt werden soll.

### Mehrfachzuordnung, Fachrichtungen & Ablaufwarnungen

Im Mitarbeiterformular (`/facilities/{id}/staff/{staffId}/edit`) unterstuetzt jeder Datensatz:

- **Mehrere Qualifikationen gleichzeitig:** Eine Person kann z. B. sowohl `Erzieher/in` als auch `Heilpaedagogin` besitzen und eine zusaetzliche **Fachrichtung / Spezialisierung** tragen.
- **Kita-Zusatzfunktionen mit Gueltigkeitsdatum:** Hinterlege bei nachweispflichtigen Funktionen (wie `Erste Hilfe am Kind`) das Ablaufdatum der Bescheinigung.
- **Automatische Ablaufwarnung:** Laeuft ein Nachweis bald ab oder ist bereits ueberschritten, zeigt das Heute-Dashboard (`/facilities/{facilityId}/dashboard`) der Einrichtungsleitung automatisch eine Warnkarte mit den betroffenen Mitarbeitenden an.

---

## 3. Mitarbeiter-Stammdaten pflegen (`/facilities/{id}/staff`)

Unter `/facilities/{id}/staff` siehst du alle Mitarbeitenden des aktuellen Planungsjahres:

- **Neuen Mitarbeitenden anlegen (`/facilities/{id}/staff/new`)** oder **bearbeiten (`/facilities/{id}/staff/{staffId}/edit`)**.
- **Schnellzugriff auf `Mehrzeit-Gutschriften`:** Fuer berechtigte Rollen steht oben in der Aktionsleiste direkt der Link **`Mehrzeit-Gutschriften`** (`/facilities/{facilityId}/overtime-credits`).
- **Client-Filterleiste (Suche, Bereich & Status):** Ueber der Tabelle filterst du ohne Seiten-Neuladen live nach **Name, Kuerzel oder Personalnummer**, **Bereich** sowie **Status (`Alle` / `Aktiv` / `Inaktiv`)** inklusive aktuellem Trefferzaehler (**`X von Y Mitarbeitenden`**). Ist ein Filter aktiv, werden die Sortier-Buttons automatisch ausgeblendet, damit keine unvollstaendige Reihenfolge gespeichert wird.
- **Anzeigereihenfolge aendern (`Hoch` / `Runter`):** Bei unveraenderter Gesamtliste (ohne aktiven Filter und fuer Planer ohne Bereichsbeschraenkung) stehen je Zeile touch- und tastaturfreundliche **`Hoch`- / `Runter`-Buttons** (`>= 44px`, `POST /facilities/{id}/staff/reorder`) bereit. Die Reihenfolge steuert die Anzeige in der Planungsmatrix und in Listen.
- **Aktiv / Inaktiv schalten:** Ausgeschiedene oder pausierte Personen koennen auf inaktiv gesetzt werden, ohne historische Wochenplaene zu verlieren. Das **Deaktivieren** ist durch einen Bestaetigungsdialog (`<dialog class="app-dialog">`) mit Hinweis auf den Erhalt historischer Daten abgesichert; es markiert ausschliesslich Tage **ab dem Deaktivierungsdatum** als `Inaktiv`, sodass alle vorherigen aktiven Monate, gueltig elektronisch unterschriebenen Monats-Zeiterfassungen (EES-SHA-256-Pruefsummen) und historischen Sammel-PDFs vollstaendig erhalten bleiben (`S2-02`). Beim spaeteren **Wiederaktivieren** wird diese Phase sauber zum Vortag abgeschlossen (bzw. bei taggleicher Ruecknahme direkt verworfen).
- **Reiner Zeiterfassungs-Modus (`Nur Zeiterfassung`-Badge):** Mitarbeitende mit deaktiviertem Schalter **`Im Wochen-Dienstplan einplanen`** erscheinen in der Mitarbeiterliste mit dem kompakten Info-Badge **`Nur Zeiterfassung`**.
- **Dauerhaft loeschen:** Nur fuer Einrichtungsleitung, Admin, Superadmin oder ausdruecklich berechtigte Traeger moeglich - fuer Dienstplaner immer gesperrt. **Aufbewahrungsschutz bei elektronischer Unterschrift (`S2-13`):** Mitarbeitende, fuer die bereits mindestens eine elektronisch unterschriebene Monats-Zeiterfassung (EES) vorliegt, koennen aus Nachweis- und Aufbewahrungsgruenden (`Sec. 16 Abs. 2 ArbZG`) **nicht** dauerhaft geloescht werden. Das System zeigt eine klare Fehlermeldung und empfiehlt stattdessen die Deaktivierung (alle historischen Nachweise bleiben unveraendert erhalten).

### Basisdaten & Startsalden

Fuer jeden Mitarbeitenden pflegst du:

- **Anzeigename** (erscheint im Dienstplan und auf Berichten), optionaler **oeffentlicher Anzeigename / Plan-Kuerzel** (z. B. `"Anna M."` oder `"AM"` fuer den Datenschutz im Team-Dienstplan) und optionale **Personalnummer** (auch nutzbar fuer fiktive Traeger-Login-Adressen).
- **Stammbereich / Etage** (fuer Gruppierung, Besetzungsregeln und Bereichsplan) sowie optionale zusaetzliche Einsatzbereiche (Springer).
- **Startwerte fuer das Planungsjahr:** Ueberstunden-Startsaldo (in Minuten, positiv oder negativ - inklusive **Live-`h:mm`-Vorschau** direkt unter dem Eingabefeld, z. B. `= +2:00 h`, `= -1:30 h` oder `= 0:00 h`, auch bei der dauerhaften Versetzung), Jahresurlaubsanspruch (Tage) inkl. Resturlaub aus dem Vorjahr, AZV-Tage und Regenerationstage (RT). Diese Werte werden beim [Jahreswechsel](06-berichte-zeiterfassung-und-jahreswechsel.md) automatisch fuer das Folgejahr uebernommen.

### Gefuehrter Modus (4-Schritte-Onboarding-Wizard) beim Anlegen (`/facilities/{id}/staff/new`)

Beim Anlegen eines neuen Mitarbeitenden startet das Formular standardmaessig im **Gefuehrten Modus** (`Gefuehrter Modus`). Kurze Ja/Nein-Fragen in Klartext blenden ausschliesslich die jeweils benoetigten Detailfelder ein; doppelte Experten-Steuerelemente unterhalb der Frage-Karten bleiben im gefuehrten Modus ausgeblendet (`data-wizard-only-expert`). Saemtliche Felder bleiben dabei in einem einzigen Formular gebuendelt, sodass zu jedem Zeitpunkt verlustfrei umgeschaltet werden kann. Der gemeinsame **Ungespeichert-Schutz** (`assets/ui/unsaved-changes.ts`) warnt ausserdem vor versehentlichem Verlassen des Formulars mit ungespeicherten Eingaben.

- **1-Klick-Umschaltung auf Expertenansicht:** Ueber den Umschalter oben rechts (`Gefuehrter Modus` | `Alle Felder (Expertenansicht)`) wechselst du jederzeit ohne Datenverlust zwischen der schrittweisen Fuehrung und der gewohnten Vollansicht aller Formularfelder. Beim Zurueckwechseln uebernimmt der gefuehrte Modus automatisch deine eingestellten Werte (z. B. Gleitzeit-Modus, Homeoffice, Nicht-Einrichtungstage, angelegte Vertragsphasen oder Kita-Zusatzfunktionen).
- **Schritt 1 - Wer ist die Person?**
  - Erfasst die Pflicht- und Kerndaten: **Name**, **Oeffentlicher Anzeigename / Plan-Kuerzel** (mit `(i)`-Datenschutzbeispiel fuer die Kita), **Hauptbereich / Etage** und **Eintrittsdatum (optional)**.
  - Optionale Felder (**Personalnummer**, **Springer-Bereiche**, **Austrittsdatum**, **Aktiv-Status**) liegen platzsparend im ausklappbaren Bereich **"Weitere Stammdaten (optional: Personalnummer, Springer-Bereiche, Austritt, Aktiv-Status)"** (oeffnet sich automatisch, sobald eines dieser Felder befuellt ist).
- **Schritt 2 - Wie arbeitet die Person?**
  - Pflichtangaben **Wochenarbeitstage (1 bis 5)** und **Wochenstunden (1 bis 60)**, direkt darunter die einheitliche **3-Optionen-Auswahl `Verteilung der taeglichen Arbeitszeit`** (`name="default_distribution_mode"` als Radio-Karten mit `(i)`-Hilfe; nicht aktive Detailfelder werden ausgeblendet und deaktiviert, damit niemals versteckte Pflichtfelder das Speichern blockieren):
    1. **`Gleichmaessig auf alle Arbeitstage aufteilen`** (`even`, Standard): Alle Arbeitstage erhalten dasselbe Tages-Soll (keine Zusatzfelder).
    2. **`Feste Stunden an festen Wochentagen`** (`custom_fixed`): Blendet ausschliesslich die Mo-Fr-Tagesfelder (`default_fixed_weekday_hours[1..5]`) samt Live-Summenpruefung ein.
    3. **`Feste Tagesstunden-Pakete an frei waehlbaren Tagen`** (`custom_flexible_pool`): Blendet ausschliesslich das Paket-Eingabefeld (`default_flexible_pool`, 1 bis 5 Werte, z. B. `8, 8, 8, 8, 7.5` bei `39,4 h` Vertrag = `39,5 h`) samt Live-Summe und Mehrzeitkonto-Differenz ein (`+0,10 h/Woche aufs Mehrzeitkonto`).
  - Schalter **`Im Wochen-Dienstplan einplanen`** (Standard: aktiv; deaktivieren fuer reinen Zeiterfassungs-Modus).
  - Vier klartextliche Entscheidungsfragen (mit `(i)`-Kita-Praxisbeispielen und `"Auswirkung:"`-Hinweis), vollstaendig getrennt von der obigen Tagesverteilung:
    1. **Anpassung der Wochenarbeitszeit (zeitlich befristete Vertragsphasen)** (`data-wizard-q="contract-phases"`): `"Nein, bleibt im Jahr unveraendert (Standard)"` oder `"Ja, Anpassung der Wochenarbeitszeit eintragen"` (nur noetig, wenn sich die Wochenstunden ab einem festen Stichtag im laufenden Jahr aendern, z. B. `01.01.-30.04.: 35 h`, `01.05.-31.12.: 30 h`).
    2. **Arbeitszeitmodell / Gleitzeit** (`"Wie ist das Arbeitszeitmodell?"`): `"Feste Gruppendienste"`, `"Reine Gleitzeit"` oder `"Gemischt (Teil-Gleitzeit)"` (blendet bei Hybrid die 1-5 kombinierbaren Gleitzeit-Bausteine ein).
    3. **Homeoffice** (`"Darf die Person im Homeoffice arbeiten bzw. stempeln?"`): `"Nein, nur vor Ort"` oder `"Ja, Homeoffice erlaubt"`.
    4. **Nicht-Einrichtungstage** (`"Gibt es feste oder wechselnde Nicht-Einrichtungstage (z. B. Frei-Tag oder IT-Tag bei weniger als 5 Tagen/Woche)?"`): `"Nein (Standard)"` oder `"Ja, Regel festlegen"` (blendet Modus, Tagesart, Bezeichnung, Tage/Woche, Stunden und Wochentage ein).
- **Schritt 3 - Qualifikation, Funktionen & Arbeitsschutz**
  - Mehrfach-Zuordnung von **Qualifikationen & Fachrichtungen** (mit `(i)`-Kita-Beispiel), **Fachkraft-Status** (`(i)`), **Schluesselberechtigung**, vertrauliches **Geburtsdatum** fuer den automatischen JArbSchG-/ArbZG-Wechsel (`(i)`, nur fuer Leitung/Admin sichtbar) und **Jugendschutz-Fallback (`< 18 Jahre`)**.
  - Entscheidungsfrage **"Hat die Person Kita-Zusatzfunktionen (z. B. Ersthelfer, Brandschutzhelfer)?"** (`"Nein, aktuell keine"` | `"Ja, Funktionen zuordnen"`): Blendet bei `"Ja"` die Mehrfachauswahl samt optionalem Ablauf-/Auffrischungsdatum ein.
- **Schritt 4 - Urlaub, Salden, Login-Konto & Pruefung**
  - Integrierter **anteiliger Urlaubsrechner** (uebernimmt das Eintrittsdatum aus Schritt 1 automatisch), **Jahresurlaub (Tage)** und optional vertraulicher **Zusatzurlaub (Tage)** (nur Leitung/Admin).
  - Entscheidungsfrage **"Bringt die Person Startsalden oder Sonderkonten (Resturlaub, Ueberstunden, AZV/RT) mit?"** (`"Nein, alles startet bei 0 (Standard)"` | `"Ja, Startwerte eintragen"`): Bei `"Nein"` bleiben die Standardwerte (`0.0` / `0`) erhalten und werden immer sauber mitgespeichert; bei `"Ja"` erscheinen **Resturlaub Vorjahr**, **Ueberstunden-Uebertrag (Minuten)** sowie die aktivierten Sonderkonten **AZV-Tage** und **Regenerationstage (RT)** (inkl. Bestandsschutz-Hinweis bei deaktiviertem Konto mit Altbestand).
  - Fuer Leitung/Admin steht zusaetzlich der einklappbare Bereich **"Befristung, Probezeit & ruhende Phasen (vertraulich, optional)"** bereit (oeffnet sich automatisch bei vorhandenen Werten).
  - **Optionales direktes Benutzerkonto (Login) mit anlegen (Frage 4b, nur fuer berechtigte Rollen):** Fuer `Superadmin`, `System-Admin`, `Traeger` (eigener Traeger) und `Einrichtungsleitung` (eigene Einrichtung) erscheint die zusaetzliche Frage **"Direkt ein Benutzerkonto (Login) fuer diese Person anlegen?"** (`"Nein, nur Mitarbeiter anlegen (Standard)"` | `"Ja, Benutzerkonto (Login) direkt mit anlegen"`). Fuer **Dienstplaner** (auch bei delegiertem `staff.create`) bleibt dieser Abschnitt vollstaendig ausgeblendet und serverseitig gesperrt. Bei `"Ja"` werden folgende Felder direkt mit der neuen Person verknuepft angelegt:
    - **Rolle fuer das Benutzerkonto:** Im Mitarbeiter-Onboarding bewusst auf **`Mitarbeiter`** und **`Dienstplaner`** begrenzt (hoehere Rollen wie `Einrichtungsleitung` werden ausschliesslich in der Kontoverwaltung unter `/accounts` vergeben).
    - **Anzeigename (Konto):** Wird automatisch aus dem Namen in Schritt 1 vorbefuellt und live mitgezogen, solange du den Kontonamen nicht manuell anpasst (1 bis 160 Zeichen).
    - **Adressart (E-Mail-Versand):** Expliziter Umschalter zwischen **`Echte E-Mail-Adresse`** (E-Mail-Benachrichtigungen und Passwort-Reset per E-Mail sind moeglich) und **`Fiktive Login-Adresse (kein E-Mail-Versand)`** (reiner Anmeldename ohne Postfach; es werden dauerhaft 0 E-Mails versendet, In-App-Benachrichtigungen in der Glocke bleiben aktiv). Bei fiktiver Adressart erzeugt der **1-Klick-Vorschlag ("Vorschlag uebernehmen")** automatisch eine Adresse aus Personalnummer oder Name mit Traeger-Domain (`[Traegerkuerzel].[Endung]`) bzw. fuer eigenstaendige Einrichtungen ohne Traeger mit `einrichtung.local`.
    - **Initiales Passwort (mind. 10 Zeichen) mit Generator:** Mit **`Anzeigen` / `Verbergen`**-Schalter sowie **`Sicheres Passwort erzeugen`** (erstellt direkt im Browser ein 16 Zeichen langes Zufallspasswort). Beim ersten Login mit diesem Initialpasswort erzwingt die Anwendung unter `/account/security#zugangsdaten` automatisch die Vergabe eines eigenen Passworts (mindestens 12 Zeichen), bevor andere Bereiche geoeffnet werden koennen.
    - **Atomare Vorab-Pruefung:** Alle Kontofelder (Rolle, Anzeigename, E-Mail-Syntax/-Eindeutigkeit, Passwortlaenge) sowie deine Berechtigung werden **vor** dem Speichern des Mitarbeiterprofils geprueft. Schlaegt eine Pruefung fehl, entstehen keine verwaisten Mitarbeiterdatensaetze, das eingegebene Passwort wird aus Sicherheitsgruenden niemals erneut in das Formular zurueckgeschrieben, und der Wizard springt direkt zur Korrektur in Schritt 4. Im Erfolgsfall bestaetigt die Anwendung `"Mitarbeiter und Benutzerkonto wurden angelegt."`.
  - **Live-Zusammenfassung vor dem Speichern:** Fasst acht Eckdaten (bzw. neun bei sichtbarem Login-Konto-Abschnitt) live zusammen (**Name & Kuerzel**, **Hauptbereich & Eintritt**, **Vertrag** inkl. gewaehlter Tagesverteilung `gleichmaessig` / `feste Wochentage` / `Tagesstunden-Pakete: ...` sowie ggf. Anzahl der Anpassungen der Wochenarbeitszeit, **Arbeitszeitmodell**, **Nicht-Einrichtungstage**, **Qualifikation & Fachkraft**, **Kita-Zusatzfunktionen**, **Urlaub & Startsalden**, sowie optional **Login-Konto**), sodass du alle Angaben vor dem Klick auf **"Mitarbeiter speichern"** pruefen oder per Klick auf den jeweiligen Schritt direkt korrigieren kannst.
- **Automatische Fehler-Navigation:** Bei fehlenden Pflichtangaben springt der Wizard mit inline eingeblendetem Fehlerhinweis direkt zum betroffenen Schritt und klappt umschliessende Expertenbereiche automatisch auf. Das gilt ebenso nach einer serverseitigen Validierungsmeldung.

### Harmonisiertes Reiter-Layout beim Bearbeiten (`/facilities/{id}/staff/{staffId}/edit`)

Beim Bearbeiten bestehender Mitarbeitender steht oben im Seitenkopf neben **`Zurueck zur Liste`** der direkte Sprung-Button **`Regeln im Regel-Studio oeffnen`** (`GET /facilities/{facilityId}/automation?staff={staffId}#regel-studio`). Dieser oeffnet das zentrale **Regel-Studio** und hebt die zugehoerige Mitarbeiterkarte direkt hervor - so werden persoenliche Planungsregeln, Regelvorlagen und flexible rollierende Zeitraeume ausschliesslich an einer zentralen Stelle ohne doppelte Pflege verwaltet (siehe [Kapitel 04 - Zentrales Regel-Studio](04-dienstplanung-und-automatisierung.md#21-zentrales-regel-studio-phase-24c---einrichtungs---mitarbeiterregeln-auf-einen-blick)).

Alle Stammdaten-Angaben sind in **vier uebersichtliche In-Page-Reiter (Sub-Tabs)** - konsistent zum Anlege-Wizard - mit gemeinsamen `"Auswirkung:"`-Beschreibungen, laienverstaendlichen **`(i)`-Kita-Beispielen**, **Ungespeichert-Schutz** (`data-track-unsaved`) und einer gemeinsamen Speicherleiste (`"Speichert alle Aenderungen ueber alle vier Mitarbeiter-Reiter gemeinsam."`) gegliedert:

1. **`Stammdaten & Arbeitsschutz`:** Name, oeffentlicher Anzeigename / Plan-Kuerzel (`(i)`), Hauptbereich / Etage, Aktiv-Status, **Eintrittsdatum** und **Austrittsdatum** (einheitlich zum Create-Wizard), vertrauliches Geburtsdatum (`(i)`, ArbZG/JArbSchG) und Jugendschutz-Fallback (wird automatisch ausgeblendet, sobald ein Geburtsdatum eingetragen ist; stattdessen erscheint der Hinweis auf die automatische Altersberechnung); einklappbar darunter **"Weitere Stammdaten, Springer-Bereiche & Fristen (optional)"** (Personalnummer, Springer-Bereiche, Befristung, Probezeit).
2. **`Vertrag & Arbeitsmodell`:** Basis-Vertrag (Wochenarbeitstage, Wochenstunden), einheitliche **3-Optionen-Auswahl `Verteilung der taeglichen Arbeitszeit`** (`Gleichmaessig auf alle Arbeitstage aufteilen` / `Feste Stunden an festen Wochentagen` / `Feste Tagesstunden-Pakete an frei waehlbaren Tagen` inkl. Live-Summen- bzw. Mehrzeitkonto-Differenzpruefung; versteckte Panels sind deaktiviert), Schalter **`Im Wochen-Dienstplan einplanen`** (Standard: aktiv; deaktivieren fuer reinen Zeiterfassungs-Modus), **3-Stufen-Gleitzeitmodell** (`(i)`) inkl. Hybrid-Bausteinen, **Homeoffice / Telearbeit erlaubt**, **Flexible 3-/4-Tage-Woche & Externe Arbeitstage** (`(i)`, blendet nur den aktiven Auswahl-/Tagesart-Zweig ein) sowie sauber getrennt einklappbar darunter **"Anpassung der Wochenarbeitszeit (zeitlich befristete Vertragsphasen) (N)"** (`(i)`, blendet je Phase nur den aktiven Zweig `fixed_weekday_hours` vs. `flexible_pool` ein).
3. **`Qualifikationen & Funktionen`** (mit Zaehler-Badge fuer die Summe der zugeordneten Qualifikationen und Kita-Zusatzfunktionen): Mehrfach-Qualifikationen (`(i)`), Fachkraft-Status (`(i)`), Schluesselberechtigung sowie Kita-Zusatzfunktionen inkl. Ablaufdatum (`(i)`).
4. **`Urlaub & Salden`:** Anteiliger Urlaubsrechner (nutzt automatisch Eintritts-/Austrittsdatum aus Tab 1), Jahresurlaub, vertraulicher Zusatzurlaub, Resturlaub Vorjahr, Ueberstunden-Uebertrag (inkl. Live-`h:mm`-Vorschau), AZV- und RT-Tage (`(i)`) sowie einklappbar (vertraulich) **"Ruhende Phasen (Elternzeit, Mutterschutz, Beschaeftigungsverbot) (N)"**.

Tritt beim Speichern ein Validierungsfehler auf, oeffnet die Anwendung automatisch den jeweils zugehoerigen Reiter.

---

## 4. Zeitraumbezogene Vertragsphasen ("Anpassung der Wochenarbeitszeit", `von - bis`)

In der Praxis aendert sich die Wochenarbeitszeit haeufig mitten im Jahr (z. B. Aufstockung von 30 auf 39 Stunden zum 01.07. oder befristete Stundenreduzierung). Statt den Grundvertrag zu ueberschreiben und damit Rueckrechnungen zu verfaelschen, legst du im eigenstaendigen Abschnitt **"Anpassung der Wochenarbeitszeit (zeitlich befristete Vertragsphasen)"** (bewusst getrennt von der taeglichen Arbeitszeitverteilung des Basis-Vertrags) **Vertragsphasen mit Start- und Enddatum (`von - bis`)** an:

- Jede Phase definiert fuer ihren Gueltigkeitszeitraum die **Wochenstunden**, die **Arbeitstage pro Woche** sowie optional ein eigenes **Tagesverteilungs-Modell** (alle drei Optionen verfuegbar).
- Wochenplaene, Live-Restzeit, monatliche Zeiterfassung und der Auto-Scheduler loesen fuer jede einzelne Kalenderwoche automatisch die exakt gueltige Vertragsphase auf.
- Bei einem Phasenwechsel innerhalb einer Woche wird die Sollzeit tagesgenau berechnet.
- Bestehende Vertragsphasen (`ContractPhaseRecord`) bleiben beim Bearbeiten und Speichern vollstaendig erhalten.

---

## 5. Ungleichmaessige Tagesstunden & flexible 3-/4-Tage-Woche

Viele Teilzeitkraefte arbeiten nicht jeden Tag gleich lang. Das System bildet deshalb sowohl gleichmaessige als auch individuelle Tagesmodelle exakt ab:

### Ungleichmaessige Tagesstunden & Tagesstunden-Pakete (z. B. 4x 6h + 1x 8h oder 4x 8,0h + 1x 7,5h)

Du kannst sowohl direkt im **Basis-Vertrag des Mitarbeitenden** (beim Anlegen in Schritt 2 und beim Bearbeiten im Reiter **`Vertrag & Arbeitsmodell`** unter **`Verteilung der taeglichen Arbeitszeit`**) als auch zeitlich befristet in einzelnen Vertragsphasen einheitlich zwischen **drei Optionen** waehlen:

- **1. Gleichmaessig auf alle Arbeitstage aufteilen (`even`, Standard):** Die Wochenstunden werden gleichmaessig auf die vereinbarten Arbeitstage verteilt (z. B. 35 h / 5 Tage = 7:00 h pro Tag). Es werden keine Zusatzfelder eingeblendet.
- **2. Feste Stunden an festen Wochentagen (`custom_fixed`, Mo-Fr):** Hinterlege fuer jeden Wochentag (`Mo` bis `Fr`) das exakte Netto-Tagessoll in Stunden (z. B. Mo-Do je `6,0`, Fr `8,0` = `32,0` Wochenstunden). Eine Live-Summe direkt unter den Eingabefeldern meldet sofort, ob die Verteilung zu den Wochenstunden passt (`Summe: 32,00 / 32,00 h (passt genau)`) oder eine Abweichung vorliegt (`Abweichung: +X,XX h`).
- **3. Feste Tagesstunden-Pakete an frei waehlbaren Tagen (`custom_flexible_pool`):** Hinterlege `1` bis `5` feste Tagesstunden-Pakete (jeweils `> 0,0` und `<= 12,0` Stunden), ohne sie fest an bestimmte Wochentage zu binden (z. B. `8, 8, 8, 8, 7.5` bei `39,4 h` Vertrag = `39,5 h`). Das woechentliche Vertrags-Soll bleibt exakt bei `39,4 h`; eine kleine Paket-Differenz (z. B. `+0,10 h/Woche`) fliesst automatisch aufs **Mehrzeitkonto** (und der Auto-Planer verplant die Pakete flexibel auf passende Wochentage). Die Eingabe akzeptiert sowohl Dezimalpunkte (`8, 8, 8, 8, 7.5`) als auch deutsche Kommawerte (`8; 8; 8; 8; 7,5` oder `8, 8, 8, 8, 7,5`). Eine Live-Anzeige direkt unter dem Feld berechnet Summe und woechentliche Differenz (`+0,10 h/Woche aufs Mehrzeitkonto` bzw. `-X,XX h/Woche vom Mehrzeitkonto`).

Regeln fuer das Standard-Verteilungsprofil:

- **Gueltigkeit & Vorrang:** Das Profil gilt fuer alle Kalenderwochen, in denen keine befristete Vertragsphase (`von - bis` unter **"Anpassung der Wochenarbeitszeit"**) eine eigene Tagesverteilung vorgibt.
- **Validierung:**
  - Bei **`custom_fixed`**: Pro Wochentag sind `0,0` bis `12,0` Stunden erlaubt; die Summe muss den vertraglichen Wochenstunden entsprechen (Toleranz `0,05 h`).
  - Bei **`custom_flexible_pool`**: Es muessen `1` bis `5` Werte (`> 0,0` und `<= 12,0` h) angegeben werden; die Summe darf leicht von den Wochenstunden abweichen (erlaubt: **`-0,50 h` bis `+1,50 h`** pro Woche, um reale Rundungs-/Paket-Ueberschuesse wie `39,5 h` bei `39,4 h` Vertrag sauber ueber das Mehrzeitkonto abzubilden). Groessere Abweichungen (z. B. `30,0 h` bei `39,4 h`) werden serverseitig abgewiesen.
- **Deaktivierte versteckte Felder:** Es werden immer ausschliesslich die Eingabefelder der gerade aktiven Option eingeblendet; ausgeblendete Panels sind deaktiviert (`disabled`), sodass versteckte Felder niemals das Speichern oder die Browser-Validierung blockieren.
- **Direkte Wirkung in Dienstplanung & Auto-Dauer:** Das jeweilige Tagessoll steuert nicht nur bezahlte Abwesenheiten (Urlaub, Krankheit) und die Wochen-Sollberechnung, sondern auch die **Auto-Dauer** im Wochenplan (automatisches Ergaenzen von Start- oder Endzeit inkl. gesetzlicher Pflichtpause nach ArbZG/JArbSchG, siehe [Kapitel 04](04-dienstplanung-und-automatisierung.md)). Wochenendtage (`Sa/So`) erhoehen das Soll nicht, sofern dort kein explizites individuelles Tagessoll `> 0` hinterlegt ist.
- **Speicherung & Export (0 DB-Migrationen):** Die Einstellungen (`default_distribution_mode`, `default_fixed_weekday_hours`, `default_flexible_daily_hour_pool`) werden im verschluesselten erweiterten Mitarbeiterprofil (`extended_profile_json` via `StaffExtendedProfileCodec`) gespeichert, bei dauerhaften Versetzungen (`TransferStaffMemberHandler`) vollstaendig uebernommen und im AES-256-ZIP-Datenexport mitgesichert.

### Flexible 3-/4-Tage-Woche: `Frei` vs. externer Arbeitstag (z. B. `IT-Tag`, `Schule`)

Bei weniger als 5 Tagen Praesenz in der Einrichtung unterscheidet das System sauber zwischen zwei Faellen:

1. **Vertragsfreier Tag (`Frei` / Nicht-Arbeitstag):**
   - Der Mitarbeitende arbeitet z. B. 32 Stunden an 4 Tagen; ein Tag ist frei (entweder ein **fester Wochentag** wie Mittwoch oder **flexibel** pro Woche waehlbar).
   - Wird dieser Tag im Plan als `Frei` gefuehrt, sinkt das verbleibende Wochen-Soll nicht zusaetzlich - die 32 Stunden bleiben auf die 4 verbleibenden Arbeitstage verteilt.
2. **Externer Arbeitstag ausserhalb der Einrichtung (z. B. `IT-Tag`, `Berufsschule`, `Traeger-Tag`):**
   - Der Mitarbeitende erbringt an diesem Tag Arbeitszeit ausserhalb der Gruppe (oder besucht die Berufsschule).
   - Hinterlege eine **Nicht-Einrichtungstag-Regel** mit Art (`Frei` vs. `Externer Arbeitstag` mit Bezeichnung wie `IT-Tag` oder `Schule`), festem Wochentag oder flexibler Wahl sowie optionalem Stundenwert.
   - Der Auto-Scheduler und die Besetzungsampel wissen dadurch sofort, dass die Person an diesem Tag **nicht** fuer die Gruppenbesetzung zur Verfuegung steht, waehrend die vertragliche Soll-/Ist-Rechnung korrekt bleibt.

### 3-Stufen-Gleitzeitmodell (Fest / Reine Gleitzeit / Hybrid mit Gleitzeit-Bausteinen)

Fuer Mitarbeitende ohne feste Kita-Gruppenschichten oder mit einer Mischung aus Gruppendienst und flexiblen Verwaltungs-/Homeoffice-/IT-Tagen steht im Mitarbeiterformular unter **"Arbeitszeit- / Gleitzeit-Modus (3-Stufen-Modell)"** ein klar abgestuftes Modell bereit. Das vertragliche Tages- und Wochen-Soll kommt dabei **immer** aus den normalen Vertragsstunden bzw. aktiven Vertragsphasen:

1. **Fester Dienstplan (Standard):** Alle Arbeitstage werden regulaer ueber feste Schichtzeiten im Wochenplan geplant (100 % unveraendertes Standardverhalten).
2. **Reine Gleitzeit (ohne festen Dienstplan):** Ideal fuer Einrichtungsleitung, Traeger-Mitarbeitende, Buero, Verwaltung oder IT.
   - Die Person wird vom Auto-Scheduler **niemals** in feste Kita-Gruppenschichten verplant.
   - An jedem Arbeitstag gilt das vertragliche Tages-Soll (z. B. `40 h / 5 Tage = 08:00 h`).
   - Ist die Live-Stempeluhr fuer die Einrichtung aktiv, werden die gestempelten Netto-Arbeitszeiten (inkl. ArbZG-/JArbSchG-Mindestpausen) **automatisch** gegen das vertragliche Tages-Soll abgerechnet - selbst wenn die Einrichtung fuer feste Gruppendienste global im Modus "Dienstplan" abrechnet.
   - Bezahlte Abwesenheiten (`U`, `K`/`KK`/`KA`/`KO`, `AZV`, `RT`, `BU`, Feiertage) sowie `Gleittage` / Mehrzeitabbau (`Mehrzeit`, `UeS` -> `-Tages-Soll`) funktionieren ohne feste Schichtzeiten exakt wie bei regulaeren Mitarbeitenden.
3. **Hybrid / Teil-Gleitzeit (feste Schichten + 1-5 konfigurierbare Gleitzeit-Bausteine):** Ideal fuer Fachkraefte oder stellvertretende Leitungen mit festen Gruppendiensten plus regelmaessigen Gleitzeittagen.
   - Du kannst **1 bis 5 kombinierbare Gleitzeit-Bausteine** anlegen (die Summe aller konfigurierten Gleitzeittage darf die vertraglichen Wochenarbeitstage nicht ueberschreiten):
     - **Fester Wochentag** (z. B. immer `Mi` -> Bezeichnung `IT` oder `Leitungszeit`).
     - **Flexibel aus Auswahl (Auto-Planer waehlt optimal):** Lege die Anzahl Tage pro Woche (`1-4`) und die erlaubten Wochentage (`Mo-Fr`) fest (z. B. `1 Tag aus [Di, Mi, Do]` -> Bezeichnung `Homeoffice`). Der Auto-Planer waehlt pro Woche automatisch den Wochentag mit der groessten Besetzungsreserve.
   - **Freie Bezeichnung / Taetigkeit:** Du kannst beliebige eigene Bezeichnungen (bis 60 Zeichen, ohne `|`) eintragen oder aus den Schnellvorschlaegen (`Homeoffice`, `IT`, `Buero / Verwaltung`, `MPA`, `Leitungszeit`, `Konzeption`) waehlen. Beim Anlegen oder Wechseln des Regel-Typs blendet das Mitarbeiterformular strikt nur die zum gewaehlten Typ gehoerenden Felder ein (`Fester Wochentag` vs. `Anzahl Tage pro Woche` + `Erlaubte Wochentage`), und die Mitarbeiterliste (`/facilities/{id}/staff`) zeigt den aktiven Gleitzeit-Modus direkt als kompaktes Badge an.
   - **Wichtige Abgrenzung zu `Frei`-Tagen:** Ein **Frei-Tag** (z. B. in einer 4-Tage-Woche) hat `00:00 h` Soll und verteilt die Wochenstunden auf die uebrigen Tage. Ein **Gleitzeittag** behaelt hingegen sein **volles vertragliches Tages-Soll**, zaehlt **nicht** fuer die Kita-Gruppenbesetzung und wird automatisch ueber die Stempeluhr abgerechnet. An den uebrigen festen Schichttagen derselben Person gelten weiterhin alle normalen Schicht- und Berechnungsregeln.

### Schalter "Im Wochen-Dienstplan einplanen" (reine Zeiterfassungs-Profile, `isScheduledInRoster`)

Fuer Personen, die zwar ihre Arbeitszeit stempeln, Monatsboegen unterschreiben und Urlaub/Krankheit beantragen sollen, aber **niemals in Gruppenschichten oder Wochenplaenen verplant werden** (z. B. freigestellte Einrichtungsleitungen, Regionalleitungen, Verwaltung oder Traeger-IT), gibt es im Mitarbeiterformular (Create-Wizard Schritt 2 und Edit-Tab **`Vertrag & Arbeitsmodell`**) den Schalter **`Im Wochen-Dienstplan einplanen`** (Standard: **Aktiv**).

Wird der Schalter **deaktiviert** (Badge **`Nur Zeiterfassung`** in der Mitarbeiterliste; gespeichert im verschluesselten `extended_profile_json` unter `is_scheduled_in_roster: false`):

- **100 % aktiv bleiben:** Live-Stempeluhr, Monats-Zeiterfassung (Soll aus Vertrag / Vertragsphase vs. gestempeltes Ist), EES-Unterschrift, Urlaub, Krankmeldungen, Abwesenheitsantraege, Zeitkorrekturen, Mehrzeit-Gutschriften, Ueberstundenkonto und Jahresuebersicht.
- **Sauber ausgeblendet werden:** die Person erscheint **nicht** im Wochen-Dienstplan, **nicht** im Bereichsplan, **nicht** im Wochenplan-PDF, **nicht** im Auto-Planer, **nicht** im Regel-Studio und **nicht** in Besetzungsregeln oder als "geplant, nicht gestempelt" auf dem Leitungs-Cockpit.
- **Ruhiger Self-Service:** In der linken Sidebar (`1. Mein Bereich`) entfaellt **`Mein Dienstplan`** (sowie fuer `ROLE_MITARBEITER` **`Mein Zeitraumplan`** und **`Bereichsplan`**); im Mitarbeiter-Cockpit entfallen die Kacheln **`Geplanter Dienst`**, **`Mein Tag heute`** und **`Meine Woche`**. Statt **"Diensttausch"** zeigt der Schnellzugriff direkt **"Zeitkorrektur"**.

### Sonderfaelle aus der Praxis: Freigestellte Leitungen, Regionalbueros & Traeger-IT

Durch die Kombination aus **`Im Wochen-Dienstplan einplanen`** und der **traegerweiten Mitarbeiter-Verknuepfung** (Konten mit `ROLE_LEITUNG`, `ROLE_REGIONAL_LEAD`, `ROLE_CARRIER` sowie `ROLE_ADMIN`/`ROLE_SUPER_ADMIN` duerfen mit einem Mitarbeiterdatensatz in einer beliebigen Einrichtung **desselben Traegers** verknuepft sein - und behalten diese Verknuepfung beim Rollen-Aufstieg) lassen sich vier typische Organisationsformen sauber ohne Umwege abbilden:

#### 1. Freigestellte Einrichtungsleitung (ohne Dienstplan, mit Stempeluhr & EES)

1. Lege unter `/facilities/{kitaId}/staff/new` den Mitarbeiterdatensatz der Leitung in der eigenen Kita an (z. B. `39 h / 5 Tage`).
2. **Deaktiviere** in Schritt 2 (oder im Edit-Tab `Vertrag & Arbeitsmodell`) den Schalter **`Im Wochen-Dienstplan einplanen`** -> Badge `Nur Zeiterfassung`.
3. Setze optional das Gleitzeit-Modell auf **`Reine Gleitzeit`** (und aktiviere bei Bedarf **`Homeoffice / Telearbeit erlaubt`**).
4. Verknuepfe unter `/accounts` (oder `/accounts/{userId}/edit`) das `ROLE_LEITUNG`-Konto mit diesem Mitarbeiterdatensatz.

- **Ergebnis:** Die Leitung stempelt ganz normal, unterschreibt ihre Monatsboegen (EES) und beantragt Urlaub/Krank - belegt aber keine Zeile im Wochen-Dienstplan, im Auto-Planer oder in der Gruppen-Besetzung.

#### 2. Einrichtungsleitung auf einem Regionalbuero-Dienstplan (Verwaltung Kita A, eigener Datensatz im Regionalbuero)

1. Lege (falls noch nicht vorhanden) unter `/facilities/new` eine Einrichtung vom Typ **`Verwaltung / Geschaeftsstelle`** (z. B. `Regionalbuero Nord`) im selben Traeger an (optional mit Bereichen wie `Leitungen`, `Verwaltung`, `IT` und aktiver Live-Stempeluhr).
2. Erfasse die Leitung als Mitarbeiterdatensatz **im `Regionalbuero Nord`** (mit **`Im Wochen-Dienstplan einplanen`** **aktiv**, damit sie dort z. B. fuer Dienstzeiten oder Praesenzplanung erscheint).
3. Bearbeite das `ROLE_LEITUNG`-Konto fuer **Kita A** unter `/accounts/{userId}/edit` und waehle als **Mitarbeiter-Verknuepfung** den Datensatz aus **`Regionalbuero Nord`** (die UI erlaubt genau dieselbe Einrichtung **oder** jede andere Einrichtung desselben Traegers).

- **Ergebnis:** **`1. Mein Bereich`** verweist fest auf die Stamm-Einrichtung **`Regionalbuero Nord`** (mit dem Hinweis **`Stamm: Regionalbuero Nord`**), waehrend **`2. Planung & Team`** und **`3. Leitung & Einrichtung`** vollstaendig **Kita A** verwalten. Die Leitung erhaelt im Regionalbuero ausschliesslich ihre eigenen Self-Service-Rechte (Stempeluhr, eigener Plan/Kalender, eigene Zeiterfassung/EES, eigene Antraege) und **keinerlei** fremde Verwaltungsrechte auf das Regionalbuero.

#### 3. Regionalleitung mit oder ohne Regionalbuero-Dienstplan

1. Erfasse die Regionalleitung als Mitarbeiterdatensatz im **`Regionalbuero Nord`** (bzw. in einer der Einrichtungen desselben Traegers).
2. Stelle **`Im Wochen-Dienstplan einplanen`** je nach Bedarf auf **Aktiv** (erscheint im Regionalbuero-Dienstplan) oder **Aus** (`Nur Zeiterfassung` - kein Wochenplan, volle Stempeluhr & EES).
3. Verknuepfe das `ROLE_REGIONAL_LEAD`-Konto unter `/accounts` bzw. `/accounts/{userId}/edit` mit diesem Mitarbeiterdatensatz - oder befoerdere ein bestehendes Konto per **Rollen-Aufstieg** mit ausgewaehlter Option **`Mitarbeiter-Verknuepfung beibehalten`**.

- **Ergebnis:** Die Regionalleitung nutzt **`1. Mein Bereich`** fuer ihre eigene Stamm-Einrichtung (`Stamm: <Name>`), **`4. Region`** fuer ihr Regional-Cockpit (`/region/dashboard`) und verwaltet im Einrichtungs-Wechsler ausschliesslich ihre zugewiesenen Einrichtungen.

#### 4. Traeger-IT / Geschaeftsstelle mit eigenem Abteilungs-Dienstplan und `ROLE_CARRIER`-Rechten

1. Lege unter `/admin/facility-types` (falls noch nicht vorhanden) den Einrichtungstyp **`Verwaltung / Geschaeftsstelle`** an und erstelle darunter im selben Traeger die Einrichtung **`Geschaeftsstelle / Traeger`** (z. B. mit Bereichen `IT`, `Buchhaltung`, `Personal` und aktiver Live-Stempeluhr).
2. Lege die IT- oder Verwaltungskraefte als Mitarbeitende in **`Geschaeftsstelle / Traeger`** an - mit **`Im Wochen-Dienstplan einplanen`** **aktiv** (eigener Abteilungs-Dienstplan fuer die IT/Geschaeftsstelle, getrennt von den Kitas).
3. Verknuepfe deren `ROLE_CARRIER`-Konto unter `/accounts` bzw. `/accounts/{userId}/edit` mit ihrem jeweiligen Mitarbeiterdatensatz in **`Geschaeftsstelle / Traeger`**. Erfolgt spaeter ein Rollen-Aufstieg (z. B. `ROLE_MITARBEITER` -> `ROLE_LEITUNG` -> `ROLE_REGIONAL_LEAD` -> `ROLE_CARRIER`), bleibt die Mitarbeiter-Verknuepfung bei **`Mitarbeiter-Verknuepfung beibehalten`** innerhalb desselben Traegers lueckenlos erhalten (inkl. MFA, Passkeys, Profilbild, Kiosk-PIN und EES-Historie).

- **Ergebnis:** Die Traeger-IT hat ihren eigenen Abteilungs-Dienstplan und Self-Service unter **`1. Mein Bereich`** (`Stamm: Geschaeftsstelle / Traeger`) sowie alle Organisationsrechte unter **`5. Organisation / Traeger`** (`/carriers/{carrierId}/dashboard`).

### Freigabe "Homeoffice / Telearbeit erlaubt" in den Stammdaten

Direkt im Abschnitt **"Arbeitszeit- / Gleitzeit-Modus"** des Mitarbeiterformulars (`/facilities/{id}/staff/new` bzw. `/edit`) kann die Einrichtungsleitung oder Administration jederzeit das Haekchen **"Homeoffice / Telearbeit erlaubt"** setzen oder wieder entziehen (in der Mitarbeiterliste als Badge `Homeoffice erlaubt` sichtbar):

- **Mit Freigabe:** Der Mitarbeitende darf an der persoenlichen Stempeluhr einzelne Arbeitsbloecke als `Homeoffice / Telearbeit` stempeln (auch gemischt am selben Tag, z. B. vormittags `Vor Ort`, nachmittags `Homeoffice / Telearbeit`), unter `/account/security` seinen Standard-Arbeitsort pflegen und optional die manuelle Kiosk-Umschaltung aktivieren.
- **Ohne Freigabe:** Homeoffice-Buchungen bleiben serverseitig strikt gesperrt (Fail-Closed). Mitarbeitende koennen die Freischaltung jedoch selbststaendig an der Stempeluhr oder unter `/facilities/{id}/requests` beantragen; nach 1-Klick-Freischaltung durch die Leitung wird das Flag automatisch aktiviert.
- **Datenschutz & Export:** Die Freigabe wird im bereits AES-256-GCM-verschluesselten erweiterten Mitarbeiterprofil (`extended_profile_json`) gespeichert und vollstaendig im AES-256-ZIP-Datenexport beruecksichtigt.

---

## 6. Geburtsdatum & automatischer Jugendschutz (ArbZG vs. JArbSchG)

Wenn du das **Geburtsdatum** eines Mitarbeitenden hinterlegst, ermittelt das System fuer jedes einzelne Dienstdatum automatisch, ob die Person an diesem Tag noch **unter 18 Jahren** ist:

- **Unter 18 Jahren (`JArbSchG`):** Strengere Pausenregeln greifen automatisch (30 Minuten Pause nach 4,5 Stunden, 60 Minuten nach 6 Stunden).
- **Ab dem 18. Geburtstag (`ArbZG`):** Automatischer Wechsel auf die Erwachsenen-Pausenregeln (30 Minuten nach 6 Stunden, 45 Minuten nach 9 Stunden) - ohne manuelles Umstellen im Stammdatensatz.
- Das Geburtsdatum zaehlt zu den sensiblen HR-Daten und ist fuer Kolleginnen niemals einsehbar.

---

## 7. Ein-/Austritt, anteiliger Urlaubsrechner, ruhende Phasen & Zusatzurlaub

### Eintritts- und Austrittsdatum inkl. anteiligem Urlaubsrechner

- Traegst du ein **Eintrittsdatum** und/oder **Austrittsdatum** im laufenden Planungsjahr ein, beruecksichtigen Planungsmatrix, Auto-Scheduler und Berichte die Person nur im aktiven Beschaeftigungszeitraum.
- **Automatische jahresuebergreifende Synchronisation (inkl. KW 53):** Legst du einen Mitarbeitenden neu an oder aenderst sein **Eintrittsdatum** bzw. **Austrittsdatum** und ueberschneidet sich der Beschaeftigungszeitraum mit einem anderen bereits angelegten Planungsjahr - einschliesslich jahresuebergreifender ISO-Kalenderwochen wie z. B. **KW 53/2026 (`28.12.2026 - 03.01.2027`)** -, wird die Person automatisch mit derselben Identitaet in allen betroffenen Planungsjahren verfuegbar gemacht (sowohl in der Uebersicht unter `/facilities/{id}/staff` als auch im jeweiligen Wochen-Dienstplan).
  - _Beispiel Uebergang `2026/2027`:_ Ein Eintritt am `29.12.2026` (Dienstag der KW 53/2026) oder `02.01.2027` (Samstag der KW 53/2026) ist auch bei aktivem Planungsjahr `2027` sofort in `2026` (KW 53) sichtbar, mit tagesgenauer Sperre (`Vor Eintritt`) vor dem Eintrittstag. Ein reiner Folgejahres-Eintritt (z. B. `04.01.2027`, Montag der KW 01/2027) bleibt sauber auf `2027` beschraenkt. Ebenso wird ein unterwoechiger Austritt in KW 53 (z. B. `30.12.2026`) korrekt mit `Nach Austritt` ab dem Folgetag abgebildet und in beiden bereits verknuepften Jahren aktualisiert, ohne bestehende Eintraege zu loeschen.
  - _Sichtbarkeit & Sperre ausserhalb des Beschaeftigungszeitraums (Phase 30F-Fix):_ Kalenderwochen, die vollstaendig vor dem `Eintrittsdatum` oder nach dem `Austrittsdatum` liegen und keine bestehenden Eintraege enthalten, werden im Wochen-Dienstplan automatisch ausgeblendet. Einzelne Tage ausserhalb des Beschaeftigungszeitraums (z. B. Montag `28.12.2026` bei `Eintrittsdatum = 29.12.2026`) sind sowohl in der Benutzeroberflaeche (gesperrte Zeit-, Notiz- und Detail-Buttons) als auch serverseitig gegen neue oder geaenderte Eintraege gesperrt. Ruhende Phasen (z. B. `Mutterschutz` oder `Elternzeit`) bleiben davon unberuehrt sichtbar; bereits vorhandene Altdaten lassen sich weiterhin unveraendert erhalten oder gezielt leeren.
  - _Erhalt bestehender Jahresstaende & Plaene:_ Bereits gespeicherte Wochenplaene, Schichteintraege, Automatisierungsregeln sowie jahresspezifische Salden und Uebertraege (Resturlaub, Ueberstunden-Uebertrag) in den anderen Planungsjahren bleiben dabei vollstaendig unveraendert erhalten. Wird eine Person neu in ein anderes Kalenderjahr-Planungsjahr uebernommen, starten Resturlaub und Ueberstunden-Uebertrag dort bei `0`, waehrend sie innerhalb derselben Jahresabschluss-Periode (z. B. Kita-Jahr `31.07.`) uebernommen werden.
- Der integrierte **anteilige Urlaubsrechner** berechnet direkt im Mitarbeiterformular aus dem vollen Jahresurlaubsanspruch und dem Beschaeftigungszeitraum den anteiligen Jahresurlaub (inkl. transparenter Anzeige der Berechnungsmonate), den du per Klick uebernehmen kannst.

### Ruhende Phasen (z. B. Elternzeit, Langzeitkrank, Sabbatical)

Fuer laengere Unterbrechungen ohne vollstaendigen Austritt legst du eine oder mehrere **ruhende Phasen** mit Zeitraum (`von - bis`) und Art (z. B. `Elternzeit`, `Mutterschutz`, `Langzeitkrank`, `Sabbatical`, `Unbezahlter Urlaub`) an:

- Waehrend einer ruhenden Phase wird kein Arbeitszeit-Soll aufsummiert und der Auto-Scheduler verplant die Person nicht.
- Alle bisherigen Salden und historischen Eintraege im selben Planungsjahr bleiben vollstaendig erhalten.

### Vertraulicher Zusatzurlaub

Zusaetzliche Urlaubstage aus sensiblen Gruenden (z. B. Zusatzurlaub wegen Schwerbehinderung nach SGB IX) koennen in einem **vertraulichen Feld** separat erfasst werden:

- Der Anspruch fliesst korrekt in den verfuegbaren Urlaubssaldo ein.
- Der Grund bzw. das Feld selbst ist ausschliesslich fuer Rollen mit dem Recht `staff.view_sensitive_data` (Einrichtungsleitung, berechtigter Traeger, Admin/Superadmin) sichtbar - niemals fuer Kolleginnen oder reine Planer ohne sensible Rechte.

---

## 8. Optionale Profilbilder (1:1-Zuschnitt, Bildformate & WebP-Optimierung)

Fuer Benutzerkonten koennen Mitarbeitende ihr eigenes Profilbild unter **`/account/security`** hochladen oder berechtigte Verwaltungsrollen (Einrichtungsleitung, Traeger, Admin, Superadmin) das Profilbild direkt im jeweiligen Konto unter **`/accounts/{id}/edit`** pflegen. Beide Stellen nutzen denselben einheitlichen Ablauf:

- **Interaktiver 1:1-Bildzuschnitt direkt im Browser:** Sobald eine Bilddatei ausgewaehlt wird, oeffnet sich automatisch der barrierefreie Dialog **"Profilbild zuschneiden (1:1)"**. Dort laesst sich der Bildausschnitt per Maus, Touch oder Tastatur (Pfeiltasten) verschieben und stufenlos von **100 % bis 400 %** zoomen (Regler, Mausrad, `+`/`-`-Tasten oder Schaltflaechen). Eine dezente Kreis-Hilfslinie zeigt direkt an, welcher Bereich spaeter auf den runden Kiosk-Karten und Profil-Badges sichtbar ist.
- **Breite Formatunterstuetzung:** Unterstuetzt werden **JPEG, PNG, GIF, WebP, BMP, AVIF, ICO und SVG**. Transparenzen (z. B. bei PNG, WebP, ICO oder SVG) bleiben erhalten.
- **Automatische Verkleinerung ab 2 MB & einheitliches WebP-Format:** Auch grosse Smartphone-Fotos (ueber 2 MB, serverseitig bis 12 MB Rohdateigroesse) werden ohne Fehlermeldung automatisch auf das kompakte Quadrat-Format **`512 x 512 px`** skaliert und als **WebP-Datei (`<= 2 MB`)** gespeichert. Eine Sofort-Vorschau neben dem Dateifeld zeigt den gewaehlten Ausschnitt inklusive Dateigroesse vor dem endgueltigen Speichern; ueber **"Ausschnitt anpassen"** kann der Zuschnitt vor dem Speichern jederzeit nachjustiert werden.
- **Datenschutz & Bereinigung:** Beim Speichern entfernt der Server automatisch saemtliche Kamera-Metadaten (EXIF, GPS-Koordinaten, IPTC). Beim Ersetzen oder Entfernen eines Profilbilds werden vorherige Bilddateien (auch aeltere `.jpg`- oder `.png`-Dateien) vollstaendig vom Server geloescht.

---

## 9. Personalmobilitaet: Dauerhafte Versetzung & befristete Abordnung (`/facilities/{id}/staff/{staffId}/mobility`)

Gehoeren mindestens zwei Einrichtungen zu derselben Organisation (demselben Traeger), koennen **Traeger** (`ROLE_CARRIER` mit Schreibrecht `staff.edit`), **Regionalleitungen** (`ROLE_REGIONAL_LEAD` fuer die jeweils zugewiesenen Einrichtungen derselben Organisation), **System-Admins** und **Superadmins** aktive Mitarbeitende direkt ueber den Button **`Versetzen / Abordnen`** in `/facilities/{id}/staff` dauerhaft versetzen oder befristet abordnen. Fuer **Einrichtungsleitungen**, **Dienstplaner** und **Mitarbeitende** sowie bei eigenstaendigen Einrichtungen ohne Organisation steht diese Funktion nicht zur Verfuegung (`HTTP 403`).

Auf der Uebersichtsseite **`/facilities/{id}/staff`** erscheinen aktive und geplante Wechsel zusaetzlich als kompakte Badges direkt am Mitarbeitenden (`Abgeordnet nach <Ziel-Einrichtung> (<Start> - <Ende>)`) sowie in einer eigenen Uebersichtstabelle **"Aktive & geplante Abordnungen / Aushilfen"** mit Richtung (`Abgeordnet (ausgehend)` bzw. `Aushilfe (eingehend)`), anderer Einrichtung, Zeitraum und Status (`Aktiv` / `Geplant`).

### 9.1 Dauerhafte Versetzung zum Stichtag

Ueber das Formular **"Dauerhafte Versetzung zum Stichtag"** wechselt eine Fachkraft dauerhaft von der bisherigen Stamm-Einrichtung (Quell-Einrichtung) in eine andere Einrichtung derselben Organisation (Ziel-Einrichtung):

- **Vollstaendiger Erhalt der Historie:** Der bisherige Datensatz in der Quell-Einrichtung wird automatisch zum **Vortag des Stichtags** (`Stichtag - 1 Tag`) abgeschlossen (inklusive bereits angelegter zukuenftiger Planungsjahre der Quell-Einrichtung). Alle historischen Dienstplaene, Stempelzeiten und Jahresberichte bleiben zu **100 % unveraendert** erhalten.
- **Neuer Nachfolger-Datensatz ab Stichtag:** In der Ziel-Einrichtung wird im Planungsjahr des Stichtags ein neuer, verknuepfter Stammdatensatz mit `Eintrittsdatum = Stichtag` und optional gewaehltem **Ziel-Bereich / Gruppe** angelegt. Stammdaten wie Name, Personalnummer, Vertragsparameter, Vertragsphasen, Gleitzeitmodell, Qualifikationen, Kita-Zusatzfunktionen und Homeoffice-Freigabe werden uebernommen; einrichtungsbezogene Springer-Bereiche und alte ruhende Phasen werden bewusst nicht mitkopiert.
- **Optionale Start-Uebertraege ohne Doppelvergabe (`S2-06`):** Fuer den neuen Datensatz koennen **Resturlaub (Tage)**, **Ueberstunden-Uebertrag (Minuten, auch negativ moeglich inkl. Live-`h:mm`-Vorschau)** sowie - nur sofern fuer die Einrichtung aktiviert - **AZV-Tage** und **Regenerationstage** als optionale Startwerte mitgegeben werden. Um eine doppelte Urlaubsgewaehrung im Wechseljahr auszuschliessen, starten `Jahresurlaub` und `Zusatzurlaub` im Ziel-Datensatz des Wechseljahres standardmaessig bei `0,0` (sofern nicht ausdruecklich eigene Werte angegeben werden). Wurden im Ziel bereits zukuenftige Planungsjahre angelegt (z. B. fuer das naechste Kita-Jahr), wird der Nachfolger-Datensatz automatisch auch dort eingetragen (mit vollem frischen Anspruch fuer die naechste Abrechnungsperiode).
- **Bereinigung offener Zukunftsantraege (`S2-06`):** Bei einer dauerhaften Versetzung werden offene oder zukuenftige Abwesenheitsantraege (sowie genehmigte Abwesenheiten mit Start ab Stichtag), offene Zeitkorrektur-Antraege ab Stichtag, offene Homeoffice-Freigabeantraege und offene Diensttausch-Vorschlaege ab Stichtag in der bisherigen Quell-Einrichtung automatisch sauber storniert bzw. abgelehnt.
- **Bestaetigungsdialog & Ungespeichert-Schutz:** Das Ausfuehren der dauerhaften Versetzung wird vor dem Absenden ueber einen Bestaetigungsdialog (`<dialog class="app-dialog">`, `#confirm-permanent-transfer-dialog`) bestaetigt; ungespeicherte Eingaben in beiden Mobilitaets-Formularen werden durch `assets/ui/unsaved-changes.ts` (`data-track-unsaved`) geschuetzt.
- **Automatische Konto-Umstellung (`app_user`, `S3-11`):** Ist ein einrichtungsbezogenes Benutzerkonto verknuepft, bleiben Login-E-Mail, Kennzeichnung als fiktive Adresse, Passwort, Authenticator-App (TOTP), Wiederherstellungscodes, WebAuthn-Passkeys, Profilbild, Design-Modus, Arbeitsort-Voreinstellung, Kiosk-PIN, Berechtigungsgruppe und delegierte Rechte **ohne Unterbrechung** erhalten; lediglich alte Bereichseinschraenkungen (`allowedAreaIds`) der bisherigen Einrichtung werden automatisch bereinigt.
  - Liegt der **Stichtag heute oder in der Vergangenheit**, erfolgt die Umstellung des Kontos **sofort** atomar mit der Versetzung.
  - Liegt der **Stichtag in der Zukunft**, wird die Umstellung automatisch vorgemerkt und am/ab Stichtag durch den Aufbewahrungs-Lauf (`POST /cron/account-retention`, CLI `app:identity:process-retention` oder `/admin/system`) einzeln transaktional und idempotent durchgefuehrt.
- **Schutzregeln (`S3-11`):** Versetzungen sind ausschliesslich zwischen zwei unterschiedlichen Einrichtungen desselben Traegers moeglich. Bereits dauerhaft versetzte Datensaetze (zusaetzlich auf Datenbankebene durch einen eindeutigen Index gegen gleichzeitige Doppelversetzungen geschuetzt), Stichtage vor/auf dem Eintrittsdatum oder nach dem Austrittsdatum sowie Versetzungen bei noch aktiver Abordnung am oder nach dem Stichtag werden serverseitig abgewiesen.

### 9.2 Befristete Abordnung / Aushilfe (`von - bis`)

Fuer temporaere Vertretungen (z. B. Krankheits- oder Urlaubsvertretung in einer Schwester-Kita) legt das Formular **"Befristete Abordnung / Aushilfe (von - bis)"** eine zeitlich begrenzte Zuweisung an eine Ziel-Einrichtung (optional inkl. Ziel-Bereich / Gruppe und internem Hinweis) an:

- **Vollstaendige Stunden- & Besetzungs-Uebernahme (`S2-05`, `S3-07`):** An Abordnungstagen fliessen die in der Ziel-Einrichtung geplanten Schichten und gestempelten Arbeitszeiten automatisch in die Auswertungen der Stamm-Einrichtung ein - **ohne** Doppelzaehlung und ohne kuenstliche `-24:00`-Fehlzeiten. In der Ziel-Einrichtung zaehlen eingehende Aushilfen korrekt in der Besetzungspruefung und beim Auffuellen freier Schichten (ohne dass der Auto-Planer ihre fixierte Zeile veraendert), waehrend die Live-Wochenplan-Vorschau ohne Fehler reagiert. Im Auto-Planer der Stamm-Einrichtung werden ausgehende Fachkraefte an Abordnungstagen niemals doppelt verplant.
- **Zeitraum, Konflikt- & Ueberschneidungsschutz (`S3-07`):** Gueltig fuer aktive Mitarbeitende innerhalb ihres Beschaeftigungszeitraums (`Eintritt` bis `Austritt`). Ueberschneidende aktive Abordnungen derselben Person, identische Quell- und Ziel-Einrichtungen sowie bereits geplante Schichten in der Stamm-Einrichtung an den gewaehlten Abordnungstagen werden serverseitig (transaktional abgesichert) mit konkretem Datumshinweis verhindert.
- **Automatische Rueckkehr:** Nach Ablauf des Enddatums endet die Abordnung **vollautomatisch** - in der Stamm-Einrichtung ist die Person am Folgetag wieder regulaer planbar und die temporaere Aushilfe-Zeile in der Ziel-Einrichtung verschwindet ohne manuellen Nachbearbeitungsaufwand.
- **Vorzeitige Beendigung & Stornierung (mit `<dialog>`-Bestaetigung, `S3-07`):** In der Tabelle **"Bisherige & aktive Abordnungen"** stehen fuer aktive und geplante Eintraege zwei Aktionen bereit, jeweils abgesichert durch einen Bestaetigungsdialog (`<dialog class="app-dialog">`) mit kurzem Folgehinweis:
  - **`Vorzeitig beenden`:** Verkuerzt das Enddatum auf ein frueheres Datum zwischen Startdatum und bisherigem Enddatum (sichtbar, solange die Abordnung noch nicht am selben Tag endet).
  - **`Stornieren`:** Hebt die Abordnung vollstaendig auf; die Fachkraft ist sofort wieder vollstaendig in der Stamm-Einrichtung planbar.
  - **Bereinigung & Schutz der Ziel-Einrichtung:** Zukuenftige geplante Schichten in der Ziel-Einrichtung (Entwurf und freigegebener Stand) auf dem stornierten bzw. verkuerzten Zeitraum werden automatisch entfernt. Eine rueckwirkende Stornierung oder Verkuerzung wird blockiert, sobald in der Vergangenheit bereits geplante oder gestempelte Dienste in der Ziel-Einrichtung vorliegen.
- **Zustaendigkeitsbereich (RBAC):** `ROLE_CARRIER` (mit `staff.edit`) kann Abordnungen zwischen allen Einrichtungen des eigenen Traegers anlegen, verkuerzen oder stornieren; `ROLE_REGIONAL_LEAD` ausschliesslich zwischen Einrichtungen, die dem eigenen Regionalbereich zugeordnet sind.

---

## 10. Funktionsuebersicht (Einrichtung, Region und Organisation)

Die **Funktionsuebersicht** buendelt alle aktuell aktiv beschaeftigten Mitarbeitenden nach ihren zugewiesenen Zusatzfunktionen und ausgewaehlten System-Merkmalen - wahlweise fuer eine einzelne Einrichtung, fuer die zugewiesenen Einrichtungen einer Region oder organisationsweit ueber alle Standorte hinweg.

### 10.1 Die drei Ebenen & Zugriffsrechte

| Ebene            | URL                                  | Sichtbar / zugaenglich fuer                                                                                                                                                                             | Umfang                                                                                                                                                                                          |
| :--------------- | :----------------------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Einrichtung**  | `/facilities/{facilityId}/functions` | `Dienstplaner`, `Einrichtungsleitung`, `Regionalleitung`, `Organisation` (`ROLE_CARRIER`), `System-Admin`, `Superadmin` (jeweils mit `staff.view_planning_data` und Zugriff auf die Einrichtung)        | Aktive Mitarbeitende der gewaehlten Einrichtung. Bereichsbeschraenkte **Dienstplaner** sehen ausschliesslich Personen ihrer freigegebenen Bereiche (mit entsprechendem Hinweis in Web und PDF). |
| **Region**       | `/region/functions`                  | Ausschliesslich aktive **`Regionalleitung` (`ROLE_REGIONAL_LEAD`)** mit zugeordneter Organisation und `staff.view_planning_data` (alle uebrigen Rollen erhalten `HTTP 403 Forbidden`)                   | Alle der Regionalleitung zugewiesenen Einrichtungen (`user_regional_facilities`), inklusive Einrichtungsname je Person.                                                                         |
| **Organisation** | `/carriers/{carrierId}/functions`    | **`Organisation` (`ROLE_CARRIER`)** des eigenen Traegers, `System-Admin` und `Superadmin` (jeweils mit `staff.view_planning_data`; fremde Traeger und Einrichtungsrollen erhalten `HTTP 403 Forbidden`) | Alle Einrichtungen der gewaehlten Organisation, inklusive Einrichtungsname je Person und optionalem Einrichtungsfilter.                                                                         |

Fuer **`ROLE_MITARBEITER`** ist die Funktionsuebersicht auf allen drei Ebenen vollstaendig unsichtbar (0 Navigationslinks, keine Karte im Berichte-Hub) und liefert bei direktem Aufruf `HTTP 403 Forbidden`.

**Einstiege in der Oberflaeche:**

- **Einrichtungsebene:** Seitenleiste `Einrichtung & Personal` -> `Berichte & Jahresabschluss` (bzw. `Team-Berichte`) -> **`Funktionsuebersicht`** sowie als eigene Karte im Berichte-Hub (`/facilities/{facilityId}/reports`).
- **Regionalebene:** Seitenleiste `Regionalleitung` -> **`Funktionsuebersicht`**.
- **Organisationsebene:** Seitenleiste `Traeger-Verwaltung` -> **`Funktionsuebersicht`** sowie Button **`Funktionsuebersicht`** in der Traeger-Tabelle unter `/carriers`.

### 10.2 Mehrfachfilter, Schnellauswahl & Aufbau

- **Einrichtungsfilter (`facilities[]`, Regional- & Organisationsebene ab 2 Einrichtungen):** Ohne Einzelauswahl werden automatisch alle zugeordneten Einrichtungen beruecksichtigt. Ueber die Checkboxen sowie die Buttons **`Alle`** und **`Keine`** laesst sich die Auswahl gezielt eingrenzen (auch per Einzelparameter `?facility=<id>` aufrufbar; fremde oder nicht zugewiesene IDs werden serverseitig ignoriert).
- **Funktionsfilter (`functions[]`):** Listet alphabetisch sortiert (umlaut-sicher) alle verfuegbaren Funktionen samt aktueller Trefferzahl in Klammern auf:
  - Alle eingebauten Kita-Zusatzfunktionen (z. B. `Ersthelfer`, `Brandschutzhelfer`, `Kinderschutzfachkraft`, `Sicherheitsbeauftragte/r`, `Praxisanleitung`),
  - Alle einrichtungsspezifisch gepflegten Zusatzfunktionen aus den zugeordneten Einrichtungen,
  - Zwei System-Merkmale: **`Homeoffice / Telearbeit`** (`sys_homeoffice`) und **`Schluesselberechtigung`** (`sys_key_holder`).
  - Beim erstmaligen Aufruf ohne Filter-Uebermittlung sind alle Funktionen ausgewaehlt; mit den Schaltflaechen **`Alle`** und **`Keine`** lassen sich saemtliche Checkboxen mit einem Klick aktivieren oder loeschen. Ein bewusst geleerter Filter (`filter_submitted=1` ohne ausgewaehlte Funktionen) zeigt den eindeutigen Hinweis **`Keine Funktion ausgewaehlt`**.
- **Uebersichtliche Gruppierung:** Jede ausgewaehlte Funktion erscheint als eigene Ueberschrift mit Anzahl-Badge. Darunter stehen ausschliesslich am aktuellen Stichtag aktiv beschaeftigte Mitarbeitende (`isEmployedAndActiveOnDate`) alphabetisch sortiert mit **vollem Namen**, auf Regional- und Organisationsebene zusaetzlich mit dem **Einrichtungsnamen**, sowie - falls gepflegt - dem **Gueltigkeits-/Ablaufdatum** (`Gueltig bis TT.MM.JJJJ`) inklusive Warn-Badge **`Abgelaufen`** oder **`Laeuft bald ab`**.
- **Optionaler Schalter `"Profilbild anzeigen"` (`show_photos=1`):** Standardmaessig ausgeschaltet (datensparsame Darstellung). Ist der Schalter aktiviert, werden gespeicherte Profilbilder der verknuepften aktiven Benutzerkonten eingeblendet; Konten ohne Profilbild zeigen einen kompakten 2-Buchstaben-Initialen-Avatar. Die Auswahl gilt identisch fuer Web, Browser-Druck und PDF-Export.

### 10.3 Drucken & PDF-Export

- **Drucken (`@media print`):** Ueber den Button **`Drucken`** startet der helle DIN-A4-Hochformat-Druck ohne Seitenleiste, Topbar oder Filterformular (2-spaltiges Kartenraster mit `break-inside: avoid` je Gruppe und Eintrag, inkl. Logos gemaess zentraler Links-/Rechts-Platzierung).
- **Als PDF speichern (Dompdf):** Ueber **`Als PDF speichern`** wird direkt die serverseitige DIN-A4-Hochformat-PDF-Datei heruntergeladen (`Content-Disposition: attachment`). Aktive Funktions-, Einrichtungs- und Profilbild-Filter sowie die hinterlegten Organisations-/Einrichtungs-Logos werden automatisch uebernommen (Details siehe [Kapitel 06](06-berichte-zeiterfassung-und-jahreswechsel.md#5-din-a4-drucktipps--serverseitiger-pdf-export)).

---

**Zurueck:** [02 - Administration & Systemwartung](02-admin-traeger-und-einrichtungen.md) | **Weiter:** [04 - Dienstplanung & Automatisierung](04-dienstplanung-und-automatisierung.md)
