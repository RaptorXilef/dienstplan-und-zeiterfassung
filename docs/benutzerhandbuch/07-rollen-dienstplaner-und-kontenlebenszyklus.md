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

### Harmonisierte Bedienfuehrung auf `/accounts`, `/accounts/{id}/edit` & `/admin/permission-groups`

Alle drei Verwaltungsseiten folgen demselben ruhigen Einstellungs-Muster (`.settings-list` / `.setting-row`), sodass Rollen, Zuordnungen und Rechte auch ohne IT-Vorkenntnisse sicher gepflegt werden koennen:

- **Neues Konto anlegen & Kontenliste (`/accounts`):** Jede Formularzeile (Rolle, Traeger, Einrichtung, verknuepfter Mitarbeiter, Adressart / E-Mail-Versand, fiktive Login-Adresse, E-Mail / Login-Name, Anzeigename, Initialpasswort mit **`Anzeigen`/`Verbergen`** und **`Sicheres Passwort erzeugen`**, Berechtigungsgruppe, zugewiesene Bereiche) zeigt eine direkte **`Auswirkung:`-Erklaerung** sowie laienverstaendliche **`(i)`-Beispiele** (z. B. Kita-Team-Rollenuebersicht, fiktive Login-Adresse `1234@jus.de` bzw. `anna.meyer@einrichtung.local`, Berechtigungsgruppen-Zweck). Optionale Einzel-Delegationen liegen ruhig in einklappbaren Bereichen (`details.settings-advanced`: **`Optionale Zusatzrechte fuer Einrichtungsleitung anzeigen (N)`**, **`Optionale Zusatzrechte fuer Dienstplaner anzeigen (N)`**, **`Optionale Schreibrechte fuer Traeger anzeigen (N)`**) mit eigenem `(i)`-Info-Popover je Recht. In der Kontentabelle markiert das kompakte Badge **`Kein E-Mail-Versand`** dauerhaft alle Konten mit fiktiver Login-Adresse. Auch der Deaktivierungs-Dialog (`deactivate-user-<id>`) enthaelt eine `Auswirkung:`-Zeile und ein **`(i)`-Beispiel** zur Aufbewahrungsfrist (`+ 8 Jahre` / `+ 10 Jahre`) und DSGVO-Anonymisierung.
- **Konto bearbeiten (`/accounts/{id}/edit`):** Dieselbe ruhige Struktur mit `Auswirkung:`-Zeilen und `(i)`-Hilfen fuer alle Stammdaten-, Rollen-, Zuordnungs-, Adressart- (`Echte E-Mail-Adresse` vs. `Fiktive Login-Adresse (kein E-Mail-Versand)`), E-Mail- (inkl. UUID-Stabilitaet fuer TOTP/Passkeys), Passwort- (inkl. **`Anzeigen`/`Verbergen`** und **`Sicheres Passwort erzeugen`**), Gruppen- und Bereichsfelder sowie die Sofort-Sperren-/Reaktivieren-Karte. Optionale Delegationslisten klappen jeweils als `details.settings-advanced` auf (und oeffnen automatisch, sobald mindestens ein Zusatzrecht aktiv ist). Der gesamte Abschnitt **`Offboarding, Austrittsdatum & Aufbewahrungsfrist (DSGVO)`** ist ebenfalls als einklappbarer Bereich (`details.settings-advanced`) umgesetzt und oeffnet automatisch, sobald ein Austrittsdatum, Loeschdatum oder Grund hinterlegt ist.

### Expliziter Umschalter: Echte E-Mail-Adresse vs. Fiktive Login-Adresse (auch ohne Traeger)

Sowohl beim Anlegen (`/accounts`) als auch beim Bearbeiten (`/accounts/{id}/edit`) eines Benutzerkontos steht der verbindliche Umschalter **`Adressart (E-Mail-Versand)`** zur Verfuegung - ab sofort **auch fuer eigenstaendige Einrichtungen ohne Traeger**:

- **`Echte E-Mail-Adresse`:** Die Adresse dient sowohl als Anmeldename als auch als Zieladresse fuer E-Mail-Benachrichtigungen (bei aktivem E-Mail-Ausgang und Opt-In) sowie fuer Passwort-Resets.
- **`Fiktive Login-Adresse (kein E-Mail-Versand)`:** Reiner Anmeldename ohne Postfach. Beim Auswaehlen erscheint eine Vorschlagsbox mit **1-Klick-Button ("Vorschlag uebernehmen")**: Sie bildet automatisch einen eindeutigen Vorschlag aus Personalnummer oder Name mit der Traeger-Domain (`[Traegerkuerzel].[Endung]`, z. B. `1234@jus.de`) bzw. bei Einrichtungen ohne Traeger mit **`einrichtung.local`** (z. B. `anna.meyer@einrichtung.local`).
- **Garantierter Versand-Stopp ohne SMTP-Fehler:** Der Status wird explizit am Benutzerkonto gespeichert (`is_fictional_email`), sodass **saemtliche** ausgehenden E-Mails (Benachrichtigungen, Dienstplan-Veroeffentlichungen, Passwort-Reset-Links und selbst administrative Test-Mails) selbst bei normal klingenden Domains zuverlaessig und **ohne SMTP-Fehlermeldungen** uebersprungen werden. In-App-Benachrichtigungen in der Glocke bleiben davon unberuehrt voll aktiv.
- **Nachtraegliches Umschalten unter `/accounts/{id}/edit`:** Ein bestehendes Konto laesst sich jederzeit zwischen `Echte E-Mail-Adresse` und `Fiktive Login-Adresse (kein E-Mail-Versand)` umschalten, was sofort auf den kuenftigen E-Mail-Versand wirkt. Die Login-Adresse selbst darf weiterhin ausschliesslich durch `System-Admin` oder `Superadmin` geaendert werden.
- **Berechtigungsgruppen (`/admin/permission-groups`):** Sowohl das Anlageformular als auch jede Bearbeitungs-Karte nutzen `.settings-list`/`.setting-row` mit **`Auswirkung:`-Zeilen** und eindeutigen **`(i)`-Info-Popovers** (Zweck der Gruppen, Zielrollen-Obergrenze, technischer Code/Slug, Beschreibung jedes einzelnen Rechts sowie Scope-Hinweis `Wirkung der Berechtigungsgruppe <Name>` in jeder Karte). In bestehenden Gruppen-Karten liegen der unveraenderliche technische Code und die optionale Beschreibung ruhig im einklappbaren Bereich **`Erweiterte Angaben (Technischer Code & Beschreibung)`** (`details.settings-advanced`, automatisch aufgeklappt, sobald eine Beschreibung hinterlegt ist).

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

### Menue- und Zugriffsmatrix (Rollengetrennte Seitennavigation, 2-stufige Untermenues & Kiosk)

Die linke Seitennavigation gliedert die Anwendung serverseitig in bis zu **7 strikt rollengetrennte Arbeitsbereiche** (**`Systemkonfiguration`** nur fuer `Superadmin`, **`Globale Verwaltung`** fuer `Admin`/`Superadmin`, **`Traeger-Verwaltung`** fuer `Traeger`, **`Einrichtung & Personal`**, **`Dienstplanung`**, **`Mein Bereich`** fuer persoenlichen Self-Service sowie die vollstaendig isolierte **Kiosk-Touch-Shell**) mit **2-stufigen aufklappbaren Untermenues**. Jeder Oberpunkt mit Untermenue oeffnet per Klick direkt seine Uebersichtsseite (bzw. fuer Mitarbeitende direkt die eigene aktuelle Monats-Zeiterfassung), waehrend der Pfeil-Schalter rechts die direkten Unterpunkte auf- oder zuklappt. Nach der **Null-Sichtbarkeits-Regel** werden fehlende Rechte, nicht erteilte Delegationen und leere Gruppen oder Unterpunkte gar nicht erst gerendert:

- Fuer **`ROLE_MITARBEITER`** ist **`Mein Bereich`** der einzige fachliche Arbeitsbereich in der Seitennavigation. Bei verknuepftem Konto (`linkedStaffId !== null`) enthaelt er:
  - Direktlinks: **`Mein Tag`**, **`Meine Stempeluhr`** (bei aktiver Stempeluhr & `time_tracking.clock_own`) und **`Meine Antraege`** (bei `absence_request.submit_own`).
  - Aufklappbares Untermenue **`Mein Dienstplan`** (-> `/schedule`): **`Mein Kalender`**, **`Tausch & Zeit anpassen`** und **`Meine Tagesereignisse`** (bei `day_event.submit_own`).
  - Aufklappbares Untermenue **`Meine Zeiterfassung`** (direkt -> eigene Monats-Zeiterfassung `/reports/timesheet?staff=<id>`; Fallback `/reports`): **`Mein Zeitraumplan`**, **`Bereichsplan`** (nur wenn `employeesCanViewTeamSchedule` aktiv) und **`Berichte-Uebersicht`** (bei `employee.view_own_records`).
  - Ohne `linkedStaffId`: nur **`Mein Tag`**, **`Mein Dienstplan`** (als einfacher Direktlink ohne Untermenue) und - sofern freigegeben - **`Bereichsplan`**.
- Fuer **nicht verknuepfte** `Planer` und `Leitung` (`linkedStaffId === null`) wird die Gruppe **`Mein Bereich`** vollstaendig ausgelassen (0 HTML-Eintraege).
- Fuer **verknuepfte** `Planer` und `Leitung` (`linkedStaffId !== null`) erscheint **`Mein Bereich`** sauber abgegrenzt als eigene, standardmaessig eingeklappte Gruppe mit flachen Direktlinks (**`Mein Kalender`**, **`Meine Stempeluhr`**, **`Meine Antraege`**, **`Meine Tagesereignisse`**, **`Meine Zeiterfassung`**) ohne doppelte URLs. Auf der eigenen Monats-Zeiterfassung oder dem eigenen Kalender liegt die aktive Markierung ausschliesslich in **`Mein Bereich`**.

| Funktion / Menuepunkt                                         | A. Externer `Planer` (`linkedStaffId = null`)                                                            | B. Verknuepfter `Planer` (`linkedStaffId` gesetzt)                                                                 | C1. `Leitung` ohne `linkedStaffId`                                                                             | C2. `Leitung` mit `linkedStaffId`                                                                                | D. `Mitarbeiter` (`linkedStaffId` gesetzt)                                                                          |
| :------------------------------------------------------------ | :------------------------------------------------------------------------------------------------------- | :----------------------------------------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------- | :--------------------------------------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------------ |
| **Cockpit (`Einrichtung & Personal` / `Mein Bereich`)**       | Ja: `Planungs-Cockpit`                                                                                   | Ja: `Planungs-Cockpit`                                                                                             | Ja: `Leitungs-Cockpit`                                                                                         | Ja: `Leitungs-Cockpit`                                                                                           | Ja: `Mein Tag` (`Mein Bereich`)                                                                                     |
| **Dienstplan & Freigaben (`Dienstplanung` / `Mein Bereich`)** | `Wochen-Planungsmatrix`, `Freigabe-Uebersicht`, `Tausch & Freigaben` (im Bereich)                        | `Wochen-Planungsmatrix`, `Freigabe-Uebersicht`, `Tausch & Freigaben` (im Bereich)                                  | `Wochen-Planungsmatrix`, `Freigabe-Uebersicht`, `Tausch & Freigaben` (volle Einrichtung)                       | `Wochen-Planungsmatrix`, `Freigabe-Uebersicht`, `Tausch & Freigaben` (volle Einrichtung)                         | **`Mein Dienstplan`** (aufklappbar): Unterpunkte `Mein Kalender`, `Tausch & Zeit anpassen`, `Meine Tagesereignisse` |
| **Automatisierung (`Dienstplanung`, aufklappbar)**            | Ja: `Automatisierung` -> Unterpunkt `Auto-Planer` (bei `schedule.edit`)                                  | Ja: `Automatisierung` -> Unterpunkt `Auto-Planer` (bei `schedule.edit`)                                            | Ja: `Automatisierung` -> Unterpunkt `Auto-Planer`                                                              | Ja: `Automatisierung` -> Unterpunkt `Auto-Planer`                                                                | **Ausgeblendet**                                                                                                    |
| **Gruppe `Mein Bereich` in der Seitennavigation**             | **Vollstaendig ausgeblendet (0 HTML)**                                                                   | **Sichtbar** (eingeklappt; Direktlinks fuer eigenen Bereich)                                                       | **Vollstaendig ausgeblendet (0 HTML)**                                                                         | **Sichtbar** (eingeklappt; Direktlinks fuer eigenen Bereich)                                                     | **Einzige Gruppe** (aufgeklappt)                                                                                    |
| **Kalender (`/calendar`)**                                    | In `Team-Berichte`: Unterpunkt `Mitarbeiter-Kalender` (direkt auf `/calendar`; `403` ausserhalb Bereich) | `Mein Kalender` (`Mein Bereich`) + in `Team-Berichte`: `Mitarbeiter-Kalender` (`/reports#calendar`, keine Duplik.) | In `Berichte & Jahresabschluss`: Unterpunkt `Mitarbeiter-Kalender` (alle Mitarbeitenden, `/calendar`)          | `Mein Kalender` (`Mein Bereich`) + in `Berichte & Jahresabschluss`: `Mitarbeiter-Kalender` (`/reports#calendar`) | In `Mein Dienstplan`: Unterpunkt `Mein Kalender` (nur eigener Kalender)                                             |
| **Meine Tagesereignisse (`/schedule/my-events`)**             | **Ausgeblendet**                                                                                         | **Ja** (Direktlink in `Mein Bereich`, bei `day_event.submit_own`)                                                  | **Ausgeblendet**                                                                                               | **Ja** (Direktlink in `Mein Bereich`, bei `day_event.submit_own`)                                                | **Ja** (Unterpunkt in `Mein Dienstplan`, bei `day_event.submit_own`)                                                |
| **Stempeluhr in der Seitennavigation**                        | **Ausgeblendet** (ausser bei delegierter Zeitkorrektur -> `Team-Stempeluhr`)                             | `Meine Stempeluhr` (`Mein Bereich`; plus `Team-Stempeluhr` bei Delegation)                                         | `Team-Stempeluhr` (`/time-tracking/overview`, kein `Mein Bereich`)                                             | `Team-Stempeluhr` (`Einrichtung & Personal`) + `Meine Stempeluhr` (`Mein Bereich`)                               | `Meine Stempeluhr` (`Mein Bereich`, bei aktiver Stempeluhr & `time_tracking.clock_own`)                             |
| **Kiosk-PIN & Kiosk-Stempeluhr**                              | **Nein** (keine Kiosk-Karte)                                                                             | **Ja** (eigene Kiosk-Karte + PIN)                                                                                  | **Nein** (keine Kiosk-Karte)                                                                                   | **Ja** (eigene Kiosk-Karte + PIN)                                                                                | **Ja** (eigene Kiosk-Karte + PIN)                                                                                   |
| **Antraege (`/requests`)**                                    | **Ausgeblendet**                                                                                         | `Meine Antraege` (`Mein Bereich`; `Antraege & Kontingente` bei Delegation)                                         | `Antraege & Kontingente` (Genehmigung, Kontingente, Krankmeldungen)                                            | `Antraege & Kontingente` + `Meine Antraege` (`Mein Bereich`)                                                     | `Meine Antraege` (`Mein Bereich`, `tab=requests`)                                                                   |
| **Berichte & Zeiterfassung (aufklappbares Untermenue)**       | **`Team-Berichte`** (`/reports`): `Bereichs- & Etagenplan`, `Mitarbeiter-Kalender` (`Monats-ZE`: `403`)  | **`Team-Berichte`** (`/reports`) + `Meine Zeiterfassung` (`Mein Bereich`; nur eigene, fremde `403`)                | **`Berichte & Jahresabschluss`** (`/reports`): alle 6 Unterpunkte inkl. `Sammel-ZE` & `Jahreswechsel`\*        | **`Berichte & Jahresabschluss`** + Direktlink `Meine Zeiterfassung` (`Mein Bereich`)                             | **`Meine Zeiterfassung`** (direkt eigene Monats-ZE): `Mein Zeitraumplan`, `Bereichsplan`\*\*, `Berichte-Uebersicht` |
| **Mitarbeitende & Mehrzeit-Gutschriften**                     | `Mitarbeitende` (Planungsdaten; Anlegen/Bearbeiten optional delegierbar)                                 | `Mitarbeitende` (Planungsdaten; Anlegen/Bearbeiten optional delegierbar)                                           | `Mitarbeitende` (Vollzugriff inkl. Loeschen & sensibler HR-Daten) + `Mehrzeit-Gutschriften` (bei Recht)        | `Mitarbeitende` (Vollzugriff inkl. Loeschen & sensibler HR-Daten) + `Mehrzeit-Gutschriften` (bei Recht)          | **Ausgeblendet**                                                                                                    |
| **Einrichtungs-Konten & `Einstellungen` (aufklappbar)**       | Nein (ausser gezielte Delegation)                                                                        | Nein (ausser gezielte Delegation)                                                                                  | `Einrichtungs-Konten` + **`Einstellungen`**: `Notiz- & Code-Vorlagen`, `E-Mail-Ausgang`\*\*, `Datenexport`\*\* | `Einrichtungs-Konten` + **`Einstellungen`**: `Notiz- & Code-Vorlagen`, `E-Mail-Ausgang`\*\*, `Datenexport`\*\*   | **Ausgeblendet**                                                                                                    |

_\* `Berichte & Jahresabschluss` enthaelt je nach Recht bis zu 6 Unterpunkte: `Monats-Zeiterfassung`, `Sammel-Zeiterfassung` (nur `Leitung`/`Carrier`/`Admin`/`SuperAdmin`), `Bereichs- & Etagenplan`, `Mitarbeiter-Kalender`, `Jahreszusammenfassung` und `Jahreswechsel`._
_\*\* Bedingte Unterpunkte: `Bereichsplan` fuer `Mitarbeiter` nur bei aktivierter Einstellung `employeesCanViewTeamSchedule`; `E-Mail-Ausgang` unter `Einstellungen` fuer `Leitung` nur bei expliziter Delegation (`facility.manage_mail_settings`, standardmaessig nur `Traeger`/`Admin`/`SuperAdmin`); `Datenexport` unter `Einstellungen` (bzw. alleinstehend ohne Einstellungsrecht) nur bei expliziter Traeger-Delegation (`facility.export_data`). Ohne `linkedStaffId` sehen `Mitarbeiter` nur `Mein Tag`, `Mein Dienstplan` (ohne Untermenue) und ggf. `Bereichsplan`._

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

## 3. E-Mail-Adresse aendern (Kontoanlage vs. Admin-Aenderung vs. Selbstservice-Double-Opt-In)

Bei E-Mail-Adressen unterscheidet die Anwendung strikt zwischen drei Wegen:

1. **Neuanlage mit echter E-Mail-Adresse durch Leitung / Traeger / Admin (`/accounts` oder Mitarbeiter-Onboarding):** Wird ein Konto direkt mit einer echten E-Mail-Adresse angelegt, ist diese **sofort aktiv ohne Bestaetigungslink**. Es ist kein Double-Opt-In erforderlich.
2. **Selbstservice-Aenderung durch das Konto selbst (`/account/security`):** Aendert ein Benutzer selbst seine E-Mail-Adresse - egal ob von einer echten auf eine neue echte Adresse oder als **`Fake -> Real`-Upgrade** von einer fiktiven Login-Adresse (`is_fictional_email = true`) auf eine echte E-Mail-Adresse -, greift zwingend **Double-Opt-In** (24-Stunden-Einmal-Link an die neue Mailbox, Rate-Limit `3 / 15 Min.`, `60 s` Cooldown beim erneuten Senden, Abbrechen/Neu-Senden direkt in `/account/security`). Die bisherige Login-Adresse bleibt bis zum Klick auf **"E-Mail-Adresse jetzt bestaetigen"** unter `/account/email-confirm/{token}` aktiv; erst danach wird die neue Adresse uebernommen und `is_fictional_email` automatisch auf `false` gesetzt.
3. **Administrative Aenderung durch System-Admin / Superadmin (`/accounts/{id}/edit`):** Aendert sich der Nachname einer Mitarbeiterin oder die dienstliche E-Mail-Adresse, koennen **System-Admins** (`ROLE_ADMIN`) und **Superadmins** (`ROLE_SUPER_ADMIN`) die Login-E-Mail-Adresse direkt unter `/accounts/{id}/edit` aktualisieren (eine eventuell offene Selbstservice-Anfrage `pending_email*` wird dabei automatisch verworfen):

- **Strenge Rollenhierarchie:** Ein `System-Admin` kann die E-Mail-Adresse von Traeger-, Leitungs-, Planer- und Mitarbeiter-Konten aendern, **niemals** jedoch die eines `Superadmins` oder eines anderen `System-Admins`. `Traeger` und `Einrichtungsleitung` duerfen fremde E-Mail-Adressen nicht aendern (Fremd-POST wird mit `HTTP 403` abgelehnt).
- **Normalisierung & Eindeutigkeit:** Die neue Adresse wird automatisch bereinigt (Leerzeichen entfernt, Kleinbuchstaben), syntaktisch geprueft und gegen alle bestehenden Konten auf Eindeutigkeit validiert.
- **Kein Verlust von MFA oder Passkeys:** Die interne Konto-UUID (`app_user.id`) bleibt unveraendert. Bereits eingerichtete **Authenticator-Apps (TOTP)**, **Wiederherstellungscodes** und **WebAuthn-Passkeys** funktionieren nach dem E-Mail-Wechsel ohne Neueinrichtung nahtlos weiter.
- **Audit-Nachweis:** Jede administrative E-Mail-Aenderung wird unveraenderlich im Sicherheits-Audit-Log (`/admin/audit-log`) unter dem Ereignis `user.email_changed_by_admin` mit alter Adresse, neuer Adresse, ausfuehrender Administration und Zeitstempel protokolliert.

**Berechtigungsregel fuer Einrichtungs-E-Mail-Einstellungen (`facility.manage_mail_settings`):** Die E-Mail-Ausgangskonfiguration einer Einrichtung (`/facilities/{facilityId}/mail-settings`) darf standardmaessig nur von **Traeger**, **System-Admin** und **Superadmin** bearbeitet werden. Fuer **`ROLE_LEITUNG`** ist dieses Recht standardmaessig **gesperrt** (`HTTP 403` bei Direktaufruf, Menuepunkt ausgeblendet) und kann nur gezielt ueber eine Einzel-Delegation unter `/accounts/{id}/edit` oder eine Berechtigungsgruppe freigeschaltet werden. Der System-E-Mail-Fallback pro Traeger bzw. eigenstaendiger Einrichtung darf ausschliesslich durch **System-Admin** oder **Superadmin** freigegeben werden.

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
   - Die vollstaendige Schritt-fuer-Schritt-Einrichtung auf Shared Webhosting / VServer + `cron-job.org` steht in [Go-Live-, Sicherheits- & Backup-Checkliste](../go-live.md#7-automatische-konten-aufbewahrung-per-cron-job-cron-joborg).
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
