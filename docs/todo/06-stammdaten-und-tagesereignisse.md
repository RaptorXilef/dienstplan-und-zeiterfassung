# Erweiterte Stammdaten, Flexible Arbeitswoche & Tagesereignisse (Phase 8)

## 1. Phase 8A [Erledigt] - Erweiterte Stammdaten, Vertragsphasen, Flexible Arbeitswoche & Live-Restzeit

### 1.1 Zeitlich befristete Vertragsphasen (Wochenarbeitszeit von - bis)

- Pro Mitarbeiter koennen beliebig viele lueckenlose oder zeitraumbezogene Vertragsphasen hinterlegt werden (`validFrom`, `validTo`, `weeklyHours`, `weeklyWorkDays`).
- Beispiel: `01.01. - 30.04.: 35,0 h / 5 Tage`, `01.05. - 31.12.: 30,0 h / 5 Tage`.
- Wochenplan, Auto-Planer und Zeiterfassung ziehen fuer jeden Stichtag / jede KW automatisch die gueltige Vertragsphase heran (ohne manuelle Nachpflege in 52 Wochen).

### 1.2 Ungleichmaessige Tagesstunden-Verteilung & Flexible 3-/4-Tage-Woche

- **Tagesverteilung der Wochenstunden (pro Mitarbeiter / Vertragsphase):**
  - Wahl zwischen **gleichmaessiger Verteilung** (Standard, z. B. `32 h / 4 Tage = 8 h/Tag`) ODER **individueller Verteilung** (z. B. `32 h` auf 5 Tage als `4 Tage x 6:00 h + 1 Tag x 8:00 h` inkl. entsprechender ArbZG-Pause - entweder an festen Wochentagen oder als flexibles Tagesstunden-Kontingent fuer den Auto-Scheduler).
- **Reduzierte Arbeitstage (z. B. 4-Tage- oder 3-Tage-Woche) - Modus fuer freie/externe Tage:**
  - `Fest` (z. B. immer Mittwoch)
  - `Automatisch optimal` (Auto-Scheduler waehlt pro Woche den Tag, an dem es anhand der Besetzungsregeln am besten passt)
  - `Automatisch aus Auswahl` (Auto-Scheduler waehlt pro Woche aus einer festgelegten Teilmenge, z. B. nur Mi, Do oder Fr)
- **Art des Nicht-Einrichtungstags (konfigurierbar pro Mitarbeiter):**
  - `Frei` (kein Arbeitstag, Soll-Tage reduziert, 0 h Arbeitszeit)
  - **Externer / sonstiger Arbeitstag** (frei benennbar, z. B. `IT-Tag`, `Verwaltungstag`, `Traeger-Aufgabe`): zaehlt mit definierter Stundenanzahl (oder Tages-Soll) als regulaere Arbeitszeit, wird aber **nicht** in der Einrichtungs-/Gruppenabdeckung gezaehlt und vom Auto-Planer nicht mit Gruppendienst belegt.

### 1.3 Live-Restzeit- & Ueberplanungs-Anzeige im manuellen Wochenplan

- Direkt pro Mitarbeiterzeile in der Wochenplanungs-Matrix (live aktualisiert bei Eingabe, `/preview`, `/fill-remaining` und `/save`):
  - Zeigt klar und farblich hervorgehoben an, wie viel Netto-Arbeitszeit in dieser Woche beim Mitarbeiter noch eingeplant werden kann bzw. wie viel ueber dem Wochen-Soll liegt (z. B. `Noch +6:00 h offen`, `Soll erreicht (0:00)`, `-1:30 h ueberplant`).
  - Beruecksichtigt automatisch die aktive Vertragsphase, Pausen, Abwesenheiten und externe Arbeitstage (z. B. `IT-Tag`).

### 1.4 Geburtsdatum & Automatische ArbZG-/JArbSchG-Umschaltung

- Speicherung von `birthDate` (optional; bisheriges `isMinor`-Flag bleibt als Fallback fuer Altbestaende erhalten).
- Berechnung von `unter 18` erfolgt tagesgenau anhand des jeweiligen Arbeitstags (wechselt ein Azubi mitten im Jahr auf 18 Jahre, greift ab dem Geburtstag automatisch ArbZG statt JArbSchG).

### 1.5 Bildungsstand, Fachkraft-Status & Kita-Zusatzmerkmale

- Detaillierte Status-Auswahl: `Schueler/Praktikant`, `Auszubildender`, `FSJ/BFD`, `Erzieherhelfer`, `Ergaenzungskraft`, `Staatlich anerkannter Erzieher`, `Facherzieher` (mit optionaler Fachrichtung), `Sozial-/Kindheitspaedagoge`, `Sonstige`.
- Explizites Flag `countsAsQualifiedSpecialist` (`ist gueltige Fachkraft: Ja/Nein`), sinnvoll vorbelegt und fuer landesspezifische Kita-Regelungen individuell anpassbar.
- Optionale Leitungs-Felder:
  - `shortName` (Plan-Kuerzel / Rufname fuer kompakte Druckplaene, z. B. `A. Meyer` oder `AM`)
  - **Kita-Zusatzfunktionen** (Tags + optionales Ablauf-/Auffrischungsdatum): `Ersthelfer`, `Brandschutzhelfer`, `Praxisanleiter`, `Kinderschutzfachkraft (InsOfa)`, `Sicherheitsbeauftragter`
  - **Zusatzurlaub** (`additionalLeaveDays`, z. B. Schwerbehinderung - streng vertrauliches Leitung-only-Feld, separat ausgewiesen)
  - Optionale Befristung (`contractEndDate`), Probezeit (`probationEndDate`) und ruhende Phasen (`Elternzeit`, `Mutterschutz`, `Beschaeftigungsverbot` von - bis)

### 1.6 Ein- & Austritt mitten im Jahr + Anteiliger Urlaubsrechner

- `entryDate` und `exitDate` pro Mitarbeiter:
  - Tage vor Eintritt oder nach Austritt werden im Dienstplan als inaktiv markiert und im Auto-Planer ausgeschlossen.
  - Integrierter **Anteiliger-Urlaub-Vorschlag** (Zwoelftelung nach vollen Beschaeftigungsmonaten + Hinweis auf gesetzliche/tarifliche Besonderheiten), den die Leitung mit 1 Klick uebernehmen oder manuell anpassen kann.

## 2. Phase 8B [Erledigt] - Strukturierte Tagesereignisse, Vorlagen & Gruppenabdeckung

### 2.1 Einrichtungs-Ereignisvorlagen (konfigurierbar)

Standardvorlagen (erweiterbar durch Leitung):

- `Aushelfen / Springen in Gruppe X` (mit Zielbereich + `von - bis`, zaehlt im Zeitfenster in der Zielgruppe statt in der Stammgruppe)
- `MPA (Mittelbare paedagogische Arbeit)` (`countsInGroupCoverage = false`)
- `Homeoffice` (`countsInGroupCoverage = false`)
- `Elterngespraech` (`countsInGroupCoverage = false`, optionales Notiz-/Gespraechspartner-Feld mit Datenschutzhinweis)
- `Etagenbesprechung`, `Dienstberatung`, `Jour-Fixe` (`countsInGroupCoverage = false`)
- `Individuelle Notiz` (Freitext, optionales Zeitfenster, waehlbar ob Gruppenabdeckung)

### 2.2 Selbst-Eintragung durch Mitarbeitende (pro Einrichtung steuerbar)

- Leitung kann pro Ereignisvorlage freigeben (`allowEmployeeSelfEntry: bool`), ob Mitarbeitende dieses Ereignis selbst an ihrem Arbeitstag eintragen duerfen - insbesondere:
  - `Elterngespraech` (`von - bis`, z. B. `10:00 bis 10:45`, optional mit wem)
  - **Spontanes Aushelfen / Springen** (`von - bis` in Zielgruppe X, wenn ein Mitarbeiter spontan in einer anderen Gruppe aushilft oder ausgeholfen hat)
  - Weitere individuell freigegebene Vorlagen.
- Datenschutz: Optionale Freitext-Details (z. B. Gespraechspartner) sind im Teamplan fuer unbeteiligte Mitarbeitende ausgeblendet.

### 2.3 Exakte Wirkung in Besetzungspruefung & Auto-Planer

- Ereignisse mit `countsInGroupCoverage = false` (wie `Homeoffice`, `MPA`, `Elterngespraech`, `Dienstberatung`, `Etagenbesprechung`, `Jour-Fixe`) zaehlen normal als Arbeitszeit, werden im `StaffingCoverageEvaluator` waehrend ihres Zeitfensters (oder ganztags) aber **nicht** als Gruppenbesetzung gewertet.
- `Springen`-Ereignisse (sowohl von Planern geplant als auch von Mitarbeitenden spontan gemeldet) ziehen die Person im Zeitfenster `[von, bis]` dynamisch aus der Stammgruppe ab und zaehlen sie in der Zielgruppe zur Besetzung hinzu.
