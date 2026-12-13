# Erweiterte Stammdaten, Vertragsphasen & Strukturierte Tagesereignisse (Phase 8)

## 1. Phase 8A - Erweiterte Mitarbeiter-Stammdaten, Vertragsphasen & Ein-/Austritt

### 1.1 Zeitlich befristete Vertragsphasen (Wochenarbeitszeit von - bis)

- Pro Mitarbeiter koennen beliebig viele lueckenlose oder zeitraumbezogene Vertragsphasen hinterlegt werden (`validFrom`, `validTo`, `weeklyHours`, `weeklyWorkDays`).
- Beispiel: `01.01. - 30.04.: 35,0 h / 5 Tage`, `01.05. - 31.12.: 30,0 h / 5 Tage`.
- Wochenplan, Auto-Planer und Zeiterfassung ziehen fuer jeden Stichtag/jede KW automatisch die gueltige Vertragsphase heran (ohne manuelle Nachpflege in 52 Wochen).

### 1.2 Geburtsdatum & Automatische ArbZG-/JArbSchG-Umschaltung

- Speicherung von `birthDate` (optional; bisheriges `isMinor`-Flag bleibt als Fallback fuer Altbestaende erhalten).
- Berechnung von `unter 18` erfolgt tagesgenau anhand des jeweiligen Arbeitstags (wechselt ein Azubi mitten im Jahr auf 18 Jahre, greift ab dem Geburtstag automatisch ArbZG statt JArbSchG).

### 1.3 Bildungsstand, Fachkraft-Status & Kita-Zusatzmerkmale

- Detaillierte Status-Auswahl: `Schueler/Praktikant`, `Auszubildender`, `FSJ/BFD`, `Erzieherhelfer`, `Ergaenzungskraft`, `Staatlich anerkannter Erzieher`, `Facherzieher` (mit optionaler Fachrichtung), `Sozial-/Kindheitspaedagoge`, `Sonstige`.
- Explizites Flag `countsAsQualifiedSpecialist` (`ist gueltige Fachkraft: Ja/Nein`), sinnvoll vorbelegt und fuer landesspezifische Regelungen individuell anpassbar.
- Optionale Leitungs-Felder: `shortName` (Kuerzel fuer Druck), `contractEndDate`, `probationEndDate`, ruhende Phasen (`Elternzeit`/`Mutterschutz`/`Beschaeftigungsverbot` von-bis), Zusatzfunktionen (`Ersthelfer` inkl. gueltig-bis, `Brandschutzhelfer`, `Praxisanleiter`, `InsOfa`) sowie `additionalLeaveDays` (Leitung-only).

### 1.4 Ein- & Austritt mitten im Jahr + Anteiliger Urlaubsrechner

- `entryDate` und `exitDate` pro Mitarbeiter:
  - Tage vor Eintritt oder nach Austritt werden im Dienstplan als inaktiv markiert und im Auto-Planer ausgeschlossen.
  - Integrierter **Anteiliger-Urlaub-Vorschlag** (Zwoelftelung nach vollen Beschaeftigungsmonaten + Hinweis auf gesetzliche/tarifliche Besonderheiten), den die Leitung mit 1 Klick uebernehmen oder manuell anpassen kann.

## 2. Phase 8B - Strukturierte Tagesereignisse, Vorlagen & Gruppenabdeckung

### 2.1 Einrichtungs-Ereignisvorlagen (konfigurierbar)

Standardvorlagen (erweiterbar durch Leitung):

- `Aushelfen / Springen in Gruppe X` (mit Zielbereich + `von - bis`, zaehlt in Zielgruppe statt Stammgruppe)
- `MPA (Mittelbare paedagogische Arbeit)` (`countsInGroupCoverage = false`)
- `Homeoffice` (`countsInGroupCoverage = false`)
- `Elterngespraech` (`countsInGroupCoverage = false`, optionales Notiz-/Gespraechspartner-Feld mit Datenschutzhinweis)
- `Etagenbesprechung`, `Dienstberatung`, `Jour-Fixe` (`countsInGroupCoverage = false`)
- `Individuelle Notiz` (Freitext, optionales Zeitfenster, Waehlbar ob Gruppenabdeckung)

### 2.2 Selbst-Eintragung durch Mitarbeitende (pro Einrichtung steuerbar)

- Leitung kann pro Ereignisvorlage freigeben (`allowEmployeeSelfEntry: bool`), ob Mitarbeitende dieses Ereignis selbst an ihrem Arbeitstag eintragen duerfen (z. B. `Elterngespraech von 10:00 bis 10:45`).
- Datenschutz: Optionale Freitext-Details (z. B. Gespraechspartner) sind im Teamplan fuer unbeteiligte Mitarbeitende ausgeblendet.

### 2.3 Exakte Wirkung in Besetzungspruefung & Auto-Planer

- Ereignisse mit `countsInGroupCoverage = false` (wie `Homeoffice`, `MPA`, `Elterngespraech`) zaehlen normal als Arbeitszeit, werden im `StaffingCoverageEvaluator` waehrend ihres Zeitfensters (oder ganztags) aber **nicht** als Gruppenbesetzung gewertet.
- `Springen`-Ereignisse verschieben die Besetzungswirkung im Fenster `[von, bis]` dynamisch in die angegebene Zielgruppe.
