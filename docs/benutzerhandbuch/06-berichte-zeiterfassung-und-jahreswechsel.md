# 06 - Berichte, Zeiterfassung, Druckansicht, Jahreswechsel & ZIP-Modus

Dieses Kapitel behandelt alle Auswertungen und Druckansichten unter `/facilities/{facilityId}/reports`, den jaehrlichen Saldenuebertrag sowie das sichere Arbeiten mit `.zip`-Arbeitsdateien im Datei-/Session-Modus.

---

## 1. Der Berichte-Hub (`/facilities/{facilityId}/reports`)

Der Berichte-Hub buendelt alle druck- und exportfreundlichen Ansichten an einem Ort und bietet oben einen **Jahres-Wahlschalter**, um direkt zwischen beliebigen Jahren (`2025`, `2026`, `2027`, ...) zu wechseln - unabhaengig vom Startjahr in den Einrichtungs-Einstellungen. Zudem zeigt der Kopf den wirksamen **Jahresabschluss-Stichtag** der Einrichtung (z. B. `31.12. (Kalenderjahr)` oder `31.07. (Kita-Jahr)`). Welche Berichte sichtbar sind, richtet sich nach deiner Rolle:

- **Mitarbeitende** sehen ihren eigenen **Einzel-Mitarbeiter-Zeitraumplan** sowie ihre eigene **monatliche Zeiterfassung**.
- **Dienstplaner** sehen zusaetzlich den **Bereichs-/Etagenplan** und Einzelplaene ihres Zustaendigkeitsbereichs.
- **Einrichtungsleitung, Traeger, Admin und Superadmin** haben Zugriff auf alle Berichte inklusive **Jahreszusammenfassung** und **Jahreswechsel-Assistent**.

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
- **Unterstuetzung fuer 3+ Zeitbloecke:** Auch Tage mit drei oder mehr getrennten Arbeitsbloecken werden vollstaendig und sauber formatiert ausgewiesen.
- **Soll, Ist, Pause & laufender Saldo (inkl. Wochenend-Veranstaltungen):** Jeder Tag zeigt Arbeitszeitbloecke, berechnete Pause (inkl. eventueller manueller Korrektur), Tages-Ist, Tages-Soll und Differenz sowie die Monatssumme inklusive uebertragenem Ueberstunden-Saldo. Freie Samstage und Sonntage erscheinen kompakt als `Wochenende`; sobald an einem Samstag oder Sonntag ein Dienst geplant, gestempelt oder mit einer Bemerkung versehen wurde, weist die Tabelle vollstaendig Arbeitszeiten, Pausenabzug, `00:00` Soll, Netto-Ist, positive Differenz (`+...`) und den fortgeschriebenen Ueberstunden-Saldo aus (und unterstuetzt ebenso Mitarbeiter- sowie Leitungs-Bemerkungen).
- **Eigene Mitarbeiter-Bemerkungen vs. Leitungs-Override:**
  - **Mitarbeitende** koennen in ihrer eigenen Monats-Zeiterfassung zu jedem Tag eigene Bemerkungen eintragen (z. B. `"Elternabend nachbereitet"` oder `"Dienstgang Einkauf"`).
  - **Einrichtungsleitung** (bzw. berechtigte Rollen) kann diese Bemerkungen einsehen und bei Bedarf einen offiziellen **Leitungs-Bemerkungstext** ergaenzen bzw. ueberschreiben, der fuer die finale Monatsabrechnung gilt.
- **Manuelle Mehrzeit-Gutschriften der Leitung:**
  - Alle aktiven (und revisionssicher als `Storniert` markierten) Mehrzeit-Gutschriften der Leitung, deren Bezugsdatum im angezeigten Monat liegt, werden unterhalb der Tagestabelle in einem eigenen, fuer Bildschirm und DIN-A4-Druck optimierten Abschnitt **"Mehrzeit-Gutschriften (Leitung)"** mit Datum, `+HH:MM h`, vollstaendiger Begruendung, Namen der freigebenden Leitung und Status ausgewiesen.
  - Aktive Gutschriften aus Vormonaten derselben Abrechnungsperiode fliessen exakt in den **Uebertrag aus Vormonat** ein; aktive Gutschriften des laufenden Monats werden am jeweiligen Bezugsdatum minutengenau zum laufenden Mehrzeit-Saldo und zum **Uebertrag Mehrzeit fuer Folgemonat** addiert, ohne das Soll zu erhoehen. Stornierte Gutschriften zaehlen mit `00:00 h`.

---

## 5. DIN-A4-Drucktipps

Alle Berichte (Bereichsplan, Einzelplan, Monats-Zeiterfassung, Jahreszusammenfassung) besitzen ein eigenes Druck-Stylesheet (`print.css`):

- **Direkt ueber den "Drucken"-Button** in der Berichtsansicht starten - Navigation, Formulare und Aktionsbuttons werden beim Drucken automatisch ausgeblendet.
- **Ausrichtung:**
  - **Monatliche Zeiterfassung & Einzelplan:** DIN A4 **Hochformat** (passt im Regelfall kompakt auf 1 Seite pro Monat).
  - **Bereichs-/Etagenplan & Jahreszusammenfassung:** DIN A4 **Querformat** fuer optimale Lesbarkeit aller Wochentage bzw. Spalten.
- **Farben beim Drucken / PDF-Export:** Aktiviere im Druckdialog deines Browsers bei Bedarf die Option **"Hintergrundgrafiken drucken"**, damit Keyword-Farben und Ampel-Badges auch im PDF bzw. Farbausdruck erscheinen.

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
- **AZV-Tage** und **Regenerationstage (RT)** (Start, genommen, Rest).
- **Ausfall- und Sonderzaehler** (Bildungsurlaub, Krank, Krank mit Attest, Karenztag, Kindkrank).

### Jahreswechsel-Assistent (`/facilities/{facilityId}/reports/year-rollover/{sourceYear}`)

Zum konfigurierten **Jahresabschluss-Stichtag** (z. B. `31.12.` oder `31.07.`) uebertraegt der Jahreswechsel-Assistent die Endsalden sauber in die Folgeperiode (erfordert `report.run_year_rollover`):

1. Oeffne die **Vorschau** fuer die abzuschliessende Periode (z. B. `2026 -> 2027` bei Stichtag `31.12.` oder `2025/2026 -> 2026/2027` bei Stichtag `31.07.`).
2. Pruefe fuer jede Mitarbeiterin die berechneten Endsalden zum Stichtag und waehle die gewuenschten Uebertragsoptionen:
   - Endsaldo Ueberstunden (inkl. aller aktiven Mehrzeit-Gutschriften innerhalb der abgeschlossenen Periode; stornierte Gutschriften zaehlen mit `00:00 h`) -> neuer Startsaldo der Folgeperiode.
   - Bereits in der Folgeperiode eingetragene Mehrzeit-Gutschriften bleiben beim Jahreswechsel vollstaendig erhalten.
   - Resturlaub -> Vorjahres-Resturlaub der Folgeperiode.
   - Optionale Uebernahme von Rest-AZV und Rest-RT (oder Zuruecksetzen auf den Vertragswert).
   - Vollstaendiger Erhalt aller aktiven Stammdaten (Vertragsphasen, Qualifikationen, Kita-Zusatzfunktionen, Automatisierungs-Einstellungen).
3. **Nicht-destruktive Ausfuehrung:**
   - Der abgeschlossene Zeitraum wird **niemals geloescht oder gesperrt** und bleibt dauerhaft im Wochenplan und in allen Berichten zur Pruefung und Nachvollziehbarkeit abrufbar.
   - Falls im Folgejahr bereits Wochenplaene vorgeplant wurden (z. B. Januar `2027` schon im Dezember `2026` angelegt), bleiben diese **vollstaendig erhalten** - der Assistent aktualisiert ausschliesslich die Startsalden der Mitarbeitenden.
   - Das Umstellen des optionalen Standard-Startjahrs der Einrichtung ist nicht erforderlich, bleibt aber als Option verfuegbar.

---

## 7. Arbeiten im Datei-/ZIP-Modus (`/facilities/{id}/workspace`)

Wenn eine Einrichtung im **Datei-/Session-Modus (`file_zip`)** betrieben wird, liegen operative Personal- und Plandaten bewusst **nicht** dauerhaft in der Server-Datenbank, sondern in einer lokalen, versionierten `.zip`-Arbeitsdatei (Schema-Version `1.0` mit `manifest.json`, `workspace.json` und SHA-256-Integritaetspruefung). Mehrjahres-Sitzungen (z. B. `2026` und `2027` parallel geplant) werden beim Export automatisch gemeinsam in einer `.zip`-Datei gebuendelt (`additional_years`), waehrend bestehende Einzeljahr-`.zip`-Dateien vollstaendig abwaertskompatibel importiert werden koennen.

### Typischer Arbeitsablauf im `file_zip`-Modus

1. **Arbeitsdatei laden:** Oeffne `/facilities/{id}/workspace` und lade deine letzte `.zip`-Datei hoch (oder starte beim allerersten Mal ueber **"Leeren Arbeitsbereich initialisieren"**).
2. **Planen & Drucken:** Bearbeite Stammdaten, Wochenplaene, Automatisierung und drucke Berichte wie gewohnt - alle Aenderungen liegen waehrend der Arbeit in deiner privaten Browser-Sitzung.
3. **Exportieren vor dem Abmelden (wichtig!):** Klicke am Ende deiner Sitzung unter `/facilities/{id}/workspace` auf **"Arbeitsdatei herunterladen (.zip)"** und speichere die Datei lokal bzw. im verschluesselten Einrichtungs-Ordner.
4. **Sitzung leeren:** Auf gemeinsam genutzten PCs kannst du danach **"Sitzung leeren"** klicken und dich abmelden, sodass keine Daten im Sitzungsspeicher verbleiben.

**Backup-Tipp:** Ueberschreibe nicht jedes Mal dieselbe Datei, sondern bewahre mindestens die letzten 3 bis 4 Staende mit Datum im Dateinamen auf (z. B. `kita-sonnenblume-2026-kw12.zip`, `kita-sonnenblume-2026-kw13.zip`).

---

**Zurueck:** [05 - Stempeluhr, Kiosk & Antraege](05-stempeluhr-kiosk-und-antraege.md) | **Startseite:** [Dokumentations-Uebersicht](../README.md)
