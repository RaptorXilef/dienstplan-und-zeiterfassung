# Rollenkonzept, Datenschutz & Ansichten

## 1. Rollenmodell (pro Einrichtung)

Umsetzung ueber Symfony Security + feingranulare `Voter` + getrennte Read-DTOs (niemals ungefilterte Entities an das Frontend ausgeben).

| Rolle            | Scope                 | Stammdaten & Konten                                               | Dienstplan bearbeiten                                          | Andere MA einsehen                                                                          | Einstellungen & Storage-Modus     |
| :--------------- | :-------------------- | :---------------------------------------------------------------- | :------------------------------------------------------------- | :------------------------------------------------------------------------------------------ | :-------------------------------- |
| **System-Admin** | Global                | Einrichtungen & Admins verwalten                                  | Optional / Support                                             | Nach Freigabe                                                                               | Global & pro Einrichtung          |
| **Leitung**      | Einrichtung           | Vollzugriff (inkl. Vertraege, Startwerte, Accounts)               | Vollzugriff                                                    | Vollzugriff (alle Salden, Urlaub, Krank)                                                    | Vollzugriff (inkl. DB/ZIP-Modus)  |
| **Dienstplaner** | Einrichtung / Bereich | Nur lesend (Planungsrelevantes: Sollstunden, Jugendlich, Bereich) | Vollzugriff im zugewiesenen Bereich/Einrichtung                | Planungsrelevante Daten, keine sensiblen HR-Details (konfigurierbar)                        | Keine System-/Storage-Aenderungen |
| **Mitarbeiter**  | Eigene Person         | Nur eigene Daten lesend                                           | Kein Schreibzugriff (spaeter optional Wunsch-/Urlaubsantraege) | Nur oeffentliche Einsatzzeiten & Bereich, **keine** fremden Salden/Urlaub/Krankheitsgruende | Kein Zugriff                      |

### Datenschutz-Regel fuer Read-Models (Server-Side Enforcement)

- Im Gesamt- oder Etagenplan werden fuer die Rolle `Mitarbeiter` sensible Felder bereits im Query-Handler bzw. DTO entfernt (z. B. wird `Krank`, `Kindkrank`, `Krank mit Attest` serverseitig zu neutralem Status `Abwesend` oder leer maskiert, abhaengig von der Einrichtungs-Policy).
- Ueberstunden, Resturlaub, AZV, RT und Krankheitszaehler anderer Personen verlassen fuer normale Mitarbeitende niemals den Server.

## 2. Geplante Ansichten & Druck-/Exportformate

Ein einziger Datenbestand speist alle Ansichten ueber spezialisierte Query-Slices in `src/Reporting/`:

1. **Wochen-Planungsmatrix (Hauptansicht):**
   - Alle Mitarbeitenden (oder gefiltert nach Bereich/Etage) fuer KW X (Mo-Fr).
   - Schnelle Tastatur- und Mausbedienung fuer `von/bis` (Block 1 & 2), Tagesnotiz/Abwesenheit und Korrekturen.
   - Live-Validierung (sofortige Markierung bei fehlender Zeit, Endzeit < Startzeit, Block-Ueberschneidung).
   - Farbcodierung nach konfigurierbaren Keyword-Gruppen.
   - Umschaltbarer Detailgrad (analog zu den 6 Excel-Stufen, begrenzt durch die Rolle des Nutzers).
2. **Etagen- / Bereichs-Uebersicht:**
   - Gefilterte Ansicht pro Etage, Gruppe oder Funktionsbereich (z. B. Krippe, Elementar, Hort, Kueche/Hauswirtschaft).
   - Zeigt Tagesabdeckung (wer ist wann im Haus - Basis fuer spaetere Besetzungspruefung).
3. **Einzel-Mitarbeiter-Zeitraumansicht:**
   - Individueller Dienstplan fuer einen Mitarbeiter ueber waehlbaren Zeitraum (1 Woche, 4 Wochen, Monat, Quartal).
   - Ideal fuer Aushang, Handout oder Mitarbeiter-Self-Service.
4. **Zeiterfassung (Stundennachweis pro Mitarbeiter):**
   - Tabellarische Tagesaufstellung (Datum, Block 1, Block 2, Pause, Notiz, Ist-Stunden, Korrektur, Soll/Ist-Saldo).
   - Druck- und PDF-Export mit Unterschriftszeilen (Mitarbeiter / Leitung).

5. **Dynamischer Monatsstatus (wie Excel `Zeiterfassung`):**
   - Laufender oder zukuenftiger Monat (`Heute < 1. des Folgemonats`): Titel `"Dienstplan"`, keine Unterschriftszeilen, keine Monatsend-Uebertragszeile; fuer Zukunftstage (`Datum > Heute`) werden `+/-` und laufende `Mehrzeit` ausgeblendet.
   - Abgeschlossener Monat (`Heute >= 1. des Folgemonats`): Titel `"Arbeitszeiterfassung"`, Anzeige `"Uebertrag Mehrzeit fuer Folgemonat"` (Dezimal + `HH:MM`) sowie Pruefvermerk und Unterschriftszeilen fuer Mitarbeiter/in und Vorgesetzte/n.

6. **Bemerkungs-Steuerung pro Tag:** Standardmaessig automatisch ausgeschriebenes Kuerzel aus der Dienstplan-Notiz; optional pro Tag ausblendbar (`"x"`) oder durch individuellen Bemerkungstext ueberschreibbar.

7. **Jahreszusammenfassung (Leitung):**
   - Jahresueberblick ueber alle Mitarbeitenden: Resturlaub, Rest-AZV, Rest-RT, Ueberstundensaldo sowie Zaehler (`BU`, `K`, `KK`, `KA`, `KO`).
   - Jahreswechsel-Assistent: Uebernimmt Endsalden als Startwerte fuer das Folgejahr.
