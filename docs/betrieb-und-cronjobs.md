# Betrieb, Cronjobs & E-Mail-Zustellbarkeit (Spam-Schutz-Guide)

Dieses zentrale Betriebshandbuch beschreibt alle geplanten Aufgaben (Cronjobs) von **"Dienstplan & Zeiterfassung"**, die sichere Einrichtung fuer **Shared Webhosting (`cron-job.org`)** und **VServer (`crontab` / `systemd`)** sowie praxisnahe Empfehlungen zu Versand-Limits, DNS-Authentifizierung (**SPF**, **DKIM**, **DMARC**) und allen gaengigen Mail-Anbietern.

Verwandte Dokumente:

- [02 - Administration: Traeger, Einrichtungen, Konten, E-Mail & Systemwartung](benutzerhandbuch/02-admin-traeger-und-einrichtungen.md)
- [03 - Sicherheit, Authentifizierung & Verschluesselung](entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md)
- [05 - Entwicklung, Tests, Migrationen & Deployment](entwickler/05-entwicklung-tests-migrationen-und-deployment.md)
- [URL-Uebersicht nach Rollen](url-uebersicht.md)

---

## 1. Vollstaendige Cronjob-Uebersicht

Die Anwendung verzichtet bewusst auf fehleranfaellige "Poor-Man's-Cron"-Mechanismen innerhalb normaler Benutzeranfragen. Stattdessen gibt es genau **drei klar getrennte Cronjob-Typen**:

| #     | Aufgabe                                                                                 | HTTP-Endpunkt (Shared Hosting)                                      | CLI-Befehl (VServer / SSH)                                   | Auth-Token / Header                                                                                   | Empfohlenes Intervall                                                 | Standard-Status                       |
| :---- | :-------------------------------------------------------------------------------------- | :------------------------------------------------------------------ | :----------------------------------------------------------- | :---------------------------------------------------------------------------------------------------- | :-------------------------------------------------------------------- | :------------------------------------ |
| **1** | **Konten-Aufbewahrung & DSGVO-Anonymisierung**                                          | `POST /cron/account-retention` (`app_cron_account_retention`)       | `php bin/console app:identity:process-retention`             | `APP_CRON_TOKEN` via `X-Cron-Token` oder `Authorization: Bearer`                                      | 1x taeglich (z. B. `03:15` Uhr)                                       | Optional / empfohlen                  |
| **2** | **Globaler E-Mail-Outbox-Cron** (System + alle Traeger/Einrichtungen ohne eigenen Cron) | `POST /cron/mail-outbox` (`app_cron_mail_outbox`)                   | `php bin/console app:mail:process-outbox`                    | `APP_CRON_TOKEN` via `X-Mail-Cron-Token`, `X-Cron-Token` oder `Authorization: Bearer`                 | Alle **5 bis 10 Minuten** (oder jede Minute bei hohem Mail-Aufkommen) | Pflicht fuer asynchronen Mail-Versand |
| **3** | **Optionaler eigener E-Mail-Cron pro Traeger / Einrichtung** (Mandanten-Opt-In)         | `POST /cron/mail-outbox/{configId}` (`app_cron_mail_outbox_config`) | `php bin/console app:mail:process-outbox --config-id=<UUID>` | Eigenes AES-256-GCM-gespeichertes Cron-Geheimnis via `X-Mail-Cron-Token` oder `Authorization: Bearer` | Z. B. alle **60 Sekunden** (jede Minute)                              | **AUS** (Opt-In pro Ebene)            |

> **Wichtige Sicherheitsregel fuer alle HTTP-Cron-Endpunkte:**
> Alle Endpunkte unter `/cron/*` laufen auf einer eigenen, von Browser-Sessions und CSRF getrennten `cron`-Firewall (`security: false`, stateless), akzeptieren ausschliesslich `POST` und **ignorieren Query-String-Tokens (`?token=...`) strikt**, damit Geheimnisse niemals in Webserver-Zugriffslogs landen. Antworten setzen stets `Cache-Control: no-store, private` (bei Mail-Cron zusaetzlich `Referrer-Policy: no-referrer` und `Pragma: no-cache`) und enthalten **keine personenbezogenen Daten (PII)**.

---

### 1.1 Systemwartung & DSGVO-Konten-Aufbewahrung

- **Aufgabe:** Finalisiert Benutzerkonten mit abgelaufenem Austrittsdatum (`access_end_date`) und anonymisiert Nicht-Superadmin-Konten nach Ablauf der 8- bis 10-jaehrigen Aufbewahrungsfrist (`scheduled_deletion_at`) DSGVO-konform unter Erhalt aller Fremdschluessel fuer historische Berichte und Audit-Logs.
- **HTTP-Endpunkt:** `POST /cron/account-retention`
  - Header: `X-Cron-Token: <APP_CRON_TOKEN>` **oder** `Authorization: Bearer <APP_CRON_TOKEN>`
  - Optionaler Testmodus (ohne Schreibzugriff): `dry_run=1` (Query, Formularfeld, JSON `{"dry_run": true}` oder Header `X-Cron-Dry-Run: true`).
  - Antwort bei Erfolg (`HTTP 200`): `{"status":"ok","dryRun":false,"evaluatedDate":"2026-12-25","lockedCount":0,"anonymizedCount":0,"alreadyProcessedCount":0}`
  - Fehlercodes: `503` (wenn `APP_CRON_TOKEN` fehlt oder < 32 Zeichen), `401` (Token falsch/fehlend, protokolliert `cron.token_rejected`), `429` (Rate-Limit: max. 10 Fehlversuche / 15 Min. pro IP, inkl. `Retry-After`).
- **CLI-Befehl:** `php bin/console app:identity:process-retention` (optional `--dry-run`).
- **Manueller Browser-Ausloeser:** Auf `/admin/system` steht fuer Superadmins zusaetzlich **"Aufbewahrungspruefung jetzt manuell ausfuehren"** (`POST /admin/system/account-retention/run`, CSRF-geschuetzt) samt Dry-Run-Vorschau bereit.

### 1.2 Globaler E-Mail-Outbox-Cron

- **Aufgabe:** Verarbeitet die Datenbank-Warteschlange `mail_outbox` fuer:
  - alle reinen **System-E-Mails** (`global_fallback`), und
  - alle aktiven **Traeger- und Einrichtungs-Mailkonfigurationen**, bei denen der eigene Mail-Cronjob **deaktiviert** ist (`custom_cron_enabled = false`, Standard).
  - Konfigurationen mit aktiviertem eigenem Mail-Cron (`custom_cron_enabled = true`) werden vom globalen Lauf **strikt uebersprungen**, sodass es niemals zu Doppelverarbeitung oder Konflikten kommt.
  - Zusaetzlich gibt der globale Lauf verwaiste `processing`-Locks nach `300` Sekunden (5 Minuten) automatisch wieder frei und bereinigt abgeschlossene `sent`-/`failed`-Eintraege, die aelter als **`30` Tage** sind.
- **HTTP-Endpunkt:** `POST /cron/mail-outbox`
  - Header: `X-Mail-Cron-Token: <APP_CRON_TOKEN>` **oder** `X-Cron-Token: <APP_CRON_TOKEN>` **oder** `Authorization: Bearer <APP_CRON_TOKEN>`
  - Antwort bei Erfolg (`HTTP 200`, rein numerisch, 0 PII):

    ```json
    {
      "status": "ok",
      "reclaimedLocks": 0,
      "claimed": 5,
      "sent": 5,
      "retried": 0,
      "failed": 0,
      "rateLimited": 0,
      "purged": 2
    }
    ```
  - Fehlercodes: `503` (`APP_CRON_TOKEN` nicht konfiguriert / < 32 Zeichen), `401` (ungueltiges Token, Audit-Event `cron.token_rejected`), `429` (max. 10 Fehlversuche / 15 Min. pro IP, inkl. `Retry-After`).
- **CLI-Befehl & Optionen:** `php bin/console app:mail:process-outbox`
  - `--config-id=<UUID>`: Verarbeitet **ausschliesslich** Eintraege einer einzelnen `mail_configurations.id` (keine Bereinigung alter Zeilen).
  - `--limit=<N>`: Optionale Obergrenze (`>= 1`) fuer die maximale Anzahl zu verarbeitender E-Mails in diesem Lauf.
  - `--dry-run`: Prueft faellige E-Mails und aktuelle Rate-Limits rein lesend ohne Versand und ohne DB-Aenderungen.
  - `--no-purge`: Ueberspringt die automatische Bereinigung abgeschlossener Zeilen (`sent`/`failed`) aelter als 30 Tage.
- **Hinweis zu Test-Mails:** Der Button **"Test-Mail senden"** auf `/admin/mail-settings`, `/carriers/{carrierId}/mail-settings` und `/facilities/{facilityId}/mail-settings` versendet bewusst **sofort synchron** (ohne auf den naechsten Cron-Lauf zu warten), damit Administratorinnen unmittelbar eine Rueckmeldung ueber Zugangsdaten und Serververbindung erhalten.

### 1.3 Optionaler eigener E-Mail-Cron pro Organisation / Einrichtung

- **Explizit Opt-In (Standard: AUS):** Auch wenn ein Traeger oder eine Einrichtung einen eigenen Mail-Anbieter eintraegt, uebernimmt standardmaessig der **globale Mail-Cron** (1.2) den Versand. Erst wenn die Checkbox **"Eigenen Mail-Cronjob aktivieren (globaler Cron ueberspringt dann diese Ebene)"** bewusst gespeichert wird **und** ein Geheimnis mit mindestens **32 Zeichen** hinterlegt ist, wird diese Konfiguration vom globalen Cron uebersprungen und ausschliesslich ueber den eigenen Endpunkt verarbeitet.
- **HTTP-Endpunkt:** `POST /cron/mail-outbox/{configId}`
  - `{configId}` ist die UUID der jeweiligen `mail_configurations`-Zeile (nicht identisch mit der Einrichtungs-/Traeger-ID).
  - Header: `X-Mail-Cron-Token: <EIGENES_CRON_GEHEIMNIS>` **oder** `Authorization: Bearer <EIGENES_CRON_GEHEIMNIS>`
  - Antwort bei Erfolg (`HTTP 200`, rein numerisch, 0 PII):

    ```json
    {
      "status": "ok",
      "configId": "01950000-0000-7000-8000-000000000000",
      "reclaimedLocks": 0,
      "claimed": 2,
      "sent": 2,
      "retried": 0,
      "failed": 0,
      "rateLimited": 0,
      "purged": 0
    }
    ```
  - Fehlercodes: `404` (ungueltige UUID oder unbekannte Konfiguration), `403` (globaler Fallback, eigener Cron deaktiviert, fehlendes Geheimnis oder nicht entschluesselbar), `401` (Token falsch/fehlend, Audit-Event `mail.custom_cron_token_rejected`), `429` (Rate-Limit pro `configId` und IP, inkl. `Retry-After`).
  - Bei erfolgreichem Aufruf wird `custom_cron_last_run_at` (UTC) aktualisiert und auf der Mail-Einstellungsseite angezeigt.
- **Step-Up-geschuetzte Anzeige von URL & Geheimnis:**
  - Auf `/carriers/{carrierId}/mail-settings` und `/facilities/{facilityId}/mail-settings` werden URL und entschluesseltes Geheimnis **niemals** beim normalen Seitenaufruf ausgegeben.
  - Erst nach Klick auf **"URL & Geheimnis anzeigen"** und erneuter **Step-Up-Bestaetigung** (Passwort + TOTP oder Passkey, sofern MFA aktiv; bei Konten ohne MFA das aktuelle Passwort) liefert `POST .../mail-settings/cron/reveal` (`Cache-Control: no-store, private`, `Referrer-Policy: no-referrer`) die exakte URL, das Geheimnis, die fertige Header-Zeile sowie eine `cron-job.org`-Vorlage und protokolliert den Zugriff (`mail.custom_cron_secret_revealed`).

---

## 2. Einrichtung fuer Shared Webhosting (`cron-job.org`) & VServer (`crontab` / `systemd`)

### 2.1 Shared Webhosting mit `cron-job.org` (kostenlos, ohne SSH)

Erstelle bei einem externen HTTPS-Cron-Dienst wie `https://cron-job.org` fuer jeden benoetigten Endpunkt einen eigenen Job. Die folgende Schritt-fuer-Schritt-Anleitung gilt fuer alle drei Cronjob-Typen:

1. Auf **`cron-job.org`** anmelden und **"Cronjob erstellen"** klicken.
2. **Titel** vergeben, z. B.:
   - `Dienstplan - Globaler Mail-Outbox-Cron`
   - `Dienstplan - Eigener Mail-Cron (Kita Sonnenblume)`
   - `Dienstplan - DSGVO Konten-Aufbewahrung`
3. **URL** eintragen (HTTPS verwenden, **niemals** `?token=...` anhaengen!):
   - Globaler Mail-Cron: `https://deine-domain.tld/cron/mail-outbox`
   - Eigener Mail-Cron (exakt aus dem Step-Up-Dialog kopieren): `https://deine-domain.tld/cron/mail-outbox/<CONFIG-UUID>`
   - Konten-Aufbewahrung: `https://deine-domain.tld/cron/account-retention`
4. **Ausfuehrungsplan (Intervall):**
   - Eigener Mandanten-/Einrichtungs-Mail-Cron: **Benutzerdefiniert -> Jede Minute (alle 60 Sekunden)** (optimal fuer schnelle Passwort-Resets und Bestaetigungsmails).
   - Globaler Mail-Cron: **Alle 5 bis 10 Minuten** (z. B. `*/5 * * * *` oder `*/10 * * * *`; bei groesseren Teams gern auch jede Minute `*/1 * * * *`).
   - Konten-Aufbewahrung: **Taeglich um `03:15` Uhr**.
5. Tab **"Erweitert"** oeffnen:
   - **Anfragemethode (Request method):** **`POST`** _(wichtig: `GET` wird mit `405 Method Not Allowed` abgelehnt!)_
   - **Timeout:** **`30` Sekunden** (fuer `account-retention` bei sehr grossen Installationen optional `60` Sekunden).
   - **Header** hinzufuegen:
     - Fuer Globalen Mail-Cron: Name `X-Mail-Cron-Token`, Wert = dein `APP_CRON_TOKEN` aus `.env.prod.local`
     - Fuer Eigenen Mail-Cron: Name `X-Mail-Cron-Token`, Wert = das im Step-Up-Dialog angezeigte Cron-Geheimnis
     - Fuer Konten-Aufbewahrung: Name `X-Cron-Token`, Wert = dein `APP_CRON_TOKEN` aus `.env.prod.local`
6. Speichern und ueber **"Jetzt testen"** einmalig pruefen:
   - Erwartete Antwort: **`HTTP 200 OK`** mit JSON (`{"status":"ok", ...}`).
   - Bei `HTTP 401`: Header-Namen (`X-Mail-Cron-Token` bzw. `X-Cron-Token`) und Geheimnis auf Tippfehler/Leerzeichen pruefen.
   - Bei `HTTP 503`: `APP_CRON_TOKEN` in `.env.prod.local` setzen (mind. 32 zufaellige Zeichen) und Cache leeren.
   - Bei `HTTP 403` auf `/cron/mail-outbox/{configId}`: Pruefen, ob **"Eigenen Mail-Cronjob aktivieren"** gespeichert ist und ein Geheimnis hinterlegt wurde.

### 2.2 VServer / Dedicated Server mit Linux `crontab` (CLI)

Auf einem eigenen VServer ist die direkte CLI-Ausfuehrung ueber den System-Benutzer des Webservers (z. B. `www-data`) noch schneller, unabhaengig von HTTP-Timeouts und erfordert keinen externen Dienst.

`crontab -u www-data -e` oeffnen und passende Zeilen einfuegen (Pfade an deinen Server anpassen):

```cron
# Pfad ggf. anpassen: /var/www/dienstplan/bin/console
# 1. Globaler E-Mail-Outbox-Cron (alle 5 Minuten, mit flock gegen Parallelstart)
*/5 * * * * /usr/bin/flock -n /tmp/dp-mail-outbox.lock /usr/bin/php /var/www/dienstplan/bin/console app:mail:process-outbox --env=prod --no-interaction >> /var/www/dienstplan/var/log/cron-mail.log 2>&1

# 2. Optional: Eigener schneller Takt fuer eine einzelne Konfiguration (jede Minute)
# * * * * * /usr/bin/flock -n /tmp/dp-mail-cfg1.lock /usr/bin/php /var/www/dienstplan/bin/console app:mail:process-outbox --config-id=01950000-0000-7000-8000-000000000000 --env=prod --no-interaction >> /var/www/dienstplan/var/log/cron-mail-cfg1.log 2>&1

# 3. DSGVO-Konten-Aufbewahrung & Anonymisierung (taeglich 03:15 Uhr)
15 3 * * * /usr/bin/flock -n /tmp/dp-retention.lock /usr/bin/php /var/www/dienstplan/bin/console app:identity:process-retention --env=prod --no-interaction >> /var/www/dienstplan/var/log/cron-retention.log 2>&1
```

**Tipps fuer `crontab`:**

- `flock -n` verhindert, dass sich zwei Laeufe ueberschneiden (zusaetzlich schuetzt die Anwendung datenbankseitig ueber atomare `locked_at`-Claims).
- Zum gefahrlosen Testen auf der Shell:
  - `php bin/console app:mail:process-outbox --dry-run --env=prod`
  - `php bin/console app:identity:process-retention --dry-run --env=prod`

### 2.3 Alternative auf VServer: `systemd`-Timer (kurzes Beispiel)

Falls du statt `crontab` lieber `systemd`-Units mit Journald-Logging nutzt:

- `/etc/systemd/system/dienstplan-mail-outbox.service`:

  ```ini
  [Unit]
  Description=Dienstplan Mail-Outbox Processor
  After=network.target mariadb.service

  [Service]
  Type=oneshot
  User=www-data
  WorkingDirectory=/var/www/dienstplan
  ExecStart=/usr/bin/php /var/www/dienstplan/bin/console app:mail:process-outbox --env=prod --no-interaction
  ```
- `/etc/systemd/system/dienstplan-mail-outbox.timer`:

  ```ini
  [Unit]
  Description=Run Dienstplan Mail-Outbox every 2 minutes

  [Timer]
  OnBootSec=1min
  OnUnitActiveSec=2min
  Unit=dienstplan-mail-outbox.service

  [Install]
  WantedBy=timers.target
  ```
- Aktivieren mit `systemctl daemon-reload` und `systemctl enable --now dienstplan-mail-outbox.timer`.

### 2.4 Sicheres `APP_CRON_TOKEN` erzeugen

Ein starkes Token mit 64 Hex-Zeichen (256 Bit Entropie) kannst du lokal oder auf dem Server erzeugen:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Das Ergebnis wird **ausschliesslich** in `.env.prod.local` auf dem Server eingetragen (`APP_CRON_TOKEN=<64-hex-zeichen>`) und niemals ins Git-Repository committet.

---

## 3. Versand-Limits, Prioritaeten & Spam-Schutz-Guide (Praxis)

### 3.1 Prioritaeten, Versand-Limits & Retry-Verhalten der `mail_outbox`

Jede ausgehende E-Mail (ausgenommen synchrone Test-Mails) wird zuerst in die Datenbank-Warteschlange `mail_outbox` geschrieben und nach **drei Prioritaetsstufen** abgearbeitet (`MailOutboxPriority`):

| Prioritaet | Wert  | Typische E-Mails                                                                                             | Besonderheit                                                                                                                                               |
| :--------- | :---- | :----------------------------------------------------------------------------------------------------------- | :--------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **High**   | `100` | Passwort-Reset (`/forgot-password`), Double-Opt-In-Bestaetigung (`/account/security`)                        | Werden **immer zuerst** versendet; nach erfolgreichem Versand werden `body_text` und `body_html` sofort geleert (Einmal-Links verbleiben nicht in der DB). |
| **Normal** | `50`  | Einzelbenachrichtigungen (Diensttausch, Zeitanpassung, Antrags-Entscheidungen, eigene Dienstplanaenderungen) | Normale Warteschlange nach Erstellungszeitpunkt (`created_at`).                                                                                            |
| **Low**    | `10`  | Sammel-Mails bei Dienstplan-Freigabe (`SchedulePublished`)                                                   | Werden gezielt gedrosselt, damit grosse Freigabewellen keine Sicherheits-Mails blockieren.                                                                 |

**Konfigurierbare Versand-Limits je Mail-Konfiguration (Standardwerte):**

- **`rate_limit_per_run`** (Standard **`20`**, Bereich `1..500`): Maximale Anzahl E-Mails pro einzelnem Cron-Aufruf. Schuetzt auf Shared Webhosting zuverlaessig vor PHP-/HTTP-Timeouts.
- **`rate_limit_per_hour`** (Standard **`60`**, Bereich `0..100000`, `0` = unbegrenzt): Rollierendes 60-Minuten-Fenster je Postfach.
- **`rate_limit_per_day`** (Standard **`300`**, Bereich `0..500000`, `0` = unbegrenzt; muss mindestens so gross wie das Stundenlimit sein, sofern beide `> 0`): Rollierendes 24-Stunden-Fenster je Postfach.

Erreicht ein Postfach eines dieser Limits, bleiben die uebrigen E-Mails sicher im Status `pending` in `mail_outbox` und werden im naechsten Cron-Lauf automatisch fortgesetzt.

**Automatische Wiederholung (Retry / exponentielles Backoff):**

- Bei **temporaeren Fehlern** (z. B. SMTP `421`, `450`, `451`, `452` oder HTTP `429`, `500`, `502`, `503`, `504`) plant die Outbox bis zu **`5` Versuche** (`max_attempts = 5`) mit wachsendem Abstand ein:
  - nach Versuch 1: **`+2 Minuten`** (`120 s`)
  - nach Versuch 2: **`+10 Minuten`** (`600 s`)
  - nach Versuch 3: **`+30 Minuten`** (`1800 s`)
  - nach Versuch 4: **`+2 Stunden`** (`7200 s`)
- Bei **permanenten Fehlern** (z. B. SMTP `550`, `551`, `553`, `554` fuer nicht existierende Postfaecher oder Policy-Sperren, sowie HTTP `400`, `401`, `403`, `404`, `422` fuer falsche API-Keys) bricht die Outbox sofort mit Status `failed` ab.
- Alle Fehlermeldungen in `last_error` werden vor dem Speichern durch `SecretSanitizer` automatisch von Passwoertern, API-Keys, Bearer-Tokens und Reset-/Confirm-URL-Tokens bereinigt.

### 3.2 Software-seitiger Spam-Schutz (bereits fest eingebaut)

Die Anwendung sorgt technisch automatisch fuer hohe Zustellbarkeit:

- **Echtes `From`-Alignment:** Der konfigurierte `From`-Absender sollte stets zur Domain des authentifizierten Postfachs passen (z. B. `dienstplan@kita-sonnenblume.de`).
- **Sauberes `Reply-To`:** Wenn ueber ein zentrales Postfach wie `noreply@traeger-beispiel.de` versendet wird, koennen Rueckfragen ueber das optionale Feld **Antwort-Adresse (Reply-To)** direkt an die Einrichtung (`leitung@kita-sonnenblume.de`) geleitet werden, ohne die `From`-Domain zu brechen.
- **Reiner 1-zu-1-Versand ohne Massen-BCC:** `OutboundEmailMessage` erlaubt technisch ausschliesslich eine einzelne Empfaengerin pro E-Mail (kein `Cc`, kein `Bcc`, keine Adresslisten). Das schuetzt sowohl den Datenschutz als auch die Absender-Reputation.
- **Multipart (`text/plain` + `text/html`):** Jede E-Mail enthaelt sauber formatierten Reintext und bereinigtes HTML (`HtmlEmailSanitizer`).
- **Fiktive Adressen ueberspringen:** `FictionalEmailGuard` und das Flag `is_fictional_email` verhindern jeden unnoetigen Bounce durch interne Login-Adressen (z. B. `1234@jus.de` oder `.local`), was die Reputation deines Mailservers aktiv schuetzt.
- **Gedaempfte Versandwellen:** Ueber die Outbox-Rate-Limits werden Dienstplan-Freigaben an 50+ Mitarbeitende sanft gestreckt statt auf einen Schlag verschickt.

### 3.3 DNS-Grundlagen verstaendlich erklaert: SPF, DKIM & DMARC

Grosse Mail-Anbieter (Gmail, Outlook, GMX, Web.de, T-Online) stufen E-Mails heute fast automatisch als Spam ein oder lehnen sie komplett ab, wenn drei kurze DNS-Texteintraege (`TXT`) bei deiner Domain fehlen:

1. **SPF (Sender Policy Framework) - "Wer darf fuer meine Domain senden?"**
   - Ein `TXT`-Eintrag auf deiner Hauptdomain (z. B. `kita-beispiel.de`), der auflistet, welche Mailserver (IPs oder Anbieter-Domains) E-Mails mit `@kita-beispiel.de` verschicken duerfen.
   - Beispiel: `v=spf1 include:_spf.perfora.net ~all` (IONOS) - **Wichtig:** Pro Domain darf es immer nur **genau einen** `v=spf1 ...`-Eintrag geben! Nutzt du mehrere Dienste (z. B. IONOS + Brevo), werden beide mit `include:...` im **selben** Eintrag kombiniert.
2. **DKIM (DomainKeys Identified Mail) - "Digitale Unterschrift"**
   - Dein Mail-Anbieter signiert jede ausgehende E-Mail kryptografisch; der oeffentliche Schluessel liegt als `TXT`- oder `CNAME`-Eintrag in deinem DNS (z. B. `selector._domainkey.kita-beispiel.de`).
   - Empfaenger pruefen so, dass die E-Mail unterwegs nicht veraendert wurde und wirklich von deiner Domain stammt.
3. **DMARC (Domain-based Message Authentication, Reporting & Conformance) - "Was tun bei Faelschung?"**
   - Ein `TXT`-Eintrag unter `_dmarc.kita-beispiel.de`, der festlegt, was Empfaenger tun sollen, wenn SPF und DKIM fehlschlagen.
   - Zum sicheren Einstieg (Monitoring ohne Risiko blockierter Mails):
     `v=DMARC1; p=none; rua=mailto:postmaster@kita-beispiel.de`
   - Nach erfolgreicher Pruefung in den Berichten kann spaeter auf `p=quarantine` (Spam-Ordner) oder `p=reject` (ablehnen) verschaerft werden.

**Checkliste fuer Administratoren:**

- Nutze ein echtes Postfach deiner eigenen Domain als **`From`**.
- Pruefe SPF, DKIM und DMARC in der DNS-Verwaltung deines Domain-Anbieters.
- Teste nach Aenderungen einmalig mit dem Button **"Test-Mail senden"** an eine externe Adresse (z. B. Gmail oder GMX) und pruefe dort im Header ("Original anzeigen"), ob `SPF: PASS`, `DKIM: PASS` und `DMARC: PASS` stehen.

---

### 3.4 Praxis-Anleitungen fuer alle 5 Mail-Anbieter

#### 1. IONOS Mail

- **Treiber in der App:** `SMTP (Benutzername & Passwort)`
- **SMTP-Einstellungen:**
  - Host: `smtp.ionos.de`
  - Port: `587` mit Verschluesselung **`STARTTLS` (`tls`)** _(alternativ Port `465` mit `ssl`)_
  - Benutzername: vollstaendige IONOS-E-Mail-Adresse (z. B. `dienstplan@kita-beispiel.de`)
  - Passwort: Postfach-Passwort
- **`From`-Regel:** Die Absender-E-Mail (`From`) muss exakt zum authentifizierten IONOS-Postfach (oder einer verifizierten Alias-Adresse desselben Postfachs) passen. Fuer Antworten an die Leitung `Reply-To` nutzen.
- **Empfohlene Outbox-Limits:** IONOS begrenzt den Versand je nach Tarif (typischerweise ca. 500 E-Mails/Stunde bzw. 200-500/Tag bei Basis-Tarifen). Sicherer Richtwert in der App: `per_run: 15-20`, `per_hour: 60-100`, `per_day: 250-400`.
- **DNS / Spam-Schutz:** Im IONOS-Kundencenter unter _Domains & SSL -> DNS_ sicherstellen, dass der IONOS-SPF-Eintrag (`include:_spf-eu.ionos.com` bzw. laut IONOS-Vorgabe fuer deinen Tarif) sowie DKIM aktiviert sind, und einen `_dmarc`-`TXT`-Eintrag anlegen (`v=DMARC1; p=none; ...`).

#### 2. Strato Mail

- **Treiber in der App:** `SMTP (Benutzername & Passwort)`
- **SMTP-Einstellungen:**
  - Host: `smtp.strato.de`
  - Port: `465` mit Verschluesselung **`SMTPS / implizites TLS` (`ssl`)** _(oder Port `587` mit `STARTTLS` (`tls`))_
  - Benutzername: vollstaendige Strato-E-Mail-Adresse
  - Passwort: Postfach-Passwort
- **Strenge `From`-Regel:** Strato verlangt strikt, dass die Absender-Adresse (`From`) **exakt** dem angemeldeten Strato-Postfach entspricht. Abweichende Adressen werden direkt mit einem SMTP-Fehler abgewiesen (`550`/`553`). Rueckfragen daher ausschliesslich ueber **`Reply-To`** umleiten.
- **Empfohlene Outbox-Limits:** Strato drosselt auffaellige Versandspitzen spuerbar. Sicherer Richtwert: `per_run: 15`, `per_hour: 60`, `per_day: 250-300`.
- **DNS / Spam-Schutz:** Im Strato-Kundencenter unter _E-Mail -> Einstellungen_ bzw. _Domain-Verwaltung -> DNS_ SPF (`include:_spf.strato.com` bzw. aktuellen Strato-Hinweis pruefen), DKIM-Signierung und `_dmarc` (`p=none` zum Start) aktivieren.

#### 3. Google Mail / Google Workspace

- **Treiber in der App:**
  - **Empfohlen fuer Google Workspace:** `SMTP mit OAuth2 (XOAUTH2)` mit Token-URL `https://oauth2.googleapis.com/token`, Host `smtp.gmail.com`, Port `587` (`tls`).
  - **Einfache Alternative (mit aktiver 2-Faktor-Authentifizierung):** `SMTP (Benutzername & Passwort)` mit Host `smtp.gmail.com`, Port `587` (`tls`) und einem dedizierten **Google-App-Passwort** (das normale Kontopasswort funktioniert nicht).
- **Wichtige Einschaenkung bei kostenlosen `@gmail.com`-Konten:** Private `@gmail.com`-Konten eignen sich **nicht** fuer den Organisations-/Massenversand (strenge Tageslimits ca. 500 Empfaenger/Tag, kein eigenes DKIM/DMARC fuer deine Einrichtung, hohes Sperrrisiko). Fuer den produktiven Betrieb sollte mindestens **Google Workspace mit eigener Domain** oder ein Transaktions-Anbieter (Brevo/Resend) genutzt werden.
- **Empfohlene Outbox-Limits:**
  - Google Workspace: offiziell bis zu 2.000 Mails/Tag (in Test-/Neukonten oft deutlich niedriger, z. B. 100-500/Tag). Sicherer Einstieg: `per_run: 15-20`, `per_hour: 60-100`, `per_day: 300-500`.
- **DNS / Spam-Schutz (Google Workspace):**
  - SPF: `v=spf1 include:_spf.google.com ~all`
  - DKIM: In der Google Admin-Konsole unter _Apps -> Google Workspace -> Gmail -> E-Mail authentifizieren_ Schluessel generieren, im DNS eintragen und **Authentifizierung starten**.
  - DMARC: `_dmarc.deine-domain.tld` als `TXT` mit `v=DMARC1; p=none; ...` hinterlegen (von Google fuer Massenversender ausdruecklich gefordert).

#### 4. Microsoft 365 / Exchange Online & lokaler Exchange Server

- **Exchange Online (Microsoft 365) - Microsoft Graph API dringend empfohlen:**
  - Microsoft deaktiviert klassisches **SMTP AUTH** (`Basic Auth`) in Exchange Online schrittweise vollstaendig.
  - Waehle in der App den Treiber **`Microsoft Graph API`** (keine SMTP-AUTH-Freigabe noetig):
    - **Azure / Entra Tenant-ID**, **OAuth2 Client-ID** und **OAuth2 Client-Secret** einer App-Registrierung mit Application-Berechtigung **`Mail.Send`** (Admin Consent erteilt; **Tipp:** in Exchange Online per RBAC for Applications auf das einzelne Versand-Postfach einschraenken!).
    - **From / Graph-Absenderpostfach:** echtes Microsoft-365-Postfach (oder Shared Mailbox mit passender Zuordnung); bei abweichender Darstellung `Reply-To` nutzen.
  - Alternativ (nur falls vom Tenant-Admin explizit erlaubt): `SMTP mit OAuth2 (XOAUTH2)` mit Host `smtp.office365.com`, Port `587` (`tls`) und Token-URL `https://login.microsoftonline.com/<tenant-id>/oauth2/v2.0/token`.
- **Lokaler Exchange Server (On-Premise):**
  - Treiber: `SMTP (Benutzername & Passwort)` gegen den internen/externen **Receive Connector** der Organisation (Port `587`, `STARTTLS`, Authentifizierung erforderlich - niemals offenes anonymes Relay ins Internet!).
  - Das Konto benoetigt zwingend **`Send-As`-Berechtigung** fuer die eingetragene `From`-Adresse; die IP des Webservers muss ggf. im Receive Connector bzw. in der Firewall freigegeben sein.
  - Beachte: Bei reinen internen Hostnamen oder privaten IP-Adressen fuer OAuth2-Endpunkte blockiert die SSRF-Pruefung der App aus Sicherheitsgruenden `http://` und private IPs.
- **Throttling-Grenze (30 Mails/Minute) & Outbox-Limits:**
  - Microsoft 365 drosselt insbesondere SMTP-Versand standardmaessig auf **30 Nachrichten pro Minute**.
  - Setze die Outbox-Limits passend: z. B. **`per_run: 20`** (bei 60s-Cron sicher unter 30/Min.), `per_hour: 120-300`, `per_day: 500-1000`.
- **DNS / Spam-Schutz (Microsoft 365):**
  - SPF: `v=spf1 include:spf.protection.outlook.com -all` (bzw. `~all` waehrend der Einfuehrung)
  - DKIM: Im Microsoft 365 Defender Portal unter _E-Mail-Authentifizierungseinstellungen -> DKIM_ die beiden `CNAME`-Eintraege (`selector1._domainkey`, `selector2._domainkey`) im DNS anlegen und DKIM fuer die Domain aktivieren.
  - DMARC: `_dmarc.deine-domain.tld` als `TXT` anlegen.

#### 5. Transaktions-Mail-Anbieter (Brevo / Resend) - Empfohlen fuer hohe Zuverlaessigkeit

Fuer Traeger mit mehreren Einrichtungen, regelmaessigen Dienstplan-Freigaben oder strengen Webhosting-SMTP-Limits sind spezialisierte Transaktions-Mail-Dienste per HTTPS-API die zuverlaessigste Loesung (keine SMTP-Port-Sperren beim Hoster, hervorragende IP-Reputation, kostenlose Einsteigertarife fuer kleine bis mittlere Mengen):

- **Brevo (ehem. Sendinblue):**
  - Treiber in der App: **`Brevo API`** (nur API-Key erforderlich; wird AES-256-GCM-verschluesselt gespeichert).
  - Absender-Domain im Brevo-Dashboard verifizieren (DKIM-/DMARC-`TXT`-Eintraege laut Brevo-Assistent im eigenen DNS hinterlegen; SPF nur kombinieren, falls du ueberhaupt einen Brevo-SPF-Include benoetigst).
  - Empfohlene Outbox-Limits (an deinen gebuchten Tarif anpassen): z. B. `per_run: 20-50`, `per_hour: 100-200`, `per_day: 250-300` (im kostenlosen Tarif typischerweise 300 Mails/Tag).
- **Resend:**
  - Treiber in der App: **`Resend API`** (nur API-Key erforderlich; auf eine einzelne verifizierte Absender-Domain beschraenken).
  - Absender-Domain im Resend-Dashboard anlegen und die angezeigten DNS-Eintraege (DKIM + Return-Path SPF/MX) sowie `_dmarc` hinterlegen.
  - Empfohlene Outbox-Limits: z. B. `per_run: 20-50`, `per_hour: 60-100`, `per_day: 90-100` (im kostenlosen Einstiegstarif typischerweise 100 Mails/Tag; bei bezahlten Tarifen entsprechend hoeher).

---

**Startseite:** [Dokumentations-Uebersicht](README.md) | **Administration:** [02 - Administration & E-Mail](benutzerhandbuch/02-admin-traeger-und-einrichtungen.md) | **Sicherheit:** [03 - Sicherheit & Verschluesselung](entwickler/03-sicherheit-authentifizierung-und-verschluesselung.md)
