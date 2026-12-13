# Installation, Datenbank-Setup & Erster Superadmin

Diese Anleitung beschreibt die Ersteinrichtung und laufende Wartung von "Dienstplan & Zeiterfassung" fuer zwei Betriebsarten:

1. **Mit Konsole / CLI** (lokale Entwicklung unter XAMPP oder Server mit SSH-Zugang)
2. **Ohne Konsole / CLI** (Shared Hosting wie IONOS oder Free-Hoster, rein per FTP + Browser)

---

## 1. Voraussetzungen & Umgebungsdatei (.env)

### Lokale Entwicklung (`.env.local`)

Die Datei `.env.local` wird nicht in Git eingecheckt. Beispiel fuer XAMPP/MariaDB:

```dotenv
APP_ENV=dev
APP_DEBUG=1
DEFAULT_URI=[https://dienstplan-und-zeiterfassung.local](https://dienstplan-und-zeiterfassung.local)
DATABASE_URL="mysql://root:@127.0.0.1:3306/dienstplan_zeiterfassung?serverVersion=10.4.32-MariaDB&charset=utf8mb4"

```

### Produktion auf IONOS / Shared Hosting (`.env.prod.local`)

Lege die Datei `.env.prod.local` per FTP im Projekt-Root ab (Vorlage: `.env.prod.local.example`, niemals in Git einchecken):

```dotenv
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=HIER_32_ZEICHEN_HEX_SECRET_EINTRAGEN
APP_ENCRYPTION_KEY=HIER_64_ZEICHEN_HEX_SCHLUESSEL_EINTRAGEN
DEFAULT_URI=[https://deine-domain.de](https://deine-domain.de)
DATABASE_URL="mysql://DB_USER:DB_PASSWORT@DB_HOST:3306/DB_NAME?serverVersion=10.11.2-MariaDB&charset=utf8mb4"

# Nur fuer die Ersteinrichtung im Browser (danach wieder entfernen!):
APP_SETUP_TOKEN=HIER_MINDESTENS_16_ZEICHEN_EINMAL_TOKEN_EINTRAGEN

# Optional fuer automatische Post-Deploy-Migrationen (/deploy/migrate) und Browser-Fallback (/deploy):
# Leer lassen, um beide Endpunkte vollstaendig zu deaktivieren (HTTP 404).
APP_DEPLOY_TOKEN=HIER_MINDESTENS_32_ZEICHEN_HEX_DEPLOY_TOKEN_EINTRAGEN

```

Hinweise zu den Schluesseln:

- **Zufaellige Schluessel erzeugen** (lokal mit PHP oder einem Passwortmanager):
- `APP_SECRET`: `php -r "echo bin2hex(random_bytes(16));"`
- `APP_ENCRYPTION_KEY`: `php -r "echo bin2hex(random_bytes(32));"`
- `APP_SETUP_TOKEN`: beliebige zufaellige Zeichenfolge mit mindestens 16 Zeichen
- `APP_DEPLOY_TOKEN`: `php -r "echo bin2hex(random_bytes(32));"` (mindestens 32 Zeichen in `prod`, optional)

- Sonderzeichen im DB-Passwort (`@`, `#`, `/`, `?`, `%`) muessen in `DATABASE_URL` URL-enkodiert werden.
- `APP_ENCRYPTION_KEY` verschluesselt TOTP-Secrets in der Datenbank (AES-256-GCM). Aendere ihn im laufenden Betrieb nur ueber den vorgesehenen Rotationsprozess (siehe Abschnitt 4).

---

## 2. Variante A: Einrichtung MIT Konsole / CLI (Lokal / SSH)

Stelle sicher, dass der Datenbankserver (z. B. XAMPP MariaDB) laeuft, und fuehre im Projektverzeichnis nacheinander aus:

1. **Datenbank erstellen** (falls sie noch nicht existiert):
```bash
php bin/console doctrine:database:create --if-not-exists

```

2. **Alle Tabellen ueber Migrationen anlegen:**
```bash
php bin/console doctrine:migrations:migrate

```

(Bestaetige die Sicherheitsabfrage mit `yes`.)
3. **Ersten Superadmin anlegen:**

```bash
php bin/console app:user:create-superadmin

```

(Syntax-Hilfe bei Bedarf ueber `php bin/console app:user:create-superadmin --help`.)
4. **Erster Login & Pflicht-MFA:**

- Oeffne `/login` im Browser und melde dich mit den soeben vergebenen Zugangsdaten an.
- Fuer `ROLE_SUPER_ADMIN` (und `ROLE_ADMIN`) gilt MFA-Pflicht: Du wirst automatisch auf `/account/security` geleitet.
- Richte dort deine Authenticator-App (TOTP, inkl. Speichern der 8 Wiederherstellungscodes) und/oder einen Passkey ein. Danach sind alle Bereiche freigeschaltet.

---

## 3. Variante B: Einrichtung OHNE Konsole / CLI (IONOS / Free-Hoster via FTP + Browser)

1. **Leere Datenbank anlegen:**

- Erstelle im Kundenpanel deines Hosters (z. B. IONOS) eine neue MariaDB-/MySQL-Datenbank und notiere Host, Datenbankname, Benutzername und Passwort.

2. **Dateien & `.env.prod.local` per FTP hochladen:**

- Lade das gebaute Projekt (inkl. `vendor/` und `public/build/`) per FTP hoch; die Web-Domain zeigt auf den Unterordner `public/`.
- Trage deine Datenbankdaten, `APP_SECRET`, `APP_ENCRYPTION_KEY` und ein mindestens 16 Zeichen langes `APP_SETUP_TOKEN` in `.env.prod.local` ein.

3. **Browser-Ersteinrichtung (`/setup`) starten:**

- Rufe `https://deine-domain.de/login` auf. Die App erkennt automatisch, dass Tabellen oder Superadmin fehlen, und zeigt ein Hinweisfeld mit Link zu `/setup`.
- Alternativ direkt `https://deine-domain.de/setup` oeffnen.

4. **Schritt 1 - Datenbank-Tabellen anlegen:**

- Gib das `APP_SETUP_TOKEN` aus deiner `.env.prod.local` ein und klicke auf **"Datenbank-Tabellen anlegen / Migrationen ausfuehren"**.
- Alle Doctrine-Migrationen werden direkt in PHP ohne Shell-Befehle ausgefuehrt.

5. **Schritt 2 - Ersten Superadmin anlegen:**

- Fuelle E-Mail, Anzeigename, Passwort (mindestens 12 Zeichen) sowie erneut das `APP_SETUP_TOKEN` aus und schicke das Formular ab.
- Unmittelbar nach Anlage des ersten aktiven Superadmins sperrt sich `/setup` dauerhaft selbst (`HTTP 404 Not Found`).

6. **Setup-Token entfernen & anmelden:**

- Entferne die Zeile `APP_SETUP_TOKEN=...` per FTP aus `.env.prod.local`.
- Melde dich unter `/login` an und schliesse auf `/account/security` die verpflichtende MFA-Einrichtung (TOTP und/oder Passkey) ab.

---

## 4. Laufende Updates & Wartung ohne Konsole (`/admin/system`)

Nach jedem FTP-Update erreichst du als `ROLE_SUPER_ADMIN` den Wartungsbereich unter `/admin/system` (in der Navigation unter "System" / "Wartung"):

- **Ausstehende DB-Migrationen ausfuehren:** Spielt neue Tabellen oder Spalten direkt ueber den Browser ein.
- **App-Cache leeren:** Leert den Symfony-Cache nach Code- oder Template-Updates.
- **Schluesselrotation (`APP_ENCRYPTION_KEY`):**

1. Bisherigen `APP_ENCRYPTION_KEY` per FTP nach `APP_ENCRYPTION_KEY_PREVIOUS` kopieren und neuen `APP_ENCRYPTION_KEY` eintragen.
2. In `/admin/system` erst Dry-Run pruefen, dann Rotation ausfuehren (alle TOTP-Secrets werden transaktional neu verschluesselt; Nutzer muessen ihre App nicht neu einrichten).
3. Danach `APP_ENCRYPTION_KEY_PREVIOUS` wieder aus `.env.prod.local` entfernen.

- **Notfall-Breach-Reset:** Setzt bei Verdacht auf Serverkompromittierung TOTP-Secrets und Recovery-Codes zurueck (optional inkl. Passkeys); anschliessend `APP_SECRET` und `APP_ENCRYPTION_KEY` in `.env.prod.local` erneuern.

**Sicherheitsregel:** Jede ausfuehrende Aktion in `/admin/system` verlangt eine frische Step-Up-Bestaetigung (aktuelles Passwort PLUS frischer TOTP-Code oder frische Passkey-Bestaetigung) und wird im Sicherheits-Audit-Log (`/admin/audit-log`) protokolliert.

---

## 5. Automatische Post-Deploy-Migrationen & Browser-Fallback (`/deploy`)

Wenn ein FTP/FTPS-Update neue Spalten an `app_user` hinzufuegt, schlaegt der regulaere Login vor Ausfuehrung der Migrationen fehl, sodass `/admin/system` nicht erreichbar ist. Fuer diesen Fall stehen ein automatischer API-Endpunkt fuer GitHub Actions und ein manueller Browser-Fallback bereit - vollstaendig isoliert von der normalen Session-/Benutzer-Firewall.

### Einrichtung

1. **Token in `.env.prod.local` setzen:**
   - Erzeuge ein zufaelliges Token mit mindestens 32 Zeichen:

     ```bash
     php -r "echo bin2hex(random_bytes(32));"
     ```
   - Trage das Token als `APP_DEPLOY_TOKEN=...` per FTP in `.env.prod.local` ein.
   - Solange `APP_DEPLOY_TOKEN` leer oder in `prod` kuerzer als 32 Zeichen ist, bleiben `/deploy` und `/deploy/migrate` vollstaendig deaktiviert (`HTTP 404 Not Found`).

2. **Optionale GitHub Repository Secrets (fuer automatische Migrationen in `.github/workflows/release.yml`):**
   - `DEPLOY_MIGRATE_URL`: Vollstaendige URL zum Migrations-Endpunkt, z. B. `https://deine-domain.de/deploy/migrate`
   - `DEPLOY_TOKEN`: Exakt derselbe Wert wie `APP_DEPLOY_TOKEN` in `.env.prod.local`
   - Sind beide Secrets gesetzt, ruft `release.yml` nach dem FTPS-Upload automatisch `POST /deploy/migrate` per `X-Deploy-Token` auf, fuehrt alle offenen Migrationen aus und leert den App-Cache. Sind sie nicht gesetzt, wird der Schritt sauber uebersprungen.

3. **Manueller Browser-Fallback (`/deploy`):**
   - Rufe `https://deine-domain.de/deploy` direkt im Browser auf (funktioniert auch ohne Login und selbst mit alter Session-Cookie bei ausstehender `app_user`-Migration).
   - Gib `APP_DEPLOY_TOKEN` ein und waehle zwischen **"Status pruefen (Vorschau)"**, **"Migrationen ausfuehren & Cache leeren"** oder **"Nur App-Cache leeren"**.
   - Ohne gueltiges Token werden keinerlei Datenbank- oder Migrationsdetails preisgegeben; nach 5 Fehlversuchen pro IP innerhalb von 15 Minuten greift ein DB-unabhaengiges Rate-Limit (`HTTP 429`).
