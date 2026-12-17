# 04 - Dienstplanung, Tagesereignisse, Vorlagen & Auto-Scheduler

Dieses Kapitel erklaert die taegliche Dienstplanung in der interaktiven Wochen-Planungsmatrix sowie alle Automatisierungs-Werkzeuge - von Schichttypen und Besetzungsampeln ueber den Auto-Scheduler bis zum Diensttausch und "Fertigstellen & Senden".

---

## 1. Die Wochen-Planungsmatrix (`/facilities/{facilityId}/schedule/{year}/{week}`)

Die Planungsmatrix zeigt alle aktiven Mitarbeitenden (gruppiert nach Bereichen) fuer eine Kalenderwoche von **Montag bis Freitag** inklusive Einrichtungs-Tageshinweisen (z. B. `Feiertag`, `Frei`, `Schliesstag`).

### Fortlaufende Mehrjahresplanung & nahtlose Jahresgrenzen-Navigation

Die Wochenplanung ist **nicht** auf ein einzelnes Planungsjahr gesperrt:

- **Aktuelle Startwoche als Standard:** Der Einstieg ueber `/facilities/{facilityId}/schedule` oeffnet automatisch die aktuelle Kalenderwoche (laut Systemuhr, alternativ gezielt ueber `?year=JJJJ&week=KW`).
- **Nahtloser Jahresuebergang ueber Pfeil-Buttons:** Ein Klick auf **"Naechste Woche"** in der letzten ISO-Kalenderwoche eines Jahres (z. B. `KW 53/2026` bzw. `KW 52/2025`) springt direkt nach **`KW 01/2027`** (bzw. `KW 01/2026`). Ebenso fuehrt **"Vorherige Woche"** von `KW 01/2027` nahtlos zurueck in die letzte ISO-Woche von `2026` (52- und 53-Wochen-Jahre nach ISO 8601 werden exakt beruecksichtigt).
- **Direkte Jahres- und KW-Auswahl:** Neben dem Kalenderwochen-Dropdown steht ein eigener **Jahres-Wahlschalter** (`Jahr`) bereit, mit dem Planerinnen jederzeit direkt zwischen vergangenen, laufenden und zukuenftigen Jahren (z. B. `2025`, `2026`, `2027`) wechseln koennen - ohne Einstellungen zu aendern und ohne Zugriff auf vorherige Jahre zu verlieren.
- **Automatische Personal-Uebernahme & durchgaengige Salden:** Beim erstmaligen Planen in einem neuen Jahr (z. B. Januar `2027` bereits im Dezember `2026`) wird die aktive Mitarbeiterliste automatisch uebernommen, sodass sofort geplant und gespeichert werden kann, waehrend die Daten aus `2026` vollstaendig erhalten bleiben. Bei einem unterjaehrigen **Jahresabschluss-Stichtag** wie dem Kita-Jahr (`31.07.`, Zeitraum `01.08. - 31.07.`) rollen laufende Salden (`Ueberstunden`, `Urlaub`, `AZV`, `RT` sowie Jahreszaehler) nahtlos ueber den Jahreswechsel Dezember -> Januar weiter und starten erst am Stichtag der neuen Periode neu.
- **Sowohl im Datenbank- als auch im Datei-/ZIP-Modus:** In beiden Speichermodi koennen mehrere Jahre parallel gepflegt werden; im Datei-/ZIP-Modus werden alle in der Sitzung bearbeiteten Jahre gemeinsam in einer abwaertskompatiblen `.zip`-Arbeitsdatei gesichert und beim naechsten Upload wieder vollstaendig hergestellt.

### Detailgrade & Keyword-Farben (`/facilities/{id}/settings`)

- **Detailgrad 1 bis 6:** Steuert, wie viele Zusatzspalten (z. B. Pausen, Tages-Ist, Wochen-Soll, laufende Konten) eingeblendet werden. Sensible Konten und Detailgrade 4-6 stehen nur Rollen mit `schedule.view_sensitive` zur Verfuegung.
- **Keyword-Farben:** Unter `/facilities/{id}/settings` kannst du Farbgruppen fuer Begriffe wie `Urlaub`, `Krank`, `Fortbildung`, `Frei`, `MPA` oder eigene Schluesselwoerter anpassen. Die Matrix faerbt entsprechende Zellen automatisch ein.

### 3+ Zeitbloecke pro Tag & automatische Pausenberechnung

Standardmaessig bietet jeder Tag zwei direkte Zeitbloecke (`Block 1` und `Block 2`, z. B. `07:30-12:00` und `13:00-16:00`). Werden an einem Tag **drei oder mehr getrennte Zeitbloecke** benoetigt (z. B. Fruehdienst, Mittagseinsatz und abendlicher Elternabend), lassen sich im **Tagesdetails-Dialog** beliebig weitere Zeitbloecke ergaenzen.

- Das System berechnet die gesetzliche Pause automatisch nach **ArbZG** (Erwachsene) bzw. **JArbSchG** (Jugendliche unter 18).
- Liegt zwischen zwei Arbeitsbloecken eine Luecke von mindestens **14,5 Minuten** (`870` Sekunden), wird diese automatisch als Pause angerechnet.
- Die einrichtungsweite **Pausen-Variante** (stufenweiser Abzug vs. voller Abzug ab Schwellenwert) wird unter `/facilities/{id}/settings` festgelegt.

### Mehrfach-Notizen mit `|`-Trennzeichen

Im Notizfeld eines Tages kannst du mehrere Angaben sauber mit dem Trennzeichen `|` kombinieren - zum Beispiel:

- `W1 | Urlaub` oder `Urlaub 0,5 | DB`
- `MPA | DB | Jour-Fixe`
- `08:00-14:30` zusammen mit `ohne Pause` (oder Kurzform `oP`)

Das System wertet alle durch `|` getrennten Bausteine einzeln aus:

- **Bezahlte Abwesenheiten & Teilabwesenheiten:** `Urlaub` (`U`), `AZV`, `Regenerationstag` (`RT`), `Bildungsurlaub` (`BU`), `Fortbildung` (`Fobi`), `Homeoffice` (`HO`), `Krank` (`K`), `Krank mit Attest` (`KA`), `Karenztag` (`KO`), `Kindkrank` (`KK`) sowie anteilig `0,25`, `0,5` und `0,75`.
- **Soll-reduzierende Tage:** `Frei`, `Schule` (`S`).
- **Ueberstundenabbau (0h ohne Soll-Reduktion):** `Mehrzeit`, `Ueberstunden` (`UeS`).
- **Pausenbefreiung:** `ohne Pause` (`oP`) hebt den automatischen Pausenabzug fuer diesen Tag auf.
- **Reine Infotexte:** `DB` (Dienstberatung), `MPA`, `Team-Meeting`, `Elterngespraech`, `Jour-Fixe`, `Schluessel` usw. veraendern die Zeitberechnung nicht.
- **Prioritaet bei Kombinationen:** Eine volle bezahlte Abwesenheit hat Vorrang vor Teilabwesenheiten, diese vor `Frei`/`Schule`, diese vor `Mehrzeit` und reinen Infotexten.
- **Datenschutzmaskierung:** Sensible Krankheits-Eintraege (`Krank`, `KA`, `KK`, `KO`, `Fehlt unentschuldigt`) werden fuer Kolleginnen im freigegebenen Wochenplan automatisch neutral maskiert.

### Tagesdetails-Dialog & strukturierte Tagesereignisse

Ein Klick auf die **Tagesdetails** einer Zelle oeffnet einen uebersichtlichen `<dialog>`-Dialog:

- **Weitere Zeitbloecke (Block 3+)** hinzufuegen oder entfernen.
- **Manuelle Pausenkorrektur** (+/- Minuten) fuer begruendete Ausnahmen erfassen.
- **Strukturierte Tagesereignisse** eintragen, z. B.:
  - `Springen / Aushelfen` mit Auswahl des **Zielbereichs** (erscheint im Bereichsplan sowohl im Stammbereich als Abgang als auch im Zielbereich als Verstaerkung).
  - `MPA` (Mittelbare paedagogische Arbeit), `Homeoffice`, `Elterngespraech`, `Fortbildung`, `Dienstberatung`.
- **Selbst-Eintragung fuer Mitarbeitende (`/facilities/{facilityId}/schedule/my-events`):** Fuer Tagesereignis-Vorlagen, die die Leitung unter `/facilities/{facilityId}/automation` zur Selbst-Eintragung freigibt (z. B. `Elterngespraech` oder spontanes `Aushelfen / Springen`), koennen Mitarbeitende ihre eigenen Termine direkt eintragen.

### Live-Restzeit & Live-Besetzungsampel

Waehrend du Zeiten oder Notizen in der Matrix bearbeitest, aktualisiert das System die Zahlen **live** (ohne die Seite neu zu laden):

- **Live-Restzeit je Mitarbeiter:** Zeigt sofort das aktuelle Wochen-Ist, das Wochen-Soll, die noch offenen bzw. ueberzaehligen Minuten sowie die Auswirkungen auf Urlaubs-, AZV- und RT-Konten.
- **Live-Besetzungsampel je Tag:** Prueft alle aktiven Besetzungsregeln (Zeitfenster, Bereich, Mindestanzahl Personen, Mindestanzahl Fachkraefte) und zeigt pro Tag einen klaren Ampelstatus (**Gruen** = voll besetzt, **Gelb** = Warnung/Knapp, **Rot** = Unterdeckung inkl. exaktem fehlendem Zeitfenster).

---

## 2. Automatisierungs-Hub (`/facilities/{facilityId}/automation`)

Im Automatisierungs-Hub konfigurierst du einmalig die Spielregeln deiner Einrichtung:

1. **Schichttypen:** Definiere wiederkehrende Dienste wie Fruehdienst (`FD`), Mitteldienst (`MD`), Spaetdienst (`SD`) oder Spaetschicht (`SS`) mit Start-/Endzeit und Standard-Kurzbezeichnung (Standard-Vorgaben lassen sich jederzeit wiederherstellen).
2. **Besetzungsregeln:** Lege fest, wie viele Personen und Fachkraefte in welchen Zeitfenstern (z. B. Frueh-Randzeit `07:00-08:00`, Kernzeit `08:00-14:00`, Spaet-Randzeit `15:00-17:00`) pro Bereich oder fuer das gesamte Haus anwesend sein muessen.
3. **Wochenvorlagen:** Speichere eine bewaehrte Kalenderwoche als Vorlage und wende sie spaeter per Klick auf neue Wochen an (mit waehlbarem Konfliktmodus: bestehende Eintraege behalten oder ueberschreiben).
4. **Wiederkehrende Muster:** Hinterlege regelmaessige Einzel-Termine (z. B. woechentliche Dienstberatung oder fester MPA-Slot).
5. **Rollende Dienste (Rotationen):** Rotiere wiederkehrende Dienste wie Frueh-/Spaetdienst automatisch ueber ein Team im Wochenrhythmus.
6. **Tagesereignis-Vorlagen:** Verwalte die auswaehlbaren Ereignistypen, aktiviere/deaktiviere sie und gib gezielt einzelne Typen fuer die Selbst-Eintragung der Mitarbeitenden frei.
7. **Fairness-Richtlinie & Mitarbeiter-Planungsprofile:**
   - Globale Fairness-Regeln (z. B. Zuordnung von Frueh-/Spaetdienst-Typen, Ausgleich von Freitags-Spaetdiensten).
   - Individuelle **Planungsprofile je Mitarbeiter**: fruehester Arbeitsbeginn, spaetestes Arbeitsende, erlaubte Schichttypen sowie **Monatslimits** (z. B. maximal 4 Fruehdienste oder maximal 3 Spaetdienste pro Monat).

---

## 3. Auto-Scheduler & 1-Klick "Rest automatisch ergaenzen"

### Mehrwochen-Auto-Scheduler (`/facilities/{facilityId}/automation/auto-schedule`)

Der Auto-Scheduler erstellt auf Knopfdruck einen vollstaendigen Dienstplan-Entwurf fuer eine einzelne Woche oder einen ganzen Wochenbereich (z. B. KW 10 bis KW 14):

1. Waehle Start- und End-Kalenderwoche sowie den Konfliktmodus (vorhandene Eintraege schuetzen oder neu verteilen).
2. Klicke auf **"Entwurf erzeugen"**. Der Solver beruecksichtigt Vertragsphasen, individuelle Tagesstunden, Nicht-Einrichtungstage (`Frei`/`IT-Tag`), Urlaube/Abwesenheiten, Besetzungsregeln, Qualifikationen, Fairness-Historie (inkl. Freitags-Spaetdienste) und Monatslimits.
3. Pruefe den Entwurf inklusive Diagnose-Hinweisen (z. B. verbleibende Besetzungsluecken oder erreichte Monatslimits).
4. Klicke auf **"Entwurf uebernehmen"**, um die Dienste in den produktiven Plan zu schreiben, oder auf **"Verwerfen"**, um nichts zu aendern.

### 1-Klick "Rest automatisch ergaenzen" (direkt in der Wochenmatrix)

Wenn du wichtige Eckpunkte (Urlaube, feste Frueh-/Spaetdienste, Termine) bereits manuell in der Woche eingetragen hast, klicke direkt in der Planungsmatrix auf **"Rest automatisch ergaenzen"**:

- Alle bereits gesetzten Schichten, Abwesenheiten und Tagesnotizen bleiben **100 % unveraendert**.
- Das System fuellt ausschliesslich die noch offenen Tage und Besetzungsluecken der aktuellen Woche regelkonform auf.
- Anschliessend pruefst du das Ergebnis in der Matrix und speicherst den Plan.

---

## 4. Diensttausch ("Tauschen"), "Zeit anpassen" & "Fertigstellen & Senden"

### Diensttausch und Zeitanpassung (`/facilities/{facilityId}/schedule/changes`)

Im Datenbank-Modus stehen Mitarbeitenden direkt im Wochenplan zwei Aktions-Buttons zur Verfuegung:

- **"Tauschen" (Diensttausch):**
  1. Mitarbeitende waehlen den eigenen Dienst und die gewuenschte Tauschpartnerin / den Tauschpartner aus.
  2. Die angefragte Person erhaelt eine Meldung in der Benachrichtigungs-Glocke (und optional per E-Mail) und kann den Tausch unter `/facilities/{facilityId}/schedule/changes` **annehmen** oder **ablehnen**.
  3. Erst nach Partner-Zustimmung landet der Vorgang bei Einrichtungsleitung bzw. Planer zur finalen **Freigabe**. Dabei prueft das System sofort, ob durch den Tausch eine Besetzungsregel verletzt wuerde, und zeigt ggf. eine deutliche Warnung an.
  4. Mit der Freigabe werden beide Schichten automatisch im Wochenplan aktualisiert.
- **"Zeit anpassen" / Krankheitsvertretung / Schichtverlaengerung:**
  - Mitarbeitende koennen eine konkrete Aenderung ihrer geplanten Dienstzeit beantragen (z. B. 30 Minuten frueher beginnen und enden).
  - Leitung oder Planer pruefen die Besetzungs-Auswirkung und genehmigen oder lehnen mit Begruendung ab.

### "Fertigstellen & Senden"

Sobald eine Kalenderwoche vollstaendig geplant und gespeichert ist, klicke in der Wochenmatrix auf **"Fertigstellen & Senden"**:

- Alle betroffenen Mitarbeitenden erhalten automatisch eine Benachrichtigung in ihrer In-App-Glocke (`/notifications`) mit direktem Link auf die freigegebene Woche.
- Bei aktivem E-Mail-Ausgang, aktiviertem Ausloeser `schedule_publish` und individuellem Mail-Opt-In des Mitarbeitenden wird zusaetzlich eine E-Mail-Benachrichtigung versendet.

---

**Zurueck:** [03 - Stammdaten & Arbeitszeitmodelle](03-stammdaten-und-arbeitszeitmodelle.md) | **Weiter:** [05 - Stempeluhr, Kiosk & Antraege](05-stempeluhr-kiosk-und-antraege.md)
