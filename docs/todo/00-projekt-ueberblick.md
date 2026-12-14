# Projektueberblick: Dienstplan & Zeiterfassung

## 1. Zielsetzung

Abloesung einer komplexen, fehleranfaelligen Excel-Dienstplanvorlage (Version 1.0.1.0, 53 Wochenblaetter, bis zu 70 Mitarbeitende) durch eine moderne, wartungsarme und intuitiv bedienbare Symfony-Webanwendung.

Zielgruppe sind soziale und paedagogische Einrichtungen:

- Kindertagesstaette (Kita)
- Hort
- Schule

## 2. Kernanforderungen

- **Exakter Rechenkern:** Alle arbeitszeitrechtlichen Regeln (Pausen nach ArbZG und JArbSchG, geteilte Dienste, Abwesenheitsanteile, rollierende Konten) muessen nachvollziehbar, deterministisch und 100 % unit-testbar abgebildet werden.
- **Mandanten- & Traegerfaehigkeit (Einrichtungen):** Mehrere Einrichtungen koennen unabhaengig oder gebuendelt unter einem Traeger verwaltet werden (eigene Stammdaten, Einstellungen, Bereiche/Etagen, Mitarbeitende, Accounts).
- **Dual-Storage pro Einrichtung:** Jede Einrichtung kann individuell konfiguriert werden auf:
  1. **Datenbank-Modus (DB):** Dauerhafte Speicherung in MariaDB/MySQL (Standard fuer Team-, Mehrbenutzer-, Antrags- und Stempeluhr-Betrieb).
  2. **Datei-/Session-Modus (JSON/ZIP):** Kein dauerhaftes Speichern von Mitarbeiter- oder Dienstplandaten auf dem Server; Daten werden beim Oeffnen hochgeladen (versionierte JSON-Datei im ZIP-Container), im Browser/fluechtiger Session bearbeitet und beim Speichern wieder als ZIP heruntergeladen.
- **6-stufiges Rollen-, Sicherheits- & Datenschutzkonzept:** Getrennte Rollen (Superadmin, Admin, Traeger, Einrichtungsleitung, Dienstplaner, Mitarbeiter) mit strikter Datentrennung, anpassbaren Berechtigungsgruppen, delegierbaren Einzelrechten, verpflichtender MFA (TOTP / Passkeys) fuer Superadmin & Admin sowie Sicherheits-Audit-Log. Mitarbeitende sehen im Gesamtplan ausschliesslich oeffentliche Einsatzzeiten, niemals fremde Salden, Urlaubsstaende oder Krankheitsgruende.
- **Flexible Ansichten & Druck:** Ein Datenbestand speist mehrere Ansichten (Gesamtplan, Etagen-/Bereichsplan, Einzel-MA-Zeitraum, Zeiterfassung, Jahresuebersicht) mit konfigurierbaren Detailstufen und druckfreundlichem DIN-A4-Layout.
- **Planungsautomatisierung, Stempeluhr & Self-Service:** Schichttypen, Vorlagen, wiederkehrende Muster, rollende Dienste, Mindestbesetzungspruefung (z. B. Frueh-/Spaetdienst), optionaler regelbasierter Auto-Scheduler, Diensttausch/Vertretung, optionale Live-Stempeluhr (inkl. Vier-Augen-Bestaetigung) sowie Urlaubs-/Mehrzeit-/Krankmeldungs-Workflows.
- **Betrieb ohne CLI / SSH (IONOS & Free-Hoster):** Vollstaendige Ersteinrichtung (`/setup`), Wartung mit Step-Up-Auth (`/admin/system`) und Post-Deploy-Migration (`/deploy/migrate` & `/deploy`) per FTP und Browser.

## 3. Geklaerte Klaerungspunkte (aus der Excel-Analyse abgeschlossen)

- [x] Blatt `Listen`: Exakte Werte der Spalten `C` (voll bezahlte Abwesenheiten), `E` (unbezahlte/0h-Eintraege), `R` (0,25-Abwesenheiten), `T` (0,5-Abwesenheiten), `V` (0,75-Abwesenheiten), `G` (Infotexte) und `O:P` (Ausschreibungen) sowie Standard-Pausenschwellen (`PauseZeitErw` / `PauseZeitJug`) ausgewertet und in `01-fachlogik-und-rechenkern.md` sowie `AbsenceCodeCatalog` / `BreakCalculator` umgesetzt.
- [x] Blatt `Zeiterfassung`: Layout, Spalten, Summenformeln, Bemerkungs-Override (`"x"` / Freitext) und dynamischer Monatsstatus (`Dienstplan` vs. `Arbeitszeiterfassung`) ausgewertet und in `src/Reporting/` umgesetzt.
- [x] Blatt `Jahreszusammenfassung`: Kennzahlen, Aggregationen und Jahreswechsel-Uebertraege in `src/Reporting/` umgesetzt.
- [x] Detailentscheidung Datei-Modus: Fluechtige PHP-Session (`FileSessionWorkspaceAdapter`) waehrend der Bearbeitung mit versioniertem `.zip`-Export/-Import (Schema `1.0`, SHA-256-Pruefsumme, 0 operative DB-Zeilen).
