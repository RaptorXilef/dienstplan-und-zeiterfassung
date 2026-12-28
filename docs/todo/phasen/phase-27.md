# Phase 27: Finaler Pre-1.0-Feinschliff (P3-Audit-Abschluss)

**Status:** `[ ]` Offen (letzter Feinschliff vor `composer check-release` & Tag `v1.0.0`)
**Fokus:** Abarbeitung aller 16 `[P3]`-Befunde aus dem vollstaendigen 98-Routen-UX-Audit (`.cache/antigravity/26-audit-cluster-{a,b,c}.md`): saubere `<dialog>`-Struktur ausserhalb von Tabellen, Passwort-Anzeigen auf Auth-Seiten, mobile Tabellen-Ergaenzungen, ruhige Alltagsformulierungen und konsistente Navigation beim Einrichtungs-/Jahreswechsel.

---

## Checkliste

- [x] **27A - Navigation, Terminologie, Auth/Support-Alltagsfeinschliff & Kiosk-/Kalender-Details**
- [ ] **27B - `<dialog>`-Bereinigung ausserhalb von Tabellen-Zellen (`<td>`) & mobile/formale Abschluss-Haertung**

---

## Detailanforderungen

### 27A: Navigation, Terminologie, Auth/Support & Kiosk-/Kalender-Feinschliff

- **Einrichtungs-Wechsler & Traeger-Konsistenz (Cluster A P3-1, P3-2, P3-4):**
  - `AppShellNavigationBuilder::resolveFacilitySwitcherHref()` haelt Unterseiten beim Einrichtungswechsel direkt bei (`app_facility_schedule_codes_index`, `app_facility_mail_settings_index`, `app_facility_lead_approval_settings`, `app_reporting_annual_default`).
  - Zurueck-Links und `org_terms()`/`org_terms_for_carrier()` auf allen Traeger-Seiten und `settings.html.twig` vereinheitlichen.
  - Ungenutzte Template-Flags in `DashboardController::show()` bereinigen.
- **Freigaben, Kiosk, Kalender & Mehrzeit-Gutschriften (Cluster B P3-20 bis P3-24, P3-26):**
  - `releases.html.twig` / `release-calendar.ts`: Warnung beim Jahreswechsel mit angehakten Wochen, redundanten `Jahr laden`-Button bei aktivem JS ausblenden, Fachbegriffe (`ISO-8601`, `Anti-Spam-Buendelung`, `1-zu-1-Einzel-E-Mail`) durch ruhiges Alltagsdeutsch ersetzen.
  - Kiosk: Inline-Hinweis auf `/kiosk` zur Herkunft des Einrichtungs-Codes; PWA-Installationshilfe fuer Safari/Firefox direkt im Kiosk-Header verlinken; kompakter Kiosk-PIN-Hinweis auf der persoenlichen Browser-Stempeluhr (`time_tracking/dashboard.html.twig`).
  - Leitungs-Krankmeldungsformular (`tab=sick_leave`): Live-Arbeitstage-Zaehler anzeigen und mehrtaegige bzw. rueckwirkende Eintraege kurz per `<dialog class="app-dialog">` bestaetigen lassen.
  - Jahreskalender (`calendar_year.html.twig`): zuletzt betrachteten Monat beim Wechsel `Jahr <-> Monat` sauber mitfuehren.
  - `overtime_credits.html.twig`: `MPA` ausschreiben bzw. `(i)`-Tooltip ergaenzen und `unsaved-changes.ts` am Vergabeformular aktivieren.
- **Auth, Support, MFA & Deploy (Cluster C P3-2 bis P3-5):**
  - `data-password-toggle` ("Anzeigen") auf `login.html.twig`, `reset_password.html.twig` und `setup.html.twig` ergaenzen.
  - Technisches Pfad-Feld in `templates/support/index.html.twig` in zugeklapptes `<details>` (`Technische Details (optional, bereits vorausgefuellt)`) verschieben.
  - `mfa_verify.html.twig`: technische RFC-6238-Zeile hinter `(i)`-Hinweis verschieben; `deploy.html.twig`: Vorschau-Schritt visuell hervorheben und Migrations-Ausfuehrung per `<dialog class="app-dialog">` bestaetigen lassen.
  - `security.html.twig`: `"1-zu-1-E-Mail"` durch `"eigene persoenliche E-Mail"` ersetzen; `support/admin_index.html.twig`: sichtbare Trefferanzahl & Sortierhinweis im Kopf anzeigen.

### 27B: Tabellen-`<dialog>`-Bereinigung & Responsive-Abschluss

- **Mobile Team-Zeiterfassung (Cluster B P3-25):**
  - `templates/time_tracking/overview.html.twig` auf `responsive-table` + `data-label` analog zu `dashboard.html.twig` und `overtime_credits.html.twig` umstellen (0 horizontaler Overflow auf schmalen Tablets/Phones).
- **Zentrale `<dialog class="app-dialog">` ausserhalb von `<td>` (Cluster A P3-3 & Cluster C P3-1):**
  - Wiederkehrende zeilenweise `<dialog>`-Elemente innerhalb von `<td>` in `schedule_codes_carrier.html.twig`, `schedule_codes_facility.html.twig`, `staff/index.html.twig`, `users.html.twig`, `types.html.twig`, `terminology_admin.html.twig`, `security.html.twig` und `support/admin_index.html.twig` nach dem Vorbild von `overtime_credits.html.twig` sauber ausserhalb der Tabellen konsolidieren (schlankeres DOM, saubere A11y).

---

## Umsetzungsprotokoll (append-only)

### Phase 27A (Navigation, Terminologie, Freigaben, Kiosk, Kalender, Auth/Support/Deploy Feinschliff) - abgeschlossen

- **Einrichtungs-Wechsler & Traeger-Konsistenz:** `AppShellNavigationBuilder::resolveFacilitySwitcherHref()` haelt Unterseiten (`Code-Vorlagen`, `E-Mail-Ausgang`, `Freigabekette`, `Jahresuebersicht`) rechtegeprueft beim Einrichtungswechsel bei; Zurueck-Links und `org_terms()` / `org_terms_for_carrier()` wurden ueber `_carrier_subnav.html.twig`, alle Traeger-Unterseiten und `settings.html.twig` vereinheitlicht; ungenutzte Template-Flags in `DashboardController::show()` wurden entfernt.
- **Freigaben, Kiosk, Kalender & Mehrzeit-Gutschriften:** `releases.html.twig` / `release-calendar.ts` schuetzen den Jahreswechsel bei angehakten Wochen per `#release-year-leave-dialog`, blenden den redundanten `Jahr laden`-Button bei aktivem JS aus und nutzen ruhiges Alltagsdeutsch (`gemeinsame Benachrichtigung`, `eigene persoenliche E-Mail`, `deutscher Kalenderstandard`). Kiosk erhielt den Herkunftshinweis auf `/kiosk`, den Header-Hilfe-Button `Als App einrichten (Hilfe)` (`data-kiosk-pwa-help-trigger`) fuer Safari/Firefox sowie den Kiosk-PIN-Hinweis auf `time_tracking/dashboard.html.twig`. Der Leitungs-Krankmeldungs-Assistent zeigt eine Live-Werktags-Vorschau und bestaetigt mehrtaegige/rueckwirkende Eintraege per `#sick-leave-confirm-dialog`; `calendar_year.html.twig` / `calendar_month.html.twig` / `ReportingController` erhalten den Monat beim Wechsel `Jahr <-> Monat`; `overtime_credits.html.twig` schreibt `MPA (mittelbare paedagogische Arbeit)` aus und bindet `data-track-unsaved` inkl. `_unsaved_changes_dialog.html.twig` ein (`shouldBypassBeforeUnloadForSubmit()` in `unsaved-changes.ts`).
- **Auth, Support, MFA & Deploy:** `wirePasswordFieldHelpers(document)` aktiviert `data-password-toggle` ("Anzeigen") auf `login.html.twig`, `reset_password.html.twig` und `setup.html.twig` (idempotente Bindings). `support/index.html.twig` klappt den vorausgefuellten Pfad in `<details>` (`Technische Details (optional, bereits vorausgefuellt)`) ein; `support/admin_index.html.twig` zeigt Trefferanzahl und Sortierhinweis im Kopf; `mfa_verify.html.twig` haelt RFC-6238-Details ruhig im `(i)`-Tooltip (`mfa-verify-totp-tip`); `security.html.twig` nutzt `"eigene persoenliche E-Mail-Adresse"`; `deploy.html.twig` hebt `Status pruefen (Vorschau)` als ersten Schritt hervor und bestaetigt Migrationen per `#deploy-migrate-confirm-dialog`.
- **Absicherung & Doku-Sync:** Neue/erweiterte Tests (`tests/Functional/Phase27AWorkflowTest.php`, `tests/Unit/SharedKernel/AppShellNavigationBuilderTest.php`, `tests/Frontend/{email-mode-helper,kiosk-login,release-calendar,requests-ui,unsaved-changes}.test.ts`) sowie Aktualisierung von `docs/benutzerhandbuch/{01,02,04,05,06}-*.md` und `docs/entwickler/04-frontend-styling-und-csp.md` (inkl. Nachtrag zum vorangegangenen Wochenplan-Commit `c9ccf272`: kompakte tagesgruppierte Live-Hinweise, Pin-Pinsel `manual/pinned -> auto`, `Alle Fixierungen loesen (N)`-Dialog und Toolbar-Button `Rest automatisch ergaenzen`).

_(Eintraege werden nach Abschluss von 27A und 27B hier angehaengt.)_
