# 04 - Dienstplanung, Tagesereignisse, Vorlagen & Auto-Scheduler

Dieses Kapitel erklaert die taegliche Dienstplanung in der interaktiven Wochen-Planungsmatrix sowie alle Automatisierungs-Werkzeuge - von Schichttypen und Besetzungsampeln ueber den Auto-Scheduler und den zweistufigen Entwurf-/Freigabe-Ablauf bis zum Diensttausch und "Freigeben & Benachrichtigen".

---

## 1. Die Wochen-Planungsmatrix (`/facilities/{facilityId}/schedule/{year}/{week}`)

Die Planungsmatrix zeigt alle aktiven Mitarbeitenden (gruppiert nach Bereichen) fuer eine Kalenderwoche standardmaessig uebersichtlich von **Montag bis Freitag** inklusive Einrichtungs-Tageshinweisen (z. B. `Feiertag`, `Frei`, `Schliesstag`). Fuer besondere Kita-Termine am Wochenende (z. B. Sommerfest, Laternenfest, Tag der offenen Tuer) lassen sich **Samstag und Sonntag** optional pro Woche einblenden.

- **Full-HD- & Scroll-Ergonomie:** Auf Desktop-Bildschirmen zwischen `1024px` und `1440px` startet die linke Seitennavigation auf der Wochenmatrix automatisch im kompakten **Icon-Rail-Modus (`64px`)** (sofern kein eigener Override gespeichert wurde), damit die Tabelle maximal breit bleibt. Beim Scrollen bleiben sowohl die **Wochentags-Kopfzeile** oben als auch die **Mitarbeiterspalte** links mit dezentem Trennschatten fixiert (`sticky`). Alle Status-, Entwurfs-, Aenderungs- und `"Auto"`-Markierungen nutzen ruhige, WCAG-AA-gepruefte Pastell-Badges mit sauber ausgerichteten `tabular-nums`-Zahlen.
- **Direkter Ansichten-Umschalter (`Jahr | Monat | Woche`):** Rechts im Seitenkopf der Wochen-Planungsmatrix steht fuer alle verknuepften Mitarbeitenden sowie fuer Planerinnen und Leitungen ein kompakter 3-Wege-Umschalter **`Jahr | Monat | Woche`** bereit. Damit wechselst du mit einem Klick zwischen der Wochen-Planungsmatrix (`Woche`), dem klassischen Mo-So-Monatskalender (`Monat`) und der 12-Monate-Jahresuebersicht (`Jahr`, siehe [Kapitel 06 - Mein Kalender & Mitarbeiter-Kalender](06-berichte-zeiterfassung-und-jahreswechsel.md)).
- **Direkter Wochenplan-Druck im DIN-A4-Querformat ("Drucken" - fuer freigegebene Wochen & Entwuerfe):**
  - Direkt im Seitenkopf der Wochen-Planungsmatrix steht fuer Planerinnen, Leitungen, Traeger und Administration (sowie fuer Mitarbeitende bei freigegebenen Wochen) der Button **"Drucken"** bereit.
  - Die Druckansicht schaltet automatisch auf **DIN A4 Querformat** (`@page report-landscape`), blendet Werkzeugleisten, Eingabefelder, Checkboxen, Detail-Buttons (`...`), Besetzungs-Ampeln und die Planer-Farblegende sauber aus und rendert stattdessen eine klare, rahmenfreie Lese-Tabelle mit allen Arbeitsbloecken (Block 1, Block 2, Block 3+), Ist-Abweichungen, Tagesnotizen, Code-Badges, Tagesereignissen, Pausen- und Netto-Werten sowie der aktiven Wochen-Code-Legende am Seitenende.
  - Ueber der gedruckten Tabelle erscheint ein dedizierter Druckkopf mit Einrichtungsname, Kalenderwoche & Datumsbereich, gewaehltem Bereichsfilter, Druckdatum sowie einem unuebersehbaren **Freigabe-Statusbanner**:
    - **Entwurf (`draft`):** `ENTWURF - NOCH NICHT FREIGEGEBEN` (Planerinnen und Leitungen koennen Entwuerfe jederzeit fuer Team-Abstimmungen ausdrucken; fuer `ROLE_MITARBEITER` bleiben unveroeffentlichte Entwurfswochen strikt gesperrt).
    - **Geaendert nach Freigabe (`modified_after_publish`):** `GEAENDERT - AENDERUNGEN NICHT FREIGEGEBEN`.
    - **Freigegeben (`published`):** `FREIGEGEBEN` (inkl. Freigabe-Zeitstempel).

### Optionale Wochenend-Planung (Samstag & Sonntag) fuer Kita-Veranstaltungen

Regulaere Kita-Wochen bleiben bewusst schlank und uebersichtlich auf **Montag bis Freitag** beschraenkt. Fuer die wenigen Wochen im Jahr mit Wochenend-Veranstaltungen gilt ein strikt **manuell-zuerst** aufgebautes Konzept:

- **Toolbar-Schalter "Wochenende (Sa/So) einblenden":** Direkt in der Werkzeugleiste der Wochenmatrix koennen Planerinnen fuer die aktuelle Kalenderwoche per Klick die Spalten **Samstag** und **Sonntag** einblenden (mit dezenter Wochenend-Farbtoenung im Tabellenkopf). Solange in der Woche keine Samstags- oder Sonntagseintraege gespeichert wurden, koennen die Spalten ueber **"Wochenende ausblenden"** jederzeit wieder verborgen werden.
- **Automatisches Einblenden bei vorhandenen Eintraegen:** Sobald fuer eine Kalenderwoche mindestens eine Schicht, eine Notiz, ein Tagesereignis oder ein Einrichtungs-Tageshinweis an Samstag oder Sonntag existiert, oeffnet sich die Woche automatisch mit eingeblendeten Sa/So-Spalten und haelt diese sichtbar, damit niemals geplante Wochenenddienste versehentlich verborgen bleiben.
- **Voller Funktionsumfang wie Mo-Fr:** Live-Vorschau (`/preview`), Speichern (`/save`), 3+ Zeitbloecke im Tagesdetails-Dialog, strukturierte Tagesereignisse, Mehrfach-Notizen mit `|`, Einrichtungs-Tageshinweise sowie die Live-Besetzungsampel funktionieren an Samstag und Sonntag identisch zu Montag bis Freitag.
- **Exakte Arbeitszeit- und Ueberstundenlogik (kein kuenstliches Aufblaehen des Wochen-Solls):** Ein Samstags- oder Sonntagsdienst erhoeht das vertragliche Wochen-Soll einer Mo-Fr-Mitarbeiterin **nicht**. Das Tages-Soll an Samstag und Sonntag betraegt `00:00 h`; die dort geleisteten Netto-Stunden (nach automatischem Abzug der gesetzlichen Pause nach ArbZG bzw. JArbSchG) werden vollstaendig dem Wochen-Ist gutgeschrieben und fliessen direkt als **Ueberstunden / Freizeitausgleich** in den laufenden Saldo ein (z. B. 40h-Kraft arbeitet Mo-Fr 40h plus Samstag Sommerfest `09:00-14:00` = `5:00 h` ohne Pausenabzug -> Wochen-Soll `40:00 h`, Wochen-Ist `45:00 h`, Saldo `+05:00 h`).
- **Uebergreifende Ruhezeitpruefung (11h ArbZG / 12h JArbSchG):** `ShiftValidator` prueft bei Wochenenddiensten automatisch die gesetzliche Mindestruhezeit ueber alle Tagesgrenzen hinweg - einschliesslich **Freitag -> Samstag**, **Samstag -> Sonntag** sowie **Sonntag (Vorwoche) -> Montag** - und warnt sofort bei Unterschreitungen.

### Fortlaufende Mehrjahresplanung & nahtlose Jahresgrenzen-Navigation

Die Wochenplanung ist **nicht** auf ein einzelnes Planungsjahr gesperrt:

- **Aktuelle Startwoche als Standard:** Der Einstieg ueber `/facilities/{facilityId}/schedule` oeffnet automatisch die aktuelle Kalenderwoche (laut Systemuhr, alternativ gezielt ueber `?year=JJJJ&week=KW`).
- **Nahtloser Jahresuebergang ueber Pfeil-Buttons:** Ein Klick auf **"Naechste Woche"** in der letzten ISO-Kalenderwoche eines Jahres (z. B. `KW 53/2026` bzw. `KW 52/2025`) springt direkt nach **`KW 01/2027`** (bzw. `KW 01/2026`). Ebenso fuehrt **"Vorherige Woche"** von `KW 01/2027` nahtlos zurueck in die letzte ISO-Woche von `2026` (52- und 53-Wochen-Jahre nach ISO 8601 werden exakt beruecksichtigt).
- **Direkte Jahres- und KW-Auswahl:** Neben dem Kalenderwochen-Dropdown steht ein eigener **Jahres-Wahlschalter** (`Jahr`) bereit, mit dem Planerinnen jederzeit direkt zwischen vergangenen, laufenden und zukuenftigen Jahren (z. B. `2025`, `2026`, `2027`) wechseln koennen - ohne Einstellungen zu aendern und ohne Zugriff auf vorherige Jahre zu verlieren.
- **Automatische Personal-Uebernahme & durchgaengige Salden:** Beim erstmaligen Planen in einem neuen Jahr (z. B. Januar `2027` bereits im Dezember `2026`) wird die aktive Mitarbeiterliste automatisch uebernommen, sodass sofort geplant und gespeichert werden kann, waehrend die Daten aus `2026` vollstaendig erhalten bleiben. Bei einem unterjaehrigen **Jahresabschluss-Stichtag** wie dem Kita-Jahr (`31.07.`, Zeitraum `01.08. - 31.07.`) rollen laufende Salden (`Ueberstunden`, `Urlaub`, `AZV`, `RT` sowie Jahreszaehler) nahtlos ueber den Jahreswechsel Dezember -> Januar weiter und starten erst am Stichtag der neuen Periode neu.
- **Sowohl im Datenbank- als auch im Datei-/ZIP-Modus:** In beiden Speichermodi koennen mehrere Jahre parallel gepflegt werden; im Datei-/ZIP-Modus werden alle in der Sitzung bearbeiteten Jahre gemeinsam in einer abwaertskompatiblen `.zip`-Arbeitsdatei gesichert und beim naechsten Upload wieder vollstaendig hergestellt.

### Detailgrade, Keyword-Farben & konfigurierbare "Notiz / Code"-Vorlagen (`/facilities/{id}/settings`)

- **Detailgrad 1 bis 6:** Steuert, wie viele Zusatzspalten (z. B. Pausen, Tages-Ist, Wochen-Soll, laufende Konten) eingeblendet werden. Sensible Konten und Detailgrade 4-6 stehen nur Rollen mit `schedule.view_sensitive` zur Verfuegung.
- **Keyword-Farben:** Unter `/facilities/{id}/settings` kannst du Farbgruppen fuer Begriffe wie `Urlaub`, `Krank`, `Fortbildung`, `Frei`, `MPA` oder eigene Schluesselwoerter anpassen. Die Matrix faerbt entsprechende Zellen automatisch ein.
- **Konfigurierbare "Notiz / Code"-Vorlagen mit Rechenwirkung & Badge-Farben (`/facilities/{id}/settings/schedule-codes` bzw. `/carriers/{carrierId}/schedule-codes`):**
  - Zusaetzlich zu den eingebauten Standardcodes (`U`, `U0,5`, `K`, `KK`, `AZV`, `RT`, `BU`, `DB`, `MPA`, `Fortbildung`, `ohnePause` usw.) koennen Traeger (verbindlich vererbt, nicht durch Einrichtungen loeschbar) und Einrichtungsleitungen (eigene Haus-Vorlagen) individuelle Codes mit eigenem vollem Namen, Rechenwirkung (`Nur Hinweis`, `Bezahlter Tag +/- 0`, `Anteilige Abwesenheit`, `Soll-Reduktion`, `Ohne Pausenabzug`), optionaler Konto-/Zaehler-Verknuepfung (`Urlaub`, `AZV`, `RT`, `K`, `KK`, `KA`, `KO`, `BU`), DSGVO-Sensibilitaetsmarkierung sowie individueller Schrift- und Badge-Hintergrundfarbe definieren.
  - Alle aktiven System-, Traeger- und Einrichtungs-Vorlagen erscheinen automatisch als **Schnellvorschlaege (`Kuerzel - Voller Name`)** sowohl im `"Notiz / Code"`-Feld jeder Zelle als auch in der Schnellauswahl des **"Tagesdetails"-Dialogs** (inkl. 1-Klick-Anhaengen mit `|`-Trennzeichen fuer Kombi-Notizen wie `"MPA | DB"` oder `"W1 | U0,5"`).
  - **Bestandsschutz-sichere Schnellauswahl fuer deaktivierte optionale Konten (`AZV`, `RT`, `BU`):** Ist `AZV`, `RT` oder `BU` ueber Traeger-Vorgabe oder Einrichtungs-Einstellung fuer diese Einrichtung deaktiviert, werden die zugehoerigen eingebauten Schnellvorschlaege (`AZV`, `AZV 0,5`, `RT`, `RT 0,5`, `Regenerationstag`, `BU`, `Bildungsurlaub`) aus der Schnellauswahl und dem Datalist-Vorschlagsmenue ausgeblendet, sodass Planerinnen keine deaktivierten Kuerzel versehentlich neu auswaehlen. Bestehende historische `AZV`-, `RT`- oder `BU`-Zellen in vergangenen oder aktuellen Wochen bleiben jedoch vollstaendig erkennbar, farbig markiert, druckbar und zu 100 % exakt in allen Salden und Berichten berechnet; ungenutzte Konto-/Zaehler-Zeilen (alle Werte `0`) werden in der Matrix ruhig ausgeblendet, waehrend Zeilen mit Altbestand sichtbar bleiben.
  - Erkannte Codes werden in den Zellen (im Bearbeitungs- und Lesemodus sowie live bei Eingabe) als **farbige Badges** mit Tooltip zur vollen Bedeutung dargestellt; die Rechenwirkung greift sofort live in der Vorschau (`/preview`), beim Speichern (`/save`), in der Monats-Zeiterfassung, im Bereichsplan und in der Jahreszusammenfassung.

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

### Live-Restzeit, Live-Besetzungsampel, aufgeraeumte Werkzeugleiste & Legende

Waehrend du Zeiten oder Notizen in der Matrix bearbeitest, aktualisiert das System die Zahlen **live** (ohne die Seite neu zu laden):

- **Live-Restzeit je Mitarbeiter:** Zeigt sofort das aktuelle Wochen-Ist, das Wochen-Soll, die noch offenen bzw. ueberzaehligen Minuten sowie die Auswirkungen auf Urlaubs-, AZV- und RT-Konten.
- **Live-Besetzungsampel je Tag:** Prueft alle aktiven Besetzungsregeln (Zeitfenster, Bereich, Mindestanzahl Personen, Mindestanzahl Fachkraefte) und zeigt pro Tag einen klaren Ampelstatus (**Gruen** = voll besetzt, **Gelb** = Warnung/Knapp, **Rot** = Unterdeckung inkl. exaktem fehlendem Zeitfenster).
- **Klar gegliederte Werkzeugleiste (3 logische Zeilen):**
  1. **Navigations- & Filterzeile:** Vorherige/naechste Woche, Jahres- und KW-Auswahl, Bereichs-/Etagenfilter, Detailgrad (Stufen 1-6) sowie der Wochenend-Schalter (`Sa/So`).
  2. **Speichern- & Freigabe-Zeile:** Direkt nebeneinander in eindeutiger Arbeitsreihenfolge: zuerst der primaere Button **"Woche speichern"** (Entwurf), direkt dahinter **"Freigeben & Benachrichtigen"** (Freigabe fuer Mitarbeitende & Kiosk), gefolgt vom Hinweis-Badge zum aktiven E-Mail-Versandumfang und der Live-Statusanzeige (`Bereit`, `Ungespeichert`, `Gespeichert`).
  3. **Automatisierungs-Zeile:** Klar getrennt von manuellem Speichern/Freigeben liegen die Automatisierungs-Aktionen fuer die aktuelle Woche sowie der Direktlink zum **"Auto-Planer"**:
     - Solange noch keine automatisch erzeugten Entwurfszellen vorhanden sind, erscheint **"Rest automatisch ergaenzen"** (inkl. optionaler Wochenend-Checkbox bei eingeblendetem `Sa/So`).
     - Sobald automatisch ergaenzte Dienste im Entwurf liegen, wechselt die Zeile uebersichtlich auf **"Rest neu auswuerfeln"** (erzeugt eine deterministische Alternative ueber `Vorschlag #2`, `#3`, ... unter striktem Erhalt aller manuellen Dienste), **"Auto-Dienste verwerfen"** (entfernt ausschliesslich die automatisch ergaenzten Entwurfszellen) sowie ein kompaktes Info-Badge (`"X automatisch ergaenzte Dienste im Entwurf (Vorschlag #N)"`).
- **Zellmarkierung `"Auto"` & Legende:** Jede durch **"Rest automatisch ergaenzen"** oder **"Auto-Planer"** erzeugte Entwurfszelle erhaelt fuer Planerinnen und Leitungen einen ruhigen `"Auto"`-Badge (`.cell-auto-generated`), der auch in der Wochenplan-Legende unter **"Status- & Zellmarkierungen"** dokumentiert ist. Sobald eine Planerin eine `"Auto"`-Zelle manuell bearbeitet und speichert oder die Woche ueber **"Freigeben & Benachrichtigen"** freigibt, verschwindet die `"Auto"`-Markierung und die Schicht gilt ab sofort als geschuetzte manuelle bzw. freigegebene Schicht. Mitarbeitende sehen die interne `"Auto"`-Markierung niemals.
- **Gleitzeit-Zeilen & -Zellen in der Wochenmatrix:** Mitarbeitende im Modus **Reine Gleitzeit** oder **Hybrid-Gleitzeit** tragen am Zeilenkopf ein ruhiges Pastell-Badge (`Gleitzeit` bzw. `Hybrid-Gleitzeit`). Einzelne Gleitzeittage erscheinen in der Zelle mit einem eigenen Badge (z. B. `Gleitzeit: IT` oder `Gleitzeit: Homeoffice`, `.schedule-cell-flextime`), zaehlen **nicht** zur Kita-Gruppenbesetzung und lassen sich im **Tagesdetails-Dialog** jederzeit manuell aktivieren, entfernen oder umbenennen (manuelle Aenderungen schuetzen die Zelle analog zu manuellen Schichten vor dem Neu-Auswuerfeln). Abwesenheiten (`U`, `K`, `AZV`, `RT`), `Gleittage` und Tagesereignisse bleiben in allen Gleitzeit-Zeilen wie gewohnt pflegbar.
- **Dynamische Wochen-Legende "Verwendete Codes & Badges in dieser Woche" & allgemeine Abkuerzungs-Legende direkt unter der Wochenmatrix:**
  - **Verwendete Codes & Badges in dieser Woche:** Sobald in der aktuell angezeigten Kalenderwoche mindestens ein erkannter System-, Traeger- oder Einrichtungs-Code verwendet wird, erscheint direkt unter der Wochenmatrix automatisch eine uebersichtliche Liste aller in dieser Woche tatsaechlich verwendeten Badges in ihren konfigurierten Farben samt ausgeschriebener Bedeutung (z. B. `U = Urlaub`, `FOBI = Fortbildung extern`, `TEAM = Team-Nachmittag`). Fuer Planerinnen und Leitungen wird zusaetzlich kompakt die jeweilige Rechenwirkung ausgewiesen (z. B. `Urlaub -1 | +/- 0`, `Bezahlter Tag | +/- 0` oder `Nur Hinweis`); waehrend der Bearbeitung aktualisiert sich diese Liste live ohne Seitenneuladen. Werden in der Woche keine Codes genutzt, bleibt der Abschnitt sauber ausgeblendet.
  - **Strikter DSGVO-Schutz in der Mitarbeiter-Ansicht:** Mitarbeitende sehen in der dynamischen Wochen-Legende ausschliesslich Codes aus den fuer sie tatsaechlich sichtbaren, freigegebenen Zellen - sensible Krankheits- oder persoenliche Codes von Kolleginnen (sowohl Standard-`K`/`KK`/`KA`/`KO` als auch als sensibel markierte eigene Traeger-/Einrichtungs-Codes) gelangen niemals in die Wochen-Legende.
  - **Ein-/ausklappbare allgemeine Abkuerzungs- & Farb-Legende:** Direkt darunter erklaert die klappbare Gesamtlegende kompakt alle in Tabelle und Summenspalten verwendeten Abkuerzungen (`P:` = Pause, `Netto`, `Soll`, `Ist`, `+/-` = Wochen-/Gesamtsaldo, `U` = Urlaub, `K` / `KA` / `KO` = Krank / Krank mit Attest / Karenztag, `KK` = Kind krank, `AZV`, `RT` = Regenerationstag, `BU` = Bildungsurlaub, `oP` / `ohnePause`, `MPA`, `DB` = Dienstberatung, `B2` / `+1` / `+2` = weitere Zeitbloecke) sowie alle Zell- und Statusmarkierungen (`Entwurf (noch nicht freigegeben)`, `Unveroeffentlichte Aenderung`, `Wochenende (Sa/So manuell)`, `Konflikt / Regelhinweis`, `Ist-Abweichung`, `Springen / Ereignis` und die konfigurierten Tagesnotiz-Farbcodes). Im Druck (`@media print`) wird die Planer-Legende automatisch ausgeblendet.

---

## 2. Automatisierungs-Hub (`/facilities/{facilityId}/automation`)

Im Automatisierungs-Hub konfigurierst du einmalig die Spielregeln deiner Einrichtung. Fuer eine aufgeraeumte, UHD-lesbare Bedienung ist der Hub in **fuenf fokussierte In-Page-Sub-Tabs** gegliedert (`Live-Abdeckung`, `Schichten & Ereignisse`, `Besetzungsregeln`, `Vorlagen & Rotationen`, `Fairness & Profile`) - jeweils mit kompaktem Zaehler-Badge fuer die vorhandenen Regeln:

1. **Schichttypen:** Definiere wiederkehrende Dienste wie Fruehdienst (`FD`), Mitteldienst (`MD`), Spaetdienst (`SD`) oder Spaetschicht (`SS`) mit Start-/Endzeit und Standard-Kurzbezeichnung (Standard-Vorgaben lassen sich jederzeit wiederherstellen).
2. **Besetzungsregeln ("2. Besetzungsregeln (Mindest-, Ideal- und Hoechstbesetzung)"):** Lege fest, wie viele Personen (`Min`, optional `Ideal` und `Max`), wie viele qualifizierte Erwachsene (Fach-/Ergaenzungskraefte) und ob eine Schluesselberechtigung in welchen Zeitfenstern (z. B. Frueh-Randzeit `06:15-07:30`, Kernzeit `08:00-14:00`, Spaet-Randzeit `16:30-17:30`) pro Bereich oder fuer das gesamte Haus anwesend sein muessen. Bestehende Besetzungsregeln lassen sich jederzeit direkt ueber den Button **"Bearbeiten"** in einem barrierefreien Dialog (`<dialog>`) vollstaendig anpassen (Regelname, Geltungsbereich, Schichttyp-Vorlage, Zeitfenster, Wochentage, Mindest-/Ideal-/Hoechstbesetzung, qualifizierte Erwachsene, Schluesselberechtigung und Aktiv-Status) sowie aktivieren/deaktivieren oder entfernen - sowohl im Datenbank- als auch im Datei-/ZIP-Modus.
3. **Wochenvorlagen:** Speichere eine bewaehrte Kalenderwoche als Vorlage und wende sie spaeter per Klick auf neue Wochen an (mit waehlbarem Konfliktmodus: bestehende Eintraege behalten oder ueberschreiben). Wochenvorlagen arbeiten strikt auf **Montag bis Freitag** und lassen manuell geplante Samstags-/Sonntags-Veranstaltungen immer unberuehrt.
4. **Wiederkehrende Muster:** Hinterlege regelmaessige Einzel-Termine (z. B. woechentliche Dienstberatung oder fester MPA-Slot). Auch wiederkehrende Muster greifen standardmaessig ausschliesslich auf **Montag bis Freitag** und veraendern keine Wochenend-Eintraege.
5. **Rollende Dienste (Rotationen):** Rotiere wiederkehrende Dienste wie Frueh-/Spaetdienst automatisch ueber ein Team im Wochenrhythmus (ebenfalls strikt Montag bis Freitag).
6. **Tagesereignis-Vorlagen:** Verwalte die auswaehlbaren Ereignistypen, aktiviere/deaktiviere sie und gib gezielt einzelne Typen fuer die Selbst-Eintragung der Mitarbeitenden frei.
7. **Fairness-Richtlinie & Mitarbeiter-Planungsprofile:**
   - Globale Fairness-Regeln (z. B. Zuordnung von Frueh-/Spaetdienst-Typen, Ausgleich von Freitags-Spaetdiensten).
   - Individuelle **Planungsprofile je Mitarbeiter**: fruehester Arbeitsbeginn, spaetestes Arbeitsende, erlaubte Schichttypen sowie **Monatslimits** (z. B. maximal 4 Fruehdienste oder maximal 3 Spaetdienste pro Monat).

---

## 3. Auto-Scheduler & 1-Klick "Rest automatisch ergaenzen"

### Mehrwochen-Auto-Scheduler (`/facilities/{facilityId}/automation/auto-schedule`)

Der Auto-Scheduler erstellt auf Knopfdruck einen vollstaendigen Dienstplan-Entwurf fuer eine einzelne Woche oder einen ganzen Wochenbereich (z. B. KW 10 bis KW 14):

1. Waehle Start- und End-Kalenderwoche sowie den Konfliktmodus (vorhandene Eintraege schuetzen oder neu verteilen).
2. **Strikte Wochenend-Schutzregel (Standard: nur Montag bis Freitag):** Selbst wenn fuer eine Woche bereits Samstag/Sonntag eingeblendet oder manuelle Event-Schichten eingetragen sind, plant der Auto-Scheduler standardmaessig **ausschliesslich Montag bis Freitag**. Samstag und Sonntag bleiben 100 % manuell und bestehende Wochenend-Schichten werden niemals ueberschrieben oder geloescht - ihre Ruhezeiten (z. B. Sonntagabend -> Montagfrueh bzw. Freitagabend -> Samstagfrueh) werden vom Solver dennoch exakt beruecksichtigt.
3. **Explizites Einzel-Opt-In fuer Ausnahmen:** Nur wenn fuer diesen konkreten Lauf ausdruecklich die standardmaessig deaktivierte Checkbox **"Wochenende (Sa/So) ausnahmsweise automatisch mitplanen"** angehakt wird, darf der Auto-Scheduler zusaetzlich offene Samstags-/Sonntagsluecken (gemass Wochenend-Besetzungsregeln) ergaenzen - ebenfalls ohne jemals vorhandene manuelle Wochenend-Schichten zu ueberschreiben.
4. Klicke auf **"Vorschlag berechnen"**. Der Solver beruecksichtigt Vertragsphasen, individuelle Tagesstunden, Nicht-Einrichtungstage (`Frei`/`IT-Tag`), das **3-Stufen-Gleitzeitmodell**, Urlaube/Abwesenheiten, Besetzungsregeln, Qualifikationen, Fairness-Historie (inkl. Freitags-Spaetdienste), Ruhezeiten ueber Wochenendgrenzen hinweg und Monatslimits und zeigt die Vorschau als **`Vorschlag #1`**:
   - **Reine Gleitzeit:** Wird vom Auto-Scheduler **niemals** in feste Kita-Gruppenschichten verplant (bestehende Abwesenheiten und Ereignisse bleiben erhalten).
   - **Hybrid / Teil-Gleitzeit:** Der Solver reserviert zuerst alle **festen Gleitzeit-Wochentage** (z. B. `Mi -> IT`, sofern dort kein geschuetzter manueller Dienst, Feiertag oder volle Abwesenheit liegt) als Gleitzeittag ohne Gruppenbesetzung (`Auto`-Markierung). Anschliessend platziert er alle **flexiblen Gleitzeit-Bausteine** (z. B. `1 Tag aus [Di, Mi, Do] -> Homeoffice`) gezielt auf den Wochentag mit der groessten verbleibenden Besetzungsreserve / dem geringsten Besetzungsdefizit und plant auf den verbleibenden Vertragstagen regulaere Kita-Schichten. Auch beim **"Alternative berechnen (neu auswuerfeln)"** / **"Rest neu auswuerfeln"** (`variationSeed`) werden flexible Gleitzeittage deterministisch mitvariiert, waehrend manuell gespeicherte Schichten und manuell geaenderte Gleitzeittage 100 % geschuetzt bleiben.
5. **Alternativen erzeugen ("Alternative berechnen (neu auswuerfeln)"):** Gefaellt die erste Verteilung noch nicht, klicke direkt neben **"Entwurf in Dienstplan uebernehmen"** auf **"Alternative berechnen (neu auswuerfeln)"**. Der Solver erzeugt mit erhoehtem deterministischem Variations-Seed (`Vorschlag #2`, `Vorschlag #3`, ...) eine neue gueltige Alternative unter identischen Wochen-, Konflikt- und Wochenend-Einstellungen - saemtliche harten Gesetzes- und Besetzungsregeln (ArbZG/JArbSchG-Pausen, 11h/12h-Ruhezeiten, Qualifikationen, Monatslimits, Wochenend-Schutzregel) sowie alle manuellen Schichten bleiben zu 100 % geschuetzt. Befinden sich im Zielzeitraum bereits frueher uebernommene `"Auto"`-Dienste im Entwurf, weist ein deutlicher Hinweis darauf hin, dass beim Neuberechnen und Uebernehmen ausschliesslich diese frueheren `"Auto"`-Dienste ersetzt werden, waehrend manuelle, manuell bearbeitete und freigegebene Schichten unveraendert erhalten bleiben.
6. Pruefe den Entwurf inklusive Diagnose-Hinweisen (z. B. verbleibende Besetzungsluecken oder erreichte Monatslimits).
7. Klicke auf **"Entwurf in Dienstplan uebernehmen"**, um die Dienste in den Arbeitsentwurf der betroffenen Kalenderwochen zu uebernehmen (neu erzeugte Zellen erhalten dabei die interne `"Auto"`-Markierung; fuer Mitarbeitende bleibt der Entwurf unsichtbar bis zur Freigabe ueber **"Freigeben & Benachrichtigen"**), oder auf **"Verwerfen"**, um nichts zu aendern.

### 1-Klick "Rest automatisch ergaenzen", "Rest neu auswuerfeln" & "Auto-Dienste verwerfen" (direkt in der Wochenmatrix)

Wenn du wichtige Eckpunkte (Urlaube, feste Frueh-/Spaetdienste, Termine oder ein manuelles Sommerfest am Samstag) bereits in der Woche eingetragen hast, klicke direkt in der Automatisierungs-Zeile der Planungsmatrix auf **"Rest automatisch ergaenzen"**:

- Alle bereits gesetzten manuellen Schichten (inklusive manueller Samstags- und Sonntagsschichten), Abwesenheiten und Tagesnotizen bleiben **100 % unveraendert**.
- Alle neu erzeugten Entwurfszellen werden mit einem dezenten **`Auto`**-Badge markiert.
- **Automatischer Schutz bei manuellem Bearbeiten oder Freigeben:** Sobald du eine `"Auto"`-Zelle manuell anpasst (z. B. Beginn, Ende, Zeitbloecke, Tagesnotiz oder Ereignisse aenderst) und speicherst, wird diese Zelle automatisch zu einer **geschuetzten manuellen Schicht** (der `"Auto"`-Badge verschwindet). Ebenso werden beim Freigeben ueber **"Freigeben & Benachrichtigen"** (einzeln oder per Sammel-Freigabe) alle `"Auto"`-Markierungen der Woche entfernt, sodass bereits freigegebene Dienste spaeter niemals versehentlich verworfen oder neu ausgewuerfelt werden koennen.
- **"Rest neu auswuerfeln":** Sobald `"Auto"`-Dienste im Entwurf vorhanden sind, erzeugt jeder Klick auf **"Rest neu auswuerfeln"** eine neue deterministische Alternative (`Vorschlag #2`, `#3`, ...). Dabei werden ausschliesslich die noch als `"Auto"` markierten Entwurfszellen neu verteilt - alle manuell geplanten, manuell nachbearbeiteten und freigegebenen Dienste sowie alle Abwesenheiten bleiben 100 % unberuehrt.
- **"Auto-Dienste verwerfen":** Entfernt per CSRF-geschuetzter Aktion ausschliesslich alle `"Auto"`-Entwurfszellen dieser Kalenderwoche (sowohl gespeicherte als auch noch ungespeicherte in der Ansicht), waehrend alle manuellen Schichten, Abwesenheiten, Einrichtungs-Tageshinweise und ein eventuell bereits bestehender freigegebener Wochenstand vollstaendig erhalten bleiben. Keine dieser Aktionen versendet Benachrichtigungen oder E-Mails an Mitarbeitende.
- **Standardmaessig ausschliesslich Montag bis Freitag:** Ohne ausdrueckliches Opt-In werden auch bei eingeblendeten Wochenendspalten **keine** neuen Schichten an Samstag oder Sonntag automatisch erzeugt.
- **Optionales Wochen-Opt-In:** Sind Samstag und Sonntag in der Matrix sichtbar, erscheint direkt neben dem Button die standardmaessig deaktivierte Checkbox **"Wochenende (Sa/So) ausnahmsweise automatisch mitplanen"**. Erst nach manuellem Anhaken plant **"Rest automatisch ergaenzen"** bzw. **"Rest neu auswuerfeln"** fuer genau diesen einen Lauf auch offene Wochenend-Bedarfe mit ein.
- Anschliessend pruefst du das Ergebnis in der Matrix, speicherst es als Entwurf (**"Woche speichern"**) und gibst die Woche nach Abschluss der Planung ueber **"Freigeben & Benachrichtigen"** fuer das Team frei.

---

## 4. Zweistufiger Entwurf- & Freigabe-Ablauf ("Woche speichern" vs. "Freigeben & Benachrichtigen")

Damit Planerinnen und Leitungen in Ruhe mehrtaegig an neuen Wochenplaenen arbeiten, Schichten verschieben oder den Auto-Scheduler testen koennen, ohne Mitarbeitende durch halbfertige Zwischenstaende zu verunsichern oder vorzeitig E-Mails auszuloesen, trennt die Anwendung strikt zwischen **privatem Arbeitsentwurf** und **freigegebenem Dienstplan**:

### Die vier Wochen-Statusstufen in der Planungsmatrix

Oberhalb der Wochen-Planungsmatrix zeigt eine kompakte Statusleiste (`Freigabestatus`) fuer Planerinnen und Leitungen jederzeit eindeutig den Zustand der aktuellen Kalenderwoche an:

1. **`Nicht geplant` (Leer):** Fuer diese Woche existieren noch weder Entwurfsdaten noch ein freigegebener Stand.
2. **`Entwurf - noch nicht freigegeben`:** Die Woche wurde bereits geplant und gespeichert (oder per Vorlage / Auto-Scheduler befuellt), aber noch **nie** fuer Mitarbeitende freigegeben.
3. **`Geaendert - Aenderungen nicht freigegeben`:** Die Woche wurde bereits frueher freigegeben, enthaelt jedoch im aktuellen Arbeitsentwurf noch nicht freigegebene Aenderungen gegenueber dem letzten freigegebenen Stand (inkl. Zeitstempel der letzten Freigabe und Anzahl der geaenderten Zellen).
4. **`Freigegeben`:** Der aktuelle Arbeitsentwurf stimmt zu 100 % mit dem fuer Mitarbeitende freigegebenen Stand ueberein (inkl. Freigabe-Zeitstempel).

### Aktion 1: "Woche speichern" (privater Arbeitsentwurf - ZERO Benachrichtigungen)

- **Speichert ausschliesslich im Arbeitsentwurf:** Ein Klick auf **"Woche speichern"** (sowie Vorlagen, wiederkehrende Muster, Rotationen, Auto-Scheduler-"Entwurf uebernehmen" und "Rest automatisch ergaenzen") speichert die Planung **nur** im internen Arbeitsentwurf der Woche. Der zuletzt freigegebene Stand fuer Mitarbeitende bleibt davon vollstaendig unberuehrt.
- **Keine Benachrichtigungen und keine E-Mails:** Beim Speichern eines Entwurfs werden **weder** In-App-Benachrichtigungen (Glocke) **noch** E-Mails an Mitarbeitende versendet. Die Bestaetigungsmeldung weist ausdruecklich darauf hin (`"Entwurf gespeichert (noch nicht fuer Mitarbeitende freigegeben)."` bzw. `"Aenderungen als Entwurf gespeichert (noch nicht freigegeben)."`).
- **Zellen-genaue Hervorhebung unveroeffentlichter Aenderungen:** In der Wochenmatrix werden alle Zellen, die noch nicht freigegeben wurden, unmittelbar visuell hervorgehoben (dezent amberfarbene Markierung + Indikator-Punkt und zuganglicher Tooltip):
  - In einer **`Entwurf`**-Woche markiert das System jede geplante Zelle als **`Entwurf`**.
  - In einer **`Geaendert`**-Woche markiert das System **exakt diejenigen einzelnen Zellen** (und ggf. Einrichtungs-Tageshinweise), die vom letzten freigegebenen Stand abweichen (hinzugefuegte, geaenderte oder entfernte Schichten/Notizen/Ereignisse) als **`Geaendert`** - bereits waehrend der Live-Bearbeitung noch vor dem naechsten Speichern.

### Strikte Sichtbarkeitstrennung fuer Mitarbeitende, Berichte & Kiosk

- **Planerinnen, Leitung, Traeger & Administration** arbeiten stets im aktuellen **Arbeitsentwurf** und sehen sofort den Wochen-Status sowie alle unveroeffentlichten Zellen-Differenzen.
- **Mitarbeitende (`ROLE_MITARBEITER`)** sehen im Wochenplan (`/schedule`), im Bereichs-/Etagenplan (`/reports/areas`), im persoenlichen Einsatzplan (`/reports/employee-schedule`), in der eigenen Monats-Zeiterfassung, auf dem Heute-Dashboard, in der persoenlichen Stempeluhr (`/time-tracking`) sowie am **Einrichtungs-Kiosk (`/kiosk/{facilityId}/punch` inkl. "Heute & Naechster Dienst")** ausnahmslos den **zuletzt freigegebenen Stand**:
  - Wurde eine Woche noch nie freigegeben (`Entwurf`), sehen Mitarbeitende keinerlei Entwurfsschichten, sondern den ruhigen Hinweis: **`"Fuer diese Woche wurde noch kein Dienstplan freigegeben."`**
  - Wurde eine bereits freigegebene Woche spaeter im Entwurf bearbeitet (`Geaendert`), sehen Mitarbeitende und Kiosk so lange weiterhin verlaesslich den **bisherigen freigegebenen Stand**, bis die Planerin die Aenderungen ueber **"Freigeben & Benachrichtigen"** offiziell freigibt.
  - Genehmigte **Abwesenheitsantraege**, **Krankmeldungen**, freigegebene **Diensttausche / Zeitanpassungen**, **Mitarbeiter-Selbsteintragungen** (`/my-events`) sowie **Zeiterfassungs-Bemerkungen** auf bereits freigegebenen Wochen werden direkt punktgenau auch im freigegebenen Stand nachgefuehrt, sodass bestaetigte Aenderungen sofort wirksam bleiben, ohne andere unveroeffentlichte Entwurfszellen versehentlich mitzuveroeffentlichen.

### Aktion 2: "Freigeben & Benachrichtigen" (Freigabe, Diff-Benachrichtigungen & 1-zu-1-E-Mails)

Sobald eine Kalenderwoche vollstaendig geplant (oder nachbearbeitet) und geprueft ist, klicke in der Wochenmatrix auf **"Freigeben & Benachrichtigen"**. Direkt neben dem Button sowie prominent im Bestaetigungsdialog zeigt ein gut sichtbarer Hinweis-Badge den aktuell fuer diese Einrichtung aktiven Versandumfang (z. B. **`Versandumfang: Eigener Bereich / Etage (Kolleginnen anonymisiert, Einzel-E-Mails)`**), sodass Planerinnen vor dem Ausloesen jederzeit exakt sehen, was versendet wird:

- **Einfrieren & Freischalten:** Mit der Bestaetigung wird der aktuelle Arbeitsentwurf als neuer freigegebener Stand der Woche uebernommen, der Status wechselt sofort auf **`Freigegeben`**, alle Entwurfs-/Aenderungs-Markierungen in der Matrix verschwinden und alle Mitarbeitenden sowie der Stempeluhr-Kiosk sehen ab diesem Moment sofort den neuen Stand.
- **Erst-Freigabe vs. erneute Freigabe nach Aenderungen (Diff-aware):**
  - **Erst-Freigabe (`Entwurf -> Freigegeben`):** Alle aktiven, verknuepften Mitarbeitenden der Einrichtung erhalten eine In-App-Benachrichtigung (`"Dienstplan KW XX/YYYY freigegeben"`) in ihrer Glocke (`/notifications`) sowie - bei aktivem Mail-Ausgang, aktiviertem Trigger `schedule_publish`, gueltiger nicht-fiktiver Adresse und persoenlichem Opt-In unter `/account/security` - ihre individuelle 1-zu-1-Dienstplan-E-Mail im konfigurierten Versandumfang.
  - **Erneute Freigabe nach Aenderungen (`Geaendert -> Freigegeben`):** Das System ermittelt fuer jede Mitarbeiterin die exakten Tages-Differenzen gegenueber dem **vorherigen freigegebenen Stand** (z. B. `Di: 08:00-15:00 -> 10:00-17:00`). Nur Mitarbeitende, deren eigener Plan sich tatsaechlich geaendert hat, erhalten eine praezise Aenderungs-Benachrichtigung (`"Dein Dienstplan wurde geaendert"`) in der Glocke. Beim E-Mail-Versand erhalten im Standard-Umfang **`Nur eigener Dienstplan`** ausschliesslich die von Aenderungen betroffenen, berechtigten Mitarbeitenden eine Aenderungs-E-Mail mit konkreter Zusammenfassung; in den Team-Umfaengen **`Eigener Bereich`** bzw. **`Gesamte Einrichtung`** erhalten berechtigte Opt-In-Empfaengerinnen der betroffenen Bereiche bzw. Einrichtung den aktualisierten Teamplan (inkl. persoenlicher Aenderungs-Zusammenfassung, falls der eigene Plan betroffen war).
- **Schutz vor Doppelversand (No-Op-Guard):** Befindet sich die Woche bereits im Status **`Freigegeben`** ohne unveroeffentlichte Aenderungen, verhindert das System versehentliche Doppel-Benachrichtigungen mit dem Hinweis **`"Aktueller Stand bereits freigegeben - keine unveroeffentlichten Aenderungen vorhanden."`**. Fuer Ausnahmefaelle (z. B. nach Aenderung der E-Mail-Einstellungen) steht im Dialog eine bewusst unmarkierte Checkbox **`"Aktuellen freigegebenen Stand trotzdem erneut benachrichtigen / versenden"`** bereit.
- **Strikte 1-zu-1-Einzel-E-Mail-Privatsphaere (staerker als BCC):** Deaktivierte oder abgelaufene Konten erhalten niemals Benachrichtigungen oder E-Mails. Fuer jede empfangsberechtigte Person versendet das System **eine eigene 1-zu-1-Einzel-E-Mail** mit ausschliesslich dieser einen Adresse im `To:`-Feld (ohne `Cc:`, ohne `Bcc:`, ohne Sammelverteiler). Keine Kollegin sieht jemals die E-Mail-Adresse einer anderen Person - weder in den Mail-Headern noch im HTML- oder Textteil.
- **Die drei konfigurierbaren Versandumfaenge** (zentral als Traeger-Standard unter `/carriers` mit optionaler Einrichtungs-Abweichung bzw. Traeger-Sperre unter `/facilities/{id}/settings`):
  1. **`Nur eigener Dienstplan (Datenschutz-Standard)`** _(Voreinstellung)_: Die E-Mail enthaelt ausschliesslich die eigenen geplanten Schichten (alle Zeitbloecke Block 1, Block 2, Block 3+ sowie ggf. Samstag/Sonntag), eigenen Tagesnotizen, eigenen oeffentlichen Tagesereignisse und Einrichtungs-Tageshinweise. Es werden keinerlei Daten von Kolleginnen enthalten.
  2. **`Eigener Bereich / Etage (Kolleginnen nur mit Kurznamen)`:** Oben stehen hervorgehoben die eigenen persoenlichen Dienstzeiten; darunter folgt eine kompakte Wochenuebersicht aller aktiven Mitarbeitenden desselben Stammbereichs (`Mo-Fr`, sowie `Sa/So` ausschliesslich dann, wenn die Woche Wochenend-Eintraege enthaelt). Ist einer Person kein Stammbereich zugeordnet, faellt das System datenschutzsicher automatisch auf `"Nur eigener Dienstplan"` zurueck, ohne andere Bereiche offenzulegen.
  3. **`Gesamte Einrichtung (alle Bereiche, Kolleginnen nur mit Kurznamen)`:** Oben stehen die eigenen persoenlichen Dienstzeiten; darunter folgt eine nach Bereichen/Etagen gruppierte, kompakte Wochenuebersicht aller aktiven Mitarbeitenden der Einrichtung (inkl. Gruppe `"Ohne Bereich"`, falls vorhanden; `Mo-Fr` plus `Sa/So` nur bei vorhandenen Wochenend-Eintraegen).
- **Harte DSGVO-Maskierungsregeln fuer alle Kolleginnen-Zeilen (in HTML- und Reintext-Teil identisch):**
  - **Name:** Ausschliesslich der oeffentliche Kurz-/Rufname (`shortName`, Fallback `displayName`) - niemals voller Rechtsname bei gesetztem Kurznamen, niemals Personalnummer, E-Mail-Adresse, Geburtsdatum oder Vertragsstunden.
  - **Sichtbare Inhalte:** Ausschliesslich geplante Arbeitszeitfenster (z. B. `07:30-15:30`, mehrere Bloecke sauber getrennt) sowie rein operative Bereichs-Wechsel (`Springen -> Etage 2`).
  - **Streng entfernt / neutralisiert:** Saemtliche Krankheits- und sensiblen Abwesenheitscodes (`K`, `KK`, `KA`, `KO`, `BU`, `Krank`, `Kind krank`, `Kur`, `Beschaeftigungsverbot` usw.) **sowie** regulaere Abwesenheiten (`Urlaub`, `AZV`, `RT`, `Frei`, `Fortbildung` usw.) erscheinen einheitlich und neutral als **`Abwesend`** (bzw. **`-`** ohne Eintrag) - niemand kann Urlaub, Krankheit, AZV oder Fortbildung einer Kollegin unterscheiden. Alle privaten Tagesnotizen, Zeiterfassungs-Bemerkungen (`timesheetRemarkOverride`), MPA-/Privatnotizen sowie saemtliche Stunden-, Ueberstunden-, Urlaubs-, AZV-, RT- und Gutschrift-Salden der Kolleginnen werden vollstaendig entfernt.

### Kalender-Freigabe-Uebersicht & Sammel-Freigabe (`/facilities/{facilityId}/schedule/releases`)

Ueber den Button **"Freigabe-Uebersicht"** im Kopf des Wochenplans sowie in der linken Seitennavigation (Gruppe **"Dienstplanung"** -> **"Freigabe-Uebersicht"**) erreichen Planerinnen, Leitungen, Traeger (mit Planungsrecht) und Administration eine vollstaendige Jahresuebersicht aller **52 bzw. 53 ISO-Kalenderwochen** eines frei waehlbaren Jahres (Mitarbeitende ohne Planungsrecht erhalten `403 Forbidden`):

- **Monatsweise Kalenderkarten im 2- bis 3-Spalten-Raster mit eindeutiger Farbcodierung:** Alle Kalenderwochen des gewaehlten Jahres werden nach Monaten (`Januar` bis `Dezember`) gruppiert (auf Full-HD/UHD als uebersichtliches 2- bis 3-spaltiges Monatsraster) und zeigen Zeitraum (`TT.MM. - TT.MM.`), Anzahl geplanter Eintraege, ggf. Wochenend-Badge (`Sa/So`) sowie ihren aktuellen Status:
  1. **Freigegeben (`Published`):** Ruhige weisse Karte mit gruenem Akzentrand links, gruenem Haekchen-Badge und Zeitstempel - der Arbeitsentwurf entspricht exakt dem freigegebenen Stand.
  2. **Entwurf - noch nicht freigegeben (`Draft`):** Ruhige blau-pastell getoente Karte (Calm Steel Blue Akzentrand links) - Planung wurde begonnen/gespeichert, ist fuer Mitarbeitende aber noch nicht freigegeben.
  3. **Geaendert - Aenderungen nicht freigegeben (`ModifiedAfterPublish`):** Ruhige bernstein-/orangefarbene Karte mit Aenderungszaehler (z. B. `3 Aenderungen`) - bereits frueher freigegeben, enthaelt jedoch neuere unveroeffentlichte Aenderungen.
  4. **Nicht geplant (`Empty`):** Dezent hellgraue, gestrichelte Karte - noch keine Dienste hinterlegt.
- **Schnellfilter-Pills:** Mit einem Klick filterst du die Jahresuebersicht auf **"Alle Wochen"**, **"Offen (Entwurf & Geaendert)"** (zeigt gezielt nur freigabebeduerftige Wochen), **"Nur Entwuerfe"**, **"Nur Geaenderte"** oder **"Freigegeben"** (funktioniert sowohl clientseitig ohne Neuladen als auch per URL-Parameter `?filter=`).
- **Direkt-Sprung per Stift-Symbol:** Jede Wochenkarte besitzt rechts oben ein barrierefreies Stift-Symbol (`"Im Wochenplan bearbeiten"`, auf Touch-Geraeten `>= 44px`), das mit einem Klick direkt in den Bearbeitungsmodus der jeweiligen Woche (`/facilities/{facilityId}/schedule?year=JJJJ&week=KW`) fuehrt.
- **Mehrfachauswahl & mitlaufende (sticky) Sammel-Freigabe-Leiste ("Ausgewaehlte Wochen freigeben & benachrichtigen"):**
  - Alle offenen Wochen (`Entwurf` oder `Geaendert`) tragen ein Auswahlkaestchen (`weeks[]`); ueber die am unteren Bildschirmrand mitlaufende **Sticky Bulk-Aktionsleiste** mit **"Alle offenen auswaehlen"** und **"Auswahl aufheben"** lassen sich ganze Planungsbloecke auch beim Scrollen jederzeit bequem markieren und freigeben.
  - Ein Klick auf **"Ausgewaehlte Wochen freigeben & benachrichtigen"** oeffnet einen Bestaetigungsdialog mit der exakten Liste der markierten Kalenderwochen, dem aktiven E-Mail-Versandumfang und einem optionalen Hinweistext.
  - **Anti-Spam-Buendelung im Datenbank-Modus:** Werden mehrere Wochen gemeinsam freigegeben (z. B. KW 01 bis KW 04), erhaelt jede berechtigte aktive Mitarbeiterin genau **eine gebuendelte In-App-Benachrichtigung** (z. B. `"Dienstplaene freigegeben: KW 01/2027, KW 02/2027, KW 03/2027"`) sowie bei aktivem E-Mail-Opt-In genau **eine gebuendelte 1-zu-1-Einzel-E-Mail** mit allen freigegebenen Wochen in chronologischer Reihenfolge - unter strikter Einhaltung der 13A-Aktivkonto-Pruefung und 13C-DSGVO-Kollegenmaskierung (keine Einzel-Spam-Flut, keine fremden E-Mail-Adressen). Ist nur eine einzelne Woche markiert, verhaelt sich der Versand identisch zur Einzelfreigabe.
  - **Volle Dual-Storage-Unterstuetzung (Datei-/ZIP-Modus):** Auch im Datei-/ZIP-Modus koennen mehrere Wochen gesammelt als freigegeben markiert werden (ohne E-Mail-Versand; der aktualisierte Stand wird in der Sitzung markiert und steht sofort zum `.zip`-Download bereit).
- **Legende unterhalb der Kalenderuebersicht:** Erklaert alle vier Wochenstatus-Farben, das Stift-Symbol, das Auswahlkaestchen sowie die Abkuerzungen `KW` (Kalenderwoche) und `Sa/So` (Wochenend-Event eingeplant).

---

## 5. Diensttausch ("Tauschen"), "Zeit anpassen" & Arbeitszeitkorrektur

### Diensttausch mit optionaler Zeitanpassung bei unterschiedlichen Schichtlaengen (`/facilities/{facilityId}/schedule/changes`)

Im Datenbank-Modus stehen Mitarbeitenden direkt im Wochenplan zwei Aktions-Buttons zur Verfuegung:

- **"Tauschen" (Diensttausch - auch bei ungleichen Schichtlaengen, z. B. `6 h` vs. `8 h`):**
  1. Mitarbeitende markieren genau 1 eigene Schicht sowie 1 Kollegen-Schicht im Wochenplan und klicken auf **"Tauschen"**.
  2. Im Dialog **`#direct-shift-swap-dialog`** zeigt ein uebersichtlicher **2-Spalten-Vergleich** (`Mein Dienst` vs. `Dienst von <Kollegin/Kollege>`) fuer beide Seiten Datum, Wochentag, genaue Schichtzeit (`HH:MM-HH:MM`) und Netto-Dauer (`tabular-nums`, z. B. `06:00 h` vs. `08:00 h`):
     - **Gleiche Schichtdauer (`Differenz = 0:00 h`):** Das Zeitanpassungsfeld bleibt automatisch ausgeblendet, sodass der Tausch reibungslos mit **1 Klick** abgeschickt wird.
     - **Unterschiedliche Schichtdauer (z. B. `07:30-13:30` = `06:00 h` gegen `08:00-16:30` = `08:00 h`):** Ein ruhiger Hinweis nennt die exakte Differenz (`Unterschiedliche Schichtdauer (Differenz: 02:00 h) - Zeiten koennen optional fuer den Tausch angepasst werden.`) und blendet automatisch optionale `<input type="time">`-Felder fuer **beide Seiten** ein (`Meine gewuenschte Arbeitszeit` und `Vorgeschlagene Arbeitszeit fuer <Kollegin/Kollege>`, jeweils mit den getauschten Ausgangszeiten vorbelegt und frei anpassbar, z. B. `08:00-14:00` fuer 6 h und `07:30-16:00` fuer 8 h). Ueber das Haekchen **"Zeiten beim Tausch optional anpassen"** laesst sich die Anpassung bei Bedarf jederzeit wieder deaktivieren, um den Tausch 1-zu-1 unveraendert vorzuschlagen.
  3. Die angefragte Person erhaelt eine Meldung in der Benachrichtigungs-Glocke (bei angepassten Zeiten klar mit **`inkl. Zeitanpassung`** markiert, optional zusaetzlich per E-Mail) und sieht unter `/facilities/{facilityId}/schedule/changes` transparent das Badge **`Zeitanpassung`**, die Stundendifferenz (`Diff: 2:00 h`) sowie alle alten und vorgeschlagenen Zeiten (`Original -> Neu`), bevor sie **zustimmt** oder **ablehnt**.
  4. Dienstplaner und Einrichtungsleitung sehen unter **"Tausch & Freigaben"** dieselbe klare Gegenueberstellung samt Besetzungspruefung und koennen offene Tausche ebenfalls direkt bestaetigen oder ablehnen.
  5. Mit der Zustimmung bzw. Freigabe werden die (ggf. angepassten) Schichtzeiten automatisch fuer beide Mitarbeitenden im Wochenplan und - bei bereits freigegebenen Wochen - unmittelbar im freigegebenen Stand uebernommen (unbeteiligte Tagesereignisse und Notizen bleiben erhalten).
- **"Zeit anpassen" / Krankheitsvertretung / Schichtverlaengerung:**
  - Mitarbeitende koennen eine konkrete Aenderung ihrer geplanten Dienstzeit beantragen (z. B. 30 Minuten frueher beginnen und enden) oder Krankheitsvertretungen/Schichtverlaengerungen melden.
  - Leitung oder Planer pruefen die Besetzungs-Auswirkung und genehmigen oder lehnen mit Begruendung ab.
- **Arbeitszeitkorrektur (Stempeluhr):**
  - Auf derselben Seite **`Tausch & Zeit anpassen`** (`/facilities/{facilityId}/schedule/changes#time-correction-form`) reichen Mitarbeitende bei aktiver Stempeluhr auch ihre **Arbeitszeitkorrekturen** mit Live-Vorschau der gestempelten Tageszeiten und 1-Klick-Uebernahme ein (Details siehe [Kapitel 05 - Stempeluhr, Kiosk & Antraege](05-stempeluhr-kiosk-und-antraege.md)).

---

**Zurueck:** [03 - Stammdaten & Arbeitszeitmodelle](03-stammdaten-und-arbeitszeitmodelle.md) | **Weiter:** [05 - Stempeluhr, Kiosk & Antraege](05-stempeluhr-kiosk-und-antraege.md)
