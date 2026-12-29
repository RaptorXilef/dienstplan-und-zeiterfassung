# Phase 29: Paranoia-Audit Vollbehebung (alle 62 Funde aus Etappe 1-4 vor v1.0.0-rc.1)

**Status:** `[ ]` Offen (systematische Behebung aller 62 verifizierten Funde aus `.cache/antigravity/29-paranoid-etappe-{1..4}-*.md`)

## Checkliste

- [x] **29A - Etappe 1 komplett: Sicherheit, Art.-9-DSGVO, SSRF, RBAC, Re-Auth, Crypto & Rate-Limits (`S1-01`..`S1-12`)**
- [ ] **29B - Etappe 2 (Teil 1): Arbeitszeitrecht (ArbZG/JArbSchG), Rechenkern & Zahlenidentitaet (`S2-01`, `S2-03`, `S2-04`, `S2-09`..`S2-12`, `S2-16`..`S2-19`)**
- [ ] **29C - Etappe 2 (Teil 2) + 3: EES-Historie, Mobilitaet (Abordnung/Versetzung) & Jahreswechsel (`S2-02`, `S2-05`..`S2-08`, `S2-13`..`S2-15`, `S3-01`, `S3-07`, `S3-11`)**
- [ ] **29D - Etappe 3 (Teil 1): Dienstplan-Engine, Auto-Planer, Freigaben, Quoten & Tausch (`S3-04`..`S3-06`, `S3-09`, `S3-12`..`S3-15`, `S3-18`)**
- [ ] **29E - Etappe 3 (Teil 2): Transaktionen, DB-Locking, Mail-Outbox, Caches & MariaDB-Indizes (`S3-02`, `S3-03`, `S3-08`, `S3-10`, `S3-16`, `S3-17`, `S3-19`, `S3-20`)**
- [ ] **29F - Etappe 4 komplett: Frontend-State, Stille Datenverlust-Fallen, Formulare, Druck & Dompdf-PDF (`S4-01`..`S4-11`)**

## Umsetzungsprotokoll (append-only)

### Phase 29A (abgeschlossen am 2026-12-29) - `S1-01`..`S1-12`

- **Art.-9-DSGVO (`S1-01`, `S1-02`, `S1-03`):** Neutrale externe E-Mail-Betreffs und -Texte fuer `SickReportSubmitted` / `SickCertificateRequested` (`NotificationEmailBridge`), Maskierung eigener Gesundheitshinweise in Dienstplan-E-Mails (`PublishedScheduleEmailContentBuilder`), strenges Empfaenger-Scoping mit `ScheduleViewSensitive` ohne globale Opt-In-Admins (`DoctrineFacilityNotificationRecipientLookup::findSensitiveFacilityRecipientIds()`), veroeffentlichte Snapshots & entfernte Krankheits-Orakel im Shift-Change-Hub (`ShiftChangeProposalService`, `ShiftChangeProposalValidator`) sowie einheitliche `"Abwesend"`-Maskierung saemtlicher Kollegen- und Fremdbereichs-Abwesenheiten (`AbsenceCodeCatalog::isAbsenceNoteForColleagueMasking()`, `WeekScheduleCalculatorService`, `BuildAreaScheduleHandler`, `BuildWeeklySchedulePdfHandler`).
- **SSRF & Mail-Haertung (`S1-04`):** Injizierbarer DNS-/Public-IP-Guard (`HostDnsResolverInterface`, `NativeHostDnsResolver`), Blockierung privater/interner/Link-Local-/CGNAT-/IPv6-mapped IP-Ziele und DNS-Rebinding, SMTP-Port-Allowlist `[25, 465, 587, 2525]`, `'max_redirects' => 0` in allen Mail-HTTP-Clients sowie bereinigte Verbindungsfehler (Server-Log statt roher Socket-Fehler in UI).
- **RBAC, Bereichs-Isolation & Custom-`PermissionGroup` (`S1-05`, `S1-06`, `S1-08`):** `FacilityExportData` aus `DelegationCeiling::Planer` entfernt und im `FacilityAccessVoter` fuer bereichsbeschraenkte Planer gesperrt; effektive Rechtepruefung auf Traeger-Schreibrouten (`MailSettingsController`, `CarrierController`, `BrandLogoController`, `AppShellNavigationBuilder`); `canPerformOwnSelfService()` in `ScheduleController` und `ReportingAccessPolicy`; Bereichs-Isolation in `ScheduleViewPolicy::canViewPlanningMetrics()` sowie `?area=`/`?view=personal&staff=`.
- **Re-Auth, Kiosk-`no-store`, Crypto, Rate-Limits & Proxy (`S1-07`, `S1-09`..`S1-12`):** `current_password`/Step-Up-Pflicht bei nicht-initialer Passkey-Registrierung, Passkey-Loeschung und Kiosk-PIN-Ueberschreibung (`AccountSecurityController`, `security.html.twig`, `passkeys.ts`); `Cache-Control: no-store, private` + `Pragma: no-cache` auf `/kiosk*` inkl. Avatare (`SecurityHeadersSubscriber`, `KioskController`); Verschluesselung von `mail_outbox.subject` und `shift_change_proposals.*_original_summary` inkl. Rotation und Multi-Plattform-Migration `migrations/Version20270107100000.php` (`LONGTEXT`/`CLOB`); IP-Rate-Limiting (`HTTP 429`) auf `POST /kiosk` (`10 / 900 s`) und `POST /setup/*` (`5 / 900 s`); `x-forwarded-host` aus `config/packages/framework.yaml` entfernt und `TRUSTED_PROXIES`-Warnung in `.env` geschaerft.
- **Verifikation:** `composer check-all` (**19/19 OK**), `composer test-mariadb` (**3/3 OK**), `composer test-mutation` (**100 % Coverage, 86,89 % MSI / 86 % Covered MSI**), `npm run test:e2e` (**10/10 OK**), `composer test-coverage-domain` (**90,61 %**), `NPlusOneQueryGuardTest` (**11/11 OK**), `MigrationsSchemaSyncTest` (OK), `Phase29ASecurityUnitTest` (**6/6 OK**), `Phase29ASecurityWorkflowTest` (**5/5 OK**).
