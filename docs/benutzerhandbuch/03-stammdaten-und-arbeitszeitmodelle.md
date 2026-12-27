# 03 - Stammdaten, Bereiche, Qualifikationen & Arbeitszeitmodelle

Dieses Kapitel richtet sich an **Einrichtungsleitungen**, **Dienstplaner** (sofern entsprechend berechtigt) und **Traeger**. Eine saubere Pflege von Bereichen, Qualifikationen und Arbeitszeitmodellen ist die Grundlage fuer korrekte Soll-/Ist-Salden, automatische Pausenberechnung, Besetzungsampeln und den Auto-Scheduler.

---

## 1. Bereiche / Etagen verwalten (`/facilities/{id}/settings`)

Bereiche strukturieren deine Einrichtung - zum Beispiel `Krippe`, `Elementar`, `Hort`, `Etage 1`, `Kueche` oder `Leitung`.

Unter `/facilities/{id}/settings` im Abschnitt **"Bereiche / Etagen"** kannst du:

- **Neue Bereiche anlegen** (Name frei waehlbar).
- **Bestehende Bereiche umbenennen** (alle zugeordneten Mitarbeitenden und Besetzungsregeln uebernehmen den neuen Namen automatisch).
- **Reihenfolge anpassen:** Die Reihenfolge bestimmt die Gruppierung in der Wochen-Planungsmatrix und im gedruckten Bereichs-/Etagenplan.
- **Bereiche loeschen:** Nicht mehr benoetigte Bereiche lassen sich entfernen; dort zugeordnete Mitarbeitende werden dabei sauber auf "Ohne Bereich" umgestellt.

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
- **Anzeigereihenfolge aendern:** Bestimmt die Reihenfolge in der Planungsmatrix und in Listen.
- **Aktiv / Inaktiv schalten:** Ausgeschiedene oder pausierte Personen koennen auf inaktiv gesetzt werden, ohne historische Wochenplaene zu verlieren.
- **Dauerhaft loeschen:** Nur fuer Einrichtungsleitung, Admin, Superadmin oder ausdruecklich berechtigte Traeger moeglich - fuer Dienstplaner immer gesperrt.

### Basisdaten & Startsalden

Fuer jeden Mitarbeitenden pflegst du:

- **Anzeigename** (erscheint im Dienstplan und auf Berichten), optionaler **oeffentlicher Anzeigename / Plan-Kuerzel** (z. B. `"Anna M."` oder `"AM"` fuer den Datenschutz im Team-Dienstplan) und optionale **Personalnummer** (auch nutzbar fuer fiktive Traeger-Login-Adressen).
- **Stammbereich / Etage** (fuer Gruppierung, Besetzungsregeln und Bereichsplan) sowie optionale zusaetzliche Einsatzbereiche (Springer).
- **Startwerte fuer das Planungsjahr:** Ueberstunden-Startsaldo (in Minuten, positiv oder negativ), Jahresurlaubsanspruch (Tage) inkl. Resturlaub aus dem Vorjahr, AZV-Tage und Regenerationstage (RT). Diese Werte werden beim [Jahreswechsel](06-berichte-zeiterfassung-und-jahreswechsel.md) automatisch fuer das Folgejahr uebernommen.

### Gefuehrter Modus (4-Schritte-Onboarding-Wizard) beim Anlegen (`/facilities/{id}/staff/new`)

Beim Anlegen eines neuen Mitarbeitenden startet das Formular standardmaessig im **Gefuehrten Modus** (`Gefuehrter Modus`). Kurze Ja/Nein-Fragen in Klartext blenden ausschliesslich die jeweils benoetigten Detailfelder ein; saemtliche Felder bleiben dabei in einem einzigen Formular gebuendelt, sodass zu jedem Zeitpunkt verlustfrei umgeschaltet werden kann.

- **1-Klick-Umschaltung auf Expertenansicht:** Ueber den Umschalter oben rechts (`Gefuehrter Modus` | `Alle Felder (Expertenansicht)`) wechselst du jederzeit ohne Datenverlust zwischen der schrittweisen Fuehrung und der gewohnten Vollansicht aller Formularfelder. Beim Zurueckwechseln uebernimmt der gefuehrte Modus automatisch deine eingestellten Werte (z. B. Gleitzeit-Modus, Homeoffice, Nicht-Einrichtungstage, angelegte Vertragsphasen oder Kita-Zusatzfunktionen).
- **Schritt 1 - Wer ist die Person?**
  - Erfasst die Pflicht- und Kerndaten: **Name**, **Oeffentlicher Anzeigename / Plan-Kuerzel** (mit `(i)`-Datenschutzbeispiel fuer die Kita), **Hauptbereich / Etage** und **Eintrittsdatum (optional)**.
  - Optionale Felder (**Personalnummer**, **Springer-Bereiche**, **Austrittsdatum**, **Aktiv-Status**) liegen platzsparend im ausklappbaren Bereich **"Weitere Stammdaten (optional: Personalnummer, Springer-Bereiche, Austritt, Aktiv-Status)"** (oeffnet sich automatisch, sobald eines dieser Felder befuellt ist).
- **Schritt 2 - Wie arbeitet die Person?**
  - Pflichtangaben **Wochenarbeitstage (1 bis 5)** und **Wochenstunden (1 bis 60)** sowie vier klartextliche Entscheidungsfragen (mit `(i)`-Kita-Praxisbeispielen und `"Auswirkung:"`-Hinweis):
    1. **Gleichmaessige Tagesstunden vs. Vertragsphasen** (`"Arbeitet die Person an allen Arbeitstagen gleich viele Stunden?"`): `"Ja, gleichmaessig (Standard)"` oder `"Nein, individuelle Tage oder Phasen"` (blendet zeitlich befristete Vertragsphasen und ungleichmaessige Tagesstunden ein).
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
  - **Live-Zusammenfassung vor dem Speichern:** Fasst acht Eckdaten (bzw. neun bei sichtbarem Login-Konto-Abschnitt) live zusammen (**Name & Kuerzel**, **Hauptbereich & Eintritt**, **Vertrag**, **Arbeitszeitmodell**, **Nicht-Einrichtungstage**, **Qualifikation & Fachkraft**, **Kita-Zusatzfunktionen**, **Urlaub & Startsalden**, sowie optional **Login-Konto**), sodass du alle Angaben vor dem Klick auf **"Mitarbeiter speichern"** pruefen oder per Klick auf den jeweiligen Schritt direkt korrigieren kannst.
- **Automatische Fehler-Navigation:** Bei fehlenden Pflichtangaben springt der Wizard mit inline eingeblendetem Fehlerhinweis direkt zum betroffenen Schritt und klappt umschliessende Expertenbereiche automatisch auf. Das gilt ebenso nach einer serverseitigen Validierungsmeldung.

### Harmonisiertes Reiter-Layout beim Bearbeiten (`/facilities/{id}/staff/{staffId}/edit`)

Beim Bearbeiten bestehender Mitarbeitender steht oben im Seitenkopf neben **`Zurueck zur Liste`** der direkte Sprung-Button **`Regeln im Regel-Studio oeffnen`** (`GET /facilities/{facilityId}/automation?staff={staffId}#regel-studio`). Dieser oeffnet das zentrale **Regel-Studio** und hebt die zugehoerige Mitarbeiterkarte direkt hervor - so werden persoenliche Planungsregeln, Regelvorlagen und flexible rollierende Zeitraeume ausschliesslich an einer zentralen Stelle ohne doppelte Pflege verwaltet (siehe [Kapitel 04 - Zentrales Regel-Studio](04-dienstplanung-und-automatisierung.md#21-zentrales-regel-studio-phase-24c---einrichtungs---mitarbeiterregeln-auf-einen-blick)).

Alle Stammdaten-Angaben sind in **vier uebersichtliche In-Page-Reiter (Sub-Tabs)** mit gemeinsamen `"Auswirkung:"`-Beschreibungen, laienverstaendlichen **`(i)`-Kita-Beispielen** und einer gemeinsamen Speicherleiste (`"Speichert alle Aenderungen ueber alle vier Mitarbeiter-Reiter gemeinsam."`) gegliedert:

1. **`Stammdaten & Arbeitsschutz`:** Name, oeffentlicher Anzeigename / Plan-Kuerzel (`(i)`), Hauptbereich / Etage, Aktiv-Status, vertrauliches Geburtsdatum (`(i)`, ArbZG/JArbSchG) und Jugendschutz-Fallback; einklappbar darunter **"Weitere Stammdaten, Springer-Bereiche & Fristen (optional)"** (Personalnummer, Springer-Bereiche, Befristung, Probezeit).
2. **`Vertrag & Arbeitsmodell`:** Basis-Vertrag (Wochenarbeitstage, Wochenstunden), **3-Stufen-Gleitzeitmodell** (`(i)`) inkl. Hybrid-Bausteinen, **Homeoffice / Telearbeit erlaubt** sowie **Flexible 3-/4-Tage-Woche & Externe Arbeitstage** (`(i)`).
3. **`Qualifikationen & Funktionen`** (mit Zaehler-Badge fuer die Summe der zugeordneten Qualifikationen und Kita-Zusatzfunktionen): Mehrfach-Qualifikationen (`(i)`), Fachkraft-Status (`(i)`), Schluesselberechtigung sowie Kita-Zusatzfunktionen inkl. Ablaufdatum (`(i)`).
4. **`Urlaub, Salden & Phasen`:** Ein-/Austrittsdatum, anteiliger Urlaubsrechner, Jahresurlaub, vertraulicher Zusatzurlaub, Resturlaub Vorjahr, Ueberstunden-Uebertrag, AZV- und RT-Tage (`(i)`), sowie einklappbare Bereiche fuer **"Zeitlich befristete Vertragsphasen & Tagesstunden-Verteilung (N)"** (`(i)`) und (vertraulich) **"Ruhende Phasen (Elternzeit, Mutterschutz, Beschaeftigungsverbot) (N)"**.

Tritt beim Speichern ein Validierungsfehler auf, oeffnet die Anwendung automatisch den jeweils zugehoerigen Reiter.

---

## 4. Zeitraumbezogene Vertragsphasen (`von - bis`)

In der Praxis aendert sich die Wochenarbeitszeit haeufig mitten im Jahr (z. B. Aufstockung von 30 auf 39 Stunden zum 01.07. oder befristete Stundenreduzierung). Statt den Grundvertrag zu ueberschreiben und damit Rueckrechnungen zu verfaelschen, legst du **Vertragsphasen mit Start- und Enddatum (`von - bis`)** an:

- Jede Phase definiert fuer ihren Gueltigkeitszeitraum die **Wochenstunden**, die **Arbeitstage pro Woche** sowie das **Tagesverteilungs-Modell**.
- Wochenplaene, Live-Restzeit, monatliche Zeiterfassung und der Auto-Scheduler loesen fuer jede einzelne Kalenderwoche automatisch die exakt gueltige Vertragsphase auf.
- Bei einem Phasenwechsel innerhalb einer Woche wird die Sollzeit tagesgenau berechnet.

---

## 5. Ungleichmaessige Tagesstunden & flexible 3-/4-Tage-Woche

Viele Teilzeitkraefte arbeiten nicht jeden Tag gleich lang. Das System bildet deshalb sowohl gleichmaessige als auch individuelle Tagesmodelle exakt ab:

### Ungleichmaessige Tagesstunden (z. B. 4x 6h + 1x 8h)

Du kannst sowohl direkt im **Standard-Profil des Mitarbeitenden** (beim Anlegen in Schritt 2 und beim Bearbeiten im Reiter **`Vertrag & Arbeitsmodell`** unter **`Tagessoll je Wochentag (Standard-Verteilung)`**) als auch zeitlich befristet in einzelnen Vertragsphasen waehlen zwischen:

- **Gleichmaessige Verteilung (`Gleichmaessig auf Arbeitstage`, Standard):** Die Wochenstunden werden gleichmaessig auf die vereinbarten Arbeitstage verteilt (z. B. 35 h / 5 Tage = 7:00 h pro Tag).
- **Individuelle Tagesstunden (`Individuelles Tagessoll je Wochentag`, Mo-Fr):** Hinterlege fuer jeden Wochentag (`Mo` bis `Fr`) das exakte Netto-Tagessoll in Stunden (z. B. Mo-Do je `6,0`, Fr `8,0` = `32,0` Wochenstunden). Eine Live-Summe direkt unter den Eingabefeldern meldet sofort, ob die Verteilung zu den Wochenstunden passt (`Summe: 32,00 / 32,00 h (passt genau)`) oder eine Abweichung vorliegt (`Abweichung: +X,XX h`).

Regeln fuer das Standard-Wochentags-Soll-Profil:

- **Gueltigkeit & Vorrang:** Das Profil gilt fuer alle Kalenderwochen, in denen keine befristete Vertragsphase (`von - bis`) eine eigene Tagesverteilung vorgibt.
- **Validierung:** Pro Wochentag sind Werte von `0,0` bis `12,0` Stunden erlaubt; die Summe der angegebenen Wochentagsstunden muss den vertraglichen Wochenstunden entsprechen (Toleranz `0,05 h`).
- **Direkte Wirkung in Dienstplanung & Auto-Dauer:** Das jeweilige Tagessoll steuert nicht nur bezahlte Abwesenheiten (Urlaub, Krankheit) und die Wochen-Sollberechnung, sondern auch die **Auto-Dauer** im Wochenplan (automatisches Ergaenzen von Start- oder Endzeit inkl. gesetzlicher Pflichtpause nach ArbZG/JArbSchG, siehe [Kapitel 04](04-dienstplanung-und-automatisierung.md)). Wochenendtage (`Sa/So`) erhoehen das Soll nicht, sofern dort kein explizites individuelles Tagessoll `> 0` hinterlegt ist.
- **Speicherung & Export:** Die Einstellungen werden im verschluesselten erweiterten Mitarbeiterprofil (`extended_profile_json`) gespeichert und im AES-256-ZIP-Datenexport vollstaendig mitgesichert.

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
- **Optionale Start-Uebertraege:** Fuer den neuen Datensatz koennen **Resturlaub (Tage)**, **Ueberstunden-Uebertrag (Minuten, auch negativ moeglich)**, **AZV-Tage** und **Regenerationstage** als optionale Startwerte mitgegeben werden (Standard: `0`).
- **Automatische Konto-Umstellung (`app_user`):** Ist ein einrichtungsbezogenes Benutzerkonto verknuepft, bleiben Login-E-Mail, Kennzeichnung als fiktive Adresse, Passwort, Authenticator-App (TOTP), Wiederherstellungscodes, WebAuthn-Passkeys, Profilbild, Design-Modus, Arbeitsort-Voreinstellung, Kiosk-PIN, Berechtigungsgruppe und delegierte Rechte **ohne Unterbrechung** erhalten; lediglich alte Bereichseinschraenkungen (`allowedAreaIds`) der bisherigen Einrichtung werden automatisch bereinigt.
  - Liegt der **Stichtag heute oder in der Vergangenheit**, erfolgt die Umstellung des Kontos **sofort** atomar mit der Versetzung.
  - Liegt der **Stichtag in der Zukunft**, wird die Umstellung automatisch vorgemerkt und am/ab Stichtag durch den Aufbewahrungs-Lauf (`POST /cron/account-retention`, CLI `app:identity:process-retention` oder `/admin/system`) durchgefuehrt.
- **Schutzregeln:** Versetzungen sind ausschliesslich zwischen zwei unterschiedlichen Einrichtungen desselben Traegers moeglich. Bereits dauerhaft versetzte Datensaetze, Stichtage vor/auf dem Eintrittsdatum oder nach dem Austrittsdatum sowie Versetzungen bei noch aktiver Abordnung am oder nach dem Stichtag werden serverseitig abgewiesen.

### 9.2 Befristete Abordnung / Aushilfe (`von - bis`)

Fuer temporaere Vertretungen (z. B. Krankheits- oder Urlaubsvertretung in einer Schwester-Kita) legt das Formular **"Befristete Abordnung / Aushilfe (von - bis)"** eine zeitlich begrenzte Zuweisung an eine Ziel-Einrichtung (optional inkl. Ziel-Bereich / Gruppe und internem Hinweis) an:

- **Zeitraum & Ueberschneidungsschutz:** Gueltig fuer aktive Mitarbeitende innerhalb ihres Beschaeftigungszeitraums (`Eintritt` bis `Austritt`). Ueberschneidende aktive Abordnungen derselben Person sowie identische Quell- und Ziel-Einrichtungen werden automatisch verhindert.
- **Automatische Rueckkehr:** Nach Ablauf des Enddatums endet die Abordnung **vollautomatisch** - in der Stamm-Einrichtung ist die Person am Folgetag wieder regulaer planbar und die temporaere Aushilfe-Zeile in der Ziel-Einrichtung verschwindet ohne manuellen Nachbearbeitungsaufwand.
- **Vorzeitige Beendigung & Stornierung:** In der Tabelle **"Bisherige & aktive Abordnungen"** stehen fuer aktive und geplante Eintraege zwei Aktionen bereit:
  - **`Vorzeitig beenden`:** Verkuerzt das Enddatum auf ein frueheres Datum zwischen Startdatum und bisherigem Enddatum (sichtbar, solange die Abordnung noch nicht am selben Tag endet).
  - **`Stornieren`:** Hebt die Abordnung vollstaendig auf; die Fachkraft ist sofort wieder vollstaendig in der Stamm-Einrichtung planbar.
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
