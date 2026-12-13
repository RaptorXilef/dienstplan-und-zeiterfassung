# Projektueberblick: Dienstplan & Zeiterfassung

## 1. Zielsetzung

Abloesung einer komplexen, fehleranfaelligen Excel-Dienstplanvorlage (Version 1.0.1.0, 53 Wochenblaetter, bis zu 70 Mitarbeitende) durch eine moderne, wartungsarme und intuitiv bedienbare Symfony-Webanwendung.

Zielgruppe sind soziale und paedagogische Einrichtungen:

- Kindertagesstaette (Kita)
- Hort
- Schule

## 2. Kernanforderungen

- **Exakter Rechenkern:** Alle arbeitszeitrechtlichen Regeln (Pausen nach ArbZG und JArbSchG, geteilte Dienste, Abwesenheitsanteile, rollierende Konten) muessen nachvollziehbar, deterministisch und 100 % unit-testbar abgebildet werden.
- **Mandantenfaehigkeit (Einrichtungen):** Mehrere Einrichtungen koennen unabhaengig verwaltet werden (eigene Stammdaten, Einstellungen, Bereiche/Etagen, Mitarbeitende, Accounts).
- **Dual-Storage pro Einrichtung:** Jede Einrichtung kann individuell konfiguriert werden auf:
  1. **Datenbank-Modus (DB):** Dauerhafte Speicherung in MariaDB/MySQL (Standard fuer Team- und Mehrbenutzerbetrieb).
  2. **Datei-/Session-Modus (JSON/ZIP):** Kein dauerhaftes Speichern von Mitarbeiter- oder Dienstplandaten auf dem Server; Daten werden beim Oeffnen hochgeladen (versionierte JSON-Datei im ZIP-Container), im Browser/fluechtiger Session bearbeitet und beim Speichern wieder als ZIP heruntergeladen.
- **Rollen & Datenschutz:** Getrennte Rollen (Admin, Leitung, Dienstplaner, Mitarbeiter) mit strikter Datentrennung. Mitarbeitende sehen im Gesamtplan ausschliesslich oeffentliche Einsatzzeiten, niemals fremde Salden, Urlaubsstaende oder Krankheitsgruende.
- **Flexible Ansichten & Druck:** Ein Datenbestand speist mehrere Ansichten (Gesamtplan, Etagen-/Bereichsplan, Einzel-MA-Zeitraum, Zeiterfassung, Jahresuebersicht) mit konfigurierbaren Detailstufen und druckfreundlichem Layout.
- **Spaetere Planungsautomatisierung:** Vorlagen, wiederkehrende Muster, rollende Dienste und Mindestbesetzungspruefung (z. B. Frueh-/Spaetdienst) sollen modular andockbar sein.

## 3. Offene Klaerungspunkte (aus Excel-Export nachzuliefern)

In der bisherigen Excel-Analyse (`Teil1.md` bis `Teil5_2.md`) wurde `Teil5_2.md` wegen der Groesse von `Zeiterfassung_Matrix` vor dem Ende abgeschnitten. Folgende drei Blaetter muessen vor dem finalen Einfrieren der Fachspezifikation noch kurz nachgereicht bzw. geprueft werden:

- [ ] Blatt `Listen`: Exakte Werte der Spalten `C` (voll bezahlte Abwesenheiten), `E` (unbezahlte/0h-Eintraege), `R` (0,25-Abwesenheiten), `T` (0,5-Abwesenheiten) und `V` (0,75-Abwesenheiten) sowie die exakten Stufen der Pausentabellen `PauseZeitErw` und `PauseZeitJug` (falls Abweichungen von den Standard-ArbZG/JArbSchG-Schwellen existieren).
- [ ] Blatt `Zeiterfassung`: Layout, Spalten und Summenformeln des monatlichen/zeitraumbezogenen Mitarbeiter-Stundennachweises.
- [ ] Blatt `Jahreszusammenfassung`: Kennzahlen, Aggregationen und Jahreswechsel-Uebertraege.
- [ ] Detailentscheidung Datei-Modus: Soll im JSON/ZIP-Modus pro Einrichtung komplett stateless (Browser-State + stateless API fuer Berechnung/PDF) oder mit fluechtiger PHP-Session waehrend der Bearbeitung gearbeitet werden?
