# 06 - Berichte, Zeiterfassung, Druckansicht, Jahreswechsel & ZIP-Modus

Dieses Kapitel behandelt alle Auswertungen und Druckansichten unter `/facilities/{facilityId}/reports`, den jaehrlichen Saldenuebertrag sowie das sichere Arbeiten mit `.zip`-Arbeitsdateien im Datei-/Session-Modus.

---

## 1. Der Berichte-Hub (`/facilities/{facilityId}/reports`)

Der Berichte-Hub buendelt alle druck- und exportfreundlichen Ansichten an einem Ort. Welche Berichte sichtbar sind, richtet sich nach deiner Rolle:

- **Mitarbeitende** sehen ihren eigenen **Einzel-Mitarbeiter-Zeitraumplan** sowie ihre eigene **monatliche Zeiterfassung**.
- **Dienstplaner** sehen zusaetzlich den **Bereichs-/Etagenplan** und Einzelplaene ihres Zustaendigkeitsbereichs.
- **Einrichtungsleitung, Traeger, Admin und Superadmin** haben Zugriff auf alle Berichte inklusive **Jahreszusammenfassung** und **Jahreswechsel-Assistent**.

---

## 2. Bereichs-/Etagenplan (`/facilities/{facilityId}/reports/areas/{year}/{week}`)

Der Bereichs-/Etagenplan ist fuer den Aushang in den Gruppen und Etagen optimiert:

- **Klare Bereichs-Gruppierung:** Zeigt jede Gruppe / Etage als eigenen Block fuer die gewaehlte Kalenderwoche (Mo-Fr).
- **Hin- und Her-Springen transparent dargestellt:** Hilft eine Fachkraft ueber ein Tagesereignis `Springen / Aushelfen` in einer anderen Gruppe aus, markiert der Plan den Einsatz kompakt sowohl im Stammbereich (Abgang mit Zielkuerzel) als auch im Zielbereich (Zugang mit Herkunft und Zeitfenster).
- **Kompaktes Layout & Besetzungs-Uebersicht:** Zeigt kompakte Zeitangaben, Kurznotizen und optional die Besetzungssituation pro Tag. Sensible Krankheitsgruende bleiben in oeffentlichen Aushang-Ansichten datenschutzkonform geschuetzt.

---

## 3. Einzel-Mitarbeiter-Zeitraumplan (`/facilities/{facilityId}/reports/employee-schedule/{staffId}`)

Diese Ansicht erstellt fuer eine einzelne Person einen uebersichtlichen Einsatzplan ueber einen frei waehlbaren Zeitraum (z. B. 2 Wochen, 4 Wochen oder ein ganzer Monat):

- Ideal zum Ausdrucken, Abheften oder schnellen Nachschauen am Smartphone.
- Listet alle Dienste (inkl. mehrerer Zeitbloecke pro Tag), Tagesereignisse und oeffentlichen Hinweise wochenweise gegliedert auf.

---

## 4. Monatliche Zeiterfassung (`/facilities/{facilityId}/reports/timesheet/{staffId}/{year}/{month}`)

Die monatliche Zeiterfassung bereitet einen kompletten Kalendermonat tabellarisch auf - exakt fuer Pruefung, Unterschrift und Ablage:

- **Dynamischer Monatsstatus:** Zeigt auf einen Blick, ob der Monat vollstaendig geplant/gestempelt ist, noch offene Tage enthaelt oder welche Berechnungsgrundlage (Dienstplan vs. abgerechnete Stempelzeiten) gilt.
- **Unterstuetzung fuer 3+ Zeitbloecke:** Auch Tage mit drei oder mehr getrennten Arbeitsbloecken werden vollstaendig und sauber formatiert ausgewiesen.
- **Soll, Ist, Pause & laufender Saldo:** Jeder Tag zeigt Arbeitszeitbloecke, berechnete Pause (inkl. eventueller manueller Korrektur), Tages-Ist, Tages-Soll und Differenz sowie die Monatssumme inklusive uebertragenem Ueberstunden-Saldo.
- **Eigene Mitarbeiter-Bemerkungen vs. Leitungs-Override:**
  - **Mitarbeitende** koennen in ihrer eigenen Monats-Zeiterfassung zu jedem Tag eigene Bemerkungen eintragen (z. B. `"Elternabend nachbereitet"` oder `"Dienstgang Einkauf"`).
  - **Einrichtungsleitung** (bzw. berechtigte Rollen) kann diese Bemerkungen einsehen und bei Bedarf einen offiziellen **Leitungs-Bemerkungstext** ergaenzen bzw. ueberschreiben, der fuer die finale Monatsabrechnung gilt.

---

## 5. DIN-A4-Drucktipps

Alle Berichte (Bereichsplan, Einzelplan, Monats-Zeiterfassung, Jahreszusammenfassung) besitzen ein eigenes Druck-Stylesheet (`print.css`):

- **Direkt ueber den "Drucken"-Button** in der Berichtsansicht starten - Navigation, Formulare und Aktionsbuttons werden beim Drucken automatisch ausgeblendet.
- **Ausrichtung:**
  - **Monatliche Zeiterfassung & Einzelplan:** DIN A4 **Hochformat** (passt im Regelfall kompakt auf 1 Seite pro Monat).
  - **Bereichs-/Etagenplan & Jahreszusammenfassung:** DIN A4 **Querformat** fuer optimale Lesbarkeit aller Wochentage bzw. Spalten.
- **Farben beim Drucken / PDF-Export:** Aktiviere im Druckdialog deines Browsers bei Bedarf die Option **"Hintergrundgrafiken drucken"**, damit Keyword-Farben und Ampel-Badges auch im PDF bzw. Farbausdruck erscheinen.

---

## 6. Jahreszusammenfassung & Jahreswechsel-Assistent

### Jahreszusammenfassung (`/facilities/{facilityId}/reports/annual/{year}`)

Die Jahreszusammenfassung verdichtet das gesamte Planungsjahr fuer alle Mitarbeitenden der Einrichtung in einer Tabelle:

- Ueberstunden-Startsaldo, Jahres-Differenz und **Jahres-Endsaldo**.
- Jahresurlaub (Anspruch + Vorjahresrest), genommene Tage und **Resturlaub**.
- **AZV-Tage** und **Regenerationstage (RT)** (Start, genommen, Rest).
- **Ausfall- und Sonderzaehler** (Bildungsurlaub, Krank, Krank mit Attest, Karenztag, Kindkrank).

### Jahreswechsel-Assistent (`/facilities/{facilityId}/reports/year-rollover/{sourceYear}`)

Zum Jahresende fuehrt der Jahreswechsel-Assistent sicher vom alten in das neue Planungsjahr (erfordert das Recht `report.run_year_rollover`):

1. Oeffne die **Vorschau** fuer das Quelljahr (z. B. `2026 -> 2027`).
2. Pruefe fuer jede Mitarbeiterin die berechneten Uebernahmewerte:
   - Endsaldo Ueberstunden -> neuer Startsaldo im Folgejahr.
   - Resturlaub (inkl. optionaler Optionen fuer Uebertrag / Verfall) -> Starturlaub im Folgejahr.
   - Aktive Stammdaten, Vertragsphasen und Automatisierungs-Einstellungen.
3. Starte den **Jahreswechsel**. Die Einrichtung wechselt kontrolliert auf das neue Planungsjahr, waehrend die Daten des Vorjahres unveraendert fuer Nachweise erhalten bleiben.

---

## 7. Arbeiten im Datei-/ZIP-Modus (`/facilities/{id}/workspace`)

Wenn eine Einrichtung im **Datei-/Session-Modus (`file_zip`)** betrieben wird, liegen operative Personal- und Plandaten bewusst **nicht** dauerhaft in der Server-Datenbank, sondern in einer lokalen, versionierten `.zip`-Arbeitsdatei (Schema-Version `1.0` mit `manifest.json`, `workspace.json` und SHA-256-Integritaetspruefung).

### Typischer Arbeitsablauf im `file_zip`-Modus

1. **Arbeitsdatei laden:** Oeffne `/facilities/{id}/workspace` und lade deine letzte `.zip`-Datei hoch (oder starte beim allerersten Mal ueber **"Leeren Arbeitsbereich initialisieren"**).
2. **Planen & Drucken:** Bearbeite Stammdaten, Wochenplaene, Automatisierung und drucke Berichte wie gewohnt - alle Aenderungen liegen waehrend der Arbeit in deiner privaten Browser-Sitzung.
3. **Exportieren vor dem Abmelden (wichtig!):** Klicke am Ende deiner Sitzung unter `/facilities/{id}/workspace` auf **"Arbeitsdatei herunterladen (.zip)"** und speichere die Datei lokal bzw. im verschluesselten Einrichtungs-Ordner.
4. **Sitzung leeren:** Auf gemeinsam genutzten PCs kannst du danach **"Sitzung leeren"** klicken und dich abmelden, sodass keine Daten im Sitzungsspeicher verbleiben.

**Backup-Tipp:** Ueberschreibe nicht jedes Mal dieselbe Datei, sondern bewahre mindestens die letzten 3 bis 4 Staende mit Datum im Dateinamen auf (z. B. `kita-sonnenblume-2026-kw12.zip`, `kita-sonnenblume-2026-kw13.zip`).

---

**Zurueck:** [05 - Stempeluhr, Kiosk & Antraege](05-stempeluhr-kiosk-und-antraege.md) | **Startseite:** [Dokumentations-Uebersicht](../README.md)
