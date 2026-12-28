# Phase 28: Finales Pre-1.0-Hardening (Audit-Bugs, Kiosk/RBAC & Dienstplan-Kontrast)

**Status:** `[ ]` Offen (`28A` & `28B` abgeschlossen; optionales Deep-Audit `28C` sowie `composer check-release` & Tag `v1.0.0` offen)
**Fokus:** Behebung aller verifizierten Sicherheits-, Logik- und N+1-Funde aus `.cache/antigravity/28-audit-security-bugs.md` (`28A`) sowie Behebung des Wochenplan-Kontrastproblems (Hell & Dunkel) und der globalen WCAG-1.4.11/1.4.3-Kontrastbefunde aus `.cache/antigravity/28-audit-contrast-ux.md` (`28B`).

---

## Checkliste

- [x] **28A - Pre-1.0 Sicherheits-, Logik- & N+1-Hardening (`C1`, `M1`-`M5`, `L1`-`L4`)**
- [x] **28B - Dienstplan-Kontrast (Tagesspalten, Mitarbeiterzeilen, Zeit vs. Notiz/Code in Hell & Dunkel) & Globale WCAG-1.4.11/1.4.3-Haertung**

---

## Umsetzungsprotokoll (append-only)

### Phase 28A - Pre-1.0 Sicherheits-, Logik- & N+1-Hardening (`2026-12-28`)

- **Kiosk Hard-Firewall & PDF-RBAC (`C1`, `M1`):** `KioskController::pinSetup()` setzt nach PIN-Aktivierung unmittelbar `PUNCH_ONLY_FACILITY_ID`, `ORIGIN_KIOSK_FACILITY_ID`, `LAST_ACTIVITY_AT` und `KIOSK_EXPIRES_AT` (entfernt `NORMAL_EXPIRES_AT`). `ReportingAccessPolicy::canViewDraftWeeklySchedulePdf()`, `ReportingController::weeklySchedulePdf()` und `BuildWeeklySchedulePdfHandler` erzwingen `source=published` fuer `ROLE_MITARBEITER` und Personal-Home-Only-Akteure ohne `schedule.edit`/`schedule.view_sensitive` (`ScheduleController` & `_schedule_personal_view.html.twig` synchronisiert).
- **Dashboard-CTAs, Planungslogik & Frontend (`M2`, `M4`, `L1`-`L3`):** `BuildFacilityDashboardHandler::buildQuickStart()` blendet CTAs ohne passende Zielberechtigung aus (`DashboardQuickStartStepView` nullable + Twig-Guard); `FillRemainingWeekScheduleHandler` verhindert unbeabsichtigtes Herabstufen manuell veraenderter Zellen auf `auto`; `WeekScheduleCalculatorService` deaktiviert Bearbeitungs-Flags im `personalHomeOnly`-Modus; `EmployeeDayEventsController` / `my_events.html.twig` erhalten `?weekend=1`; `assets/ui/unsaved-changes.ts` nutzt gescoptes `evaluateSubmitBypass()` inkl. `pageshow`-Reset und `setTimeout(..., 0)`; `assets/schedule/live-auto-mode.ts` erweitert die Zellsignatur um `block2`, `additionalBlocks` und `isFlextimeDay`.
- **N+1-Optimierung & Doku-Sync (`M3`, `M5`, `L4`):** `DoctrineUserPasskeyRepository::countGroupedByUserId()` beseitigt die N+1-Abfrage in `SystemMaintenanceController::index()`; `DoctrineLeadApprovalPolicy` cacht Einrichtungs-/Leitungs-/Approver-Lookups pro Request mit `ResetInterface`/`onClear`/`postFlush`, und `ShiftChangeProposalService` reicht `$requiresLead` durch; fehlende GET-Routen `identity_security_totp_qr` und `app_carrier_schedule_codes_styles` in `docs/url-uebersicht.md` nachgetragen sowie `app_reporting_weekly_schedule_pdf`, `03-sicherheit-...` und `04-frontend-...` (inkl. Vite-Einstieg `assets/styles/print-landscape.css`) synchronisiert.

### Phase 28B - Dienstplan-Kontrast & Globale WCAG-1.4.11/1.4.3-Haertung (`2026-12-28`)

- **Variante-A-Kontrast-Tokens (`assets/styles/tokens.css`):** `--border-subtle` und `--border-strong` in Light Mode (`#cbd5e1` / `#74859b`) sowie Dark Mode (`:root[data-theme="dark"]` und `system` unter `prefers-color-scheme: dark`: `#334357` / `#6e87a4`) auf WCAG 2.1 SC 1.4.11 (`>= 3:1`) angehoben; 5 neue Matrix-/Eingabe-Tokens (`--matrix-border-day`, `--matrix-border-row`, `--matrix-row-alt`, `--surface-input-time`, `--surface-input-note`) fuer beide Modi ergaenzt.
- **Wochenplan-Matrix & Druck-Hygiene (`assets/styles/schedule.css`, `templates/schedule/week.html.twig`, `assets/styles/print.css`):** Vertikale Tagesspalten-Trennlinien (`1px solid var(--matrix-border-day)`, auch in `.schedule-simple-table`), `2px`-Abgrenzungen fuer sticky Mitarbeiterspalte, Kopfzeile, Einrichtungs-Hinweis, Mitarbeiterzeilen und Summenspalten; Zebra-Bandierung (`--matrix-row-alt`), verstaerkter Hover (`7%`/`8%`) sowie klarere `Heute`- und Wochenend-Spalten; Zeit- vs. Notiz-/Code-Felder optisch getrennt (`solid` + fett auf `--surface-input-time` vs. `dashed` + `--surface-input-note` inkl. einheitlichem `2px`-Fokus-Ring und Dark-Mode-Note-Tint `24%`) samt `aria-hidden="true"` Mikro-Labels (`Zeit (von - bis)`, `Notiz / Code`), die in `@media print` ueber `.schedule-day-editor` ausgeblendet bleiben; `.schedule-col-today` (`box-shadow: none`) und `.schedule-table tbody tr > th/td` (`background-color: #ffffff`) fuer weissen Ausdruck.
- **Globale Badges & E2E-Guard (`assets/styles/absence-requests.css`, `assets/styles/app.css`, `tests/E2E/schedule.spec.ts`):** `.cap-day-own-badge` bei `.cap-day-own-pending`/`.cap-day-own-cancel-req` auf `--status-warning-bg`/`--status-warning-text` + `1px solid var(--status-warning)` (WCAG 1.4.3 `>= 4.5:1`) und `.cap-day-selected` mit `border-color: transparent` korrigiert; `.badge-primary` in `app.css` ergaenzt; E2E-Pruefung in `tests/E2E/schedule.spec.ts` sichert sichtbare Mikro-Labels, `solid`/`dashed`-Rahmen und Spaltentrennlinien ab.
