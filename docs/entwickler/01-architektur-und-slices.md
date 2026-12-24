# 01 - Architektur, Vertical Slices & Datenpersistenz

"Dienstplan & Zeiterfassung" ist als **modularer Monolith** auf Basis von **Symfony 7.4 LTS** (Zielplattform PHP `8.3.0` fuer Shared Webhosting oder VServer, lokale Entwicklung u. a. auf PHP 8.5/8.6) umgesetzt. Die Architektur kombiniert **Vertical Slice Architecture (VSA)**, das **KISS-Prinzip** und gezieltes **Domain-Driven Design (DDD)**.

---

## 1. Grundprinzipien

- **Strikte Typisierung:** Jede PHP-Datei beginnt verpflichtend mit `declare(strict_types=1);`.
- **Vertical Slice Architecture (VSA):** Fachbereiche sind unter `src/` als eigenstaendige Slices gekapselt, jeweils mit `Application/`, optional reinem `Domain/` und `Infrastructure/` (HTTP-Controller, Doctrine-Entities/Repositories, externe Adapter).
- **Gezieltes DDD statt Over-Engineering:** Reine, frameworkfreie Domain-Layer existieren genau dort, wo komplexe fachliche Regeln leben (z. B. Pausenberechnung, Salden, Besetzungsregeln, Auto-Scheduler, Stempeluhr-Zustandsautomat, Kontingentpruefung, Mail-Policy). Einfache Verwaltungs-Slices bleiben schlank.
- **Erzwungene Grenzen via Deptrac:** Alle Abhaengigkeitsregeln zwischen Slices, Domain-Layern und Frameworks sind maschinell in `deptrac.yaml` definiert und werden in CI sowie lokal per `composer deptrac` geprueft.

---

## 2. Verzeichnisstruktur & alle Slices unter `src/`

### Globale Bausteine

| Verzeichnis                        | Deptrac-Layer        | Aufgabe                                                                                                                                                                                                                                                                                                                                                                                                                                      |
| :--------------------------------- | :------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `src/SharedKernel/Domain/`         | `SharedKernelDomain` | Frameworkfreie Basis-Value-Objects (`Minutes`, `TimeOfDay`, `TimeRange`, `IsoWeek`, `AnnualCutoffDate`, `FlextimeConfig`, `WorkLocation`, `ScheduleCodeCatalog`, `Timeline\DayWorkTimelineBuilder`, `UuidValueObject`, typisierte IDs wie `FacilityId`, `StaffId`, `UserId`, `AreaId`, `CarrierId`), `ClockInterface`, `IdGeneratorInterface`, `SecurityHeadersPolicy`.                                                                      |
| `src/SharedKernel/Infrastructure/` | `SharedKernel`       | `SystemClock`, `SymfonyUuidV7Generator`, `SecurityHeadersSubscriber`, `DoctrineEncryptedFieldListener`, `EncryptedTableColumnRotator`, `AvatarImageProcessor`, Twig-Extensions (`AppShellNavigationExtension`, `NotificationBellExtension`).                                                                                                                                                                                                 |
| `src/Contracts/`                   | `Contracts`          | Einziger erlaubter Kanal fuer **Cross-Slice-Kommunikation**: unveraenderliche DTOs/Records (z. B. `WorkspaceSnapshot`, `StaffMemberRecord`, `FacilitySummary`), Enums (`Permission`, `UserRole`, `MailDriverType`, `NotificationType`) und Port-Interfaces (`PlanningWorkspaceRepositoryInterface`, `NotificationDispatcherInterface`, `SecretEncryptorInterface`, `DatabaseFieldEncryptorInterface`, `SecretRotationParticipantInterface`). |

### Fachliche Vertical Slices (Bounded Contexts)

| Slice                   | Reiner Domain-Layer?                                 | Verantwortung                                                                                                                                                                                                                                                                                                                                                                                        |
| :---------------------- | :--------------------------------------------------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `src/Identity/`         | Domain-Klassen unter `Domain/` (Teil von `Identity`) | Benutzerkonten, 6-Stufen-RBAC, Berechtigungsgruppen, Voter, Kontenlebenszyklus & Cron-Aufbewahrung, MFA (TOTP + WebAuthn-Passkeys), Kiosk-PIN-Login & Hard-Firewall, Passwort-Reset, Step-Up, `/setup`, `/deploy`, `/admin/system`, Audit-Log, 1:1-Avatar-Speicher.                                                                                                                                  |
| `src/Facility/`         | Schlank (CRUD + Regeln)                              | Traeger (`CarrierEntity`), Einrichtungen (`FacilityEntity`), Bereiche/Etagen (`FacilityAreaEntity`), dynamische Einrichtungstypen (`FacilityTypeEntity`), konfigurierbare Notiz-/Code-Vorlagen (`ScheduleCodeTemplateEntity`), Jahresabschluss-Stichtag, Karenztag-/Konten-Vererbung, Export-Passwoerter, eigene Qualifikations-/Kita-Kataloge, Keyword-Farben.                                      |
| `src/StaffManagement/`  | Nutzt `Contracts\Workspace`                          | Anlage, Bearbeitung, Sortierung, Aktivstatus und Loeschung von Mitarbeitenden inkl. Vertragsphasen, flexibler Arbeitswoche, 3-Stufen-Gleitzeitmodell, Homeoffice-Freigabe, Qualifikationen und Kita-Zusatzfunktionen.                                                                                                                                                                                |
| `src/ShiftPlanning/`    | **`ShiftPlanningDomain`**                            | Wochen-Planungsmatrix (inkl. 2-stufigem Entwurf-/Freigabe-Workflow & Jahres-Freigabe-Kalender), Pausen- und Arbeitszeit-Rechenkern (`BreakCalculator`, `DailyWorkTimeCalculator`, `WeeklyBalanceCalculator`, `AbsenceCodeCatalog`), 3+ Bloecke, Tagesereignisse, Diensttausch inkl. Zeitanpassung (`ShiftChangeProposalEntity`), "Rest automatisch ergaenzen", "Freigeben & Benachrichtigen".        |
| `src/WorkspaceStorage/` | Orchestriert Persistenz & Export                     | Einheitliche Datenbank-Persistenz (`DatabaseWorkspaceAdapter`, `DoctrineOvertimeCreditRepository`, `WorkspaceSnapshotSerializer`) sowie modularer, strikt AES-256-passwortgeschuetzter ZIP-Datenexport (`FacilityDataExporter`, `EncryptedZipArchiveBuilder`, Schema `2.0`).                                                                                                                         |
| `src/Reporting/`        | Nur lesende Projektionen & PDF                       | Heute-Dashboard, LOGA-Stil Mitarbeiter-Kalender (Jahr/Monat), Bereichs-/Etagenplan, Einzel-MA-Zeitraumplan, 10-Spalten-Monats- & Sammel-Zeiterfassung, Jahreszusammenfassung, Jahreswechsel-Assistent (`AnnualWorkspaceProjectionService`) sowie gehaerteter serverseitiger DIN-A4-PDF-Export (`DompdfDocumentRenderer`).                                                                            |
| `src/Automation/`       | **`AutomationDomain`**                               | Schichttypen, Besetzungsregeln (`CoverageIntervalSplitter`, `StaffingCoverageEvaluator`), Wochenvorlagen, Muster, Rollende Dienste, Tagesereignis-Vorlagen, Fairness-Richtlinien, Mitarbeiter-Planungsprofile und `AutoScheduleSolver` (inkl. deterministischer Alternativen & Hybrid-Gleitzeit).                                                                                                    |
| `src/TimeTracking/`     | **`TimeTrackingDomain`**                             | Optionale Live-Stempeluhr, Kiosk-Stempel-Endpunkt, 3-Ebenen-Zeitmodell (`PunchStateMachine`, `BillingTimeChoiceEvaluator`, `TrackedWorkTimeCalculator`), Nachtschichten & Mitternachts-Split (`OvernightShiftPolicy`, `MidnightIntervalSplitter`, `RestPeriodEvaluator`), Leitungs-Alarme (`ManagementAlertEvaluator`), Mehrzeit-Gutschriften, nachtraegliche Korrekturen & Vier-Augen-Bestaetigung. |
| `src/AbsenceRequests/`  | **`AbsenceRequestsDomain`**                          | 12-Monate-Jahres-Kapazitaetskalender, Abwesenheitsantraege (inkl. `BU` & antragsfaehiger eigener Codes), Ruecknahme-Antraege, sofortige Selbst-Krankmeldungen (`KA`/`KK`/`KO`) inkl. Karenztag-Limit, `"Attest verlangen"` & automatischer Urlaubs-Gutschrift (`AbsenceRangeSplitter`), Homeoffice-Freischaltung, Ferien-/Haus-Kontingente (`AbsenceQuotaEvaluator`) und Zeitkorrektur-Antraege.     |
| `src/Notifications/`    | **`NotificationsDomain`**                            | Persistenter In-App-Benachrichtigungsposteingang (`user_notifications`), ungelesene Glocke, 3-Stufen-Mail-Konfiguration (`MailConfigurationResolver`), `FictionalEmailGuard`, 6 Mail-Treiber (SMTP, SMTP OAuth2, Microsoft Graph, Brevo, Resend, Sendmail), `NotificationEmailBridge`, `MailSecretRotationParticipant`.                                                                              |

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

## 4. Einheitliche Datenbank-Persistenz & modularer AES-256-ZIP-Datenexport

Alle planungsbezogenen Use Cases in `StaffManagement`, `ShiftPlanning`, `Reporting` und `Automation` bleiben ueber das Port-Interface `PlanningWorkspaceRepositoryInterface` (`src/Contracts/Workspace/`) sauber von der Persistenz entkoppelt:

- **Einheitlicher Datenbank-Betrieb (`DatabaseWorkspaceAdapter`):** Seit Phase 14E laufen alle Einrichtungen durchgaengig im transaktionalen Datenbank-Modus (Doctrine ORM auf MariaDB/MySQL in Produktion/XAMPP bzw. SQLite fuer PHPUnit-Tests). Sensible Freitext-, Plan- und Personalspalten sind zusaetzlich ueber `#[EncryptedField]` und `DoctrineEncryptedFieldListener` selektiv mit AES-256-GCM (`v2:`) verschluesselt (siehe Kapitel 03).
- **Modularer, strikt AES-256-verschluesselter ZIP-Datenexport (`FacilityDataExporter` + `EncryptedZipArchiveBuilder`, Schema `2.0`):**
  - Erreichbar unter `/facilities/{facilityId}/export` (Recht `facility.export_data`, standardmaessig nur `SuperAdmin`, `Admin` und `Carrier`; optional delegierbar).
  - Drei Export-Modi: **Gesamtpaket Einrichtung** (`full_facility`), **Einzelner Mitarbeiter - Zeitraum von-bis** (`single_employee`, DSGVO Art. 15/20 mit zwingendem Einmal-Passwort) und **Jahreszusammenfassungen** (`annual_summaries`).
  - Jede Datei im ZIP-Archiv (inklusive `manifest.json` mit SHA-256-Pruefsummen und Bytegroessen) ist zwingend per `ZipArchive::EM_AES_256` verschluesselt (Fail-Closed ohne Passwort `>= 12` Zeichen). Authentifizierungs-Secrets verlassen niemals die Datenbank.

---

**Weiter:** [02 - Domain-Rechenkern & Datenmodell](02-domain-rechenkern-und-datenmodell.md) | [Dokumentations-Uebersicht](../README.md)
