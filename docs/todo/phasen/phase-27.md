# Phase 27: Finaler Pre-1.0-Feinschliff (P3-Audit-Abschluss)

**Status:** `[ ]` Offen (letzter Feinschliff vor `composer check-release` & Tag `v1.0.0`)
**Fokus:** Abarbeitung aller 16 `[P3]`-Befunde aus dem vollstaendigen 98-Routen-UX-Audit (`.cache/antigravity/26-audit-cluster-{a,b,c}.md`): saubere `<dialog>`-Struktur ausserhalb von Tabellen, Passwort-Anzeigen auf Auth-Seiten, mobile Tabellen-Ergaenzungen, ruhige Alltagsformulierungen und konsistente Navigation beim Einrichtungs-/Jahreswechsel.

---

## Checkliste

- [ ] **27A - Navigation, Terminologie, Auth/Support-Alltagsfeinschliff & Kiosk-/Kalender-Details**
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

_(Eintraege werden nach Abschluss von 27A und 27B hier angehaengt.)_
