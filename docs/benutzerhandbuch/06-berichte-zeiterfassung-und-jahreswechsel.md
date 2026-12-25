# 06 - Berichte, Zeiterfassung, Druckansicht, Jahreswechsel & Datenexport

Dieses Kapitel behandelt alle Auswertungen und Druckansichten unter `/facilities/{facilityId}/reports`, den jaehrlichen Saldenuebertrag sowie den modularen, AES-256-passwortgeschuetzten ZIP-Datenexport unter `/facilities/{facilityId}/export`.

---

## 1. Der Berichte-Hub (`/facilities/{facilityId}/reports`)

Der Berichte-Hub buendelt alle druck- und exportfreundlichen Ansichten an einem Ort und bietet oben einen **Jahres-Wahlschalter**, um direkt zwischen beliebigen Jahren (`2025`, `2026`, `2027`, ...) zu wechseln - unabhaengig vom Startjahr in den Einrichtungs-Einstellungen. Zudem zeigt der Kopf den wirksamen **Jahresabschluss-Stichtag** der Einrichtung (z. B. `31.12. (Kalenderjahr)` oder `31.07. (Kita-Jahr)`). Welche Berichte sichtbar sind, richtet sich nach deiner Rolle:

- **Mitarbeitende** sehen ihren persoenlichen **Jahres- & Monatskalender**, ihren eigenen **Einzel-Mitarbeiter-Zeitraumplan** sowie ihre eigene **monatliche Zeiterfassung**.
- **Dienstplaner** sehen zusaetzlich den **Mitarbeiter-Kalender** ihres Zustaendigkeitsbereichs (plus den eigenen Kalender bei verknuepftem Konto), den **Bereichs-/Etagenplan**, die **Funktionsuebersicht** (mit `staff.view_planning_data`, ggf. begrenzt auf ihre freigegebenen Bereiche) und Einzelplaene ihres Zustaendigkeitsbereichs.
- **Einrichtungsleitung, Regionalleitung, Traeger, Admin und Superadmin** haben Zugriff auf alle Berichte inklusive **Mitarbeiter-Kalender (Jahr / Monat)** fuer alle Mitarbeitenden, **Funktionsuebersicht** (Einrichtungs-, Regional- bzw. Organisationsebene inkl. Druck & PDF), **Sammel-Zeiterfassung (Druck & Sammel-PDF fuer alle aktiven Mitarbeitenden eines Monats mit Bereichsfilter)**, **Jahreszusammenfassung** und **Jahreswechsel-Assistent**.

---

## 1a. Mein Kalender & Mitarbeiter-Kalender (LOGA-Stil: 12-Monate-Jahresgrid & Mo-So-Monatskalender)

Ueber **"Mein Kalender"** in der Seitennavigation (`Mein Bereich`), ueber die Karte **"Mitarbeiter-Kalender (Jahr / Monat)"** im Berichte-Hub sowie ueber den 3-Wege-Umschalter **`Jahr | Monat | Woche`** im Wochenplan erreichst du eine ruhige, kalenderbasierte Jahres- und Monatsansicht pro Mitarbeiterin:

- **Einstieg & Ansichten-Umschalter (`Jahr | Monat | Woche`):**
  - `/facilities/{facilityId}/calendar` leitet automatisch auf den aktuellen Monatskalender deines eigenen verknuepften Kontos (bzw. bei unverknuepfter Leitung/Planung auf die erste berechtigte Person) weiter.
  - Ueber den segmentierten Umschalter **`Jahr | Monat | Woche`** im Seitenkopf springst du direkt zwischen **12-Monate-Jahresuebersicht** (`/facilities/{facilityId}/calendar/year/{year}/{staffId}`), **klassischem Mo-So-Monatskalender** (`/facilities/{facilityId}/calendar/month/{year}/{month}/{staffId}`) und **Wochen-Planungsmatrix** (`/facilities/{facilityId}/schedule/{year}/{week}`).
  - Zusaetzlich stehen Schnelllinks fuer **"Heute"**, **"Zeiterfassung / PDF"**, **"Urlaub / Antraege"** und **Browser-Druck (`Drucken`)** bereit. Leitung, Traeger, Admin und bereichsberechtigte Dienstplaner wechseln ueber das Auswahlfeld **"Mitarbeiter/in"** direkt zwischen allen fuer sie freigegebenen Personen.
- **12-Monate-Jahresuebersicht (`/calendar/year/{year}/{staffId}`):**
  - **Jahres-Kennzahlenleiste:** Zeigt kompakt in `tabular-nums` die **Arbeitstage (davon HO)**, **Urlaub (genutzt / Rest)**, **AZV / RT Rest**, **Krankheitstage**, **Gleittage** sowie den aktuellen **Ueberstunden-Saldo** (inkl. Ist/Soll).
  - **12-Monate-Raster:** Zeigt alle 12 Monate des gewaehlten Jahres (3 Spalten x 4 Zeilen ab `1280px`, 2 x 6 auf Tablets, 1 Spalte auf Smartphones) mit klickbarem Monatskopf, Mo-So-Ausrichtung, eindeutigen Pastell-Statusfarben (_Gearbeitet_, _Homeoffice_, _Geplant_, _Gleitzeit_, _Frei / Feiertag_, _Urlaub / AZV / RT_, _Krank_, _Gleittag_), Stahlblau-Rahmen fuer **Heute**, nativem Detail-Tooltip pro Tag und einem praezisen **Termin-Punkt** (`.cal-day-event-dot`) an jedem Tag mit eingetragenen Tagesereignissen (z. B. Fortbildung, Dienstberatung, Elterngespraech, MPA). Ein Klick auf ein Datum oeffnet direkt den passenden Monatskalender und hebt den gewaehlten Tag hervor.
- **Klassischer Mo-So-Monatskalender (`/calendar/month/{year}/{month}/{staffId}`) & Tagesdetail-Dialog:**
  - **Monats-Kennzahlenleiste:** Monats-Soll, Monats-Ist, Monats-Saldo (+/-), Gearbeitete Tage (davon HO) sowie Abwesenheits- und Termintage.
  - **Mo-So-Raster mit klickbarer KW-Spalte:** Links zeigt jede Wochenzeile die klickbare **Kalenderwoche (`KW`)** als Direktsprung in den Wochenplan; auf Smartphones (`< 768px`) schaltet das Raster automatisch auf eine uebersichtliche Tageskarten-Liste ohne horizontalen Ueberlauf um. Jede Tageskachel zeigt Tageszahl, Status-Badge, **`HO`**-Kennzeichnung bei Homeoffice, kompakte Nachtschicht-Kennzeichnungen (**`Nacht (+1)`** am Starttag / **`Vortag`** am Folgetag bei mitternachtsuebergreifenden Schichten), **Plan-Zeile** (`Plan 07:30-15:30` bzw. `Gleitzeit 08:00`), **Ist-Zeile** (`Ist 07:28-15:36` bzw. `20:00-24:00` / `00:00-04:30`) sowie bis zu 2 kompakte **Termin-Pills** (+ Zaehler bei weiteren Terminen).
  - **Tagesdetail-Dialog (`<dialog>`):** Ein Klick auf eine beliebige Tageskachel oeffnet den barrierefreien Tagesdetail-Dialog mit **eingebetteter 2-Spur-SVG-Tagestimeline** (Plan vs. Ist getrennt nach `Vor Ort` / `Homeoffice` inkl. Pausenbalken, `24:00`-Ende bei Nachtschichten und Gleitzeit-Fortschritt), Badges **`Nachtuebergreifend (Folgetag)`** / **`Nachtuebergreifend (Vortag)`**, vollstaendigem Soll-/Ist-/Pausen-/Saldo-Vergleich, allen Einzelbloecken und Stempelsegmenten, vollstaendiger Termin- & Notizliste sowie direkten Aktions-Links (`Woche oeffnen`, `Antrag stellen`, `Zur Stempeluhr`).
- **Strikter Datenschutz & Freigabe-Schutz (DSGVO):**
  - **Mitarbeitende (`ROLE_MITARBEITER`)** duerfen ausschliesslich ihren eigenen verknuepften Kalender einsehen (jeder Zugriff auf fremde `staffId` wird mit `HTTP 403` abgewiesen). Unveroeffentlichte Entwurfswochen werden niemals vorzeitig angezeigt (strikte Beschraenkung auf `publishedSnapshot` fuer Dienstplan-Schichten, waehrend eigene Stempelzeiten, genehmigte Abwesenheiten und eigene eingereichte Tagesereignisse vollstaendig sichtbar bleiben).
  - **Persoenliche Notizen (`privateNote`)** an Tagesereignissen sind ausschliesslich im eigenen Kalender der jeweiligen Mitarbeiterin sichtbar und werden fuer Einrichtungsleitung, Dienstplaner, Traeger und Administration niemals angezeigt.
  - **Bereichsbeschraenkte Dienstplaner (`ROLE_PLANER`)** koennen ihren eigenen Kalender sowie den Kalender der Mitarbeitenden innerhalb ihrer zugewiesenen Bereiche einsehen (Mitarbeitende ausserhalb des Bereichs liefern `HTTP 403`).

---

## 2. Bereichs-/Etagenplan (`/facilities/{facilityId}/reports/areas/{year}/{week}`)

Der Bereichs-/Etagenplan ist fuer den Aushang in den Gruppen und Etagen optimiert:

- **Klare Bereichs-Gruppierung & Mehrjahres-Navigation:** Zeigt jede Gruppe / Etage als eigenen Block fuer die gewaehlte Kalenderwoche (standardmaessig kompakt **Mo-Fr** fuer uebersichtliche Aushaenge; sobald fuer die Woche Samstags- oder Sonntagseintraege vorhanden sind oder `?weekend=1` gewaehlt wird, werden **Samstag & Sonntag** automatisch mit eingeblendet). Ueber die Jahres- und KW-Auswahl sowie die Vor-/Zurueck-Pfeile (inkl. Jahresgrenzen-Uebergang z. B. `KW 53/2026 -> KW 01/2027`) sind alle Jahre direkt erreichbar.
- **Hin- und Her-Springen transparent dargestellt:** Hilft eine Fachkraft ueber ein Tagesereignis `Springen / Aushelfen` in einer anderen Gruppe aus, markiert der Plan den Einsatz kompakt sowohl im Stammbereich (Abgang mit Zielkuerzel) als auch im Zielbereich (Zugang mit Herkunft und Zeitfenster).
- **Kompaktes Layout & Besetzungs-Uebersicht:** Zeigt kompakte Zeitangaben, Kurznotizen und optional die Besetzungssituation pro Tag. Sensible Krankheitsgruende bleiben in oeffentlichen Aushang-Ansichten datenschutzkonform geschuetzt.

---

## 3. Einzel-Mitarbeiter-Zeitraumplan (`/facilities/{facilityId}/reports/employee-schedule/{staffId}`)

Diese Ansicht erstellt fuer eine einzelne Person einen uebersichtlichen Einsatzplan ueber einen frei waehlbaren Zeitraum (z. B. 2 Wochen, 4 Wochen oder ein ganzer Monat):

- Ideal zum Ausdrucken, Abheften oder schnellen Nachschauen am Smartphone.
- Listet alle Dienste (inkl. mehrerer Zeitbloecke pro Tag sowie geplanter Samstags-/Sonntags-Veranstaltungen, sobald Eintraege vorhanden sind), Tagesereignisse und oeffentlichen Hinweise wochenweise gegliedert auf.

---

## 4. Monatliche Zeiterfassung (`/facilities/{facilityId}/reports/timesheet/{staffId}/{year}/{month}`)

Die monatliche Zeiterfassung bereitet einen kompletten Kalendermonat tabellarisch auf - exakt fuer Pruefung, Unterschrift und Ablage:

- **Freie Jahres- & Monatsauswahl inkl. Stichtags-Uebertrag:** In der Werkzeugleiste lassen sich Jahr und Monat frei waehlen (z. B. Dezember `2026`, Januar `2027`). Der Uebertrag aus den Vormonaten berechnet sich automatisch ab dem Beginn der aktiven Abrechnungsperiode (ab `01.01.` bei Kalenderjahr `31.12.` bzw. ab `01.08.` bei Kita-Jahr `31.07.`, sodass im Kita-Jahr der Uebertrag von Dezember nahtlos in den Januar uebernommen wird).
- **Dynamischer Monatsstatus:** Zeigt auf einen Blick, ob der Monat vollstaendig geplant/gestempelt ist, noch offene Tage enthaelt oder welche Berechnungsgrundlage (Dienstplan vs. abgerechnete Stempelzeiten) gilt.
- **Uebersichtliches 10-Spalten-Layout (`table-layout: fixed`, 100 % DIN-A4-Breite in Web, Druck & PDF):**
  1. **`Datum`:** Kompaktes deutsches Datum mit Wochentag (`17.12.2026 Do`, `tabular-nums`).
  2. **`Arbeitszeiten`:** Gekoppelte `HH:MM-HH:MM`-Zeitpaare ohne Zeilenumbruch innerhalb eines Paares sowie direkter `[HO]`-Kennzeichnung am jeweiligen Homeoffice-Block. Bei 1-2 Bloecken uebersichtlich untereinander; bei **3 oder mehr Bloecken** platzsparend als **2 Paare pro Zeile** (z. B. `07:30-09:00 · 09:30-11:15` / `11:45-14:30 · 15:00-16:00 [HO]`). Vergessene Ausstempelungen zeigen zusaetzlich `HH:MM-? (offen)`; vergangene unbestempelte regulaere Arbeitstage ab dem Einrichtungs-Startdatum `Stempeluhr aktiv ab` (`time_tracking_enabled_from`) zeigen klar **`Nicht gestempelt`** (kein stilles Zurueckfallen auf Planzeiten, `Ist = 00:00`, `+/- = -Tagessoll`, im Web mit Direktlink `Korrektur beantragen` bzw. `Korrigieren`); inaktive Tage zeigen `-`, freie Wochenenden `Wochenende`.
  3. **`Pausenzeit`:** Exakte gestempelte Pausen-Zeitfenster (z. B. `12:00-12:30` oder `08:15-08:30, 12:30-12:45`), `Auto` ausschliesslich an reinen Dienstplan-Tagen mit automatischem gesetzlichem Pausenabzug ohne gestempelte Einzelintervalle oder `-` (an gestempelten Tagen ohne genommene Pause sowie an `Nicht gestempelt`-Tagen erscheint stets `-`, niemals `Auto`).
  4. **`Pause`:** Gesamte wirksam abgezogene Pausenminuten (z. B. `30 m`) oder `-` (im Monatsfuss bewusst **ohne** irrefuehrende Pausensumme).
  5. **`Wo.-Std.`:** Exakte vertragliche Wochenstunden fuer genau diesen Kalendertag (unterstuetzt untermonatige Vertragsphasen-Wechsel).
  6. **`Soll`:** Vertragliches Tages-Soll (`08:00`).
  7. **`Ist`:** Angerechnete Tages-Nettozeit (`08:15`; `00:00` bei `Nicht gestempelt`).
  8. **`+/-`:** Tagesdifferenz (`+00:15`, `-00:30`).
  9. **`Zeitkonto`:** Einzeiliger laufender Gesamtsaldo (`+02:15 (2,25)`). Manuelle Tageskorrekturen (`Korr: +00:15`) und **datierte Mehrzeit-Gutschriften** der Leitung (`Gutschrift: +02:00 (Elternabend)`) werden **taggenau am Bezugsdatum** in das laufende `Zeitkonto` gebucht (auch an Wochenenden oder inaktiven Tagen), sodass der Wert am letzten Monatstag (z. B. 31.12.) minutengenau dem Uebertrag fuer den Folgemonat entspricht - ganz ohne unerwarteten Sprung am Monatsende.
  10. **`Bemerkungen & Korr.`:** Tagesbemerkung, `Korr: ...`, datierte `Gutschrift: ...`, Badge `Nicht ausgestempelt` bzw. Korrektur-Link fuer `Nicht gestempelt` (in der Web-Einzelansicht `Korrektur beantragen` bzw. `Korrigieren`), Korrektur-Kennzeichnung fuer noch **offene oder strittige** nachtraeglich bearbeitete Stempeltage (`Korrektur unbestaetigt` bzw. `Korr. (Rueckfrage)` - bereits vom Mitarbeitenden bestaetigte Korrekturen zeigen bewusst **kein** `Korr. (bestaetigt)`-Badge mehr auf der Monats-Zeiterfassung, waehrend die vollstaendige Revisionshistorie unveraendert in `time_record_revisions` erhalten bleibt), `Homeoffice / Telearbeit`, eigene Bemerkung sowie (nur im Browser) das Eingabefeld fuer Bemerkungen inklusive kleinem Loesch-Button (`X`). Die physische Anwesenheitszeit (`Anwesend: ...`) wird bewusst nicht mehr doppelt in der Monats-Zeiterfassung wiederholt, sondern bleibt vollstaendig und revisionssicher in der Leitungs-Uebersicht (`/time-tracking/overview`) sowie auf der Stempeluhr erhalten.
- **Sauberer Mitternachts-Split (`24:00 / 00:00`) ueber Monats- & Jahresgrenzen (`31.12. -> 01.01.`):**
  - Arbeitet eine Fachkraft ueber Mitternacht (z. B. `17.12. 20:00` bis `18.12. 04:30` mit Pause `23:45-00:15`), trennt die Abrechnung Arbeitsbloecke und Pausen exakt um `00:00:00` (`Europe/Berlin`) ohne Rundungsverlust (0 Phantom-Minuten):
    - **Tag 1 (`17.12.`):** `20:00-24:00`, Pause `23:45-24:00` (`15 m`), Netto `03:45` (`225 Min.`) + ruhiges Badge **`Nachtuebergreifend (Folgetag)`**.
    - **Tag 2 (`18.12.`):** `00:00-04:30`, Pause `00:00-00:15` (`15 m`), Netto `04:15` (`255 Min.`) + ruhiges Badge **`Nachtuebergreifend (Vortag)`** (Gesamtsumme exakt `225 + 255 = 480 Min.` = `08:00 h`).
  - **Zusammenfuehrung mit zusaetzlichem Dienst am Folgetag & kein falsches `Nicht gestempelt`:** Beginnt am Folgetag zusaetzlich eine eigene Schicht (z. B. `16:00-19:00`), werden beide Anteile chronologisch zusammengefasst (`00:00-04:30` und `16:00-19:00`, inkl. Erhalt der `[HO]`-Kennzeichnung pro Block und addierter Netto- und Pausenminuten). Ein Folgetag mit Nachtschicht-Uebertrag loest niemals ein falsches `Nicht gestempelt` aus.
  - **Monats- und Jahreswechsel (`31.12. -> 01.01.`):** Eine Silvester-Nachtschicht (`31.12.2026 20:00 -> 01.01.2027 04:30`) bucht automatisch `20:00-24:00` in den Dezember `2026` und `00:00-04:30` in den Januar `2027` (auch dann, wenn der `01.01.` als Feiertag hinterlegt ist - die geleistete Nachtzeit wird zusaetzlich zum Feiertags-Soll gutgeschrieben).
- **Kompakte 1-zeilige Abschlusszeile (`Monat gesamt`) & 2 Unterschriftszeilen:** Die Fusszeile summiert uebersichtlich `Soll`, `Ist`, `+/-` und weist direkt den **`Neuer Stand Zeitkonto`** aus (ohne Pausensumme). Unter jeder Monats-Zeiterfassung (Browser-Druck, Einzel-PDF und jede Seite der Sammel-Zeiterfassung / des Sammel-PDF) erscheinen konsistent **2 Unterschriftszeilen** (`Datum, Unterschrift Mitarbeiter/in` und `Datum, Unterschrift Einrichtungsleitung`).
- **Dynamische 3-Stufen-A4-Seitenfuellung (`normal` / `compact` / `tight`) & 1-Seiten-PDF-Garantie:** Das System berechnet serverseitig aus der Anzahl der Mehrblock-, Mehrpausen-, Nachtschicht- und Bemerkungszeilen automatisch eine von drei typografischen Dichtestufen und rendert die Fusszeile im PDF direkt im Tabellenfluss (`display: table-row-group`), sodass selbst vollstaendige 31-Tage-Monate (z. B. Dezember) mit Mehrfachbloecken, Nachtschicht-Badges, Bemerkungen und beiden Unterschriftszeilen zuverlaessig auf **genau 1 DIN-A4-Hochformatseite** passen (ohne leere Seite 2; im Sammel-PDF genau `N` Seiten fuer `N` aktive Mitarbeitende).
- **Soll, Ist, Pause & laufender Saldo (inkl. Wochenend-Veranstaltungen & Homeoffice-Kennzeichnung):** Jeder Tag zeigt Arbeitszeitbloecke, gestempelte Pausenintervalle, wirksame Pause, Tages-Ist, Tages-Soll, Differenz und laufendes `Zeitkonto`. Tage mit gestempelten **Homeoffice- / Telearbeit-Bloecken** tragen direkt am jeweiligen Block das Kuerzel `[HO]` sowie in der Bemerkungsspalte den Hinweis `Homeoffice / Telearbeit (X min)`. Freie Samstage und Sonntage erscheinen kompakt als `Wochenende`; sobald an einem Samstag oder Sonntag ein Dienst geplant, gestempelt, eine Mehrzeit-Gutschrift datiert, eine offene Stempelung vorhanden oder eine Bemerkung eingetragen wurde, weist die Tabelle die Zeile vollstaendig mit fortgeschriebenem `Zeitkonto` aus.
- **Aufgeraeumter 2-zeiliger Vollbreiten-Kopf (Web & DIN A4 PDF) mit automatischen Logos:** Zeile 1 zeigt (sofern hinterlegt) die **Organisations- und/oder Einrichtungs-Logos** (bei zwei Logos links/rechts gemaess der zentralen Traeger-Anordnung unter `/carriers/{id}/branding`, bei nur einem Logo sauber einzeln; in der Web-/Druckansicht mit kompakter Maximalgroesse und im PDF passend zur Dichtestufe `normal` / `compact` / `tight` skaliert), Dokumenttitel, Einrichtung, Monat/Jahr und das Berechnungsmodus-Badge (`Gestempelte Ist-Zeiten` bzw. `Geplante Dienstzeiten`); Zeile 2 zeigt die 4-spaltige Metadaten-Leiste (`Mitarbeiter/in`, `Personalnummer`, `Bereich`, `Uebertrag aus Vormonat` plus optional `Mehrzeit-Gutschriften`) ueber die volle Seitenbreite in `tabular-nums` ohne schmalen Spaltenumbruch.
- **Ruhige semantische Zeilenfaerbung & ehrliche Inaktiv-Darstellung (Web & PDF):**
  - **Offene Vortags-Stempelungen (vergessen auszustempeln):** Ruhige bernsteinfarbene Warn-Toenung (`.timesheet-row-open-punch` / `.pdf-row-open-punch`) mit `HH:MM-? (offen)` und Badge `Nicht ausgestempelt`.
  - **Vergangene unbestempelte Arbeitstage ab `Stempeluhr aktiv ab` (`Nicht gestempelt`):** Ruhige bernsteinfarbene Hinweis-Toenung (`.timesheet-row-unpunched` / `.pdf-row-unpunched`) mit Badge `Nicht gestempelt`, `00:00` Ist, `-` Pause und `-Tagessoll` (Tage streng vor `time_tracking_enabled_from`, heute und kuenftige Tage bleiben unberuehrt; `Fobi`/`HO`/`IT`/`MPA`/`BS` und Abwesenheiten schreiben weiterhin das volle Tagessoll gut).
  - **Inaktive Tage (vor Eintrittsdatum, nach Austrittsdatum oder in ruhender Phase):** Dezent grau hinterlegt (`.timesheet-row-inactive`), zeigen `-` sowie den Hinweis `Nicht beschaeftigt` (bzw. `Vor Eintritt` / `Nach Austritt`) statt irrefuehrender `00:00`-Werte.
  - **Krankheitstage (`K`, `KK`, `KA`, `KO`):** Zarte, druckfreundliche roetliche Toenung (`.timesheet-row-sick`).
  - **Urlaub, AZV, RT, BU & Feiertage (`U`, `AZV`, `RT`, `BU`, Feiertag):** Zarte, druckfreundliche gruenliche Toenung (`.timesheet-row-leave`).
- **Eigene Mitarbeiter-Bemerkungen bearbeiten/loeschen vs. Leitungs-Override & Schutz vor Datenverlust:**
  - **Mitarbeitende** koennen in ihrer eigenen Monats-Zeiterfassung zu jedem Tag eigene Bemerkungen eintragen (z. B. `"Elternabend nachbereitet"` oder `"Dienstgang Einkauf"`). Eine bereits gespeicherte eigene Bemerkung ist im Eingabefeld stets vorbelegt und laesst sich jederzeit direkt aendern oder ueber das Leeren des Felds bzw. den barrierefreien kleinen Loesch-Button (`X`, loest automatisch den Ungespeichert-Status aus) vollstaendig loeschen - zuverlaessig auch an Randtagen Anfang Januar oder Ende Dezember, deren ISO-Kalenderwoche im Nachbarjahr liegt.
  - **Einrichtungsleitung** (bzw. berechtigte Rollen) kann diese Bemerkungen einsehen und bei Bedarf einen offiziellen **Leitungs-Bemerkungstext** ergaenzen, bearbeiten oder wieder leeren, der fuer die finale Monatsabrechnung gilt.
  - **Klarstellungshinweis:** Direkt ueber dem Speicherbereich weist die Seite eindeutig darauf hin: _"Persoenliche Bemerkungen gelten nur fuer diese Zeiterfassung und veraendern nicht den Dienstplan."_ Das Speichern von Bemerkungen veraendert niemals die Tagesnotiz (`dayNote`) im Wochenplan.
  - **Warndialog bei ungespeicherten Bemerkungen (`#timesheet-unsaved-dialog`):** Werden Bemerkungen geaendert und die Seite soll ueber einen Link, den Monats-/Mitarbeiter-Wechsler oder das Schliessen des Tabs verlassen werden, oeffnet sich ein barrierefreier In-App-Dialog mit drei grossen Schaltflaechen (`Speichern & Seite verlassen`, `Ohne Speichern verlassen`, `Abbrechen`). Bei `"Speichern & Seite verlassen"` werden die Bemerkungen zuerst gespeichert und danach automatisch auf das gewaehlte interne Ziel weitergeleitet (externe Weiterleitungsziele werden serverseitig strikt abgewiesen).
- **Sammel-Zeiterfassung fuer Leitung & Traeger (`/facilities/{facilityId}/reports/timesheet/bulk/{year}/{month}`):**
  - Exklusiv fuer **Einrichtungsleitung**, **Traeger**, **Admin** und **Superadmin** (strikte `HTTP 403 Forbidden`-Sperre fuer `ROLE_MITARBEITER` und `ROLE_PLANER`).
  - Direkt erreichbar aus dem Berichte-Hub sowie aus der Einzel-Zeiterfassung ueber **"Sammel-Zeiterfassung (Alle)"**.
  - Listet alle Mitarbeitenden, die im gewaehlten Monat an mindestens einem Tag aktiv beschaeftigt waren (in Sortierreihenfolge), optional filterbar nach **Bereich** (`Alle Bereiche` als Standard).
  - Bietet sowohl eine optimierte Browser-Sammeldruck-Ansicht (**"Alle drucken"** mit sauberem Seitenumbruch pro Mitarbeiter und automatischem Abdruck der hinterlegten Organisations-/Einrichtungs-Logos auf jedem Blatt) als auch den **1-Klick-Sammel-PDF-Download** (`GET .../timesheet/bulk/{year}/{month}/pdf`, genau 1 kompakte DIN-A4-Hochformat-Seite pro aktivem Mitarbeiter, ohne abschliessende Leerseite, jeweils inkl. Logo-Kopf). Die Einzel-Zeiterfassung (HTML & Einzel-PDF) bleibt unveraendert nutzbar.
- **Manuelle Mehrzeit-Gutschriften der Leitung:**
  - Alle aktiven (und revisionssicher als `Storniert` markierten) Mehrzeit-Gutschriften der Leitung, deren Bezugsdatum im angezeigten Monat liegt, werden unterhalb der Tagestabelle in einem eigenen, fuer Bildschirm und DIN-A4-Druck optimierten Abschnitt **"Mehrzeit-Gutschriften (Leitung)"** mit Datum, `+HH:MM h`, vollstaendiger Begruendung, Namen der freigebenden Leitung und Status ausgewiesen.
  - Aktive Gutschriften aus Vormonaten derselben Abrechnungsperiode fliessen exakt in den **Uebertrag aus Vormonat** ein; aktive Gutschriften des laufenden Monats werden am jeweiligen Bezugsdatum minutengenau zum laufenden Mehrzeit-Saldo und zum **Uebertrag Mehrzeit fuer Folgemonat** addiert, ohne das Soll zu erhoehen. Stornierte Gutschriften zaehlen mit `00:00 h`.
- **Kostenfreie elektronische Unterschrift (EES nach eIDAS, Phase 23-1):**
  - **Wer darf unterschreiben (strenge Eigen-Unterschrift):** Ausschliesslich die jeweils betroffene Mitarbeiterin bzw. der betroffene Mitarbeiter mit verknuepftem Konto (`linkedStaffId`) darf die eigene Monats-Zeiterfassung elektronisch unterschreiben. Ein Unterschreiben im Namen anderer Personen (auch durch Einrichtungsleitung, Regionalleitung, Traeger, Dienstplaner, Admin oder Superadmin) ist serverseitig gesperrt (`HTTP 403 Forbidden`). Im isolierten Kiosk-PIN-Modus (`/kiosk/*`) ist das Unterschreiben ebenfalls vollstaendig ausgeschlossen.
  - **Nur fuer abgeschlossene Monate (Zukunftsmonats-Schutz):** Das Unterschriftsformular erscheint und funktioniert erst fuer **bereits abgeschlossene Kalendermonate** (ab dem 1. Tag des Folgemonats in `Europe/Berlin`). Laufende oder zukuenftige Monate koennen noch nicht elektronisch unterschrieben werden (serverseitige Ablehnung mit klarer Fehlermeldung).
  - **Zwei barrierefreie Unterschriftsarten (ohne Drittanbieterkosten):**
    1. **Bestaetigung mit Namenszug (`typed_name`, Standard, vollstaendig tastaturbedienbar):** Pflicht-Checkbox (`"Mit meiner Unterschrift versichere ich, dass ich alle Zeiten auf Richtigkeit geprueft habe."`) plus Eingabe des vollstaendigen Namens (max. `160` Zeichen, automatisch mit dem Anzeigenamen vorbelegt).
    2. **Zusaetzlich per Maus/Touch/Stift unterschreiben (`drawn_canvas`, optional):** Pflicht-Checkbox plus optionales Zeichnen auf dem CSP-sicheren Unterschriftsfeld (`600 x 200` logische Pixel, High-DPI bis `2x`, Button **"Unterschrift leeren"**). Leere oder rein weisse Zeichenflaechen werden sowohl im Browser als auch serverseitig abgewiesen (mind. `15` sichtbare Tintenpixel erforderlich).
  - **Revisionssicherer SHA-256-Snapshot & Status-Anzeige:** Beim Unterzeichnen berechnet der Server die Monatswerte frisch neu (Client-Eingaben werden niemals uebernommen), erzeugt einen deterministischen kanonischen JSON-Snapshot (`v1`, verschluesselt gespeichert) und hinterlegt dessen **SHA-256-Pruefsumme** (in der Ansicht gekuerzt auf `12` Zeichen, per Tooltip in voller Laenge sichtbar) zusammen mit UTC-/Lokalzeitstempel (`Europe/Berlin`), Unterzeichner-Name, Verfahren und Revisionsnummer (`Revision 1`, `2`, ...). Ist ein abgeschlossener Monat bereits gueltig unterschrieben, verhindert das System doppelte Revisionen (`bereits gueltig elektronisch unterschrieben`).
  - **Automatische Aenderungserkennung (`"Nach Unterschrift geaendert"`):** Werden nach einer Unterschrift Daten dieses Monats veraendert (z. B. nachtraegliche Stempelkorrektur, Wochenplan-Aenderung, genehmigte Zeitkorrektur oder Abwesenheit, Mehrzeit-Gutschrift oder gespeicherte Bemerkung), erkennt das System die Hash-Abweichung gegen den gespeicherten SHA-256-Snapshot automatisch. Die Monats- und die Sammel-Zeiterfassung kennzeichnen den Monat dann eindeutig mit **`Nach Unterschrift geaendert - erneute Pruefung erforderlich`** (bzw. in der Sammel-Zeiterfassung kompakt **`EES: Nach Unterschrift geaendert`**, **`EES: Unterschrieben`** oder **`EES: Offen`**). Der Vorfall wird zusaetzlich im Sicherheits-Audit-Log protokolliert.
  - **Unveraenderliches Append-Only-Nachunterschreiben:** Die bisherige Unterschrift (inkl. optionaler Grafikdatei) wird niemals geloescht oder ueberschrieben. Nach einer Aenderung prueft die betroffene Person den aktualisierten Stand und unterschreibt erneut (**"Nach Aenderung erneut elektronisch unterschreiben"**): die bisherige Revision wird zeitgestempelt abgeloest (`superseded_at`) und die neue Revision (`Revision + 1`) als aktueller gueltiger Nachweis gespeichert.
  - **Rollenabhaengige Sichtbarkeit:** Die unterzeichnende Person sieht ihre eigene elektronische Unterschrift **immer** vollstaendig. Ob Organisation, Regionalleitung oder Einrichtungsleitung Zeitstempel, Pruefsumme und Unterschriftsgrafik einsehen duerfen, richtet sich nach der zentralen EES-Sichtbarkeitsrichtlinie (siehe [Kapitel 02](02-admin-traeger-und-einrichtungen.md#1-traeger-verwalten-carriers)); ist die Einsicht fuer eine Rolle deaktiviert, erscheint der Hinweis, dass die Details gemaess Sichtbarkeitsrichtlinie ausgeblendet sind. Dienstplaner und andere Mitarbeitende haben niemals Einsicht in fremde Unterschriften.

---

## 5. DIN-A4-Drucktipps & serverseitiger PDF-Export

Alle Berichte (Monatliche Zeiterfassung, Bereichs-/Etagenplan, Einzel-Mitarbeiter-Zeitraumplan, Jahreszusammenfassung sowie die 3-stufige Funktionsuebersicht) bieten neben dem klassischen Browser-Druck (`print.css`) einen direkten, **rein serverseitigen PDF-Download** ueber den Button **"Als PDF herunterladen"** bzw. **"Als PDF speichern"** (ohne externe Dienste, vollstaendig lokal ueber `dompdf/dompdf` erzeugt). **Alle PDF-Berichte binden hinterlegte Organisations- und Einrichtungs-Logos automatisch ueber denselben gemeinsamen PDF-Kopfbereich ein** (Dual-Logo links/rechts gemaess der zentralen Anordnung unter `/carriers/{id}/branding`; Single-Logo wird **strikt auf der jeweils konfigurierten Seite** platziert - also bei `carrier_left` ein alleiniges Einrichtungs-Logo rechts und bei `facility_left` ein alleiniges Organisations-Logo rechts; ohne Logos erscheint der klassische Textkopf; Logos werden als verifizierte Base64-PNG-Daten lokal eingebettet, ohne externe URL-Abrufe):

- **Direkter PDF-Download ("Als PDF herunterladen" / "Als PDF speichern"):**
  - **Funktionsuebersicht auf allen 3 Ebenen (DIN A4 Hochformat):**
    - **Einrichtung:** `GET /facilities/{facilityId}/reports/functions/pdf` (`funktionsuebersicht-<einrichtung>-YYYY-MM-DD.pdf`; bereichsbegrenzte `Dienstplaner` erhalten automatisch das Badge `Bereichsbegrenzte Ansicht` und nur Personen ihrer Bereiche).
    - **Region:** `GET /region/reports/functions/pdf` (`funktionsuebersicht-region-YYYY-MM-DD.pdf`; ausschliesslich fuer aktive `ROLE_REGIONAL_LEAD` mit zugeordneter Organisation und `staff.view_planning_data`, sonst `HTTP 403`).
    - **Organisation:** `GET /carriers/{carrierId}/reports/functions/pdf` (`funktionsuebersicht-<organisation>-YYYY-MM-DD.pdf`; fuer `ROLE_CARRIER` des eigenen Traegers, `ROLE_ADMIN` und `ROLE_SUPER_ADMIN`, sonst `HTTP 403`).
    - **Uebernommene Filter & Inhalte:** Alle drei PDF-Exporte uebernehmen nahtlos die aktiven Query-Parameter (`filter_submitted=1`, `functions[]`, auf Regional-/Organisationsebene zusaetzlich `facilities[]` bzw. `facility`, sowie `show_photos=1`). Jede ausgewaehlte Funktion wird als eigene Ueberschrift samt Anzahl gerendert; die Tabelle listet aktive Mitarbeitende mit vollem Namen, auf Regional-/Organisationsebene mit Einrichtungsname, optionalem Ablaufdatum (`Gueltig bis TT.MM.JJJJ` inkl. Badges `Abgelaufen` / `Laeuft bald ab`) und bei `show_photos=1` mit lokal eingebettetem Profilbild (max. `96px`, als transparentes PNG-Data-URI auf `24pt x 24pt` dargestellt) bzw. Initialen-Platzhalter. `ROLE_MITARBEITER` erhaelt auf allen drei PDF-Endpunkten strikt `HTTP 403 Forbidden`. Alle Antworten senden `Content-Type: application/pdf`, `Cache-Control: no-store, private`, `Pragma: no-cache` und `X-Content-Type-Options: nosniff`.
  - **Monatliche Zeiterfassung & Sammel-PDF (DIN A4 Hochformat, exakt 1 Seite pro Mitarbeiter, 100 % Seitenbreite):** Enthaelt den kompakten 2-zeiligen Vollbreiten-Kopf (Titel, Einrichtung, Monat/Jahr, Berechnungsmodus, Export-Zeitstempel und 4-spaltige Metadaten-Leiste), die vollstaendige **10-Spalten-Tagestabelle** (`Datum`, `Arbeitszeiten`, `Pausenzeit`, `Pause`, `Wo.-Std.`, `Soll`, `Ist`, `+/-`, `Zeitkonto`, `Bemerkungen & Korr.`) mit dynamischer 3-Stufen-Dichte (`normal` / `compact` / `tight`) und `table-row-group`-Fusszeile fuer verifizierten **1-Seiten-DIN-A4-Fit** auch bei 31-Tage-Monaten (inklusive 3+ Mehrfachbloecken mit 2 Paaren pro Zeile, `[HO]`-Kennzeichnung, Multi-Pausen-Intervallen, offenen Vortags-Stempelungen `Nicht ausgestempelt`, vergangenen unbestempelten Arbeitstagen `Nicht gestempelt` ab `time_tracking_enabled_from`, offenen/strittigen Korrektur-Badges `Korrektur unbestaetigt` / `Korr. (Rueckfrage)` ohne das ausgeblendete `Korr. (bestaetigt)`-Badge, taggenau gebuchten Korrekturen und datierten Gutschriften im `Zeitkonto`, Wochenend-Veranstaltungen, ruhiger Inaktiv-/Krank-/Urlaubs-/Warn-Zeilenfaerbung sowie Mitarbeiter- und Leitungsbemerkungen ohne doppelte `Anwesend:`-Zeile), die 1-zeilige Abschlusszeile (`Monat gesamt` ohne Pausensumme), den Abschnitt **"Mehrzeit-Gutschriften (Leitung)"** (sofern im Monat vorhanden), den Monats-/Folgemonats-Stand sowie einen fest zusammengehaltenen **Unterschriftenblock** mit 2 Linien (`Datum, Unterschrift Mitarbeiter/in` und `Datum, Unterschrift Einrichtungsleitung`) und automatischer Seitenzahl (`Seite X von Y`). Ueber `GET /facilities/{facilityId}/reports/timesheet/bulk/{year}/{month}/pdf` (optional `?area=...`) koennen Leitung, Traeger, Admin und Superadmin alle aktiven Mitarbeitenden des Monats mit einem Klick als mehrseitiges Sammel-PDF (exakt `N` DIN-A4-Seiten fuer `N` aktive Mitarbeitende, ohne Leerseite am Ende) herunterladen.
  - **Bereichs-/Etagenplan (DIN A4 Querformat):** Uebernimmt exakt alle aktiven Filter (Bereich, kompakte Kuerzel, `Mo-Fr` oder automatisch/manuell `Mo-So`), Einrichtungs-Hinweise, Tagesabdeckung und kompakte Legende. Fuer `Mitarbeitende` ist der Bereichsplan-PDF-Download ausschliesslich bei aktivierter Gesamtplan-Einsicht (`employeesCanViewTeamSchedule`) verfuegbar (sonst `HTTP 403`) und wendet dieselbe strikte **DSGVO-Kolleginnen-Maskierung** an (nur Kurznamen, neutrales `"Abwesend"`, niemals Krankheitskuerzel `K`/`KK`/`KA`/`KO`/`BU`, private Notizen oder unveroeffentlichte Entwuerfe).
  - **Einzel-Mitarbeiter-Zeitraumplan (DIN A4 Hochformat):** Exportiert genau den gewaehlten Zeitraum (`von` bis `bis`) wochenweise gegliedert inkl. Wochenend-Eintraegen und Wochen-/Gesamtsummen. Fuer `Mitarbeitende` strikt auf den eigenen verknuepften Mitarbeiterdatensatz und freigegebene Wochen beschraenkt.
  - **Jahreszusammenfassung (DIN A4 Querformat):** Respektiert exakt den wirksamen Jahresabschluss-Stichtag (`31.12.` Kalenderjahr oder z. B. `31.07.` Kita-Jahr), weist die Spalte **Gutschriften**, alle Start-/Endsalden (`Ueberstunden`, `Urlaub`, `AZV`, `RT`) sowie alle 5 Ausfallzaehler (`BU`, `K`, `KK`, `KA`, `KO`) samt Legende aus. Fuer `Mitarbeitende` und unberechtigte Rollen strikt gesperrt (`HTTP 403`).
- **Browser-Druck ("Drucken / PDF" ueber `print.css`):**
  - Direkt ueber den **"Drucken / PDF"**-Button in der Berichtsansicht starten - Navigation, Formulare und Aktionsbuttons werden beim Drucken automatisch ausgeblendet.
  - **Ausrichtung:**
    - **Monatliche Zeiterfassung & Einzelplan:** DIN A4 **Hochformat** (passt im Regelfall kompakt auf 1 Seite pro Monat).
    - **Bereichs-/Etagenplan & Jahreszusammenfassung:** DIN A4 **Querformat** fuer optimale Lesbarkeit aller Wochentage bzw. Spalten.
  - **Farben beim Browser-Druck:** Aktiviere im Druckdialog deines Browsers bei Bedarf die Option **"Hintergrundgrafiken drucken"**, damit Keyword-Farben und Ampel-Badges auch im Farbausdruck erscheinen.

---

## 6. Periodenbasierte Jahreszusammenfassung & nicht-destruktiver Jahreswechsel-Assistent

### Jahreszusammenfassung (`/facilities/{facilityId}/reports/annual-summary` bzw. `/annual/{year}`)

Die Jahreszusammenfassung richtet sich automatisch nach dem wirksamen **Jahresabschluss-Stichtag** der Einrichtung (vererbt vom Traeger oder individuell pro Einrichtung ueberschrieben):

- **Kalenderjahr (Stichtag `31.12.`):** Zeitraum `01.01.JJJJ - 31.12.JJJJ` (z. B. `Jahreszusammenfassung 2026 (01.01.2026 - 31.12.2026)`).
- **Kita-Jahr (Stichtag `31.07.`):** Zeitraum `01.08.(JJJJ-1) - 31.07.JJJJ` (z. B. `Jahreszusammenfassung 2025/2026 (01.08.2025 - 31.07.2026, Stichtag 31.07.)`). Die Berechnung fuehrt die Wochen aus beiden beteiligten Kalenderjahren chronologisch zusammen.
- **Beliebige weitere Stichtage (z. B. `31.03.` oder `31.08.`):** Werden analog lueckenlos und ohne Doppelzaehlung ueber aufeinanderfolgende Perioden berechnet.
- **Perioden-Wahlschalter:** Ueber das Auswahlfeld sowie die Vor-/Zurueck-Buttons koennen vergangene, aktuelle und zukuenftige Perioden (z. B. `2025/2026` und `2026/2027`) jederzeit direkt aufgerufen werden.

Verdichtete Kennzahlen pro Mitarbeiterin und Einrichtung gesamt:

- Ueberstunden-Startsaldo, Perioden-Soll/Ist (inkl. vollstaendig angerechneter Samstags-/Sonntags-Veranstaltungsstunden ohne Erhoehung des Vertrags-Solls), eigene Spalte **Gutschriften** (Summe aller aktiven manuellen Leitungs-Gutschriften mit `period.startDate <= creditDate <= period.endDate`, strikt getrennt nach wirksamem Stichtag `31.12.` bzw. Kita-Jahr `31.07.`) und **Perioden-Endsaldo** (`Mehrzeit Start + (Ist - Soll) + Gutschriften = Mehrzeit Ende`).
- Jahresurlaub (Anspruch + Zusatzurlaub + Vorjahresrest), genommene Tage und **Resturlaub**.
- **AZV-Tage** und **Regenerationstage (RT)** (Start, genommen, Rest) sowie der **BU-Zaehler** (Bildungsurlaub) mit **automatischem Bestandsschutz**: Ist eines dieser optionalen Konten fuer die Einrichtung deaktiviert **und** haben alle Mitarbeitenden im betrachteten Zeitraum den Wert `0` (Start, Ende und Zaehler), wird die ungenutzte Spalte in HTML- und PDF-Jahreszusammenfassung automatisch ausgeblendet. Sobald jedoch mindestens eine Person einen historischen Wert oder Altbestand ungleich `0` besitzt, bleibt die Spalte automatisch mit allen exakten Zahlen sichtbar.
- **Ausfall- und Sonderzaehler:** Die vier Krankheitszaehler (`K`, `KK`, `KA`, `KO`) erscheinen immer; zusaetzlich werden alle in **"Notiz- & Code-Vorlagen"** mit **"Als optionalen Jahreszaehler in der Jahreszusammenfassung anzeigen"** markierten eigenen Traeger- oder Einrichtungs-Codes (z. B. `SU` = `"Sonderurlaub"` oder `FOBI` = `"Fortbildung"`) als eigene Zaehlerspalten pro Mitarbeiter und Einrichtungssumme ausgegeben (ohne eigenes Vorjahres-Uebertragskonto). In der DIN-A4-Querformat-PDF-Ausgabe werden bis zu 4 eigene Jahreszaehler kompakt direkt in die Haupttabelle integriert; bei mehr als 4 eigenen Jahreszaehlern erscheinen die zusaetzlichen Zaehler automatisch in einer uebersichtlichen Begleittabelle **"Weitere konfigurierte Jahreszaehler"** direkt unter der Haupttabelle, sodass kein Spalten-Ueberlauf entsteht. Die PDF-Legende passt sich automatisch an alle angezeigten Standard- und Sonderzaehler an.

### Jahreswechsel-Assistent (`/facilities/{facilityId}/reports/year-rollover/{sourceYear}`)

Zum konfigurierten **Jahresabschluss-Stichtag** (z. B. `31.12.` oder `31.07.`) uebertraegt der Jahreswechsel-Assistent die Endsalden sauber in die Folgeperiode (erfordert `report.run_year_rollover`):

1. Oeffne die **Vorschau** fuer die abzuschliessende Periode (z. B. `2026 -> 2027` bei Stichtag `31.12.` oder `2025/2026 -> 2026/2027` bei Stichtag `31.07.`).
2. Pruefe fuer jede Mitarbeiterin die berechneten Endsalden zum Stichtag und waehle die gewuenschten Uebertragsoptionen:
   - Endsaldo Ueberstunden (inkl. aller aktiven Mehrzeit-Gutschriften innerhalb der abgeschlossenen Periode; stornierte Gutschriften zaehlen mit `00:00 h`) -> neuer Startsaldo der Folgeperiode.
   - Bereits in der Folgeperiode eingetragene Mehrzeit-Gutschriften bleiben beim Jahreswechsel vollstaendig erhalten.
   - Resturlaub -> Vorjahres-Resturlaub der Folgeperiode.
   - Optionale Uebernahme von Rest-AZV und Rest-RT (oder Zuruecksetzen auf den Vertragswert). Ist `AZV` oder `RT` fuer die Einrichtung deaktiviert und weisen alle Mitarbeitenden den Bestand `0,00` auf, werden die zugehoerige Checkbox und Spalte im Jahreswechsel-Assistenten automatisch ausgeblendet; bei vorhandenen Altbestaenden ungleich `0` bleiben sie mit dem Hinweis **`Altbestand`** sichtbar, sodass keine Restansprueche unbemerkt verloren gehen.
   - Vollstaendiger Erhalt aller aktiven Stammdaten (Vertragsphasen, Qualifikationen, Kita-Zusatzfunktionen, Automatisierungs-Einstellungen).
3. **Nicht-destruktive Ausfuehrung:**
   - Der abgeschlossene Zeitraum wird **niemals geloescht oder gesperrt** und bleibt dauerhaft im Wochenplan und in allen Berichten zur Pruefung und Nachvollziehbarkeit abrufbar.
   - Falls im Folgejahr bereits Wochenplaene vorgeplant wurden (z. B. Januar `2027` schon im Dezember `2026` angelegt), bleiben diese **vollstaendig erhalten** - der Assistent aktualisiert ausschliesslich die Startsalden der Mitarbeitenden.
   - Das Umstellen des optionalen Standard-Startjahrs der Einrichtung ist nicht erforderlich, bleibt aber als Option verfuegbar.

---

## 7. Verschluesselter Datenexport (AES-256 ZIP, `/facilities/{facilityId}/export`)

Fuer Traeger-Archive, Pruefungen, Jahresablagen und rechtssichere Mitarbeiter-Auskuenfte nach DSGVO Art. 15/20 bietet die Anwendung unter `/facilities/{facilityId}/export` einen modularen, **stets AES-256-passwortgeschuetzten ZIP-Datenexport**.

### Zugriffsrechte

- Standardmaessig steht der Reiter **"Datenexport"** nur fuer **Superadmin**, **System-Admin** und **Traeger** zur Verfuegung.
- **Einrichtungsleitung**, **Dienstplaner** und **Mitarbeitende** erhalten standardmaessig `HTTP 403 Forbidden`. Ein Traeger (oder Admin/Superadmin) kann das Recht `facility.export_data` gezielt fuer einzelne Leitungen (oder ueber eine Berechtigungsgruppe) freischalten und jederzeit wieder entziehen.

### Die drei Export-Modi

1. **Gesamtpaket Einrichtung (`full_facility`):**
   - Wahlweise fuer **alle verfuegbaren Jahre** oder gezielt fuer **ausgewaehlte Jahre/Perioden**.
   - Inhalt (lesbares UTF-8-JSON):
     - `manifest.json` (Schema-Version `2.0`, `encryption: "AES-256"`, Zeitstempel, Export-Modus, Einrichtung, eingeschlossene Jahre sowie SHA-256-Pruefsumme und Bytegroesse jeder einzelnen Datei)
     - `facility.json` (Einrichtungsstammdaten, Bereiche, Einstellungen, Stichtag, Versandumfang, eigene Qualifikationen, Kita-Zusatzfunktionen, Traeger-/Einrichtungs-Notiz-Codes, Automatisierungsregeln pro Jahr)
     - `staff.json` (alle Mitarbeitenden der gewaehlten Jahre inkl. Vertragsphasen, Qualifikationen, ruhender Phasen, Gleitzeit-Konfiguration und `remote_work_allowed`)
     - `schedules/JJJJ.json` (Wochenplaene, Schichten, Tagesnotizen, Tagesereignisse, Freigabe-Metadaten pro Jahr)
     - `overtime_credits.json` (alle manuellen Leitungs-Mehrzeit-Gutschriften inkl. Stornierungshistorie)
     - `time_tracking.json` (Stempelzeiten, 3-Ebenen-Daten inkl. `work_location` pro Segment sowie `has_remote_work`/`remote_work_minutes`, Revisionshistorie und monatliche Bestaetigungs-Uebersichten)
     - `absence_requests.json` (Abwesenheitsantraege, Kontingentregeln, Krankmeldungen, Zeitkorrektur-Antraege, Homeoffice-Freigabeantraege `remote_work_requests` und Diensttausche/Vertretungen)
2. **Einzelner Mitarbeiter - Zeitraum von-bis (DSGVO Art. 15/20, `single_employee`):**
   - Exportiert **ausschliesslich** die personenbezogenen Daten genau einer ausgewaehlten Person im angegebenen Datumsbereich (`von` bis `bis`, Format `JJJJ-MM-TT`):
     - `manifest.json` (mit SHA-256-Pruefsummen)
     - `employee.json` (Stammdaten und Jahres-Snapshots dieser Person)
     - `schedule.json` (eigene geplante und korrigierte Dienste innerhalb des Zeitraums)
     - `time_tracking.json` (eigene Stempelzeiten und Revisionen im Zeitraum)
     - `overtime_credits.json` (eigene Mehrzeit-Gutschriften im Zeitraum)
     - `absence_requests.json` (eigene Abwesenheits-, Zeitkorrektur- und Tauschanfragen im Zeitraum)
   - **Strikte Datenschutz-Isolation:** Null Daten von Kolleginnen, anderen Bereichen oder fremden Einrichtungen.
   - **Zwingendes Einmal-Passwort:** Fuer diesen Modus muss immer ein frisches Einmal-Passwort (mindestens 12 Zeichen + Bestaetigung) vergeben werden. Hinterlegte Traeger- oder Einrichtungs-Passwoerter werden dafuer systemseitig niemals verwendet.
3. **Jahreszusammenfassungen (`annual_summaries`):**
   - Wahlweise fuer alle verfuegbaren Perioden oder gezielt ausgewaehlte Perioden gemaess dem wirksamen **Jahresabschluss-Stichtag** (z. B. `2026` fuer Kalenderjahr `31.12.` oder `2025-2026` fuer Kita-Jahr `31.07.`).
   - Inhalt: `manifest.json` plus `annual_summaries/<periode>.json` mit vollstaendigen Soll-/Ist-Summen, Mehrzeit-Gutschriften, Start-/Endsalden (Ueberstunden, Urlaub, AZV, RT) und allen 5 Ausfallzaehlern je Mitarbeiter.

### Verschluesselung, Integritaet & Sicherheitsgarantien

- **AES-256 fuer jede Datei (`ZipArchive::EM_AES_256`):** Jede einzelne Datei im Archiv - einschliesslich `manifest.json` - wird mit AES-256 verschluesselt (entpackbar z. B. mit 7-Zip, macOS Archive Utility oder WinRAR). Unverschluesselte ZIP-Downloads sind ausgeschlossen (Fail-Closed).
- **Passwort-Hierarchie (`full_facility` & `annual_summaries`):** Optionales Einmal-Passwort -> Einrichtungs-Passwort (Override unter `/facilities/{id}/settings`) -> Traeger-Standard-Passwort (`/carriers/{id}/export-password`) -> sonst Abbruch mit Fehlermeldung.
- **Keine Authentifizierungs-Secrets:** Passwort-Hashes, TOTP-Geheimnisse, Recovery-Codes, WebAuthn-Passkeys, Kiosk-PIN-Hashes, Mail-Zugangsdaten/API-Keys, gespeicherte Export-Passwoerter und Daten anderer Einrichtungen werden niemals exportiert.
- **SHA-256-Pruefsummen & Audit-Log:** `manifest.json` dokumentiert fuer jede Datei `sha256` und `bytes` zur unverfaelschten Integritaetspruefung. Jeder Export wird im unveraenderlichen Sicherheits-Audit-Log (`facility.data_exported`) protokolliert (Modus, Zeitraum, Passwortquelle, ohne Passwort).

---

**Zurueck:** [05 - Stempeluhr, Kiosk & Antraege](05-stempeluhr-kiosk-und-antraege.md) | **Startseite:** [Dokumentations-Uebersicht](../README.md)
