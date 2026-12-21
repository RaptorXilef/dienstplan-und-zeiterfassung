# Technische und organisatorische Massnahmen (TOM) gemaess Art. 32 DSGVO

> **Status: ENTWURF ZUR JURISTISCHEN PRUEFUNG**
> **Anwendung:** Dienstplan & Zeiterfassung (Webanwendung fuer Kita, Hort und Schule)
> **Auftragsverarbeiter (Anbieter):** `[NAME / FIRMA, ANSCHRIFT]`
> **Stand:** `[DATUM EINFUEGEN]` (Architekturstand nach Meilenstein 14F; geplante Ergaenzung 14H gekennzeichnet)

Dieses Dokument beschreibt die technischen und organisatorischen Massnahmen zum Schutz personenbezogener Daten (einschliesslich besonderer Kategorien personenbezogener Daten im Sinne von Art. 9 DSGVO, insbesondere abwesenheits- und krankheitsbezogener Eintraege im Arbeitsverhaeltnis), die beim Betrieb der Anwendung **Dienstplan & Zeiterfassung** umgesetzt werden.

---

## 1. Vertraulichkeit (Art. 32 Abs. 1 lit. b DSGVO)

### 1.1 Zutrittskontrolle (physischer Zugang zu Servern)

- Die Anwendung wird ausschliesslich in Rechenzentren innerhalb der Europaeischen Union / Deutschlands betrieben (`[HOSTING-ANBIETER, z. B. IONOS SE / Hetzner Online GmbH, STANDORT DEUTSCHLAND]`).
- Der Rechenzentrumsbetreiber gewaehrleistet physische Zutrittskontrollen (Zutrittskontrollsysteme, Sicherheitsschleusen, Videoueberwachung, Protokollierung, Zertifizierung nach ISO/IEC 27001). Die detaillierten Rechenzentrums-TOMs sind Bestandteil des jeweiligen Unterauftragsverarbeitungsvertrags.
- Administrationsgeraete des Anbieters sind durch Vollfestplattenverschluesselung, Gerate-PIN/Passwort und automatische Bildschirmsperre geschuetzt.

### 1.2 Zugangskontrolle (Schutz vor unbefugter Systemnutzung)

- **Passwortsicherheit:** Passwoerter werden ausschliesslich mit modernen, gesalzenen Hash-Verfahren (Symfony PasswordHasher / Argon2id bzw. bcrypt) gespeichert; Klartextpasswoerter werden niemals persistiert oder protokolliert.
- **Mehr-Faktor-Authentifizierung (MFA):**
  - Verpflichtende MFA fuer alle Konten mit erhoehten Rechten (`SuperAdmin` und `Admin`), optional fuer alle weiteren Rollen (`Carrier`, `Leitung`, `Planer`, `Mitarbeiter`).
  - Unterstuetzte Verfahren: TOTP nach RFC 6238 (konfigurierbar fuer SHA-1/SHA-256/SHA-512, 6/8 Stellen, 30s/60s), gehashte Einmal-Recovery-Codes sowie phishing-resistente WebAuthn-Passkeys (FIDO2).
  - Verpflichtende **Step-Up-Authentifizierung** (erneute Bestaetigung per Passwort + TOTP oder Passkey) fuer kritische Systemoperationen unter `/admin/system` (z. B. Schluesselrotation, Notfall-Reset).
- **Brute-Force-Schutz:** Durchgaengiges Rate-Limiting (`CacheAuthRateLimiter`) auf `/login`, `/kiosk/{facilityId}/password-login`, `/mfa/verify`, Passwort-Reset sowie Token-Endpunkten (`/deploy/*`, `/cron/*`).
- **Sitzungs- und Cookie-Haertung:** `HttpOnly`, `Secure` (bei HTTPS), `SameSite=Lax`/`Strict`, konfigurierbarer Idle-Session-Timeout, CSRF-Schutz fuer alle zustandsaendernden Formulare sowie `Cache-Control: no-store, private` fuer authentifizierte Antworten.
- **Kiosk-Modus-Absicherung:** Dedizierte Kiosk-PIN-Anmeldung (mindestens 4-stellige gehashte PIN) mit strikter Firewall-Isolierung (`KioskSessionRestrictionSubscriber`), die den Zugriff technisch ausschliesslich auf Ein-/Auschecken, Pausen, tagesgleiche Eigenanpassung und eine reine Lese-Vorschau beschraenkt. Automatisches Inaktivitaets-Timeout (120 Sekunden) sowie garantierter Kiosk-Origin-Logout-Redirect.
- **Automatische Sperrung bei Austritt:** Konten mit hinterlegtem Austritts-/Enddatum (`access_end_date`) werden ab 00:00 Uhr des Folgetages ueber alle Eintrittswege (Login, Passkey, Kiosk-PIN, aktive Sitzungen, Passwort-Reset, E-Mail-Versand) unmittelbar gesperrt.

### 1.3 Zugriffskontrolle (Berechtigungskonzept & Mandantentrennung)

- **6-Stufen-RBAC mit strikter Mandantentrennung:** Rollenmodell (`SuperAdmin`, `Admin`, `Carrier`, `Leitung`, `Planer`, `Mitarbeiter`) mit durchgaengiger Pruefung ueber Symfony Security Voter auf Traeger- und Einrichtungsebene.
- **Minimalprinzip (Need-to-Know):**
  - Anpassbare Berechtigungsgruppen (`PermissionGroup`) und harte Delegationsgrenzen (`DelegationCeiling`), sodass niemand hoehere Rechte vergeben kann, als er selbst besitzt.
  - Trennung von Benutzerrolle und operativer Mitarbeiter-Verknuepfung (`linkedStaffId`): Externe Dienstplaner ohne Mitarbeiter-Verknuepfung erhalten keinen Zugriff auf fremde Stempeluhren oder persoenliche Personaldaten.
  - **Export-Rechtehoheit beim Traeger:** Das Recht zum Herunterladen von Datenexporten (`facility.export_data`) ist standardmaessig fuer `Leitung`, `Planer` und `Mitarbeiter` gesperrt und kann ausschliesslich durch den Traeger (oder System-Admins) gezielt delegiert und jederzeit entzogen werden.
- **DSGVO-Kolleginnen-Maskierung:** In Mitarbeiter-Gesamtansichten sowie in Dienstplan-E-Mails (Bereichs- oder Einrichtungsplan) werden fuer Kolleginnen und Kollegen ausschliesslich oeffentliche Kurznamen (`shortName`/`displayName`) und Dienstzeiten angezeigt. Sensible Abwesenheits- und Krankheitskuerzel (`K`, `KK`, `KA`, `KO`, `BU` sowie benutzerdefinierte sensible Codes), private Notizen sowie Urlaubs- und Stundenkonten werden serverseitig entfernt und neutral als "Abwesend" maskiert.
- **1-zu-1-Einzel-E-Mails:** Bei Dienstplan-Freigaben und Benachrichtigungen erhaelt jede empfangsberechtigte Person eine eigene Einzel-E-Mail ohne sichtbare `Cc`- oder `Bcc`-Empfaengerlisten.
- **Schutz von Medien:** Profilbilder werden ausserhalb des oeffentlichen Web-Verzeichnisses (`public/`) gespeichert, serverseitig ueber PHP-GD in WebP konvertiert (inkl. automatischer Entfernung saemtlicher EXIF-/GPS-Metadaten und Ablehnung roher SVG-Dateien) und ausschliesslich ueber authentifizierte Endpunkte ausgeliefert.

### 1.4 Trennungskontrolle

- Logische Mandantentrennung auf Datenbankebene ueber eindeutige `carrier_id`- und `facility_id`-Zuordnungen, die bei jedem Lese-, Schreib-, Berichts- und Exportzugriff serverseitig verifiziert werden.
- Strikte Trennung von Entwicklungs-, Test- und Produktivumgebung (keine echten personenbezogenen Daten in Entwicklungs- oder Testdatenbanken).
- Trennung von Anwendungs-Secret (`APP_SECRET`), Datenverschluesselungsschluessel (`APP_ENCRYPTION_KEY`), Deployment-Token (`APP_DEPLOY_TOKEN`) und Cron-Token (`APP_CRON_TOKEN`).

### 1.5 Verschluesselung & Pseudonymisierung

- **Transportverschluesselung:** Ausschliessliche Auslieferung ueber HTTPS / TLS 1.2 bzw. TLS 1.3 (inkl. HSTS-Header und strenger Content-Security-Policy `script-src 'self'`, `style-src 'self'`, `img-src 'self'`).
- **Speicherverschluesselung (Secrets & Datenbankfelder):**
  - Authentifizierte Verschluesselung nach **AES-256-GCM** (versioniertes Format `v2:`, getrennter `APP_ENCRYPTION_KEY`) mit integrierter Schluesselrotations-Funktion (`/admin/system`).
  - Verschluesselt gespeichert werden TOTP-Secrets, E-Mail-Provider-Zugangsdaten/API-Keys sowie hinterlegte Export-ZIP-Passwoerter.
  - Zusaetzliche selektive AES-256-GCM-Feldverschluesselung besonders schuetzenswerter operativer Daten in der Datenbank (Wochenplan-Eintraege/Notizen inkl. Krankheitskuerzel, Einrichtungs-Tageshinweise und Freigabe-Snapshots, Mitarbeiter-Geburtsdaten und erweiterte Profildaten, Abwesenheits-/Krankmeldungs-/Zeitkorrektur-Begruendungen, Stempeluhr-/Revisions-Begruendungen und Revisions-Snapshots, Mehrzeit-Gutschrifts- und Stornogruende, persoenliche Zeiterfassungsbemerkungen, Diensttauschgruende und Benachrichtigungstitel/-texte).
- **Export-Verschluesselung:** Herunterladbare Datenexporte werden zwingend mit **AES-256-ZIP** (`ZipArchive::EM_AES_256`) verschluesselt (Fail-Closed: kein Export ohne Passwort >= 12 Zeichen). Einzel-Mitarbeiter-Exporte (Art. 15/20 DSGVO) erzwingen stets ein Einmal-Passwort und verwenden niemals das Traeger-Master-Passwort. Authentifizierungs-Secrets werden niemals exportiert.

---

## 2. Integritaet (Art. 32 Abs. 1 lit. b DSGVO)

### 2.1 Weitergabekontrolle

- Verschluesselte Uebertragung aller Browser-, API-, E-Mail- (TLS/STARTTLS bzw. HTTPS-API) und Deployment-Verbindungen (SFTP/FTPS).
- SSRF-Schutz und Filterung fiktiver interner Login-Adressen im E-Mail-Ausgang.
- Keine Einbindung externer CDNs, Tracking-Skripte, externer Schriftarten oder externer PDF-Rendering-Dienste (`[AB MEILENSTEIN 14H: rein serverseitige PDF-Erzeugung lokal via dompdf/dompdf]`).
- Integritaetspruefung exportierter Archive ueber SHA-256-Pruefsummen in `manifest.json`.

### 2.2 Eingabekontrolle & Revisionssicherheit

- **Unveraenderliches Sicherheits-Audit-Log:** Protokolliert sicherheitsrelevante Ereignisse (Anmelde- und Rollenwechsel, Berechtigungsaenderungen, E-Mail-Aenderungen durch Admins, Kontosperrungen/-anonymisierungen, Schluesselrotationen, Mehrzeit-Gutschriften/-Stornierungen, Datenexporte und Passwort-Konfigurationen) mit Akteur, Zeitstempel (UTC) und Zielobjekt.
- **Revisionssichere Zeiterfassung:**
  - Unveraenderliche Trennung von Originalplan, physischen Stempelzeiten und abgerechneten Arbeitszeiten (3-Ebenen-Zeitmodell).
  - Jede nachtraegliche Aenderung durch die Leitung und jede tagesgleiche Eigenanpassung erzeugt einen unveraenderlichen Revisionseintrag (`time_record_revisions`) mit Vorher-/Nachher-Snapshot, Pflichtbegruendung und Vier-Augen-Bestaetigungsstatus.
  - Mehrzeit-Gutschriften werden nicht still geloescht, sondern ausschliesslich mit Pflichtbegruendung storniert.
- **Zweistufiger Dienstplan-Workflow:** Entwuerfe bleiben fuer Mitarbeitende unsichtbar, bis sie bewusst freigegeben werden.

---

## 3. Verfuegbarkeit und Belastbarkeit (Art. 32 Abs. 1 lit. b und c DSGVO)

- **Datensicherung (Backups):**
  - Taegliche automatisierte Datenbank- und Konfigurations-Backups auf Ebene des Rechenzentrums / Servers (`[KONKRETE BACKUP-STRATEGIE EINFUEGEN, z. B. taeglicher mysqldump + verschluesseltes Offsite-Backup mit 30 Tagen Aufbewahrung]`).
  - Getrennte, zugriffsgeschuetzte Verwahrung des `APP_ENCRYPTION_KEY` ausserhalb der Datenbank-Backups, um Wiederherstellbarkeit im Notfall sicherzustellen.
- **Wartung & Updates:**
  - Regelmaessige Sicherheits-Updates fuer PHP, Symfony (7.4 LTS), Abhaengigkeiten (`composer audit`) und Betriebssystem.
  - Automatisierte Qualitaetssicherung vor jedem Release ueber CI/CD (statische Code-Analyse, Architekturpruefung, Sicherheits- und CSP-Tests, Migrations-Schema-Pruefung, ueber 1.200 automatisierte Tests).
- **Verfuegbarkeit im Kiosk-Betrieb:** Schutz vor versehentlicher Sitzungs- oder Token-Alterung (Graceful-CSRF-Wiederherstellung, isolierte PWA-Firewall ohne Caching personenbezogener Daten im Service Worker).

---

## 4. Verfahren zur regelmaessigen Ueberpruefung, Bewertung und Evaluierung (Art. 32 Abs. 1 lit. d DSGVO)

### 4.1 Datenschutz durch Technikgestaltung und datenschutzfreundliche Voreinstellungen (Art. 25 DSGVO)

- Datenschutzfreundliche Standardwerte ab Auslieferung:
  - Dienstplan-E-Mail-Versand standardmaessig auf **"Nur eigener Dienstplan"** begrenzt.
  - Datenexport-Recht standardmaessig fuer `Leitung`, `Planer` und `Mitarbeiter` deaktiviert.
  - Gesamtplan-Einsicht fuer Mitarbeitende standardmaessig deaktiviert bzw. strikt anonymisiert.
  - Kiosk-PIN-Modus strikt auf Stempelfunktionen beschraenkt.
  - Strenge Content-Security-Policy (0 Inline-Skripte, 0 Inline-Styles) wird automatisiert durch `SecurityHardeningTest` bei jedem Build geprueft.

### 4.2 Auftrags- und Loeschkontrolle

- **Automatisiertes Aufbewahrungs- und Loeschkonzept:**
  - Fuer ausgeschiedene Mitarbeitende wird ein Austrittsdatum sowie ein verbindliches Loeschdatum (Standard 10 Jahre, frei einstellbar z. B. 8-10 Jahre gemaess gesetzlicher Aufbewahrungspflichten nach ArbZG, AO, HGB) hinterlegt.
  - Zeitgesteuerte Ausfuehrung der Aufbewahrungspruefung per authentifiziertem Cron-Job (`POST /cron/account-retention` mit Header-Token `APP_CRON_TOKEN` oder Server-CLI `app:identity:process-retention`).
  - Bei Erreichen des Loeschdatums werden saemtliche Zugangsdaten, MFA-Secrets, Passkeys, Recovery-Codes, Kiosk-PINs und Profilbilder unwiderruflich entfernt und das Konto anonymisiert, ohne historische Auswertungen zu zerstoeren.
- **Regelmaessige Ueberpruefung:** Mindestens jaehrliche Ueberpruefung dieser TOMs sowie anlassbezogene Aktualisierung bei wesentlichen technischen Aenderungen oder Sicherheitsvorfaellen.
