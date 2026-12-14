# Automatisierung, Besetzungsregeln, Stempeluhr & Antraege (Phasen 5 bis 7)

## 1. Phase 5A [Erledigt] - Schichttypen, Qualifikationen, Vorlagen & Besetzungs-Regelwerk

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
  - `requireKeyHolder` (Hard Constraint: mindestens 1 Schluesselkraft)

### 1.4 Vorlagen, Muster & Rollende Dienste

- Wochenvorlagen speichern und auf Zielwoche(n) anwenden (ohne bestehende Urlaubs-/Krankheits-/Feiertagseintraege zu ueberschreiben).
- Wiederkehrende Mitarbeiter-Muster (feste Arbeitstage/-zeiten).
- Rollende Dienste (z. B. rotierender Frueh-/Spaetdienst ueber Kalenderwochen).
- Live-Besetzungspruefung im Wochenplan (Ampel-Uebersicht pro Zeitfenster/Bereich).

## 2. Phase 5B [Erledigt] - Optionaler Auto-Scheduler (Automatische Dienstplan-Generierung)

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
- Prueft gesetzliche Hoechstarbeitszeit (10h Erwachsene, 8h Jugendliche) und 11-Stunden-Ruhezeit (12h Jugendliche) zwischen zwei Arbeitstagen.
- Erzeugt immer einen **Entwurf (Draft)** mit transparentem Regel- & Konfliktbericht, der vor dem Speichern frei manuell angepasst werden kann.

## 3. Phase 6 [Erledigt] - Optionale Ist-Zeiterfassung (Stempeluhr) & Vier-Augen-Freigabe

- Pro Einrichtung im DB-Modus aktivierbar (`timeTrackingEnabled` + Wahl, ob Ueberstunden aus Dienstplan-Soll [`Schedule`, Standard] oder gestempelter Ist-Zeit [`TrackedTime`] berechnet werden).
- Mitarbeiter-Stempelung: `Einchecken` (Arbeitsbeginn), `Pause starten`, `Pause beenden`, `Auschecken` (Arbeitsende) - optional als spaetere Ausbaustufe auch als Kiosk-Modus fuer Einrichtungs-Tablet.
- **Manipulationsschutz & Bestaetigungspflicht (Vier-Augen-Prinzip):**
  - Nachtraegliche Aenderungen an gestempelten Zeiten nur durch Leitung (oder explizit delegierten Dienstplaner).
  - Jede Aenderung legt eine unveraenderliche Revisionshistorie an (`alter Wert`, `neuer Wert`, `Begruendung`, `Bearbeiter`, `Zeitstempel`).
  - Geaenderte Eintraege erhalten den Status `Bestaetigung durch Mitarbeiter ausstehend` und sind fuer den Mitarbeiter transparent sichtbar (Bestaetigen oder Einspruch/Rueckfrage).

## 4. Phase 7A [Erledigt] - Antraege, Kontingente, Krankmeldungs-Assistent & Plan-Markierungen

- **Urlaubs-/AZV-/RT- & Mehrzeitabbau-Antraege (`src/AbsenceRequests/`):**
  - Mitarbeiter beantragen Urlaub, AZV, RT oder Mehrzeitabbau (tageweise ODER stundenweise mit Uhrzeit `von - bis`).
  - Optionale Einrichtungseinstellung: `autoApproveHourlyOvertimeReduction` (stundenweiser Mehrzeitabbau wird automatisch genehmigt, sofern kein Kontingentkonflikt vorliegt).
  - Leitung genehmigt oder lehnt ab (mit optionaler Begruendung). Bei Genehmigung erfolgt der automatische Eintrag in alle betroffenen Werktage im Dienstplan.
- **Konfigurierbare Kontingente (Quotas, z. B. Ferien vs. ausserhalb der Ferien):**
  - Leitung legt Zeitraeume (z. B. `Ferien` mit max. 1 pro Bereich / max. 3 im Haus; Standard ausserhalb der Ferien: max. 2 pro Bereich / max. 4 im Haus) fest.
  - Bei Antragstellung sehen Mitarbeitende datenschutzkonform freie vs. belegte Kapazitaeten (ohne fremde Namen oder Gruende).
  - Optional duerfen auch bereits belegte Zeitraeume beantragt werden; die Leitung sieht dann am Antrag einen deutlichen Kontingent-Hinweis.
- **Krankmeldungs-Assistent (Leitung):**
  - Markiert Mitarbeiter ueber Zeitraum (`von - bis`) als `Krank`, `Krank mit Attest`, `Kindkrank` oder `Karenztag` -> automatische Befuellung aller Werktage im Dienstplan (funktioniert in DB- und FileZip-Modus).
- **Arbeitszeitkorrektur-Antrag (Stempeluhr):**
  - Mitarbeiter beantragt fehlendes Ein-/Auschecken mit Uhrzeit & Begruendung -> Leitung bestaetigt oder lehnt mit 1 Klick ab (aktualisiert `TimeRecord` inkl. Revisionshistorie).
- **Sichtbarkeit & Auto-Planer-Schutz:**
  - Vorab bekannte Abwesenheiten (Krankenschein bis Datum X, genehmigter Urlaub, genehmigter Mehrzeitabbau) werden in der manuellen Planungsmatrix deutlich mit Farbe, Symbol und Zeitraum-Badge markiert (fuer andere Mitarbeitende datenschutzmaskiert) und im Auto-Planer automatisch respektiert.

## 5. Phase 7B [Erledigt] - Diensttausch, Krankheitsvertretung, Teil-Autoplanung & Monatslimits

- **Diensttausch mit individuellen Zeiten (auch bei unterschiedlichen Wochenstunden):**
  - Beispiel: MA 1 (`09:00-17:30`) und MA 2 (`08:00-14:00`) tauschen und geben jeweils ihre neuen Zeiten an (z. B. MA 1 `07:30-16:00`, MA 2 `11:30-17:30`).
  - Freigabe: Zustimmung beider Mitarbeitenden ODER direkte Bestaetigung durch Dienstplaner / Leitung.
- **Krankheitsvertretung & spontane Verlaengerung:**
  - Uebernahme eines Dienstes eines krankgemeldeten Kollegen (z. B. Spaetdienst) oder Verlaengerung des eigenen Dienstes (z. B. `09:00-15:00` -> `07:30-16:00`) mit Bestaetigung durch Dienstplaner / Leitung (Krank-Eintrag bleibt unberuehrt).
- **Nicht-blockierende Besetzungswarnung:**
  - Verletzt eine Planung oder ein Tausch Frueh-/Spaetdienst, Kernzeit oder Mindestbesetzung, erscheint ein eindeutiger Hinweis, ohne die Weiterarbeit zu blockieren.
- **1-Klick-Ergaenzung ("Rest automatisch ergaenzen"):**
  - Direkt im Wochenplan: manuell geplante Dienste (auch ungespeicherte) und Abwesenheiten bleiben unangetastet, nur offene Tage/Mitarbeitende werden regelbasiert ergaenzt.
- **Monatslimits im Auto-Scheduler:**
  - Konfigurierbare Monatsgrenzen pro Schichttyp (z. B. max. 5x/Monat Spaetdienst) sowie wochentagsspezifische Monatsgrenzen (z. B. max. 3x/Monat montags Spaetdienst).

## 6. Phase 7C [Offen / In Arbeit] - 3-Ebenen-Zeitmodell, Stempeluhr-Praxis & Leitungs-Alarme

### 6.1 3-Ebenen-Zeitmodell (Plan vs. Abrechnungs-Ist vs. Physische Anwesenheit)

1. **Original-Dienstplan (Soll):** Bleibt unveraendert erhalten.
2. **Ist-Arbeitszeit / Korrektur (Basis fuer Mehrzeit):**
   - **Standard-Modus (Dienstplan ohne Stempeluhr):** Dienstplaner/Leitung koennen nachtraeglich reale Abweichungen als eigene Ist-Korrektur (inkl. Grund) erfassen, ohne den Original-Dienstplan zu ueberschreiben; die Mehrzeitberechnung nutzt diese Ist-Korrektur.
   - **Stempeluhr-Modus (`TrackedTime`):** Wird automatisch aus Ein-/Auschecken und der gewaehlten Abrechnungszeit gefuellt.
3. **Physische Anwesenheit (Versicherungs-/Anwesenheitsnachweis):**
   - Echte Check-in-/Check-out- und Pausen-Zeitstempel (`physicalSegments`, `physicalBreaks`) werden immer unveraenderlich dokumentiert, auch wenn fuer die Stundenberechnung der geplante Beginn/das geplante Ende gewaehlt wurde (z. B. 16:20 ausgeloggt bei geplanter Zeit bis 16:00).

### 6.2 Check-in / Check-out Rueckfragen & Spontane Mehrzeit

- **Check-in-Rueckfrage:** Bei frueherem/spaeterem Einchecken (z. B. `07:20` statt geplant `07:30`, ab konfigurierbarer Schwelle) fragt das System: Arbeitszeit ab `07:30` oder ab `07:20` beginnen? (`07:20` bleibt immer als physische Anwesenheit gespeichert.)
- **Check-out-Rueckfrage:** Bei Abweichung vom geplanten Ende (z. B. `16:20` statt `16:00`) Auswahl zwischen `16:00` oder `16:20` bzw. bei Abweichung an beiden Enden alle 4 Kombinationen (`08:00-14:00`, `07:50-14:20`, `08:00-14:20`, `07:50-14:00`), wobei die echte Stempelzeit immer als physische Anwesenheit dokumentiert bleibt.
- **Grund bei spontaner Mehrzeit:** Bei gewaehlter Mehrzeit oder fehlender Pause kann der Mitarbeiter direkt beim Auschecken einen Grund (Schnellauswahl + Freitext) angeben.

### 6.3 Pausen-Karenzzeit & Leitungs-Alarme

- **Pausen-Karenzzeit:** Pro Einrichtung einstellbare Toleranz (z. B. `10` Minuten) beim Aus-/Einchecken der Pause (falls man nicht sofort an den PC zum Wiedereinchecken kommt).
- **Spontane Mehrzeit ohne Pause:** Beispiel: Geplant `08:00-14:00`, spontan bis `14:30` geholfen ohne Pause -> kann mit Begruendung als Mehrzeit dokumentiert werden, zeigt dem Mitarbeiter aber sofort einen klaren Hinweis zur gesetzlichen Pausenpflicht.
- **Leitungs-Alarme:** Konfigurierbare Schwellenwerte pro Einrichtung (z. B. ab `X` Pausen-Hinweisen oder ab `Y` Minuten spontaner Mehrzeit innerhalb von `Z` Tagen) loesen eine sichtbare Meldung fuer die Leitung aus.
