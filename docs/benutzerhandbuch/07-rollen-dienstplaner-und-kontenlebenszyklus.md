# 07 - Rollen, 3-Wege-Dienstplaner-Modell & Kontenlebenszyklus

Dieses Kapitel erklaert drei zentrale Praxis-Themen fuer den laufenden Betrieb in Kita, Hort, Schule und beim Traeger:

1. Die klare Trennung zwischen **Systemrolle** (`Rolle`) und optionaler **Mitarbeiter-Verknuepfung** (`linkedStaffId`),
2. Das **3-Wege-Modell fuer Dienstplaner** (externer Planer, mitarbeitender Planer, Einrichtungsleitung) inkl. Entscheidungstabelle und Menue-Sichtbarkeitsmatrix,
3. **E-Mail-Adressaenderungen durch Admin/Superadmin** sowie den vollstaendigen **Konten-Offboarding- und Aufbewahrungs-Lebenszyklus** (Austrittsdatum, sofortige Zugangssperre, Reaktivierung und DSGVO-konforme Anonymisierung nach 8-10 Jahren per Cron-Job).

---

## 1. Trennung von Rolle und Mitarbeiter-Verknuepfung (`linkedStaffId`)

In der Benutzerverwaltung (`/accounts` und `/accounts/{id}/edit`) trennt das System sauber zwischen zwei unterschiedlichen Fragen:

- **Welche Verwaltungs- oder Planungsrechte hat die Person?** -> gesteuert ueber die **Rolle** (`ROLE_LEITUNG`, `ROLE_PLANER`, `ROLE_MITARBEITER`, optional verfeinert durch Berechtigungsgruppe und Delegationen).
- **Arbeitet die Person selbst operativ im Dienstplan mit (eigene Schichten, eigene Stempeluhr, eigene Urlaubsantraege)?** -> gesteuert ueber das optionale Feld **Verknuepfter Mitarbeiter (optional)** (`linked_staff_id`).

Das Feld `Verknuepfter Mitarbeiter (optional)` steht fuer alle drei einrichtungsbezogenen Rollen (`Einrichtungsleitung`, `Dienstplaner`, `Mitarbeiter`) zur Verfuegung und ist bewusst optional:

> _"Leer lassen fuer externe Planer oder reine Verwaltungs-Leitung ohne eigene Schichten/Stempeluhr."_

**Wichtige Folge fuer den Datenschutz und die Benutzerfuehrung:**

- Nur Konten **mit** hinterlegter `linkedStaffId` erhalten persoenliche Self-Service-Funktionen (eigenes Stempeln, Kiosk-PIN-Karte, eigene Abwesenheits- und Zeitkorrekturantraege, eigene Tagesereignisse, eigene Monats-Zeiterfassung).
- Konten **ohne** `linkedStaffId` erscheinen niemals im Kiosk-Kartenraster und sehen in der Einrichtungs-Navigation keine leeren oder kaputten Mitarbeiter-Links ("Kein Mitarbeiterdatensatz verknuepft").

---

## 2. Das 3-Wege-Modell fuer "Dienstplaner" in der Praxis

In Kitas, Horten und Schulen gibt es drei typische Konstellationen fuer Personen, die Dienstplaene erstellen. Alle drei werden ohne Workarounds und ohne doppelte Konten unterstuetzt:

### Entscheidungstabelle

| Konstellation                                                 | Rolle                                  | `linkedStaffId`                                                                                             | Typischer Einsatzfall                                                                                                                                                      |
| :------------------------------------------------------------ | :------------------------------------- | :---------------------------------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **A. Externer Planer**                                        | `Dienstplaner` (`ROLE_PLANER`)         | **leer (`null`)**                                                                                           | Traeger- oder Verwaltungs-Mitarbeitende, die Plaene fuer eine Einrichtung (oder bestimmte Bereiche) schreiben, selbst aber nicht im Gruppendienst stehen                   |
| **B. Mitarbeitende mit Planungsrolle**                        | `Dienstplaner` (`ROLE_PLANER`)         | **gesetzt (`<staffId>`)**                                                                                   | Gruppenleitung oder Fachkraft, die sowohl fuer ihre Gruppe/Einrichtung plant als auch selbst stempelt, Urlaub beantragt und die eigene Monats-Zeiterfassung prueft         |
| **C. Einrichtungsleitung (Verwaltung oder im Gruppendienst)** | `Einrichtungsleitung` (`ROLE_LEITUNG`) | **optional** (leer = reine Verwaltungs-Leitung; gesetzt = Leitung mit eigener Stempeluhr/eigenen Schichten) | Vollstaendige Einrichtungs- und Personalverwaltung inkl. aller Planungsrechte; persoenliche Stempeluhr & Kiosk-Karte genau dann aktiv, wenn `linkedStaffId` verknuepft ist |

### Menue- und Zugriffsmatrix (Rollengetrennte Seitennavigation & Kiosk)

Die linke Seitennavigation gliedert die Anwendung serverseitig in bis zu **7 strikt rollengetrennte Arbeitsbereiche** (**`Systemkonfiguration`** nur fuer `Superadmin`, **`Globale Verwaltung`** fuer `Admin`/`Superadmin`, **`Traeger-Verwaltung`** fuer `Traeger`, **`Einrichtung & Personal`**, **`Dienstplanung`**, **`Mein Bereich`** fuer persoenlichen Self-Service sowie die vollstaendig isolierte **Kiosk-Touch-Shell**). Nach der **Null-Sichtbarkeits-Regel** werden fehlende Rechte, nicht erteilte Delegationen und leere Gruppen gar nicht erst gerendert:

- Fuer **`ROLE_MITARBEITER`** ist **`Mein Bereich`** der einzige fachliche Arbeitsbereich in der Seitennavigation.
- Fuer **nicht verknuepfte** `Planer` und `Leitung` (`linkedStaffId === null`) wird die Gruppe **`Mein Bereich`** vollstaendig ausgelassen (0 HTML-Eintraege).
- Fuer **verknuepfte** `Planer` und `Leitung` (`linkedStaffId !== null`) erscheint **`Mein Bereich`** sauber abgegrenzt als eigene einklappbare Gruppe ohne doppelte URLs.

| Funktion / Menuepunkt                                  | A. Externer `Planer` (`linkedStaffId = null`)                                        | B. Verknuepfter `Planer` (`linkedStaffId` gesetzt)                                                      | C1. `Leitung` ohne `linkedStaffId`                                               | C2. `Leitung` mit `linkedStaffId`                                                             |
| :----------------------------------------------------- | :----------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------ | :------------------------------------------------------------------------------- | :-------------------------------------------------------------------------------------------- |
| **Cockpit & Wochen-Planungsmatrix (`/schedule`)**      | Ja (`Einrichtung & Personal` / `Dienstplanung`)                                      | Ja (`Einrichtung & Personal` / `Dienstplanung`)                                                         | Ja (volle Einrichtung)                                                           | Ja (volle Einrichtung)                                                                        |
| **Freigabe-Uebersicht & Tausch (`/schedule/*`)**       | Ja (Freigaben im Bereich)                                                            | Ja (eigene + Bereichs-Freigaben)                                                                        | Ja (volle Einrichtung)                                                           | Ja (volle Einrichtung)                                                                        |
| **Gruppe `Mein Bereich` in der Seitennavigation**      | **Vollstaendig ausgeblendet (0 HTML)**                                               | **Sichtbar** (eigener Kalender, Stempeluhr, Antraege, Ereignisse, PDF)                                  | **Vollstaendig ausgeblendet (0 HTML)**                                           | **Sichtbar** (eigener Kalender, Stempeluhr, Antraege, Ereignisse, PDF)                        |
| **Mein Kalender & Mitarbeiter-Kalender (`/calendar`)** | **Mitarbeiter-Kalender** im Bereich ueber `Team-Berichte` (`403` ausserhalb Bereich) | **Eigener Kalender** (`Mein Kalender` in `Mein Bereich`) + Bereichs-Mitarbeitende ueber `Team-Berichte` | **Alle** Mitarbeitenden ueber `Berichte & Jahresabschluss` (kein `Mein Bereich`) | **Alle** Mitarbeitenden ueber `Berichte & Jahresabschluss` + `Mein Kalender` (`Mein Bereich`) |
| **Meine Tagesereignisse (`/schedule/my-events`)**      | **Ausgeblendet**                                                                     | **Ja** (in `Mein Bereich`)                                                                              | **Ausgeblendet**                                                                 | **Ja** (in `Mein Bereich`)                                                                    |
| **Stempeluhr in der Seitennavigation**                 | **Ausgeblendet** (sofern keine delegierte Zeitkorrektur)                             | **Ja** -> `Meine Stempeluhr` (plus `Team-Stempeluhr` bei Delegation)                                    | **Ja** -> `Team-Stempeluhr` (`/time-tracking/overview`, kein `Mein Bereich`)     | **Ja** -> `Team-Stempeluhr` (`Einrichtung & Personal`) + `Meine Stempeluhr` (`Mein Bereich`)  |
| **Kiosk-PIN & Kiosk-Stempeluhr**                       | **Nein** (keine Kiosk-Karte)                                                         | **Ja** (eigene Kiosk-Karte + PIN)                                                                       | **Nein** (keine Kiosk-Karte)                                                     | **Ja** (eigene Kiosk-Karte + PIN)                                                             |
| **Antraege (`/requests`)**                             | **Ausgeblendet**                                                                     | **Ja** -> `Meine Antraege` (in `Mein Bereich`)                                                          | **Ja** -> `Antraege & Kontingente` (Genehmigung, Kontingente, Krankmeldungen)    | **Ja** -> `Antraege & Kontingente` + `Meine Antraege` (`Mein Bereich`)                        |
| **Monats-Zeiterfassung (`/reports/timesheet`)**        | **Gesperrt (`403`)**                                                                 | **Nur eigene** Monats-Zeiterfassung (`Mein Bereich`; fremde `403`)                                      | **Alle** Mitarbeitenden der Einrichtung (`Berichte & Jahresabschluss`)           | **Alle** Mitarbeitenden (`Berichte & Jahresabschluss`) + eigener Direktlink                   |
| **Mitarbeitende & Automatisierung**                    | Ja (Planungsdaten; optional delegierbar: Anlegen/Bearbeiten)                         | Ja (Planungsdaten; optional delegierbar: Anlegen/Bearbeiten)                                            | Ja (Vollzugriff inkl. Loeschen & sensibler HR-Daten)                             | Ja (Vollzugriff inkl. Loeschen & sensibler HR-Daten)                                          |
| **Einrichtungs-Konten, Datenexport & Einstellungen**   | Nein (ausser gezielte Delegation)                                                    | Nein (ausser gezielte Delegation)                                                                       | Konten & Einstellungen: Ja; `Datenexport`: nur bei expliziter Traeger-Delegation | Konten & Einstellungen: Ja; `Datenexport`: nur bei expliziter Traeger-Delegation              |

### Standard-Startseiten nach dem Login (`/`) & persoenliche Ueberschreibung

Jede der 6 Rollen startet nach dem Login (sofern kein persoenlicher Override unter `/account/security` hinterlegt wurde) direkt in ihrem wichtigsten Arbeitsbereich:

| Rolle                                                                 | Standard-Startseite (`Rollen-Standard`)                                                                                                 | Automatischer Fail-Closed-Fallback                                                                       |
| :-------------------------------------------------------------------- | :-------------------------------------------------------------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------- |
| **Superadmin** (`ROLE_SUPER_ADMIN`) & **System-Admin** (`ROLE_ADMIN`) | Traeger-Verwaltung (`/carriers`)                                                                                                        | Einrichtungsuebersicht (`/facilities`), falls `carrier.manage` fehlt                                     |
| **Traeger** (`ROLE_CARRIER`)                                          | Einrichtungen (`/facilities`)                                                                                                           | -                                                                                                        |
| **Einrichtungsleitung** (`ROLE_LEITUNG`)                              | Einrichtungs-Dashboard (`/facilities/{id}/dashboard`)                                                                                   | `/facilities`, falls keine Einrichtung zugeordnet ist                                                    |
| **Dienstplaner** (`ROLE_PLANER`)                                      | Freigabe-Uebersicht (`/facilities/{id}/schedule/releases`)                                                                              | `/facilities/{id}/dashboard`, falls `schedule.edit` fehlt                                                |
| **Mitarbeiter** (`ROLE_MITARBEITER`)                                  | Persoenliche Stempeluhr (`/facilities/{id}/time-tracking`), wenn Stempeluhr aktiv + `linkedStaffId` gesetzt + `time_tracking.clock_own` | `/facilities/{id}/dashboard` (**"Mein Tag"**), sobald Stempeluhr deaktiviert oder Konto unverknuepft ist |

Unter `/account/security` (`Profil & Kiosk-PIN -> Startseite nach dem Login`) kann jedes Konto optional eine eigene Startseite aus seinen aktuell erlaubten Zielen waehlen (fuer verknuepfte Konten inkl. `Mein Kalender (Jahr / Monat)` -> `/facilities/{id}/calendar`). Bei jedem Login prueft `PostLoginStartPageResolver` live alle Berechtigungen und Einrichtungsfunktionen und faellt bei fehlender Berechtigung lautlos auf den Rollen-Standard zurueck (Zero-403-Garantie).

---

## 3. E-Mail-Adresse eines Kontos aendern (Admin & Superadmin)

Aendert sich der Nachname einer Mitarbeiterin oder die dienstliche E-Mail-Adresse, koennen **System-Admins** (`ROLE_ADMIN`) und **Superadmins** (`ROLE_SUPER_ADMIN`) die Login-E-Mail-Adresse direkt unter `/accounts/{id}/edit` aktualisieren:

- **Strenge Rollenhierarchie:** Ein `System-Admin` kann die E-Mail-Adresse von Traeger-, Leitungs-, Planer- und Mitarbeiter-Konten aendern, **niemals** jedoch die eines `Superadmins` oder eines anderen `System-Admins`. `Traeger` und `Einrichtungsleitung` duerfen fremde E-Mail-Adressen nicht aendern (Fremd-POST wird mit `HTTP 403` abgelehnt).
- **Normalisierung & Eindeutigkeit:** Die neue Adresse wird automatisch bereinigt (Leerzeichen entfernt, Kleinbuchstaben), syntaktisch geprueft und gegen alle bestehenden Konten auf Eindeutigkeit validiert.
- **Kein Verlust von MFA oder Passkeys:** Die interne Konto-UUID (`app_user.id`) bleibt unveraendert. Bereits eingerichtete **Authenticator-Apps (TOTP)**, **Wiederherstellungscodes** und **WebAuthn-Passkeys** funktionieren nach dem E-Mail-Wechsel ohne Neueinrichtung nahtlos weiter.
- **Audit-Nachweis:** Jede administrative E-Mail-Aenderung wird unveraenderlich im Sicherheits-Audit-Log (`/admin/audit-log`) unter dem Ereignis `user.email_changed_by_admin` mit alter Adresse, neuer Adresse, ausfuehrender Administration und Zeitstempel protokolliert.

---

## 4. Konten-Offboarding & 8-10 Jahre Aufbewahrungs-Lebenszyklus

Wenn Mitarbeitende die Einrichtung verlassen, darf das Benutzerkonto einerseits sofort keinen Zugriff mehr erhalten, andererseits muessen historische Dienstplaene, Stempelzeiten, Berichte und Sicherheits-Audit-Logs fuer gesetzliche und tarifliche Aufbewahrungsfristen (typischerweise **8 bis 10 Jahre**) konsistent lesbar bleiben.

### 4.1 Status-Uebersicht in der Benutzerverwaltung (`/accounts`)

Jedes Benutzerkonto zeigt in der Tabelle unter `/accounts` seinen aktuellen Lebenszyklus-Status als eindeutiges Badge:

| Badge                                | Bedeutung                                                                                                                                  |
| :----------------------------------- | :----------------------------------------------------------------------------------------------------------------------------------------- |
| `Aktiv`                              | Konto ist uneingeschraenkt nutzbar; kein Austrittsdatum hinterlegt.                                                                        |
| `Endet am TT.MM.JJJJ`                | Konto ist aktuell aktiv, wird aber nach Ablauf des angegebenen letzten Arbeitstages automatisch gesperrt.                                  |
| `Gesperrt (Loeschung am TT.MM.JJJJ)` | Zugang ist sofort gesperrt (manuell oder nach Austrittsdatum); automatische DSGVO-Anonymisierung ist fuer das angegebene Datum vorgemerkt. |
| `Anonymisiert`                       | Aufbewahrungsfrist ist abgelaufen und die Anonymisierung wurde abgeschlossen; das Konto ist dauerhaft unveraenderlich.                     |

### 4.2 Automatisches Austritts-/Enddatum (`access_end_date`)

Unter `/accounts/{id}/edit` kann im Abschnitt **"Offboarding, Austrittsdatum & Aufbewahrungsfrist (DSGVO)"** ein optionales **Austritts-/Enddatum** gesetzt werden:

- **Am Austrittsdatum selbst (z. B. `31.12.2026`):** Das Konto bleibt den gesamten Tag bis `23:59 Uhr` vollstaendig aktiv, damit die Mitarbeiterin an ihrem letzten Arbeitstag regulaer arbeiten und an der Stempeluhr / am Kiosk ausstempeln kann.
- **Ab dem Folgetag (`01.01.2027`, `00:00 Uhr`):** Der Zugang wird durch eine reine Lese-Pruefung (`AccountLifecyclePolicy`) **sofort und lueckenlos auf jedem Einstiegspunkt blockiert** - noch bevor der naechtliche Cron-Job gelaufen ist:
  - Standard-Anmeldung (`/login`),
  - Passkey-Anmeldung (`/login/passkey/verify`),
  - Kiosk-PIN-Login, Kiosk-Passwort-Login und Kiosk-Kartenraster (gesperrte/abgelaufene Konten werden auf dem Tablet nicht mehr als Karte angezeigt),
  - Bereits geoeffnete Browser-Sitzungen (sofortige Session-Invalidierung durch `ActiveAccountEnforcementSubscriber` beim naechsten Request, ohne Hintergrund-Datenbank-Schreibvorgaenge),
  - Passwort-Reset (`/forgot-password`) und E-Mail-Benachrichtigungen (gesperrte/abgelaufene Konten erhalten keine E-Mails mehr).
- **Standard-Loeschdatum:** Wird ein Austrittsdatum eingetragen und das Feld **Loesch-/Anonymisierungsdatum** leer gelassen, berechnet das System automatisch **+10 Jahre** ab dem Austrittsdatum (z. B. `31.12.2026` -> `31.12.2036`). Ueber die Schnell-Buttons `+ 8 Jahre` und `+ 10 Jahre` oder eine manuelle Datumseingabe kann die Frist gezielt angepasst werden (z. B. 8 Jahre gemaess aktuellem Steuer-/Aufbewahrungsrecht oder 10 Jahre fuer weitergehende Nachweispflichten).

### 4.3 Manuelle Sperrung, Reaktivierung & Schutz des letzten Superadmins

- **Sofortige manuelle Sperrung:** Ueber **"Deaktivieren"** in `/accounts` (Dialog) oder **"Konto sofort sperren"** auf `/accounts/{id}/edit` wird der Zugang sofort gesperrt. Optional koennen ein Grund und ein individuelles Loeschdatum (Standard: +10 Jahre) angegeben werden.
- **Reaktivierung vor Anonymisierung:** Kehrt eine Mitarbeiterin vor dem hinterlegten Loeschdatum zurueck (z. B. nach Elternzeit oder bei Vertragsverlaengerung), kann das Konto jederzeit ueber **"Reaktivieren"** wieder freigeschaltet werden. Dabei werden Sperrzeitpunkt, Grund, geplantes Loeschdatum sowie ein bereits abgelaufenes Austrittsdatum automatisch bereinigt; der Vorgang wird im Audit-Log dokumentiert.
- **Schutzregeln:**
  - Das **letzte aktive Superadmin-Konto** kann niemals deaktiviert, geloescht oder mit einem Austritts-/Loeschdatum versehen werden.
  - Ein `System-Admin` kann niemals ein `Superadmin`-Konto bearbeiten, sperren oder fuer die Loeschung vormerken.
  - `Superadmin`-Konten sind grundsaetzlich von der automatischen Aufbewahrungs-Anonymisierung ausgenommen.

### 4.4 Professionelle Cron-Ausfuehrung & DSGVO-Anonymisierung

Die dauerhafte Finalisierung abgelaufener Konten (`is_active = false`, `deactivated_at`) sowie die eigentliche DSGVO-Anonymisierung nach Ablauf der 8-10-jaehrigen Aufbewahrungsfrist laufen **niemals** waehrend regulaerer Benutzer-Anmeldungen oder Seitenaufrufe ("kein Poor-Man's-Cron"). Stattdessen stehen drei professionelle Ausloeser bereit:

1. **Externer Cron-Dienst (z. B. `cron-job.org`) ueber `POST /cron/account-retention`:**
   - Geschuetzt durch ein eigenes Secret `APP_CRON_TOKEN` (mind. 32 Zeichen, ausschliesslich per HTTP-Header `Authorization: Bearer <TOKEN>` oder `X-Cron-Token: <TOKEN>`; Query-Parameter `?token=...` werden ignoriert/abgelehnt), isolierte Firewall `cron` und Rate-Limiter (max. 10 Fehlversuche / 15 Min. pro IP -> `HTTP 429`).
   - Unterstuetzt `dry_run=1` zum gefahrlosen Einrichtungstest.
   - Die vollstaendige Schritt-fuer-Schritt-Einrichtung auf IONOS + `cron-job.org` steht in [IONOS Go-Live-, Sicherheits- & Backup-Checkliste](../go-live-ionos.md#7-automatische-konten-aufbewahrung-per-cron-job-cron-joborg).
2. **Symfony CLI-Befehl (SSH / Server-Cron / Lokal):**
   - `php bin/console app:identity:process-retention --dry-run` (reine Vorschau ohne Schreibzugriff),
   - `php bin/console app:identity:process-retention` (Live-Ausfuehrung).
3. **Superadmin-Wartungsbereich (`/admin/system`):**
   - Karte **"5. Konten-Aufbewahrung & Cron-Status"** zeigt die aktuelle Status-Uebersicht, eine reine Dry-Run-Vorschau aller heute faelligen Konten sowie den CSRF-geschuetzten Button **"Aufbewahrungspruefung jetzt manuell ausfuehren"**.

### 4.5 Was passiert bei der DSGVO-Anonymisierung?

Erreicht ein gesperrtes Nicht-Superadmin-Konto sein `scheduled_deletion_at`, fuehrt `ProcessAccountRetentionHandler` folgende Schritte atomar und nachvollziehbar aus:

1. **Entfernung aller sensiblen Auth-Artefakte:** Alle WebAuthn-Passkeys (`user_passkeys`), TOTP-Secrets, Wiederherstellungscodes, Passwort-Reset-Tokens (`password_reset_tokens`), Kiosk-PIN-Hashes, Kiosk-Geraetefreischaltungen (`kiosk_device_enrollments`) sowie gespeicherte Profilbild-Dateien werden vollstaendig geloescht.
2. **Anonymisierung der Konto-Identitaet:** Die E-Mail-Adresse wird durch einen nicht routbaren Platzhalter (`deleted-<uuid>@anonymized.invalid`) ersetzt, der Anzeigename auf `"Geloeschtes Konto"` gesetzt, das Passwort durch einen unbrauchbaren Zufallswert ueberschrieben und `anonymized_at` gespeichert.
3. **Erhalt historischer Datenintegritaet:** Die interne UUID und historische Fremdschluessel bleiben intakt, sodass 8-10 Jahre alte Einrichtungsberichte, Stempelhistorien und Audit-Logs fehlerfrei lesbar bleiben.

---

**Zurueck:** [06 - Berichte, Zeiterfassung & Jahreswechsel](06-berichte-zeiterfassung-und-jahreswechsel.md) | **Uebersicht:** [Dokumentations-Startseite](../README.md)
