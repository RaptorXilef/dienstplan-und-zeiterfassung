# Phase 20: Flexible Organisations-Begriffe, Regionalleitung, Freigabekette & Personalmobilitaet

**Status:** `[ ]` Geplant (nach Phase 19)
**Fokus:** Branchenneutrale, frei anpassbare Ebenen-Bezeichnungen pro Organisation, optionale Rollenstufe `Regionalleitung`, vollstaendige Anlage-Hierarchie, gesperrte Organisationswahl bei Einrichtungsanlage, aktivierbare Freigabekette fuer Einrichtungsleitungen sowie Mitarbeiter-Versetzung, befristete Abordnung und Rollen-Aufstieg innerhalb einer Organisation.

---

## Checkliste

- [x] **20A - Erweiterbares Begriffs-System (SuperAdmin-Presets & freie Anpassung pro Organisation)**
- [x] **20B - Optionale Rolle `Regionalleitung` (`ROLE_REGIONAL_LEAD`), Anlage-Hierarchie & gesperrte Organisationswahl**
- [x] **20C - Aktivierbare Freigabekette fuer Einrichtungsleitungen (1-n zustaendige Freigeber)**
- [x] **20D - Personalmobilitaet: Dauerhafte Versetzung, befristete Abordnung & Rollen-Aufstieg**

---

## Detailanforderungen

### 20A: Branchenneutrales, flexibles Begriffs-System

- **Stabile Technik, freie Oberflaeche:**
  - Interne Datenbanktabellen, Routen, Rollen-Konstanten und PHP-Klassen bleiben stabil (`carrier`, `facility`, `regional_lead`). Ein nachtraegliches Umbenennen bricht niemals URLs, Berechtigungen oder Daten.
- **Globale Begriffsliste im SuperAdmin:**
  - Vordefinierte Presets (z. B. _Kita / Soziales_: `Traeger` / `Regionalbuero` / `Einrichtung`; _Unternehmen_: `Unternehmen` / `Region` / `Standort`; _Handel / Handwerk_: `Firma` / `Bezirk` / `Filiale`), die der SuperAdmin jederzeit um **eigene Begriffe** (Singular & Plural) erweitern kann.
- **Individuelle Bezeichnung pro Organisation (jederzeit aenderbar):**
  - Beim Anlegen und Bearbeiten einer Organisation legt der SuperAdmin/Admin oder die Organisation **selbst** die Bezeichnungen fuer alle 3 Ebenen fest (aus der Vorschlagsliste oder als eigene freie Bezeichnung, z. B. Ebene 1: `Traeger` / `Firma` / `Unternehmen`; Ebene 2: `Region` / `Regionalbuero` / `Niederlassung`; Ebene 3: `Kita` / `Einrichtung` / `Hort` / `Schule` / `Heizwerk` / `Buero` / `Baustelle`).
  - Die gewaehlten Bezeichnungen greifen konsistent in Navigation, Ueberschriften, Formularen, Berichten und PDFs im jeweiligen Organisations-Kontext.

### 20B: Optionale Rollenstufe `Regionalleitung`, Anlage-Hierarchie & `/facilities/new`

- **Neue optionale Rolle `ROLE_REGIONAL_LEAD` (Regionalleitung):**
  - Steht hierarchisch optional zwischen Organisation (`ROLE_CARRIER`) und Einrichtungsleitung (`ROLE_LEITUNG`).
  - Wird genau einer Organisation sowie **1 bis n Einrichtungen** dieser Organisation zugewiesen (Multi-Plattform-Migration MariaDB/MySQL + SQLite).
  - Gibt es keine Regionalleitung, bleibt die Organisation direkt ueber den Einrichtungen (100 % abwaertskompatibel).
- **Durchgaengige Konten-Anlage-Hierarchie (streng serverseitig RBAC-geprueft):**
  - **Organisation (`ROLE_CARRIER`)** darf anlegen: `Regionalleitung`, `Einrichtungsleitung`, `Dienstplaner`, `Mitarbeiter` (im eigenen Organisations-Scope).
  - **Regionalleitung (`ROLE_REGIONAL_LEAD`)** darf anlegen: `Einrichtungsleitung`, `Dienstplaner`, `Mitarbeiter` (strikt auf die eigenen zugewiesenen Einrichtungen begrenzt).
  - **Einrichtungsleitung (`ROLE_LEITUNG`)** darf anlegen: `Dienstplaner`, `Mitarbeiter` (strikt auf die eigene Einrichtung begrenzt).
- **Gesperrte Organisations-Auswahl bei neuer Einrichtung (`/facilities/new`):**
  - Wenn eine Organisation oder Regionalleitung eine neue Einrichtung anlegt, ist die eigene Organisation fest vorausgewaehlt und weder im UI noch serverseitig aenderbar (Regionalleitung wird der neu angelegten Einrichtung auf Wunsch/Standard direkt zugeordnet).
  - Nur `ROLE_ADMIN` und `ROLE_SUPER_ADMIN` duerfen die Organisation frei waehlen.

### 20C: Konfigurierbare Freigabekette fuer Einrichtungsleitungen

- **Aktivierbar / deaktivierbar:**
  - Organisations- oder Einrichtungs-Option _"Antraege und Aenderungen der Einrichtungsleitung muessen freigegeben werden"_.
  - Bei eigenstaendigen Einrichtungen ohne Organisation ist die Freigabepflicht automatisch inaktiv.
- **Zustaendige Freigeber (1 bis n Accounts):**
  - Pro Einrichtung (bzw. Einrichtungsleitung) koennen ein oder mehrere zustaendige **Regionalleitungs-** oder **Organisations-Accounts** als Freigeber festgelegt werden.
  - Reicht eine Einrichtungsleitung eigene Antraege (Urlaub, Abwesenheit, Zeitkorrektur) oder relevante Aenderungen ein, werden ausschliesslich die zustaendigen Freigeber (In-App + optional E-Mail) benachrichtigt und duerfen genehmigen oder ablehnen (mit Audit-Protokoll).

### 20D: Personalmobilitaet & Rollen-Aufstieg innerhalb der Organisation

- **Dauerhafter Einrichtungswechsel (Versetzung):**
  - Organisation oder zustaendige Regionalleitung kann einen Mitarbeitenden zu einem gewaehlten **Stichtag** von Einrichtung A in Einrichtung B derselben Organisation versetzen.
  - Historische Dienstplaene, Zeiterfassungen und Jahresberichte in Einrichtung A bleiben unveraendert erhalten; ab Stichtag ist der Mitarbeitende in Einrichtung B aktiv (optional mit sauberem Uebertrag von Resturlaub/Ueberstunden-Startsaldo).
  - Das bestehende Benutzerkonto (`app_user`, inkl. Login, Passwort, TOTP, Passkeys) bleibt unterbrechungsfrei erhalten und wechselt automatisch auf Einrichtung B.
- **Befristeter Wechsel / Abordnung / Aushilfe (`von - bis`):**
  - Zuweisung eines Mitarbeitenden fuer einen definierten Zeitraum an eine andere Einrichtung derselben Organisation (mit automatischer Rueckkehr zur Stamm-Einrichtung nach Fristablauf).
  - Klare Kennzeichnung im Wochenplan beider Einrichtungen und Schutz vor ungewollten Doppelbuchungen im selben Zeitraum.
- **Rollen-Aufstieg innerhalb der Organisation:**
  - Saubere Hochstufung eines bestehenden Kontos (`Mitarbeiter` / `Dienstplaner` -> `Einrichtungsleitung` -> `Regionalleitung` -> `Organisation`) ohne Verlust von Login-Daten, MFA/Passkeys oder historischen Zeiterfassungen.
  - Wahlweise Beibehaltung der Mitarbeiter-Verknuepfung (z. B. mitarbeitende Leitung) oder saubere Entkopplung bei freigestellter Leitung/Regionalleitung/Organisation, vollstaendig im Audit-Log protokolliert.

---

## Umsetzungsprotokoll (append-only)

_(Eintraege werden nach Abschluss der Teilphasen hier angehaengt.)_ .

### Phase 20-1 (20A): Erweiterbares 3-Ebenen-Begriffs-System & Rollout

- **Datenbank & Seeds (`migrations/Version20261226120000.php`):** Multi-Plattform-Migration (MariaDB/MySQL & SQLite) fuer `terminology_presets` (3 Seed-Vorlagen: `kita_soziales` geschuetzt, `unternehmen`, `handel_handwerk`), `terminology_terms` (19 Seed-Begriffe ueber Ebene 1-3; Standard-Begriffe `Traeger`, `Regionalbuero`, `Einrichtung` geschuetzt) sowie 6 nullable Override-Spalten `term_org_singular`, `term_org_plural`, `term_region_singular`, `term_region_plural`, `term_unit_singular`, `term_unit_plural` (`VARCHAR(60)`) auf `carriers`.
- **Domain, Contracts & Context-Provider:** Neues Value Object `OrganizationTerminology` (`src/Contracts/Facility/`), Katalog-/Context-Interfaces (`TerminologyCatalogInterface`, `TerminologyContextProviderInterface`, `TerminologyPresetSummary`, `TerminologyTermSummary`), `DoctrineTerminologyCatalog` sowie `RequestTerminologyContextProvider` mit pro-Request-Cache und sicherem Fallback auf `Traeger / Regionalbuero / Einrichtung`.
- **Verwaltung, RBAC & Audit-Log:** SuperAdmin-Katalog unter `/admin/terminology` (`TerminologyAdminController`, `ManageTerminologyCatalogHandler`, strikt `ROLE_SUPER_ADMIN`, 403 fuer alle anderen Rollen, inkl. Schutz von System-Standardvorlage und Standard-Begriffen), Integration bei Traeger-Anlage und -Bearbeitung auf `/carriers` sowie Mandanten-Self-Service unter `/carriers/{id}/terminology` (`CarrierController`, `UpdateCarrierTerminologyHandler`, `Permission::CarrierManage` oder eigener `ROLE_CARRIER`). Alle Aenderungen schreiben Audit-Events (`terminology.preset_*`, `terminology.term_*`, `carrier.terminology_updated`).
- **Twig, CSP-sicheres Frontend & Rollout:** `TerminologyExtension` (`org_terms()`, `org_terms_for_carrier()`, `org_carrier_name()`), Partials `_terminology_fields.html.twig` / `_terminology_datalists.html.twig`, Vanilla-TS-Modul `assets/facility/terminology-controls.ts` (0 `innerHTML`, 0 Inline-JS/Styles) sowie Rollout in `AppShellNavigationBuilder`, `_app_sidebar`, `_app_topbar`, Einrichtungs-/Traeger-/Mail-/Code-/Konten-/Wochenplan-Templates und allen 5 Dompdf-Templates (`_timesheet_sheet`, `annual_summary`, `area_schedule`, `weekly_schedule_normal`, `weekly_schedule_simple`).
- **Tests:** `OrganizationTerminologyTest` (Unit), `tests/Frontend/terminology-controls.test.ts` (Node Unit), `FlexibleTerminologyWorkflowTest` (RBAC, CRUD, Create/Rename, PDF-Rollout, Cross-Carrier-Isolation) sowie Erweiterungen in `MigrationsSchemaSyncTest`, `AppShellNavigationBuilderTest` und `AdminAndManagementSettingsUxTest`.

### Phase 20-2 (20B): Optionale Rolle `Regionalleitung` (`ROLE_REGIONAL_LEAD`), Anlage-Hierarchie & gesperrte Organisationswahl

- **Datenbank & Scope-Contracts (`migrations/Version20261227120000.php`):** Multi-Plattform-Migration (MariaDB/MySQL & SQLite, idempotent + `down()`) fuer Pivot-Tabelle `user_regional_facilities` (`user_id`, `facility_id`, `created_at`, `PRIMARY KEY (user_id, facility_id)`, `idx_user_regional_facilities_facility`). Neue Entity `UserRegionalFacilityEntity`, Contracts `RegionalLeadScopeLookupInterface` / `RegionalLeadScopeManagerInterface` (`src/Contracts/Security/`) und `DoctrineRegionalLeadScopeRepository` (inkl. DI-Bindung in `config/services.yaml`).
- **RBAC, Voter & Cross-Slice-Isolation:** Neue Rolle `UserRole::RegionalLead` (`ROLE_REGIONAL_LEAD`, Rang `50`, `RoleScopeType::Regional`) mit 20 Standard-Rechten in `RoleDefaultPermissions` (inkl. `FacilityCreate` und `FacilityExportData`, ohne Self-Service, ohne `CarrierManage`/`SystemManage*` und ohne `FacilityManageMailSettings`). `DelegationCeiling` erlaubt `FacilityManageMailSettings` als Opt-In-Delegation fuer `RegionalLead` (sowie weiterhin `Leitung`). Strikte Isolation auf zugewiesene Einrichtungen desselben Traegers in `FacilityAccessVoter`, `FacilityCreationVoter`, `UserManagementPolicy`, `AbsenceRequestsAccessPolicy`, `ReportingAccessPolicy` (inkl. `canViewBulkMonthlyTimesheet()` & `canExportWeeklySchedulePdf()`), `TimeTrackingAccessPolicy`, `ListFacilitiesForActorHandler`, `PostLoginStartPageResolver`, `AppShellNavigationBuilder` und `StaffAccountOnboardingProvisioner`.
- **Anlage-Hierarchie, Bereinigung & `/facilities/new`:** Durchgaengige Server-Pruefung (`SuperAdmin`/`Admin` -> `Carrier` -> `RegionalLead` -> `Leitung` -> `Planer`/`Mitarbeiter` inkl. `/staff/new`-Onboarding). Auf `/accounts` und `/accounts/{id}/edit` sperrt `ROLE_CARRIER` die `carrier_id` fuer `ROLE_REGIONAL_LEAD` hart auf den eigenen Traeger; `UpdateUserHandler`, `DeleteUserHandler` und `ProcessAccountRetentionHandler` bereinigen `user_regional_facilities` (`deleted_regional_facilities` im Audit-Log). Auf `/facilities/new` (`FacilityController::create()`, `templates/facility/create.html.twig`) ist die Organisation fuer `ROLE_CARRIER` und `ROLE_REGIONAL_LEAD` im UI und serverseitig gesperrt (`HTTP 403` bei manipulierter `carrier_id`); neu angelegte Einrichtungen werden einer erstellenden `Regionalleitung` automatisch zugeordnet (`SecurityAuditAction::FacilityCreated` = `'facility.created'` mit `carrier_locked` und `auto_assigned_regional_lead`).
- **Frontend & Tests:** Neue reine Hilfslogik `assets/identity/account-role-visibility.ts` (`resolveAccountRoleVisibility()`, `matchesRegionalFacilityFilter()`) eingebunden in `assets/identity/account-form.ts` (traegergefilterte Mehrfachauswahl `regional-facilities` und `regional-carrier-locked`). Neue Tests: `tests/Frontend/account-role-visibility.test.ts` (Node Unit) und `tests/Functional/Identity/RegionalLeadAndHierarchyWorkflowTest.php`, plus Erweiterungen in `EffectivePermissionResolverTest`, `FacilityAccessVoterTest`, `FacilityCreationVoterTest`, `PostLoginStartPageResolverTest`, `RoleAllowedPermissionsPolicyTest`, `UserEntityTest`, `UserManagementPolicyTest` und `AppShellNavigationBuilderTest`.

### Phase 20-3 (20C): Aktivierbare Freigabekette fuer Einrichtungsleitungen (1-n zustaendige Freigeber)

- **Datenbank & Contracts (`migrations/Version20261228120000.php`):** Multi-Plattform-Migration (MariaDB/MySQL & SQLite, idempotent + `down()`) fuer `facility.lead_approval_required` (`DEFAULT 0 NOT NULL`) sowie Pivot-Tabelle `facility_lead_approvers` (`facility_id`, `user_id`, `created_at`, `PRIMARY KEY (facility_id, user_id)`, `idx_facility_lead_approvers_user`). Neue Entity `FacilityLeadApproverEntity`, Deptrac-konforme Contracts `LeadApprovalPolicyInterface` / `LeadApproverManagerInterface` (`src/Contracts/Security/`), `DoctrineLeadApprovalPolicy` und `DoctrineFacilityLeadApproverRepository` (gebunden in `config/services.yaml`).
- **Konfiguration, UI & RBAC (`Facility`):** Neue Routen `GET|POST /facilities/{id}/lead-approval-settings` (`app_facility_lead_approval_settings`, `app_facility_lead_approval_settings_update`, `UpdateFacilityLeadApprovalSettingsHandler`, CSRF `facility_lead_approval_settings_<id>`) sowie neuer 5. Sub-Tab `Freigabekette` (`#freigabekette`) unter `/facilities/{id}/settings` (`_lead_approval_section.html.twig`, `lead_approval_settings.html.twig`, `assets/facility/lead-approval-controls.ts`). Ausschliesslich `ROLE_CARRIER` (eigener Traeger), `ROLE_ADMIN` und `ROLE_SUPER_ADMIN` duerfen konfigurieren (`403` fuer `ROLE_LEITUNG`, `ROLE_REGIONAL_LEAD`, `ROLE_PLANER`, `ROLE_MITARBEITER`); eigenstaendige Einrichtungen ohne Traeger bleiben automatisch inaktiv; `ROLE_LEITUNG` sieht im Sub-Tab einen reinen Lesestatus.
- **Self-Approval-/Peer-Bypass-Guards, Benachrichtigungen & Lifecycle-Cleanup:** Durchgaengige Sperren (`403`) in `AbsenceRequests` (inkl. Deaktivierung der Auto-Genehmigung fuer stundenweisen Mehrzeitabbau, `Attest verlangen`, Ruecknahmen, Zeitkorrekturen, Homeoffice), `ShiftPlanning` (kein `applyImmediately`, `PendingApproval` nach Partner-Zustimmung, `SaveWeekScheduleHandler`-Schutz fuer eigene Abwesenheitscodes ausser Krankheit & manuelle Mehrzeit-Korrekturen) sowie `TimeTracking` (`RetroactivelyEditTimeRecordHandler`, `GrantOvertimeCreditHandler`, `RevokeOvertimeCreditHandler`). Gezielte Benachrichtigungen ausschliesslich an aktive zugewiesene Freigeber (In-App + opt-in E-Mail) mit Notfall-Fallback `NotificationType::LeadApprovalEmergencyFallback` an aktive Admins/Superadmins bei 0 aktiven Freigebern. Automatische Bereinigung von `facility_lead_approvers` in `ToggleUserActiveHandler`, `ProcessAccountRetentionHandler`, `DeleteUserHandler`, `UpdateUserHandler`, `AssignFacilityCarrierHandler` und `UpdateFacilitySettingsHandler`. Audit-Events: `facility.lead_approval_settings_updated`, `lead_approval.request_approved`, `lead_approval.request_rejected`.
- **Tests:** `tests/Unit/Identity/DoctrineLeadApprovalPolicyTest.php`, `tests/Functional/Facility/LeadApprovalChainWorkflowTest.php` sowie Erweiterung in `tests/Unit/Notifications/Domain/Mail/NotificationMailPolicyTest.php`.

### Phase 20-4 (20D): Personalmobilitaet (Versetzung, befristete Abordnung) & Rollen-Aufstieg

- **Datenbank & Contracts (`migrations/Version20261229120000.php`):** Multi-Plattform-Migration (MariaDB/MySQL & SQLite, idempotent + `down()`) fuer `staff_transfers` und `staff_secondments` inkl. Indizes (`idx_staff_transfers_*`, `idx_staff_secondments_*`). Neue Entities `StaffTransferEntity` / `StaffSecondmentEntity`, Repositories (`DoctrineStaffTransferRepository`, `DoctrineStaffSecondmentRepository`), Deptrac-konforme Contracts (`StaffTransferRepositoryInterface`, `StaffSecondmentRepositoryInterface`, `StaffSecondmentLookupInterface`, `DueStaffTransferRelinkProcessorInterface`, `StaffUserTransferPortInterface`, `LinkedUserTransferSummary`, `StaffTransferRecord`, `StaffSecondmentRecord`) und `DoctrineStaffUserTransferAdapter` (gebunden in `config/services.yaml`).
- **Dauerhafte Versetzung & befristete Abordnung (`StaffManagement`):** `StaffMobilityPolicy` (strikte Same-Carrier-Invariante; `ROLE_CARRIER` mit `staff.edit`, `ROLE_REGIONAL_LEAD` auf beiden Einrichtungen im Scope, `isSystemAdmin()`; `403` fuer `ROLE_LEITUNG`/`ROLE_PLANER`/`ROLE_MITARBEITER`), `StaffMobilityController` (`GET /facilities/{id}/staff/{staffId}/mobility`, `POST .../transfer`, `POST .../secondments`, `POST .../staff/secondments/{secondmentId}/cancel`, CSRF-geschuetzt), `TransferStaffMemberHandler` (Vortags-Abschluss inkl. Folgejahren, Nachfolger ab Stichtag mit optionalem Resturlaub-/Ueberstunden-/AZV-/RT-Uebertrag, sofortiges oder auf den Stichtag vorgemerktes Account-Relink via `ApplyDueStaffTransferRelinksHandler` in `ProcessAccountRetentionHandler`), `CreateStaffSecondmentHandler` (Ueberschneidungsschutz) und `CancelStaffSecondmentHandler` (Verkuerzung oder Stornierung). Erweiterte Mitarbeiterliste `StaffController` / `templates/staff/index.html.twig` inkl. Badges, Uebersichtstabelle und `Versetzen / Abordnen`-Link; neue View `templates/staff/mobility.html.twig` & TS `assets/staff/staff-mobility.ts`.
- **Wochenplan, Doppelbuchungs-Schutz & PDF (`ShiftPlanning`, `Reporting`):** `WeekScheduleCalculatorService`, `DayScheduleView`, `EmployeeWeekView` und `templates/schedule/week.html.twig` stellen ausgehende Abordnungen (`Abgeordnet nach ...`) und eingehende Aushilfen (`Aushilfe aus ...`, `Ausserhalb Abordnung`) mit gesperrten Eingabefeldern dar. `SaveWeekScheduleHandler` sperrt Doppelbuchungen serverseitig; `FillRemainingWeekScheduleHandler` behandelt abgeordnete Tage als nicht verfuegbar und bewahrt eingehende Aushilfe-Zeilen. `SimpleScheduleViewBuilder` und `BuildWeeklySchedulePdfHandler` setzen fail-closed `Abwesend` in `Schlicht / Aushang` und Aushang-PDFs sowie Quell-Maskierung fuer `ROLE_MITARBEITER`.
- **Rollen-Aufstieg (`Identity`):** `POST /accounts/{id}/promote` (`app_identity_users_promote`, `PromoteUserCommand`, `PromoteUserHandler`, `AccountManagementController`, `templates/identity/user_edit.html.twig`, `assets/identity/account-promote.ts`) fuer nahtlose Hochstufung (`Mitarbeiter`/`Dienstplaner` -> `Einrichtungsleitung` -> `Regionalleitung` -> `Organisation`) unter Erhalt von Login, `isFictionalEmail`, Passwort, TOTP, Recovery-Codes, Passkeys, Avatar, Theme, Arbeitsort, Kiosk-PIN und Historie; `staff_link_mode` (`keep` nur bei `ROLE_LEITUNG` in derselben Einrichtung, sonst `detach`), automatische Bereinigung von `allowedAreaIds`, inkompatibler `permissionGroup`, unzulaessiger `delegatedPermissions`, `user_regional_facilities` und `facility_lead_approvers`.
- **Audit-Events & Tests:** Neue `SecurityAuditAction`-Cases `StaffTransferred` (`'staff.transferred'`), `StaffSecondmentCreated` (`'staff.secondment_created'`), `StaffSecondmentCancelled` (`'staff.secondment_cancelled'`) und `UserPromoted` (`'user.promoted'`). Tests: `tests/Unit/StaffManagement/StaffMobilityPolicyTest.php`, `tests/Unit/Identity/PromoteUserHandlerTest.php` und `tests/Functional/StaffManagement/StaffMobilityAndPromotionWorkflowTest.php`.
