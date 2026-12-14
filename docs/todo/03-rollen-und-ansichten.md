# Rollenkonzept, Sicherheit, Datenschutz & Ansichten

## 1. 6-stufiges Rollen- & Berechtigungsmodell (RBAC + Delegation)

Umsetzung ueber Symfony Security, granulare `Permission`-Enums, feingranulare `Voter`, Superadmin-verwaltbare `PermissionGroup`s, strikte Delegations-Obergrenzen (`DelegationCeiling`) sowie getrennte Read-DTOs (niemals ungefilterte Entities an das Frontend ausgeben).

| Stufe / Rolle                               | Rang & Scope                  | Stammdaten & Konten                                                                                                                                                                                                         | Dienstplan & Workflows                                                                                                                                              | Andere MA einsehen                                                                          | Einstellungen, Sicherheit & Storage                                                | MFA-Pflicht                         |
| :------------------------------------------ | :---------------------------- | :-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------ | :------------------------------------------------------------------------------------------ | :--------------------------------------------------------------------------------- | :---------------------------------- |
| **1. Superadmin (`ROLE_SUPER_ADMIN`)**      | `100` / Global                | Vollzugriff ueberall (inkl. Superadmins, `PermissionGroup`s, Audit-Log); unveraenderlich fuer normale Admins; Last-Superadmin-Guard                                                                                         | Vollzugriff                                                                                                                                                         | Vollzugriff                                                                                 | Global & pro Einrichtung (inkl. globale TOTP-Policy & `/admin/system` mit Step-Up) | **Pflicht** (TOTP und/oder Passkey) |
| **2. System-Admin (`ROLE_ADMIN`)**          | `80` / Global                 | Traeger, Einrichtungen & Konten bis Admin verwalten; darf Superadmins weder aendern/loeschen noch MFA zuruecksetzen                                                                                                         | Optional / Support                                                                                                                                                  | Nach Freigabe                                                                               | Global & pro Einrichtung (inkl. Schreibfreigaben fuer Traeger)                     | **Pflicht** (TOTP und/oder Passkey) |
| **3. Traeger (`ROLE_CARRIER`)**             | `60` / Eigene Einrichtungen   | Volle Einsicht in eigene Einrichtungen + Anlage von Leitung, Planer & Mitarbeitenden; Aendern/Loeschen nur bei Admin-Schreibfreigabe                                                                                        | Lesend; Schreiben (Plan, Jahreswechsel, Antraege) nur bei expliziter Admin-Freigabe                                                                                 | Vollzugriff in eigenen Einrichtungen (Hinweis bei `file_zip`-Einrichtungen)                 | Nur bei expliziter Schreibfreigabe durch Admin/Superadmin                          | Optional                            |
| **4. Einrichtungsleitung (`ROLE_LEITUNG`)** | `40` / Eigene Einrichtung     | Vollzugriff (inkl. Vertraege, Startwerte, Zusatzurlaub, Planer-/MA-Konten inkl. Delegationen)                                                                                                                               | Vollzugriff (Plan, Automatisierung, Genehmigungen, Kontingente, Krankmeldungen, Stempeluhr)                                                                         | Vollzugriff (alle Salden, Urlaub, Krank, Alarme)                                            | Vollzugriff pro Einrichtung (inkl. DB/ZIP-Modus)                                   | Optional                            |
| **5. Dienstplaner (`ROLE_PLANER`)**         | `20` / Einrichtung o. Bereich | Standardmaessig nur lesend (Planungsrelevantes: Sollstunden, Jugendlich, Qualifikation, Bereich); optional delegierbar durch Leitung+: `StaffCreate`, `StaffEdit`, `TimeTrackingEditRetroactive`. **Niemals** `StaffDelete` | Vollzugriff im zugewiesenen Bereich/Einrichtung (inkl. Tausch-/Vertretungsfreigabe)                                                                                 | Planungsrelevante Daten, keine sensiblen HR-Details                                         | Keine System-/Storage-Aenderungen                                                  | Optional                            |
| **6. Mitarbeiter (`ROLE_MITARBEITER`)**     | `10` / Eigene Person          | Nur eigene Daten lesend; Self-Service fuer Passwort, E-Mail & optionale MFA unter `/account/security`                                                                                                                       | Kein Schreibzugriff im Gesamtplan; Self-Service fuer eigene Antraege, Diensttausch, Stempeluhr (inkl. Vier-Augen-Bestaetigung) & ab 8B freigegebene Tagesereignisse | Nur oeffentliche Einsatzzeiten & Bereich, **keine** fremden Salden/Urlaub/Krankheitsgruende | Kein Zugriff                                                                       | Optional                            |

### Datenschutz- & Sicherheitsregeln (Server-Side Enforcement)

- Im Gesamt- oder Etagenplan werden fuer die Rolle `Mitarbeiter` sensible Felder bereits im Query-Handler bzw. DTO entfernt (z. B. wird `Krank`, `Kindkrank`, `Krank mit Attest`, `Karenztag`, `Fehlt unentschuldigt` serverseitig zu neutralem Status `Abwesend` maskiert, ohne genaue Krankheitsgruende oder Enddaten).
- Ueberstunden, Resturlaub, AZV, RT, Krankheitszaehler, Zusatzurlaub und Besetzungsberichte anderer Personen verlassen fuer normale Mitarbeitende niemals den Server.
- Sicherheitskritische Identitaets- und Wartungsaktionen werden im append-only Sicherheits-Audit-Log (`/admin/audit-log`, nur Superadmin) protokolliert.

## 2. Ansichten & Druck-/Exportformate

Ein einziger Datenbestand speist alle Ansichten ueber spezialisierte Query-Slices (`src/ShiftPlanning/`, `src/Reporting/`, `src/Automation/`, `src/TimeTracking/`, `src/AbsenceRequests/`):

1. **Wochen-Planungsmatrix (Hauptansicht, `/facilities/{id}/schedule/{year}/{week}`):**
   - Alle Mitarbeitenden (oder gefiltert nach Bereich/Etage) fuer KW X (Mo-Fr), sticky Mitarbeiter-Spalte.
   - Schnelle Tastatur- und Mausbedienung fuer `von/bis` (Block 1 & 2), Tagesnotiz/Abwesenheit, Ist-Korrekturen (ab 7C) und `<dialog>`-Tagesdetails.
   - Live-Validierung (sofortige Markierung bei fehlender Zeit, Endzeit < Startzeit, Block-Ueberschneidung).
   - Farbcodierung nach konfigurierbaren Keyword-Gruppen sowie visuelle, datenschutzmaskierte Abwesenheits-Badges (Krank bis Datum, genehmigter Urlaub/Mehrzeitabbau).
   - Umschaltbarer Detailgrad (6 Stufen analog Excel, begrenzt durch die Rolle des Nutzers).
   - Live-Besetzungsampel (nicht-blockierende Warnbanner), 1-Klick **"Rest automatisch ergaenzen"** sowie ab Phase 8A Live-Anzeige der noch verplanbaren bzw. ueberplanten Wochen-Restzeit.
2. **Etagen- / Bereichs-Uebersicht (`/facilities/{id}/reports/areas/{year}/{week}`):**
   - Gefilterte Ansicht pro Etage, Gruppe oder Funktionsbereich (z. B. Krippe, Elementar, Hort, Kueche/Hauswirtschaft).
   - Zeigt Tagesabdeckung (wer ist wann im Haus, fruehester Beginn, spaetestes Ende, Anzahl Kraefte; DIN A4 Querformat).
3. **Einzel-Mitarbeiter-Zeitraumansicht (`/facilities/{id}/reports/employee-schedule/{staffId}`):**
   - Individueller Dienstplan fuer einen Mitarbeiter ueber waehlbaren Zeitraum (1 Woche, 4 Wochen, Monat, Quartal oder frei).
   - Ideal fuer Aushang, Handout oder Mitarbeiter-Self-Service (DIN A4 Hochformat).
4. **Zeiterfassung (Stundennachweis pro Mitarbeiter, `/facilities/{id}/reports/timesheet/...`):**
   - Tabellarische Tagesaufstellung (`Datum`, `Block 1`, `Block 2`, `Pause`, `Wochenstunden`, `SOLL`, `IST`, `+/-`, laufende `Mehrzeit`, `Bemerkungen`, `+/- Korrektur`).
   - Druck-Layout (DIN A4 Hochformat) mit Unterschriftszeilen (Mitarbeiter / Leitung) sowie Ausweis, ob auf Basis geplanter Dienstzeiten, Ist-Korrektur oder gestempelter Ist-Zeiten gerechnet wurde.
   - **Dynamischer Monatsstatus (wie Excel `Zeiterfassung`):**
     - Laufender oder zukuenftiger Monat (`Heute < 1. des Folgemonats`): Titel `"Dienstplan"`, keine Unterschriftszeilen, keine Monatsend-Uebertragszeile; fuer Zukunftstage (`Datum > Heute`) werden `+/-` und laufende `Mehrzeit` ausgeblendet.
     - Abgeschlossener Monat (`Heute >= 1. des Folgemonats`): Titel `"Arbeitszeiterfassung"`, Anzeige `"Uebertrag Mehrzeit fuer Folgemonat"` (Dezimal + `HH:MM`) sowie Pruefvermerk und Unterschriftszeilen fuer Mitarbeiter/in und Vorgesetzte/n.
   - **Bemerkungs-Steuerung pro Tag:** Standardmaessig automatisch ausgeschriebenes Kuerzel aus der Dienstplan-Notiz; optional pro Tag ausblendbar (`"x"`) oder durch individuellen Bemerkungstext ueberschreibbar.
5. **Jahreszusammenfassung & Jahreswechsel (Leitung, `/facilities/{id}/reports/annual/{year}`):**
   - Jahresueberblick ueber alle Mitarbeitenden: Resturlaub, Rest-AZV, Rest-RT, Ueberstundensaldo sowie Zaehler (`BU`, `K`, `KK`, `KA`, `KO`; DIN A4 Querformat).
   - Jahreswechsel-Assistent: Uebernimmt Endsalden als Startwerte fuer das Folgejahr (in DB- und FileZip-Modus).
6. **Automatisierung, Diensttausch, Stempeluhr & Antraege:**
   - Automatisierungs-Hub (`/facilities/{id}/automation`) inkl. regelbasiertem Entwurfs-Auto-Scheduler.
   - Diensttausch & Vertretung (`/facilities/{id}/schedule/changes`).
   - Optionale Live-Stempeluhr (`/facilities/{id}/time-tracking`) inkl. Vier-Augen-Bestaetigung, physischer Anwesenheitsdokumentation und Leitungs-Alarmen (Phase 7C).
   - Antraege, Kontingente & Krankmeldungs-Assistent (`/facilities/{id}/requests`).
