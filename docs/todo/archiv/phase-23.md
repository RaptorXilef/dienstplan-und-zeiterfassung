# Phase 23: Kostenfreie Digitale Unterschrift fuer die Zeiterfassung (EES)

**Status:** `[x]` Vollstaendig umgesetzt (Phase 23A-23C)
**Fokus:** Kostenfreie, revisionssichere Einfache Elektronische Signatur (EES nach eIDAS, ohne kostenpflichtige Drittanbieter) fuer monatliche Zeiterfassungen mit konfigurierbarer Sichtbarkeit ueber alle Hierarchie-Ebenen.

---

## Checkliste

- [x] **23A - Revisionssichere Monats-Signatur (EES + SHA-256-Snapshot-Hash)**
- [x] **23B - Konfigurierbare Sichtbarkeit pro Organisation (Mitarbeiter, Leitung, Regionalleitung, Organisation)**
- [x] **23C - Signatur-Nachweis in Web-Ansicht, Monats-/Sammel-PDF & Audit-Log**

---

## Detailanforderungen

### 23A: Kostenfreie Einfache Elektronische Signatur (EES)

- Mitarbeitende koennen ihre abgeschlossene Monats-Zeiterfassung direkt in der App digital unterzeichnen (bewusste Bestaetigungs-Checkbox + optional gezeichnete Unterschrift auf einem CSP-sicheren Canvas oder Namenszug).
- **Revisionssicherheit ohne externe Kosten:**
  - Beim Unterzeichnen wird ein unveraenderlicher Snapshot der Monatswerte gebildet und mit **SHA-256-Hash**, exaktem UTC-/Europe-Berlin-Zeitstempel, Benutzer-ID und Signatur-Metadaten in der Datenbank gespeichert (Multi-Plattform-Migration MariaDB/MySQL + SQLite).
  - Wird nachtraeglich eine Zeitkorrektur fuer diesen Monat durchgefuehrt, erkennt das System die Abweichung gegen den gespeicherten Hash automatisch, markiert die Signatur transparent als _"Nach Unterschrift geaendert - erneute Pruefung erforderlich"_ und protokolliert den Vorgang im Audit-Log.

### 23B: Konfigurierbare Sichtbarkeit je Organisation

- **Immer sichtbar:** Der unterzeichnende Mitarbeitende sieht seine eigene unterschriebene Zeiterfassung jederzeit.
- **Einstellbar in der Organisation:**
  - Sichtbarkeit fuer **Organisation** (Standard: aktiv).
  - Optional aktivierbar: Sichtbarkeit fuer zustaendige **Regionalleitung**.
  - Optional aktivierbar: Sichtbarkeit fuer zustaendige **Einrichtungsleitung**.
- Strikte serverseitige Durchsetzung in Web-Ansichten, Sammel-Uebersichten und PDF-Downloads.

### 23C: Darstellung in Web & PDF

- Ruhiger Signatur-Status (offen / unterschrieben / nach Unterschrift geaendert) in der Monats- und Sammel-Zeiterfassung.
- Sauberer Signatur-Block am Ende des Zeiterfassungs-PDFs (Dompdf, reines CSS 2.1) mit Name, Signatur-Zeitstempel, optionalem Unterschriftsbild und verkuerztem Pruef-Hash (inkl. der Logos aus Phase 21).

---

## Umsetzungsprotokoll (append-only)

_(Eintraege werden nach Abschluss der Teilphasen hier angehaengt.)_ .

### Phase 23-1 (23A + 23B): EES-Monats-Signatur, SHA-256-Integritaet, GD-Canvas & Sichtbarkeitsrichtlinie

- **Migration (`migrations/Version20270102100000.php`):** Multi-Plattform-Schema fuer `timesheet_signatures` (Append-Only mit `revision`, `superseded_at`, `snapshot_hash_sha256`, `#[EncryptedField]` `snapshot_payload_encrypted`) sowie Sichtbarkeits-Flags auf `carriers` (`ees_visible_to_carrier` Default `1`, `ees_visible_to_regional_lead` Default `0`, `ees_visible_to_facility_lead` Default `0`) und `facility` (`ees_visible_to_facility_lead` Default `1` fuer eigenstaendige Einrichtungen).
- **Domain, Hashing & Verschluesselung (`Reporting`):** `TimesheetSignatureMode`, `TimesheetSignatureStatus`, `TimesheetSnapshotHasher` (deterministisches kanonisches JSON `v1` + SHA-256 + `hash_equals()`), `SignTimesheetHandler` (Strikt-Eigenrecht, Zukunftsmonats-Schutz, Append-Only-Re-Signing), `ReportingFieldEncryptionRotationParticipant` (Schluesselrotation fuer `snapshot_payload_encrypted`), sowie `TimesheetSignatureChangeNotifierInterface` / `DoctrineTimesheetSignatureChangeNotifier` (eingebunden in 8 Aenderungs-Handler aus `AbsenceRequests`, `ShiftPlanning`, `TimeTracking` und `Reporting`).
- **Canvas, Bildverarbeitung & Ablage:** `assets/reporting/signature-pad.ts` (CSP-sicher, tastaturbedienbarer `typed_name`-Fallback als Standard, optionales `drawn_canvas` mit High-DPI bis `2x`), Dark-Mode-Tokens (`--signature-pad-bg`, `--signature-pad-ink` in `assets/styles/tokens.css`), `SignatureImageProcessor` (PHP GD PNG-Re-Encoding, SVG/Polyglot-Sperre, `256 KiB`-, Dimensions- und Blank-Canvas-Pruefung), `SignatureStorageService` (`var/storage/signatures`, Zufalls-Dateinamen `sig-<hex32>.png`, durch Git/FTPS ausgeschlossen).
- **Sichtbarkeit, Routen & Audit:** `TimesheetSignatureVisibilityPolicy`, `CarrierEesSettingsController` (`GET|POST /carriers/{id}/ees-settings`), Einrichtungs-Einstellung fuer eigenstaendige Standorte unter `/facilities/{id}/settings`, `ReportingController` (`POST .../timesheet/{staffId}/{year}/{month}/sign`, `GET .../signature-image` mit `Cache-Control: no-store, private` & `nosniff`), Web-Statusanzeige in `timesheet.html.twig` und `timesheet_bulk.html.twig` sowie 5 `SecurityAuditAction`-Events (`timesheet.signed`, `timesheet.resigned_after_change`, `timesheet.modified_after_signature`, `carrier.ees_visibility_updated`, `facility.ees_visibility_updated`).
- **Tests:** `tests/Frontend/signature-pad.test.ts`, `tests/Unit/Reporting/TimesheetSnapshotHasherTest.php`, `tests/Unit/Reporting/SignatureImageProcessorTest.php`, `tests/Unit/Reporting/TimesheetSignatureVisibilityPolicyTest.php` und `tests/Functional/Reporting/TimesheetSignatureWorkflowTest.php`.
- **Offen (23C):** PDF-Signaturblock in Dompdf (CSS 2.1) fuer Monats- und Sammel-PDF.

### Phase 23-2 (23C): Signatur-Nachweis in Web, Sammelansicht, Dompdf-PDF & Audit-Log

- **Web-, Sammel- & Browser-Druck-Feinschliff:** `BuildBulkMonthlyTimesheetHandler` / `BulkMonthlyTimesheetView` ergaenzen den rollenbasiert geschuetzten EES-Summenzaehler (`.bulk-ees-summary.no-print` in `timesheet_bulk.html.twig` fuer `canViewFacilitySignatures()`); in Einzel- und Sammelansicht (`timesheet.html.twig`, `timesheet_bulk.html.twig`) sowie `@media print` (`assets/styles/print.css`) ersetzt ein sichtbarer EES-Nachweisblock die manuelle Mitarbeiter-Unterschriftszeile (`.timesheet-signatures--counter-only`), blendet interaktive Eingabefelder (`.timesheet-ees-form`, `.signature-pad-canvas-wrap`, `.signature-pad-actions`, `.signature-pad-clear`) sauber aus und erzwingt einen hellen Druck ueber alle drei Dichtestufen (`normal` / `compact` / `tight`).
- **Dompdf CSS 2.1 Signatur-Nachweisblock (`templates/reporting/pdf/_timesheet_sheet.html.twig` & `src/Reporting/Infrastructure/Pdf/pdf-document.css`):** Einheitliches CSS-2.1-Layout (`.pdf-ees-layout-table`, `.pdf-ees-box-valid`, `.pdf-ees-box-changed`) fuer Einzel- und Sammel-PDF neben der Gegenzeichnungs-Linie fuer die Leitung (kompatibel mit Phase-21A-Markenlogos und allen 3 Dichtestufen) mit Unterzeichner-Name, Lokal-/UTC-Zeitstempel, optional lokal eingebettetem PNG (`SignatureStorageService::readDataUri()` bei `isRemoteEnabled = false`), verkuerztem SHA-256-Hash (`16` Zeichen + `...` und `(v1)`), Bestaetigungstext, Revision und eindeutigem Warnzustand `"Nach Unterschrift geaendert - erneute Pruefung erforderlich"`.
- **Fail-Closed-Sichtbarkeit & Audit-Log-Aufbereitung:** `BuildEmployeeTimesheetHandler::buildSignatureSummary()` strippt Status, Hash, Metadaten und Bild-Data-URI bereits vor dem Rendering, sobald `!canViewSignature()`, sodass berechtigungslose Rollen ueberall exakt auf die klassischen manuellen Unterschriftszeilen zurueckfallen. `/admin/audit-log` (`AuditLogController`, `SecurityAuditAction::eesActionValues()`, `DoctrineSecurityAuditLogRepository`, `audit_log.html.twig`) bietet den Bereichsfilter `Elektronische Unterschriften (EES)` (`category=ees`) mit menschenlesbaren deutschen Aktionslabels und kompakt formatierten Detailzeilen.
- **Tests:** Erweiterungen in `tests/Unit/Reporting/TimesheetSignatureVisibilityPolicyTest.php` und `tests/Functional/Reporting/TimesheetSignatureWorkflowTest.php`.
