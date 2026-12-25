# Phase 21: Organisations- & Einrichtungs-Logos sowie Funktionsuebersicht (Web, Druck & PDF)

**Status:** `[ ]` Geplant (nach Phase 20)
**Fokus:** Individuelles Branding durch hochladbare Logos mit Transparenz (Organisation + optional Einrichtung) in Web, Druck und PDFs sowie eine filterbare Funktionsuebersicht auf Einrichtungs-, Regional- und Organisationsebene inkl. optionalem Profilbild, Druck und PDF-Export.

---

## Checkliste

- [x] **21A - Organisations- & Einrichtungs-Logo (sicherer Upload mit Transparenz, Web, Druck & PDF)**
- [x] **21B - Neue Seite "Funktionsuebersicht" (Einrichtung, Region, Organisation) inkl. Filter, Profilbild-Schalter, Druck & PDF**
- [x] **21C - Admin-Benachrichtigungs-Ruhe & Internes Support-/Bug-Ticketsystem**

---

## Detailanforderungen

### 21A: Organisations- & Einrichtungs-Logo (inkl. Transparenz)

- **Upload & Sicherheit:**
  - Je Organisation kann ein Organisations-Logo hinterlegt werden; zusaetzlich kann optional je Einrichtung ein eigenes Einrichtungs-Logo hinterlegt werden.
  - Unterstuetzte Formate: PNG und WebP (mit vollstaendigem Erhalt von Alpha-Transparenz), streng validierte Dateigroesse und Maximalabmessungen, serverseitiges Re-Encoding via GD (Abwehr von Polyglot-/Schadcode-Dateien, kein unsicheres Roh-SVG).
  - Sichere, authentifizierte Auslieferung mit `Cache-Control`- und `X-Content-Type-Options: nosniff`-Headern sowie sauberer Loeschfunktion.
- **Einbindung in Web, Druck & PDFs:**
  - Ruhige, nicht aufdringliche Anzeige in der Oberflaeche (z. B. Kopf-/Kontextbereich) mit Dark-Mode-kompatiblem Kontrast.
  - Automatischer Abdruck auf **Wochenplan-Druck**, **Wochenplan-PDF (Normal & Schlicht / Aushang)**, **Monats- und Sammel-Zeiterfassung (PDF & Druck)** sowie der neuen **Funktionsuebersicht (Druck & PDF)** (reines CSS 2.1 in `pdf-document.css` fuer Dompdf).
  - Klare Kombinationslogik: Sind Organisations- und Einrichtungs-Logo vorhanden, werden beide harmonisch positioniert (z. B. links/rechts im Dokumentkopf); ist nur eines vorhanden, erscheint dieses sauber allein.

### 21B: Neue Seite "Funktionsuebersicht" (3 Ebenen, Druck & PDF)

- **Ebenen & striktes RBAC:**
  - **Einrichtungs-Ebene:** Fuer Einrichtungsleitung, Dienstplaner (mit Einsichtrecht), Regionalleitung, Organisation, Admin/SuperAdmin - zeigt aktive Mitarbeitende der Einrichtung.
  - **Regional-Ebene:** Fuer Regionalleitung, Organisation, Admin/SuperAdmin - zeigt uebersichtlich alle zugewiesenen Einrichtungen der Region (inkl. Einrichtungsname je Person).
  - **Organisations-Ebene:** Fuer Organisation, Admin/SuperAdmin - zeigt organisationsuebergreifend alle Einrichtungen (inkl. Filter nach Region/Einrichtung).
  - Einbindung in die 2-stufige Sidebar-Navigation (strict zero-visibility fuer unberechtigte Rollen).
- **Filter & Aufbau:**
  - Frei waehlbare Mehrfachauswahl (Checkboxen / "Alle" / "Keine"), welche Funktionen angezeigt werden sollen (sowohl Standard- als auch einrichtungsspezifische Zusatzfunktionen wie Sicherheitsbeauftragter, Brandschutzbeauftragter, Ersthelfer, Homeoffice usw.).
  - Klare visuelle Gliederung: **Jede ausgewaehlte Funktion als eigene Ueberschrift**, darunter alle aktiven Mitarbeitenden mit **vollem Namen** (und auf Regional-/Organisationsebene zusaetzlich Einrichtungsname sowie optionalem Guetigkeits-/Ablaufdatum falls gepflegt).
  - **Optionaler Schalter "Profilbild anzeigen":** Blendet das gespeicherte Mitarbeiter-Profilbild (oder Initialen-Avatar) wahlweise ein oder aus (gilt konsistent fuer Web, Druck und PDF).
- **Drucken & PDF-Export:**
  - Direkter **Drucken**-Button (`@media print`, garantiert im hellen Druckstil ohne Sidebar/Filter-Chrome).
  - Direkter **"Als PDF speichern"**-Button (Dompdf, reines CSS 2.1, uebernimmt aktive Funktionsauswahl, Profilbild-Option sowie Organisations-/Einrichtungs-Logo).

### 21C: Admin-Benachrichtigungs-Ruhe & Internes Support-/Bug-Ticketsystem

- **Admin-/SuperAdmin-Benachrichtigungs-Ruhe (Standard AUS):**
  - `ROLE_ADMIN` und `ROLE_SUPER_ADMIN` erhalten im Standard **keine** regulaeren operativen Einrichtungs-Benachrichtigungen mehr (z. B. Urlaubs-/Abwesenheitsantraege, Schichttausch, Zeitkorrekturen).
  - Unter `/account/security` (Tab _Benachrichtigungen_) erhalten Admin/SuperAdmin einen expliziten Opt-In-Schalter (**Standard: AUS**): _"Operative Einrichtungs-Benachrichtigungen auch als Admin erhalten (Test-/Kontrollmodus)"_.
  - Kritische System-/Notfallmeldungen (z. B. `LeadApprovalEmergencyFallback` bei 0 aktiven Freigebern) sowie neue Support-/Bug-Meldungen erreichen Admins/SuperAdmins davon unabhaengig zuverlaessig.
- **Support- & Bug-Meldeseite fuer alle eingeloggten Rollen (`/support`):**
  - Erreichbar fuer alle angemeldeten Benutzer (`Mitarbeiter` bis `SuperAdmin`) ueber die Navigation; am **Kiosk (`/kiosk/*`)** bleibt der Zugriff aufgrund der Kiosk-Hard-Firewall strikt gesperrt.
  - Meldeformular: Kategorie (_Fehler / Bug_, _Problem bei der Bedienung_, _Verbesserungsvorschlag_), **4-Stufen-Dringlichkeit** (_Hat Zeit_, _Normal_ [Standard], _Zeitnah loesen_, _Kritisch (Sofort loesen)_), Betreff, Beschreibung sowie automatisch erfasster, datensparsamer Kontext (Rolle, aktuelle Organisation/Einrichtung, optional betroffene Seite - niemals Passwoerter, Tokens oder Gesundheitsdaten).
  - Eigene Uebersicht fuer Meldende mit aktuellem Status und eventueller Admin-Rueckmeldung.
- **Zentrales Admin-Ticketsystem (`/admin/support` - Single Source of Truth):**
  - Nur fuer `ROLE_ADMIN` und `ROLE_SUPER_ADMIN` zugaenglich; eine Meldung existiert genau einmal zentral fuer alle Admins:
    - **Status `Offen` / `In Arbeit` / `Erledigt`:** Setzt ein Admin ein Ticket auf `In Arbeit`, sehen alle anderen Admins sofort **`In Arbeit - [Name]`**. Setzt ein Admin es auf `Erledigt`, ist es sofort fuer **alle** Admins/SuperAdmins erledigt (inkl. Bereinigung offener Admin-Glocken-Hinweise).
    - **Direkte Zuweisung:** Tickets koennen einem konkreten Admin/SuperAdmin zugewiesen werden (mit optionaler In-App-/E-Mail-Info an den Zugewiesenen).
    - **Prioritaets-Bereich unter Benachrichtigungen:** Auf der Benachrichtigungsseite erscheint fuer Admins/SuperAdmins ganz oben ein eigener Abschnitt **"Mir zugeordnete Support-Meldungen"** (sortiert nach Dringlichkeit) fuer bevorzugte Abarbeitung.
    - **Mehrfach-Schlagworte (Tags):** Admins koennen mehrere Schlagworte aus vorhandenen Tags zuordnen und direkt neue Schlagworte anlegen (z. B. `Wochenplan`, `Stempeluhr`, `Dark Mode`, `Mail`, `Berechtigung`), sowie Dringlichkeit bei Bedarf korrigieren.
    - **Notizen & Filter:** Klare Trennung zwischen interner Admin-Notiz (nur fuer Admins) und Rueckmeldung an den Melder; Filter nach Status, Dringlichkeit, Zuweisung, Schlagwort(en) und Suchbegriff.
  - **Benachrichtigung & DSGVO:** Neue Tickets loesen fuer Admins/SuperAdmins eine In-App-Benachrichtigung sowie optional eine E-Mail ueber `mail_outbox` (System-Mail, sofern im eigenen `/account/security` aktiviert) aus. Bei DSGVO-Anonymisierung/Loeschung eines Melder-Kontos bleibt das Ticket zur Fehlerhistorie erhalten, der Personenbezug wird jedoch sauber anonymisiert.

---

## Umsetzungsprotokoll (append-only)

_(Eintraege werden nach Abschluss der Teilphasen hier angehaengt.)_ .

### Phase 21-1 (21A) - Organisations- & Einrichtungs-Logos mit Transparenz (Web, Druck & PDF)

- **Datenbank & Entities (`migrations/Version20261230100000.php`):** Multi-Plattform-Migration (MariaDB/MySQL & SQLite, idempotent inkl. `down()`) ergaenzt `carriers` (`logo_filename`, `logo_updated_at`, `logo_placement_order` mit Default `'carrier_left'`) und `facility` (`logo_filename`, `logo_updated_at`). Neue Contracts in `src/Contracts/Facility/`: `BrandLogoContext`, `BrandLogoPlacementOrder` (`carrier_left` | `facility_left`) und `BrandLogoProviderInterface` (verdrahtet auf `DoctrineBrandLogoProvider`).
- **Sicherheit & Bildpipeline (`BrandLogoImageProcessor`, `BrandLogoStorageService`, `BrandLogoController`):** Akzeptiert ausschliesslich echtes PNG und statisches WebP (`<= 2 MB`, `32x32` bis `2048x2048 px`; Magic Bytes + `finfo` + `getimagesizefromstring()`), weist SVG, PHP/HTML/Skripte, JPEG, GIF, BMP, AVIF, ICO, Polyglots und animiertes WebP ab und kodiert via PHP GD proportional (`<= 600x240 px`, ohne Hochskalieren) verlustfrei als Alpha-PNG unter `var/storage/logos` neu. Authentifizierte Auslieferung (`GET /carriers/{id}/logo`, `GET /facilities/{id}/logo`) mit `Content-Type: image/png`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, max-age=3600`, Cross-Tenant-`403`-Isolation, CSRF-geschuetztem Upload/Delete/Placement, Kiosk-Hard-Firewall (`app_kiosk_` liefert leer) und 5 Audit-Aktionen (`carrier.logo_updated`, `carrier.logo_deleted`, `carrier.logo_placement_updated`, `facility.logo_updated`, `facility.logo_deleted`).
- **Web, Dark Mode, Druck & PDF (`BrandLogoExtension`, `_brand_logo_slot.html.twig`, `_pdf_brand_header.html.twig`):** Neue Verwaltungsseite `/carriers/{id}/branding` (Sidebar `Logo & Branding`) und Sub-Tab `Logo` (`#tab-logo`) unter `/facilities/{id}/settings`. Dark-Mode-Kontrast-Tokens `--logo-plate-bg` / `--logo-plate-border` in `assets/styles/tokens.css` (Light transparent, Dark `#f1f5f9` / `#cbd5e1` nur `@media screen`, heller `@media print`-Reset). Reines CSS 2.1 Dual-/Single-Logo-Tabellenlayout in `src/Reporting/Infrastructure/Pdf/pdf-document.css` (inkl. Dichtestufen-Skalierung) fuer alle 6 Reporting-PDFs (`weekly_schedule_normal`, `weekly_schedule_simple`, `_timesheet_sheet` Einzel & Sammel, `annual_summary`, `area_schedule`, `employee_schedule`) sowie Web-/Print-Anzeige in Topbar (`>= 1024px`), Wochenplan-Druck (`Normal` & `Schlicht / Aushang`) und Monats-/Sammel-Zeiterfassung.
- **Tests:** `tests/Unit/Facility/BrandLogoImageProcessorTest.php`, `tests/Unit/Facility/BrandLogoContextTest.php`, `tests/Functional/Facility/BrandLogoWorkflowTest.php` sowie Anpassungen in `AdminAndManagementSettingsUxTest` und `AppShellNavigationBuilderTest`.
- **Doku-Sync (Teil 3):** Benutzerhandbuecher `02`, `04`, `06`, Entwicklerdoku `03`, `04` sowie `docs/url-uebersicht.md` synchronisiert.

### Phase 21-2 (21B + 21A Logo-Positionierungs-Fix)

- **21A Single-Logo-Slot-Fix (`BrandLogoContext`, `_brand_logo_slot.html.twig`, `_pdf_brand_header.html.twig`):** `orderedWebLogos()` und `orderedPdfLogos()` liefern nun nullable `left`/`right`-Slots, sodass die zentrale Traeger-Anordnung (`carrier_left` / `facility_left`) auch bei nur **einem** hinterlegten Logo strikt eingehalten wird (z. B. `carrier_left` + nur Einrichtungs-Logo -> rechts). Web-/Print-Alignment (`.app-topbar-logos--single-left`/`--single-right`, `.brand-logo-bar--single-left`/`--single-right`, `width: 100%` auf `.brand-logo-bar`, Basis-`.app-topbar-logos` auf Komponentenebene in `shell.css`) sowie CSS-2.1-PDF-Header (`pdf-header-table-single-left` / `pdf-header-table-single-right`, `.pdf-header-title-cell-left`) angepasst.
- **21B Funktionsuebersicht auf 3 Ebenen (`FunctionOverviewController`, `BuildFunctionOverviewHandler`, `ReportingAccessPolicy`):** 6 neue GET-Routen (Web & DIN-A4-Hochformat-PDF) fuer Einrichtung (`/facilities/{facilityId}/functions`), Region (`/region/functions`, strikt aktive `ROLE_REGIONAL_LEAD` mit `carrierId` & `staff.view_planning_data`) und Organisation (`/carriers/{carrierId}/functions`, `ROLE_CARRIER` eigener Traeger / `ROLE_ADMIN` / `ROLE_SUPER_ADMIN`). `ROLE_MITARBEITER` hat strikte Null-Sichtbarkeit (`0 HTML`, `403` auf allen 6 Routen); bereichseingeschraenkte `ROLE_PLANER` sehen nur Personen ihrer Bereiche (inkl. Hinweis/PDF-Badge).
- **Filter, Profilbilder, Druck & PDF:** Mehrfachauswahl fuer Funktionen (`functions[]` inkl. Standard-, Custom-Rollen, `sys_homeoffice`, `sys_key_holder`, `Alle`/`Keine` via `assets/reporting/functions-filter.ts`), optionaler Einrichtungsfilter (`facilities[]` / `facility`), `filter_submitted=1` fuer leere Auswahl, sowie optionaler Schalter `show_photos=1` (`StaffAvatarLookupInterface` / `DoctrineStaffAvatarLookup`, GD-Skalierung max. `96px` als transparente PNG-Data-URIs fuer Dompdf, sonst Initialen-Avatar). Neues Template `templates/reporting/functions.html.twig` (Web & `@media print` Hochformat) und reines CSS-2.1-PDF-Template `templates/reporting/pdf/function_overview.html.twig` (`.pdf-function-*` / `.col-fn-*` in `pdf-document.css`). `AccountAvatarController` um Regionalleitungs-Scope-Pruefung erweitert; Navigation in `AppShellNavigationBuilder`, `templates/reporting/index.html.twig` und `templates/facility/carriers.html.twig` eingebunden.
- **Tests:** `tests/Unit/Reporting/FunctionOverviewTest.php`, `tests/Functional/Reporting/FunctionOverviewWorkflowTest.php`, `tests/Frontend/functions-filter.test.ts` sowie Erweiterungen in `BrandLogoContextTest`, `BrandLogoWorkflowTest`, `AppShellNavigationBuilderTest` und `FacilitySubnavConsistencyTest`.
- **Doku-Sync (Teil 3):** Benutzerhandbuecher `02`, `03`, `06`, `07`, Entwicklerdoku `04`, `docs/url-uebersicht.md` sowie `docs/todo/archiv/phase-21.md` aktualisiert.

### Phase 21-3 (21C + Biome Strict Gate) - Admin-Benachrichtigungs-Ruhe, Support-Ticketsystem & 0-Warnungen-Biome-Gate

- **Datenbank & Entities (`migrations/Version20261231100000.php`):** Multi-Plattform-Migration (MariaDB/MySQL & SQLite, idempotent inkl. `down()`) ergaenzt `app_user.receive_admin_facility_notifications` (Default `0`), `user_notifications.reference_type` / `reference_id` inkl. Index `idx_user_notifications_ref (reference_type, reference_id, is_read)` sowie die 3 neuen Tabellen `support_tickets`, `support_tags` und `support_ticket_tags`. Neuer Vertical Slice `src/Support/` (Deptrac-Layers `SupportDomain` & `Support` in `deptrac.yaml`) sowie Contracts in `src/Contracts/Support/` (`AssignedSupportTicketLookupInterface`, `AssignedSupportTicketSummary`, `SupportTicketUserCleanupInterface`), `src/Contracts/Identity/` (`AdminDirectoryLookupInterface`, `AdminAccountSummary`, erweitert `FacilityNotificationRecipientLookupInterface::findOptInAdminUserIds()`) und `src/Contracts/Notifications/` (`MarkReferencedNotificationsReadInterface`, erweitert `NotificationDispatchItem`, `NotificationType`, `UserMailPreferences`).
- **Admin-Benachrichtigungs-Ruhe & Support-System (`SupportTicketService`, `SupportController`, `AdminSupportController`):** `ROLE_ADMIN` und `ROLE_SUPER_ADMIN` erhalten im Standard keine operativen Einrichtungs-Benachrichtigungen mehr (`receive_admin_facility_notifications = false`); unter `/account/security` (Tab _Benachrichtigungen_) stehen die beiden Admin-Schalter fuer den Test-/Kontrollmodus sowie Support-E-Mails (`receive_support_ticket_emails`, Default `true`). Kritische System-/Notfall-Hinweise (`LeadApprovalEmergencyFallback`) und Support-Meldungen (`support_ticket_created`, `support_ticket_assigned`, `support_ticket_resolved` mit `isSystemLevelMail = true`) bleiben immer aktiv. `/support` steht allen 7 Rollen ausserhalb des Kiosk-Modus offen (Kiosk-Hard-Firewall `403`, 0 Links auf `/kiosk/{facilityId}/punch`), trennt `internal_note` strikt von `reporter_reply` und bereinigt `context_route` ueber `SupportContextRouteSanitizer`. `/admin/support` (nur `ROLE_ADMIN`/`ROLE_SUPER_ADMIN`) bietet gemeinsamen Status (`Offen`, `In Arbeit - [Name]`, `Erledigt` inkl. Bereinigung offener Admin-Glocken-Hinweise vor Melder-Info), direkte Zuweisung inkl. Prioritaets-Bereich _"Mir zugeordnete Support-Meldungen"_ auf `/notifications`, 4-Stufen-Dringlichkeit, Mehrfach-Tags mit Inline-Anlage/Umbenennen/Loeschen (`SupportTagNormalizer`), Filter/Suche und 4 neue `SecurityAuditAction`-Events (`support.ticket_created`, `support.ticket_updated`, `support.ticket_resolved`, `support.tag_deleted`).
- **DSGVO-Bereinigung:** `SupportTicketUserCleanupInterface` ist in `DeleteUserHandler`, `ProcessAccountRetentionHandler`, `ToggleUserActiveHandler` und `UpdateUserHandler` integriert (anonymisiert Melder auf `NULL` / `"Geloeschtes Konto"`, bereinigt Admin-Zuweisungen / `ehem. Admin` bei Erhalt der Ticket-Historie).
- **Frontend & Biome Strict Gate (0 Warnungen):** Neues Stylesheet `assets/styles/support.css` (eingebunden in `assets/app.ts`, reine Variante-A-Tokens, keine neuen TS-Module noetig) sowie Templates `templates/support/{index,admin_index,admin_detail}.html.twig` und Sidebar-/Topbar-/Notifications-Erweiterungen. `package.json` (`chk:biome`) und `scripts/check-all.php` erzwingen nun `biome check --error-on-warnings` (0-Warnungen-Toleranz in `check-all` und CI); CSS-Spezifitaetsreihenfolge in `assets/styles/print.css`, `assets/styles/schedule.css` und `src/Reporting/Infrastructure/Pdf/pdf-document.css` bereinigt.
- **Tests:** `tests/Unit/Support/SupportDomainTest.php`, `tests/Functional/Support/SupportTicketsAndAdminSilenceWorkflowTest.php` sowie Updates in `MigrationsSchemaSyncTest`, `NotificationMailPolicyTest` und `AppShellNavigationBuilderTest`.
- **Doku-Sync (Teil 3):** Benutzerhandbuecher `01`, `02`, `07`, Entwicklerdoku `03`, `04`, `05`, `docs/url-uebersicht.md` sowie `docs/todo/archiv/phase-21.md` vollstaendig synchronisiert (Phase 21A-21C abgeschlossen).
