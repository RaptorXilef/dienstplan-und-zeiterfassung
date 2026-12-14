# Fachlogik & Rechenkern (Excel-Migration)

Alle Berechnungen liegen als reines PHP ohne Framework- oder Doctrine-Abhaengigkeiten im Domain-Kern (`src/SharedKernel/Domain/`, `src/ShiftPlanning/Domain/`). Zeiten werden intern als ganze Minuten (Integer) bzw. exakte Value Objects verwaltet, um Rundungsfehler zu vermeiden.

## 1. Einrichtungsdaten & Globale Einstellungen

- **Planungsjahr:** z. B. 2026 / 2027 (Kalenderwochen 1 bis 52 bzw. 53; Montag bis Freitag).
- **Einrichtungstyp:** `Hort`, `Kindertagesstaette`, `Schule`.
- **Einrichtungsname**, optionaler **Traeger** und optionale **Bereiche / Etagen / Gruppen** (Erweiterung gegenueber Excel fuer gefilterte Ansichten).
- **Speichermodus pro Einrichtung:** `database` oder `file_zip`.
- **Pausen-Berechnungsmodus:**
  - `Variante 1` (`MinuteExact`): Minutengenaue Pausenberechnung (anhand der Arbeitszeit-Schwellen).
  - `Variante 2` (`FullDeduction`): Gesamtabzug nach Stufenmodell.
- **Keyword-Farbgruppen:** Konfigurierbare Schluesselwoerter fuer farbige Hervorhebung in der Tagesnotiz-Zeile (z. B. Urlaub, Krank, Fortbildung, Schule, Frei).
- **Anzeige- & Druck-Detailgrad:** 6 stufenweise Detailgrade (von reinen Dienstzeiten bis hin zu vollstaendigen Leitungsdaten inkl. Krankheits- und Bildungsurlaubszaehlern, rollengefiltert).
- **Optionale Erweiterungen (nur DB-Modus):** Stempeluhr (`timeTrackingEnabled`), Mehrzeit-Berechnungsquelle (`Schedule` Standard vs. `TrackedTime`), automatische Genehmigung fuer stundenweisen Mehrzeitabbau (`autoApproveHourlyOvertimeReduction`), Abweichungsschwelle fuer Check-in/Check-out-Rueckfragen, Pausen-Karenzzeit und Leitungs-Alarmschwellen.

## 2. Mitarbeiter-Stammdaten & Startwerte

Pro Mitarbeiter (in Excel bisher bis zu 70 Plaetze, in der Web-App dynamisch):

- Name, Personalnummer (optional), zugeordneter Stammbereich/Etage + optionale Vertretungsbereiche ("Springer")
- Jugendlich-Status (`unter 18 Jahre`: Ja/Nein -> steuert ArbZG vs. JArbSchG; ab Phase 8A zusaetzlich tagesgenau aus `birthDate` abgeleitet)
- Qualifikation (`Fachkraft`, `Ergaenzungskraft`, `Auszubildender`, `Schueler/Praktikant`; ab Phase 8A feingranularer Bildungsstand + explizites Fachkraft-Flag) & `isKeyHolder`
- Vertrags-Wochenarbeitstage (`1` bis `5`)
- Vertrags-Wochenstunden (`1` bis `60`, dezimal, z. B. `39.4`)
  - Pro Woche und Tag (Mo-Fr) ueberschreibbar (`BA..BE`); Wochen-Sollstunden (`BF`) ergeben sich als Durchschnitt der Tageswerte Mo-Fr (wird nur angesetzt, wenn in der Woche mindestens ein Eintrag existiert, sonst 0).
  - Ab Phase 8A zusaetzlich zeitraumbezogene Vertragsphasen (`von - bis`), individuelle Tagesstunden-Verteilung (z. B. 4x 6h + 1x 8h), flexible 3-/4-Tage-Woche (inkl. externer Tage wie `IT-Tag`) sowie Ein-/Austrittsdatum.
- Startwerte fuer Jahresanfang / Uebertrag:
  - Jahresurlaub (2 Nachkommastellen) + Resturlaub Vorjahr
  - Ueberstunden-/Mehrarbeitszeit-Uebertrag
  - AZV-Tage (Arbeitszeitverkuerzung)
  - Regenerationstage (RT)

## 3. Tagesstruktur pro Mitarbeiter

Pro Arbeitstag (Mo-Fr) existieren:

- **Einrichtungsweite Tages-Info (`Zeile 4`):** z. B. `Frei` oder `Feiertag` (wirkt fuer alle Mitarbeitenden).
- **Dienstblock 1:** `von` (Std/Min) bis `bis` (Std/Min)
- **Dienstblock 2 (optional, geteilter Dienst):** `von` (Std/Min) bis `bis` (Std/Min)
- **Tagesnotiz / Abwesenheits-Code:** z. B. `Urlaub`, `U`, `AZV`, `RT`, `Krank`, `K`, `Schule`, `S`, `Frei`, `ohnePause`, `oP`, oder anteilige Codes (`0,25`, `0,5`, `0,50`, `0,75`).
- **Manuelle Pausenkorrektur:** Ganze Minuten (`V9:Z9`), die auf die berechnete Pause addiert werden.
- **Manuelle Mehrzeit-Korrektur (`AU..AY`):** Pro Tag als Dezimalstunden (`-100` bis `100`) und/oder Zeitwert (`HH:MM`).
- **Zeiterfassungs-Bemerkungs-Override (`Zeiterfassung` Spalte `T` / `timesheetRemarkOverride`):** Leer (automatisch ausgeschrieben), `"x"` (ausgeblendet) oder individueller Text.
- **Ist-Korrektur im 3-Ebenen-Modell (Phase 7C):** Optionaler tatsaechlicher Abweichungsblock (`actualBlock1/2`, Grund) fuer den Standard-Planmodus, ohne den Original-Dienstplan zu ueberschreiben.

## 4. Pausen-Engine (ArbZG & JArbSchG)

### 4.1 Pausenbefreiung (Pause = 0 + manuelle Korrektur)

Automatische Pause ist `0`, wenn mindestens eine Bedingung greift:

- Einrichtungsweiter Tag ist `Frei` oder `Feiertag`
- Tagesnotiz ist `ohnePause`, `ohne Pause` oder `oP`
- Tagesnotiz steht in `Listen!C:C` (voll bezahlte Abwesenheit) oder `Listen!E:E` (0-Stunden-Abwesenheit)

### 4.2 Erwachsene (`Jugendlich = Nein`, ArbZG)

- **Schwellenwert Blockdauer:** `6:00 h` (`360 min`), Maximalpause bei Blockaddition: `45 min`.
- **Fall A - Beide Einzelbloecke kleiner 6:00 h:**
  - Betrachte Gesamtarbeitszeit des Tages (`Brutto`, `AA9`) ueber `PauseZeitErw` (`> 6:00 h` -> `30 min`, `> 9:00 h` -> `45 min`).
  - Bei geteiltem Dienst: Berechne Zwischenzeit `Luecke = Block2.Start - Block1.Ende`.
  - Ist `Luecke < 14:30 min` (870 Sekunden), wird die Zwischenzeit NICHT als Pause angerechnet -> voller Pausenanspruch aus Tabelle.
  - Ist `Luecke >= 14:30 min`, wird `Luecke` vom Pausenanspruch abgezogen: `max(0, Tabellenpause - Luecke)`.
- **Fall B - Mindestens ein Block >= 6:00 h:**
  - Berechne Tabellenpause fuer Block 1 und Block 2 getrennt und summiere sie, gedeckelt bei `45 min`.

### 4.3 Jugendliche (`Jugendlich = Ja`, JArbSchG)

- **Schwellenwert Blockdauer:** `4:30 h` (`270 min`), Maximalpause bei Blockaddition: `60 min`.
- **Logik:** Identische Fallunterscheidung wie bei Erwachsenen (Fall A mit `14:30 min`-Schwelle fuer Zwischenpausen; Fall B blockweise gedeckelt bei `60 min`), jedoch gegen `PauseZeitJug` (`> 4:30 h` -> `30 min`, `> 6:00 h` -> `60 min`).

### 4.4 Manuelle Korrektur

- Auf das Ergebnis wird die manuelle Tages-Pausenkorrektur (in Minuten) addiert.

## 5. Arbeitszeit- & Soll-Berechnung

### 5.1 Reduzierte Wochenarbeitstage (`AZ9`)

- `EffektiveArbeitstage = BasisArbeitstage - Anzahl("Schule", "S", "Frei")` in der Woche.
- Der Tages-Sollwert fuer bezahlte Abwesenheiten ist `TagesWochenstunden / EffektiveArbeitstage`.

### 5.2 Tages-Bruttoarbeitszeit (`AA9..AE9`)

Prioritaetsreihenfolge:

1. Einrichtungstag `Frei` oder `Feiertag` -> `TagesSoll`
2. Notiz in `Listen!C:C` (voll bezahlte Abwesenheit) -> `TagesSoll`
3. Notiz in `Listen!R:R` (25 % Abwesenheit) -> `TagesSoll * 0.25 + gearbeitete Zeit (Block 1 + 2)`
4. Notiz in `Listen!T:T` (50 % Abwesenheit) -> `TagesSoll * 0.50 + gearbeitete Zeit (Block 1 + 2)`
5. Notiz in `Listen!V:V` (75 % Abwesenheit) -> `TagesSoll * 0.75 + gearbeitete Zeit (Block 1 + 2)`
6. Notiz in `Listen!E:E` (unbezahlt / 0h) -> `0`
7. Sonst -> `gearbeitete Zeit (Block 1 + Block 2)`

### 5.3 Tages-Nettoarbeitszeit (`AA8..AE8`)

`Netto = Brutto - Pause + KorrekturDezimal + KorrekturZeit`

### 5.4 Wochensaldo & Ueberstunden (`AG8`, `AF8`, `AH10`)

- `WochenIst = Summe(Netto Mo..Fr)`
- `WochenSoll = 0`, wenn die komplette Woche leer ist; sonst `Durchschnitt(Wochenstunden Mo..Fr)`
- `NeuerSaldo = VorwochenSaldo + (WochenIst - WochenSoll)`

## 6. Rollierende Konten & Jahreszaehler

Alle Konten werden chronologisch von Woche 1 bis Woche 52/53 fortgeschrieben (Startwert aus Stammdaten/Vorjahr, gerundet auf 2 Nachkommastellen):

- **Resturlaub (`AJ`):** Abzug fuer `Urlaub`/`U` (1,0) sowie `0,25`, `0,5`, `0,50`, `0,75`.
  - **Sonderregel Teil-Arbeit am Urlaubstag (`AJ9`):** Wenn an einem mit `Urlaub` oder `U` markierten Tag zusaetzlich Stunden gearbeitet wurden (`Block1.Start > 0`), wird nur der nicht gearbeitete Anteil vom Urlaub abgezogen: `Abzug = (TagesSoll - Gearbeitet) / TagesSoll`.
- **Rest-AZV (`AK`):** Abzug fuer `AZV` (1,0 und Anteile `0,25`/`0,5`/`0,50`/`0,75`) + identische Sonderregel (`AK9`) bei teilweiser Arbeit.
- **Rest-Regenerationstage (`AL`):** Abzug fuer `Regenerationstag`/`RT` (1,0 und Anteile) + identische Sonderregel (`AL9`) bei teilweiser Arbeit.
- **Kumulierte Zaehler (aufsteigend):**
  - Bildungsurlaub (`AN`): `Bildungsurlaub`, `BU`
  - Krank (`AO`): `Krank`, `K`
  - Kindkrank (`AP`): `Kindkrank`, `KK`, `Krank Kind` (Hinweis: Excel hatte hier in `AP11..AP215` einen Copy-Paste-Bug ohne `Krank Kind` - in der Web-App fuer alle Mitarbeitenden einheitlich unterstuetzt!)
  - Krank mit Attest (`AQ`): `Krank mit Attest`, `KA`
  - Karenztag (`AR`): `Karenztag`, `KO`, `Krank ohne Attest`

## 7. Plausibilitaetspruefungen (Validierung `V10`)

Jede Wochenzeile wird live geprueft auf:

1. Unbekannter Mitarbeiter (nicht in Stammdaten vorhanden)
2. Zeiteintrag vorhanden, aber Mitarbeitername fehlt
3. Unvollstaendiges Zeitpaar (`von` gesetzt ohne `bis` oder umgekehrt)
4. Endzeit (`bis`) kleiner als Startzeit (`von`)
5. Startzeit (`von`) identisch mit Endzeit (`bis`)
6. Ueberschneidung bei geteiltem Dienst: `Block2.Start < Block1.Ende`

## 8. Zeiterfassungs-Datenstruktur (aus `Zeiterfassung_Matrix`)

Pro Mitarbeiter und Datum (Mo-Fr ueber KW 1-53) werden fuer die Zeiterfassung aggregiert:

- Kalenderwoche, Datum, Mitarbeitername
- Dienstblock 1 (`von`/`bis`), Dienstblock 2 (`von`/`bis`)
- Notiz / Abwesenheitscode (plus optionaler Bemerkungs-Override)
- Berechnete Pause (Minuten)
- Netto-Arbeitszeit (aus Plan, Ist-Korrektur oder gestempelter Ist-Zeit je nach Einrichtungsmodus)
- Gueltige Wochenstunden & effektive Arbeitstage
- Tageskorrektur (Dezimal + Zeitwert)

## 9. Abwesenheits- & Notiz-Kategorien (aus Blatt `Listen`)

Die Codes werden in 5 fachliche Kategorien mit konfigurierbarer Mapping-Tabelle abgebildet (Gross-/Kleinschreibung und Umlaute im Domain-Kern robust normalisiert):

1. **Voll bezahlte Abwesenheit (`Listen!C:C`, Brutto = TagesSoll, Pause = 0):**
   - `AE`, `AZV`, `Bildungsurlaub`, `BU`, `BlockSchule`, `BS`, `Feiertag`, `Fobi`, `Fortbildung`, `HO`, `Homeoffice`, `KA`, `Karenztag`, `KO`, `Kindkrank`, `KK`, `Krank`, `K`, `Krank mit Attest`, `Regenerationstag`, `RT`, `Urlaub`, `U` (sowie ggf. weitere Einrichtungs-Codes wie `Team Fobi`, `T-Fobi`, `Team-Fortbildung`)
2. **Anteilige bezahlte Abwesenheit (`Listen!R:R`, `T:T`, `V:V`, Brutto = Faktor * TagesSoll + gearbeitete Zeit):**
   - `0,25`: `AZV 0,25`, `Regenerationstag 0,25`, `RT 0,25`, `U 0,25`, `Urlaub 0,25`
   - `0,50`: `AZV 0,5`, `AZV 0,50`, `Regenerationstag 0,5`, `Regenerationstag 0,50`, `RT 0,5`, `RT 0,50`, `U 0,5`, `U 0,50`, `Urlaub 0,5`, `Urlaub 0,50`
   - `0,75`: `AZV 0,75`, `Regenerationstag 0,75`, `RT 0,75`, `U 0,75`, `Urlaub 0,75`
3. **0-Stunden-Eintraege mit Soll-Reduktion (kein Arbeitstag, reduziert `AZ9`, Zeiterfassung `SOLL = 0`):**
   - `Frei`, `Schule`, `S`
4. **0-Stunden-Eintraege ohne Soll-Reduktion (`Listen!E:E`, Mehrarbeitszeit/Ueberstunden werden abgebaut):**
   - `Mehrzeit`, `Ueberstunden`, `UeS` (`ÜS`), `Fehlt unentschuldigt`
5. **Reiner Infotext (`Listen!G:G`, beeinflusst Arbeitszeit nicht):**
   - `Abteilungs-Meeting`, `DB`, `Dienstberatung`, `Einkaufen`, `Elterngespraech`, `Entwicklungsgespraech`, `Etagen-Meeting`, `EWG`, `Jour-Fixe`, `MPA`, `Schluessel`, `Team-Meeting`, `Vorbereitungszeit`
   - Sonderfall Pausenbefreiung: `ohne Pause`, `ohnePause`, `oP` (Arbeitszeit zaehlt normal, automatische Pause = 0)

### Ausschreibungs-Mapping fuer Zeiterfassung (`Listen!O:P`)

Kuerzel werden in der Druck-/Export-Zeiterfassung lesbar ausgeschrieben:

- `BU` -> `Bildungsurlaub`, `DB` -> `Dienstberatung`, `Fobi` -> `Fortbildung`, `HO` -> `Homeoffice`, `KA` -> `Krank mit Attest`, `KK` -> `Kindkrank`, `KO` -> `Karenztag`, `MPA` -> `Mittelbare paed. Arbeit`, `RT` -> `Regenerationstag` (inkl. Anteile), `S` -> `Schule`, `Team Fobi` / `T-Fobi` -> `Team-Fortbildung`, `U` -> `Urlaub` (inkl. Anteile).
