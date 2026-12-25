# Phase 22: Feinschliff & Betriebserweiterungen (Pre-1.0)

## Checkliste

- [x] **22A - Support-Ticketsystem 2.0 (Herkunftsseite, Ticket-Chat/Rueckfragen, Self-Resolve & Nutzer-Filter)**

---

### 22A: Support-Ticketsystem 2.0 (Herkunftsseite, Ticket-Chat/Rueckfragen, Self-Resolve & Nutzer-Filter)

- **Automatische Herkunftsseite (`context_route`):**
  - Links auf `/support` in Sidebar und Topbar uebergeben die aktuelle Herkunftsseite (`?from=...`, ausser auf `/support*`, `/admin/support*` und `/login`; Kiosk bleibt strikt ausgeschlossen), ergaenzt um einen sicheren Same-Origin-`Referer`-Fallback.
  - `SupportContextRouteSanitizer` streift Query-Parameter/Tokens ab und verhindert, dass `/support` selbst als betroffene Seite eingetragen wird; beim Filterwechsel auf `/support` bleibt die Herkunftsseite erhalten.
- **Zwei-Wege-Chatverlauf & Admin-Rueckfragen (`support_ticket_messages`):**
  - Chronologischer Nachrichtenverlauf pro Ticket zwischen Melder und Admins/SuperAdmins (streng getrennt von der rein Admin-internen `internal_note`!).
  - **Admin -> Melder (Rueckfrage/Antwort):** Loest eine In-App-Benachrichtigung (plus optionale E-Mail via `mail_outbox`, unter Beachtung von `is_fictional_email` und den Kontoeinstellungen) mit Direktlink zum Ticket aus.
  - **Melder -> Admin (Nachtrag/Antwort auf Rueckfrage):** Loest eine In-App-Benachrichtigung (plus opt-in System-Mail) gezielt an den zugewiesenen Admin (oder alle aktiven Admins, falls unzugewiesen) aus.
  - Nach `Erledigt` bleibt der Chatverlauf schreibgeschuetzt lesbar. Bei DSGVO-Anonymisierung/Loeschung eines Kontos bleibt der Verlauf fuer die Fehlerhistorie erhalten, Personenbezug wird auf `null` ("Geloeschtes Konto") anonymisiert.
- **Self-Resolve durch den Melder:**
  - Bei eigenen offenen / in Arbeit befindlichen Tickets kann der Melder das Ticket selbst auf `Erledigt` setzen ("Als erledigt markieren - hat sich erledigt", optional mit kurzer Abschlussnachricht).
  - Global fuer alle Admins sofort erledigt (deutlich markiert als "Vom Melder erledigt"), bereinigt sofort alle ungelesenen Admin-Benachrichtigungen zum Ticket und schreibt ein Audit-Event (`support.ticket_self_resolved`).
- **Nutzer-Filter unter `/support`:**
  - Serverseitige Filter-Tabs mit Zaehler-Badges ueber "Meine gemeldeten Anliegen": **`Offen & In Arbeit`** (Standard), **`Erledigt`** und **`Alle`** (inkl. Erhalt von `?from=...`).

---

## Umsetzungsprotokoll (append-only)

### Phase 22-1 (22A) - Support-Ticketsystem 2.0 (Herkunftsseite, Ticket-Chat/Rueckfragen, Self-Resolve & Nutzer-Filter)

- **Multi-Plattform-Migration (`migrations/Version20270101100000.php`):** Ergaenzt `support_tickets.resolved_by_reporter` (Default `0`/`false`) und legt die Tabelle `support_ticket_messages` inkl. Indizes (`idx_support_ticket_messages_ticket_created`, `idx_support_ticket_messages_author`) idempotent fuer MariaDB/MySQL und SQLite an.
- **Automatische Herkunftsseite (`SupportContextRouteSanitizer`, `SupportController`, `_app_sidebar.html.twig`, `_app_topbar.html.twig`):** Uebernimmt `?from=...` (mit striktem Same-Origin-`Referer`-Fallback auf Scheme/Host/Port ohne `user`/`pass`), streift Query/Fragment ab, schliesst `/support*`, `/admin/support*`, `/login*` und `/kiosk*` strikt aus und erhaelt `from` bei Tab-Wechsel sowie `422`-Validierungsfehlern.
- **Zwei-Wege-Ticket-Chat, Admin-Rueckfragen & Benachrichtigungen (`SupportTicketService`, `SupportController`, `AdminSupportController`, `NotificationType`, `NotificationMailPolicy`):** Neue Endpunkte `POST /support/{id}/messages` (`app_support_message_create`) und `POST /admin/support/{id}/messages` (`app_admin_support_message_create`, max. `4.000` Zeichen, strikt getrennt von `internal_note`). Neue Typen `support_ticket_admin_replied` (`RequestDecisions`) und `support_ticket_reporter_replied` (`Notifications` via `receiveSupportTicketEmails`, gezielt an zugewiesenen aktiven Admin oder alle aktiven Admins). Nach `Erledigt` schreibgeschuetzt (Fehler-Flash + `302`-Redirect). Ownership-Verstoss auf Reporter-Routen liefert `HTTP 403 Forbidden`; Kiosk-PIN-Modus bleibt strikt `403`.
- **Self-Resolve & Nutzer-Filter (`POST /support/{id}/resolve`, `app_support_resolve`, `templates/support/index.html.twig`):** Bestaetigungsdialog (`<dialog class="app-dialog">`) mit optionaler `closing_note`, setzt `resolved_by_reporter = true` (`"Vom Melder erledigt"`), bereinigt sofort alle ungelesenen Admin-Benachrichtigungen zum Ticket und ist idempotent. Serverseitige Filter-Tabs mit Zaehler-Badges: `Offen & In Arbeit` (Standard, `?filter=active`), `Erledigt` (`?filter=resolved`) und `Alle` (`?filter=all`).
- **DSGVO-Anonymisierung & Audit-Events (`DoctrineSupportTicketRepository::anonymizeReporter()`, `SecurityAuditAction`):** Setzt bei Kontoloeschung/Retention-Anonymisierung auch `support_ticket_messages.author_user_id` und `author_name_snapshot` auf `NULL` (`"Geloeschtes Konto"`) unter Erhalt der Historie. Neue Audit-Aktionen: `support.ticket_message_posted` und `support.ticket_self_resolved`.
- **Styling (`assets/styles/support.css`):** Filter-Tabs und Chat-Verlauf mit reinen Variante-A-Tokens (0 Hex-Farben, 0 `!important`, Light/Dark WCAG 2.1 AA, 0 Biome-Warnungen, null zusaetzliches JS).
- **Tests:** Abgedeckt durch `tests/Unit/Support/SupportDomainTest.php`, `tests/Unit/Notifications/Domain/Mail/NotificationMailPolicyTest.php` und `tests/Functional/Support/SupportTicketsAndAdminSilenceWorkflowTest.php`.
- **Dokumentation:** Synchronisiert in `docs/benutzerhandbuch/01-erste-schritte-und-login.md`, `02-admin-traeger-und-einrichtungen.md`, `07-rollen-dienstplaner-und-kontenlebenszyklus.md`, `docs/entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md`, `04-frontend-styling-und-csp.md` und `docs/url-uebersicht.md`.
