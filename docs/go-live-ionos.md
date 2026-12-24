# Go-Live-, Sicherheits- & Backup-Checkliste (Shared Webhosting / VServer)

Diese Checkliste begleitet die produktive Inbetriebnahme und den laufenden Betrieb von "Dienstplan & Zeiterfassung" auf Shared Webhosting oder VServer (ohne SSH-Zwang, ohne Node.js oder Docker auf dem Server).

---

## 1. Hosting-Voraussetzungen

Pruefe vor dem ersten Deployment im Kundenpanel deines Hosters:

- **PHP-Version:** PHP `8.3` fuer die Ziel-Domain aktivieren (entspricht `config.platform.php: 8.3.0`).
- **Document Root:** Domain-Zielverzeichnis zwingend auf den Unterordner `public/` legen (niemals auf das Projekt-Root!).
- **SSL/TLS-Zertifikat:** Kostenloses SSL/TLS-Zertifikat (z. B. Let's Encrypt) aktivieren. Fuer erzwungene HTTPS-Weiterleitung optional den vorbereiteten Block in `public/.htaccess` einkommentieren.
- **Datenbank:** MariaDB `10.11+` (oder kompatible MySQL-Version) im Hosting-Panel anlegen und Host, Datenbankname, Benutzer sowie Passwort notieren.
- **Benoetigte PHP-Extensions:** `pdo_mysql`, `zip`, `openssl`, `mbstring`, `intl`, `ctype`, `iconv`.
- **Log-Hygiene:** In `prod` schreibt Monolog automatisch ueber `rotating_file` nach `var/log/` (max. 14 Tagesdateien fuer Fehler ab Level `error` unter Ausschluss von `404`/`405`, max. 7 fuer `deprecation`), sodass der Shared-Hosting-Speicher nicht volllaeuft.

---

## 2. Sichere `.env.prod.local` Vorlage & Schluesselverwaltung

Lege `.env.prod.local` per FTPS/SFTP direkt im Projekt-Root auf dem Produktivserver ab (Vorlage: `.env.prod.local.example`). Diese Datei wird niemals in Git eingecheckt und durch `.github/workflows/release.yml` beim Deployment nicht ueberschrieben oder geloescht.

```dotenv
APP_ENV=prod
APP_DEBUG=0

# Verbindliche Anwendungs-Zeitzone fuer Dienstplaene, Live-Stempeluhr, Kiosk und Audit-Log
APP_TIMEZONE=Europe/Berlin

# 32-Zeichen-Hex-Secret: php -r "echo bin2hex(random_bytes(16));"
APP_SECRET=HIER_32_ZEICHEN_HEX_SECRET_EINTRAGEN

# 64-Zeichen-Hex-Schluessel (AES-256-GCM fuer TOTP-Secrets): php -r "echo bin2hex(random_bytes(32));"
APP_ENCRYPTION_KEY=HIER_64_ZEICHEN_HEX_SCHLUESSEL_EINTRAGEN
APP_ENCRYPTION_KEY_PREVIOUS=

# Nur fuer die einmalige Browser-Ersteinrichtung (/setup) setzen und danach entfernen:
APP_SETUP_TOKEN=HIER_MINDESTENS_16_ZEICHEN_EINMAL_TOKEN_EINTRAGEN

# Optional fuer automatische Post-Deploy-Migrationen (/deploy/migrate) und Browser-Fallback (/deploy):
# Mindestens 32 Zeichen: php -r "echo bin2hex(random_bytes(32));" (leer = 404 deaktiviert)
APP_DEPLOY_TOKEN=HIER_MINDESTENS_32_ZEICHEN_HEX_DEPLOY_TOKEN_EINTRAGEN

# Dediziertes Secret fuer geplante Cron-Endpunkte (POST /cron/account-retention via cron-job.org):
# Mindestens 32 Zeichen: php -r "echo bin2hex(random_bytes(32));" (leer = 503 deaktiviert)
# NIEMALS identisch mit APP_SECRET oder APP_DEPLOY_TOKEN!
APP_CRON_TOKEN=HIER_EIGENES_MINDESTENS_32_ZEICHEN_HEX_CRON_TOKEN_EINTRAGEN

# Produktive Domain, Reverse-Proxy-Vertrauen und WebAuthn-Passkeys
DEFAULT_URI=https://deine-domain.de
TRUSTED_PROXIES=REMOTE_ADDR
WEBAUTHN_RP_ID=deine-domain.de

# Automatische Abmeldung nach Inaktivitaet auf geteilten Kita-PCs (Sekunden; 7200 = 2 Stunden; 0 deaktiviert)
APP_SESSION_IDLE_TIMEOUT=7200

# Produktive MariaDB-Verbindung (Sonderzeichen im Passwort URL-enkodieren!)
DATABASE_URL="mysql://DB_BENUTZER:DB_PASSWORT@DB_HOST:3306/DB_NAME?serverVersion=10.11.2-MariaDB&charset=utf8mb4"
```

Wichtige Hinweise zu den Variablen:

- **`APP_TIMEZONE=Europe/Berlin`:** Setzt beim Booten des Symfony-Kernels verbindlich `date_default_timezone_set()` sowie `SystemClock` auf `Europe/Berlin`, sodass Dienstplaene, Live-Stempeluhr, Kiosk und Audit-Log auch dann exakt in deutscher Ortszeit arbeiten, wenn die Standard-`php.ini` auf `UTC` steht.
- **`TRUSTED_PROXIES=REMOTE_ADDR`:** Ermoeglicht korrekte HTTPS-Erkennung hinter dem Reverse-Proxy des Hosters, sodass `Strict-Transport-Security`, `cookie_secure: auto` und WebAuthn-Passkey-Origins (`https://...`) zuverlaessig funktionieren.
- **`WEBAUTHN_RP_ID`:** Muss exakt zur produktiven Domain ohne Protokoll passen (z. B. `deine-domain.de`).
- **`APP_ENCRYPTION_KEY`:** Verschluesselt TOTP-Secrets, Mail-Zugangsdaten und gespeicherte Traeger-/Einrichtungs-Export-ZIP-Passwoerter in der Datenbank (AES-256-GCM). Schluessel sicher im Passwortmanager der Organisation ablegen; Aenderungen im laufenden Betrieb nur ueber `/admin/system` (Schluesselrotation mit `APP_ENCRYPTION_KEY_PREVIOUS`).

---

## 3. GitHub Actions Deployment & automatische Migration

In `.github/workflows/release.yml` werden alle Qualitaetspruefungen, Vite-Production-Assets (`public/build/`) und `vendor/` (`--no-dev --optimize-autoloader --classmap-authoritative`) vollstaendig in GitHub Actions gebaut und per FTPS auf den Zielserver uebertragen.

Hinterlege in GitHub unter **Settings -> Secrets and variables -> Actions**:

- **Pflicht-Secrets fuer FTPS-Upload:**
  - `FTP_SERVER`: FTPS-Host aus dem Hosting-Panel
  - `FTP_USERNAME`: FTPS-Benutzername
  - `FTP_PASSWORD`: FTPS-Passwort
  - `SERVER_DIR`: Zielpfad auf dem Server (mit abschliessendem `/`, z. B. `/dienstplan/`)
- **Optionale Secrets fuer automatische Post-Deploy-Migration:**
  - `DEPLOY_MIGRATE_URL`: `https://deine-domain.de/deploy/migrate`
  - `DEPLOY_TOKEN`: Exakt derselbe Wert wie `APP_DEPLOY_TOKEN` in `.env.prod.local`
- **Manueller Browser-Fallback (`/deploy`):**
  - Falls automatische Migrationen nicht genutzt werden oder eine Migration an `app_user` den regulaeren Login blockiert, kann `/deploy` direkt im Browser mit `APP_DEPLOY_TOKEN` aufgerufen werden (Status-Vorschau, Migrationen ausfuehren, App-Cache leeren).

---

## 4. Erstinbetriebnahme (`/setup` & Pflicht-MFA)

1. Stelle sicher, dass `.env.prod.local` mit `APP_SETUP_TOKEN` (mind. 16 Zeichen) auf dem Server liegt und das erste Release ausgerollt wurde.
2. Oeffne `https://deine-domain.de/setup` im Browser.
3. **Schritt 1:** Gib `APP_SETUP_TOKEN` ein und klicke auf **"Datenbank-Tabellen anlegen / Migrationen ausfuehren"**.
4. **Schritt 2:** Lege das erste Superadmin-Konto an (starkes Passwort mit mindestens 12 Zeichen). Unmittelbar danach sperrt sich `/setup` dauerhaft selbst (`HTTP 404 Not Found`).
5. **Token entfernen:** Loesche die Zeile `APP_SETUP_TOKEN=...` sofort per FTPS aus `.env.prod.local`.
6. **Pflicht-MFA einrichten:** Melde dich unter `/login` an. Du wirst automatisch auf `/account/security` weitergeleitet.
   - Richte eine Authenticator-App (TOTP) ein und sichere alle 8 Einmal-Wiederherstellungscodes offline (z. B. Tresor/Passwortmanager).
   - Registriere zusaetzlich mindestens einen WebAuthn-Passkey (z. B. Windows Hello, Touch ID oder Sicherheitsschluessel).
   - Wiederhole die Pflicht-MFA-Einrichtung fuer jedes weitere `ROLE_ADMIN`- oder `ROLE_SUPER_ADMIN`-Konto.

---

## 5. Sicherheits- & Datenschutz-Check nach dem Go-Live

Pruefe unmittelbar nach der Inbetriebnahme folgende Punkte:

- [ ] **HTTPS aktiv:** Aufruf von `http://deine-domain.de` leitet auf `https://deine-domain.de` weiter; Zertifikat gueltig.
- [ ] **HTTP-Security- & CSP-Header pruefen** (Browser DevTools -> Netzwerk -> Antwort-Header auf `/login`):
  - `Content-Security-Policy` aktiv mit `script-src 'self'`, `style-src 'self'`, `object-src 'none'`, `frame-ancestors 'none'`, `upgrade-insecure-requests` (kein `'unsafe-inline'`).
  - `Strict-Transport-Security: max-age=31536000; includeSubDomains` vorhanden.
  - `X-Content-Type-Options: nosniff`, `X-Frame-Options: DENY`, `Referrer-Policy: strict-origin-when-cross-origin`, `Permissions-Policy` vorhanden.
- [ ] **Datenschutz-Cache pruefen** (eingeloggt auf `/facilities` oder Dashboard):
  - `Cache-Control` enthaelt `no-store` und `private`, `Pragma: no-cache` gesetzt (kein Zurueck-Button-Cache auf geteilten Kita-PCs).
- [ ] **Dotfiles & Verzeichnisse geschuetzt:**
  - Aufrufe wie `/.env`, `/.env.prod.local`, `/.git/config` liefern `HTTP 403` oder `404` (niemals Dateiinhalt).
  - `/setup` liefert nach Abschluss `HTTP 404 Not Found`.
- [ ] **Passkey- & MFA-Test:** Passkey-Login auf `/login` sowie Anmeldung mit Passwort + TOTP funktionieren ohne Fehler.
- [ ] **Step-Up-Pruefung unter `/admin/system`:** Superadmin-Wartungsbereich oeffnen und pruefen, dass ausfuehrende Aktionen eine frische Step-Up-Bestaetigung verlangen und im `/admin/audit-log` protokolliert werden.
- [ ] **Rechtliche Angaben unter `/admin/legal` ausgefuellt:** Reale Betreiberdaten, Kontakt, Hosting-/AVV-Details und ggf. Datenschutzbeauftragter eingetragen und auf `/impressum` sowie `/datenschutz` (auch ausgeloggt und im Kiosk) geprueft.
- [ ] **Brute-Force-Schutz aktiv:** Anmelde-, Kiosk-Passwort-, Kiosk-PIN-, MFA- und Passwort-Reset-Endpunkte sind ueber den Cache-basierten Rate-Limiter geschuetzt (max. 5 Fehlversuche pro 15 Minuten pro Konto/IP bzw. MFA-Nutzer/IP sowie IP-Obergrenze von 20 Fehlversuchen pro 15 Minuten) und protokollieren Sperrungen im `/admin/audit-log`.
- [ ] **Idle-Timeout-Verhalten:** Session-Cookie hat `HttpOnly`, `Secure` (ueber HTTPS) und `SameSite=Lax`; Inaktivitaets-Ablauf (`APP_SESSION_IDLE_TIMEOUT`) ist auf den gewuenschten Wert (Standard `7200` Sekunden) eingestellt.

---

## 6. Backup- & Wiederherstellungs-Plan

Ein verlaesslicher Betrieb mit realen Personal- und Arbeitszeitdaten erfordert klare Backup-Routinen:

1. **Regelmaessige Server-/Hoster-Datenbank-Backups (Primaere Wiederherstellungssicherung):**
   - **Shared Webhosting:** Im Kundenpanel des Hosters die automatischen taeglichen Datenbanksicherungen (MariaDB-Snapshots) pruefen und zusaetzlich vor jedem groesseren Release einen manuellen SQL-Dump (z. B. ueber phpMyAdmin / Hosting-Backup) verschluesselt ausserhalb des Webservers ablegen.
   - **VPS / Managed Server (mit SSH-Zugang):** Automatisierten taeglichen `mysqldump --single-transaction --routines --triggers` per Cron-Job einrichten, den Dump unmittelbar vor der Ablage symmetrisch/asymmetrisch verschluesseln (z. B. `age` oder `gpg`) und nach dem 3-2-1-Prinzip als verschluesseltes Offsite-Backup (z. B. S3/Object Storage oder zweiter Backup-Server mit Aufbewahrungsrotation) sichern.
   - Einmal pro Quartal eine Test-Wiederherstellung in einer separaten Testdatenbank verifizieren.
2. **Sichere Aufbewahrung von `APP_ENCRYPTION_KEY` & `.env.prod.local`:**
   - Bewahre `APP_ENCRYPTION_KEY` und `APP_SECRET` getrennt vom Datenbank-Backup in einem gesicherten Passwortmanager auf.
   - Ohne `APP_ENCRYPTION_KEY` koennen verschluesselte TOTP-Secrets, Mail-Zugangsdaten und hinterlegte Export-ZIP-Passwoerter nach einer Wiederherstellung nicht entschluesselt werden (in diesem Fall waere ein Reset ueber `/admin/system` bzw. eine Neukonfiguration notwendig).
3. **Ergaenzende AES-256-ZIP-Datenexporte auf Einrichtungsebene (`/facilities/{facilityId}/export`):**
   - Zusaetzlich zum vollstaendigen Datenbank-Backup koennen berechtigte Rollen (standardmaessig Superadmin, Admin und Traeger; optional delegierte Leitungen mit `facility.export_data`) jederzeit passwortgeschuetzte **AES-256-ZIP-Exporte** (Gesamtpaket Einrichtung, Einzelmitarbeiter-DSGVO-Auskunft Art. 15/20 mit Einmal-Passwort-Zwang, Jahreszusammenfassungen) herunterladen.
   - Traeger koennen unter `/carriers/{id}/export-password` ein zentrales Standard-Export-Passwort (mind. 12 Zeichen) hinterlegen; einzelne Einrichtungen koennen dieses unter `/facilities/{id}/settings` optional ueberschreiben. Ohne hinterlegtes Passwort erzwingt die Anwendung Fail-Closed ein Einmal-Passwort.
   - Wichtig: Diese ZIP-Exporte dienen der fachlichen Archivierung, Pruefung und DSGVO-Auskunft und enthalten bewusst **keine** Zugangsdaten/Secrets (Passwort-Hashes, MFA, Passkeys, Mail-Keys) - fuer ein vollstaendiges Disaster-Recovery bleibt das regelmaessige MariaDB-Backup (Punkt 1) massgeblich.
4. **Wiederherstellung im Notfall:**
   - Code-Stand ueber das letzte bekannte GitHub-Release neu ausrollen (`workflow_dispatch` in `release.yml`).
   - MariaDB-Backup einspielen und `.env.prod.local` (inkl. passendem `APP_ENCRYPTION_KEY`) pruefen.
   - Bei Verdacht auf Serverkompromittierung in `/admin/system` den Notfall-Breach-Reset ausfuehren und anschliessend `APP_SECRET`, `APP_ENCRYPTION_KEY`, `APP_DEPLOY_TOKEN`, `APP_CRON_TOKEN` sowie das Datenbankpasswort rotieren.

---

## 7. Automatische Konten-Aufbewahrung per Cron-Job (`cron-job.org`)

Die Finalisierung abgelaufener Austrittsdaten (`access_end_date`) und die DSGVO-konforme Anonymisierung nach Ablauf der 8-10-jaehrigen Aufbewahrungsfrist laufen bewusst **nicht** waehrend regulaerer Benutzer-Logins, sondern ueber den dedizierten, header-authentifizierten Endpunkt `POST /cron/account-retention`.

### Schritt-fuer-Schritt-Einrichtung auf Shared Webhosting / VServer + `cron-job.org`

1. **Eigenes Cron-Token erzeugen:**

   ```text
   php -r "echo bin2hex(random_bytes(32));"
   ```

   Verwende zwingend ein **eigenstaendiges** 64-Zeichen-Token (mindestens 32 Zeichen; niemals `APP_SECRET` oder `APP_DEPLOY_TOKEN` wiederverwenden).
2. **In `.env.prod.local` auf dem Produktivserver hinterlegen:**
   Trage das Token per FTPS/SFTP in `.env.prod.local` ein:

   ```dotenv
   APP_CRON_TOKEN=<DEIN_64_ZEICHEN_CRON_TOKEN>
   ```

   Leere anschliessend einmalig den App-Cache ueber `/admin/system` (oder `POST /deploy/migrate`) und pruefe auf `/admin/system`, dass die Karte **"5. Konten-Aufbewahrung & Cron-Status"** das gruene Badge **`APP_CRON_TOKEN aktiv`** anzeigt.
3. **Taeglichen Job auf `cron-job.org` anlegen:**
   - **Titel:** `Dienstplan - Konten-Aufbewahrung`
   - **URL:** `https://deine-domain.de/cron/account-retention`
   - **Zeitplan:** Taeglich einmal nachts (z. B. `02:15 Uhr`, Zeitzone `Europe/Berlin`)
   - **Request-Methode (Erweitert / Advanced):** `POST`
   - **Custom HTTP Header:**
     - Name: `Authorization`
     - Wert: `Bearer <DEIN_64_ZEICHEN_CRON_TOKEN>`
     - _(Alternative: Header `X-Cron-Token` mit `<DEIN_64_ZEICHEN_CRON_TOKEN>`)_
   - **Wichtig:** Uebergib das Token **niemals** als URL-Parameter (`?token=...`) - Query-String-Tokens werden serverseitig ignoriert und mit `HTTP 401` abgelehnt, damit Secrets nicht in Webserver-Access-Logs landen.
4. **Gefahrlosen Einrichtungstest (`dry_run=1`) durchfuehren:**
   - Teste den Job zunaechst einmalig gegen `https://deine-domain.de/cron/account-retention?dry_run=1` (oder mit Header `X-Cron-Dry-Run: 1`).
   - Erwartete Antwort: `HTTP 200 OK` mit JSON (`Cache-Control: no-store, private`):

     ```json
     {"status":"ok","dryRun":true,"evaluatedDate":"2026-12-31","lockedCount":0,"anonymizedCount":0,"alreadyProcessedCount":0}
     ```
   - Entferne anschliessend `?dry_run=1` bzw. `X-Cron-Dry-Run`, sodass der taegliche Lauf produktiv arbeitet.
5. **Alternative mit SSH-Zugang (falls vorhanden):**

   ```text
   15 2 * * * /usr/bin/php8.3 /pfad/zum/projekt/bin/console app:identity:process-retention --env=prod --no-interaction
   ```

   Zusaetzlich kann ein Superadmin die Pruefung jederzeit manuell ueber `/admin/system` ausloesen.
