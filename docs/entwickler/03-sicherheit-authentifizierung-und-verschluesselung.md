# 03 - Sicherheit, Authentifizierung & Verschluesselung

Die Anwendung verarbeitet sensible Personal- und Arbeitszeitdaten in gemeinsam genutzten Kita- und Schulumgebungen. Sicherheit ist daher durchgaengig nach dem Prinzip **Defense in Depth** umgesetzt und durch `tests/Functional/SecurityHardeningTest.php` sowie spezialisierte Unit- und Funktionaltests abgesichert.

---

## 1. 7-Stufen-RBAC, Voter & `DelegationCeiling`

### Rollen, Berechtigungen & Effektive Rechteaufloesung

- **Basis-Rollen (`App\Contracts\Security\UserRole`):** `ROLE_SUPER_ADMIN` (Rang `100`, `RoleScopeType::Global`), `ROLE_ADMIN` (Rang `80`, `Global`), `ROLE_CARRIER` (Rang `60`, `Carrier`), **`ROLE_REGIONAL_LEAD`** (Rang `50`, `RoleScopeType::Regional`, Label `'Regionalleitung'`, optional seit Phase 20-2), `ROLE_LEITUNG` (Rang `40`, `Facility`), `ROLE_PLANER` (Rang `20`, `Facility`), `ROLE_MITARBEITER` (Rang `10`, `Self`).
- **Granulare Berechtigungen (`App\Contracts\Security\Permission`):** 29 typisierte Rechte, klar getrennt in **globale Rechte** (z. B. `system.manage_super_admins`, `system.manage_permission_groups`, `system.view_audit_log`, `facility.create`, `carrier.manage`) und **einrichtungsbezogene Rechte** (z. B. `facility.manage_mail_settings`, `facility.export_data`, `staff.view_sensitive_data`, `staff.delete`, `schedule.edit`, `time_tracking.edit_retroactive`, `absence_request.manage`). `Permission::FacilityExportData` (`facility.export_data`) ersetzt das entfernte `FacilitySwitchStorageMode`, ist standardmaessig fuer `SuperAdmin`, `Admin`, `Carrier` und `RegionalLead` aktiv und fuer `Leitung` explizit ueber `DelegationCeiling` delegierbar (z. B. durch den Traeger per `/accounts/{id}/edit` oder Berechtigungsgruppe). Seit Phase 29A (`S1-05`) ist `FacilityExportData` fuer `UserRole::Planer` aus `DelegationCeiling` entfernt, und `FacilityAccessVoter::canExportFacilityData()` sperrt bereichsbeschraenkte Planer (`allowedAreaIds !== []`) zusaetzlich als Defense-in-Depth. Ebenso ist `Permission::FacilityManageMailSettings` (`facility.manage_mail_settings`, Phase 19-1 / 20-2) in `RoleDefaultPermissions` ausschliesslich fuer `SuperAdmin`, `Admin` und `Carrier` vergeben und fuer `RegionalLead` sowie `Leitung` ausschliesslich als explizit delegierbares Opt-In-Recht ueber `DelegationCeiling` freischaltbar.
- **`RoleDefaultPermissions` & `DelegationCeiling` fuer `UserRole::RegionalLead`:**
  - **Standard-Rechte (20):** `FacilityCreate`, `FacilityView`, `FacilityManageSettings`, `FacilityExportData`, `AccountManageLeitung`, `AccountManageFacilityUsers`, `StaffViewPlanningData`, `StaffViewSensitiveData`, `StaffCreate`, `StaffEdit`, `StaffDelete`, `ScheduleViewPublic`, `ScheduleViewSensitive`, `ScheduleEdit`, `ReportViewAnnual`, `ReportRunYearRollover`, `TimeTrackingViewAll`, `TimeTrackingEditRetroactive`, `OvertimeCreditManage`, `AbsenceRequestManage`.
  - **Bewusst nicht im Standard:** `CarrierManage`, `SystemManage*`, `FacilityManageMailSettings` sowie saemtliche persoenlichen Self-Service-Rechte (`EmployeeViewOwnRecords`, `TimeTrackingClockOwn`, `AbsenceRequestSubmitOwn`, `DayEventSubmitOwn`).
  - **Delegationsgrenze (`DelegationCeiling`):** `delegatablePermissionsForRole(UserRole::RegionalLead)` enthaelt ausschliesslich `[Permission::FacilityManageMailSettings]`. `maxAllowedPermissionsForRole(UserRole::RegionalLead)` vereinigt die 20 Standard-Rechte mit `FacilityManageMailSettings`.
- **3-Schichten-Aufloesung (`EffectivePermissionResolver`):**
  1. Basis-Rechte aus `RoleDefaultPermissions::forRole(...)`
  2. Optional Rechte aus zugewiesener `PermissionGroupEntity` (sofern Zielrolle passt)
  3. Optional explizite Einzel-Delegationen am `UserEntity`
  - **Harte Obergrenze (`DelegationCeiling`):** Jede resultierende Berechtigung wird gegen `DelegationCeiling::maxAllowedPermissionsForRole(...)` geschnitten. Selbst eine fehlerhafte oder manipulierte Gruppen-/Delegationskonfiguration kann die Rollengrenzen niemals ueberschreiten (z. B. erhaelt `ROLE_PLANER` maximal `StaffCreate`, `StaffEdit`, `TimeTrackingEditRetroactive`, niemals `StaffDelete` und seit Phase 29A `S1-05` niemals `FacilityExportData`; `ROLE_REGIONAL_LEAD` niemals `CarrierManage` oder `SystemManage*`).
- **Schutzregeln (`UserManagementPolicy`):** Verhindert Privilege Escalation (`PrivilegeEscalationException`, z. B. kann `ROLE_ADMIN` keinen `ROLE_SUPER_ADMIN` oder `ROLE_ADMIN` anlegen/aendern; `ROLE_CARRIER` nur `RegionalLead` im eigenen Traeger sowie einrichtungsbezogene Konten eigener Einrichtungen; `ROLE_REGIONAL_LEAD` nur `Leitung`/`Planer`/`Mitarbeiter` in den zugewiesenen Einrichtungen des eigenen Traegers; `ROLE_LEITUNG` nur `Planer`/`Mitarbeiter` in der eigenen Einrichtung) und schuetzt das letzte aktive Superadmin-Konto (`LastSuperAdminProtectionException`).

### Phase 20-2: Persistenz (`user_regional_facilities`), Scope-Contracts & Anonymisierung

- **Multi-Plattform-Migration (`migrations/Version20261227120000.php`):** Legt die Pivot-Tabelle `user_regional_facilities` idempotent (`hasTable`-Guard, inkl. `down()`) fuer MariaDB/MySQL (`InnoDB`, `utf8mb4_unicode_ci`) und SQLite an:
  - `user_id VARCHAR(36) NOT NULL`
  - `facility_id VARCHAR(36) NOT NULL`
  - `created_at DATETIME NOT NULL` (UTC)
  - `PRIMARY KEY (user_id, facility_id)`
  - `INDEX idx_user_regional_facilities_facility (facility_id)`
- **Entity & Deptrac-konforme Contracts (`src/Contracts/Security/`):**
  - `UserRegionalFacilityEntity` (`src/Identity/Infrastructure/Persistence/Entity/UserRegionalFacilityEntity.php`)
  - `RegionalLeadScopeLookupInterface` (`findAssignedFacilityIds()`, `isFacilityAssigned()`, `findAssignedFacilityIdsByUserIds()`)
  - `RegionalLeadScopeManagerInterface` (`replaceAssignedFacilities()`, `assignFacility()`, `clearAssignedFacilities()`)
  - Implementiert durch `DoctrineRegionalLeadScopeRepository` (gebunden in `config/services.yaml`).
- **Bereinigung bei Rollenwechsel, Loeschung & DSGVO-Anonymisierung:**
  - `UpdateUserHandler`: ersetzt Zuordnungen atomar bei `ROLE_REGIONAL_LEAD` (min. 1 Einrichtung desselben Traegers erforderlich) und ruft `clearAssignedFacilities()` auf, sobald das Konto auf eine andere Rolle wechselt.
  - `DeleteUserHandler`: ruft vor dem Loeschen des `UserEntity` ebenfalls `clearAssignedFacilities()` auf.
  - `ProcessAccountRetentionHandler`: entfernt bei der Aufbewahrungs-Anonymisierung alle Eintraege aus `user_regional_facilities` via `clearAssignedFacilities()` und protokolliert den Zaehler als `deleted_regional_facilities` im Audit-Event `user.retention_anonymized`.

### Symfony Security Voter, Cross-Slice-Policies & Firewalls (`config/packages/security.yaml`)

- **Voter & strikte Regional-Isolation:**
  - `SystemPermissionVoter`: globale Rechte (`isGlobalPermission()`).
  - `FacilityAccessVoter`: prueft `isEffectivelyActive($now)`, Permission sowie Mandanten-Zugehoerigkeit in `isWithinTenantScope()`. Fuer `UserRole::RegionalLead` gilt Fail-Closed: `carrierId` muss gesetzt sein, die Zieleinrichtung muss demselben Traeger angehoeren **und** `RegionalLeadScopeLookupInterface::isFacilityAssigned($actor->getActorUserId(), $subject->facilityId)` muss `true` liefern (fehlt der Lookup oder die Zuordnung -> `false`).
  - `FacilityCreationVoter`: verweigert `facility.create` fuer `ROLE_CARRIER` und `ROLE_REGIONAL_LEAD`, sobald `$user->carrierId() === null`.
- **Cross-Slice-Policies (Deptrac-konform via `RegionalLeadScopeLookupInterface`):** `AbsenceRequestsAccessPolicy`, `ReportingAccessPolicy` (inkl. `canViewBulkMonthlyTimesheet()` und `canExportWeeklySchedulePdf()` fuer `UserRole::RegionalLead`), `TimeTrackingAccessPolicy`, `ListFacilitiesForActorHandler` und `StaffAccountOnboardingProvisioner` erzwingen exakt dieselbe `carrierId` + `isFacilityAssigned`-Pruefung.
- **Serverseitiges Carrier-Locking auf `/facilities/new` und `/accounts`:**
  - `FacilityController::create()`: setzt `$isCarrierLocked = $actor->highestRole()->isCarrierScoped() || $actor->highestRole()->isRegionalScoped()`. Ohne gueltigen `$lockedCarrier` erfolgt `HTTP 403`. Im `POST` wirft jeder abweichende submitted `carrier_id` eine `AccessDeniedHttpException` (`HTTP 403`), und es wird immer `$lockedCarrier->getId()` gespeichert. Ist der anlegende Akteur `UserRole::RegionalLead`, ordnet `RegionalLeadScopeManagerInterface::assignFacility()` die neue Einrichtung automatisch zu. Das Audit-Log erhaelt `SecurityAuditAction::FacilityCreated` (`'facility.created'`) mit `carrier_locked` und `auto_assigned_regional_lead`.
  - `AccountManagementController::create()` / `edit()`: sperrt `carrier_id` bei `ROLE_REGIONAL_LEAD`-Konten durch einen `ROLE_CARRIER`-Akteur serverseitig hart auf `$actor->carrierId()`, unabhaengig vom uebermittelten Formularwert.
- **Absicherung durch Tests:** `tests/Functional/Identity/RegionalLeadAndHierarchyWorkflowTest.php` sowie Erweiterungen in `FacilityAccessVoterTest`, `FacilityCreationVoterTest`, `UserManagementPolicyTest`, `RoleAllowedPermissionsPolicyTest`, `EffectivePermissionResolverTest`, `PostLoginStartPageResolverTest`, `UserEntityTest` und `AppShellNavigationBuilderTest`.

### Phase 20-3: Konfigurierbare Freigabekette (`facility.lead_approval_required`, `facility_lead_approvers`)

- **Multi-Plattform-Migration (`migrations/Version20261228120000.php`):** Idempotent (`hasTable`/`hasColumn`-Guards, inkl. vollstaendigem `down()`) fuer MariaDB/MySQL und SQLite:
  - `facility.lead_approval_required`: `TINYINT(1) DEFAULT 0 NOT NULL` (MariaDB/MySQL) bzw. `BOOLEAN DEFAULT 0 NOT NULL` (SQLite).
  - Pivot-Tabelle `facility_lead_approvers`: `facility_id VARCHAR(36) NOT NULL`, `user_id VARCHAR(36) NOT NULL`, `created_at DATETIME NOT NULL` (UTC), `PRIMARY KEY (facility_id, user_id)`, `INDEX idx_facility_lead_approvers_user (user_id)` (`InnoDB`, `utf8mb4_unicode_ci` auf MariaDB/MySQL).
- **Entity & Deptrac-konforme Contracts (`src/Contracts/Security/`):**
  - `FacilityLeadApproverEntity` (`src/Identity/Infrastructure/Persistence/Entity/FacilityLeadApproverEntity.php`).
  - `LeadApprovalPolicyInterface` (`isLeadApprovalRequiredForFacility()`, `isStaffLinkedToFacilityLead()`, `isUserFacilityLead()`, `requiresLeadApprovalForStaff()`, `assignedApproverUserIds()`, `emergencyFallbackAdminUserIds()`, `canActorApproveFacilityLeadRequest()`, `isEmergencyFallbackActive()`, `canConfigureFacilityLeadApproval()`) -> gebunden auf `DoctrineLeadApprovalPolicy` in `config/services.yaml`.
  - `LeadApproverManagerInterface` (`findPersistedApproverUserIds()`, `findEligibleApproverCandidates()`, `findActiveApproverSummaries()`, `replaceApprovers()`, `clearForFacility()`, `clearForUser()`, `clearForUserExceptFacilities()`) -> gebunden auf `DoctrineFacilityLeadApproverRepository` in `config/services.yaml`.
  - `FacilitySummary::$leadApprovalRequired` und `TimeCorrectionSummaryDto` (`canDecide`, `requiresLeadApproval`) transportieren den Zustand strikt ueber `src/Contracts/`.
- **Konfigurations-Use-Case & HTTP-/CSRF-Guards (`Facility`, gehaertet in Phase 30D):**
  - `DoctrineLeadApprovalPolicy` injiziert optional `?RegionalLeadScopeLookupInterface` und erlaubt die Konfiguration (`canConfigureFacilityLeadApproval()`) fuer aktive **`ROLE_ADMIN`**, **`ROLE_SUPER_ADMIN`**, **`ROLE_CARRIER`** (eigener Traeger) sowie **zugewiesene `ROLE_REGIONAL_LEAD`** (in `evaluatePermissionsForFacilities()` einmalig ausserhalb der Schleife gebatcht). `ROLE_LEITUNG`, nicht zugewiesene `ROLE_REGIONAL_LEAD`, fremde `ROLE_CARRIER`, `ROLE_PLANER` und `ROLE_MITARBEITER` erhalten strikt `false`.
  - `UpdateFacilityLeadApprovalSettingsCommand` / `UpdateFacilityLeadApprovalSettingsHandler` delegieren die Berechtigungspruefung an `LeadApprovalPolicyInterface::canConfigureFacilityLeadApproval()` (bei eigenstaendigen Einrichtungen ohne `carrier_id` erhalten System-Admins weiterhin `\InvalidArgumentException`, alle uebrigen Rollen `LeadApprovalConfigurationForbiddenException` -> `HTTP 403`).
  - `GET /facilities/{id}/lead-approval-settings` (`app_facility_lead_approval_settings`) leitet alle berechtigten Rollen (`FacilityManageSettings` oder `canConfigureLeadApproval`) per Redirect zentral auf `/facilities/{id}/settings#freigabekette` weiter; nicht-delegierte `ROLE_CARRIER` ohne `FacilityManageSettings` erhalten dort eine strikt isolierte Nur-Freigabekette-Ansicht (`leadApprovalOnlyMode: true`, ohne `#facility-settings-form` und ohne sonstige Einrichtungs-Tabs).
  - `POST /facilities/{id}/lead-approval-settings` (`app_facility_lead_approval_settings_update`, CSRF `facility_lead_approval_settings_<facilityId>`) erzwingt serverseitig `HTTP 403 Forbidden` (`AccessDeniedHttpException`) fuer `ROLE_LEITUNG`, nicht zugewiesene `ROLE_REGIONAL_LEAD`, fremde `ROLE_CARRIER`, `ROLE_PLANER` und `ROLE_MITARBEITER`.
  - **Forged-POST-Immunitat auf `POST /facilities/{id}/settings`:** `UpdateFacilitySettingsCommand` / `UpdateFacilitySettingsHandler` kennen keine Felder fuer `lead_approval_required` oder `approver_user_ids`; manipulierte POST-Parameter beim Speichern allgemeiner Einrichtungs-Einstellungen durch `ROLE_LEITUNG` lassen den persistierten Freigabeketten-Zustand vollstaendig unveraendert (abgesichert in `Phase30DGovernanceAndQuotasWorkflowTest`).
  - Eigenstaendige Einrichtungen (`carrier_id === null`) lehnen `leadApprovalRequired = true` oder nicht leere `approverUserIds` serverseitig ab; aktive Pflicht ohne mindestens einen gueltigen aktiven Kandidaten (`ROLE_CARRIER` des Traegers oder zugewiesener `ROLE_REGIONAL_LEAD`) wird ebenfalls abgewiesen.
- **Self-Approval- & Peer-Bypass-`403`-Guards ueber alle Slices:**
  - **`AbsenceRequests`:** `AbsenceRequestsAccessPolicy` erweitert um `canActAsLeadApprover()`, `canAccessApprovalsQueue()`, `canDecideAbsenceRequestForStaff()` und `canDecideTimeCorrectionForStaff(..., ?StaffId $staffId = null)`. `AbsenceRequestsController::assertCanAccessDecisionEndpoint()` oeffnet Entscheidungs-Endpunkte gezielt fuer zugewiesene Freigeber ohne allgemeines `AbsenceRequestManage`. `SubmitAbsenceRequestHandler` deaktiviert die optionale Sofort-Auto-Genehmigung fuer stundenweisen Mehrzeitabbau, sobald `requiresLeadApprovalForStaff()` wahr ist. `DecideAbsenceRequestHandler`, `DecideAbsenceCancellationHandler`, `DecideTimeCorrectionRequestHandler`, `DecideRemoteWorkRequestHandler` und `RequestSickCertificateHandler` blockieren Selbstfreigabe, andere `ROLE_LEITUNG` der Einrichtung sowie nicht zugewiesene Organisationskonten strikt (`403`). `LoadAbsenceRequestsHubHandler` und `DoctrineTimeCorrectionOverviewProvider` setzen `requiresLeadApproval` und `canDecide` je Eintrag und blenden fremde Nicht-Leitungsantraege fuer reine Lead-Approver aus.
  - **`ShiftPlanning`:** `ShiftChangeProposalService` unterdrueckt `applyImmediately`, sobald Antragsteller oder Tauschpartner der Leitungs-Freigabepflicht unterliegen (`requiresLeadApprovalForProposal()`). Bei partnerbestaetigtem Diensttausch setzt `ShiftChangeProposalEntity::acceptByPartnerPendingApproval()` den Status auf `PendingApproval` statt direkter Uebernahme. `approveProposal()` und `rejectProposal()` erlauben Entscheidungen ausschliesslich ueber `canActorApproveFacilityLeadRequest()`. `SaveWeekScheduleHandler::assertNoRestrictedLeadDirectScheduleChanges()` blockiert direkte Aenderungen genehmigungspflichtiger Abwesenheitscodes (rollierende Konten, Jahreszaehler, `MZ`/`MEHRZEITABBAU`/`UEBERSTUNDENABBAU`/`UBERSTUNDENABBAU`, antragsfaehige Custom-Codes; Krankmeldungen `K`/`KK`/`KA`/`KO` bleiben erlaubt) sowie manuelle Mehrzeit-Korrekturen im Wochenplan.
  - **`TimeTracking`:** `RetroactivelyEditTimeRecordHandler`, `GrantOvertimeCreditHandler` und `RevokeOvertimeCreditHandler` verweigern direkte Eingriffe fuer `ROLE_LEITUNG`-Stammdatensaetze bei aktiver Pflicht allen Akteuren ausser zugewiesenen Freigebern (bzw. Admin/SuperAdmin im Fallback).
- **Gezieltes Benachrichtigungs-Routing & Notfall-Fallback (`Notifications`):**
  - `SubmitAbsenceRequestHandler`, `RequestAbsenceCancellationHandler`, `SubmitTimeCorrectionRequestHandler`, `SubmitRemoteWorkRequestHandler` und `ShiftChangeProposalService` (inkl. partnerbestaetigtem Tausch) senden Benachrichtigungen ausschliesslich an `assignedApproverUserIds($facilityId)` unter explizitem Ausschluss von `$requesterUserId`. `SubmitSelfSickReportHandler` ergaenzt die zugewiesenen Freigeber zu den bestehenden Leitungs-/Planer-Empfaengern.
  - Sind bei aktiver Pflicht `0` aktive berechtigte Freigeber vorhanden (`isEmergencyFallbackActive()`), liefert `emergencyFallbackAdminUserIds()` aktive `ROLE_ADMIN`/`ROLE_SUPER_ADMIN`, die mit dem neuen `NotificationType::LeadApprovalEmergencyFallback` (`'lead_approval_emergency_fallback'`, Badge `danger`, geroutet ueber `MailTriggerType::Notifications` in `NotificationMailPolicy`) benachrichtigt werden.
- **Automatische Lebenszyklus-Bereinigung:**
  - `ToggleUserActiveHandler::handle()`: ruft bei Deaktivierung `clearForUser()` auf (Audit-Feld `deleted_lead_approver_assignments`).
  - `ProcessAccountRetentionHandler`: ruft sowohl bei der Finalisierung abgelaufener `access_end_date`-Konten als auch bei der DSGVO-Anonymisierung `clearForUser()` auf (`deleted_lead_approver_assignments` im Audit-Event).
  - `DeleteUserHandler`: ruft vor dem Loeschen `clearForUser()` auf.
  - `UpdateUserHandler`: ruft `clearForUser()` bei Rollenwechsel weg von `ROLE_CARRIER`/`ROLE_REGIONAL_LEAD` oder bei Traegerwechsel auf; bei `ROLE_REGIONAL_LEAD` mit geaendertem Einrichtungsumfang ruft es `clearForUserExceptFacilities($userId, $normalizedRegionalFacilityIds)` auf.
  - `AssignFacilityCarrierHandler` und `UpdateFacilitySettingsHandler`: rufen bei geaendertem `carrier_id` der Einrichtung `clearForFacility()` auf.
- **Audit-Aktionen (`SecurityAuditAction`):**
  - `FacilityLeadApprovalSettingsUpdated` (`'facility.lead_approval_settings_updated'`): `facility_id`, `lead_approval_required`, `approver_user_ids`, `previous_required`, `previous_approver_user_ids`.
  - `LeadRequestApproved` (`'lead_approval.request_approved'`) und `LeadRequestRejected` (`'lead_approval.request_rejected'`): `facility_id`, `request_type`, `request_id`, `requester_staff_id`, `requester_user_id`, `decision_reason`, `is_admin_override`, `emergency_fallback_active` (bei Schichtvorschlaegen zusaetzlich `proposal_type`).
- **Frontend & Tests:** CSP-konformer Vanilla-TS-Hinweishelfer `assets/facility/lead-approval-controls.ts` (eingebunden in `assets/app.ts`, ohne Inline-JS/Styles); zentrales Partial `templates/facility/_lead_approval_section.html.twig` im Sub-Tab `#freigabekette` von `templates/facility/settings.html.twig` (seit Phase 30D ohne doppelten `facility_lead_approval`-Seitenleisten-Eintrag in `AppShellNavigationBuilder` und ohne doppelten Button in `templates/facility/index.html.twig`; `lead_schedule_changes` fuer reine Lead-Approver ohne `schedule.edit` bleibt erhalten). Tests: `tests/Unit/Identity/DoctrineLeadApprovalPolicyTest.php`, `tests/Functional/Facility/LeadApprovalChainWorkflowTest.php`, `tests/Functional/Phase30DGovernanceAndQuotasWorkflowTest.php`, Erweiterung in `tests/Unit/Notifications/Domain/Mail/NotificationMailPolicyTest.php`.

### Phase 20-4: Personalmobilitaet (`staff_transfers`, `staff_secondments`) & Rollen-Aufstieg (`PromoteUserHandler`)

- **Multi-Plattform-Migration (`migrations/Version20261229120000.php`):** Idempotent (`hasTable`-Guards, inkl. `down()`) fuer MariaDB/MySQL (`InnoDB`, `utf8mb4_unicode_ci`) und SQLite:
  - `staff_transfers`: `id`, `carrier_id`, `source_facility_id`, `source_staff_id`, `target_facility_id`, `target_staff_id` (`VARCHAR(36)`), `effective_date` (`DATE`), `linked_user_id` (`VARCHAR(36) NULL`), `user_relinked_at` (`DATETIME NULL`), `note` (`VARCHAR(255) NULL`), `created_by_user_id` (`VARCHAR(36)`), `created_at` (`DATETIME`), `PRIMARY KEY (id)`. Indizes: `idx_staff_transfers_source (source_facility_id, source_staff_id)`, `idx_staff_transfers_target (target_facility_id, target_staff_id)`, `idx_staff_transfers_pending_relink (user_relinked_at, effective_date)`.
  - `staff_secondments`: `id`, `carrier_id`, `staff_id`, `source_facility_id`, `target_facility_id`, `target_area_id` (`VARCHAR(36) NULL`), `start_date`, `end_date` (`DATE`), `note` (`VARCHAR(255) NULL`), `created_by_user_id` (`VARCHAR(36)`), `created_at` (`DATETIME`), `cancelled_at` (`DATETIME NULL`), `cancelled_by_user_id` (`VARCHAR(36) NULL`), `PRIMARY KEY (id)`. Indizes: `idx_staff_secondments_source_range (source_facility_id, start_date, end_date)`, `idx_staff_secondments_target_range (target_facility_id, start_date, end_date)`, `idx_staff_secondments_staff_range (staff_id, start_date, end_date)`.
- **Entities, Ports & DI-Verdrahtung (`config/services.yaml`, Deptrac-konform):**
  - `StaffTransferEntity` / `DoctrineStaffTransferRepository` (`StaffTransferRepositoryInterface`) und `StaffSecondmentEntity` / `DoctrineStaffSecondmentRepository` (`StaffSecondmentRepositoryInterface`, `StaffSecondmentLookupInterface`).
  - `StaffUserTransferPortInterface` / `LinkedUserTransferSummary` -> `DoctrineStaffUserTransferAdapter` (`Identity`).
  - `DueStaffTransferRelinkProcessorInterface` -> `ApplyDueStaffTransferRelinksHandler` (`StaffManagement`).
- **Same-Carrier-Invarianten & RBAC-Isolation (`StaffMobilityPolicy`):**
  - Erfordert aktiven Akteur, `facility.carrierId !== null` und fuer Transfers/Abordnungen zwingend `sourceFacility.id != targetFacility.id` sowie `sourceFacility.carrierId == targetFacility.carrierId` (Cross-Carrier- und Standalone-Aktionen sind strikt verboten -> `StaffMobilityAccessDeniedException` / `HTTP 403`).
  - **`ROLE_CARRIER`:** eigener Traeger **und** `Permission::StaffEdit`.
  - **`ROLE_REGIONAL_LEAD`:** eigener Traeger **und** `RegionalLeadScopeLookupInterface::isFacilityAssigned()` fuer **beide** Einrichtungen (Quelle und Ziel; fehlende Zuweisung -> `HTTP 403`).
  - **`isSystemAdmin()`:** erlaubt zwischen Einrichtungen desselben Traegers. **`ROLE_LEITUNG`, `ROLE_PLANER`, `ROLE_MITARBEITER`:** strikt `HTTP 403`.
  - **`StaffMobilityController`:** CSRF-geschuetzte Endpunkte (`staff_transfer_<staffId>`, `staff_secondment_create_<staffId>`, `staff_secondment_cancel_<secondmentId>`), Zielbereichs-Validierung gegen die Ziel-Einrichtung.
- **Versetzung & verzoegertes Account-Relink (`TransferStaffMemberHandler`, `ApplyDueStaffTransferRelinksHandler`):**
  - Schliesst den Quell-Datensatz mit `exitDate = effectiveDate - 1 Tag` (inkl. bereits angelegter Folgejahre ueber `MultiYearWorkspaceCatalogInterface`), erstellt einen neuen Nachfolger-Datensatz ab `effectiveDate` in der Ziel-Einrichtung (optional mit `carryoverLeaveDays`, `overtimeCarryoverMinutes`, `azvDays`, `regenerationDays`; leert alte `secondaryAreaIds` und `inactivePeriods`).
  - Verweigert doppelte Versetzungen desselben `sourceStaffId`, Stichtage `<= entryDate` oder `> exitDate` sowie aktive Abordnungen am/nach dem Stichtag.
  - Wenn `EntityManagerInterface` injiziert ist, laeuft die gesamte Versetzung atomar in `wrapInTransaction()`.
  - `DoctrineStaffUserTransferAdapter::relinkUserToTransferredStaff()` prueft `isFacilityScoped()`, erhaelt E-Mail, `isFictionalEmail`, Passwort, TOTP, Recovery-Codes, Passkeys, Avatar, Theme, bevorzugten Arbeitsort, Kiosk-PIN, `permissionGroup` und `delegatedPermissions` und setzt `allowedAreaIds` auf `[]`.
  - Bei zukuenftigem `effectiveDate > today` wird das Relink vorgemerkt (`user_relinked_at IS NULL`) und von `ProcessAccountRetentionHandler` (bei `!$command->dryRun`) ueber `DueStaffTransferRelinkProcessorInterface::processDueRelinks($now)` automatisch am/ab Stichtag nachgezogen.
- **Doppelbuchungs-Schutz & Fail-Closed-Maskierung (`ShiftPlanning`, `Reporting`):**
  - `CreateStaffSecondmentHandler`: verbietet inaktive Mitarbeitende, Daten ausserhalb `entryDate`/`exitDate`, `start_date > end_date` sowie ueberschneidende aktive Abordnungen (`hasOverlappingActiveSecondment()`). `CancelStaffSecondmentHandler` prueft `assertCanManageBetween()` und erlaubt Stornierung oder Verkuerzung (`start_date <= shorten_to < end_date`).
  - `SaveWeekScheduleHandler`: erzwingt serverseitig `assertNoShiftOnSecondedOutDays()` (keine Arbeitsbloecke/Ist-Bloecke/Gleitzeittage an abgeordneten Tagen in der Quelle) und `assertNoEntriesOutsideSecondmentRange()` (keine Schichten, Notizen oder Tagesereignisse ausserhalb des Abordnungszeitraums im Ziel).
  - `FillRemainingWeekScheduleHandler`: fuegt ausgehende Abordnungen fuer den Solver seit Phase 29C (`S3-07`) als `InactivePeriodType::Deaktiviert` ein (ersetzt `Elternzeit`, verhindert automatische Doppelbuchung) und fixiert eingehende Aushilfe-Zeilen als `PlanningCellState::Pinned`, sodass sie in der Besetzung zaehlen, ohne veraendert zu werden. `GenerateAutoScheduleDraftHandler` und `WeekScheduleCalculatorService` nutzen dieselbe `Deaktiviert`-Maskierung; `PreviewWeekScheduleHandler` akzeptiert eingehende Aushilfe-Zeilen (`HTTP 200`). Details zu Transaktionen, `uniq_staff_transfers_source_staff` (`Version20270108100000.php`), Konflikt-Guards, Ziel-Schichtbereinigung und Antragsbereinigung siehe Abschnitt 22 (`Phase 29C`).
  - `WeekScheduleCalculatorService`, `SimpleScheduleViewBuilder` und `BuildWeeklySchedulePdfHandler`: ausgehende Abordnungstage erscheinen fuer `ROLE_MITARBEITER` sowie in `Schlicht (Aushang)` / `PDF (Simple)` fail-closed als `Abwesend` (ohne Zielname); Tage ausserhalb des Abordnungszeitraums erscheinen als leer (`-`) bzw. im Normal-Modus als `Ausserhalb Abordnung`; die Quell-Einrichtung wird vor `ROLE_MITARBEITER` verborgen.
- **Rollen-Aufstieg & automatische Bereinigung (`PromoteUserHandler`, `POST /accounts/{id}/promote`):**
  - CSRF `identity_user_promote_<userId>`. Zulaessige Zielrollen: `[UserRole::Leitung, UserRole::RegionalLead, UserRole::Carrier]`.
  - Guards: kein anonymisiertes Konto, keine Selbst-Hochstufung, `Permission::AccountManageLeitung`, `UserManagementPolicy::canManageUser()`, `canManageTargetRole()`, `targetRole->rank() > currentRole->rank()` sowie `assertCanModifyUser()`.
  - Same-Carrier-Invariante bei Einrichtungswechsel sowie beim Aufstieg zu `ROLE_REGIONAL_LEAD` (min. 1 Einrichtung desselben Traegers) oder `ROLE_CARRIER` (`ROLE_CARRIER`-Akteur bleibt auf eigenen `carrierId` fixiert).
  - `staff_link_mode`: `'keep'` ist nur bei `ROLE_LEITUNG` in derselben Einrichtung zulaessig; `'detach'` (und automatisch bei `RegionalLead`/`Carrier`) loest `linkedStaffId` ohne Datenverlust.
  - `UserEntity::assignRoleAndScope()` erhaelt Login, `isFictionalEmail`, Passwort, TOTP, Recovery-Codes, Passkeys, Avatar, Theme, Arbeitsort und Kiosk-PIN und leert veraltete `allowedAreaIds`, inkompatible `permissionGroup` und unzulaessige `delegatedPermissions`. Bei `RegionalLead` ersetzt `regionalLeadScopeManager->replaceAssignedFacilities()` den Scope und `leadApproverManager?->clearForUserExceptFacilities()` bereinigt entzogene Einrichtungen; bei anderen Zielrollen ruft der Handler `clearAssignedFacilities()` sowie (ausser bei unveraendertem `Carrier`-Scope) `leadApproverManager?->clearForUser()` auf.
- **Audit-Aktionen (`SecurityAuditAction`):**
  - `StaffTransferred` (`'staff.transferred'`): bei sofortiger Versetzung inkl. `carrier_id`, `source_*`, `target_*`, `effective_date`, `source_exit_date`, `linked_user_id`, `user_relinked_immediately`, `user_relink_deferred` und Start-Uebertraegen; bei verzoegertem Relink durch `ApplyDueStaffTransferRelinksHandler` zusaetzlich mit `phase: 'user_relinked'`.
  - `StaffSecondmentCreated` (`'staff.secondment_created'`): `carrier_id`, `staff_id`, `source_facility_*`, `target_facility_*`, `target_area_id`, `start_date`, `end_date`.
  - `StaffSecondmentCancelled` (`'staff.secondment_cancelled'`): `mode` (`'shortened'` oder `'cancelled'`), `staff_id`, `source_facility_id`, `target_facility_id` und bisherige/neue Datumsangaben.
  - `UserPromoted` (`'user.promoted'`): `email`, `previous_role`, `new_role`, `previous_facility_id`, `new_facility_id`, `carrier_id`, `previous_linked_staff_id`, `new_linked_staff_id`, `staff_link_preserved`, `regional_facility_ids`, `mfa_and_passkeys_preserved: true`.
- **Frontend & Tests:** CSP-konforme Vanilla-TS-Module `assets/staff/staff-mobility.ts` (filtert Zielbereiche live nach Ziel-Einrichtung) und `assets/identity/account-promote.ts` (blendet Sektionen je Zielrolle ein/aus, erzwingt `detach` bei Einrichtungswechsel, filtert Regional-Checklisten nach Traeger; 0 `innerHTML`, 0 Inline-JS/Styles). Tests: `tests/Unit/StaffManagement/StaffMobilityPolicyTest.php`, `tests/Unit/Identity/PromoteUserHandlerTest.php`, `tests/Functional/StaffManagement/StaffMobilityAndPromotionWorkflowTest.php`.
- **Firewalls:**
  - `deploy` (`^/deploy`): bewusst `security: false`, vollstaendig isoliert von `app_user` und Sessions, damit Post-Deploy-Migrationen auch bei ausstehenden Schema-Aenderungen an `app_user` funktionieren (Token-gesichert via `DeployTokenPolicy`).
  - `cron` (`^/cron/`): bewusst `security: false` (stateless), vollstaendig getrennt von Browser-Sessions und CSRF, fuer externe Cron-Dienste wie `cron-job.org` (z. B. `POST /cron/account-retention`). Gesichert ueber eigenes `APP_CRON_TOKEN` (`CronTokenPolicy`, mind. 32 Zeichen, fail-closed mit `HTTP 503` bei fehlender Konfiguration, ausschliesslich per HTTP-Header `Authorization: Bearer <token>` oder `X-Cron-Token` - Query-String-Tokens werden explizit ignoriert/abgelehnt) sowie dedizierten `CacheCronRateLimiter` (max. 10 Fehlversuche / 15 Min. pro IP -> `HTTP 429`).
  - `main`: `form_login` mit CSRF, `ActiveUserChecker` (blockiert deaktivierte, anonymisierte und ueber `access_end_date` abgelaufene Konten), CSRF-geschuetzter `POST /logout`, Default-Access `IS_AUTHENTICATED_FULLY` fuer `^/` mit expliziter `PUBLIC_ACCESS`-Whitelist fuer `/setup`, `/login`, `/login/passkey/*`, `/forgot-password`, `/reset-password/*`, `/account/email-confirm/*` und die oeffentlichen Kiosk-Einstiegsrouten.

### Kontenlebenszyklus, Sofort-Sperre (Read-Only) & Cron-Aufbewahrung

- **Pure Domain Policy (`App\Identity\Domain\AccountLifecyclePolicy`):**
  - Bewertet rein lesend gegen `ClockInterface::now()`, ob ein Konto effektiv aktiv ist (`isActive === true`, `deactivatedAt === null`, `anonymizedAt === null`, und `accessEndDate === null || today <= accessEndDate`). Am letzten Arbeitstag (`today === accessEndDate`) bleibt das Konto aktiv; ab dem Folgetag (`today > accessEndDate`) greift sofort die Sperre.
  - Berechnet schaltjahrsichere Aufbewahrungs-Loeschdaten (`8` / `10` Jahre, `1..30` Jahre zulaessig; z. B. `2024-02-29` + 10 Jahre -> `2034-02-28`) und verweigert die Anonymisierung aktiver Konten sowie saemtlicher `ROLE_SUPER_ADMIN`-Konten strikt.
- **Lueckenlose Durchsetzung ohne Hintergrund-Schreibzugriffe:**
  - `ActiveUserChecker` (Login & `WebAuthnPasskeyService`), `ActiveAccountEnforcementSubscriber` (`KernelEvents::REQUEST`, Prioritaet `7`, sofortige Session-Invalidierung inkl. Kiosk-Origin-Rueckleitung ohne DB-Schreibzugriff), `KioskController` (blendet abgelaufene Karten aus und lehnt PIN-/Passwort-Logins ohne DB-Mutation ab), `PasswordResetService` (ueberspringt stumm), `DoctrineMailRecipientLookup` / `DoctrineFacilityNotificationRecipientLookup` (keine Mails an gesperrte/abgelaufene Konten) sowie alle Security-Voter pruefen einheitlich `UserEntity::isEffectivelyActive($now)`.
- **Professionelle Cron-Verarbeitung (`ProcessAccountRetentionHandler`):**
  - Kein "Poor-Man's-Cron" in regulaeren Benutzer-Requests. Laeuft ausschliesslich ueber `POST /cron/account-retention` (`CronRetentionController`), CLI `app:identity:process-retention` (`--dry-run` unterstuetzt) oder manuellen Superadmin-Ausloeser unter `POST /admin/system/account-retention/run`.
  - Schritt A finalisiert abgelaufene `access_end_date`-Konten (`isActive = false`, `deactivatedAt = now`, Standard-`scheduledDeletionAt` +10 Jahre). Schritt B anonymisiert faellige Nicht-Superadmin-Konten (`deleted-<uuid>@anonymized.invalid`, `"Geloeschtes Konto"`, unbrauchbarer Passwort-Hash, Loeschung aller Passkeys, TOTP-Secrets, Recovery-Codes, Reset-Tokens, Kiosk-PINs/Enrollments und Avatare) unter Erhalt aller DB-Fremdschluessel fuer historische Berichte und Audit-Logs.
- **Administrative E-Mail-Aenderung (`UpdateUserHandler` + `UserManagementPolicy::canChangeUserEmail()`):**
  - Ausschliesslich fuer `ROLE_ADMIN` und `ROLE_SUPER_ADMIN` im jeweiligen Rollen-Scope (`Admin` kann niemals `SuperAdmin` bearbeiten). Erhaelt die interne UUID, sodass TOTP, Recovery-Codes und WebAuthn-Passkeys nahtlos weiterfunktionieren, verwirft eine eventuell offene Selbstservice-Anfrage (`clearPendingEmailChange()`) und schreibt ein unveraenderliches Audit-Log-Ereignis (`user.email_changed_by_admin`).

---

## 2. Pflicht-MFA (TOTP RFC 6238, Recovery-Codes & WebAuthn-Passkeys)

- **Durchsetzung (`MfaEnforcementPolicy` + `MfaEnforcementSubscriber` + `MfaSessionState`):**
  - `ROLE_SUPER_ADMIN` und `ROLE_ADMIN` unterliegen der MFA-Pflicht: Ohne eingerichteten zweiten Faktor erfolgt eine Zwangsweiterleitung auf `/account/security`; bei aktiviertem MFA wird nach Passwort-Login die Sitzung bis zur erfolgreichen Pruefung auf `/mfa/verify` gesperrt.
- **TOTP nach RFC 6238 (`TotpService`):**
  - Konfigurierbar ueber `/admin/security-settings` (`SystemSecuritySettingsEntity`): Algorithmus (`sha1`, `sha256`, `sha512`), Ziffern (`6` oder `8`), Periode (Standard `30s`).
  - QR-Code-Auslieferung serverseitig ueber `chillerlan/php-qrcode` unter `GET /account/security/totp/qr` (keine externen QR-Dienste, keine Inline-Data-URIs noetig).
  - TOTP-Secrets liegen AES-256-GCM-verschluesselt in `app_user`.
- **Wiederherstellungscodes (`RecoveryCodeGenerator`):** 8 Einmal-Codes, gehasht gespeichert; jeder verwendete Code wird sofort entwertet.
- **WebAuthn-Passkeys (`WebAuthnPasskeyService` auf Basis von `web-auth/webauthn-lib`):**
  - Unterstuetzt passwortlosen Login (`/login/passkey/*`), MFA-Bestaetigung (`/mfa/passkey/*`) und Step-Up (`/admin/system/step-up/passkey/*`).
  - Relying-Party-ID wird ueber `WEBAUTHN_RP_ID` konfiguriert; Sign-Count und Credential-ID-Hash werden in `user_passkeys` geprueft.

---

## 3. Kiosk-PIN-Session-Isolation (`KioskSessionRestrictionSubscriber`)

Der Kiosk-Modus fuer geteilte Einrichtungs-Geraete trennt schnelle Stempel-Logins strikt von normalen Arbeitsplatz-Sitzungen:

- **Geraetebindung:** `KioskDeviceCookieManager` bindet gemerkte Karten ueber ein HttpOnly-Geraete-Cookie (gespeichert als SHA-256-Hash `device_token_hash` in `kiosk_device_enrollments`).
- **PIN- & Merkdauer-Regeln:** `KioskPinPolicy` erzwingt **4 bis 12 Ziffern** (`0-9`), gehasht mit dem Symfony Password Hasher. `KioskRetentionPolicy` erlaubt **1 bis 3650 Tage** oder **unbegrenzt** (Standard `30 Tage`, konfigurierbar am Traeger).
- **Session-Isolation (`KioskSessionRestrictionSubscriber`, Prioritaet 7 auf `KernelEvents::REQUEST`):**
  - Bei erfolgreichem PIN-Login setzt das System `KioskSessionKeys::PUNCH_ONLY_FACILITY_ID` in der Session.
  - Solange dieser Marker aktiv ist, sind **ausschliesslich** `GET|POST /kiosk/{facilityId}/punch`, `GET /kiosk/{facilityId}/session/idle-status`, `POST /kiosk/{facilityId}/session/keepalive`, `POST /kiosk/{facilityId}/logout`, `POST /logout`, `GET /kiosk/{facilityId}/avatar/{userId}`, `GET /kiosk/{facilityId}/manifest.webmanifest`, `GET /kiosk/{facilityId}/sw.js`, `GET /impressum` und `GET /datenschutz` erlaubt (sowie Weiterleitung von `/` nach `/kiosk/{facilityId}/punch`).
  - Jeder Zugriff auf eine andere Route - einschliesslich der normalen Idle-Endpunkte `/session/idle-status` und `/session/keepalive` - wird strikt mit **`HTTP 403 Forbidden`** (fuer die Idle-Endpunkte als `JsonResponse` mit `Cache-Control: no-store, private`) geblockt.
  - Der Kiosk-Idle-Timeout ist nicht mehr hartcodiert auf `120` Sekunden festgelegt, sondern wird dynamisch ueber `IdleTimeoutPolicy::resolveEffectiveKioskTimeout()` aus dem optionalen Einrichtungs-Override (`facility.kiosk_idle_timeout_seconds_override`) und dem globalen Kiosk-Standard (`system_security_settings.kiosk_idle_timeout_default_seconds`, Default **`60` s**) aufgelost und in `IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT` (`_kiosk_idle_expires_at`, mit Fallback auf den Legacy-Key `KioskSessionKeys::LAST_ACTIVITY_AT`) gespeichert. Bei Ablauf wird das Security-Token geleert, die Session invalidiert und auf `/kiosk/{facilityId}?reason=timeout` umgeleitet (bzw. bei JSON-/Idle-Anfragen `HTTP 401` mit `redirectUrl` zurueckgeliefert).
  - `GET /kiosk/{facilityId}/session/idle-status` und `POST /kiosk/{facilityId}/session/keepalive` verlaengern die Session im Subscriber bewusst **nicht** selbst; `kioskStatus` liest nur den Ablaufstand und `kioskKeepalive` prueft CSRF (`kiosk_session_keepalive_<facilityId>`) sowie Nicht-Ablauf, bevor beide Keys (`LAST_ACTIVITY_AT` und `_kiosk_idle_expires_at`) aktualisiert werden.
- **Kiosk-Origin-Logout-Redirect (`KioskLogoutRedirectSubscriber` & Kiosk-Resilienz):**
  - Sowohl `KioskController::pinLogin()` als auch `KioskController::passwordLogin()` setzen `KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID` direkt nach `$this->security->login(...)` in der frisch migrierten Session (bleibt auch ueber `/kiosk/{facilityId}/pin-setup` und `/mfa/verify` hinweg erhalten).
  - **`KioskController::pinSetup()` Hard-Firewall-Haertung (Phase 28A):** Nach erfolgreicher Aktivierung einer Kiosk-PIN (bzw. Wiederverwendung einer bestehenden PIN) im Rahmen von `POST /kiosk/{facilityId}/pin-setup` versetzt der Controller die bestehende Sitzung vor der Weiterleitung auf `app_kiosk_punch` explizit in den isolierten Kiosk-PIN-Modus: `NORMAL_EXPIRES_AT` wird entfernt, und `KioskSessionKeys::PUNCH_ONLY_FACILITY_ID`, `KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID`, `KioskSessionKeys::LAST_ACTIVITY_AT` sowie `IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT` (berechnet ueber `IdleTimeoutPolicy::resolveEffectiveKioskTimeout()` mit `IdleTimeoutClockInterface::nowTimestamp()`) werden gesetzt. Damit entsteht nach dem Passwort-Login-zu-PIN-Setup kein unisolierter Uebergangszustand, in dem der Benutzer im Stempeluhr-Bildschirm noch normale App-Rechte behielte.
  - `KioskLogoutRedirectSubscriber` bindet zwei Listener explizit direkt an den Firewall-Dispatcher `security.event_dispatcher.main`:
    1. `#[AsEventListener(event: LogoutEvent::class, priority: 128, dispatcher: 'security.event_dispatcher.main')]` liest `ORIGIN_KIOSK_FACILITY_ID` (Fallback: `PUNCH_ONLY_FACILITY_ID`) strikt vor `DefaultLogoutListener` (Prioritaet `64`) und `SessionLogoutListener` (Prioritaet `0`) aus und setzt `RedirectResponse('/kiosk/{facilityId}')`.
    2. `#[AsEventListener(event: LoginSuccessEvent::class, priority: 30, dispatcher: 'security.event_dispatcher.main')]` bereinigt vor der Session-Migration alle alten Kiosk-Session-Keys (`ORIGIN_KIOSK_FACILITY_ID`, `PUNCH_ONLY_FACILITY_ID`, `LAST_ACTIVITY_AT`, `IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT`), sodass normale `/login`- und Passkey-Anmeldungen niemals eine veraltete Kiosk-Herkunft uebernehmen (Kiosk-Logins schreiben ihre frischen Keys unmittelbar nach `$this->security->login(...)`).
  - `POST /kiosk/{facilityId}/logout` ist als `PUBLIC_ACCESS` konfiguriert und beendet in `KioskController::logout()` jede aktive Kiosk-Sitzung sicher mit `303 See Other` zurueck auf `/kiosk/{facilityId}` - selbst bei abgelaufenem CSRF-Token, abgelaufenem Kiosk-Idle-Timeout oder bereits abgelaufener Sitzung (kein HTTP 400, kein Redirect auf `/login`).
  - Zusaetzlich faengt `KioskSessionRestrictionSubscriber::onKernelException()` (`KernelEvents::EXCEPTION`, Prioritaet `5` vor Symfonys `ExceptionListener` mit Prioritaet `1`) unauthentifizierte `AccessDeniedException`s auf `/kiosk/{facilityId}/(punch|pin-setup|logout|session/idle-status|session/keepalive)` ab: fuer die beiden Idle-Endpunkte bzw. JSON-Requests liefert er `HTTP 401` mit `redirectUrl: /kiosk/{facilityId}?reason=timeout`, fuer HTML-Navigationsrouten leitet er direkt mit `303 See Other` nach `/kiosk/{facilityId}` weiter. Ebenso beruecksichtigen `SessionIdleTimeoutSubscriber`, `SessionIdleTimeoutController` und `MfaVerifyController` vor einer Session-Invalidierung eine vorhandene `ORIGIN_KIOSK_FACILITY_ID` (Timeout-Redirect auf `/kiosk/{facilityId}?reason=timeout`).
  - `config/packages/security.yaml` sichert `^/kiosk/[0-9a-f-]+/(punch|pin-setup|session/idle-status|session/keepalive)$` mit `IS_AUTHENTICATED_FULLY`; `MfaEnforcementSubscriber` erlaubt die beiden Kiosk-Idle-Endpunkte im Kiosk-PIN-Modus sowie `/session/idle-status` und `/session/keepalive` waehrend MFA-Challenge und Pflicht-Setup.
- **Datenschutzsicherer `/kiosk`-Einstieg & Kiosk-PWA:**
  - `GET/POST /kiosk` (`PUBLIC_ACCESS`) veroeffentlicht keine Mandantenliste: Auto-Redirect nur bei aktivem eigenem Geraete-Cookie (`findActiveFacilityIdsForDevice`) oder bereits authentifiziertem Einrichtungs-Konto, sonst neutrale Code-Suche ueber `facility.kiosk_code`.
  - Der dynamische Service Worker (`/kiosk/{facilityId}/sw.js`, Header `Service-Worker-Allowed: /kiosk/{facilityId}`) speichert keinerlei authentifizierte Antworten oder Stempeldaten in Cache Storage (strikt network-only mit minimaler Offline-Hinweisseite bei GET-Navigationsfehlern).
- **Rate-Limiting:** `CacheKioskPinRateLimiter` bremst Brute-Force-Versuche auf Kiosk-PINs aus.

---

## 4. Strikte CSP, Security-Header, Idle-Timeout & Rate-Limiter

### `SecurityHeadersPolicy` & `SecurityHeadersSubscriber`

Jede HTTP-Antwort erhaelt automatische Schutz-Header:

- **Basis-Header (immer):**
  - `X-Content-Type-Options: nosniff`
  - `X-Frame-Options: DENY`
  - `Referrer-Policy: strict-origin-when-cross-origin`
  - `Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()`
- **Content-Security-Policy (Produktion & Test):**
  - `default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; manifest-src 'self'; worker-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'` (in `prod` ueber HTTPS zusaetzlich `upgrade-insecure-requests`).
  - `manifest-src 'self'` und `worker-src 'self'` ermoeglichen die installierbare Kiosk-PWA ausschliesslich von der eigenen Origin - ohne jede Aufweichung von `script-src` oder `style-src`.
  - Kein `'unsafe-inline'`, kein `'unsafe-eval'`.
  - In `dev` werden zusaetzlich `http://localhost:5173` / `ws://localhost:5173` fuer Vite HMR freigegeben; Symfony Profiler-Pfade (`/_profiler`, `/_wdt`) bleiben im Dev-Modus ausgenommen.
- **HSTS:** In `prod` bei HTTPS `Strict-Transport-Security: max-age=31536000; includeSubDomains`.
- **Datenschutz-Cache:** Authentifizierte Antworten erhalten `Cache-Control: no-store, private` und `Pragma: no-cache` (ausgenommen Dateidownloads und privat gecachte Profilbilder ausserhalb des Kiosk), sodass der Browser-Zurueck-Button auf geteilten Kita-PCs keine fremden Personaldaten zeigt. Seit Phase 29A (`S1-09`) setzen saemtliche `/kiosk`- und `/kiosk/*`-Antworten (ausgenommen `manifest.webmanifest`) inklusive `GET /kiosk/{facilityId}` und `GET /kiosk/{facilityId}/avatar/{userId}` bedingungslos `Cache-Control: no-store, private` und `Pragma: no-cache`.

### Gehaertete serverseitige PDF-Erzeugung (`DompdfDocumentRenderer`, Meilenstein 14H)

Die serverseitige PDF-Auslieferung der vier Berichte (`/facilities/{facilityId}/reports/.../pdf`) laeuft vollstaendig lokal ueber `dompdf/dompdf` ohne externe APIs oder Drittserver und ist durch mehrere Schutzschichten gehaertet:

- **Harte Dompdf-Sandbox-Optionen (`DompdfDocumentRenderer::createHardenedOptions()`):**
  - `isRemoteEnabled = false` (blockiert SSRF sowie saemtliche externen HTTP-/HTTPS-Bild-, CSS- oder Font-Abrufe).
  - `isPhpEnabled = false` (blockiert eingebettetes `<script type="text/php">` vollstaendig).
  - `isJavascriptEnabled = false` (keine PDF-JavaScript-Ausfuehrung im PDF-Viewer).
  - `isHtml5ParserEnabled = true` und lokales `defaultFont = 'DejaVu Sans'` (UTF-8-Umlaute ohne externe Ressourcen).
  - `chroot` strikt auf `%kernel.project_dir%` begrenzt; `tempDir` und `fontCache` liegen isoliert unter `%kernel.cache_dir%/dompdf` (automatisch pro ParaTest-Worker unter `var/cache/test_w<token>/dompdf` getrennt).
- **100 % CSP-konforme Template-Architektur:** Die vier PDF-Twig-Templates unter `templates/reporting/pdf/*.html.twig` nutzen ausschliesslich Standard-Auto-Escaping und enthalten keinerlei `<style>`-Tags, keine Inline-`style="..."`-Attribute, keine `<script>`-Tags, keine Event-Handler und kein `|raw` (`SecurityHardeningTest` prueft alle Templates automatisch). Das statische CSS-2.1-Stylesheet (`src/Reporting/Infrastructure/Pdf/pdf-document.css`) wird erst serverseitig in `DompdfDocumentRenderer::assembleHtmlDocument()` unmittelbar vor `$dompdf->loadHtml(...)` in das interne HTML-Wrapper-Dokument eingebettet.
- **Sichere Download-Header & Dateinamen-Bereinigung:** `DompdfDocumentRenderer::sanitizeFilename()` konvertiert deutsche Umlaute, entfernt Pfadtrennzeichen (`..`, `/`, `\`) und Steuerzeichen, erzwingt reines ASCII `[A-Za-z0-9._-]+\.pdf`. Jede PDF-Antwort setzt verbindlich `Content-Type: application/pdf`, `Content-Disposition: attachment; filename="..."`, `Cache-Control: no-store, private`, `Pragma: no-cache` und `X-Content-Type-Options: nosniff`.
- **RBAC- & DSGVO-Durchsetzung:** Alle PDF-Routen nutzen exakt die bestehenden Symfony Security Voter, `ReportingAccessPolicy`, `linkedStaffId`-Pruefungen und Handler. Fuer `ROLE_MITARBEITER` sind fremde Zeiterfassungen/Einzelplaene und die Jahreszusammenfassung strikt mit `HTTP 403` gesperrt; der Bereichsplan-PDF-Export liefert bei `employeesCanViewTeamSchedule = false` zwingend `HTTP 403` und bei `true` ausschliesslich freigegebene Wochen mit vollstaendiger DSGVO-Kolleginnen-Maskierung (Kurznamen, neutrales `"Abwesend"`, keine Krankheitskuerzel oder privaten Notizen).
- **Verbindliche Entwurfs-Sperre im Wochenplan-PDF (`M1`, Phase 28A):** `ReportingAccessPolicy::canViewDraftWeeklySchedulePdf()` prueft `canAccessFacility()` (nicht bloss `canAccessPersonalHomeFacility()`), schliesst `UserRole::Mitarbeiter` kategorisch aus und verlangt `Permission::ScheduleEdit` oder `Permission::ScheduleViewSensitive`. Sowohl `ReportingController::weeklySchedulePdf()` als auch `BuildWeeklySchedulePdfHandler::handle()` erzwingen `SOURCE_PUBLISHED`, sobald `canViewDraftWeeklySchedulePdf()` `false` liefert - unabhaengig von manipulierten Query-Parametern (`?source=draft`). Dadurch koennen Akteure im Personal-Home-Only-Scope (z. B. versetzte oder abgeordnete Mitarbeitende/Planer ohne globale Einrichtungs-Bearbeitungsrechte) ausschliesslich den freigegebenen Stand ihres eigenen Wochenplans als PDF abrufen (`ScheduleController` und `templates/schedule/_schedule_personal_view.html.twig` blenden den Button bzw. setzen `source=published` entsprechend).
- **Berechtigungsgesteuerte Dashboard-Schnellstart-CTAs (`M2`, Phase 28A):** `BuildFacilityDashboardHandler::buildQuickStart()` prueft fuer jeden der vier Onboarding-Schritte explizit die erforderliche Zielberechtigung (`FacilityManageSettings` fuer Bereiche, `StaffViewPlanningData` bzw. `StaffCreate` fuer Mitarbeitende, `ScheduleEdit` oder `ScheduleViewSensitive` fuer Besetzungsregeln, `ScheduleViewPublic` fuer den Wochenplan). `DashboardQuickStartStepView::$routeName` und `$ctaLabel` sind nullable (`?string`); fehlt die Berechtigung, bleiben beide `null`, und `templates/reporting/dashboard.html.twig` rendert den Schritt informativ ohne anklickbaren CTA-Link (und vergibt die `btn-primary`-Hervorhebung erst an den ersten offenen Schritt mit sichtbarem CTA). So werden `403`-Links fuer eingeschraenkte Rollen vermieden.

### Serverseitiger Idle-Timeout (Phase 17A), Login-CSRF-Resilienz & Rate-Limiter

- **Architektur & Contracts (`src/Contracts/Security/`, Deptrac-konform):**
  - `IdleTimeoutClockInterface` (`nowTimestamp(): int`): kapselt die Systemzeit fuer den gesamten Timeout-Mechanismus. In Produktion auf `App\SharedKernel\Infrastructure\SystemIdleTimeoutClock` (`time()`) gebunden; in Tests in `config/services.yaml` (`when@test`) auf `App\Tests\Support\MutableIdleTimeoutClock` umgebogen, sodass exakte Grenz- und Ablaufzeitpunkte deterministisch ohne `sleep()` geprueft werden.
  - `IdleTimeoutSessionKeys`: zentrale Session-Schluessel `NORMAL_EXPIRES_AT` (`_identity.idle_expires_at`) und `KIOSK_EXPIRES_AT` (`_kiosk_idle_expires_at`) - beide speichern absolute Unix-Ablaufzeitpunkte (Serverzeit in Sekunden).
  - `IdleTimeoutPolicy`: reine Domain-Policy mit festen Systemgrenzen und Defaults:
    - `MIN_ALLOWED_BOUND = 30`, `MAX_MIN_BOUND = 1800`, `MAX_ALLOWED_BOUND = 14400`
    - `WARNING_MIN_SECONDS = 5`, `WARNING_MAX_SECONDS = 300`
    - Defaults: `DEFAULT_MIN_SECONDS = 30`, `DEFAULT_MAX_SECONDS = 1800` (`30 min`), `DEFAULT_NORMAL_TIMEOUT_SECONDS = 900` (`15 min`), `DEFAULT_KIOSK_TIMEOUT_SECONDS = 60` (`60 s`), `DEFAULT_WARNING_SECONDS = 30` (`30 s`)
    - Validierung beim Speichern: `assertValidGlobalSettings()`, `assertValidUserTimeoutPreference()`, `assertValidUserWarningPreference()`, `assertValidFacilityKioskTimeoutOverride()`.
    - **Dynamisches Laufzeit-Clamping (`[min, max]` & `Y <= floor(timeout / 2)`):** `clampTimeout($value, $min, $max)` begrenzt gespeicherte Benutzer- und Kiosk-Overrides dynamisch auf die aktuellen Systemgrenzen (`$min > $max` wird sicher auf `$max = $min` normalisiert). `clampWarning($warningSeconds, $effectiveTimeoutSeconds)` begrenzt die Vorwarnzeit `Y` zusaetzlich auf `[5, min(300, max(5, intdiv($effectiveTimeoutSeconds, 2)))]`, sodass der Warndialog auch bei kurzen Timeouts (z. B. `30 s` -> max. `15 s` Warnung) niemals sofort nach dem Login erscheint.
  - `SystemIdleTimeoutSettingsProviderInterface` (`DoctrineSystemIdleTimeoutSettingsProvider`), `IdleTimeoutContextProviderInterface` (`SessionIdleTimeoutContextProvider`), `IdleTimeoutSettingsDto`, `IdleTimeoutViewContext` sowie die Twig-Extension `IdleTimeoutExtension` (`idle_timeout_context()`).
- **Persistenz (`migrations/Version20261223234500.php`, MariaDB/MySQL & SQLite):**
  - `system_security_settings`: `idle_timeout_min_seconds` (DEFAULT `30`), `idle_timeout_max_seconds` (DEFAULT `1800`), `idle_timeout_default_seconds` (DEFAULT `900`), `kiosk_idle_timeout_default_seconds` (DEFAULT `60`), `idle_warning_default_seconds` (DEFAULT `30`).
  - `app_user`: nullable `idle_timeout_seconds`, nullable `idle_warning_seconds` (bei Konten-Anonymisierung auf `null` zurueckgesetzt; Aenderung ueber `POST /account/security/session-timeout` protokolliert `SecurityAuditAction::IdleTimeoutPreferencesUpdated` = `'account.idle_timeout_preferences_updated'`).
  - `facility`: nullable `kiosk_idle_timeout_seconds_override` (weitergegeben in `FacilitySummary`).
- **Serverseitige Durchsetzung (`SessionIdleTimeoutSubscriber`):**
  - `LoginSuccessEvent` (Prioritaet `15`): initialisiert `_identity.idle_expires_at = now + effectiveTimeout`.
  - `KernelEvents::REQUEST` (Prioritaet `6`): prueft bei authentifizierten Nicht-Kiosk-Sitzungen `_identity.idle_expires_at` gegen `IdleTimeoutClockInterface::nowTimestamp()`. Ist `now >= expiresAt`, wird das Token geleert, die Session invalidiert und auf `/login?reason=timeout` (bzw. bei gesetzter `ORIGIN_KIOSK_FACILITY_ID` auf `/kiosk/{facilityId}?reason=timeout`) umgeleitet; JSON-Requests und die beiden Idle-Endpunkte erhalten `HTTP 401` (`Cache-Control: no-store, private`). Bei regulaeren Requests wird der Ablaufzeitpunkt verlaengert; fuer `/session/idle-status` und `/session/keepalive` **nicht** (diese verwalten den Ablauf explizit im Controller).
  - `KernelEvents::EXCEPTION` (Prioritaet `5`): wandelt unauthentifizierte `AccessDeniedException`s auf `/session/idle-status` und `/session/keepalive` in `HTTP 401` JSON mit `redirectUrl: /login?reason=timeout` um.
- **Non-extending Status vs. CSRF-geschuetzter Keepalive (`SessionIdleTimeoutController`):**
  - `GET /session/idle-status` (`app_session_idle_status`) & `GET /kiosk/{facilityId}/session/idle-status` (`app_kiosk_session_idle_status`): lesen ausschliesslich den bestehenden Ablaufzeitpunkt (initialisieren ihn nur, falls in der Session noch nicht gesetzt), **verlaengern niemals** eine aktive Sitzung, invalidieren abgelaufene Sitzungen sofort mit `HTTP 401` und setzen `Cache-Control: no-store, private`.
  - `POST /session/keepalive` (`app_session_keepalive`) & `POST /kiosk/{facilityId}/session/keepalive` (`app_kiosk_session_keepalive`): pruefen strikt das CSRF-Token (`session_keepalive` bzw. `kiosk_session_keepalive_<facilityId>`, akzeptiert via `X-CSRF-Token`-Header, Formularfeld `_token` oder JSON `_token` -> `HTTP 403` bei Fehler), pruefen **zuerst** ob `now >= storedExpiresAt` (keine Wiederbelebung abgelaufener Sitzungen -> `HTTP 401` + Invalidierung) und verlaengern erst dann um `effectiveTimeout` (im Kiosk inklusive `KioskSessionKeys::LAST_ACTIVITY_AT`).
  - **Strikte Scope-Trennung (Kiosk Hard Firewall):** Normale Endpunkte antworten im Kiosk-PIN-Modus mit `HTTP 403`; Kiosk-Endpunkte antworten bei normaler Sitzung oder abweichender `facilityId` mit `HTTP 403`.
  - Aktive Antwort (`200`): `{ authenticated: true, expiresAtMs, serverNowMs, remainingSeconds, timeoutSeconds, warningSeconds }`; abgelaufene Antwort (`401`): `{ authenticated: false, expired: true, redirectUrl, error, redirect }`.
- **Timeout-Hinweis auf Login-Seiten:** `LoginController` (`/login?reason=timeout`) und `KioskController` (`/kiosk/{facilityId}?reason=timeout`) setzen `timeoutNotice` (Status-Flash `flash-warning`, `role="status"`, `data-login-timeout-notice` / `data-kiosk-timeout-notice`).
- **Graceful Expired-CSRF & CSP-konformer Idle-Auto-Refresh auf `/login` und `/kiosk/{facilityId}`:**
  - `LoginController` behandelt `Symfony\Component\Security\Core\Exception\InvalidCsrfTokenException` nach abgelaufener Session als freundlichen deutschen Warnhinweis (`data-login-csrf-refreshed`) statt als rohe englische CSRF- oder Zugangsdaten-Fehlermeldung und rendert sofort ein frisches CSRF-Token.
  - `LoginRateLimitSubscriber` schliesst `InvalidCsrfTokenException` explizit vom Brute-Force-Zaehler aus (`onLoginFailure` prueft vor dem Zaehlen), sodass abgelaufene Login-Tabs niemals eine Kontosperre ausloesen.
  - Der gemeinsame TypeScript-Helfer `assets/identity/auth-idle-refresh.ts` (initialisiert ueber `assets/app.ts` und `assets/identity/kiosk-login.ts`) ueberwacht sowohl `/login` (`data-auth-auto-refresh-seconds="1200"`) als auch `/kiosk/{facilityId}` (`data-kiosk-auto-refresh-seconds="1200"`) und fuehrt nach 20 Minuten Leerlauf (periodisch alle 60s sowie bei `visibilitychange`) nur dann einen sauberen `window.location.reload()` aus, wenn kein `<dialog open>` geoeffnet ist und saemtliche E-Mail-/Passwortfelder leer sind.
- **Rate-Limiter:**
  - `CacheKioskPinRateLimiter` fuer Kiosk-PIN-Eingaben.
  - `CacheDeployRateLimiter` fuer `/deploy` und `/deploy/migrate` (max. 5 Fehlversuche pro IP in 15 Minuten -> `HTTP 429`, DB-unabhaengig).
  - `CacheCronRateLimiter` fuer `/cron/*` (max. 10 Fehlversuche pro IP in 15 Minuten -> `HTTP 429`, `cache.app`-basiert).
  - `PasswordResetRateLimiter` fuer `/forgot-password`.

---

## 5. AES-256-GCM Verschluesselung, Schluesselrotation & AES-256 ZIP-Datenexport

Sensible Geheimnisse in der Datenbank (TOTP-Secrets in `app_user`, Mail-Zugangsdaten in `mail_configurations` sowie gespeicherte Traeger-/Einrichtungs-Export-ZIP-Passwoerter in `carriers.export_zip_password_encrypted` und `facility.export_zip_password_encrypted`) werden symmetrisch mit **AES-256-GCM** (`v2:`-Format) ueber `OpenSslSecretCipher` (`SecretEncryptorInterface`) verschluesselt:

- **Schluesselkonfiguration:** `APP_ENCRYPTION_KEY` (64-Zeichen-Hex = 32 Byte) in `.env.prod.local` bzw. `.env.local`; optional `APP_ENCRYPTION_KEY_PREVIOUS` fuer unterbrechungsfreie Rotation.
- **Transparenter Fallback beim Lesen:** Ist `APP_ENCRYPTION_KEY_PREVIOUS` gesetzt, kann `OpenSslSecretCipher` Alt-Ciphertexte lesen und bei der Rotation sauber neu verschluesseln.
- **Slice-uebergreifende Rotation (`SecretRotationParticipantInterface`):**
  - `RotateEncryptionKeyHandler` (erreichbar per CLI `app:security:rotate-encryption-key` und per Browser unter `/admin/system`) ruft neben den TOTP-Secrets automatisch alle ueber das Tag `app.secret_rotation_participant` registrierten Teilnehmer auf - darunter `MailSecretRotationParticipant` aus `Notifications`, `ExportPasswordSecretRotationParticipant` aus `Facility` (fuer `carriers.export_zip_password_encrypted` und `facility.export_zip_password_encrypted`) sowie die fuenf selektiven Feldverschluesselungs-Teilnehmer aus Meilenstein 14F (`WorkspaceStorageFieldEncryptionRotationParticipant`, `AbsenceRequestsFieldEncryptionRotationParticipant`, `TimeTrackingFieldEncryptionRotationParticipant`, `ShiftPlanningFieldEncryptionRotationParticipant`, `NotificationsFieldEncryptionRotationParticipant`).
  - Unterstuetzt einen gefahrlosen **Dry-Run** vor der eigentlichen Transaktion; schlaegt eine Entschluesselung fehl, wird die gesamte Transaktion ohne Datenbankaenderung abgebrochen.

### Selektive AES-256-GCM Datenbank-Feldverschluesselung (`v2:`-Format, Meilenstein 14F)

Besonders schuetzenswerte personenbezogene, gesundheitsbezogene und Freitext-Spalten werden zusaetzlich auf Anwendungsebene im authentifizierten **AES-256-GCM-Format (`v2:...`)** verschluesselt in der Datenbank abgelegt, waehrend Such-, Filter-, Sortier- und Audit-Spalten fuer performante SQL-Abfragen unverschluesselt bleiben:

- **Shared Contract & transparente ORM-Integration:**
  - `App\Contracts\Security\DatabaseFieldEncryptorInterface` (implementiert durch `App\Identity\Infrastructure\Security\DatabaseFieldEncryptor` auf Basis von `OpenSslSecretCipher` / `SecretEncryptorInterface`, gebunden in `config/services.yaml`) stellt typsichere Methoden fuer Strings, nullable Strings, JSON-Payloads, Erkennung von `v2:`/`v1:`-Ciphertexten vs. Legacy-Klartext (`isEncrypted()`, `isLegacyPlaintext()`, `needsEncryptionOrRotation()`) sowie Schluesselrotation (`rotateStoredValue()`) bereit.
  - Das reine PHP-Attribut `#[App\Contracts\Security\EncryptedField]` markiert alle verschluesselten `Types::TEXT`-Spalten direkt an den Entities ohne Cross-Slice-Abhaengigkeiten (Deptrac-konform).
  - `App\SharedKernel\Infrastructure\Persistence\DoctrineEncryptedFieldListener` (`postLoad`, `onFlush`, `postFlush`, `onClear`) verschluesselt neue und geaenderte markierte Felder beim Schreiben (`onFlush`), stellt die Klartextwerte im Speicher unmittelbar nach dem Flush wieder her (`postFlush`) und entschluesselt beim Laden (`postLoad`) samt Synchronisierung von `UnitOfWork::setOriginalEntityProperty()` (verhindert unnoetige `UPDATE`-Dirty-Checks).
  - **Fail-Closed bei Manipulation / falschem Schluessel:** Werte mit `v2:`- oder `v1:`-Praefix muessen strikt authentifiziert entschluesselt werden; manipulierte Ciphertexte oder ein falscher Schluessel werfen zwingend `SecretEncryptionException` und liefern niemals rohen Ciphertext als Klartext aus.
  - **Transparente Legacy-Klartext-Kompatibilitaet:** Bestehende Produktionsdaten vor Meilenstein 14F (ohne `v1:`/`v2:`-Praefix, z. B. Klartext-Notizen, Klartext-JSON `{...}`/`[...]` oder ISO-Geburtsdatum `YYYY-MM-DD`) werden beim Lesen transparent akzeptiert, sodass Updates ohne Ausfallzeit eingespielt und Altdaten anschliessend nachverschluesselt werden koennen.
- **Exakte Matrix der selektiv verschluesselten Tabellen & Spalten (12 Tabellen, 27 Spalten):**
  - **WorkspaceStorage:** `week_schedules` (`facility_day_notices`, `published_snapshot_json`), `employee_week_entries` (`days_data` inkl. Schichten, Zellstatus `planning_status` [`auto`|`manual`|`pinned`] seit Phase 24A, Krankheitskuerzeln `K`/`KK`/`KA`/`KO`/`BU`, privaten Notizen, `timesheetRemarkOverride`, `employeeTimesheetNote`), `staff_members` (`birth_date`, `extended_profile_json` inkl. Gleitzeit-Regeln, `remote_work_allowed` sowie seit Phase 24A `default_distribution_mode` und `default_fixed_weekday_hours`), `overtime_credits` (`reason`, `revocation_reason`).
  - **AbsenceRequests:** `absence_requests` (`employee_note`, `decision_reason`, `quota_warning_summary`, `cancellation_reason`, `cancellation_decision_reason`), `sick_leave_records` (`note`, `certificate_request_note`), `time_correction_requests` (`reason`, `decision_reason`), `remote_work_requests` (`reason`, `decision_reason`) - saemtlich vollstaendig in `AbsenceRequestsFieldEncryptionRotationParticipant` registriert (Phase 16F ergaenzte die drei Ruecknahme- bzw. Attest-Hinweis-Spalten als `Types::TEXT` mit `#[EncryptedField]`).
  - **TimeTracking:** `time_records` (`spontaneous_overtime_reason`, `early_start_reason`, `employee_dispute_note`), `time_record_revisions` (`reason`, `employee_decision_note`, `previous_snapshot_json`, `new_snapshot_json`).
  - **ShiftPlanning:** `shift_change_proposals` (`initiator_original_summary`, `partner_original_summary` seit Phase 29A `S1-10` als `Types::TEXT` / `LONGTEXT` / `CLOB`, `reason`, `decision_reason`, `coverage_warning_summary`).
  - **Notifications:** `user_notifications` (`title`, `body`), `mail_configurations` (`custom_cron_secret_encrypted` via `SecretEncryptorInterface` / `APP_ENCRYPTION_KEY`) sowie `mail_outbox` (`subject` seit Phase 29A `S1-10` als `Types::TEXT` / `LONGTEXT` / `CLOB`, `body_text`, `body_html` per `#[EncryptedField]`, wobei bei `priority >= High` beide Body-Spalten nach erfolgreichem Versand sofort auf `null` geleert werden). Alle genannten Spalten sind in `ShiftPlanningFieldEncryptionRotationParticipant` bzw. `NotificationsFieldEncryptionRotationParticipant` registriert.
- **Strikte DSGVO-Regeln bei Selbst-Krankmeldungen & Kapazitaetskalender (Phase 16F):**
  - **Zero-Reason-Regel fuer `KA`, `KK` und `KO`:** Bei der sofortigen Mitarbeiter-Selbst-Krankmeldung (`POST /facilities/{facilityId}/requests/sick/submit`, `SubmitSelfSickReportHandler`) wird server- und clientseitig strikt **kein Grund-, Notiz- oder Diagnosefeld** akzeptiert oder gespeichert (`SickLeaveRecordEntity::$note = null`). Nur die optionale administrative Leitungs-Notiz beim 1-Klick-`"Attest verlangen"` (`certificate_request_note`) wird als `#[EncryptedField]` (`v2:`) verschluesselt abgelegt.
  - **Anonymisierung in Dienstplan & Jahres-Kapazitaetskalender:** Sofort eingetragene Krankmeldungen (`KA`/`KK`/`KO`) werden fuer Kolleginnen im Dienstplan strikt als neutrales `"Abwesend"` maskiert (`AbsenceCodeCatalog::isSensitiveAbsenceNote()`); der 12-Monate-Jahres-Kapazitaetskalender unter `/facilities/{facilityId}/requests` liefert ausschliesslich aggregierte Kapazitaetsstufen (`Frei`/`Knapp`/`Belegt`) plus die eigenen Eintraege des angemeldeten Mitarbeitenden (null Kolleginnen-Namen, null fremde Abwesenheits- oder Krankheitsarten).
- **Bewusst unverschluesselt (SQL-Indizes, Login & Nachvollziehbarkeit):**
  - `app_user.email` (Login-Lookup & Unique-Index), alle UUIDs/Primaer-/Fremdschluessel (`id`, `facility_id`, `carrier_id`, `staff_id`, `user_id`), alle Datums-/Jahr-/Wochen-Filterspalten (`planning_year`, `week_number`, `work_date`, `credit_date`, `start_date`, `end_date`, `access_end_date`, `published_at`, `created_at`), alle Enums/Statusflags/Rollen/Minutenzaehler (`status`, `type`, `minutes`, `gross_minutes`, `net_minutes`, `is_active`, `is_read`), Strukturbezeichnungen (`display_name`, `short_name`, Einrichtungs-/Bereichsnamen) sowie `security_audit_logs` (frei von Gesundheitsdaten, muss auswertbar bleiben).
- **Serverseitige Fail-Closed-Pruefung fuer Homeoffice / Telearbeit (Phase 16B):** Sowohl `ClockActionHandler` (persoenliche Stempeluhr & Kiosk) als auch `AdjustSameDayBillingHandler` und `AccountSecurityController::updateWorkLocationPreferences()` pruefen serverseitig `StaffMemberRecord::$remoteWorkAllowed` (und am Kiosk zusaetzlich `AuthenticatedActorInterface::isKioskRemoteToggleAllowed()`). Manipulierte `work_location=remote`-POSTs ohne Freigabe bzw. ohne Kiosk-Opt-in werden strikt mit `403 Forbidden` bzw. Fehlerabbruch abgewiesen; Kiosk-Check-ins ohne explizite Angabe buchen immer sicher als `WorkLocation::OnSite`.
- **Slice-isolierte Rotation & No-CLI-Nachverschluesselung (`EncryptedTableColumnRotator`, CLI & `/admin/system`):**
  - Jeder der fuenf betroffenen Slices registriert einen eigenen `SecretRotationParticipantInterface`-Dienst ueber `EncryptedTableColumnRotator` (gebundene Keyset-Batches zu je 500 Zeilen per DBAL, SQLite- und MariaDB-sicher, minimaler RAM-Bedarf fuer Shared Webhosting).
  - **CLI:** `php bin/console app:security:encrypt-legacy-fields [--dry-run]` prueft bzw. verschluesselt alle verbleibenden Klartext-Altdaten mit dem aktiven `APP_ENCRYPTION_KEY` innerhalb einer Transaktion und protokolliert `SecurityAuditAction::LegacyFieldsEncrypted`.
  - **Browser ohne SSH (`/admin/system`):** Zeigt den Status der Feldverschluesselung (`"Alle sensiblen Datenbankfelder vollstaendig v2-verschluesselt"` bzw. `"X Alt-Felder im Klartext gefunden"`) und bietet den Step-Up-geschuetzten Button **"Klartext-Altdaten jetzt nachverschluesseln"** (`POST /admin/system/encryption/encrypt-legacy`, `MaintenanceAction::EncryptLegacyFields`, CSRF + Passwort + TOTP/Passkey + Audit-Log).
  - **Wichtiger Betriebshinweis (Backup-Pflicht fuer `APP_ENCRYPTION_KEY`):** Da sensible operative Datenbankspalten mit `APP_ENCRYPTION_KEY` verschluesselt sind, muss dieser Schluessel zwingend getrennt vom Datenbank-Dump sicher (z. B. Passwort-Tresor / Offline-Tresor des Betreibers) gesichert werden. Ohne `APP_ENCRYPTION_KEY` sind verschluesselte Datenbank-Backups nicht wiederherstellbar.

### Modularer, strikt AES-256-verschluesselter ZIP-Datenexport (`WorkspaceStorage` & `SharedKernel\Domain\Security`)

- **Passwort-Policy & Fail-Closed (`ExportPasswordPolicy`, `FacilityExportMode`, `ExportPasswordSource`):**
  - Erzwingt eine Mindestlaenge von **`12` Zeichen** (`ExportPasswordPolicy::MIN_LENGTH`) und Bestaetigungs-Abgleich bei jeder Passwortvergabe.
  - Fuer `FacilityExportMode::FullFacility` und `FacilityExportMode::AnnualSummaries` gilt: explizites Einmal-Passwort > Einrichtungs-Override (`facility.export_zip_password_encrypted`) > Traeger-Standard (`carriers.export_zip_password_encrypted`) > harter **Fail-Closed-Abbruch** mit Fehlermeldung.
  - Fuer `FacilityExportMode::SingleEmployee` (DSGVO Art. 15/20) erzwingt `mode->requiresOneTimePassword()` ausnahmslos ein frisches **Einmal-Passwort**; gespeicherte Traeger- oder Einrichtungs-Passwoerter werden dafuer niemals herangezogen.
- **Strikte Archiv-Verschluesselung & Integritaet (`EncryptedZipArchiveBuilder`):**
  - Verschluesselt **jede einzelne Datei** im ZIP-Archiv (inklusive `manifest.json`) mit `ZipArchive::EM_AES_256`. Unverschluesselte Eintraege oder ZIP-Archive sind technisch unmoeglich.
  - Validiert alle relativen Archivpfade gegen Path Traversal (`..`, fuehrendes `/`, Null-Bytes), schreibt in `manifest.json` (`schema_version: "2.0"`, `encryption: "AES-256"`) SHA-256-Pruefsumme und Bytegroesse je Datei und loescht temporaere Dateien in einem `finally`-Block zuverlaessig.
  - `FacilityExportController::download()` setzt zwingend `Content-Type: application/zip`, `Content-Disposition: attachment`, `Cache-Control: no-store, private` und `X-Content-Type-Options: nosniff`.
- **Harte Ausschlussliste (Zero Auth Secrets & strikte Mandantentrennung):**
  - `FacilityDataExporter` und die Slice-Export-Provider (`DoctrineTimeTrackingExportProvider`, `DoctrineAbsenceRequestsExportProvider`, `DoctrineShiftChangeExportProvider`, `AnnualSummaryExportProvider`) exportieren ausschliesslich fachliche Daten der ausgewaehlten Einrichtung (bzw. bei `SingleEmployee` ausschliesslich der einen ausgewaehlten `StaffId` im Zeitraum `fromDate..toDate`).
  - Passwort-Hashes, TOTP-Secrets, Recovery-Codes, WebAuthn-Passkeys, Kiosk-PIN-Hashes, Mail-Secrets/API-Keys, gespeicherte Export-Passwoerter und Daten fremder Einrichtungen/Kolleginnen verlassen niemals die Datenbank ueber einen Export.
- **Revisionssicheres Audit-Log (`SecurityAuditAction`):**
  - Jeder Download protokolliert `SecurityAuditAction::FacilityDataExported` (`facility.data_exported`) mit Modus, Zeitraum/Staff-ID, Passwortquelle und Dateiname (niemals das Passwort).
  - Jedes Setzen oder Loeschen eines Traeger- bzw. Einrichtungs-Export-Passworts (`UpdateCarrierExportPasswordHandler`, `UpdateFacilityExportPasswordHandler`) protokolliert `SecurityAuditAction::ExportPasswordUpdated` (`facility.export_password_updated`, Scope + Aktion, niemals das Passwort).

---

## 6. `FictionalEmailGuard`, explizites `is_fictional_email`-Flag, Onboarding-Vertrag, Passwort-Reset, Step-Up & Audit-Log

### Explizite Flags auf `app_user` (`migrations/Version20261224170000.php`)

Die Multi-Plattform-Migration `migrations/Version20261224170000.php` (MariaDB/MySQL `TINYINT(1)` sowie SQLite `BOOLEAN`, jeweils `DEFAULT 0 NOT NULL`, inklusive sicherer `down()`-Methode) ergaenzt `app_user` um zwei explizite Steuerungsflags:

- **`app_user.is_fictional_email` (`UserEntity::isFictionalEmail()`):** Kennzeichnet Konten mit reiner Login-Adresse ohne zustellbares Postfach verbindlich - unabhaengig davon, ob die Einrichtung einem Traeger mit `short_code` zugeordnet ist oder auf einer nicht reservierten Domain liegt. Beim Hinzufuegen der Spalte erfolgt ein automatischer Backfill (`UPDATE app_user SET is_fictional_email = 1 WHERE anonymized_at IS NOT NULL OR LOWER(email) LIKE '%.local' OR LOWER(email) LIKE '%.invalid'`). `UserEntity::anonymize()` setzt `isFictionalEmail = true`, `mustChangePassword = false` und leert offene `pending_email*`-Felder; bei einer bestaetigten Selbstservice-E-Mail-Aenderung ueber Double-Opt-In (`UserEntity::confirmPendingEmailChange()`) wird `isFictionalEmail` automatisch auf `false` gesetzt.
- **`app_user.must_change_password` (`UserEntity::mustChangePassword()`):** Erzwingt fuer Konten mit Initialpasswort aus dem Mitarbeiter-Onboarding beim ersten Login einen Passwortwechsel. `PasswordChangeEnforcementSubscriber` (`KernelEvents::REQUEST`, Prioritaet `4`) leitet betroffene Sitzungen auf `/account/security#zugangsdaten` um (bzw. liefert `HTTP 403` JSON fuer AJAX-/JSON-Anfragen). Ausgenommen sind statische Assets, oeffentliche Routen (`/login`, `/login/passkey/*`, `/forgot-password`, `/reset-password/*`, `/account/email-confirm/*`, `/deploy*`, `/cron*`, `/setup*`, `/impressum`, `/datenschutz`), Kiosk-Login-/Punch-Only-Pfade sowie `/account/security`, `/account/security/password`, `/session/idle-status`, `/session/keepalive` und `/logout`. Sowohl `ChangeOwnPasswordHandler` (`MIN_PASSWORD_LENGTH = 12`) als auch `PasswordResetService` setzen `mustChangePassword = false`.

### Phase 19-1: Double-Opt-In (`pending_email*`), strenger System-Fallback & Mail-RBAC (`migrations/Version20261225120000.php`)

Die Multi-Plattform-Migration `migrations/Version20261225120000.php` (MariaDB/MySQL **und** SQLite inkl. Tabellen-Neuerstellung fuer das SQLite-Default-Update in `mail_configurations` sowie vollstaendiger `down()`-Methode) fuehrt das Schema fuer Double-Opt-In und die strenge System-Fallback-Richtlinie ein:

- **Neue Spalten & Index auf `app_user`:**
  - `pending_email VARCHAR(180) DEFAULT NULL`
  - `pending_email_token_hash VARCHAR(64) DEFAULT NULL` (mit Index `idx_app_user_pending_email_token`; in `UserEntity::__serialize()` aus Sicherheitsgruenden auf `null` geleert)
  - `pending_email_expires_at DATETIME DEFAULT NULL` (UTC)
- **Opt-In-Spalte fuer System-Mail-Fallback (Standard `0` / `false`):**
  - `carriers.allow_system_mail_fallback` (`TINYINT(1) DEFAULT 0 NOT NULL` / `BOOLEAN DEFAULT 0 NOT NULL`)
  - `facility.allow_system_mail_fallback` (`TINYINT(1) DEFAULT 0 NOT NULL` / `BOOLEAN DEFAULT 0 NOT NULL`, ausschliesslich wirksam fuer eigenstaendige Einrichtungen ohne Traeger)
- **Flip des globalen Defaults:** `mail_configurations.global_fallback_allowed` wird im Datenbank-Schema, in `MailConfigurationEntity` sowie in `DoctrinePasswordResetAvailability` (bei fehlendem Datensatz) von `1` / `true` auf **`0` / `false`** umgestellt.

#### Double-Opt-In Token-Sicherheit, 2-Schritt-Bestaetigung & Rate-Limiting (`ChangeOwnEmailHandler`)

- **Geltungsbereich:** Greift ausschliesslich bei Selbstservice-Aenderungen unter `/account/security` (`Echt -> Neue Echt` und `Fake -> Real`). Bei administrativer Neuanlage mit echter E-Mail-Adresse bleibt die Adresse ohne Bestaetigungslink sofort aktiv.
- **Token-Policy (`App\Identity\Domain\EmailChangeTokenPolicy`):** Erzeugt 32 kryptografische Zufallsbytes (`64` lowercase Hex-Zeichen), speichert in der Datenbank ausschliesslich den **SHA-256-Hash**, prueft in konstanter Zeit via `hash_equals()`, erzwingt **24 Stunden TTL** (`TOKEN_TTL_SECONDS = 86400`) und Einmalverwendung (Felder werden bei Bestaetigung, Abbruch, Anonymisierung oder Admin-E-Mail-Aenderung geleert).
- **Vorabpruefungen (`ChangeOwnEmailHandler`):** Verifiziert `current_password`, lehnt identische sowie fiktive/nicht zustellbare Domains (`FictionalEmailCheckerInterface::isFictionalOrNonRoutable(...)`) ab, prueft Eindeutigkeit gegen `findByEmail()` und `findActiveByPendingEmail()` und bricht sauber ab, falls kein aktiver E-Mail-Ausgang fuer den Scope verfuegbar ist.
- **Rate-Limiter (`App\Identity\Infrastructure\Security\EmailChangeRateLimiter`):** `cache.app`-basiert pro Konto (`email_change_user_<sha256(userId)>`), maximal **`3` Anfragen pro `15 Minuten`** (`MAX_REQUESTS_PER_USER = 3`, `WINDOW_SECONDS = 900`) und **`60 s` Cooldown** beim erneuten Senden (`RESEND_COOLDOWN_SECONDS = 60`).
- **2-Schritt-Bestaetigung & Header-Schutz (`/account/email-confirm/{token}`):** `GET` zeigt die Bestaetigungsseite ohne Zustandsaenderung (schuetzt vor Link-Scannern/Prefetching); erst `POST` mit CSRF-Token (`identity_email_confirm`) ruft `confirm()` auf. Die Route ist als `PUBLIC_ACCESS` konfiguriert sowie in `MfaEnforcementSubscriber` und `PasswordChangeEnforcementSubscriber` ausgenommen. Beide Antworten setzen `Cache-Control: no-store, no-cache, must-revalidate, private` und `Referrer-Policy: no-referrer` (`SecurityHeadersSubscriber` ueberschreibt ein bereits gesetztes `no-referrer` bewusst nicht).
- **Audit-Events (`SecurityAuditAction`):** `account.email_change_requested` (mit `resend`, `was_fictional`, `expires_at`), `account.email_change_cancelled` und `account.email_changed` (mit `self_service: true`, `double_opt_in: true`, `was_fictional`).

#### Strenge 1-aus-3-Mail-Scope-Aufloesung & RBAC-Guards (`MailConfigurationResolver`, `MailSettingsController`)

- **Deterministische 1-aus-3-Aufloesung (`MailConfigurationResolver::resolve()` & `OutboundMailerService`):**
  1. Bei reinen System-E-Mails (`$isSystemLevelMail === true` oder `facilityId === null && carrierId === null`): ausschliesslich aktiver globaler System-Ausgang.
  2. Sonst aktiver **Einrichtungs-Ausgang** (`MailScopeType::Facility`) -> fertig (Traeger/System werden niemals zusaetzlich genutzt).
  3. Sonst aktiver **Traeger-Ausgang** (`MailScopeType::Carrier`) -> fertig.
  4. Sonst aktiver **Globaler System-Fallback** (`MailScopeType::GlobalFallback`) **nur**, wenn **sowohl** `global_fallback_allowed === true` **als auch** `tenantFallbackAllowed === true` (fuer Einrichtungen mit Traeger aus `carriers.allow_system_mail_fallback`, fuer eigenstaendige Einrichtungen aus `facility.allow_system_mail_fallback`).
  5. Sonst `null` (sauberer Verzicht ohne Fehler).
  - `resolveGlobalPageStatus()` stellt auf `/admin/mail-settings` den Status des globalen Ausgangs selbst unabhaengig von `global_fallback_allowed` dar und meldet explizit, ob der Fallback fuer Traeger/Einrichtungen gesperrt oder freigegeben ist.
- **RBAC-Guards & Delegation:**
  - `TenantMailFallbackPolicyUpdaterInterface` (`DoctrineTenantMailFallbackPolicyUpdater`, Contract in `src/Contracts/Facility/`) kapselt das Aktualisieren der Fallback-Flags Deptrac-konform; `MailSettingsController::carrierToggleFallback()` und `facilityToggleFallback()` (sowie `CarrierController` bei `create`/`rename`) sind strikt auf `$actor->isSystemAdmin()` (`ROLE_ADMIN` / `ROLE_SUPER_ADMIN`) begrenzt und protokollieren `mail.tenant_fallback_toggled`. Fuer Einrichtungen mit zugeordnetem Traeger verweigert `facilityToggleFallback()` den direkten Override mit `403`.
  - `Permission::FacilityManageMailSettings` (`facility.manage_mail_settings`) schuetzt alle `/facilities/{facilityId}/mail-settings*`-Endpunkte ueber `FacilityAccessSubject`, ist in `RoleDefaultPermissions` **nicht** fuer `ROLE_REGIONAL_LEAD` oder `ROLE_LEITUNG` enthalten (nur `SuperAdmin`, `Admin`, `Carrier`) und wird ueber `DelegationCeiling` gezielt fuer beide Rollen opt-in delegierbar gemacht. `AppShellNavigationBuilder` und `templates/facility/settings.html.twig` blenden den Einstieg ohne dieses Recht vollstaendig aus.

### Phase 19-2: Mail-Outbox (`mail_outbox`), Rate-Limits, Mandanten-Crons & Step-Up-Reveal (`migrations/Version20261226100000.php`)

Die Multi-Plattform-Migration `migrations/Version20261226100000.php` (MariaDB/MySQL **und** SQLite inkl. `down()`) ergaenzt die asynchrone Outbox-Architektur und optionale mandantenspezifische Cronjobs:

- **Neue Spalten & Index auf `mail_configurations`:**
  - `rate_limit_per_run` (`INT/INTEGER DEFAULT 20 NOT NULL`, Bereich `1..500`)
  - `rate_limit_per_hour` (`INT/INTEGER DEFAULT 60 NOT NULL`, `0..100000`, `0` = unbegrenzt)
  - `rate_limit_per_day` (`INT/INTEGER DEFAULT 300 NOT NULL`, `0..500000`, `0` = unbegrenzt; muss `>= rate_limit_per_hour` sein, wenn beide `> 0`)
  - `custom_cron_enabled` (`TINYINT(1)/BOOLEAN DEFAULT 0 NOT NULL`, fuer `global_fallback` hart auf `false` erzwungen)
  - `custom_cron_secret_encrypted` (`LONGTEXT/CLOB DEFAULT NULL`, AES-256-GCM-verschluesselt via `APP_ENCRYPTION_KEY` / `SecretEncryptorInterface`, in `NotificationsFieldEncryptionRotationParticipant` registriert; niemals im Klartext im HTML)
  - `custom_cron_last_run_at` (`DATETIME DEFAULT NULL`, UTC)
  - Index `idx_mail_config_custom_cron (custom_cron_enabled, is_active)`
- **Neue Tabelle `mail_outbox` (`MailOutboxEntity`):**
  - **Spalten:** `id`, `mail_config_id`, `scope_type`, `scope_target_id`, `recipient_email`, `recipient_name`, `reply_to_email`, `subject` (`#[EncryptedField]`, `Types::TEXT` / `LONGTEXT` / `CLOB` seit Phase 29A `S1-10`), `body_text` (`#[EncryptedField]`), `body_html` (`#[EncryptedField]`), `priority` (`MailOutboxPriority`: `High = 100`, `Normal = 50`, `Low = 10`), `status` (`MailOutboxStatus`: `pending`, `processing`, `sent`, `failed`), `attempts`, `max_attempts` (Standard `5`), `next_attempt_at`, `locked_at`, `sent_at`, `last_error` (`VARCHAR(500)`), `created_at`.
  - Indizes: `idx_mail_outbox_poll`, `idx_mail_outbox_rate_limit`, `idx_mail_outbox_stale_lock`, `idx_mail_outbox_cleanup`.
  - **Datenminimierung & Retry-Sicherheit (`MailOutboxProcessor`, `MailOutboxBackoffPolicy`):** Verwaiste `processing`-Locks werden nach `300 s` freigegeben; abgeschlossene `sent`/`failed`-Zeilen aelter als `30` Tage werden beim globalen Lauf bereinigt (sofern nicht `--no-purge`). Nach erfolgreichem Versand von Sicherheitsmails (`priority >= High`) werden `body_text` und `body_html` sofort auf `null` gesetzt, damit Einmal-Links nicht dauerhaft gespeichert bleiben. Temporaere Fehler (`421`, `429`, `450`, `451`, `452`, `500`, `502`, `503`, `504`) erhalten exponentielles Backoff (`+120 s`, `+600 s`, `+1800 s`, `+7200 s`); permanente Fehler (SMTP `550`, `551`, `553`, `554`; HTTP `400`, `401`, `403`, `404`, `422`) wechseln sofort auf `failed`.
  - **Sanitized `last_error` (`SecretSanitizer::sanitizeErrorMessage()`):** Entfernt Klartext-, URL-kodierte und Base64-kodierte Secrets sowie `Bearer`-Tokens, Credential-Header/`api_key`/`client_secret`/`refresh_token`/`access_token`/`password`/`x-mail-cron-token`/`x-cron-token`/`token`, URL-Zugangsdaten (`//user:pass@`) und Token-URL-Pfade (`/reset-password/...`, `/account/email-change/confirm/...`) vor der Persistenz (max. `450` Zeichen).
- **Timing-safe Token-Pruefung, Rate-Limit & PII-freie Cron-Antworten (`CronMailOutboxController`, `CronTokenHeaderMatcher`):**
  - Sowohl `POST /cron/mail-outbox` (global, `APP_CRON_TOKEN`, ueberspringt `custom_cron_enabled = true`) als auch `POST /cron/mail-outbox/{configId}` (entschluesseltes `custom_cron_secret_encrypted`) laufen auf der stateless `cron`-Firewall und vergleichen das Token per `hash_equals()` (Mindestlaenge `32` Zeichen) ausschliesslich aus HTTP-Headern (`X-Mail-Cron-Token`, global zusaetzlich `X-Cron-Token`, sowie `Authorization: Bearer`). Query-String-Tokens (`?token=...`) werden strikt ignoriert.
  - Fehlversuche werden ueber `CronFailureRateLimiterAdapter` (`CacheCronRateLimiter`, max. 10 Fehlversuche / 15 Min. pro IP bzw. pro `configId` + IP -> `HTTP 429` + `Retry-After`) gebremst und im Audit-Log festgehalten (`cron.token_rejected`, `mail.custom_cron_token_rejected`).
  - Alle JSON-Antworten setzen `Cache-Control: no-store, private`, `Referrer-Policy: no-referrer` und `Pragma: no-cache` und liefern ausschliesslich rein numerische Zaehler (`MailOutboxRunSummary`: `reclaimedLocks`, `claimed`, `sent`, `retried`, `failed`, `rateLimited`, `purged`; mandantenspezifisch plus `configId`) ohne jegliche PII.
- **Step-Up-Reveal (`MailSettingsController`, `TenantStepUpVerifier`, `TenantStepUpPasskeyController`):**
  - `POST /carriers/{carrierId}/mail-settings/cron/reveal` und `POST /facilities/{facilityId}/mail-settings/cron/reveal` verlangen gueltiges CSRF-Token (`X-CSRF-Token` oder `_token`) sowie frische Step-Up-Verifikation fuer `ACTION_MAIL_CRON_REVEAL` (`mail_cron.reveal_secret`): `current_password` plus (bei aktivem TOTP/Passkey) frischer TOTP-Code oder einmaliger Passkey-Proof aus `POST /security/step-up/passkey/options` & `verify` (TTL `120 s`, `userVerified` erforderlich).
  - Antworten setzen `Cache-Control: no-store, private`, `Referrer-Policy: no-referrer` und `Pragma: no-cache`. Relevante Audit-Events: `mail.custom_cron_toggled`, `mail.custom_cron_secret_rotated`, `mail.custom_cron_secret_revealed`, `mail.custom_cron_token_rejected`, `mail.step_up_failed`.
  - Betriebshinweise und Provider-Leitfaeden siehe [Betrieb, Cronjobs & E-Mail-Zustellbarkeit](../betrieb-und-cronjobs.md).

### Zentraler Hard Mail-Skip Guard (0 SMTP-Fehler, 0 unerwuenschte Mails)

- **`FictionalEmailGuard` (`Notifications\Domain\Mail`):** Implementiert `FictionalEmailCheckerInterface` und verhindert jeden E-Mail-Versand an nicht zustellbare Endungen (`.local`, `.invalid`, `.test`, `.localhost`, `localhost`) sowie an fiktive Traeger-Login-Domains (`[short_code].[domain_suffix]`).
- **Persistenz-Lookup ueber Slice-Grenzen (`FictionalEmailAccountLookupInterface`):** Der neue Contract `src/Contracts/Notifications/FictionalEmailAccountLookupInterface.php` wird in `config/services.yaml` auf `App\Identity\Infrastructure\Persistence\DoctrineFictionalEmailAccountLookup` gebunden (Deptrac-konform ohne direkten Zugriff von `Notifications` auf `Identity`).
- **Verbindliche Pruefstellen (Fail-Closed):**
  1. `OutboundMailerService::isFictionalRecipient()` (aufgerufen in `sendForScope()` **und** `sendWithEntity()`): prueft zuerst `FictionalEmailAccountLookupInterface::isEmailMarkedFictional($email)` und anschliessend `FictionalEmailGuard::isFictionalOrNonRoutable(...)`. Bei Treffer wird sofort `MailSendResult::disabled(...)` ohne SMTP-Verbindung und ohne Fehlerlog zurueckgegeben (gilt auch fuer Test-Mails).
  2. `NotificationMailPolicy::shouldSendEmail()`: prueft `$recipient->isFictionalEmail` (ueber `MailRecipientProfile::$isFictionalEmail`, befuellt in `DoctrineMailRecipientLookup`), sodass In-App-Benachrichtigungen weiterhin erzeugt, E-Mails aber uebersprungen werden.
  3. `PasswordResetService::requestReset()`: prueft `$user->isFictionalEmail() || $this->fictionalEmailChecker->isFictionalOrNonRoutable(...)` (0 Reset-Tokens, 0 E-Mails).
  4. `AccountSecurityController::isUserEmailFictional()`: prueft `$user->isFictionalEmail()` zuerst und steuert den ruhigen Info-Banner unter `/account/security` (`Benachrichtigungen`).

### Deptrac-konformer `StaffManagement` -> `Identity` Onboarding-Vertrag

Die direkte Kontoanlage beim Erstellen eines Mitarbeitenden (`/facilities/{id}/staff/new`) ist strikt ueber `src/Contracts/Identity/` entkoppelt (DI-Bindung in `config/services.yaml`; DTOs/Exception dort aus dem Autowiring ausgeschlossen):

- **Contract-Typen:** `StaffAccountOnboardingProvisionerInterface`, `StaffAccountOnboardingContext` (`canCreateAccount`, `allowedRoles`, `carrierShortCode`, `carrierDomainSuffix`, `fallbackLocalDomain = 'einrichtung.local'`), `StaffAccountOnboardingDraft` (`roleValue`, `displayName`, `email`, `isFictionalEmail`, `plainPassword`) und `AccountOnboardingForbiddenException` (`\DomainException`).
- **Implementierung (`StaffAccountOnboardingProvisioner`):**
  - **Strenge RBAC- & Rollen-Grenzen:** `ALLOWED_ONBOARDING_ROLES = [UserRole::Mitarbeiter, UserRole::Planer]`. `canOnboardAccountsForFacility()` erlaubt die Funktion ausschliesslich aktiven `ROLE_SUPER_ADMIN`, `ROLE_ADMIN`, `ROLE_CARRIER` (nur eigener Traeger), `ROLE_REGIONAL_LEAD` (nur zugewiesene Einrichtungen des eigenen Traegers via `RegionalLeadScopeLookupInterface`) und `ROLE_LEITUNG` (nur eigene Einrichtung), die `UserManagementPolicy::canManageTargetRole($actor, UserRole::Mitarbeiter)` erfuellen. Ein `ROLE_PLANER` mit delegiertem `Permission::StaffCreate` sieht den Onboarding-Abschnitt nicht und erhaelt bei manipuliertem POST (`create_account=1`) `HTTP 403`. Jede Rolle ausserhalb der Whitelist (z. B. `ROLE_LEITUNG` via manipuliertem POST) wirft ebenfalls `AccountOnboardingForbiddenException` (`HTTP 403` via `AccessDeniedHttpException`).
  - **Atomare Vorab-Validierung:** `StaffController::create()` ruft `validateOnboardingAccount()` (RBAC, Rollen-Whitelist, Anzeigename `1..160`, E-Mail-Normalisierung & Eindeutigkeit, `CreateUserHandler::MIN_PASSWORD_LENGTH = 10`) **strikt vor** `CreateStaffMemberHandler::handle()` auf. Bei Validierungsfehlern entstehen keine verwaisten Mitarbeiterdatensaetze; das Initialpasswort wird niemals wieder in `formValues` zurueckgeschrieben. Sollte `createLinkedAccountForStaff()` nach erfolgreicher Mitarbeiter-Anlage unerwartet fehlschlagen, zeigt die Anwendung einen `warning`-Flash mit Hinweis auf die nachtraegliche Kontoanlage unter Einrichtungs-Konten.
  - **Verknuepfung & Audit-Metadaten:** Das angelegte Konto erhaelt `linkedStaffId = $staffId`, `facilityId`, `isFictionalEmail` aus dem Draft, `mustChangePassword = true` sowie Audit-Metadaten (`isFictionalEmail`, `mustChangePassword`, `source: 'staff_onboarding'`, `linkedStaffId`).
  - **Standalone `/accounts` & `/accounts/{id}/edit`:** `AccountManagementController` verarbeitet `email_mode` (`real` | `fictional`, Fallback `is_fictional_email`) in `CreateUserCommand` und `UpdateUserCommand` (nullable `?bool $isFictionalEmail`, damit andere Updates den Flag-Zustand unangetastet lassen) und protokolliert `isFictionalEmail` im Audit-Log.
- **1-zu-1-Einzel-E-Mail-Privatsphaere & DSGVO-Maskierung bei "Fertigstellen & Senden" (`PublishWeekScheduleHandler`, `PublishedScheduleEmailContentBuilder`, `OutboundEmailMessage`):**
  - **Architektonisch erzwungener 1-zu-1-Versand (staerker als BCC):** `OutboundEmailMessage` akzeptiert ausschliesslich eine einzelne Zieladresse (`string $toEmail`, kein `Cc`, kein `Bcc`, kein Empfaenger-Array). Alle sechs Mail-Treiber (`SmtpMailSender`, `SendmailMailSender`, `BrevoApiMailSender`, `ResendApiMailSender`, `MicrosoftGraphMailSender`, `CapturingMailSender`) versenden daher je Empfaengerin eine eigene individuelle Einzel-E-Mail. `PublishedScheduleEmailContentBuilder` erhaelt keinerlei Mitarbeiter-E-Mail-Adressen, sodass ein Adress-Leak in Headern, HTML oder Reintext technisch ausgeschlossen ist.
  - **Harte DSGVO-Kolleginnen-Maskierung & HTML-Escaping:** Fuer die optionalen Versandumfaenge `OwnArea` und `EntireFacility` erscheinen Kolleginnen in HTML und Reintext einheitlich nur unter `StaffMemberRecord::publicScheduleName()` (Kurzname), mit geplanten Zeitfenstern und rein operativem `Springen -> Bereich`. Alle Krankheits- und Abwesenheitsgruende (`K`, `KK`, `KA`, `KO`, `BU`, `Urlaub`, `AZV`, `RT`, `Frei`, `Fortbildung`, `Kur`, `Beschaeftigungsverbot` usw.) werden einheitlich zu neutralem `"Abwesend"` maskiert; private Notizen, Zeiterfassungs-Overrides, MPA-Notizen und saemtliche Salden werden vollstaendig entfernt. Alle dynamischen Textwerte werden mit `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')` escaped und zusaetzlich durch `HtmlEmailSanitizer` bereinigt.
  - **Serverseitige Durchsetzung der Traeger-Sperre & Kontenstatus-Pruefung:** Setzt ein Traeger `allowFacilityScheduleEmailScopeOverride = false`, blockiert `UpdateFacilitySettingsHandler` jede manipulierte POST-Ueberschreibung mit `\InvalidArgumentException` und `SchedulePublishEmailScope::resolveEffectiveSchedulePublishEmailScope()` erzwingt beim Versand strikt die Traeger-Vorgabe. Deaktivierte und ueber `access_end_date` abgelaufene Konten werden bereits in `DoctrineFacilityNotificationRecipientLookup` und `DoctrineMailRecipientLookup` (`UserEntity::isEffectivelyActive($now)`) vollstaendig ausgeschlossen.
- **Passwort-Reset-Tokens (`PasswordResetTokenPolicy` & `PasswordResetService`):**
  - Erzeugt kryptografisch zufaellige 32-Byte-Tokens (`64` Hex-Zeichen), speichert in `password_reset_tokens` ausschliesslich den **SHA-256-Hash** (Konstantzeit-Vergleich via `hash_equals`), erzwingt **60 Minuten TTL** (`TOKEN_TTL_SECONDS = 3600`), Einmalverwendung (`used_at`) und mindestens **12 Zeichen** Passwortlaenge.
  - Neutrale Rueckmeldung auf `/forgot-password` gegen Account-Enumeration; MFA bleibt beim Passwort-Reset unveraendert aktiv.
- **Step-Up-Authentifizierung (`StepUpAuthenticator` + `SessionStepUpProofStore`):** Schuetzt kritische Wartungsaktionen unter `/admin/system` durch eine frische Bestaetigung aus aktuellem Passwort **und** frischem zweiten Faktor (TOTP oder Passkey).
- **Sicherheits-Audit-Log (`SecurityAuditLogger` -> `security_audit_logs`):** Append-Only-Protokollierung aller sicherheitsrelevanten Aktionen (`SecurityAuditAction`), einsehbar unter `/admin/audit-log` (nur `ROLE_SUPER_ADMIN`).

---

## 7. Profilbild-Sicherheit, PHP-GD-WebP-Pipeline & Abwehr von Bild-Angriffen

Alle Profilbild-Upload-Endpunkte (`POST /account/security/avatar` in `AccountSecurityController` und `POST /accounts/{id}/avatar` in `AccountManagementController`) nutzen einheitlich `AvatarStorageService` zusammen mit dem gemeinsamen Infrastruktur-Service `App\SharedKernel\Infrastructure\Image\AvatarImageProcessor` (`ProcessedAvatar`) auf Basis von reinem PHP-8.3-`ext-gd` (vollstaendig Shared-Hosting-kompatibel ohne Imagick oder externe CLI-Binaries):

1. **Rohdatei-Obergrenze vs. Zielgroesse:** Eingehende Uploads werden bis **12 MB** (`MAX_RAW_UPLOAD_BYTES = 12_582_912`) akzeptiert (z. B. direkte Smartphone-Fotos ohne Browser-JS) und automatisch auf garantiert **`<= 2 MB`** (`MAX_OUTPUT_BYTES = 2_097_152`) WebP optimiert. PHP-Upload-Fehler (`UPLOAD_ERR_INI_SIZE`, `UPLOAD_ERR_FORM_SIZE`) sowie Dateien `> 12 MB` werden sauber mit deutscher Fehlermeldung abgewiesen.
2. **Strikte serverseitige SVG- und Skript-Sperre:** `AvatarImageProcessor` prueft vor jedem Dekodierungsschritt sowohl `finfo` (`image/svg+xml`, `image/svg`) als auch die normalisierte Byte-Vorschau (BOM-/Whitespace-bereinigt gegen `<?xml`, `<!DOCTYPE svg`, `<svg`, `<?php`, `<!DOCTYPE html`, `<html`, `<script`). Roh-SVGs, die am Browser-Zuschnitt vorbeigesendet werden, werden **niemals** gespeichert, sondern mit einer klaren deutschen Fehlermeldung abgelehnt.
3. **Magic-Byte-Erkennung (niemals Dateiname oder Client-MIME):** Unterstuetzte Formate werden ausschliesslich ueber ihre Binaersignaturen erkannt und ueber `getimagesizefromstring()` gegengeprueft: **JPEG** (inkl. automatischer EXIF-Orientierungskorrektur ueber `exif_read_data` auf einem `php://temp`-Stream), **PNG** (Alpha-erhaltend), **GIF** (Konvertierung in TrueColor fuer saubere Transparenz), **WebP**, **BMP**, **AVIF** (wenn `imagecreatefromavif` verfuegbar ist) sowie **ICO** (sicheres Parsen des ICONDIR-Verzeichnisses mit Wahl der groessten Aufloesung; eingebettetes PNG oder unkomprimiertes 24-/32-Bit-DIB mit Alpha-/AND-Maske).
4. **Decompression-Bomb-Schutz (RAM-Schutz fuer Shared Webhosting):** Noch vor jeder GD-Pixelpuffer-Allokation prueft `assertSafeDimensions()` die Header-Abmessungen gegen maximal **`8.000 px`** Kantenlaenge (`MAX_SOURCE_DIMENSION_PX`) und maximal **`25 Megapixel`** (`MAX_SOURCE_PIXELS = 25_000_000`), sodass manipulierte Header-Bomben (z. B. `20.000 x 20.000 px`) sofort ohne Speichererschopfung abgelehnt werden.
5. **1:1-Zuschnitt, adaptive WebP-Kompression & DSGVO-EXIF-Stripping:** Nicht-quadratische Uploads werden serverseitig zentriert auf `1:1` zugeschnitten, ueber `imagecopyresampled()` auf eine transparente TrueColor-Flaeche (`<= 512 x 512 px`) gezeichnet und in einer adaptiven Schleife (`Qualitaet 85 -> 75 -> 65 -> 55 -> 45`, bei Bedarf Kantenlaenge `512 -> 384 -> 256 -> 192 -> 128 -> 64`) garantiert unter `2 MB` als `image/webp` (`RIFF....WEBP`) kodiert. Da GD ausschliesslich frische Pixelpuffer neu kodiert, werden saemtliche EXIF-, GPS- und IPTC-Metadaten automatisch entfernt.
6. **Einheitliche `.webp`-Ablage ausserhalb `public/`, Legacy-Bereinigung & sichere Auslieferung:** Neue Profilbilder werden ausschliesslich unter `var/storage/avatars/<userId>-<16-hex>.webp` abgelegt. Beim Ersetzen, Entfernen, Loeschen (`DeleteUserHandler`) oder Anonymisieren (`ProcessAccountRetentionHandler`) bereinigt `AvatarStorageService::deleteAllForUser()` saemtliche Altdateien desselben Kontos inklusive aelterer `.jpg`-, `.jpeg`-, `.png`- und `.gif`-Dateien. Bestehende Legacy-Dateien werden bis zur Ersetzung weiterhin sauber ausgeliefert; `GET /account/avatar/{userId}` sendet `Content-Type` (bei neuen Uploads `image/webp`), `X-Content-Type-Options: nosniff` und `Cache-Control: private, max-age=3600`, waehrend `GET /kiosk/{facilityId}/avatar/{userId}` seit Phase 29A (`S1-09`) strikt `Cache-Control: no-store, private` und `Pragma: no-cache` liefert.

### Organisations- & Einrichtungs-Logos (`BrandLogoImageProcessor`, Phase 21-1 / 21A)

Die Logo-Verwaltung fuer Organisationen (`carriers`) und optionale Einrichtungs-Logos (`facility`) nutzt eine eigene, noch strengere Sicherheits- und GD-Pipeline (`App\SharedKernel\Infrastructure\Image\BrandLogoImageProcessor`, `ProcessedBrandLogo`, `App\Facility\Infrastructure\Storage\BrandLogoStorageService` und `App\Facility\Infrastructure\Http\BrandLogoController`):

- **Multi-Plattform-Migration (`migrations/Version20261230100000.php`):** Idempotent (`hasTable`/`hasColumn`-Guards, inkl. `down()`) fuer MariaDB/MySQL und SQLite:
  - `carriers`: `logo_filename VARCHAR(120) DEFAULT NULL`, `logo_updated_at DATETIME DEFAULT NULL`, `logo_placement_order VARCHAR(32) DEFAULT 'carrier_left' NOT NULL` (backed Enum `App\Contracts\Facility\BrandLogoPlacementOrder`: `carrier_left` | `facility_left`).
  - `facility`: `logo_filename VARCHAR(120) DEFAULT NULL`, `logo_updated_at DATETIME DEFAULT NULL`.
- **Strenge Format- & Polyglot-Abwehr (`BrandLogoImageProcessor`):**
  1. **Rohdatei-Obergrenze:** Maximal **`2 MiB`** (`MAX_RAW_UPLOAD_BYTES = 2_097_152`); leere Dateien sowie `UPLOAD_ERR_INI_SIZE` / `UPLOAD_ERR_FORM_SIZE` werden mit klarer deutscher Fehlermeldung abgewiesen.
  2. **Explizite Sperrliste vor dem Dekodieren:** Normalisierte Header-Pruefung (BOM-/Whitespace-bereinigt ueber die ersten `2048` Bytes) lehnt **SVG** (`image/svg+xml`, `image/svg`, `<?xml`, `<!doctype svg`, `<svg`), **PHP**, **HTML** und **`<script>`**-Payloads sowie **JPEG**, **GIF**, **BMP**, **AVIF**, **ICO**, beschaedigte Dateien und **animiertes WebP** (Chunk-Scan auf `ANIM`/`ANMF` sowie `VP8X`-Animationsflag `0x02`) strikt ab.
  3. **Dreifache Formatpruefung (nur PNG & statisches WebP):** Verifiziert zwingend Magic Bytes (`\x89PNG\r\n\x1A\n` bzw. `RIFF....WEBP`), `finfo(FILEINFO_MIME_TYPE)` (`image/png` bzw. `image/webp`) und `getimagesizefromstring()` (`IMAGETYPE_PNG` bzw. `IMAGETYPE_WEBP`).
  4. **Dimensions- & RAM-Schutz:** Erzwingt vor jeder GD-Pixelallokation sichere Grenzen von **`32 x 32` bis `2048 x 2048` Pixel** (`MIN_SOURCE_DIMENSION_PX = 32`, `MAX_SOURCE_DIMENSION_PX = 2_048`, Konstante `MAX_SOURCE_PIXELS = 4_194_304` = `4,19 MP`).
  5. **Serverseitiges Re-Encoding zu kanonischem Alpha-PNG:** Dekodiert ueber `imagecreatefrompng()` / `imagecreatefromwebp()` in einer sofort im `finally`-Block geloeschten temporaeren Datei, konvertiert Paletten-PNGs nach TrueColor, skaliert proportional in den Zielrahmen **`600 x 240` px** (ohne Hochskalieren), legt eine transparente TrueColor-Flaeche (`imagealphablending(false)`, `imagesavealpha(true)`) an und kodiert verlustfrei als reines **Alpha-PNG** (`imagepng()`, Kompressionsstufe `6`). Dadurch werden saemtliche Metadaten und potenzielle Polyglot-Anhaenge vollstaendig entfernt und 100 % Browser- sowie Dompdf-Kompatibilitaet garantiert.
- **Isolierte Ablage ausserhalb `public/` & Path-Traversal-Schutz (`BrandLogoStorageService`):**
  - Konfiguriert ueber Parameter `app.logo_storage_dir: '%kernel.project_dir%/var/storage/logos'` (in `when@test`: `'%kernel.cache_dir%/test_logos'`).
  - Dateinamen folgen strikt dem Muster `carrier-<uuid>-<16-hex>.png` bzw. `facility-<uuid>-<16-hex>.png`; `buildSafePath()` weist `/`, `\`, `..` sowie alles ausserhalb `/^(?:carrier|facility)-[a-f0-9-]+\.png$/i` ab. Beim Ersetzen oder Loeschen werden alte/verwaiste Dateien desselben Mandanten (`deleteStaleFiles()` / `deleteAllForCarrier()` / `deleteAllForFacility()`) entfernt.
  - Fuer Dompdf (`isRemoteEnabled = false`) liest `readDataUri()` ausschliesslich gepruefte PNG-Dateien (`PNG_SIGNATURE`-Check) lokal von der Platte als `data:image/png;base64,...`.
- **Authentifizierte Auslieferung & Header (`BrandLogoController::createPngResponse()`):**
  - `GET /carriers/{id}/logo` (`app_carrier_logo`) und `GET /facilities/{id}/logo` (`app_facility_logo`) setzen verbindlich: `Content-Type: image/png`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, max-age=3600` und `Content-Disposition: inline`.
- **RBAC, Cross-Tenant-`403`-Isolation, CSRF & Kiosk-Hard-Firewall:**
  - **Traeger-Branding verwalten (`GET /carriers/{id}/branding`, `POST .../branding/placement`, `POST .../logo`, `POST .../logo/delete`):** Erfordert `Permission::CarrierManage` (`ROLE_SUPER_ADMIN`, `ROLE_ADMIN`) oder `ROLE_CARRIER` mit exakt passender `carrierId` (alle anderen und fremde Traeger -> `HTTP 403 Forbidden`). Alle POST-Endpunkte sind CSRF-geschuetzt (`carrier_branding_placement_{id}`, `carrier_logo_upload_{id}`, `carrier_logo_delete_{id}`).
  - **Traeger-Logo abrufen (`GET /carriers/{id}/logo`):** Erfordert aktiven authentifizierten Akteur sowie `isSystemAdmin()`, passende `carrierId` oder eine Einrichtung des Akteurs (`getFacilityId()`), die diesem Traeger zugeordnet ist (sonst `HTTP 403 Forbidden`).
  - **Einrichtungs-Logo verwalten (`POST /facilities/{id}/logo`, `POST /facilities/{id}/logo/delete`):** Geschuetzt durch `Permission::FacilityManageSettings` + `FacilityAccessSubject` (fremde Traeger, nicht zugewiesene Regionalleitungen, `ROLE_PLANER` und `ROLE_MITARBEITER` -> `HTTP 403 Forbidden`) sowie CSRF (`facility_logo_upload_{id}`, `facility_logo_delete_{id}`).
  - **Einrichtungs-Logo abrufen (`GET /facilities/{id}/logo`):** Erfordert aktiven authentifizierten Akteur sowie `isSystemAdmin()` oder `Permission::FacilityView` auf `FacilityAccessSubject` (fremde Mandanten -> `HTTP 403 Forbidden`).
  - **Kiosk-Hard-Firewall:** `DoctrineBrandLogoProvider::doResolveCurrent()` gibt fuer alle Routen mit Praefix `app_kiosk_` explizit `BrandLogoContext::empty()` zurueck, sodass authentifizierte Web-Logo-URLs niemals auf isolierten Kiosk-PIN-Seiten offengelegt werden.
- **Audit-Events (`SecurityAuditAction`):**
  - `CarrierLogoUpdated` (`'carrier.logo_updated'`, Metadata: `replaced_existing`)
  - `CarrierLogoDeleted` (`'carrier.logo_deleted'`)
  - `CarrierLogoPlacementUpdated` (`'carrier.logo_placement_updated'`, Metadata: `placement_order`)
  - `FacilityLogoUpdated` (`'facility.logo_updated'`, Metadata: `replaced_existing`)
  - `FacilityLogoDeleted` (`'facility.logo_deleted'`)
- **Tests:** `tests/Unit/Facility/BrandLogoImageProcessorTest.php`, `tests/Unit/Facility/BrandLogoContextTest.php` und `tests/Functional/Facility/BrandLogoWorkflowTest.php`.

---

## 8. Admin-Benachrichtigungs-Ruhe & Internes Support-/Bug-Ticketsystem (Phase 21-3 / 21C)

### Multi-Plattform-Migration (`migrations/Version20261231100000.php`)

Die idempotente Migration (`hasTable`/`hasColumn`/`hasIndex`-Guards, inklusive vollstaendiger `down()`-Methode) unterstuetzt **MariaDB/MySQL** (`InnoDB`, `utf8mb4_unicode_ci`) und **SQLite**:

- **`app_user.receive_admin_facility_notifications`:** `TINYINT(1) DEFAULT 0 NOT NULL` (MariaDB/MySQL) bzw. `BOOLEAN DEFAULT 0 NOT NULL` (SQLite). Standard **`0` / `false`**: `ROLE_ADMIN` und `ROLE_SUPER_ADMIN` erhalten im Normalbetrieb keine operativen Einrichtungs-Benachrichtigungen mehr (`DoctrineFacilityNotificationRecipientLookup::findOptInAdminUserIds()`).
- **`user_notifications`:** Neue nullable Spalten `reference_type VARCHAR(32) DEFAULT NULL` und `reference_id VARCHAR(36) DEFAULT NULL` mit Index `idx_user_notifications_ref (reference_type, reference_id, is_read)` zur gezielten ticketbezogenen Bereinigung ungelesener Admin-Hinweise ueber `MarkReferencedNotificationsReadInterface::markUnreadReadByReference()`.
- **Neue Tabelle `support_tickets`:**
  - `id VARCHAR(36) PRIMARY KEY`, `ticket_number VARCHAR(32) NOT NULL` (`UNIQUE INDEX uniq_support_tickets_number`, Format `SUP-JJJJ-NNNN`), `category VARCHAR(24) NOT NULL` (`bug` | `usability` | `feature`), `urgency VARCHAR(24) NOT NULL` (`low` | `normal` | `high` | `critical`), `urgency_rank INT NOT NULL` (`10` | `20` | `30` | `40`), `status VARCHAR(24) NOT NULL` (`open` | `in_progress` | `resolved`), `subject VARCHAR(180) NOT NULL`, `description LONGTEXT/CLOB NOT NULL`.
  - Melder- & Kontextfelder: `reporter_user_id VARCHAR(36) NULL`, `reporter_name_snapshot VARCHAR(160) NULL`, `reporter_role_snapshot VARCHAR(64) NOT NULL`, `context_carrier_id VARCHAR(36) NULL`, `context_facility_id VARCHAR(36) NULL`, `context_facility_name VARCHAR(160) NULL`, `context_route VARCHAR(255) NULL`.
  - Bearbeitungs- & Notizfelder: `assigned_admin_user_id VARCHAR(36) NULL`, `in_progress_by_user_id VARCHAR(36) NULL`, `internal_note LONGTEXT/CLOB NULL`, `reporter_reply LONGTEXT/CLOB NULL`, `resolved_by_user_id VARCHAR(36) NULL`, `resolved_at DATETIME NULL`, `created_at DATETIME NOT NULL`, `updated_at DATETIME NOT NULL`.
  - Indizes: `idx_support_tickets_status_urgency_created (status, urgency_rank, created_at)`, `idx_support_tickets_assigned_status_urgency (assigned_admin_user_id, status, urgency_rank)`, `idx_support_tickets_reporter_created (reporter_user_id, created_at)`.
- **Neue Tabelle `support_tags`:** `id VARCHAR(36) PRIMARY KEY`, `name VARCHAR(50) NOT NULL`, `slug VARCHAR(60) NOT NULL` (`UNIQUE INDEX uniq_support_tags_slug`), `created_at DATETIME NOT NULL`.
- **Neue Pivot-Tabelle `support_ticket_tags`:** `ticket_id VARCHAR(36) NOT NULL`, `tag_id VARCHAR(36) NOT NULL`, `PRIMARY KEY(ticket_id, tag_id)`, `INDEX idx_support_ticket_tags_tag (tag_id)`.

### Multi-Plattform-Migration Phase 22-1 (`migrations/Version20270101100000.php`)

Die idempotente Ergaenzungsmigration (`hasTable`/`hasColumn`-Guards, inkl. `down()`) erweitert das Support-Schema fuer **MariaDB/MySQL** (`InnoDB`, `utf8mb4_unicode_ci`) und **SQLite**:

- **`support_tickets.resolved_by_reporter`:** `TINYINT(1) DEFAULT 0 NOT NULL` (MariaDB/MySQL) bzw. `BOOLEAN DEFAULT 0 NOT NULL` (SQLite). Kennzeichnet Self-Resolve durch die meldende Person; wird beim erneuten Oeffnen (`open` / `in_progress`) oder beim Abschluss durch einen Admin in `SupportTicketEntity::changeStatus()` explizit auf `false` zurueckgesetzt.
- **Neue Tabelle `support_ticket_messages`:**
  - `id VARCHAR(36) PRIMARY KEY`, `ticket_id VARCHAR(36) NOT NULL`, `author_user_id VARCHAR(36) NULL`, `author_name_snapshot VARCHAR(160) NULL`, `author_side VARCHAR(16) NOT NULL` (Enum `SupportTicketMessageAuthorSide`: `'reporter'` | `'admin'`), `body LONGTEXT/CLOB NOT NULL`, `created_at DATETIME NOT NULL` (UTC).
  - Indizes: `idx_support_ticket_messages_ticket_created (ticket_id, created_at)`, `idx_support_ticket_messages_author (author_user_id)`.

### Deptrac-Architektur, RBAC & Kiosk-Hard-Firewall

- **Vertical Slice `src/Support/` & `deptrac.yaml`:** Neue Layer `SupportDomain` (`src/Support/Domain/.*`) und `Support` (`src/Support/.*` ohne `Domain`). Cross-Slice-Kommunikation laeuft ausschliesslich ueber `src/Contracts/` (`AssignedSupportTicketLookupInterface`, `AssignedSupportTicketSummary`, `SupportTicketUserCleanupInterface`, `AdminDirectoryLookupInterface`, `AdminAccountSummary`, `MarkReferencedNotificationsReadInterface`).
- **RBAC-Durchsetzung & Ownership-/Closed-Ticket-Guards:**
  - `SupportController` (`GET|POST /support`, `POST /support/{id}/messages`, `POST /support/{id}/resolve`): `#[IsGranted('ROLE_USER')]`, eigene CSRF-Tokens (`support_ticket_submit`, `support_ticket_message_{id}`, `support_ticket_resolve_{id}`); `buildReporterOverviewData()` / `listForReporter()` liefern strikt ausschliesslich eigene Tickets des angemeldeten `UserId` (`filter=active|resolved|all`, Standard `active`).
  - **Strikter Ownership-Guard (`HTTP 403`):** Sowohl `SupportTicketService::postReporterMessage()` als auch `resolveByReporter()` pruefen `$ticket->getReporterUserId()?->equals($actor->getActorUserId())`. Fremde Nutzer sowie Admins/Superadmins, die die Reporter-Routen fuer ein fremdes Ticket aufrufen, erhalten `SupportTicketAccessDeniedException` -> `HTTP 403 Forbidden`.
  - **Closed-Ticket-Guard (kein `409`, Flash + `302`):** Nachrichten an ein bereits erledigtes Ticket (`SupportTicketStatus::Resolved`) werden in `postReporterMessage()` und `postAdminMessage()` serverseitig mit `SupportTicketValidationException` abgewiesen; beide Controller setzen einen Fehler-Flash und leiten per `302` zurueck (die Nachricht wird nicht gespeichert; es wird bewusst kein `HTTP 409` zurueckgegeben). `resolveByReporter()` ist bei bereits erledigten Tickets idempotent (`alreadyResolved: true`, Info-Flash und `302`). Nachrichten und optionale `closing_note` sind auf `MESSAGE_MAX_LENGTH = 4000` Zeichen begrenzt.
  - `AdminSupportController` (`GET /admin/support`, `GET|POST /admin/support/{id}`, `POST /admin/support/{id}/messages`, `POST /admin/support/tags/{id}/rename`, `POST /admin/support/tags/{id}/delete`): zusaetzlicher Server-Guard `requireSystemAdmin()` -> `HTTP 403 Forbidden` fuer alle Rollen ausser `ROLE_ADMIN` und `ROLE_SUPER_ADMIN`; alle POST-Aktionen mit ticket- bzw. tag-spezifischem CSRF-Token (`admin_support_update_{id}`, `admin_support_message_{id}`, `admin_support_tag_rename_{id}`, `admin_support_tag_delete_{id}`).
- **Kiosk-Hard-Firewall:** Weder `/support`, `/support/{id}/messages`, `/support/{id}/resolve` noch `/admin/support*` sind in der Allowlist von `KioskSessionRestrictionSubscriber` enthalten (direkte Aufrufe im Kiosk-PIN-Modus liefern `HTTP 403 Forbidden`). Da saemtliche Kiosk-Templates `{% block app_chrome %}{% endblock %}` ueberschreiben, enthaelt `/kiosk/{facilityId}/punch` keinerlei Support-Links.

### Strikte Trennung von `internal_note` vs. `reporter_reply` / Chat & Route-Sanitizing

- **`internal_note` vs. `reporter_reply` & `support_ticket_messages`:** Alle drei Bereiche sind im Datenmodell, in `SupportTicketEntity` / `SupportTicketMessageEntity` und in den Templates hart getrennt. `templates/support/index.html.twig` rendert ausschliesslich `ticket.reporterReply` sowie `messagesByTicketId[ticket.id]` und greift niemals auf `ticket.internalNote` zu. `NotificationType::SupportTicketResolved` uebernimmt ebenfalls ausschliesslich einen gekuerzten Auszug aus `reporterReply` (max. `260` Zeichen).
- **Sanitized `context_route` & Same-Origin-`Referer`-Fallback (`SupportContextRouteSanitizer::sanitize()`, `SupportController::resolveInitialContextRoute()`):**
  - Entfernt zwingend Query-Strings (`?...`) und Fragments (`#...`), sodass keine Reset-/Einmal-Tokens, Filter-IDs oder sensiblen Parameter persistiert werden. Erzwingt einen strikt relativen internen Pfad (fuehrendes `/`, kein `//`, kein `\`, kein `..`, keine Steuerzeichen/Whitespace, erlaubtes Pfad-Zeichenset, max. `255` Zeichen).
  - **Ausschlussliste (`isExcludedRoute()`):** `/support`, `/support/*`, `/admin/support`, `/admin/support/*`, `/login`, `/login/*`, `/kiosk` und `/kiosk/*` werden vollstaendig abgelehnt (auch als `?from=` in `_app_sidebar.html.twig` und `_app_topbar.html.twig` bereits ausgeblendet).
  - **Strikter Same-Origin-`Referer`-Fallback:** Fehlt `?from=`, wertet `resolveInitialContextRoute()` den `Referer`-Header nur dann aus, wenn er keine `user`/`pass`-Komponente enthaelt und `scheme`, `host` und effektiver `port` exakt mit dem aktuellen Request uebereinstimmen; erst danach wird `$parsed['path']` durch `SupportContextRouteSanitizer::sanitize()` gefiltert. Externe Referer werden still verworfen. Beim Tab-Wechsel (`?filter=active|resolved|all`) und nach `422`-Validierungsfehlern bleibt der sanierte `from`-Wert erhalten.
- **Tag-Normalisierung (`SupportTagNormalizer`):** Reduziert Mehrfach-Whitespace, begrenzt Namen auf `50` und Slugs auf `60` Zeichen, transliteriert deutsche Umlaute (`ae`, `oe`, `ue`, `ss`) und dedupliziert kommagetrennte Inline-Tags anhand des eindeutigen Slugs.

### Benachrichtigungen, System-Mail-Routing & Single-Source-of-Truth-Bereinigung

- **Admin-Benachrichtigungs-Ruhe:** `AbsenceRequests` (`SubmitAbsenceRequestHandler`, `RequestAbsenceCancellationHandler`, `SubmitRemoteWorkRequestHandler`, `SubmitTimeCorrectionRequestHandler`) sowie `ShiftPlanning` (`ShiftChangeProposalService`) adressieren ueber `findPlannerAndLeitungUserIds()` nur noch aktive Admins, die `receive_admin_facility_notifications = true` explizit aktiviert haben. `LeadApprovalEmergencyFallback` bleibt davon unberuehrt immer aktiv.
- **Support-Benachrichtigungen (`NotificationType`, `NotificationMailPolicy` & `UserMailPreferences`):**
  - Neue Notification-Typen: `SupportTicketCreated` (`'support_ticket_created'`, Badge `warning`), `SupportTicketAssigned` (`'support_ticket_assigned'`, Badge `info`), `SupportTicketResolved` (`'support_ticket_resolved'`, Badge `success`), `SupportTicketAdminReplied` (`'support_ticket_admin_replied'`, Badge `info`, Action-URL `/support?filter=active#ticket-{id}`) und `SupportTicketReporterReplied` (`'support_ticket_reporter_replied'`, Badge `warning`, Action-URL `/admin/support/{id}#messages`). Alle fuenf setzen `NotificationDispatchItem::$isSystemLevelMail = true`.
  - **Gezieltes Routing bei Melder-Antworten:** Ist `assigned_admin_user_id` gesetzt und gehoert zu einem aktiven Admin, erhaelt ausschliesslich dieser Admin `SupportTicketReporterReplied`; andernfalls werden alle aktiven Admins benachrichtigt (unter Ausschluss des meldenden Akteurs selbst).
  - **E-Mail-Gating (`NotificationMailPolicy`):** `SupportTicketCreated`, `SupportTicketAssigned` und `SupportTicketReporterReplied` laufen ueber `MailTriggerType::Notifications`, werden jedoch gezielt durch `UserMailPreferences::$receiveSupportTicketEmails` (Default `true`, nur fuer Admins unter `/account/security` speicherbar) gesteuert. `SupportTicketResolved` und `SupportTicketAdminReplied` nutzen `MailTriggerType::RequestDecisions` und pruefen `allowsTrigger()`. Alle fuenf unterliegen strikt `isActive`, `isFictionalEmail` und `FictionalEmailGuard`.
  - **Globale Admin-Benachrichtigungs-Bereinigung:** Beim Statuswechsel auf `Resolved` durch einen Admin (`updateTicketByAdmin()`) wie auch beim Self-Resolve durch den Melder (`resolveByReporter()`) ruft `SupportTicketService` `MarkReferencedNotificationsReadInterface::markUnreadReadByReference('support_ticket', $ticket->getId())` auf (bereinigt ungelesene Admin-Benachrichtigungen ueber alle Admin-Konten hinweg; beim Admin-Resolve noch vor dem Versand der Erledigt-Benachrichtigung an die meldende Person).

### DSGVO-Anonymisierungs-Hooks (`SupportTicketUserCleanupInterface`)

Um die Fehlerhistorie ohne Personenbezug zu erhalten, bereinigt `DoctrineSupportTicketRepository` Ticket- und Nachrichten-Referenzen bei Konten-Ereignissen:

- **`DeleteUserHandler`:** `anonymizeReporter($userId)` (setzt in `support_tickets` `reporter_user_id = NULL`, `reporter_name_snapshot = NULL` **sowie** in `support_ticket_messages` `author_user_id = NULL`, `author_name_snapshot = NULL` -> Anzeige `"Geloeschtes Konto"`) **und** `unassignAdmin($userId, clearResolvedBy: true)` (setzt `assigned_admin_user_id`, `in_progress_by_user_id` und `resolved_by_user_id` auf `NULL`, Anzeige `"ehem. Admin"`).
- **`ProcessAccountRetentionHandler`:** Bei Finalisierung abgelaufener Austrittsdaten (`lock_expired`): `unassignAdmin($userId)`. Bei DSGVO-Anonymisierung (`anonymize`): `anonymizeReporter($userId)` (inkl. `support_ticket_messages`) und `unassignAdmin($userId, clearResolvedBy: true)`.
- **`ToggleUserActiveHandler`:** Bei Deaktivierung: `unassignAdmin($userId)`.
- **`UpdateUserHandler`:** Sobald `!$user->isSystemAdmin()`: `unassignAdmin($userId)`.

### Neue `SecurityAuditAction`-Events

- `SupportTicketCreated` (`'support.ticket_created'`): Metadata `ticket_number`, `category`, `urgency`, `context_route`.
- `SupportTicketUpdated` (`'support.ticket_updated'`): Metadata `ticket_number`, `status`, `urgency`, `assigned_admin_user_id`, `tag_count`.
- `SupportTicketResolved` (`'support.ticket_resolved'`): identische Metadata beim Wechsel auf `Erledigt`.
- `SupportTicketMessagePosted` (`'support.ticket_message_posted'`): Metadata `ticket_number`, `author_side` (`'reporter'` | `'admin'`), `message_id`.
- `SupportTicketSelfResolved` (`'support.ticket_self_resolved'`): Metadata `ticket_number`, `has_closing_note`.
- `SupportTagDeleted` (`'support.tag_deleted'`): Metadata `tag_name`.
- Zusaetzlich protokolliert `AccountSecurityController::updateMailPreferences()` fuer System-Admins `receive_admin_facility_notifications` (und `receive_support_ticket_emails`) im bestehenden Event `account.mail_preferences_updated`.

### Tests

- `tests/Unit/Support/SupportDomainTest.php` (inkl. Route-Sanitizer-Ausschlussliste & Message-Author-Side)
- `tests/Functional/Support/SupportTicketsAndAdminSilenceWorkflowTest.php` (inkl. Herkunftsseiten-Prefill/Same-Origin-Referer, Zwei-Wege-Chat, zielgerichtetem Admin-Routing, Ownership-`403`, Kiosk-`403`, Self-Resolve, Filter-Tabs, Closed-Ticket-Guard und DSGVO-Anonymisierung von `support_ticket_messages`)
- Erweiterungen in `tests/Functional/MigrationsSchemaSyncTest.php`, `tests/Unit/Notifications/Domain/Mail/NotificationMailPolicyTest.php` und `tests/Unit/SharedKernel/AppShellNavigationBuilderTest.php`.

---

## 9. Kostenfreie Elektronische Monats-Unterschrift (EES, Phase 23-1 / 23A & 23B)

Die kostenfreie, revisionssichere Einfache Elektronische Signatur (EES nach eIDAS) fuer abgeschlossene Monats-Zeiterfassungen kommt ohne externe Drittanbieter aus und sichert Integritaet, Nachvollziehbarkeit und Sichtbarkeit rein serverseitig ab.

### Multi-Plattform-Migration (`migrations/Version20270102100000.php`)

Idempotent (`hasTable`/`hasColumn`-Guards, inkl. vollstaendigem `down()`) fuer **MariaDB/MySQL** (`InnoDB`, `utf8mb4_unicode_ci`) und **SQLite**:

- **`carriers`:** `ees_visible_to_carrier` (`DEFAULT 1 NOT NULL`), `ees_visible_to_regional_lead` (`DEFAULT 0 NOT NULL`), `ees_visible_to_facility_lead` (`DEFAULT 0 NOT NULL`).
- **`facility`:** `ees_visible_to_facility_lead` (`DEFAULT 1 NOT NULL`, wirksam ausschliesslich fuer eigenstaendige Einrichtungen ohne `carrier_id`).
- **Neue Append-Only-Tabelle `timesheet_signatures` (`TimesheetSignatureEntity`):**
  - `id VARCHAR(36) PRIMARY KEY`, `facility_id VARCHAR(36) NOT NULL`, `staff_id VARCHAR(36) NOT NULL`, `year INT/INTEGER NOT NULL`, `month INT/INTEGER NOT NULL`, `signer_user_id VARCHAR(36) DEFAULT NULL`, `signer_name_snapshot VARCHAR(160) NOT NULL`, `signed_at_utc DATETIME NOT NULL`, `signed_timezone VARCHAR(64) DEFAULT 'Europe/Berlin' NOT NULL`.
  - `snapshot_version VARCHAR(16) DEFAULT 'v1' NOT NULL`, `snapshot_hash_sha256 VARCHAR(64) NOT NULL`, `snapshot_payload_encrypted LONGTEXT/CLOB NOT NULL` (`#[EncryptedField]`).
  - `confirmation_text VARCHAR(255) NOT NULL`, `signature_mode VARCHAR(24) NOT NULL` (`TimesheetSignatureMode`: `typed_name` | `drawn_canvas`), `signature_typed_name VARCHAR(160) DEFAULT NULL`, `signature_image_filename VARCHAR(120) DEFAULT NULL`.
  - `revision INT/INTEGER DEFAULT 1 NOT NULL`, `superseded_at DATETIME DEFAULT NULL`.
  - Indizes: `idx_ts_sig_lookup (facility_id, staff_id, year, month, superseded_at)` und `idx_ts_sig_facility_month (facility_id, year, month)`.

### Deterministisches kanonisches SHA-256-Snapshot-Hashing (`TimesheetSnapshotHasher`)

- `TimesheetSnapshotHasher::hash(EmployeeTimesheetView $view, string $version = self::SNAPSHOT_VERSION)` erstellt einen deterministischen, versionierten JSON-Snapshot (seit Phase 29C `S2-13`: **`SNAPSHOT_VERSION = 'v2'`**; `LEGACY_SNAPSHOT_VERSION_V1 = 'v1'` bleibt fuer die Verifikation historischer Signaturen vollstaendig erhalten - Details siehe Abschnitt 22):
  - Sortiert `days` nach `isoDate`, `day_credits` nach `[formatted, reason]`, `overtime_credits` nach `id` und alle assoziativen Schluessel rekursiv (`sortAssociativeKeysRecursively()`).
  - Serialisiert mit `JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES` und berechnet einen kleingeschriebenen 64-stelligen Hex-SHA-256-Hash (`hash('sha256', $canonicalJson)`).
  - Umfasst `facility_id`, `staff_id`, `year`, `month`, `uses_tracked_time`, `version`, `totals` (`carryover_from_previous_month_minutes`, `closing_overtime_minutes`, `total_break_minutes`, `total_delta_minutes`, `total_net_minutes`, `total_overtime_credit_minutes`, `total_target_minutes`), `overtime_credits` (`id`, `credit_date_iso`, `is_active`, `minutes`, `reason`) sowie alle abrechnungsrelevanten Tagesfelder (`work_blocks`, `break_minutes`, `break_time_ranges`, `continues_from_previous_day`, `continues_next_day`, `daily_delta_minutes`, `day_credits`, `employee_note`, `has_open_past_punch`, `has_remote_work`, `inactive_reason`, `is_active_day`, `is_auto_break`, `is_unpunched_past_workday`, `iso_date`, `manual_correction_minutes`, `net_minutes`, `remark`, `remote_work_minutes`, `target_minutes`, `tracked_time_used`, `was_retroactively_edited`, `weekly_hours_centi`, `actual_correction_used`).
  - Schliesst volatile Anzeige-Felder (`referenceDateIso`, `isDirty`, `printDensity`, formatierte Strings, UI-Selects) bewusst aus.
- `evaluateStatus()` vergleicht in konstanter Zeit via `hash_equals()` und liefert `TimesheetSignatureStatus::Unsigned`, `Valid` oder `ChangedAfterSignature`.
- **Serverseitige Neuberechnung & Append-Only-Historie (`SignTimesheetHandler`):** Client-Hashs oder -Summen werden niemals vertraut; `SignTimesheetHandler` baut den `EmployeeTimesheetView` serverseitig frisch neu, prueft erst RBAC/Self-Only/Kiosk (`403`) und erst danach den Monatsabschluss (`$today >= $firstDayOfNextMonth`). Bei identischem aktivem Hash wird keine Dubletten-Revision erzeugt (`alreadySigned: true`). Bei Abweichung wird die bisherige Zeile via `markSuperseded($nowUtc)` zeitgestempelt entwertet (niemals geloescht) und eine neue Zeile mit `revision + 1` angelegt.

### Verschluesselung & Schluesselrotation (`snapshot_payload_encrypted`)

- `TimesheetSignatureEntity::$snapshotPayloadEncrypted` traegt `#[App\Contracts\Security\EncryptedField]` und wird von `DoctrineEncryptedFieldListener` transparent im authentifizierten `v2:`-AES-256-GCM-Format gespeichert (Fail-Closed bei Manipulation).
- `ReportingFieldEncryptionRotationParticipant` (`src/Reporting/Infrastructure/Security/ReportingFieldEncryptionRotationParticipant.php`) registriert `'timesheet_signatures' => ['snapshot_payload_encrypted']` fuer `EncryptedTableColumnRotator` in `app:security:rotate-encryption-key` und `/admin/system`.

### GD-PNG-Neu-Kodierung, Blank-Canvas-Ablehnung & isolierte Ablage

- **`SignatureImageProcessor` (`src/SharedKernel/Infrastructure/Image/SignatureImageProcessor.php`):**
  1. Erzwingt `data:image/png;base64,` (`MAX_DATA_URI_LENGTH = 360_000`), striktes `base64_decode(..., true)` und `MAX_RAW_BYTES = 262_144` (`256 KiB`).
  2. Lehnt SVG, XML, PHP, HTML und `<script>`-Payloads im Header (`2048` Bytes, BOM-/Whitespace-bereinigt) ab.
  3. Verifiziert dreifach: PNG-Signatur (`\x89PNG\r\n\x1A\n`), `finfo(FILEINFO_MIME_TYPE) === 'image/png'` und `getimagesizefromstring()` (`IMAGETYPE_PNG`).
  4. Begrenzt Abmessungen auf `100 x 40` bis `1600 x 800` px (`MAX_SOURCE_PIXELS = 1_280_000`).
  5. Weist leere/rein weisse Zeichenflaechen ab (`MIN_STROKE_PIXELS = 15` sichtbare Pixel mit `alpha < 120` und `r < 245 || g < 245 || b < 245`).
  6. Skaliert proportional in maximal `600 x 200` px (ohne Hochskalieren), bewahrt Alpha-Transparenz, entfernt alle Metadaten/Chunks/Polyglots und kodiert verlustfrei als kanonisches PNG (Kompressionsstufe `6`).
- **`SignatureStorageService` (`src/Reporting/Infrastructure/Storage/SignatureStorageService.php`):**
  - Speicherort: Parameter `app.signature_storage_dir: '%kernel.project_dir%/var/storage/signatures'` (in `when@test`: `'%kernel.cache_dir%/test_signatures'`).
  - Zufalls-Dateinamen `sig-<hex32>.png` (leaken niemals Mitarbeiter-/Einrichtungs-UUIDs); strenge Regex-Pruefung `/^sig-[a-f0-9]{32}\.png$/` und Path-Traversal-Sperre in `buildSafePath()`.
  - Append-Only: loescht niemals Unterschriftsgrafiken frueherer Revisionen.
  - Durch `/var/` in `.gitignore` aus Git sowie durch `**/var/**` in `.github/workflows/release.yml` aus FTPS-Deployments ausgeschlossen.

### `TimesheetSignatureVisibilityPolicy` & authentifizierte `no-store`-Grafikauslieferung

- **`TimesheetSignatureVisibilityPolicy` (`src/Reporting/Application/Security/TimesheetSignatureVisibilityPolicy.php`):**
  - `isAuthorizedSigner()`: erfordert aktiven Akteur, **keine** Kiosk-Sitzung, `canAccessFacility()` und `isOwnStaff()`. Niemand darf fuer eine andere Person unterschreiben (`HTTP 403 Forbidden`).
  - `canSign()`: zusaetzlich `$isCompletedMonth === true`.
  - `canViewSignature()`: blockiert inaktive Akteure, Kiosk-Sitzungen und fremde Einrichtungen. Die unterzeichnende Person (`isOwnStaff()`) sieht ihre Signatur **immer**; `isSystemAdmin()` sieht sie immer. Sonst gilt: `UserRole::Carrier` -> `carrier.eesVisibleToCarrier` (Standard `true`); `UserRole::RegionalLead` -> `carrier.eesVisibleToRegionalLead` (Standard `false`); `UserRole::Leitung` -> `facility.eesVisibleToFacilityLead` (eigenstaendig, Standard `true`) bzw. `carrier.eesVisibleToFacilityLead` (mit Organisation, Standard `false`); `UserRole::Planer` und `UserRole::Mitarbeiter` -> immer `false`.
- **`ReportingController::timesheetSignatureImage()` (`GET /facilities/{facilityId}/reports/timesheet/{staffId}/{year}/{month}/signature-image`, optional `?revision=N`):**
  - Prueft Authentifizierung, Kiosk-Session-Marker (`KioskSessionKeys::PUNCH_ONLY_FACILITY_ID`) und `canViewSignature()`; liefert `BinaryFileResponse` mit `Content-Type: image/png`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store, private` und `Content-Disposition: inline`.

### Cross-Slice-Aenderungserkennung & `SecurityAuditAction`-Events

- **Deptrac-konformer Contract (`src/Contracts/Reporting/TimesheetSignatureChangeNotifierInterface.php`):** Gebunden auf `DoctrineTimesheetSignatureChangeNotifier` (`config/services.yaml`). Protokolliert bei vorhandener aktiver Signatur `timesheet.modified_after_signature` aus folgenden 14 Handlern (in Phase 28C-2 `M-01` & 28C-Delta um Krankmeldungen, Attestanforderung, Abwesenheits-Ruecknahme, `facilityDayNotices` sowie Wochenplan-Freigaben vervollstaendigt):
  - `DecideAbsenceRequestHandler` (`absence_requests.absence_approved`)
  - `DecideTimeCorrectionRequestHandler` (`absence_requests.time_correction_approved`)
  - `RecordSickLeaveRangeHandler` (`absence_requests.record_sick_leave`)
  - `SubmitSelfSickReportHandler` (`absence_requests.self_sick_report`)
  - `RequestSickCertificateHandler` (`absence_requests.request_sick_certificate`)
  - `DecideAbsenceCancellationHandler` (`absence_requests.approve_cancellation`)
  - `SaveWeekScheduleHandler` (`shift_planning.save_week_schedule`, inkl. `facilityDayNotices`-Aenderungen mit `facility_day_notice_changed: true`)
  - `PublishWeekScheduleHandler` (`shift_planning.publish_week_schedule`, bei Freigabe geaenderter Entwuerfe/Tageshinweise)
  - `PublishMultipleWeeksHandler` (`shift_planning.publish_multiple_weeks`, bei Sammel-Freigabe geaenderter Entwuerfe/Tageshinweise)
  - `GrantOvertimeCreditHandler` (`time_tracking.overtime_credit_granted`)
  - `RevokeOvertimeCreditHandler` (`time_tracking.overtime_credit_revoked`)
  - `RetroactivelyEditTimeRecordHandler` (`time_tracking.retroactive_edit`)
  - `UpdateTimesheetRemarksHandler` (`reporting.timesheet_remarks_updated`)
  - `UpdateEmployeeTimesheetRemarksHandler` (`reporting.employee_timesheet_remarks_updated`)
- **Neue `SecurityAuditAction`-Events:**
  - `TimesheetSigned` (`'timesheet.signed'`): Metadata `facility_id`, `staff_id`, `year`, `month`, `snapshot_version`, `snapshot_hash_sha256`, `signature_mode`, `revision`, `was_resign_after_change: false`.
  - `TimesheetResignedAfterChange` (`'timesheet.resigned_after_change'`): identische Metadata mit `revision >= 2` und `was_resign_after_change: true`.
  - `TimesheetModifiedAfterSignature` (`'timesheet.modified_after_signature'`): Metadata `facility_id`, `staff_id`, `year`, `month`, `source`, `previous_snapshot_hash`, `revision` plus handler-spezifische Kontextfelder.
  - `CarrierEesVisibilityUpdated` (`'carrier.ees_visibility_updated'`): Metadata `previous` und `updated` fuer alle drei Flags.
  - `FacilityEesVisibilityUpdated` (`'facility.ees_visibility_updated'`): Metadata `previous_ees_visible_to_facility_lead`, `updated_ees_visible_to_facility_lead`.
- **Tests:** `tests/Unit/Reporting/TimesheetSnapshotHasherTest.php`, `tests/Unit/Reporting/SignatureImageProcessorTest.php`, `tests/Unit/Reporting/TimesheetSignatureVisibilityPolicyTest.php` und `tests/Functional/Reporting/TimesheetSignatureWorkflowTest.php`.

### Phase 23-2 (23C): Fail-Closed-PDF-Sichtbarkeit, lokale PNG-Einbettung & Audit-Log-Integration

- **Fail-Closed-Sichtbarkeits-Stripping vor Web-, Sammel- & PDF-Rendering:**
  - `BuildEmployeeTimesheetHandler::buildSignatureSummary()` prueft `TimesheetSignatureVisibilityPolicy::canViewSignature()` **zuerst**, noch bevor Status, Hash oder Bild-Data-URIs ausgewertet werden. Ist die Sichtbarkeit verweigert (`!$canViewDetails`), liefert die Methode ein komplett bereinigtes `TimesheetSignatureSummaryView(TimesheetSignatureStatus::Unsigned, canSign: false, canViewSignatureDetails: false, isHiddenByOrgPolicy: false)` zurueck - Status, Pruefsumme, Metadaten und `signatureImageDataUri` werden somit serverseitig vollstaendig entfernt, sodass weder HTML-Ansichten noch Dompdf-PDFs fremde EES-Daten oder Hinweisbanner leaken koennen und nahtlos auf manuelle Unterschriftszeilen zurueckfallen.
  - Fuer die Sammel-Zeiterfassung prueft `TimesheetSignatureVisibilityPolicy::canViewFacilitySignatures()` die einrichtungsweite Sichtbarkeit (ohne persoenliche Eigenblatt-Ausnahme) und steuert `BulkMonthlyTimesheetView::$canViewSignatureCounts` sowie die Zaehler `signedSignatureCount`, `changedSignatureCount` und `unsignedSignatureCount` in `BuildBulkMonthlyTimesheetHandler`. Rollen ohne einrichtungsweite Einsicht erhalten `canViewSignatureCounts = false` und durchgaengig `0`-Zaehler.
- **Lokale PNG-Einbettung bei `Dompdf` (`isRemoteEnabled = false`):**
  - `BuildEmployeeTimesheetQuery::$includeSignatureImageDataUri` und `BuildBulkMonthlyTimesheetQuery::$includeSignatureImageDataUri` stehen standardmaessig auf `false` und werden ausschliesslich in `ReportingController::timesheetPdf()` und `ReportingController::timesheetBulkPdf()` auf `true` gesetzt.
  - `BuildEmployeeTimesheetHandler` bettet das gezeichnete PNG ausschliesslich dann ein, wenn `$includeSignatureImageDataUri === true`, `$canViewDetails === true`, `$status !== TimesheetSignatureStatus::Unsigned` und `signatureMode === TimesheetSignatureMode::DrawnCanvas` gilt, indem `SignatureStorageService::readDataUri()` die lokale GD-normalisierte Datei ueber `buildSafePath()` (`/^sig-[a-f0-9]{32}\.png$/`, ohne Traversal-Segmente) und `PNG_SIGNATURE`-Pruefung (`\x89PNG\r\n\x1A\n`) als `data:image/png;base64,...` einliest. `DompdfDocumentRenderer` arbeitet weiterhin strikt mit `isRemoteEnabled = false`, `isPhpEnabled = false` und `isJavascriptEnabled = false`.
- **Menschenlesbare EES-Audit-Log-Integration (`/admin/audit-log`):**
  - `SecurityAuditAction::eesActionValues()` buendelt alle 5 EES-Aktionen (`timesheet.signed`, `timesheet.resigned_after_change`, `timesheet.modified_after_signature`, `carrier.ees_visibility_updated`, `facility.ees_visibility_updated`) fuer den Kategoriefilter `?category=ees` in `templates/identity/audit_log.html.twig` (`"Elektronische Unterschriften (EES)"`), unterstuetzt durch `SecurityAuditLogRepositoryInterface::findLatest(..., ?array $actionFilters = null)` / `DoctrineSecurityAuditLogRepository`.
  - `AuditLogController::formatMetadataSummary()` bereitet die JSON-Metadaten aller 5 EES-Aktionen in datenschutzsichere, menschenlesbare deutsche Zeilen auf (z. B. `Monat: MM/YYYY`, `Revision`, `Verfahren`, verkuerzter `Hash` mit `snapshot_version`, `Quelle` der nachtraeglichen Aenderung sowie Vorher-/Nachher-Flags fuer Traeger, Regional- und Einrichtungsleitung - ohne Roh-Signaturgrafiken oder sensible Payload-Inhalte auszugeben).
- **Tests (Phase 23-2):** Erweiterungen in `tests/Unit/Reporting/TimesheetSignatureVisibilityPolicyTest.php` (`canViewFacilitySignatures()`-Matrix) und `tests/Functional/Reporting/TimesheetSignatureWorkflowTest.php` (End-to-End-Pruefung fuer Einzel- und Sammel-PDF im Status `valid` und `changed_after_signature`, Phase-21A-Markenlogo-Kombination, striktes Fail-Closed-Verhalten ohne EES-Leckage bei deaktivierter Richtlinie sowie `/admin/audit-log?category=ees`).

---

## 10. Phase 24A: Planungs-Fundament (Zero-Migration, Zero-New-Route & Payload-Validierung)

Phase 24A erweitert ausschliesslich bestehende verschluesselte JSON-Nutzdaten und vorhandene Endpunkte (keine neue Datenbank-Migration, keine neue Symfony-Route, keine Aenderung an RBAC- oder CSRF-Grenzen):

- **Serialisierte JSON-Felder innerhalb bestehender `#[EncryptedField]`-Spalten:**
  - `employee_week_entries.days_data`: `planning_status` (`App\Contracts\Workspace\PlanningCellState`: `auto` | `manual` | `pinned`), in `WorkspaceSnapshotSerializer` strikt via `PlanningCellState::tryFrom()` validiert (`InvalidWorkspaceArchiveException` bei manipuliertem Archivwert).
  - `staff_members.extended_profile_json`: `default_distribution_mode` (`DailyDistributionMode`: `even` | `custom_fixed`) und `default_fixed_weekday_hours` (Tage `1-7`, je `0,0-12,0 h`, Summenpruefung gegen `weekly_hours` mit Toleranz `0,05 h`), in `StaffExtendedProfileCodec` und `StaffMemberRecord` strikt validiert.
- **Bestehende CSRF- & Sperr-Guards wiederverwendet:**
  - Der `"Trotzdem freigeben?"`-Dialog (`#schedule-publish-warnings-dialog`) sendet ausschliesslich das optionale Boolean-Feld `confirm_warnings` (`0`/`1`) ueber das bestehende CSRF-geschuetzte Freigabe-Formular (`publishCsrfTokenId`).
  - Zell-Sperren (`data-cell-locked="1"`) sind rein unterstuetzende UX im Frontend; serverseitige Schreibschutz- und Abordnungspruefungen bleiben unveraendert in `SaveWeekScheduleHandler` und `FillRemainingWeekScheduleHandler` verankert.
  - Die neuen Frontend-Daten (`dailyTargetNetMinutes`, `planningStatus`, `pinnedCellCount`, `breakCalculationMode`) respektieren die bestehende Sichtbarkeitstrennung (`pinnedCellCount` wird fuer `ROLE_MITARBEITER` auf `0` gehalten).
- **Absicherung durch Tests:** `tests/Unit/ShiftPlanning/Domain/AutoShiftDurationCalculatorTest.php`, `tests/Unit/ShiftPlanning/Domain/CrossWeekRestPeriodCheckerTest.php`, `tests/Unit/ShiftPlanning/Domain/PlanningCellStateTest.php`, `tests/Functional/ShiftPlanning/ScheduleWorkflowTest.php` sowie die 3 Node-Unit-Testsuiten `tests/Frontend/{auto-duration,planning-tools,undo-history}.test.ts`.

---

## 11. Phase 24B-1: Zeitvorlagen-Migration, verschluesselte Profilfelder & JSON-API-Guards

Phase 24B-1 fuehrt einrichtungsweite Standard-Zeitvorlagen sowie persoenliche Mitarbeiter-Zeitvorlagen ueber vier CSRF-geschuetzte JSON-Endpunkte ein und sichert alle Ein- und Ausgaben nach dem Prinzip Defense in Depth ab:

- **Multi-Plattform-Migration (`migrations/Version20270103100000.php`):**
  - Ergaenzt `facility` idempotent (`hasTable`/`hasColumn`-Guards, inkl. vollstaendiger `down()`-Methode) um die nullable Spalte **`shift_time_templates_json`** (`CLOB DEFAULT NULL` auf SQLite, `JSON DEFAULT NULL` auf MariaDB/MySQL). Enthaelt ausschliesslich nicht-personenbezogene Einrichtungs-Standardzeitvorlagen (`id`, `label`, `mode`, `startTime`, `endTime`, `sortOrder`).
  - Anbindung ueber `FacilityEntity::getShiftTimeTemplates()` / `replaceShiftTimeTemplates()`, `FacilitySummary::$shiftTimeTemplates`, `DoctrineFacilityDirectory` sowie das Deptrac-konforme Contract-Interface `FacilityShiftTimeTemplatesUpdaterInterface` -> `FacilityShiftTimeTemplatesUpdater` (ohne Cross-Slice-Zugriff).
- **Verschluesselte persoenliche Zeitvorlagen in `staff_members.extended_profile_json`:**
  - Persoenliche Zeitvorlagen liegen ohne weitere Datenbankspalte innerhalb des bereits mit `#[EncryptedField]` (AES-256-GCM, `v2:`) verschluesselten JSON-Felds `staff_members.extended_profile_json` unter dem Schluessel **`shift_time_templates`**.
  - `StaffExtendedProfileCodec` validiert beim Entschluesseln strikt ueber `ShiftTimeTemplateRecord::fromArrayList()` (`InvalidWorkspaceArchiveException` bei ungueltigen Eintraegen oder Nicht-Listen).
  - `StaffMemberRecord::withShiftTimeTemplates()`, `WorkspaceSnapshotSerializer`, `StaffMemberEntity`, `UpdateStaffMemberHandler` und `TransferStaffMemberHandler` erhalten bestehende persoenliche Zeitvorlagen vollstaendig bei Stammdaten-Updates und dauerhaften Versetzungen; `FacilityDataExporter` nimmt `shift_time_templates` der Einrichtung in den AES-256-ZIP-Datenexport auf (0 Secrets/Zugangsdaten).
- **Strikte Domaenenvalidierung (`ShiftTimeTemplateRecord`, `ShiftTimeTemplateMode`):**
  - In `config/services.yaml` ist `ShiftTimeTemplateRecord` vom Autowiring ausgeschlossen.
  - Erzwingt maximal **`12` Vorlagen pro Bereich** (`MAX_TEMPLATES_PER_SCOPE`), eindeutige IDs (`/^[a-zA-Z0-9_-]{1,36}$/`), Bezeichnung `1..32` Zeichen (`MAX_LABEL_LENGTH`), nicht-negative `sortOrder` sowie striktes `HH:MM`-Format (`00:00-23:59`).
  - Modus-Invarianten: `start_only` erzwingt `startTime` und verbietet `endTime`; `end_only` erzwingt `endTime` und verbietet `startTime`; `fixed_range` erzwingt beide Zeiten mit `endTime > startTime`. Ungueltige JSON-Payloads oder Verletzungen liefern **`HTTP 422 Unprocessable Entity`**.
- **RBAC-, Mandanten-, CSRF- & Kiosk-Guards (`ShiftTimeTemplateController`):**
  - **CSRF:** Alle vier `POST`-Endpunkte pruefen das einrichtungsgebundene Token `schedule_time_templates_<facilityId>` im Header **`X-CSRF-Token`** (`HTTP 403` bei fehlendem oder ungueltigem Token).
  - **Einrichtungs-Standards (`app_schedule_time_templates_facility_save`, `app_schedule_time_templates_facility_delete`):** Erfordern `Permission::ScheduleEdit` **oder** `Permission::FacilityManageSettings` auf `FacilityAccessSubject::forFacility(...)` (analog `ScheduleViewPolicy::canEditFacilityTimeTemplates()`). Bereichseingeschraenkte `ROLE_PLANER`, `ROLE_MITARBEITER` und fremde Mandanten erhalten **`HTTP 403 Forbidden`**.
  - **Persoenliche Mitarbeiter-Vorlagen (`app_schedule_time_templates_staff_save`, `app_schedule_time_templates_staff_delete`):** Pruefen zunaechst `Permission::ScheduleViewPublic` auf Einrichtungsebene, bei fehlendem Workspace/Mitarbeiter zuerst `denyUnlessCanEditAnyStaffTemplate()` (verhindert Enumeration durch Unberechtigte vor `409`/`404`) und danach `Permission::ScheduleEdit` auf `FacilityAccessSubject::forArea(...)` (bzw. `forFacility(...)` ohne Bereich) sowie CSRF. Bereichseingeschraenkte `ROLE_PLANER` duerfen ausschliesslich eigene Bereiche bearbeiten (`403` fuer fremde Bereiche); `ROLE_MITARBEITER` und fremde Mandanten erhalten durchgaengig **`HTTP 403 Forbidden`**.
  - **Kiosk-Hard-Firewall:** Keine der vier `/facilities/{facilityId}/schedule/time-templates/...`-Routen steht in der Allowlist von `KioskSessionRestrictionSubscriber`; Kiosk-PIN-Sitzungen werden strikt mit **`HTTP 403 Forbidden`** abgewiesen.
  - **Sichtbarkeitstrennung:** `WeekScheduleCalculatorService` liefert `facilityTimeTemplates`, `staffTimeTemplates` und `canEditFacilityTemplates` nur an bearbeitende Rollen (und fuer persoenliche Vorlagen nur pro `canEdit`-Zeile); `ROLE_MITARBEITER` und `?view=simple` erhalten leere Listen und weder Vorlagen-Leiste noch Dialoge.
- **Absicherung durch Tests:** `tests/Unit/Contracts/Workspace/ShiftTimeTemplateRecordTest.php`, `tests/Functional/ShiftPlanning/ShiftTimeTemplateWorkflowTest.php` (CRUD, Reload-Persistenz, Update-Erhalt, `422`-Validierung & 12er-Limit, `403`-RBAC-/Bereichs-/Mandanten-/Kiosk-/CSRF-Isolation, `?view=simple`-Hygiene) sowie `tests/Frontend/{shift-swap,time-templates,planning-tools}.test.ts`.

---

## 12. Phase 24C: Regel-Studio, Regelvorlagen-Migration, JSON-API-Guards & AES-256-Export-Paritaet

Phase 24C fuehrt wiederverwendbare einrichtungsweite Regelvorlagen, nicht-destruktive Mitarbeiter-Zuweisungen und flexible rollierende Regel-Zeitraeume (`RollingRulePeriod`) ein und sichert alle vier neuen JSON-Endpunkte sowie die bestehenden Fairness-/Profil-Endpunkte nach dem Prinzip Defense in Depth ab:

- **Multi-Plattform-Migration (`migrations/Version20270104100000.php`):**
  - Ergaenzt `facility` idempotent (`hasTable`/`hasColumn`-Guards, inkl. vollstaendiger `down()`-Methode) um die nullable Spalte **`rule_templates_json`** (`CLOB DEFAULT NULL` auf SQLite, `JSON DEFAULT NULL` auf MariaDB/MySQL). Enthaelt ausschliesslich nicht-personenbezogene Einrichtungs-Regelvorlagen (`Types::JSON`, bewusst ohne `#[EncryptedField]`).
  - Anbindung ueber `FacilityEntity::$ruleTemplatesJson`, `FacilitySummary::$ruleTemplates`, `DoctrineFacilityDirectory` sowie das Deptrac-konforme Contract-Interface `FacilityRuleTemplatesUpdaterInterface` -> `FacilityRuleTemplatesUpdater`.
- **Persistenz der neuen Profil- und Fairness-Felder (`facility_automation_configs.auto_scheduler_json`):**
  - `FacilityAutomationConfigEntity::$autoSchedulerJson` (`Types::JSON`, unverschluesselt - bewusst ohne `#[EncryptedField]`, enthaelt keine Gesundheits-, Notiz- oder Zugangsdaten) speichert ueber `WorkspaceSnapshotSerializer` die neuen Felder:
    - `employee_profiles[*]`: **`assigned_rule_template_ids`** (`list<string>`, in `EmployeeSchedulingProfileRecord` dedupliziert und ueber `SaveEmployeeSchedulingProfileHandler` sowie `withAssignedRuleTemplateIds()` bei Einzelregel-Updates nicht-destruktiv erhalten).
    - `employee_profiles[*].shift_allowances[*]`: **`rolling_limit_count`** (`?int`, `0..365`) und **`rolling_limit_period`** (`?array{value: int, unit: string}` via `RollingRulePeriod::fromArray()`).
    - `fairness_policy`: **`default_max_early_shifts`**, **`default_early_shift_period`**, **`default_max_late_shifts_limit`**, **`default_late_shift_period`** und **`friday_late_shift_period`**.
  - **Strikte Deserialisierungs-Validierung:** Ungueltige Zeiteinheiten (erlaubt: `days`, `weeks`, `months`), Nicht-Ganzzahlen, Bereichsverletzungen (`days: 1..365`, `weeks: 1..52`, `months: 1..12`), fehlende Pflichtfelder oder widerspruechliche Vorlagen-Regeln werfen `\InvalidArgumentException` bzw. `InvalidWorkspaceArchiveException` (`HTTP 422` in HTTP-Controllern).
  - **Autowiring-Schutz (`config/services.yaml`):** `RollingRulePeriod`, `RuleTemplateRecord`, `EffectiveRollingLimit` und `ResolvedEmployeeRules` sind explizit vom Service-Autowiring ausgeschlossen.
- **Strikte Domaenenvalidierung (`RuleTemplateRecord`, `RulePriority`, `RollingRulePeriod`):**
  - Maximal **`24` Regelvorlagen pro Einrichtung** (`MAX_TEMPLATES_PER_FACILITY`), eindeutige IDs (`/^[a-zA-Z0-9_-]{1,36}$/`), Name `1..40` Zeichen (`MAX_NAME_LENGTH`), optionale Beschreibung `<= 160` Zeichen (`MAX_DESCRIPTION_LENGTH`), nicht-negative `sortOrder`, `RulePriority` (`must` | `should`), `HH:MM`-Zeitformat (`00:00-23:59`, `latestEndTime > earliestStartTime`), mindestens eine gesetzte Regelwirkung.
  - Widerspruchspruefung: `blockedWeekdays` und `preferredWeekdays` duerfen sich nicht ueberschneiden; `excludedShiftTypeIds` und `preferredShiftTypeIds` duerfen sich nicht ueberschneiden; fuer ein rollierendes Limit muessen `maxShiftTypeId`, `maxShiftCount` und `maxShiftPeriod` gemeinsam gesetzt sein.
  - `RuleTemplateService` prueft zusaetzlich gegen die real existierenden Schichttyp-IDs der Einrichtung und bereinigt beim Loeschen einer Vorlage verwaiste Referenzen in den `assignedRuleTemplateIds` des aktuellen Planungsjahres (ohne andere Vorlagen oder Einzelregeln zu veraendern).
- **RBAC-, Bereichs-, Mandanten-, CSRF- & Kiosk-Guards (`RuleStudioController`):**
  - **Cache-Header:** Alle JSON-Antworten setzen `Cache-Control: no-store, private` (`jsonNoStore()`).
  - **CSRF:** Alle vier `POST`-Endpunkte pruefen das einrichtungsgebundene Token **`automation_rule_studio_<facilityId>`** im Header **`X-CSRF-Token`** (`HTTP 403` bei fehlendem oder ungueltigem Token).
  - **Einrichtungsweite Regelvorlagen (`app_automation_rule_template_save`, `app_automation_rule_template_delete`):** Erfordern `Permission::FacilityView`, `AutomationAccessPolicy::canViewAutomation()`, `Permission::ScheduleEdit` auf `FacilityAccessSubject::forFacility(...)` **und** `AutomationAccessPolicy::canManageFacilityRules()`. Bereichseingeschraenkte `ROLE_PLANER`, `ROLE_MITARBEITER` und fremde Mandanten erhalten **`HTTP 403 Forbidden`**.
  - **Mitarbeiter-Zuweisung (`app_automation_rule_template_assign`, `app_automation_rule_template_unassign`):** Erfordern `Permission::FacilityView`, `canViewAutomation()`, `canApplyAutomation()`, `Permission::ScheduleEdit` (auf Einrichtungs- oder erlaubter Bereichsebene) **und** `AutomationAccessPolicy::isStaffEditableByActor()`. Bereichseingeschraenkte `ROLE_PLANER` duerfen ausschliesslich Mitarbeitende ihrer freigegebenen Bereiche zuweisen/entfernen (`403` fuer fremde Bereiche); `ROLE_MITARBEITER` und fremde Mandanten erhalten durchgaengig **`HTTP 403 Forbidden`**. Unbekannte Vorlagen-IDs liefern `404`, nicht geladene Workspaces `409`, Validierungsfehler `422`.
  - **Kiosk-Hard-Firewall:** Keine der `/facilities/{facilityId}/automation*`-Routen steht in der Allowlist von `KioskSessionRestrictionSubscriber`; Kiosk-PIN-Sitzungen werden auf der HTML- wie auf den vier JSON-Routen strikt blockiert (`HTTP 403` bzw. Redirect auf Kiosk-Punch).
- **AES-256-ZIP-Export-Paritaet (`FacilityDataExporter`):**
  - `FacilityDataExporter::buildFullFacilityPayload()` exportiert `facility.json -> rule_templates` (via `RuleTemplateRecord::toArray()`) sowie `facility.json -> automation_by_year` (inkl. `assigned_rule_template_ids`, `rolling_limit_count`, `rolling_limit_period` und der neuen Fairness-Perioden ueber `WorkspaceSnapshotSerializer`) vollstaendig in das AES-256-verschluesselte ZIP-Archiv (0 Secrets/Zugangsdaten).
- **Absicherung durch Tests:** `tests/Unit/Contracts/Workspace/RollingRulePeriodTest.php`, `tests/Unit/Contracts/Workspace/RuleTemplateRecordTest.php`, `tests/Unit/Automation/Domain/Rules/EffectiveEmployeeRulesResolverTest.php`, `tests/Unit/Automation/Domain/Rules/RollingShiftCountEvaluatorTest.php`, `tests/Functional/Automation/RuleStudioWorkflowTest.php` (inkl. Staff-Fokuslink, nicht-destruktivem Assign/Unassign/Delete, `422`-Grenzen, `403`-RBAC-/Bereichs-/Mandanten-/CSRF-/Kiosk-Isolation), `tests/Functional/MigrationsSchemaSyncTest.php`, `tests/Functional/Performance/NPlusOneQueryGuardTest.php` sowie `tests/Frontend/rule-studio-model.test.ts`.

---

## 13. Phase 24D: Live-Recalculate-Endpunkt, Standard-Planungsmodus & Rollender Dienstplan

Phase 24D fuehrt **keine neue Datenbank-Migration** ein: `default_planning_mode` (`rules` | `rolling`, Standard `rules`) und `anchor_year` (Jahresanker fuer `RollingRotationRecord`, `0` oder `2000..2100`) werden strikt validiert innerhalb der bestehenden JSON-Konfiguration `facility_automation_configs.auto_scheduler_json` (`WorkspaceSnapshotSerializer`) gespeichert.

### Live-Recalculate-JSON-Endpunkt (`POST /facilities/{facilityId}/schedule/{year}/{week}/live-recalculate`)

- **Zustandsloses In-Memory-Design (0 ungewollte DB-Schreibzugriffe):**
  - `ScheduleController::liveRecalculate()` (`app_schedule_live_recalculate`, Requirements: `year: '\d{4}'`, `week: '\d{1,2}'`) delegiert ausschliesslich an `FillRemainingWeekScheduleHandler` mit erzwungenem **`replaceAutoGenerated: true`**.
  - Der Handler baut den kombinierten Entwurfs-Snapshot (inkl. ungespeicherter Browser-Zellen) rein im Arbeitsspeicher auf, fuehrt `AutoScheduleFillPortInterface::fillRemainingForWeek()` aus und liefert den berechneten `WeekScheduleView`, `changedCells`, `infoNotes`, `planningMode`, `variationSeed`, `autoGeneratedCount` und `noAlternativeFound` zurueck - **ohne** `workspaceRepository->save()` oder den Veroeffentlichungsstand zu veraendern.
- **RBAC & Bereichs-Isolation (`ROLE_PLANER`):**
  - `denyUnlessCanEditAnyScope()` erfordert `Permission::ScheduleViewPublic` auf Einrichtungsebene sowie mindestens ein `Permission::ScheduleEdit`-Grant (auf Einrichtungs- oder erlaubter Bereichsebene). `ROLE_MITARBEITER` und fremde Mandanten erhalten **`HTTP 403 Forbidden`**.
  - `FillRemainingWeekScheduleHandler` prueft fuer jede uebermittelte Mitarbeiterzeile `ScheduleViewPolicy::canEditStaffRow()` (`HTTP 403` bei unberechtigtem Zugriff auf fremde Bereiche), uebergibt bei bereichseingeschraenkter `ROLE_PLANER` ausschliesslich `allowedAreaIds` an den Solver und schliesst fremde Bereiche sowohl aus `computeReplaceableAutoSignature()` als auch aus `computeChangedCells()` aus (fremde Bereichszellen bleiben zu 100 % geschuetzt und unveraendert).
- **CSRF-Schutz (`403`), `Cache-Control: no-store, private` & Kiosk-Hard-Firewall:**
  - Prueft das wochengebundene Token `schedule_week_<facilityId>_<year>_<week>` im Header **`X-CSRF-Token`**. Anders als `fillRemaining()` (`HTTP 400`) liefert `liveRecalculate()` bei fehlendem oder ungueltigem Token strikt **`HTTP 403 Forbidden`** ueber `jsonNoStore()`.
  - Saemtliche Erfolgs- und Fehlerantworten von `liveRecalculate()` und `fillRemaining()` nutzen `ScheduleController::jsonNoStore()` und setzen zwingend **`Cache-Control: no-store, private`**.
  - **Kiosk-Hard-Firewall:** `/facilities/{facilityId}/schedule/{year}/{week}/live-recalculate` steht **nicht** in der Allowlist von `KioskSessionRestrictionSubscriber`; Kiosk-PIN-Sitzungen erhalten strikt **`HTTP 403 Forbidden`**.
- **Strikte Eingabevalidierung (`HTTP 422 Unprocessable Entity`):**
  - `ScheduleController::decodePayload()` lehnt leere Bodies, ungueltiges JSON, fehlende/ungueltige `staffId`/`areaId`, ungueltige Wochentage (`1..7`), unvollstaendige oder ungueltige `HH:MM`-Zeitpaare, Pausenkorrekturen ausserhalb `-480..480`, Nicht-Ganzzahlen fuer `variationSeed` sowie unbekannte Werte fuer `planningMode` (erlaubt sind ausschliesslich `"rules"` und `"rolling"`) mit `ScheduleInputValidationException` (**`HTTP 422`**) ab.
  - Nicht gefundene Einrichtungen / ungueltige ISO-Wochen liefern **`HTTP 404`**, nicht geladene Arbeitsbereiche **`HTTP 409`**.

### Standard-Planungsmodus (`POST /facilities/{facilityId}/automation/planning-mode/save`)

- **Route & Guards:** `AutomationController::saveDefaultPlanningMode()` (`app_automation_planning_mode_save`) nutzt `resolveFacilityAndRequireFacilityRuleWrite($facilityId)` (ausschliesslich einrichtungsweite Regel-Schreibberechtigung; bereichseingeschraenkte `ROLE_PLANER`, `ROLE_MITARBEITER` und fremde Mandanten erhalten **`HTTP 403 Forbidden`**), prueft das CSRF-Token **`automation_planning_mode_save_<facilityId>`** (`_token`) und validiert `default_planning_mode` strikt ueber `AutoPlanningMode::tryFrom()`.
- **Kiosk-Hard-Firewall:** Wie alle `/facilities/{facilityId}/automation/*`-Routen im Kiosk-PIN-Modus strikt gesperrt (`HTTP 403`).
- **Jahresanker-Validierung:** `RollingRotationRecord` akzeptiert fuer `anchorYear` ausschliesslich `0` (Fallback auf Planungsjahr) oder `2000..2100` (`\InvalidArgumentException` bei Manipulation).
- **Absicherung durch Tests:** `tests/Unit/Automation/Domain/AutoSchedule/RollingRosterResolverTest.php`, `tests/Unit/Automation/AutoScheduleSolverTest.php`, `tests/Functional/ShiftPlanning/AutomationModeAndLiveRecalcWorkflowTest.php` sowie `tests/Frontend/live-auto-mode.test.ts`.

---

## 14. Phase 25B: Regel-Studio 5-Tab-Schema, `each_area`, `FairnessLimitRuleRecord`, Validierungsinvarianten & Live-Abdeckung-Redirect

Phase 25B fuehrt **keine neue Datenbank-Migration** und **keine neuen Symfony-Routen** ein. Alle Schema-Erweiterungen werden strikt validiert innerhalb der bestehenden JSON-Konfiguration `facility_automation_configs.auto_scheduler_json` (`WorkspaceSnapshotSerializer`) gespeichert (bewusst ohne `#[EncryptedField]`, da keine Gesundheits-, Notiz- oder Zugangsdaten enthalten sind).

### Besetzungsregeln: `scope_mode` (`StaffingRuleScopeMode`) & Wochenend-Bereich `1..7`

- **Neues Enum (`src/Contracts/Workspace/StaffingRuleScopeMode.php`):** `facility` (`Ganzes Haus`), `area` (`Ein bestimmter Bereich`) und `each_area` (`Jeder aktive Bereich einzeln`).
- **Serialisiertes JSON-Schema (`staffing_rules[*]`):** Erweitert um `scope_mode` (optional beim Lesen fuer volle Rueckwaertskompatibilitaet: fehlender Wert leitet sich automatisch aus `area_id !== null ? area : facility` ab; unbekannte Werte werfen `InvalidWorkspaceArchiveException`).
- **Konstruktor-Invarianten (`StaffingRuleRecord`):**
  - `scope_mode === 'area'` ohne `area_id` wirft `\InvalidArgumentException`.
  - `scope_mode === 'facility'` und `scope_mode === 'each_area'` normalisieren `area_id` serverseitig auf `null`, selbst wenn ein manipulierter Request eine `area_id` mitsendet.
  - `weekdays` verlangt mindestens einen Eintrag aus **`1..7`** (`Mo-So`, dedupliziert und aufsteigend sortiert).
  - `AutomationController::saveStaffingRule()` und `updateStaffingRule()` validieren `scope_mode` ueber `StaffingRuleScopeMode::tryFrom()` und uebergeben `area_id` ausschliesslich fuer `StaffingRuleScopeMode::Area`.
- **Composite-IDs in der Live-Besetzungspruefung (`CoverageSlotDefinitionResolver`):** Fuer `each_area` expandiert `resolveRuleDefinitions()` eine Regel je aktivem Bereich mit zusammengesetzter ID `<ruleId>:<areaId>` und `scopeLabel = <areaName>`. `assets/schedule/live-coverage-dialog.ts::findServerFinding()` trennt die Basis-ID vor dem Doppelpunkt und gleicht zusaetzlich `finding.areaId` exakt ab, sodass keine Bereichs-Fehltreffer entstehen.

### Einheitliche Fairness-Grenzen (`FairnessLimitRuleRecord`, `FairnessLimitTargetMode`)

- **Neues Enum (`src/Contracts/Workspace/FairnessLimitTargetMode.php`):** `shift_type` (`Schichttyp`) vs. `manual_range` (`Manuelle Zeitspanne`).
- **Neues Readonly-DTO (`src/Contracts/Workspace/FairnessLimitRuleRecord.php`):**
  - Obergrenzen: `MAX_RULES_PER_FACILITY = 24`, `MAX_LABEL_LENGTH = 80`, eindeutige ID `/^[a-zA-Z0-9_-]{1,36}$/` (Dubletten werden in `normalizeList()` abgelehnt).
  - **Exklusive Zielmodus-Invarianten (Fail-Closed):**
    - `shift_type`: `shift_type_code` erforderlich (`<= 64` Zeichen); `start_time` und `end_time` muessen zwingend `null`/leer sein.
    - `manual_range`: `shift_type_code` muss `null`/leer sein; `start_time` und `end_time` sind im Format `HH:MM` (`00:00-23:59`) mit `end_time > start_time` erforderlich.
  - **Limit-Invarianten:** Mindestens eines von `max_must` oder `max_should` muss gesetzt sein (jeweils `0..365`); sind beide gesetzt, gilt strikt **`max_should <= max_must`**.
  - **Wochentags- & Perioden-Invarianten:** `weekdays` ist eine deduplizierte Teilmenge von **`1..7`** (leere Liste = alle Tage `Mo-So`); `period` wird strikt via `RollingRulePeriod::fromArray()` validiert (`days 1..365`, `weeks 1..52`, `months 1..12`).
- **Serialisierung & verlustfreie Legacy-Synthese (`FairnessPolicyRecord`):**
  - `fairness_policy.limit_rules` ist nullable (`?list<FairnessLimitRuleRecord>`).
  - Ist `limit_rules === null` (Altbestand vor Phase 25B), synthetisiert `effectiveLimitRules()` deterministisch `legacy-late-weekly`, `legacy-friday-late`, `legacy-late-rolling`, `legacy-late-weekday-<d>` und `legacy-early-rolling` ohne Datenverlust.
  - Ein explizit leeres Array (`limit_rules: []`) bleibt leer und laesst Legacy-Regeln bewusst **nicht** wiederauferstehen.
  - `AutoScheduleController::saveFairnessPolicy()` liest `limit_rules_json` (validiert mit `JSON_THROW_ON_ERROR`, Rekursionstiefe `16`, Typpruefung aller Eintraege) bzw. `limit_rules[]` (bei gesetztem `limit_rules_submitted`); fehlende Angaben bewahren den Legacy-Modus (`null`).
- **Erweiterte Wochenend-Validierung (`1..7`):** `EmployeeSchedulingProfileRecord`, `EmployeeShiftAllowanceRecord` (`minPerWeek`, `targetPerWeek`, `maxPerWeek` von `0..5` auf **`0..7`** erweitert; `allowedWeekdays` und `maxPerWeekdayInMonth` auf `1..7`), `RuleTemplateRecord` (`blockedWeekdays`/`preferredWeekdays` `1..7`) und `FairnessPolicyRecord` (`defaultMaxLateShiftsPerWeekdayInMonth` `1..7`) akzeptieren konsistent alle sieben Wochentage.

### Gemeinsames CSRF-Token fuer Tagesvorlagen & retired `?tab=abdeckung`-Weiterleitung

- **Zentrale CSRF-Token-ID (`ShiftTimeTemplateRecord::csrfTokenId()`):** Sowohl `ShiftTimeTemplateController` (Wochenplan-Inline-Dialog) als auch Tab 5 (`templates/automation/_day_templates.html.twig`) nutzen exakt dieselbe Token-ID `schedule_time_templates_<facilityId>` und exakt dieselben vier RBAC-/CSRF-/Kiosk-geschuetzten JSON-Endpunkte (`/facilities/{facilityId}/schedule/time-templates/...`).
- **Weiterleitung der entfernten Live-Abdeckung (`AutomationController::index()`):** Der fruehere Extratab `Live-Abdeckung` existiert nicht mehr. Ein Aufruf von `GET /facilities/{facilityId}/automation?tab=abdeckung` wird nach der regularen Einrichtungs- und Zugriffspruefung (`resolveFacilityAndRequireView()`) serverseitig per Redirect an `app_schedule_week` (`/facilities/{facilityId}/schedule/{planningYear}/{previewWeek}`) weitergeleitet.
- **Absicherung durch Tests:** `tests/Unit/Contracts/Workspace/Phase25bWorkspaceContractsTest.php`, `tests/Unit/Automation/Domain/Rules/RollingShiftCountEvaluatorTest.php`, `tests/Unit/ShiftPlanning/Domain/CoverageSlotDefinitionResolverTest.php`, `tests/Functional/Automation/RuleStudioWorkflowTest.php`, `tests/Functional/Automation/AutoScheduleWorkflowTest.php` sowie die Node-Unit-Testsuiten `tests/Frontend/{automation-forms,unsaved-changes,coverage-traffic-light,rule-studio-model}.test.ts`.

---

## 15. Phase 26A-2: Sicherheitsmodell der 4 Rollen-Cockpits (RBAC, `RegionalLeadScope`, DSGVO-Maskierung & Kiosk-Hard-Firewall)

Phase 26A-2 fuehrt **keine neue Datenbank-Migration** ein und ergaenzt zwei lesende Rollen-Cockpit-Routen in `RoleCockpitsController` (`GET /region/dashboard`, `GET /carriers/{carrierId}/dashboard`) sowie die Live-Anwesenheits-Kachel **"Wer ist gerade da?"** auf `GET /facilities/{facilityId}/dashboard` (`DashboardController`).

### RBAC-Matrix & Mandanten-Isolation (`ReportingAccessPolicy`)

- **`GET /facilities/{facilityId}/dashboard` (`app_facility_dashboard`):**
  - Erfordert `Permission::FacilityView` auf `FacilityAccessSubject::forFacility($facilityId, $facility->carrierId)` sowie `ReportingAccessPolicy::canAccessFacility()` (bei `ROLE_REGIONAL_LEAD` inkl. `RegionalLeadScopeLookupInterface::isFacilityAssigned()`, bei `ROLE_CARRIER` strikt eigener `carrierId`).
  - **`$canOpenKiosk`-Guard (`DashboardController`):** Die Schaltflaeche `"Stempeluhr-Kiosk oeffnen"` wird ausschliesslich bei `$facility->timeTrackingEnabled === true` und Rollen in `{Planer, Leitung, RegionalLead, Carrier, Admin, SuperAdmin}` gesetzt; fuer `ROLE_MITARBEITER` bleibt sie strikt ausgeblendet (`false`).
  - **EES-Erinnerungs-Isolation (`buildEesReminders()`):** Prueft `$canViewOwnTimesheet` (`ReportingAccessPolicy::canViewTimesheet()` fuer `$matchedStaff->id`) und wertet ausschliesslich die eigene `linkedStaffId` innerhalb der letzten 3 abgeschlossenen Monate aus (`publishedOnly: true` fuer `ROLE_MITARBEITER`).
- **`GET /region/dashboard` (`app_regional_dashboard`):**
  - Geschuetzt durch `ReportingAccessPolicy::canViewRegionalDashboard($actor)`: erfordert aktiven Akteur, exakt **`$actor->highestRole() === UserRole::RegionalLead`**, **`$actor->carrierId() !== null`** sowie **`Permission::FacilityView`**.
  - Alle anderen Rollen (`ROLE_MITARBEITER`, `ROLE_PLANER`, `ROLE_LEITUNG`, `ROLE_CARRIER`, `ROLE_ADMIN`, `ROLE_SUPER_ADMIN`) erhalten strikt **`HTTP 403 Forbidden`**.
  - **`RegionalLeadScope`-Filterung (`BuildRegionalDashboardHandler`):** Laedt `$assignedIds = $this->regionalLeadScopeLookup->findAssignedFacilityIds($actor->getActorUserId())` und schneidet diese Menge explizit gegen `$this->facilityDirectory->findSummariesByCarrierId($carrierId)` (doppelter Mandanten-Filter: fremde Organisationen sowie nicht zugewiesene Einrichtungen derselben Organisation koennen niemals erscheinen). Alle Batch-Abfragen (`summarizeForFacilities`, `countOpenByFacilities`, `findFacilityLeadsByFacilityIds`) erhalten ausschliesslich diese gefilterte `$facilityIds`-Liste.
- **`GET /carriers/{carrierId}/dashboard` (`app_carrier_dashboard`):**
  - Ungueltige oder unbekannte `carrierId`-UUIDs liefern **`HTTP 404 Not Found`** (`CarrierId::fromString()` bzw. `ReportingFacilityNotFoundException`).
  - Geschuetzt durch `ReportingAccessPolicy::canViewCarrierDashboard($actor, $carrierId)`: erfordert aktiven Akteur und **`Permission::FacilityView`** sowie entweder `$actor->isSystemAdmin()` (`ROLE_ADMIN`, `ROLE_SUPER_ADMIN`) oder **`$actor->highestRole() === UserRole::Carrier`** mit exakt passender **`$actor->carrierId()->equals($carrierId)`**.
  - Fremde `ROLE_CARRIER`, `ROLE_REGIONAL_LEAD`, `ROLE_LEITUNG`, `ROLE_PLANER` und `ROLE_MITARBEITER` erhalten strikt **`HTTP 403 Forbidden`**.

### DSGVO-neutrale Live-Anwesenheits-Maskierung ("Wer ist gerade da?")

- **`BuildFacilityDashboardHandler::buildLivePresence()`** setzt strikt minimale Datenexposition um:
  - Abwesende Mitarbeitende erscheinen ausschliesslich mit Anzeigename, Bereichsname und dem neutralen Badge **`Abwesend`**. Krankheitskuerzel (`K`, `KK`, `KA`, `KO`), Tagesnotizen, Attest-Hinweise oder Diagnosen werden niemals in das ViewModel (`DashboardLivePresenceSimpleView`) uebernommen oder gerendert.
  - **Bereichs-Isolation fuer eingeschraenkte `ROLE_PLANER`:** Sind `$actor->getAllowedAreaIds()` nicht leer, filtert `isStaffInAllowedAreas()` sowohl die Zaehler als auch saemtliche Personenlisten strikt auf die zugewiesenen Bereiche (`isAreaScoped = true`, Badge `Nur eigene Bereiche`).
  - **Rechte- & Feature-Gating:** Ist `timeTrackingEnabled === false` oder fehlt `Permission::TimeTrackingViewAll`, werden keine Live-Stempelzeiten geladen; die Kachel zeigt nur den neutralen Tagesplan-Status (`Heute eingeplant` / `Abwesend`).
  - **Mitarbeiter-Cockpit-Isolation:** `ROLE_MITARBEITER` erhaelt weder `managementSection` noch fremde Tageseintraege, Krankheitsnotizen oder `livePresence`.

### Kiosk-Hard-Firewall (`403 Forbidden`)

- Keine der drei Cockpit-Routen (`app_facility_dashboard` `/facilities/{facilityId}/dashboard`, `app_regional_dashboard` `/region/dashboard`, `app_carrier_dashboard` `/carriers/{carrierId}/dashboard`) steht in der Allowlist von `KioskSessionRestrictionSubscriber`.
- Jede Kiosk-PIN-Sitzung (`KioskSessionKeys::PUNCH_ONLY_FACILITY_ID`) wird auf allen drei Cockpit-Routen strikt mit **`HTTP 403 Forbidden`** abgewiesen.
- **Absicherung durch Tests:** `tests/Functional/Reporting/RoleCockpitsWorkflowTest.php`, `tests/Functional/Reporting/DashboardAndErrorPagesTest.php`, `tests/Functional/FlextimeAndStartPageWorkflowTest.php`, `tests/Unit/Identity/PostLoginStartPageResolverTest.php`, `tests/Unit/Reporting/BuildFacilityDashboardHandlerTest.php`, `tests/Unit/SharedKernel/AppShellNavigationBuilderTest.php` sowie `tests/Functional/Performance/NPlusOneQueryGuardTest.php`.

---

## 16. Phase 26B: `employees_can_view_live_presence`, DSGVO-sichere Live-Anwesenheit, traegerweite Verknuepfung & `PersonalHomeFacilityGuard`

Phase 26B ergaenzt **genau eine** Multi-Plattform-Migration (`migrations/Version20270105100000.php`) fuer das Opt-In-Flag `facility.employees_can_view_live_presence` und fuehrt fuer Zeit-only-Profile (`is_scheduled_in_roster`), traegerweite Mitarbeiter-Verknuepfungen (`StaffHomeFacilityLookupInterface`, `StaffLinkScopeValidator`) sowie die strikte Trennung von persoenlichem Self-Service und Verwaltungsrechten (`PersonalHomeFacilityGuard`) klare Fail-Closed-Invarianten ein.

### Multi-Plattform-Migration & AES-256-Export-Paritaet

- **`migrations/Version20270105100000.php`:** Ergaenzt die Tabelle `facility` idempotent (`hasTable`/`hasColumn`-Guards, inkl. vollstaendiger `down()`-Methode) um `employees_can_view_live_presence`:
  - SQLite: `ALTER TABLE facility ADD COLUMN employees_can_view_live_presence BOOLEAN DEFAULT 0 NOT NULL`
  - MariaDB/MySQL: `ALTER TABLE facility ADD employees_can_view_live_presence TINYINT(1) DEFAULT 0 NOT NULL AFTER employees_can_view_team_schedule`
- **Entity, Summary & Export:** `FacilityEntity::$employeesCanViewLivePresence` (Default `false`), `FacilitySummary::$employeesCanViewLivePresence`, `DoctrineFacilityDirectory`, `UpdateFacilitySettingsCommand`/`Handler`, `FacilityController` (Pruefung via `employees_can_view_live_presence_present`) sowie `FacilityDataExporter` (`facility.json -> employees_can_view_live_presence`, AES-256-passwortgeschuetztes ZIP-Archiv, 0 Secrets).
- **`is_scheduled_in_roster` (0 zusaetzliche DB-Migrationen):** Wird innerhalb des bereits mit `#[EncryptedField]` (AES-256-GCM, `v2:`) verschluesselten JSON-Felds `staff_members.extended_profile_json` in `StaffExtendedProfileCodec` (`is_scheduled_in_roster`, Default `true`, strikte Bool-Pruefung mit `InvalidWorkspaceArchiveException`) gespeichert und bei `StaffMemberRecord`, `WorkspaceSnapshotSerializer`, `TransferStaffMemberHandler` sowie `FacilityDataExporter` verlustfrei erhalten.

### DSGVO-konforme Anwesenden-Filterung fuer `ROLE_MITARBEITER`

- **`BuildFacilityDashboardHandler::buildEmployeeLivePresence()` (`DashboardEmployeeLivePresenceView`):**
  - Wird ausschliesslich befuellt, wenn `$matchedStaff !== null`, `!$hasManagementSection`, `$facility->timeTrackingEnabled === true` **und** `$facility->employeesCanViewLivePresence === true`.
  - Listet strikt **nur** aktive, aktuell beschaeftigte (`entryDate`/`exitDate`) Personen mit Status **`DashboardPunchStatus::Working`** oder **`DashboardPunchStatus::OnBreak`**.
  - Nutzt ausschliesslich `$member->publicScheduleName()` (oeffentlicher Anzeigename / Plan-Kuerzel), den optionalen Bereichsnamen, `isRemote` sowie **`sinceFormatted: null`**.
  - Abwesende, kranke, geplante noch nicht gestempelte oder bereits ausgestempelte Personen sowie Stempel-Uhrzeiten gelangen niemals in das ViewModel oder das Template (`_dashboard_employee_section.html.twig`).

### Traegerweite Mitarbeiter-Verknuepfung (`StaffHomeFacilityLookupInterface` & `StaffLinkScopeValidator`)

- **Deptrac-konformer Contract (`src/Contracts/Identity/`):**
  - `StaffHomeFacilityLookupInterface::findByStaffId(StaffId $staffId): ?StaffHomeFacilityInfo` (DTO mit `facilityId`, `carrierId`, `isScheduledInRoster`).
  - Implementiert durch `DoctrineStaffHomeFacilityLookup` (`src/WorkspaceStorage/Infrastructure/Persistence/`): liest `staff_members` + `LEFT JOIN facility` (neuestes `planning_year`), entschluesselt `extended_profile_json` via `DatabaseFieldEncryptorInterface` (Fail-Safe-Fallback `isScheduledInRoster = true` bei korrupten Altdaten) und cacht pro Request (`ResetInterface`).
- **Fail-Closed-Verknuepfungsinvariante (`src/Identity/Application/StaffLinkScopeValidator.php`):**
  - Eingebunden in `CreateUserHandler`, `UpdateUserHandler` und `PromoteUserHandler` (sowie clientseitig gespiegelt in `assets/identity/account-role-visibility.ts::matchesLinkedStaffOption()`):
    - **Akteur-Mandantengrenze:** Nicht-System-Admins mit `ROLE_CARRIER`/`ROLE_REGIONAL_LEAD` duerfen nur Mitarbeitende desselben Traegers verknuepfen (`PrivilegeEscalationException`); einrichtungsbezogene Akteure nur Mitarbeitende ihrer eigenen Einrichtung.
    - **`ROLE_MITARBEITER` & `ROLE_PLANER`:** Verknuepfung ausschliesslich innerhalb **derselben Einrichtung**.
    - **`ROLE_LEITUNG`:** Verknuepfung in derselben Einrichtung **oder** in einer beliebigen anderen Einrichtung **desselben Traegers**.
    - **`ROLE_REGIONAL_LEAD` & `ROLE_CARRIER`:** Verknuepfung in einer beliebigen Einrichtung **desselben Traegers** (eigenstaendige Einrichtungen ohne `carrier_id` sind gesperrt).
    - **`ROLE_ADMIN` & `ROLE_SUPER_ADMIN`:** Duerfen optional mit einem beliebigen Mitarbeiterdatensatz verknuepft werden.
- **Erhalt beim Rollen-Aufstieg (`PromoteUserHandler`):** `staff_link_mode` (`STAFF_LINK_KEEP` ist neuer Standard in `AccountManagementController`) prueft die bestehende Verknuepfung ueber `StaffLinkScopeValidator` und erhaelt sie bei Aufstieg zu `ROLE_LEITUNG`, `ROLE_REGIONAL_LEAD` oder `ROLE_CARRIER` innerhalb desselben Traegers (inkl. MFA, Passkeys, Avatar, Theme, Kiosk-PIN).

### Strikte Trennung: Persoenlicher Self-Service vs. Verwaltungsrechte (`PersonalHomeFacilityGuard`)

- **Zentraler Defense-in-Depth-Guard (`src/SharedKernel/Infrastructure/Security/PersonalHomeFacilityGuard.php`):**
  - **`isPersonalHomeFacility()`:** Prueft `actor->isActive()`, vorhandene `linkedStaffId`, exakte Uebereinstimmung mit `homeInfo->facilityId` und (fuer Nicht-System-Admins) denselben Traeger (bei `ROLE_LEITUNG` ueber `FacilityDirectoryInterface::findSummaryById()` gegen den Traeger der verwalteten Einrichtung; bei `ROLE_CARRIER`/`ROLE_REGIONAL_LEAD` gegen `actor->carrierId()`).
  - **`canPerformOwnSelfService()`:** Erlaubt ausschliesslich die **4 strikt eigenen Self-Service-Rechte**: `TimeTrackingClockOwn`, `AbsenceRequestSubmitOwn`, `DayEventSubmitOwn` und `EmployeeViewOwnRecords` (letzteres erzwingt zwingend `$targetStaffId !== null` und exakt `$linkedStaffId->equals($targetStaffId)`). Alle Verwaltungs-, Planungs-, Export-, Einstellungs- oder Fremdzugriffe werden strikt abgewiesen (`false`).
  - **Respektiert `PermissionGroup` & `DelegationCeiling`:** Ist das Self-Service-Recht Teil der `DelegationCeiling` der Rolle, entscheidet `hasEffectivePermission()`; liegt es ausserhalb (z. B. `EmployeeViewOwnRecords` bei `ROLE_LEITUNG` oder verknuepften `ROLE_CARRIER`/`ROLE_REGIONAL_LEAD`), greift die strikt eigene Freigabe ausschliesslich fuer die eigene `linkedStaffId`.
- **Integration in Policies & Controller:** Eingebunden in `FacilityAccessVoter`, `ReportingAccessPolicy`, `TimesheetSignatureVisibilityPolicy` (eigene Unterschrift immer sichtbar, fremde auf der Stamm-Einrichtung nie), `TimeTrackingAccessPolicy`, `AbsenceRequestsAccessPolicy`, `DashboardController` (`$canOpenKiosk` setzt zwingend `$hasFacilityView` voraus), `ShiftChangeController` (`personalHomeOnly: true`), `ReportingController` (`$canPlanTeamSchedule` setzt `$hasSchedulePublicAccess` voraus) sowie `ScheduleController` (Personal-Home-Only erzwingt `view=personal`, `WeekScheduleCalculatorService` zeigt nur die eigene Zeile, blendet `isScheduledInRoster === false` aus, `areaId = null`, keine Planungsintelligenz/PDF/Area-Reports).
- **Absicherung durch Tests:** `tests/Functional/Facility/Phase26BWorkflowTest.php`, `tests/Unit/WorkspaceStorage/TimeOnlyStaffProfileAndHomeLookupTest.php`, `tests/Unit/Identity/PromoteUserHandlerTest.php`, `tests/Unit/Reporting/BuildFacilityDashboardHandlerTest.php`, `tests/Unit/Reporting/TimesheetSignatureVisibilityPolicyTest.php`, `tests/Unit/SharedKernel/AppShellNavigationBuilderTest.php`, `tests/Functional/MigrationsSchemaSyncTest.php`, `tests/Functional/StaffManagement/StaffMobilityAndPromotionWorkflowTest.php` sowie `tests/Functional/StaffManagement/StaffWizardAndSettingsUxTest.php`.

---

## 17. Phase 26C: Kiosk-Redirect-Haertung, berechtigungsbasiertes `canPlanTeamSchedule` & EES-Snapshot-Integritaetsschutz

Phase 26C fuehrt **keine neue Datenbank-Migration** und **keine neuen Symfony-Routen** ein, haertet jedoch gezielt Sicherheits- und Datenintegritaets-Uebergaenge im Bereich Kiosk, Berichte, EES-Unterschriften und Termine.

### Kiosk-PIN-Setup-Redirect-Haertung & sicherer Kiosk-Arbeitsort-Standard

- **Isolierte Weiterleitung nach PIN-Einrichtung (`KioskController::pinSetup()`):** Nach dem Aktivieren einer Kiosk-PIN-Karte leitet der Controller nicht mehr auf das volle `app_time_tracking_dashboard` weiter, sondern strikt auf den isolierten Kiosk-Stempelbildschirm **`app_kiosk_punch`** (`/kiosk/{facilityId}/punch`), sodass das Einrichtungs-Geraet direkt im geschuetzten Stempelkontext verbleibt.
- **Kiosk-Standard `WorkLocation::OnSite` (`LoadEmployeeClockDashboardQuery` / `KioskPunchController`):** `KioskPunchController` uebergibt explizit `isKioskRequest: true`. In `LoadEmployeeClockDashboardHandler` erzwingt dies `defaultWorkLocation = WorkLocation::OnSite`, unabhaengig von einer persoenlichen Homeoffice-Voreinstellung des Kontos; sowohl die vollbreite Arbeitsort-Leiste oberhalb des 4-Button-Rasters als auch der Check-in-Auswahldialog respektieren dieses Flag.
- **Minimierte PIN-Dialog-Exposition (`templates/identity/kiosk_login.html.twig`, `assets/identity/kiosk-login.ts`):** Bei aktivem `use_existing_pin` werden neue PIN-Felder (`pin`, `pin_confirm`) clientseitig per `disabled` und `hidden` entfernt und geleert. Die destruktive Geraeteaktion `Karte von diesem Geraet entfernen` ist innerhalb `<details class="kiosk-device-options">` klar von `Abbrechen` getrennt.

### Berechtigungsabgeleitetes `$canPlanTeamSchedule` in `ReportingController`

- Sowohl in `ReportingController::calendarYear()` als auch in `ReportingController::calendarMonth()` wird `$canPlanTeamSchedule` nicht mehr ueber die Rollen-Ungleichheit `$actor->highestRole() !== UserRole::Mitarbeiter` abgeleitet, sondern strikt **permission-basiert**:
  - `$canPlanTeamSchedule = $hasSchedulePublicAccess && ($this->isGranted(Permission::ScheduleEdit->value, $subject) || $this->isGranted(Permission::ScheduleViewSensitive->value, $subject));`
- Im Tagesdetail-Dialog von `templates/reporting/calendar_month.html.twig` werden `view: 'personal'` und `staff: calendar.staffId` fuer den `Woche oeffnen (KW X)`-Link ausschliesslich bei `$canPlanTeamSchedule === true` angehaengt.

### EES-Snapshot-Integritaetsschutz bei ungespeicherten Bemerkungen

- **Capture-Phase-Abfangen (`assets/reporting/timesheet-remarks.ts`):** Ein Capture-Phase-`submit`-Listener auf `[data-signature-pad-form]` prueft `shouldInterceptSignatureSubmit(dirtyForm !== null, allowImmediateNavigation || bypassSignatureIntercept)`. Sind Tagesbemerkungen noch nicht gespeichert, wird die Unterschrifts-Submission blockiert (`preventDefault()` + `stopImmediatePropagation()`) und `#timesheet-unsaved-dialog` mit kontextspezifischem Warnhinweis (`resolveUnsavedDialogCopy('signature')`) geoeffnet (`Bemerkungen zuerst speichern` vs. `Ohne Bemerkungen unterschreiben` vs. `Abbrechen`).
- **Konsistentes `redirect_to`-Clearing & Namenszug-Hinweis:** Waehlt die Person `Bemerkungen zuerst speichern` im Signatur-Kontext, setzt der Guard `redirect_to` explizit auf `''`, sodass nach dem Speichern sicher zur Monats-Zeiterfassung zurueckgekehrt wird (kein veralteter Navigationsziel-Redirect). Im Modus `drawn_canvas` kennzeichnet `assets/reporting/signature-pad.ts` das Namenszug-Feld explizit als optional; technische Hash-/Revisionsdaten liegen in `<details class="timesheet-ees-tech-details no-print">` (im Druck als `.timesheet-ees-print-proof.print-only`).

### Weitere RBAC- & Eingabe-Guards (Cluster B)

- **`canClockOwn` in `TimeTrackingController::overview()`:** Blendet den `Eigene Stempeluhr`-Link fuer unverknuepfte Rollen ohne `canClockOwn` aus (verhindert tote Einstiege).
- **`canManageEventTemplates` & Wochenend-Guard in `EmployeeDayEventsController` / `EmployeeDayEventsService`:** Der Leerzustands-Link `Vorlagen im Regel-Studio freigeben` (`#event-templates`) erscheint nur mit `Permission::ScheduleEdit`. `addSelfEvent()` lehnt Wochenendtage (`dayOfWeek > 5`) serverseitig ab, sofern weder `allowWeekend` gesetzt noch bereits Wochenend-Inhalte in der Zielwoche vorhanden sind.
- **Absicherung durch Tests:** `tests/Functional/Phase26CWorkflowTest.php`, `tests/Functional/KioskLoginAndAvatarWorkflowTest.php`, `tests/Functional/Reporting/PdfExportWorkflowTest.php`, `tests/Functional/SwapsTimeCorrectionAndNotificationsWorkflowTest.php`, `tests/Functional/UserLifecycleAndPlannerModelWorkflowTest.php` sowie `tests/Frontend/bulk-timesheet-filter.test.ts` und `tests/Frontend/requests-ui.test.ts`.

---

## 18. Phase 26D: Step-Up fuer Aktion #5, 6 `<dialog>`-Schutznetze, Dry-Run-Standard & O(1)-Audit-Log-Filterung

Phase 26D fuehrt **keine neue Datenbank-Migration** und **keine neuen Symfony-Routen** ein, schliesst jedoch Sicherheits- und Bedienschutzluecken im Admin-, Profil-, Mail-, Bericht- und Benachrichtigungsbereich (Cluster C).

### Step-Up-Pflicht auf `POST /admin/system/account-retention/run` & Dry-Run-Standard

- **Neues Enum-Case (`MaintenanceAction::RunAccountRetention = 'account_retention.run'`):** `SystemMaintenanceController::index()` uebergibt `actionRunRetention` an `templates/identity/system_maintenance.html.twig`.
- **Serverseitige Step-Up-Pruefung (`verifyStepUpOrFlash()`):** `SystemMaintenanceController::runAccountRetention()` prueft nach `requireSuperAdmin()` und `assertValidFormCsrf('admin_system_account_retention_run')` zwingend `$this->verifyStepUpOrFlash($actor, MaintenanceAction::RunAccountRetention, $request)` (Passwort + frischer TOTP-Code oder frische WebAuthn-Passkey-Assertion). Bei fehlender/fehlerhafter Bestaetigung wird der Lauf abgewiesen, ein `SystemMaintenanceStepUpFailed`-Audit-Eintrag geschrieben und auf `/admin/system` zurueckgeleitet.
- **Vorschau-Dialog (`#dialog-step-up-retention`):** Der Button `Aufbewahrungspruefung jetzt manuell ausfuehren` oeffnet statt eines Sofort-POSTs den `<dialog class="app-dialog">` mit den konkreten Live-Zahlen (`retentionPreview.lockedCount`, `retentionPreview.anonymizedCount`, `evaluatedDate`) sowie `identity/_step_up_fields.html.twig` (bei `anonymizedCount > 0` mit `btn-danger`).
- **Dry-Run-Standard bei Schluesselrotation (`#dialog-step-up-rotate`):** Die Checkbox `input[name="dry_run"]` ist standardmaessig `checked` (`Nur Testlauf (Dry-Run) ausfuehren - keine Datenbankaenderung`), sodass versehentliche produktive Rotationen ohne vorherigen Testlauf ausgeschlossen sind.

### 6 neu abgesicherte `<dialog class="app-dialog">`-Aktionen (+ Mail-Test-Schutz)

Alle folgenden destruktiven oder weitreichenden Aktionen erfordern statt eines Sofort-Submits einen expliziten In-App-Bestaetigungsdialog (0 `confirm()`/`alert()`):

1. **Kiosk-PIN loeschen & Geraete widerrufen:** `#dialog-confirm-delete-kiosk-pin` in `templates/identity/security.html.twig` -> `POST /account/security/kiosk-pin/delete` (zeigt `kioskEnrollmentCount`).
2. **Profilbild entfernen:** `#<inputId>-delete-dialog` in `templates/components/_avatar_upload_card.html.twig` -> `deleteAction` (genutzt auf `/account/security` und `/accounts/{id}/edit`).
3. **Ausgewaehlte Benachrichtigungen loeschen:** `#notifications-delete-selected-dialog` in `templates/notifications/index.html.twig` -> `POST /notifications/delete-selected` (dynamischer Zaehler `[data-notifications-delete-selected-count]`).
4. **Rollen-Aufstieg durchfuehren:** `#dialog-confirm-promote-user` in `templates/identity/user_edit.html.twig` -> `POST /accounts/{id}/promote` (Zusammenfassung von Ausgangs-/Zielrolle und Mitarbeiter-Verknuepfung via `account-promote.ts`).
5. **Konto sofort sperren:** `#dialog-confirm-lock-user` in `templates/identity/user_edit.html.twig` -> `POST /accounts/{id}/toggle-active` (`active=0`, inkl. optionalem `reason`-Feld).
6. **Traeger-Export-Passwort entfernen:** `#dialog-confirm-clear-carrier-export-pw` in `templates/facility/carrier_export_password.html.twig` -> `POST /carriers/{id}/export-password` (`action=clear`, Fail-Closed-Hinweis).

Zusaetzlich faengt `#mail-test-unsaved-dialog` in `templates/notifications/mail_settings.html.twig` (ueber `assets/notifications/mail-settings.ts`) den Versand einer Test-Mail ab, solange am Hauptformular ungespeicherte Aenderungen bestehen.

### Erweiterte O(1)-Filterung & Paginierung auf `/admin/audit-log`

- **`SecurityAuditAction`:** Ergaenzt um die statischen Kategorielisten `userAndRoleActionValues()` (24 Aktionen rund um Benutzer, Rollen, Berechtigungsgruppen, MFA und Passkeys) und `exportActionValues()` (`FacilityDataExported`, `ExportPasswordUpdated`, `EncryptionKeyRotated`, `LegacyFieldsEncrypted`) neben `eesActionValues()`.
- **`SecurityAuditLogRepositoryInterface` & `DoctrineSecurityAuditLogRepository`:**
  - `findLatest(int $limit = 200, ?string $actionFilter = null, ?array $actionFilters = null, ?string $search = null, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null, int $offset = 0): array`
  - `countFiltered(?string $actionFilter = null, ?array $actionFilters = null, ?string $search = null, ?\DateTimeImmutable $from = null, ?\DateTimeImmutable $to = null): int`
  - Gemeinsame `applyFilters()`-Methode mit escaptem Wildcard-`LIKE` (`\\`, `%`, `_`) ueber `LOWER(COALESCE(a.actorEmail, ''))`, `LOWER(COALESCE(a.targetId, ''))`, `LOWER(a.action)` und `LOWER(a.targetType)` sowie parametrisierten UTC-Grenzen (`from >=`, `to <=`).
- **`AuditLogController`:** Konstante `PAGE_SIZE = 200`, Whitelist-Validierung fuer `category` (`ees`, `users_roles`, `export`), strikte Datums-Grenzpruefung in `parseDateBoundary()` (`!Y-m-d H:i:s` in `UTC`, `00:00:00` bzw. `23:59:59`), O(1)-Abfragepaar (`countFiltered()` + `findLatest()`), Clamping von `page` auf `[1, totalPages]`, deutsche Zeitstempel (`d.m.Y H:i:s UTC`).

### Schutz bestehender `reporter_reply`-Alttexte (`SupportTicketService` & `AdminSupportController`)

- `AdminSupportController::update()` uebergibt `reporterReply: null`, sobald das entfernte Formularfeld `reporter_reply` nicht im POST enthalten ist.
- `SupportTicketService::updateTicket()` erhaelt ueber `$effectiveReporterReply = $reporterReply ?? $ticket->getReporterReply()` vorhandene Alttexte lesend ohne Datenverlust; oeffentliche Antworten laufen einheitlich ueber `POST /admin/support/{id}/messages`.
- **Absicherung durch Tests:** `tests/Functional/Phase26DWorkflowTest.php`, `tests/Functional/Identity/SystemMaintenanceWorkflowTest.php`, `tests/Functional/Identity/AccountSelfServiceTest.php`, `tests/Functional/Identity/RegionalLeadAndHierarchyWorkflowTest.php`, `tests/Functional/Support/SupportTicketsAndAdminSilenceWorkflowTest.php`, `tests/Functional/Reporting/PdfExportWorkflowTest.php`, `tests/Functional/AvatarUploadWebpAndCropperWorkflowTest.php`, `tests/Functional/KioskLoginAndAvatarWorkflowTest.php`, `tests/Unit/Identity/StepUpAuthenticatorTest.php` und `tests/Unit/Identity/WebAuthnPasskeyServiceTest.php`.

---

## 19. Phase 28C-1: Deep-Audit Sicherheits-, RBAC- & Crypto-Hardening

Phase 28C-1 behebt die im Pre-1.0-Deep-Audit identifizierten Sicherheits-, RBAC- und Kryptografie-Funde (`RB-04`, `H-01`, `H-02`, `H-03`, `H-04`, `H-06`, `M-03`, `L-01`, `L-03`) sowie die Anpassung des Einrichtungskarten-Buttons auf `/facilities` - mit **0 neuen Datenbank-Migrationen**.

### Bedingungslose Feldverschluesselung & strukturelles `isEncrypted()` (`RB-04`)

- **Problem:** Ein Benutzereingabe-Klartext mit Praefix `v1:` oder `v2:` (z. B. `"v2: korrigierter Urlaubsantrag"` oder `"v1: Test"`) wurde zuvor als bereits verschluesselter Ciphertext fehlinterpretiert, unverschluesselt persistiert und beim erneuten Laden ueber `postLoad` mit `SecretEncryptionException` (`HTTP 500`) abgelehnt.
- **`DatabaseFieldEncryptor` (`src/Identity/Infrastructure/Security/DatabaseFieldEncryptor.php`):**
  - `isEncrypted()` prueft neben dem `v1:`-/`v2:`-Praefix jetzt zwingend ein nicht-leeres Payload-Segment, striktes `base64_decode($payload, true)` und mindestens `28` dekodierte Rohbytes (`MIN_CIPHERTEXT_RAW_BYTES = 28`: 12-Byte-IV + 16-Byte-GCM-Auth-Tag).
  - `encryptString()` ueberspringt die Neuverschluesselung nur noch bei strukturell gueltigem `v2:`-Ciphertext (`str_starts_with($plaintext, self::PREFIX_V2) && $this->isEncrypted($plaintext)`).
- **`DoctrineEncryptedFieldListener` (`src/SharedKernel/Infrastructure/Persistence/DoctrineEncryptedFieldListener.php`):**
  - Injiziert zusaetzlich `SecretEncryptorInterface` und verschluesselt in `onFlush()` (sowohl bei Insertions als auch bei geaenderten Properties in Updates) jeden nicht-leeren `#[EncryptedField]`-String bedingungslos mit `$this->secretEncryptor->encrypt($value)`.
  - Durch die bestehende `pendingRestore`-Logik (`postFlush` / `onClear` / `UnitOfWork::setOriginalEntityProperty()`) bleiben Klartextwerte im Speicher intakt und mehrfache Flushes innerhalb derselben Request-Lebenszeit fuehren niemals zu Doppelverschluesselung.

### Sequenzielle Passwortwechsel- & Pflicht-MFA-Einrichtung (`H-01`)

- **`MfaEnforcementSubscriber::isAllowedDuringMandatorySetup()` (`src/Identity/Infrastructure/Security/MfaEnforcementSubscriber.php`):** Gibt zusaetzlich `'/account/security/password'` frei, damit ein Konto mit verpflichtender MFA-Rolle (`ROLE_ADMIN`/`ROLE_SUPER_ADMIN`) und gleichzeitigem Erstpasswort-Zwang (`mustChangePassword = true`) zuerst das Initialpasswort aendern kann, bevor es die verpflichtende MFA-Einrichtung abschliesst (alle uebrigen Routen bleiben bis zur aktiven MFA-Methode blockiert).
- **`templates/identity/security.html.twig`:** Zeigt bei gleichzeitigem `mustChangePassword` und `setupRequired` zuerst den Erstpasswort-Hinweis und die Passwortwechsel-Karte (`#security-tab-credentials`) an, waehrend E-Mail-, Profil- und Benachrichtigungsbereiche bis zum MFA-Abschluss verborgen bleiben.

### Fail-Closed-Maskierung sensibler Abwesenheitscodes (`H-02`)

- **`ReportingAccessPolicy::shouldMaskSensitiveNote()` (`src/Reporting/Application/Security/ReportingAccessPolicy.php`):** Prueft `$this->isAreaAllowedForPlaner($actor, $staff->areaId)` ausschliesslich noch fuer `UserRole::Planer` **mit** `Permission::ScheduleEdit`. Benutzerdefinierte Rollen ohne `ScheduleViewSensitive` sowie rein lesende Planer ohne `ScheduleEdit` fallen strikt fail-closed auf `true` (Maskierung als neutrales `"Abwesend"`) zurueck - sowohl in der Bereichsplan-Ansicht als auch im Wochenplan-PDF.

### Bereichsbindung fuer delegierte `ROLE_PLANER` in der Personalverwaltung (`H-03`)

- **`ListStaffMembersHandler` (`src/StaffManagement/Application/ListStaffMembers/ListStaffMembersHandler.php`):** Filtert fuer bereichsgebundene `ROLE_PLANER`-Konten (`$actor->getAllowedAreaIds() !== []`) sowohl `$visibleStaffMembers` als auch die auswaehlbaren `$areaOptions` strikt auf die zugewiesenen Bereiche.
- **`StaffController` (`src/StaffManagement/Infrastructure/Http/StaffController.php`):**
  - `create()` und `edit()` filtern die Bereichsauswahl im Formular (bei genau einem erlaubten Bereich erfolgt eine Vorauswahl bei Neuanlage), pruefen bestehende `$existing->areaId` bei `edit()` (GET & POST) und werfen `AccessDeniedHttpException` (`403`) bei fehlender oder fremder `area_id`.
  - `toggleActive()` prueft `$existing->areaId` fuer bereichsgebundene Planer vor CSRF- und Handler-Ausfuehrung (`403`).
  - `reorder()` blockiert bereichsgebundene Planer generell mit `403` (im UI ueber `$canReorderStaff` ausgeblendet).

### `PersonalHomeFacilityGuard`-Paritaet (`H-04` & `L-03`)

- **`ReportingController::timesheetDefault()` (`src/Reporting/Infrastructure/Http/ReportingController.php`):** Autorisiert den Einstieg fuer Nicht-`ScheduleViewSensitive`-Akteure ueber `$this->accessPolicy->canViewTimesheet($actor, $parsedFacilityId, $linkedStaffId, $facility?->carrierId)` statt ueber einen isolierten `EmployeeViewOwnRecords`-Check.
- **`BuildEmployeeTimesheetHandler` (`src/Reporting/Application/EmployeeTimesheet/BuildEmployeeTimesheetHandler.php`):** Steuert `$canEditEmployeeRemarks` ueber `$isOwnTimesheet && $this->accessPolicy->canEditEmployeeOwnTimesheetRemarks(...)`.
- **`TimeTrackingController::respond()` & `RespondToTimeRecordEditHandler`:** Vorzeitige `isWithinTenantScope()`-Sperren vor `canRespondToRecord()` wurden entfernt, sodass verknuepfte Personal-Home-Besitzer ihre eigenen nachtraeglich geaenderten Stempelzeiten nach dem Vier-Augen-Prinzip bestaetigen oder rueckfragen koennen, waehrend fremde Eintraege strikt `403 Forbidden` liefern.
- **`BrandLogoController::showFacilityLogo()` (`src/Facility/Infrastructure/Http/BrandLogoController.php`):** Erlaubt den Abruf des Einrichtungs-Logos zusaetzlich ueber `PersonalHomeFacilityGuard::isPersonalHomeFacility()` fuer die verifizierte eigene Stamm-Einrichtung innerhalb desselben Traegers.

### Unveraenderte `PermissionGroup`-Bearbeitung & `StaffEdit`-Pflicht fuer Mobilitaet (`H-06` & `M-03`)

- **`UserManagementPolicy::assertCanModifyUser()` (`src/Identity/Domain/UserManagementPolicy.php`):** Ruft `assertCanAssignPermissionGroup()` nur noch auf, wenn sich `$permissionGroup?->getId()` oder `$newRole` gegenueber dem Zielkonto geaendert haben. Damit koennen Nicht-System-Admins (z. B. `ROLE_LEITUNG`) Konten mit einer vom Admin zugewiesenen `PermissionGroup` bearbeiten (z. B. Anzeigename), solange Gruppe und Rolle unveraendert bleiben; jeder Gruppen- oder Rollenwechsel durch Nicht-System-Admins bleibt strikt blockiert (`PrivilegeEscalationException`).
- **`StaffMobilityPolicy::canActorManageMobilityForFacility()` (`src/StaffManagement/Application/Mobility/StaffMobilityPolicy.php`):** Verlangt nun auch fuer `UserRole::RegionalLead` explizit `$actor->hasEffectivePermission(Permission::StaffEdit)` (analog zu `ROLE_CARRIER`).

### OPcache-Reset bei Cache-Clear & `/facilities`-Karten-Link (`L-01` & UX)

- **`SymfonyCacheClearer::clear()` (`src/Identity/Infrastructure/SystemOperations/SymfonyCacheClearer.php`):** Fuehrt nach dem Leeren der Symfony-Caches und Verzeichnisse `if (function_exists('opcache_reset')) { @opcache_reset(); }` aus (mit optionalem `ext-zend-opcache`-Eintrag in `composer-dependency-analyser.php`, analog zu `ext-exif`).
- **`FacilityController::index()` & `templates/facility/index.html.twig`:** Ersetzen den bisherigen Button **`Wochenplan`** auf den Einrichtungskarten durch **`Dienstplan-Freigabe-Uebersicht`** (`app_schedule_releases`), berechtigungsgesteuert ueber `viewScheduleReleases` (`ScheduleViewPublic` und `ScheduleEdit` auf Einrichtung oder mindestens einem erlaubten Bereich; `0` zusaetzliche SQL-Abfragen).

### Absicherung & Qualitaetstore (Phase 28C-1)

- **Tests:** `tests/Functional/Phase28C1SecurityWorkflowTest.php` (`7/7`, 119 Assertions), `tests/Unit/Identity/DatabaseFieldEncryptorTest.php` (`7/7`), `tests/Unit/Identity/UserManagementPolicyTest.php` (`7/7`), `tests/Unit/StaffManagement/StaffMobilityPolicyTest.php` (`4/4`) sowie `NPlusOneQueryGuardTest` (`11/11`).
- **Vollstaendige Pruefungen:** `composer check-all` (**19/19 OK**), `composer test-mariadb` (**3/3 OK**), `composer test-mutation` (**100 % Mutation Code Coverage**, **85,96 % MSI** / **85 % Covered Code MSI** fuer die 31 kritischen Dateien inkl. `UserManagementPolicy.php`), `npm run test:e2e` (**10/10 OK**), `composer test-coverage-domain` (**90,63 %**).

---

## 20. Phase 28C-2: Aktor-unabhaengiges EES-Hashing, Audit-Vollstaendigkeit & Concurrency-Hardening

Phase 28C-2 schliesst die verbleibenden Pre-1.0-Deep-Audit-Befunde aus Rechenkern, EES-Integritaet, Audit-Vollstaendigkeit und Nebenlaeufigkeit (`RB-01`, `RB-02`, `RB-03`, `H-05`, `M-01`, `M-02`, `M-04`, `L-02`).

### Aktor-unabhaengiges kanonisches EES-Hashing (`RB-02`)

- **Problem:** Zuvor projizierte `BuildEmployeeTimesheetHandler` abgeschlossene Monate fuer `ROLE_MITARBEITER` mit `publishedOnly: true`, fuer Leitungs-/Traeger-/Admin-Rollen sowie in `BuildBulkMonthlyTimesheetHandler` jedoch mit `publishedOnly: false`. Unveroeffentlichte Entwurfsaenderungen fuehrten dadurch zu unterschiedlichen SHA-256-Hashs und falschen `"Nach Unterschrift geaendert"`-Warnungen zwischen den Rollen.
- **Kanonische Regel ueber alle EES-Endpunkte:**
  - `BuildEmployeeTimesheetHandler::handle()` setzt `publishedOnly = $isCompletedMonth || !$canViewAllStaff` (damit sehen auch `ROLE_LEITUNG`/`ROLE_REGIONAL_LEAD`/`ROLE_CARRIER` auf ihrer persoenlichen Stamm-Einrichtung selbst in laufenden Monaten keine unveroeffentlichten Entwuerfe).
  - `BuildBulkMonthlyTimesheetHandler::handle()` projiziert mit `publishedOnly: $isCompletedMonth`.
  - `SignTimesheetHandler::handle()` nutzt denselben kanonischen Pfad ueber `BuildEmployeeTimesheetHandler`.
  - `BuildFacilityDashboardHandler::buildEesReminders()` projiziert stets mit `publishedOnly: true` (und laedt angrenzende ISO-Wochenjahre lesend nach).
  - `WeekScheduleRecord::hasUnpublishedDraftEdits()` und `BuildEmployeeTimesheetHandler::hasUnpublishedDraftsForMonth()` speisen das View-Flag `$hasUnpublishedDraftsInMonth` (`EmployeeTimesheetView`, `BulkMonthlyTimesheetView`), sodass berechtigte Leitungs-/Traegerrollen in `templates/reporting/timesheet.html.twig` und `templates/reporting/timesheet_bulk.html.twig` einen ruhigen Hinweisbanner (`alert alert-info no-print`) erhalten.

### Lueckenlose EES-Audit-Protokollierung nach Unterschrift (`M-01`)

- Alle Handlers, die unterschriebene Monatsdaten veraendern koennen, injizieren optional `?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null` (Deptrac-konform ueber `src/Contracts/`):
  - `RecordSickLeaveRangeHandler` (`source: 'absence_requests.record_sick_leave'`, nur wenn sich ein Snapshot geaendert hat)
  - `SubmitSelfSickReportHandler` (`source: 'absence_requests.self_sick_report'`, analog)
  - `RequestSickCertificateHandler` (`source: 'absence_requests.request_sick_certificate'`, wenn `convertKarenzToCertificateInWorkspace() > 0`)
  - `DecideAbsenceCancellationHandler` (`source: 'absence_requests.approve_cancellation'`, bei Genehmigung und `revertRequestFromWorkspace() > 0`)
  - `SaveWeekScheduleHandler::notifyChangedMonthsAfterScheduleSave()` meldet zusaetzlich Aenderungen an einrichtungsweiten Tageshinweisen (`facilityDayNotices`, z. B. `Feiertag` / `Konzeptionstag`) fuer alle aktiven und betroffenen Mitarbeitenden der jeweiligen Monate mit `metadata['facility_day_notice_changed'] = true` (dedupliziert pro `(staffId, YYYY-MM)`).
  - `PublishWeekScheduleHandler` (`source: 'shift_planning.publish_week_schedule'`) und `PublishMultipleWeeksHandler` (`source: 'shift_planning.publish_multiple_weeks'`) melden in Phase 28C-Delta zusaetzlich jede Freigabe eines geaenderten Entwurfs (Zeilen- oder `facilityDayNotices`-Diff gegen den bisherigen freigegebenen Stand), sodass auch das spaetere Freigeben eines vorab gespeicherten Entwurfs ueber einen bereits signierten Monat lueckenlos protokolliert wird.
  - `AdoptAutoScheduleDraftHandler` (`source: 'automation.adopt_auto_schedule_draft'`), `DiscardAutoGeneratedWeekScheduleHandler` (`source: 'shift_planning.discard_auto_generated_week_schedule'`, bei `$discardedCount > 0`) und `ShiftChangeProposalService` (`source: 'shift_planning.shift_change_applied'`, fuer Initiator **und** Partner ueber alle jeweils betroffenen ISO-Wochen-/Jahresmonate inkl. jahresuebergreifender Tausche) ergaenzen in Phase 29D das Inventar fuer die nahtlose Protokollierung bei Uebernahme, Verwerfung oder Schichtwechsel.
  - `DecideTimeCorrectionRequestHandler` (`source: 'time_tracking.time_correction_approved'`) prueft bei genehmigten Ueber-Nacht-Korrekturen (`$request->isProposedEndsNextDay() === true`), ob der Folgetag (`$workDate->modify('+1 day')`) in den naechsten Kalendermonat (inkl. Jahreswechsel `31.12. -> 01.01.`) faellt, und benachrichtigt in diesem Fall **beide** Monate ueber `TimesheetSignatureChangeNotifierInterface` (zusaetzlicher Kontext `overnight_spillover: true`, `work_date`, `spillover_date`, `correction_request_id`).

### Integritaets- & Nebenlaeufigkeitsschutz (`H-05`)

- **Datenbank-Unique-Constraint fuer EES-Revisionen:** Migration `migrations/Version20270106100000.php` und `TimesheetSignatureEntity` erzwingen `UNIQUE(facility_id, staff_id, year, month, revision)` (`uniq_ts_sig_month_revision`) auf MariaDB/MySQL und SQLite.
- **Orphan-Cleanup bei Rennbedingungen:** Verliert ein paralleler `DrawnCanvas`-Signaturversuch gegen `DuplicateTimesheetSignatureRevisionException`, entfernt `SignatureStorageService::deleteOrphanFile()` die uncommittete PNG-Datei aus `var/storage/signatures/`, bevor die gewinnende Revision idempotent zurueckgegeben wird.
- **Optimistischer Revisions-Guard & Session-Management:** `ScheduleController::save()` weist veraltete `expectedServerRevision`-Payloads mit `HTTP 409 Conflict` (`code: 'schedule_conflict'`) ab; Kiosk- und EES-Repositories nutzen `SQLitePlatform`-geschuetztes `PESSIMISTIC_WRITE`-Locking sowie `Doctrine\Bundle\DoctrineBundle\Registry::resetManager()` nach `UniqueConstraintViolationException`.

### Absicherung & Qualitaetstore (Phase 28C-2)

- **Tests:** `tests/Unit/ShiftPlanning/Domain/BreakCalculatorTest.php`, `tests/Unit/TimeTracking/TrackedWorkTimeCalculatorTest.php`, `tests/Unit/Reporting/Phase28C2SaldoAndBoundaryTest.php` (`4/4`, 49 Assertions), `tests/Unit/ShiftPlanning/SaveWeekScheduleHandlerTest.php`, `tests/Functional/Phase28C2AuditConcurrencyAndWeekendPdfTest.php` (`4/4`, 51 Assertions), `tests/Frontend/json-response.test.ts`, `MigrationsSchemaSyncTest` (`1/1`, 278 Assertions) und `NPlusOneQueryGuardTest` (`11/11`, 74 Assertions).
- **Vollstaendige Pruefungen:** `composer check-all` (**19/19 OK**), `composer test-mariadb` (**3/3 OK**), `composer test-mutation` (**100 % Mutation Code Coverage**, **86,66 % MSI** / **86 % Covered Code MSI**, 1.885 / 2.182 Mutanten getoetet), `npm run test:e2e` (**10/10 OK**), `composer test-coverage-domain` (**90,64 %**).

---

## 21. Phase 29A: Art.-9-DSGVO, SSRF, RBAC, Re-Auth, Crypto, Rate-Limits & Proxy-Haertung (`S1-01`..`S1-12`)

Phase 29A setzt alle 12 Sicherheits- und Datenschutzbefunde aus Etappe 1 des Paranoia-Audits (`S1-01`..`S1-12`) produktiv um. Sie fuehrt eine Multi-Plattform-Migration (`migrations/Version20270107100000.php`) fuer die Verschluesselung dreier zusaetzlicher Datenbankspalten ein und sichert alle Regeln durch dedizierte Unit- und Funktionaltests ab.

### Art.-9-DSGVO-Schutz in E-Mails, Diensttausch-Hub & Team-Ansichten (`S1-01`, `S1-02`, `S1-03`)

- **`S1-01` - Neutrale externe E-Mails & Empfaenger-Scoping fuer Krankmeldungen:**
  - `NotificationEmailBridge` (`resolveEmailSubject()`, `neutralHealthEmailCopy()`) erzwingt fail-closed nach `NotificationType` neutrale Betreffs und Texte fuer externe E-Mail-Server (die interne In-App-Benachrichtigung in `user_notifications` bleibt fuer berechtigte Leitungen detailliert und AES-256-GCM-verschluesselt):
    - `NotificationType::SickReportSubmitted`: Betreff `"[Dienstplan] Neue Meldung in Ihrer Einrichtung"`, Text/HTML mit allgemeinem Portal-Hinweis und `actionUrl` - **ohne** Mitarbeitername, Zeitraum, `K`/`KA`/`KO`/`KK` oder Anpassungstexte.
    - `NotificationType::SickCertificateRequested`: Betreff `"[Dienstplan] Neuer Hinweis zu einer Meldung"`, Text/HTML mit allgemeinem Portal-Hinweis und `actionUrl` - **ohne** `AU`, `KO -> KA`, `certificate_request_note` oder Zeitraum.
  - `PublishedScheduleEmailContentBuilder::formatOwnDaySummary()` maskiert eigene sensible Gesundheitshinweise per `AbsenceCodeCatalog::isSensitiveHealthNote()` (`K`, `KA`, `KO`, `KK`, `Mutterschutz`, `Beschaeftigungsverbot`, `Kur`, `Reha`, `Kind krank`) auch im eigenen E-Mail-Abschnitt auf neutrales `"Abwesend"` (eigener Urlaub `U` bleibt sichtbar; die authentifizierte Web-Ansicht bleibt detailliert).
  - `ShiftChangeProposalService` maskiert sensible Zusammenfassungen (`initiatorOriginalSummary` / `partnerOriginalSummary`) vor dem Versand in `notifyOnProposalSubmitted()` und `notifyOnProposalDecided()` (insbesondere bei `ShiftChangeProposalType::SickCoverage`).
  - `FacilityNotificationRecipientLookupInterface::findSensitiveFacilityRecipientIds()` (implementiert in `DoctrineFacilityNotificationRecipientLookup`, genutzt durch `SubmitSelfSickReportHandler`) liefert ausschliesslich aktive Einrichtungsnutzer mit effektivem `Permission::ScheduleViewSensitive` (und fuer `ROLE_PLANER` zusaetzlich passendem `allowedAreaIds`); bereichsfremde Planer sowie einrichtungsfremde globale `Admin`/`SuperAdmin` (selbst bei aktiviertem `receive_admin_facility_notifications`) erhalten **keine** Krankmeldungs-Benachrichtigungen mehr.
- **`S1-02` - Shift-Change-Hub ohne Krankheits-Orakel & ohne Entwurfs-Leak:**
  - `ShiftChangeProposalService::findDayEntry()` akzeptiert `$publishedOnly`: fuer Mitarbeitende (`$isEmployeeViewer`) lesen `loadHub()` und `submit()` strikt `$week->publishedAsWeekRecord()`, sodass unveroeffentlichte Entwurfsschichten niemals sichtbar werden.
  - Fuer bereichsbeschraenkte `ROLE_PLANER` werden Kollegen-Optionen in `loadHub()` auf eigene Zeile sowie bearbeitbare Bereiche begrenzt.
  - `isSickOnSelectedDate` ist fuer maskierte Betrachter immer `false`; die fruehere krankheitsexklusive Bezeichnung `"Abwesend (Vertretung benoetigt)"` wurde entfernt und durch einheitliches `ScheduleViewPolicy::MASKED_ABSENCE_LABEL` (`"Abwesend"`) fuer saemtliche Abwesenheitsarten ersetzt.
  - `ShiftChangeProposalValidator::validate()` akzeptiert `sick_coverage` fuer jede Abwesenheit (`isAbsenceNoteForColleagueMasking()`) und nutzt eine neutrale Fehlermeldung ohne Krankheitsbestaetigung (`"Fuer die ausgewaehlte Person liegt an diesem Tag kein Abwesenheitseintrag im Dienstplan vor."`).
  - `toProposalView()` maskiert `initiatorOriginalSummary` und `partnerOriginalSummary` symmetrisch ueber `shouldMaskSensitiveNote()` und `containsAbsenceOrSensitiveNote()`.
- **`S1-03` - Vereinheitlichte `"Abwesend"`-Maskierung (Beseitigung des `"Abwesend = Krank"`-Seitenkanals):**
  - `AbsenceCodeCatalog::isAbsenceNoteForColleagueMasking()` klassifiziert saemtliche sensiblen Hinweise, alle `AbsenceCategory`-Abwesenheitsklassen (`FullPaid`, `PartialQuarter`, `PartialHalf`, `PartialThreeQuarters`, `NonWorkingDayTargetReduction`, `UnpaidNoTargetReduction`) sowie Zusatzschluesselwoerter (`kind krank`, `beschaeftigungsverbot`, `mutterschutz`, `elternzeit`, `sonderurlaub`, `kur`, `reha`, `krank`).
  - `WeekScheduleCalculatorService` (inkl. `maskBadgeIfSensitive()` fuer alle `ApprovedAbsenceBadge`-Typen, Unterdrueckung von Code-Badges/Legende und `colorHex = null`), `BuildAreaScheduleHandler::resolveDisplayNote()` und `BuildWeeklySchedulePdfHandler::resolveNormalDisplayNote()` (inkl. aller `badgeLabel` bei `$maskSensitive === true`) rendern saemtliche Kollegen- und Fremdbereichs-Abwesenheiten (`U`, `AZV`, `RT`, `BU`, `Frei`, `Fortbildung`, `Schule`, `K`, `KA`, `KO`, `KK` usw.) einheitlich als `"Abwesend"`. Eigene Zeilen sowie berechtigte Leitungen und zustaendige Planer sehen weiterhin die vollen Codes.

### SSRF-Schutz & Mail-Transport-Haertung (`S1-04`)

- **Injizierbarer DNS-/Public-IP-Guard:** Neues Interface `App\Notifications\Domain\Mail\HostDnsResolverInterface` und Implementierung `NativeHostDnsResolver` (`dns_get_record(..., DNS_A | DNS_AAAA)` mit Fallback auf `gethostbynamel()`).
- **`MailConfigurationValidator`:**
  - `isPublicIp()` und `isSafePublicHost()` blockieren `localhost`, `*.localhost`, `*.local`, `*.internal`, `*.home.arpa`, `*.lan`, private/reservierte/Loopback-/Link-Local-/CGNAT-/Multicast-IPv4- (`0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10`, `127.0.0.0/8`, `169.254.0.0/16`, `172.16.0.0/12`, `192.168.0.0/16`, `224.0.0.0/3`) und IPv6-Bereiche (`::`, `::1`, `fc00::/7`, `fe80::/10`, `ff00::/8`) sowie IPv4-mapped IPv6-Adressen (`::ffff:127.0.0.1`, `::ffff:10.0.0.1`, `::ffff:169.254.169.254`).
  - `assertHostResolvesToPublicIpsOnly()` schlaegt fail-closed fehl, sobald die DNS-Aufloesung leer ist oder **mindestens eine** aufgeloeste IP nicht oeffentlich ist (DNS-Rebinding-Schutz).
  - **SMTP-Port-Allowlist:** `MailConfigurationValidator::ALLOWED_SMTP_PORTS = [25, 465, 587, 2525]`; andere Ports werden sowohl beim Speichern als auch defensiv in `SmtpMailSender::send()` abgelehnt.
- **Redirect-Sperre (`'max_redirects' => 0`):** Gesetzt in `OAuth2AccessTokenFetcher`, `BrevoApiMailSender`, `MicrosoftGraphMailSender` und `ResendApiMailSender`.
- **Bereinigte Verbindungsfehler (Anti-Port-Scanning):** `SmtpMailSender::send()` und `OAuth2AccessTokenFetcher::fetchAccessToken()` protokollieren bereinigte technische Ursachen ausschliesslich serverseitig via `LoggerInterface` und liefern an UI/`lastTestError` nur noch generische Meldungen ohne `Connection refused`, TCP-Errno, interne IPs oder aufgeloeste Adressen.

### RBAC, Bereichs-Isolation & Custom-`PermissionGroup`-Durchsetzung (`S1-05`, `S1-06`, `S1-08`)

- **`S1-05` - `FacilityExportData`-Sperre fuer `ROLE_PLANER`:** `Permission::FacilityExportData` wurde aus `DelegationCeiling::delegatablePermissionsForRole(UserRole::Planer)` entfernt. Zusaetzlich verweigert `FacilityAccessVoter::canExportFacilityData()` den Export fuer bereichsbeschraenkte Planer (`allowedAreaIds !== []`), sodass `/facilities/{id}/export` und `/export/download` `HTTP 403` liefern und der Link in Navigation und Einstellungen verborgen bleibt.
- **`S1-06` - Effektive Berechtigungen auf Traeger-Routen & `canPerformOwnSelfService()`:**
  - `MailSettingsController::requireCarrierMailAccess()` prueft `Permission::FacilityManageMailSettings`.
  - `CarrierController::assertCanManageCarrierTerminology()` und `BrandLogoController::assertCanManageCarrierBranding()` pruefen `Permission::FacilityManageSettings`.
  - `CarrierController::assertCanManageCarrierExportPassword()` prueft `Permission::FacilityExportData`.
  - `AppShellNavigationBuilder` blendet die zugehoerigen Traeger-Unterpunkte (`carrier_branding`, `carrier_terminology`, `carrier_mail`, `carrier_export_password`) ohne das jeweilige effektive Recht (oder `CarrierManage`) aus.
  - `PersonalHomeFacilityGuard::canPerformOwnSelfService()` umfasst zusaetzlich `Permission::ScheduleViewPublic`; `ScheduleController::week()` und `ReportingAccessPolicy` (`canExportPersonalWeeklySchedulePdfForTarget()`, `canViewEmployeePeriodSchedule()`, `canViewPersonalCalendar()`) ersetzen blosse `isPersonalHomeFacility()`-Aufrufe durch `canPerformOwnSelfService()` bzw. pruefen die effektiven Rechte (`ScheduleViewPublic` / `EmployeeViewOwnRecords`), waehrend `FacilityAccessVoter::voteOnPersonalHomeFacility()` Team-`ScheduleViewPublic` strikt auf `false` belaesst.
- **`S1-08` - Bereichs-Isolation fuer `ROLE_PLANER` bei `?area=`, `?view=personal&staff=` & Planungskennzahlen:**
  - `ScheduleViewPolicy::canViewPlanningMetrics()` akzeptiert optional `?StaffMemberRecord $staff = null` und prueft bei bereichsbeschraenkten `ROLE_PLANER` die Bereichszugehoerigkeit (uebergeben durch `WeekScheduleCalculatorService`).
  - `ScheduleController::week()` erzwingt `allowedAreaIds` fuer `?area=` in **allen** Ansichtsmodi (nicht nur `view=simple`) und filtert in `view=personal` sowohl `$selectableStaff` als auch den expliziten `?staff=`/`?staffId=`-Zugriff auf eigene Zeile und erlaubte Bereiche (`HTTP 403` bei bereichsfremder Person).

### Re-Authentifizierung bei Credential-Aenderungen (`S1-07`)

- `AccountSecurityController` (mit `CREDENTIAL_MUTATION_STEP_UP_ACTION = 'account.credential_mutation'` und optionalem `StepUpProofStoreInterface`), `templates/identity/security.html.twig` und `assets/security/passkeys.ts` verlangen `current_password` (oder einen gueltigen einmaligen Step-Up-Proof) fuer:
  - **Passkey-Registrierung** (`POST /account/security/passkeys/options` & `/verify`), **ausgenommen** die verpflichtende MFA-Ersteinrichtung (`isMfaMandatory && !$totpEnabled && $existing === []`). Die bestaetigte Re-Auth wird mit `120 s` TTL und Einmal-Verbrauch in der Session (`_identity_passkey_reg_reauth`) zwischen `/options` und `/verify` gebunden.
  - **Passkey-Loeschung** (`POST /account/security/passkeys/{id}/delete`) via Passwortfeld in `#delete-passkey-dialog`.
  - **Ueberschreiben einer bestehenden Kiosk-PIN** (`POST /account/security/kiosk-pin`, sobald `$user->hasKioskPin()` wahr ist).

### Kiosk-`no-store`, neue verschluesselte Spalten, IP-Rate-Limits & Proxy-Haertung (`S1-09`..`S1-12`)

- **`S1-09` - Strikte `no-store`-Header auf Kiosk-Endpunkten:** `SecurityHeadersSubscriber` setzt fuer `/kiosk` und `/kiosk/*` (ausgenommen `manifest.webmanifest`) inklusive `GET /kiosk/{facilityId}` und `GET /kiosk/{facilityId}/avatar/{userId}` bedingungslos `Cache-Control: no-store, private` und `Pragma: no-cache`; `KioskController::avatar()` ersetzt `private, max-age=3600` durch `no-store, private` + `Pragma: no-cache`.
- **`S1-10` - Verschluesselung von `mail_outbox.subject` & `shift_change_proposals.*_original_summary`:**
  - `MailOutboxEntity::$subject`, `ShiftChangeProposalEntity::$initiatorOriginalSummary` und `$partnerOriginalSummary` wurden auf `Types::TEXT` + `#[EncryptedField]` umgestellt und in `NotificationsFieldEncryptionRotationParticipant` bzw. `ShiftPlanningFieldEncryptionRotationParticipant` registriert (automatisch erfasst durch `app:security:encrypt-legacy-fields` und `app:security:rotate-encryption-key`).
  - Die Multi-Plattform-Migration `migrations/Version20270107100000.php` verbreitert alle drei Spalten auf `LONGTEXT` (MariaDB/MySQL) bzw. `CLOB` (SQLite) inkl. vollstaendigem `down()`.
- **`S1-11` - IP-Rate-Limiting auf `POST /kiosk` und `POST /setup/*`:** `AuthRateLimiterInterface` / `CacheAuthRateLimiter` ergaenzt um `checkIpAction()`, `recordIpActionFailure()` und `resetIpAction()` (`auth_ip_action_<sha256>`, 15-Minuten-Fenster). `KioskController::entry()` begrenzt fehlgeschlagene `kiosk_code`-Versuche auf **`10` pro IP / `900 s`** (`HTTP 429` + `Retry-After`); `SetupController` (`migrate()` und `createSuperAdmin()`) begrenzt fehlgeschlagene `APP_SETUP_TOKEN`-Versuche auf **`5` pro IP / `900 s`** (`HTTP 429` + `Retry-After` + Server-Log mit gehashtem IP-Praefix).
- **`S1-12` - Gehaertete `trusted_headers` & `TRUSTED_PROXIES`-Warnung:** `config/packages/framework.yaml` entfernt `'x-forwarded-host'` (`trusted_headers: ['x-forwarded-for', 'x-forwarded-proto', 'x-forwarded-port']`). `.env` warnt explizit davor, `TRUSTED_PROXIES=REMOTE_ADDR` auf direkt aus dem Internet erreichbaren Shared-Hosting- oder VServer-Instanzen ohne bereinigenden Reverse-Proxy zu setzen.

### Absicherung & Qualitaetstore (Phase 29A)

- **Neue & aktualisierte Tests:** `tests/Unit/Security/Phase29ASecurityUnitTest.php` (`6/6`, 126 Assertions), `tests/Functional/Phase29ASecurityWorkflowTest.php` (`5/5`, 128 Assertions) sowie aktualisierte Sicherheits-Assertions in `RoleAllowedPermissionsPolicyTest`, `ShiftChangeProposalValidatorTest`, `LoadWeekScheduleHandlerTest`, `MailDriversUnitTest`, `MailConfigurationWorkflowTest`, `ShiftChangeWorkflowTest`, `DayDetailsAndCompositeNotesTest`, `SelectiveDatabaseFieldEncryptionWorkflowTest`, `PasskeyAuthFlowTest`, `SupportTicketsAndAdminSilenceWorkflowTest`, `BrandLogoWorkflowTest`, `FlexibleTerminologyWorkflowTest`, `FunctionOverviewWorkflowTest`, `TimesheetSignatureWorkflowTest` und `AppShellNavigationBuilderTest`.
- **Qualitaetstore:** `composer check-all` (**19/19 OK**), `composer test-mariadb` (**3/3 OK**), `composer test-mutation` (**100 % Mutation Code Coverage**, **86,89 % MSI** / **86 % Covered Code MSI**, 1.890 / 2.182 Mutanten getoetet), `npm run test:e2e` (**10/10 OK**), `composer test-coverage-domain` (**90,61 %**), `NPlusOneQueryGuardTest` (**11/11 OK**), `MigrationsSchemaSyncTest` (OK).

---

## 22. Phase 29C: EES-Snapshot v2, Audit-Kaskade, Loeschsperre, Kita-Jahr-Anker & Mobilitaets-Haertung

Phase 29C erweitert die elektronische Monats-Unterschrift (EES) und die Personalmobilitaet ohne Aufweichung bestehender Sicherheitsgrenzen (`S2-02`, `S2-05`, `S2-06`, `S2-13`, `S3-07`, `S3-11`):

- **Erweiterter EES-Snapshot-Hash (`TimesheetSnapshotHasher`, `S2-13`):**
  - `SNAPSHOT_VERSION = 'v2'`, `LEGACY_SNAPSHOT_VERSION_V1 = 'v1'`; `hash(EmployeeTimesheetView $view, string $version = self::SNAPSHOT_VERSION)`.
  - `v2` ergaenzt gegenueber `v1` die Kopfdaten (`area_name`, `facility_name`, `personnel_number`, `staff_display_name`), die Tages-Begruendungs- und Bestaetigungsfelder (`actual_correction_reason`, `physical_presence_label`, `spontaneous_overtime_reason`, `tracked_confirmation_status`), den Storno-Grund je Gutschrift (`revocation_reason`) sowie `totals.tail_boundary_delta_minutes`.
  - `BuildEmployeeTimesheetHandler::buildSignatureSummary()` uebergibt `$activeSignature->getSnapshotVersion()`, sodass bestehende `v1`-Signaturen rueckwaertskompatibel ohne Fehlalarm verifiziert werden.
- **Kaskadierende `timesheet.modified_after_signature`-Audit-Benachrichtigungen & Stammdaten-Trigger (`S2-13`):**
  - `DoctrineTimesheetSignatureChangeNotifier::notifyMonthDataChanged()` kaskadiert bei Aenderungen an einem Monat automatisch `timesheet.modified_after_signature` (mit `cascaded: true`, `origin_year`, `origin_month`) via O(1)-Batch-Abfrage `findActiveForStaffMonths()` auf alle nachfolgenden signierten Monate derselben `AnnualSummaryPeriod` (max. 12 Monate), da sich deren Uebertrag aendert.
  - Neue Methoden `notifyStaffSignedMonthsChanged()` und `notifyFacilitySignedMonthsChanged()` (gestuetzt auf `TimesheetSignatureRepositoryInterface::findAllActiveForStaff()` / `findAllActiveForFacility()`) decken Stammdaten-Mutationen ab: `UpdateStaffMemberHandler` (bei `affectsSignedTimesheets() === true`), `TransferStaffMemberHandler`, `UpdateFacilitySettingsHandler` (bei Aenderung von Name, `breakCalculationMode`, `timeTrackingEnabled`, `timeTrackingEnabledFrom`, `annualSummaryCutoffOverride` oder `overtimeCalculationSource`) sowie `ScheduleCodeTemplateManager` (Update, Toggle, Loeschen fuer Einrichtungs- und Traeger-Codes).
- **Loeschsperre fuer Mitarbeitende mit signierten EES-Nachweisen (`S2-13`):**
  - Neuer Deptrac-konformer Port `App\Contracts\Reporting\TimesheetSignaturePresenceLookupInterface::hasAnySignatureForStaff()`, implementiert in `DoctrineTimesheetSignatureRepository` (einzelne `COUNT(s.id)`-Abfrage).
  - `DeleteStaffMemberHandler` blockiert das endgueltige Loeschen bei vorhandener Signatur mit `StaffHasSignedTimesheetsException` (Verweis auf `Sec. 16 Abs. 2 ArbZG` und Empfehlung zur Deaktivierung); `StaffController::delete()` faengt die Exception ab, setzt einen deutschen Fehler-Flash und leitet auf `app_staff_index` um.
- **Kita-Jahr-Stabilitaet beim Anlegen des Folgejahres (`S2-13`):**
  - `MultiYearReportingWorkspaceResolver::resolveForPeriod()` verankert `primarySnapshot` primaer auf `$period->startYear()` (Fallback: `endYear`) und mischt nur neu im `endYear` hinzugekommene Mitarbeitende ein. Dadurch verfaelscht das Anlegen des naechsten Kalenderjahres niemals bereits signierte August-Dezember-Monate im Kita-Jahr (`31.07.`).
- **Nebenlaeufigkeit & Unique-Constraint fuer dauerhafte Versetzungen (`S3-11`, `migrations/Version20270108100000.php`):**
  - Multi-Plattform-Migration `Version20270108100000.php` erzwingt `UNIQUE(source_staff_id)` (`uniq_staff_transfers_source_staff`, synchronisiert mit `StaffTransferEntity`).
  - `TransferStaffMemberHandler` und `CreateStaffSecondmentHandler` nutzen DBAL-Transaktionen mit Nicht-SQLite-`FOR UPDATE`-Lock auf `staff_members` (catching `UniqueConstraintViolationException`); `CancelStaffSecondmentHandler` prueft und bereinigt Ziel-Schichten transaktional; `ApplyDueStaffTransferRelinksHandler` verarbeitet jeden ausstehenden Relink einzeln transaktional ueber `StaffTransferRepositoryInterface::findByIdForUpdate()` (`LockMode::PESSIMISTIC_WRITE` ausserhalb von SQLite) inklusive `relink_skipped_non_facility_role`-Audit-Event.
- **Absicherung & Qualitaetstore (Phase 29C):**
  - `Phase29CEesMobilityRolloverUnitTest` (**8/8 OK**, 67 Assertions), `Phase29CEesMobilityRolloverWorkflowTest` (**5/5 OK**, 52 Assertions), `MigrationsSchemaSyncTest` (**1/1 OK**, 278 Assertions), `NPlusOneQueryGuardTest` (**11/11 OK**, 74 Assertions), `composer check-all` (**19/19 OK**, ParaTest `1.755` Tests), `composer test-mariadb` (**3/3 OK**), `composer test-mutation` (**100 % Coverage, 86,4 % MSI / 86 % Covered MSI**, `1.970` killed / `6` timed out / `311` escaped von `2.287`), `npm run test:e2e` (**10/10 OK**), `composer test-coverage-domain` (**90,72 %**, `11.377 / 12.541`).

---

## Phase 29D: Planungs-Engine-, Freigabe-, Tausch- & EES-Ueber-Nacht-Haertungen (`S3-05`, `S3-06`, `S3-15`)

- **Bereichsisolierte Freigabe fuer eingeschraenkte `ROLE_PLANER` (`S3-06`):**
  - In `PublishWeekScheduleHandler` und `PublishMultipleWeeksHandler` fuehrt `publishForActor()` fuer Planerinnen/Planer mit eingeschraenktem Bereichs-Scope (`UserRole::Planer` mit nicht-leeren `allowedAreaIds`) ausschliesslich einen bereichsbezogenen Merge auf `publishedSnapshot` durch: Nur Zeilen mit `canEditStaffRow() === true` werden finalisiert und uebernommen; fremde Zeilen behalten ihren bisherigen Freigabestand sowie unberuehrte Entwurfs-Flags (`autoGenerated`), und `facilityDayNotices` behalten `$prevPub->facilityDayNotices`. Dadurch kann kein eingeschraenkter `ROLE_PLANER` fremde Bereiche still freigeben oder spaetere Freigabe-Benachrichtigungen anderer Bereiche unterdruecken.
- **Lueckenlose EES-Protokollierung bei Schichtwechseln & Ueber-Nacht-Zeitkorrekturen (`S3-05`, `S3-15`):**
  - `ShiftChangeProposalService` injiziert `?TimesheetSignatureChangeNotifierInterface` sowie `?StaffSecondmentLookupInterface`, prueft ausgehende Abordnungen und aktive Abwesenheiten/Krankmeldungen und meldet alle durch Direkt-Anwendung, Partner-Zustimmung oder Planer-Genehmigung veraenderten Monate beider Beteiligter als `timesheet.modified_after_signature` (inkl. Jahreswechsel-Tausch `30.12. <-> 02.01.`).
  - `DecideTimeCorrectionRequestHandler` benachrichtigt bei monatsuebergreifenden Nacht-Zeitkorrekturen (`proposedEndsNextDay === true`) sowohl den Startmonat als auch den Folgemonat (inkl. `31.12. -> 01.01.`), sodass eine bereits gesetzte EES-Signatur im Folgemonat ebenfalls ein `modified_after_signature`-Audit-Ereignis und einen `revisionMismatch`-Hinweis ausloest.
- **Absicherung & Qualitaetstore (Phase 29D):**
  - `Phase29DEngineRulesSwapsUnitTest` (**8/8 OK**, 106 Assertions), `Phase29DEngineRulesSwapsWorkflowTest` (**4/4 OK**, 52 Assertions), `NPlusOneQueryGuardTest` (**11/11 OK**, 74 Assertions), `composer check-all` (**19/19 OK**, ParaTest `1.767` Tests / `22.294` Assertions), `composer test-mariadb` (**3/3 OK**), `npm run test:e2e` (**10/10 OK**), `composer test-coverage-domain` (**91,25 %**, `11.676 / 12.796` Zeilen).

---

## 23. Phase 29E: Transaktionale Einreichung, Retention-Isolation, Advisory Locks & `MailOutboxProcessor`-Haertung (`S3-08`, `S3-10`, `S3-16`)

Phase 29E haertet die Betriebssicherheit bei nebenlaeufigen Cronjobs, fehlerhaften Mail-Outbox-Eintraegen, automatischen Abwesenheitsgenehmigungen sowie nicht-kritischen Post-Commit-Nebenwirkungen - ohne zusaetzliche Composer-Abhaengigkeiten und vollstaendig kompatibel zu Shared Webhosting und VServern.

### Automatisch genehmigter Ueberstundenabbau & EES-Audit (`S3-10`)

- **`SubmitAbsenceRequestHandler`:** Kapselt Einrichtungs-Sperre (`FOR UPDATE` ausserhalb von `SQLitePlatform`), Selbstueberlappungspruefung (`assertNoSelfOverlap()`), Abordnungspruefung (`StaffSecondmentLookupInterface`), Kontingentbewertung, optionale Sofort-Auto-Genehmigung fuer stundenweisen Mehrzeitabbau (`autoApproveHourlyOvertimeReduction`) und scoped Workspace-Speicherung in einer expliziten DBAL-Transaktion (`beginTransaction()` / `flush()` / `commit()` / `rollBack()`).
- **EES-Aenderungsmeldung nach Auto-Genehmigung:** Wird ein `OvertimeReductionHourly`-Antrag direkt beim Einreichen automatisch genehmigt (`status === AbsenceRequestStatus::Approved`), ruft der Handler post-commit fuer jeden betroffenen Kalendermonat `TimesheetSignatureChangeNotifierInterface::notifyMonthDataChanged()` mit `source: 'absence_requests.absence_auto_approved'` und `metadata['auto_approved'] = true` auf. Dadurch bleibt das `timesheet.modified_after_signature`-Audit-Log auch bei automatischem Ueberstundenabbau in bereits signierten Monaten lueckenlos.

### Shared-Hosting-sichere Advisory Locks, per-User Retention-Transaktionen & Post-Commit-Resilienz (`S3-16`)

- **`AdvisoryFileLockService` & `AdvisoryLockHandle` (`src/SharedKernel/Infrastructure/Concurrency/`):**
  - Verwendet natives PHP `flock(LOCK_EX | LOCK_NB)` auf Lock-Dateien unter `%app.lock_storage_dir%` (`%kernel.project_dir%/var/locks` in Produktion/Dev bzw. `%kernel.cache_dir%/test_locks` unter `when@test` in `config/services.yaml`; `AdvisoryLockHandle.php` ist vom DI-Autowiring ausgeschlossen).
  - Bereinigt Lock-Namen strikt auf `[a-zA-Z0-9._-]+`, verhindert ueberlappende Cron-Laeufe nicht-blockierend und benoetigt keinerlei externe Dienste (kein Redis, kein Memcached, keine neuen Composer-Pakete).
- **`ProcessAccountRetentionHandler` & `AccountRetentionResult`:**
  - Live-Laeufe (`!$command->dryRun`) akquirieren vorab den nicht-blockierenden Lock `'account_retention'`. Haelt bereits ein anderer Worker den Lock, bricht der Lauf sauber mit `AccountRetentionResult::$skippedDueToLock = true` ab (inkl. PSR-3-`warning`-Log).
  - Vorgelagerte faellige Mitarbeiter-Versetzungen (`dueTransferRelinkProcessor->processDueRelinks($now)`) sind per `try/catch (\Throwable)` abgesichert, damit ein einzelner Relink-Fehler den Retention-Lauf nicht abbricht.
  - **Isolierte per-User-DBAL-Transaktionen:** Jeder Benutzer wird in einer eigenen Transaktion (`beginTransaction()` / `flush()` / `commit()`) verarbeitet. Schlaegt die Finalisierung oder Anonymisierung bei User A fehl, wird ausschliesslich User A zurueckgerollt, `EntityManager::clear()` ausgefuehrt, der Fehler per PSR-3 geloggt, `AccountRetentionResult::$failedCount` erhoeht und User B regulaer weiterverarbeitet. Avatar-Dateien werden erst nach erfolgreichem Commit geloescht.
- **Resiliente Post-Commit-Hooks (kein HTTP 500 nach erfolgtem Commit):**
  - `DoctrineNotificationDispatcher::dispatchWithReport()` faengt `\Throwable` getrennt um `notificationRepository->saveAll()` sowie um jeden einzelnen `emailBridge->deliverForItem()`-Aufruf ab und protokolliert Fehler via PSR-3, sodass eine fehlerhafte Zustellung andere Empfaenger oder die bereits committete Fachaktion nicht stoert.
  - Analog sind nicht-kritische Post-Commit-Benachrichtigungen, EES-Aenderungsmeldungen und Audit-Aufrufe in `DecideAbsenceRequestHandler`, `DecideAbsenceCancellationHandler`, `DecideTimeCorrectionRequestHandler`, `DecideRemoteWorkRequestHandler`, `RequestSickCertificateHandler`, `ShiftChangeProposalService`, `RecordSickLeaveRangeHandler`, `SubmitSelfSickReportHandler`, `SubmitAbsenceRequestHandler`, `GrantOvertimeCreditHandler` und `RevokeOvertimeCreditHandler` gegen `\Throwable` abgesichert (PSR-3-Fehlerlog statt HTTP 500 nach Commit).

### `MailOutboxProcessor`-Haertung gegen Poison-Messages, Tenant-Lecks & Cron-Rennen (`S3-08`)

- **Poison-Message-Schutz ohne Doppel-Inkrement:**
  - `DoctrineMailOutboxRepository::tryClaimForProcessing()` inkrementiert `attempts = attempts + 1` atomar direkt beim `UPDATE ... SET status = 'processing', locked_at = :lockedAt, attempts = attempts + 1 WHERE id = :id AND status = 'pending'`.
  - `MailOutboxEntity::markSent()`, `scheduleRetry()` und `markFailed()` zaehlen `attempts` **nicht** mehr ein zweites Mal hoch; `MailOutboxProcessor` rechnet mit `$completedAttempts = max(1, $entry->getAttempts())`.
  - `DoctrineMailOutboxRepository::reclaimStaleLocks()` terminiert abgelaufene `processing`-Zeilen mit `attempts >= max_attempts` zuerst dauerhaft als `Failed` (`"Maximale Zustellversuche nach wiederholtem Timeout erreicht."`) und gibt erst danach verbleibende Zeilen mit `attempts < max_attempts` wieder als `Pending` frei. Abstuerzende Poison-Messages koennen dadurch niemals endlos zirkulieren.
- **Zeilen- und Mandantenisolation bei Entschluesselungs- oder Payload-Fehlern:**
  - `MailOutboxProcessor::processSingleConfigLocked()` umschliesst Hydration (`findByIdFresh()`), Entschluesselung (`toOutboundEmailMessage()`), Versand (`sendWithEntity()`) und Speichern pro Eintrag mit `try/catch (\Throwable)`.
  - Im Fehlerfall ruft er `DoctrineMailOutboxRepository::markEntryFailedById($entryId, $safeError)` auf (direktes DBAL-`UPDATE` + `entityManager->clear()`), protokolliert den bereinigten Fehler per PSR-3 (`SecretSanitizer`) und faehrt mit der naechsten Zeile bzw. dem naechsten Mandanten fort.
- **Sofortiger Abbruch bei nicht-wiederholbaren/deaktivierten Empfaengern:**
  - `MailSendResult` fuehrt `public bool $disabled = false` (`MailSendResult::disabled(string $reason)`). Liefert der Versand `$result->disabled === true` (z. B. deaktivierter Empfaenger oder blockierte fiktive `.invalid`/`.example`-Adresse), markiert `MailOutboxProcessor` die Nachricht sofort dauerhaft als `Failed` ohne 5-fache Wiederholungsversuche.
- **Cron-Serialisierung & In-Flight-Rate-Limit-Zaehlung:**
  - `processSingleConfig()` akquiriert fuer jeden Live-Lauf (`!$dryRun`) einen nicht-blockierenden Advisory Lock pro Konfiguration (`mail_outbox_config_<configId>`). Parallele Cron-Ausloeser derselben Konfiguration ueberspringen den Lauf sauber mit PSR-3-Warnung.
  - `DoctrineMailOutboxRepository::countSentSince()` zaehlt neben `status = 'sent' AND sent_at >= :since` zusaetzlich laufende `status = 'processing' AND locked_at >= :since`-Zeilen, sodass stuendliche und taegliche Einrichtungs-Rate-Limits selbst bei ueberlappenden Verarbeitungsversuchen nicht ueberschritten werden.

### Absicherung & Qualitaetstore (Phase 29E)

- **Tests:** `tests/Unit/Phase29EConcurrencyOutboxUnitTest.php` (**5/5 OK**, 31 Assertions), `tests/Functional/Phase29EConcurrencyOutboxWorkflowTest.php` (**7/7 OK**, 78 Assertions), `MigrationsSchemaSyncTest` (**1/1 OK**, 278 Assertions) und `NPlusOneQueryGuardTest` (**11/11 OK**, 74 Assertions).
- **Qualitaetstore:** `composer check-all` (**19/19 OK**, ParaTest `1.779` Tests), `composer test-mariadb` (**3/3 OK**, inkl. `FOR UPDATE`-Zeilensperren), `npm run test:e2e` (**10/10 OK**), `composer test-coverage-domain` (**91,25 %**, `11.676 / 12.796` Zeilen). `composer test-mutation` war nicht ausgeloest (`0` geaenderte Dateien innerhalb von `infection.json5`).

---

## 24. Phase 30B: Art.-9-DSGVO-Maskierung im Jahreskalender, Bereichs-Isolation, `PersonalHomeFacilityGuard`-Paritaet & Verschluesselung

Phase 30B sichert die Leitungs-Direkteintragung im Vier-Augen-Prinzip und den 12-Monats-Jahreskalender (`?tab=calendar`, `GET /facilities/{facilityId}/requests/calendar/day`) nach demselben Defense-in-Depth-Standard ab:

### Art.-9-DSGVO-Maskierung im 12-Monats-Jahreskalender (`Permission::ScheduleViewSensitive`)

- `BuildAnnualAbsenceCalendarHandler::computeProjection()` prueft `Permission::ScheduleViewSensitive` serverseitig sowohl fuer den HTML-Jahreskalender als auch fuer den JSON-Endpunkt `loadDayPayload()`.
- Bei `$canViewSensitive === false` maskiert `AbsenceQuotaEvaluator::createSickCalendarEntry()` saemtliche Krankmeldungen (sowohl aus dem Dienstplan als auch aus `sick_leave_records`) bereits in der Domain-Schicht auf die neutrale Kategorie `AnnualCalendarAbsenceEntry::CATEGORY_ABSENT_NEUTRAL` (`typeLabel: 'Abwesend'`, `shortCode: 'A'`, `isSick: false`).
- Im Kalender-Summenbild werden diese Tage in den neutralen `approvedCount` gefaltet (`sickCount` bleibt `0`); `serializeDayPayload()` gibt zusaetzlich explizit `canViewSensitive: false`, `sickCount: 0` und `isSick: false` je Eintrag aus. Die Legende blendet `K = Krankmeldung` aus, und `annual-calendar.ts` unterdrueckt die Krankmeldungs-Sektion im Tagesdialog (`!payload.canViewSensitive`).

### RBAC-, Bereichs-Isolation (`ROLE_PLANER`) & Kiosk-Hard-Firewall

- **`AbsenceRequestsAccessPolicy::canAccessAnnualCalendar()`:** Erfordert `isWithinTenantScope()` sowie mindestens eines von `canManageRequests()`, `canActAsLeadApprover()` oder `Permission::ScheduleEdit`. Unberechtigte Rollen (z. B. `ROLE_MITARBEITER`) erhalten bei `?tab=calendar` und `/calendar/day` strikt `HTTP 403 Forbidden`.
- **Strikte Bereichs-Isolation fuer eingeschraenkte `ROLE_PLANER`:**
  - `BuildAnnualAbsenceCalendarHandler::resolveEffectiveAllowedAreaIds()` gibt fuer `UserRole::Planer` die zugewiesenen `allowedAreaIds` weiter; `resolveSelectedAreaId()` weist fremde `areaId`-Query-Parameter mit `AbsenceRequestsAccessDeniedException` (`HTTP 403`) ab.
  - In `AbsenceQuotaEvaluator::buildManagementAnnualCalendar()` prueft `$isStaffVisibleInScope()` jede Zeile gegen `$allowedAreaIds` (und blendet fremde Bereiche sowohl aus den Eintraegen als auch aus `worstAreaId` und `areaCount` aus).
  - `AbsenceRequestsAccessPolicy::canRecordDirectAbsenceForStaff()` prueft neben `canManageRequests()` zwingend `isWithinPlanerAreaScope()` sowie bei aktiver Leitungs-Freigabepflicht `LeadApprovalPolicyInterface::canActorApproveFacilityLeadRequest()` (`HTTP 403` fuer Selbst-/Kollegen-Direkteintragung).
- **CSRF & Cache-Header:** `POST /direct-record` prueft `absence_direct_record_<facilityId>`, `POST /{requestId}/confirm-response` prueft `absence_confirm_response_<requestId>`, und `GET /calendar/day` setzt `Cache-Control: no-store`. Keine der neuen Routen ist in der Kiosk-Allowlist von `KioskSessionRestrictionSubscriber` enthalten (`HTTP 403` in Kiosk-PIN-Sitzungen).

### `PersonalHomeFacilityGuard`-Paritaet fuer Vier-Augen-Bestaetigungen

- `AbsenceRequestsAccessPolicy::canRespondToAbsenceRequest()` erlaubt die Bestaetigung oder Rueckfrage ausschliesslich dann, wenn `$actor->getLinkedStaffId()` exakt `$request->getStaffId()` entspricht **und** entweder `isWithinTenantScope($actor, $facility)` oder `PersonalHomeFacilityGuard::isPersonalHomeFacility($actor, $facility->id, $facility->carrierId)` zutrifft.
- Damit koennen auch `ROLE_LEITUNG`, `ROLE_REGIONAL_LEAD` und `ROLE_CARRIER` mit persoenlicher Mitarbeiter-Verknuepfung auf einer anderen Stamm-Einrichtung desselben Traegers ihre eigenen direkt eingetragenen Abwesenheiten bestaetigen oder rueckfragen; fremde Mitarbeitende oder Leitungen erhalten strikt `HTTP 403 Forbidden`.
- `DoctrineFacilityNotificationRecipientLookup` prueft bei einrichtungsfremden verknuepften `ROLE_LEITUNG`/`ROLE_REGIONAL_LEAD`/`ROLE_CARRIER` explizit dieselbe `carrierId` ueber `FacilityDirectoryInterface::findSummaryById()` (Fail-Closed bei fehlendem Traeger oder abweichendem Mandanten).

### `#[EncryptedField]`-Verschluesselung, Schluesselrotation, EES-Audit & neutrale E-Mails

- **Verschluesselung & Key-Rotation:** `AbsenceRequestEntity::$employeeConfirmationNote` (`LONGTEXT` / `CLOB`, Migration `Version20270110100000.php`) traegt `#[EncryptedField]` und wird transparent im `v2:`-AES-256-GCM-Format gespeichert. `AbsenceRequestsFieldEncryptionRotationParticipant` registriert `'employee_confirmation_note'` unter `'absence_requests'` fuer `app:security:rotate-encryption-key` und `/admin/system`.
- **EES- & Leitungs-Freigabe-Audit:** `RecordDirectAbsenceHandler` meldet post-commit jeden beruehrten Kalendermonat an `TimesheetSignatureChangeNotifierInterface::notifyMonthDataChanged()` (`source: 'absence_requests.direct_record'`, `recorded_by_management: true`) und protokolliert Direkteintragungen fuer freigabepflichtige Leitungs-Stammdatensaetze als `'lead_approval.direct_absence_recorded'` im Sicherheits-Audit-Log.
- **Neutrale externe Benachrichtigungs-E-Mails (`NotificationEmailBridge` & `NotificationMailPolicy`):**
  - Die drei neuen Typen `NotificationType::AbsenceRecordedConfirmationRequired` (`info`), `AbsenceRecordedDisputed` (`warning`) und `AbsenceRecordedConfirmed` (`success`) routen in `NotificationMailPolicy` ueber `MailTriggerType::Notifications`.
  - `NotificationEmailBridge::resolveEmailSubject()` und `neutralHealthEmailCopy()` senden an externe Mailserver ausschliesslich neutrale Betreffs und Texte ohne Namen, Zeitraum, Abwesenheitsart oder verschluesselte Rueckfrage-Freitexte:
    - `AbsenceRecordedConfirmationRequired`: `"[Dienstplan] Neuer Eintrag zur Bestaetigung"`
    - `AbsenceRecordedDisputed`: `"[Dienstplan] Rueckfrage zu einem eingetragenen Zeitraum"`
    - `AbsenceRecordedConfirmed`: `"[Dienstplan] Eingetragene Abwesenheit bestaetigt"`

### Absicherung (Phase 30B)

- `tests/Unit/AbsenceRequests/Phase30BAnnualCalendarAndLeadAbsenceUnitTest.php`, `tests/Functional/AbsenceRequests/Phase30BLeadAbsencesAndCalendarWorkflowTest.php`, Erweiterungen in `tests/Unit/Notifications/Domain/Mail/NotificationMailPolicyTest.php`, `tests/Unit/Phase29EConcurrencyOutboxUnitTest.php`, `tests/Unit/AbsenceRequests/SickReportOverrideAndOverlapUnitTest.php` und `tests/Functional/Performance/NPlusOneQueryGuardTest.php` (`testAnnualAbsenceCalendarScalesInConstantQueries`).

---

**Zurueck:** [02 - Domain-Rechenkern & Datenmodell](02-domain-rechenkern-und-datenmodell.md) | **Weiter:** [04 - Frontend, Styling & CSP](04-frontend-styling-und-csp.md)
