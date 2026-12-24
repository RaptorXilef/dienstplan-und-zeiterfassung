# Phase 19: Mail-System 2.0, Outbox-Queue, Mandanten-Cronjobs & Double-Opt-In

**Status:** `[ ]` Geplant (nach Phase 17E und Phase 18A/18B)
**Fokus:** Zuverlaessiger, gedrosselter E-Mail-Versand ohne Provider-Limit-Abbrueche, garantierte 1-aus-3-Absenderaufloesung ohne Doppelversand, optionaler eigener Mail-Cronjob je Organisation/Einrichtung mit Step-Up-Schutz, Double-Opt-In bei Eigen-Aenderung der E-Mail-Adresse sowie zentrale Cronjob- und Spam-Schutz-Dokumentation.

---

## Checkliste

- [ ] **19A - E-Mail-Aenderung mit Double-Opt-In & Fake-zu-Echt-Upgrade**
- [ ] **19B - Strenger System-Fallback (Standard AUS) & garantierte 1-aus-3-Absenderaufloesung**
- [ ] **19C - Datenbank-Outbox (`mail_outbox`), Rate-Limits, Prioritaeten & globaler Mail-Cron**
- [ ] **19D - Optionaler eigener Mail-Cronjob pro Organisation/Einrichtung (Step-Up & `cron-job.org`-Vorlage)**
- [ ] **19E - Zentrale Cronjob-Doku (`docs/betrieb-und-cronjobs.md`) & Provider-Spam-Guide**

---

## Detailanforderungen

### 19A: Double-Opt-In bei Eigen-Aenderung & Fake-zu-Echt-Upgrade

- **Geltungsbereich (wichtige Ausnahme):**
  - Legt Einrichtungsleitung, Regionalleitung, Organisation oder Admin ein Konto mit **echter E-Mail-Adresse** an, ist diese **sofort aktiv ohne Bestaetigungslink**.
  - Das Double-Opt-In greift ausschliesslich, wenn ein Benutzer unter `/account/security` **selbst** seine E-Mail-Adresse aendert - sowohl bei `Echt -> Neue Echt` als auch beim Wechsel von einer fiktiven Login-Adresse (`is_fictional_email = true`) auf eine echte E-Mail-Adresse.
- **Ablauf & Sicherheit:**
  - Speicherung auf `app_user` (`pending_email`, `pending_email_token_hash` via SHA-256, `pending_email_expires_at`, z. B. 24 Stunden gueltig; Multi-Plattform-Migration MariaDB/MySQL + SQLite).
  - Bis zur Bestaetigung bleibt die bisherige Login-Adresse unveraendert gueltig.
  - Erst nach Klick auf den Bestaetigungslink in der neuen Mailbox wird die neue E-Mail uebernommen, `is_fictional_email` automatisch auf `false` gesetzt (Mail-Versand damit freigeschaltet), `pending_*` geleert und ein Audit-Log-Eintrag geschrieben.
  - Abbruch-/Neu-Senden-Option direkt in `/account/security`, geschuetzt gegen Spam-Missbrauch (Rate-Limit).

### 19B: System-Mail-Fallback & Garantierter Schutz vor Doppelversand

- **System-Mail-Fallback standardmaessig AUS:**
  - Der globale Schalter ("Globalen E-Mail-Fallback fuer alle Organisationen/Einrichtungen erlauben") bleibt erhalten, steht aber standardmaessig auf **AUS**.
  - Die System-E-Mail-Adresse dient im Standard ausschliesslich System- und Erst-Bestaetigungen (z. B. Anlage eines Organisations-/Traegerkontos).
  - Zusaetzlicher Schalter **pro Organisation** (nur durch Admin/SuperAdmin setzbar, Standard **AUS**): _"Darf System-Mail als Fallback mitbenutzen"_.
- **Strenge 1-aus-3-Absenderaufloesung (0 Doppelversand):**
  - Beim Einreihen jeder Mail wird **einmalig** exakt **eine** zustaendige `mail_config_id` bestimmt:
    1. Aktive Einrichtungs-Mailkonfiguration -> fertig (Organisations-Mail wird NIEMALS zusaetzlich genutzt).
    2. Sonst aktive Organisations-Mailkonfiguration -> fertig.
    3. Sonst System-Fallback nur dann, wenn global UND fuer diese Organisation freigegeben.
    4. Sonst sauberer Verzicht ohne Fehler (In-App-Glocke bleibt aktiv).
- **Berechtigungen fuer Einrichtungsmail & Mail-Cron:**
  - Einrichtungs-E-Mail-Einstellungen und eigener Einrichtungs-Mail-Cron duerfen standardmaessig nur von der **Organisation** (sowie **Regionalleitung**, falls ihr dieses Recht vergeben wurde) und Admin/SuperAdmin bearbeitet werden.
  - **Einrichtungsleitung** hat standardmaessig **keinen Zugriff** auf Einrichtungs-Mailanbieter oder Mail-Cron (nur wenn ihr explizit eine delegierbare Berechtigung dafuer erteilt wurde).
- **Antwort-Adresse (`Reply-To`):**
  - Bestehende `Reply-To`-Konfiguration bleibt vollstaendig erhalten und wird unveraendert ueber die Outbox mitgesendet.

### 19C: Datenbank-Outbox (`mail_outbox`), Rate-Limits & Globaler Mail-Cron

- Neue Multi-Plattform-Tabelle `mail_outbox` (Status `pending`, `processing`, `sent`, `failed`; Prioritaet; `mail_config_id`; `attempts`; `next_attempt_at`; `locked_at`; sanitized `last_error` ohne Secrets/Passwoerter).
- **Prioritaeten:** Sicherheits- und Einzelmails (E-Mail-Bestaetigung, Passwort-Reset, Test-Mail) erhalten hohe Prioritaet vor Sammel-Dienstplanmails.
- **Konfigurierbare Versand-Limits je Mail-Konfiguration:**
  - Max. Mails pro Cron-Lauf (Batch-Groesse), max. Mails pro Stunde und max. Mails pro Tag (Schutz gegen Limits kostenloser oder guenstiger Mail-Tarife).
  - Automatisches Retry mit exponentiellem Backoff bei temporaeren `4xx`-Fehlern; atomarer `locked_at`-Claim verhindert parallele Doppelverarbeitung.
- **Globaler Mail-Cron (CLI + token-geschuetzter HTTP-Endpunkt):**
  - Verarbeitet alle System-Mails sowie die Outbox aller Organisationen und Einrichtungen, die **keinen** eigenen Mail-Cron aktiviert haben.

### 19D: Optionaler Eigener Mail-Cronjob pro Organisation & Einrichtung

- **Explizit Opt-In (Standard AUS):**
  - Selbst wenn eine Organisation oder Einrichtung einen eigenen Mailanbieter konfiguriert hat, ist der eigene Mail-Cron standardmaessig **deaktiviert** (der globale System-Cron versendet deren Outbox regulaer mit).
  - Erst wenn der Schalter _"Eigenen Mail-Cronjob aktivieren"_ bewusst eingeschaltet wird, ueberspringt der globale System-Cron diese `mail_config_id` und die eigene Cron-API uebernimmt den Versand (z. B. alle 60 Sekunden statt alle 10 Minuten).
- **Geheimnis & Step-Up-Schutz:**
  - Das Cron-Geheimnis kann in den Mail-Einstellungen selbst festgelegt oder sicher generiert werden und wird mit `APP_ENCRYPTION_KEY` verschluesselt in der Datenbank gespeichert (timing-safe Vergleich beim Aufruf).
  - Das **Anzeigen von Cron-URL und Geheimnis** ist ausschliesslich nach frischer **Step-Up-Bestaetigung** (Passwort bzw. Passwort + TOTP oder Passkey) moeglich.
- **Fertige `cron-job.org`-Vorlage direkt im UI:**
  - Neben URL und Geheimnis erscheint eine kopierfertige Standard-Anleitung (z. B. fuer `cron-job.org`: Methode `POST`, Ziel-URL, Header `X-Mail-Cron-Token`, empfohlenes Intervall alle 60 Sekunden, Timeout 30 s).

### 19E: Zentrale Cronjob-Dokumentation & Spam-Schutz-Guide

- Neue Datei **`docs/betrieb-und-cronjobs.md`**:
  - Vollstaendige Uebersicht aller Cronjobs im System (Systemwartung/DSGVO-Aufbewahrung, globaler Mail-Cron, optionale Mandanten-/Einrichtungs-Mail-Crons) inkl. CLI-Befehlen fuer VServer, HTTP-Endpunkten fuer Shared Hosting und `cron-job.org`-Beispielen.
- **Spam-Schutz-Guide** (in `docs/betrieb-und-cronjobs.md` sowie als laienverstaendliche `(i)`-Hilfen in den Mail-Einstellungen):
  - Software-Regeln (`From`-Abgleich, `Reply-To`, 1-zu-1-Versand ohne Massen-BCC, Multipart `text/plain` + `text/html`, Drosselung) und DNS-Grundlagen (SPF, DKIM, DMARC).
  - Konkrete Praxis-Anleitungen fuer **IONOS Mail**, **Strato Mail**, **Google Mail / Google Workspace** (App-Passwort / OAuth2), **Microsoft 365 / Exchange Online & Exchange Server** (Graph API / SMTP AUTH / OAuth2 / Sende-Limits) sowie **Brevo / Resend**.

---

## Umsetzungsprotokoll (append-only)

_(Eintraege werden nach Abschluss der Teilphasen hier angehaengt.)_ .
