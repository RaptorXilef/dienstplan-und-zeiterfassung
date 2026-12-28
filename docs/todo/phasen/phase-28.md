# Phase 28: Finales Pre-1.0-Hardening (Audit-Bugs, Kiosk/RBAC & Dienstplan-Kontrast)

**Status:** `[ ]` Offen (letzte gezielte Haertung vor `composer check-release` & Tag `v1.0.0`)
**Fokus:** Behebung aller verifizierten Sicherheits-, Logik- und N+1-Funde aus `.cache/antigravity/28-audit-security-bugs.md` (`28A`) sowie Behebung des Wochenplan-Kontrastproblems (Hell & Dunkel) und der globalen WCAG-1.4.11/1.4.3-Kontrastbefunde aus `.cache/antigravity/28-audit-contrast-ux.md` (`28B`).

---

## Checkliste

- [x] **28A - Pre-1.0 Sicherheits-, Logik- & N+1-Hardening (`C1`, `M1`-`M5`, `L1`-`L4`)**
- [ ] **28B - Dienstplan-Kontrast (Tagesspalten, Mitarbeiterzeilen, Zeit vs. Notiz/Code in Hell & Dunkel) & Globale WCAG-1.4.11/1.4.3-Haertung**

---

## Umsetzungsprotokoll (append-only)

### Phase 28A - Pre-1.0 Sicherheits-, Logik- & N+1-Hardening (`2026-12-28`)

- **Kiosk Hard-Firewall & PDF-RBAC (`C1`, `M1`):** `KioskController::pinSetup()` setzt nach PIN-Aktivierung unmittelbar `PUNCH_ONLY_FACILITY_ID`, `ORIGIN_KIOSK_FACILITY_ID`, `LAST_ACTIVITY_AT` und `KIOSK_EXPIRES_AT` (entfernt `NORMAL_EXPIRES_AT`). `ReportingAccessPolicy::canViewDraftWeeklySchedulePdf()`, `ReportingController::weeklySchedulePdf()` und `BuildWeeklySchedulePdfHandler` erzwingen `source=published` fuer `ROLE_MITARBEITER` und Personal-Home-Only-Akteure ohne `schedule.edit`/`schedule.view_sensitive` (`ScheduleController` & `_schedule_personal_view.html.twig` synchronisiert).
- **Dashboard-CTAs, Planungslogik & Frontend (`M2`, `M4`, `L1`-`L3`):** `BuildFacilityDashboardHandler::buildQuickStart()` blendet CTAs ohne passende Zielberechtigung aus (`DashboardQuickStartStepView` nullable + Twig-Guard); `FillRemainingWeekScheduleHandler` verhindert unbeabsichtigtes Herabstufen manuell veraenderter Zellen auf `auto`; `WeekScheduleCalculatorService` deaktiviert Bearbeitungs-Flags im `personalHomeOnly`-Modus; `EmployeeDayEventsController` / `my_events.html.twig` erhalten `?weekend=1`; `assets/ui/unsaved-changes.ts` nutzt gescoptes `evaluateSubmitBypass()` inkl. `pageshow`-Reset und `setTimeout(..., 0)`; `assets/schedule/live-auto-mode.ts` erweitert die Zellsignatur um `block2`, `additionalBlocks` und `isFlextimeDay`.
- **N+1-Optimierung & Doku-Sync (`M3`, `M5`, `L4`):** `DoctrineUserPasskeyRepository::countGroupedByUserId()` beseitigt die N+1-Abfrage in `SystemMaintenanceController::index()`; `DoctrineLeadApprovalPolicy` cacht Einrichtungs-/Leitungs-/Approver-Lookups pro Request mit `ResetInterface`/`onClear`/`postFlush`, und `ShiftChangeProposalService` reicht `$requiresLead` durch; fehlende GET-Routen `identity_security_totp_qr` und `app_carrier_schedule_codes_styles` in `docs/url-uebersicht.md` nachgetragen sowie `app_reporting_weekly_schedule_pdf`, `03-sicherheit-...` und `04-frontend-...` (inkl. Vite-Einstieg `assets/styles/print-landscape.css`) synchronisiert.
