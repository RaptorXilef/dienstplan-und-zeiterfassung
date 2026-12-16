# 01 - Architektur, Vertical Slices & Dual-Storage

"Dienstplan & Zeiterfassung" ist als **modularer Monolith** auf Basis von **Symfony 7.4 LTS** (Zielplattform PHP `8.3.0` fuer IONOS Shared Hosting, lokale Entwicklung u. a. auf PHP 8.6) umgesetzt. Die Architektur kombiniert **Vertical Slice Architecture (VSA)**, das **KISS-Prinzip** und gezieltes **Domain-Driven Design (DDD)**.

---

## 1. Grundprinzipien

- **Strikte Typisierung:** Jede PHP-Datei beginnt verpflichtend mit `declare(strict_types=1);`.
- **Vertical Slice Architecture (VSA):** Fachbereiche sind unter `src/` als eigenstaendige Slices gekapselt, jeweils mit `Application/`, optional reinem `Domain/` und `Infrastructure/` (HTTP-Controller, Doctrine-Entities/Repositories, externe Adapter).
- **Gezieltes DDD statt Over-Engineering:** Reine, frameworkfreie Domain-Layer existieren genau dort, wo komplexe fachliche Regeln leben (z. B. Pausenberechnung, Salden, Besetzungsregeln, Auto-Scheduler, Stempeluhr-Zustandsautomat, Kontingentpruefung, Mail-Policy). Einfache Verwaltungs-Slices bleiben schlank.
- **Erzwungene Grenzen via Deptrac:** Alle Abhaengigkeitsregeln zwischen Slices, Domain-Layern und Frameworks sind maschinell in `deptrac.yaml` definiert und werden in CI sowie lokal per `composer deptrac` geprueft.

---

## 2. Verzeichnisstruktur & alle Slices unter `src/`

### Globale Bausteine

| Verzeichnis                        | Deptrac-Layer        | Aufgabe                                                                                                                                                                                                                                                                                                                                                                                                   |
| :--------------------------------- | :------------------- | :-------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `src/SharedKernel/Domain/`         | `SharedKernelDomain` | Frameworkfreie Basis-Value-Objects (`Minutes`, `TimeOfDay`, `TimeRange`, `IsoWeek`, `UuidValueObject`, typisierte IDs wie `FacilityId`, `StaffId`, `UserId`, `AreaId`, `CarrierId`), `ClockInterface`, `IdGeneratorInterface`, `SecurityHeadersPolicy`.                                                                                                                                                   |
| `src/SharedKernel/Infrastructure/` | `SharedKernel`       | `SystemClock`, `SymfonyUuidV7Generator`, `SecurityHeadersSubscriber`, Twig-Extensions (`FacilitySubnavExtension`, `NotificationBellExtension`).                                                                                                                                                                                                                                                           |
| `src/Contracts/`                   | `Contracts`          | Einziger erlaubter Kanal fuer **Cross-Slice-Kommunikation**: unveraenderliche DTOs/Records (z. B. `WorkspaceSnapshot`, `StaffMemberRecord`, `FacilitySummary`), Enums (`Permission`, `UserRole`, `MailDriverType`, `NotificationType`) und Port-Interfaces (`PlanningWorkspaceRepositoryInterface`, `NotificationDispatcherInterface`, `SecretEncryptorInterface`, `SecretRotationParticipantInterface`). |

### Fachliche Vertical Slices (Bounded Contexts)

| Slice                   | Reiner Domain-Layer?                                 | Verantwortung                                                                                                                                                                                                                                                                                                                                   |
| :---------------------- | :--------------------------------------------------- | :---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `src/Identity/`         | Domain-Klassen unter `Domain/` (Teil von `Identity`) | Benutzerkonten, 6-Stufen-RBAC, Berechtigungsgruppen, Voter, MFA (TOTP + WebAuthn-Passkeys), Kiosk-PIN-Login & Isolation, Passwort-Reset, Step-Up, `/setup`, `/deploy`, `/admin/system`, Audit-Log, 1:1-Avatar-Speicher.                                                                                                                         |
| `src/Facility/`         | Schlank (CRUD + Regeln)                              | Traeger (`CarrierEntity`), Einrichtungen (`FacilityEntity`), Bereiche/Etagen (`FacilityAreaEntity`), dynamische Einrichtungstypen (`FacilityTypeEntity`), eigene Qualifikations-/Kita-Kataloge, Keyword-Farben, Speichermodus-Wechsel.                                                                                                          |
| `src/StaffManagement/`  | Nutzt `Contracts\Workspace`                          | Anlage, Bearbeitung, Sortierung, Aktivstatus und Loeschung von Mitarbeitenden inkl. Vertragsphasen, flexibler Arbeitswoche, Qualifikationen und Kita-Zusatzfunktionen.                                                                                                                                                                          |
| `src/ShiftPlanning/`    | **`ShiftPlanningDomain`**                            | Wochen-Planungsmatrix, Pausen- und Arbeitszeit-Rechenkern (`BreakCalculator`, `DailyWorkTimeCalculator`, `WeeklyBalanceCalculator`, `AbsenceCodeCatalog`), 3+ Bloecke, Tagesereignisse (inkl. Selbst-Eintragung), Diensttausch & Zeitanpassungs-Workflow (`ShiftChangeProposalEntity`), "Rest automatisch ergaenzen", "Fertigstellen & Senden". |
| `src/WorkspaceStorage/` | Orchestriert Persistenz                              | Dual-Storage-Kern: `DelegatingWorkspaceRepository`, `DatabaseWorkspaceAdapter`, `FileSessionWorkspaceAdapter`, `ZipWorkspaceArchiveCodec` (Schema `1.0`), Moduswechsel DB <-> ZIP, Workspace-Controller.                                                                                                                                        |
| `src/Reporting/`        | Nur lesende Projektionen                             | Heute-Dashboard, Bereichs-/Etagenplan, Einzel-MA-Zeitraumplan, monatliche Zeiterfassung (inkl. MA-/Leitungs-Bemerkungen), Jahreszusammenfassung und Jahreswechsel-Assistent (`AnnualWorkspaceProjectionService`).                                                                                                                               |
| `src/Automation/`       | **`AutomationDomain`**                               | Schichttypen, Besetzungsregeln (`CoverageIntervalSplitter`, `StaffingCoverageEvaluator`), Wochenvorlagen, Muster, Rollende Dienste, Tagesereignis-Vorlagen, Fairness-Richtlinien, Mitarbeiter-Planungsprofile und `AutoScheduleSolver`.                                                                                                         |
| `src/TimeTracking/`     | **`TimeTrackingDomain`**                             | Optionale Live-Stempeluhr, Kiosk-Stempel-Endpunkt, 3-Ebenen-Zeitmodell (`PunchStateMachine`, `BillingTimeChoiceEvaluator`, `TrackedWorkTimeCalculator`), Leitungs-Alarme (`ManagementAlertEvaluator`), nachtraegliche Korrekturen, Vier-Augen-Bestaetigung und Revisionshistorie.                                                               |
| `src/AbsenceRequests/`  | **`AbsenceRequestsDomain`**                          | Abwesenheitsantraege, Ferien-/Haus-Kontingente (`AbsenceQuotaEvaluator`), datenschutzkonformer Kapazitaetskalender, Krankmeldungs-Assistent (`WorkdayRangeExpander`, `AbsenceScheduleApplier`) und Zeitkorrektur-Antraege.                                                                                                                      |
| `src/Notifications/`    | **`NotificationsDomain`**                            | In-App-Benachrichtigungsposteingang (`user_notifications`), ungelesene Glocke, 3-Stufen-Mail-Konfiguration (`MailConfigurationResolver`), `FictionalEmailGuard`, 6 Mail-Treiber (SMTP, SMTP OAuth2, Microsoft Graph, Brevo, Resend, Sendmail), `NotificationEmailBridge`, `MailSecretRotationParticipant`.                                      |

---

## 3. Deptrac-Architekturregeln (`deptrac.yaml`)

Die Datei `deptrac.yaml` trennt externe Abhaengigkeiten bewusst in `FrameworkAndOrm` (`Symfony\*`, `Doctrine\*`) und `Vendor` (uebrige Bibliotheken). Daraus ergeben sich vier harte Garantien:

1. **6 strikt frameworkfreie Domain-Layer:**
   - `SharedKernelDomain` darf ausschliesslich von `Vendor` (Standard-PHP) abhaengen.
   - `ShiftPlanningDomain` und `NotificationsDomain` duerfen nur von `SharedKernelDomain`, `Contracts` und `Vendor` abhaengen.
   - `AutomationDomain`, `TimeTrackingDomain` und `AbsenceRequestsDomain` duerfen zusaetzlich den zentralen Zeit-Rechenkern (`ShiftPlanningDomain`) nutzen - niemals aber `Symfony\*` oder `Doctrine\*`.
2. **Kein direkter Slice-zu-Slice-Import:** Kein Vertical Slice darf Klassen aus dem `Application/`- oder `Infrastructure/`-Ordner eines anderen Slices importieren.
3. **Vertragsschicht (`Contracts`):** Jeder fachliche Austausch zwischen Slices (z. B. `ShiftPlanning` loest Benachrichtigungen in `Notifications` aus oder `Reporting` liest Stempelzeiten aus `TimeTracking`) erfolgt ausschliesslich ueber Interfaces und DTOs in `src/Contracts/`.
4. **Schnittstelle zu Doctrine/Symfony bleibt in der Infrastruktur:** Entities, Repositories, Controller, EventSubscriber und Security-Voter liegen sauber unter `Infrastructure/`.

---

## 4. Dual-Storage-Architektur (`database` vs. `file_zip`)

Ein zentrales Architekturmerkmal ist die strikte Entkopplung von Planungslogik und Persistenz ueber `PlanningWorkspaceRepositoryInterface`:

```text
Application Handler (StaffManagement / ShiftPlanning / Automation / Reporting)
        |
        v
PlanningWorkspaceRepositoryInterface  (src/Contracts/Workspace/)
        |
        v
DelegatingWorkspaceRepository         (prueft FacilityStorageMode der Einrichtung)
   |                               |
   | FacilityStorageMode::Database | FacilityStorageMode::FileZip
   v                               v
DatabaseWorkspaceAdapter        FileSessionWorkspaceAdapter
(Doctrine ORM: staff_members,   (Symfony Session + ZipWorkspaceArchiveCodec)
 week_schedules, ...)
```

### Aufbau des versionierten `.zip`-Formats (Schema `1.0`)

`ZipWorkspaceArchiveCodec` kapselt Export und Import mit strengen Sicherheitspruefungen:

- **Archiv-Inhalt:** Genau zwei Dateien im Root des ZIP-Archivs:
  - `manifest.json`: `schema_version` (`1.0`), `app_version`, `facility_id`, `planning_year`, `exported_at` (UTC ISO-8601) und `checksum_sha256` ueber den exakten Inhalt von `workspace.json`.
  - `workspace.json`: Vollstaendig serialisierter `WorkspaceSnapshot` ueber `WorkspaceSnapshotSerializer` und `StaffExtendedProfileCodec` (Bereiche, Mitarbeitende inkl. Vertragsphasen/Qualifikationen/ruhenden Phasen, alle Wochenplaene inkl. 3+ Bloecke & Tagesereignisse, komplette Automatisierungs-Konfiguration).
- **Sicherheitsgrenzen beim Import (`decode`):**
  - Maximale gepackte Archivgroesse: **5 MB** (`MAX_ARCHIVE_BYTES`).
  - Maximale entpackte Groesse je Eintrag: **10 MB** (`MAX_UNCOMPRESSED_BYTES`, Schutz gegen Zip-Bombs).
  - Strikte Pruefung der erlaubten Dateinamen (Schutz gegen Path-Traversal und fremde Eintraege).
  - Verifizierung der `schema_version`, der `checksum_sha256` sowie optional der `facility_id` (mit explizitem `rebindFacilityId` fuer kontrollierten Moduswechsel).
- **DB-exklusive Funktionen:** Slices mit Echtzeit-Mehrbenutzer-Workflows (`TimeTracking`, `AbsenceRequests`, `ShiftChangeProposal`, `Notifications`, Kiosk) verlangen explizit `FacilityStorageMode::Database` und pruefen dies zentral in ihren Access-Policies.

---

**Weiter:** [02 - Domain-Rechenkern & Datenmodell](02-domain-rechenkern-und-datenmodell.md) | [Dokumentations-Uebersicht](../README.md)
