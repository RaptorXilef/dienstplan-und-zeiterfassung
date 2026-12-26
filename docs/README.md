# Dokumentation: Dienstplan & Zeiterfassung

Willkommen in der zentralen Dokumentation von **"Dienstplan & Zeiterfassung"** - dem Web-Arbeitsbereich fuer Dienstplanung, Arbeitszeit- und Pausenberechnung, Live-Stempeluhr, Antrags- und Abwesenheitsverwaltung sowie Berichte in Kita, Hort und Schule.

Die Dokumentation ist in zwei klare Bereiche gegliedert: ein praxisnahes **Benutzerhandbuch** fuer alle 6 Rollen sowie eine technische **Entwickler-Dokumentation** fuer Architektur, Rechenkern, Sicherheit, Frontend und Betrieb.

---

## Schnellzugriff

- **[Vollstaendige URL-Uebersicht nach Rollen](url-uebersicht.md)** - Alle Routen der Anwendung (oeffentlich, Admin/Superadmin, Einrichtungsebene und Mitarbeiter Self-Service), abgeglichen mit dem Symfony-Router.
- **[Rollen, Berechtigungsgruppen & Delegationen](rollen-und-berechtigungsgruppen.md)** - Kurzueberblick ueber das 6-stufige Rollenmodell und fiktive Traeger-Login-Adressen.
- **[Installation, Datenbank-Setup & Erster Superadmin](setup-und-installation.md)** - Einrichtung mit CLI (XAMPP/SSH) und ohne CLI (`/setup`, `/deploy`, `/admin/system`).
- **[Go-Live-, Sicherheits- & Backup-Checkliste](go-live.md)** - Produktiver Betrieb auf Shared Webhosting oder VServer, `.env.prod.local`, GitHub Actions Release und Notfall-Wiederherstellung.

---

## 1. Benutzerhandbuch (alle 6 Rollen)

Praxisnahe Schritt-fuer-Schritt-Anleitungen fuer Superadmin, System-Admin, Traeger, Einrichtungsleitung, Dienstplaner und Mitarbeitende:

| Kapitel | Titel                                                                                                                               | Zielgruppe                                       |
| :------ | :---------------------------------------------------------------------------------------------------------------------------------- | :----------------------------------------------- |
| 01      | [Erste Schritte, Login, Konto & Sicherheit](benutzerhandbuch/01-erste-schritte-und-login.md)                                        | Alle 6 Rollen                                    |
| 02      | [Administration: Traeger, Einrichtungen, Konten, E-Mail & Systemwartung](benutzerhandbuch/02-admin-traeger-und-einrichtungen.md)    | Superadmin, System-Admin, Traeger                |
| 03      | [Stammdaten, Bereiche, Qualifikationen & Arbeitszeitmodelle](benutzerhandbuch/03-stammdaten-und-arbeitszeitmodelle.md)              | Einrichtungsleitung, Dienstplaner, Traeger       |
| 04      | [Dienstplanung, Tagesereignisse, Vorlagen & Auto-Scheduler](benutzerhandbuch/04-dienstplanung-und-automatisierung.md)               | Einrichtungsleitung, Dienstplaner, Mitarbeitende |
| 05      | [Live-Stempeluhr, Einrichtungs-Kiosk, Antraege & Krankmeldungen](benutzerhandbuch/05-stempeluhr-kiosk-und-antraege.md)              | Alle Rollen auf Einrichtungsebene                |
| 06      | [Berichte, Zeiterfassung, Druckansicht, Jahreswechsel & ZIP-Modus](benutzerhandbuch/06-berichte-zeiterfassung-und-jahreswechsel.md) | Einrichtungsleitung, Dienstplaner, Mitarbeitende |
| 07      | [Rollen, 3-Wege-Dienstplaner-Modell & Kontenlebenszyklus](benutzerhandbuch/07-rollen-dienstplaner-und-kontenlebenszyklus.md)        | Superadmin, System-Admin, Traeger, Leitung       |

---

## 2. Entwickler-Dokumentation

Technische Referenz fuer Entwicklung, Wartung, Architekturregeln, Sicherheit und Deployment:

| Kapitel | Titel                                                                                                                  | Schwerpunkte                                                                                              |
| :------ | :--------------------------------------------------------------------------------------------------------------------- | :-------------------------------------------------------------------------------------------------------- |
| 01      | [Architektur, Vertical Slices & Dual-Storage](entwickler/01-architektur-und-slices.md)                                 | VSA, DDD, alle Slices unter `src/`, `src/Contracts/`, `deptrac.yaml`, DB- vs. ZIP-Modus                   |
| 02      | [Domain-Rechenkern & Datenmodell](entwickler/02-domain-rechenkern-und-datenmodell.md)                                  | Pausen-Engine, Salden, `AbsenceCodeCatalog`, `AutoScheduleSolver`, 3-Ebenen-Zeitmodell, Doctrine-Tabellen |
| 03      | [Sicherheit, Authentifizierung & Verschluesselung](entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md) | RBAC, Voter, `DelegationCeiling`, MFA/Passkeys, Kiosk-Isolation, CSP, AES-256-GCM, Audit-Log              |
| 04      | [Frontend, Styling & CSP](entwickler/04-frontend-styling-und-csp.md)                                                   | Vite 8, striktes TypeScript, `@layer`-CSS, Print-CSS, `<dialog>`, CSSOM ohne Inline-Styles                |
| 05      | [Entwicklung, Tests, Migrationen & Deployment](entwickler/05-entwicklung-tests-migrationen-und-deployment.md)          | Lokales Setup, Composer-/NPM-Skripte, PHPUnit-Architektur, Multi-Plattform-Migrationen, CI & FTPS-Release |
| 06      | [Qualitaetspruefungen & Check-Skripte](entwickler/06-qualitaetspruefungen-und-check-skripte.md)                        | Vergleich & Flag-Referenz fuer `check-fast`, `check-all` (19 Schritte) und `check-release` (8 Stufen)     |

---

## 3. Projektarchiv & Roadmap (`docs/todo/`)

Der Ordner `docs/todo/` enthaelt die urspruenglichen Fachkonzepte, Architektur-Entscheidungen und die archivierte Meilenstein-Roadmap des Projekts (`00-projekt-ueberblick.md` bis `08-benachrichtigungen-und-mailversand.md`). Diese Dokumente dienen als historische Referenz und werden unveraendert aufbewahrt.
