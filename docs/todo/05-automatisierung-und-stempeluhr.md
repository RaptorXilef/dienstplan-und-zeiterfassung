# Automatisierung, Besetzungsregeln, Stempeluhr & Antraege (Phasen 5 bis 7)

## 1. Phase 5A - Schichttypen, Qualifikationen, Vorlagen & Besetzungs-Regelwerk

### 1.1 Einrichtungs-Schichttypen (pro Einrichtung konfigurierbar)

Standardvorlagen (koennen pro Einrichtung umbenannt, angepasst oder erweitert werden):

- `Fruehdienst`: `06:15 - 07:30`
- `Hauptarbeitszeit`: `07:30 - 16:00`
- `Kernzeit`: `09:30 - 14:30`
- `Spaetschicht`: `16:00 - 16:30`
- `Spaetdienst`: `16:30 - 17:30`

### 1.2 Erweiterte Mitarbeiter-Merkmale (fuer Regeln & Planung)

- `qualification`: `fachkraft` (Standard), `ergaenzungskraft`, `auszubildender`, `schueler_praktikant`
- `isKeyHolder`: optional (`bool`, fuer Frueh-/Spaetdienst-Schliessberechtigung)
- `secondaryAreaIds`: optionale Liste zusaetzlicher erlaubter Bereiche/Gruppen (Springer-Einsaetze)

### 1.3 Besetzungsregeln (Staffing Rules - pro Einrichtung)

Jede Regel definiert:

- Geltungsbereich: `gesamthaus` ODER konkreter `Bereich/Gruppe`
- Wochentage (`Mo-Fr` oder einzelne Tage)
- Zeitfenster (`von - bis`, z. B. direkt aus Schichttyp oder frei)
- Besetzungsgrenzen:
  - `minStaff` (Hard Constraint, z. B. `2`)
  - `idealStaff` (Soft Constraint, optional, z. B. `"besser 4"` oder `"besser 3"`)
  - `maxStaff` (optional, z. B. `min = max = 1` fuer `"genau 1"`)
  - `minQualifiedAdults` (Hard Constraint: Mindestanzahl volljaehriger Nicht-Azubis/Nicht-Schueler, z. B. `>= 1`)

### 1.4 Vorlagen, Muster & Rollende Dienste

- Wochenvorlagen speichern und auf Zielwoche(n) anwenden (ohne bestehende Urlaubs-/Krankheits-/Feiertagseintraege zu ueberschreiben).
- Wiederkehrende Mitarbeiter-Muster (feste Arbeitstage/-zeiten).
- Rollende Dienste (z. B. rotierender Frueh-/Spaetdienst ueber Kalenderwochen).
- Live-Besetzungspruefung im Wochenplan (Ampel-Uebersicht pro Zeitfenster/Bereich).

## 2. Phase 5B - Optionaler Auto-Scheduler (Automatische Dienstplan-Generierung)

### 2.1 Mitarbeiter-Planungsregeln (Employee Scheduling Constraints)

Pro Mitarbeiter (plus Einrichtungs-Standardwerte):

- Bevorzugtes / erlaubtes taegliches Arbeitszeitfenster (z. B. `08:00 - 13:00` oder flexibel innerhalb `07:30 - 15:30`)
- Tagesweise Ausnahmen (z. B. `"nur Di oder Do Spaetdienst bis 17:30"`)
- Max. Anzahl pro Schichttyp je Woche (z. B. max. 1x Spaetdienst fuer MA H, allgemein max. 2x, Ziel 1x)
- Optionale Schichttypen (z. B. optional 1x/Woche Fruehdienst)
- Praeferenzen (Soft Constraint, z. B. `"F wenn moeglich immer Montag Spaetdienst"`)
- Mehrwochen-Fairness-Regeln (z. B. `"maximal 1x alle 4 Wochen Freitag Spaetdienst"`)

### 2.2 Gesetzliche & Schutzregeln im Solver

- Respektiert bestehende Abwesenheiten (`Urlaub`, `Krank`, `AZV`, `RT`, `Feiertag`, `Schule`) und manuell gesperrte Eintraege.
- Berechnet Pausen und Netto-Soll ueber den bestehenden `ShiftPlanning/Domain`-Kern (`BreakCalculator`, `DailyWorkTimeCalculator`).
- Prueft gesetzliche Hoechstarbeitszeit (10h Erwachsene, 8h Jugendliche) und 11-Stunden-Ruhezeit zwischen zwei Arbeitstagen.
- Erzeugt immer einen **Entwurf (Draft)** mit transparentem Regel- & Konfliktbericht, der vor dem Speichern frei manuell angepasst werden kann.

## 3. Phase 6 - Optionale Ist-Zeiterfassung (Stempeluhr) & Vier-Augen-Freigabe

- Pro Einrichtung aktivierbar (`timeTrackingEnabled` + Wahl, ob Ueberstunden aus Dienstplan-Soll oder gestempelter Ist-Zeit berechnet werden).
- Mitarbeiter-Stempelung: `Einchecken` (Arbeitsbeginn), `Pause starten`, `Pause beenden`, `Auschecken` (Arbeitsende) - optional auch als Kiosk-Modus fuer Einrichtungs-Tablet.
- **Manipulationsschutz & Bestaetigungspflicht:**
  - Nachtraegliche Aenderungen an gestempelten Zeiten nur durch Leitung (oder explizit delegierten Dienstplaner).
  - Jede Aenderung legt eine unveraenderliche Revisionshistorie an (`alter Wert`, `neuer Wert`, `Begruendung`, `Bearbeiter`, `Zeitstempel`).
  - Geaenderte Eintraege erhalten den Status `Bestaetigung durch Mitarbeiter ausstehend` und sind fuer den Mitarbeiter transparent sichtbar (Bestaetigen oder Einspruch/Rueckfrage).

## 4. Phase 7 - Self-Service Antraege & Krankmeldungs-Assistent

- **Arbeitszeitkorrektur-Antrag:** Mitarbeiter beantragt fehlendes Ein-/Auschecken mit Uhrzeit & Begruendung -> Leitung bestaetigt oder lehnt mit 1 Klick ab.
- **Urlaubs-/AZV-/RT-Antrag:** Mitarbeiter stellt Zeitraum-Antrag -> System zeigt Restkontingent & Ueberschneidungen im Bereich -> Leitung bestaetigt/lehnt mit 1 Klick ab -> bei Genehmigung automatischer Eintrag im Dienstplan.
- **Krankmeldungs-Assistent (Leitung):** Markiert Mitarbeiter ueber Zeitraum (`von - bis`) als `Krank`, `Krank mit Attest`, `Kindkrank` oder `Karenztag` -> automatische Befuellung aller betroffenen Werktage im Plan.
