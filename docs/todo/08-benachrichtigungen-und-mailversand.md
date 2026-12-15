# Benachrichtigungen (Glocke) & Multi-Provider-E-Mail-Versand (Phasen 10B & 11)

## 1. Phase 10B [Umgesetzt] - In-App-Benachrichtigungszentrum (`src/Notifications/`)

- **Isolierter Vertical Slice `src/Notifications/`** (Deptrac-geschuetzt), erreichbar ueber schlanken Contract `NotificationDispatcherInterface` in `src/Contracts/Notifications/`.
- **Glocke im Header:** Zeigt bei ungelesenen Mitteilungen einen kompakten Zaehler-Badge und oeffnet die Benachrichtigungs-Uebersicht (`/notifications`) fuer verpasste und aktuelle Meldungen.
- **Funktionen:** Als gelesen markieren (einzeln & alle), Filter (Ungelesen / Alle), Direkt-Link zur jeweiligen Aktion (z. B. Tauschanfrage annehmen/ablehnen, Zeitanpassung pruefen, eigener Dienstplan).
- **Unterstuetzte Ereignisse (ab 10B):**
  - Eingehende Tauschanfrage (an Tauschpartner)
  - Entscheidung ueber Tauschanfrage: angenommen oder abgelehnt inkl. Tauschzeiten und optionalem Grund (an Antragsteller)
  - Eingehender Antrag "Zeit anpassen" (an zustaendige Dienstplaner & Leitung)
  - Entscheidung ueber "Zeit anpassen": angenommen oder abgelehnt inkl. Zeiten und optionalem Grund (an Mitarbeiter)
  - Entscheidungen ueber Abwesenheits- und Zeitkorrektur-Antraege (an Mitarbeiter)

## 2. Phase 11 [Geplant] - Multi-Provider-E-Mail-Versand & Dienstplan-Zustellung

### 2.1 3-Stufen-Konfigurationshierarchie

1. **Einrichtung (optional):** Kann bei Bedarf einen eigenen E-Mail-Ausgang hinterlegen (ueberschreibt Traeger).
2. **Traeger (Primaer-Ebene):** Konfiguriert den E-Mail-Ausgang fuer alle zugehoerigen Einrichtungen.
3. **Globaler Fallback (optional):** Vom Superadmin pflegbarer Standard-Ausgang fuer die gesamte Anwendung - **vollstaendig deaktivierbar durch den Superadmin** (z. B. wenn Traeger zwingend eigene Server nutzen muessen).

- Zugangsdaten (SMTP-Passwoerter, OAuth2-Client-Secrets, API-Keys) werden analog zu TOTP-Secrets verschluesselt ueber `APP_ENCRYPTION_KEY` in der Datenbank gespeichert.
- Test-Mail-Funktion ("Verbindung testen") mit sicherer Fehlerausgabe (ohne Passwoerter/Secrets zu loggen).

### 2.2 Unterstuetzte Versand-Schnittstellen (Ausgang)

Empfohlener Stack (Symfony-nativ oder PHPMailer/OAuth2-basiert, PHP 8.3 & Shared-Hosting-kompatibel):

- `symfony/mailer` + `symfony/html-sanitizer` (fuer sichere HTML-Mail-Vorlagen) sowie fuer OAuth2/Graph z. B. `league/oauth2-client` + `thenetworg/oauth2-azure` (oder `phpmailer/phpmailer` fuer klassisches SMTP/XOAUTH2).
- **Versand-Treiber:**
  - **SMTP** (STARTTLS / SMTPS, Benutzername + Passwort)
  - **SMTP mit OAuth2 (XOAUTH2)** (z. B. Microsoft 365 / Google Workspace)
  - **Microsoft Graph API** (Azure App Registration / OAuth2 Client Credentials - ideal fuer Exchange Online / Microsoft 365 ohne SMTP AUTH)
  - **Typische Transactional-API-Provider / Sendmail** (z. B. Brevo, Postmark, Mailjet, Resend oder lokales Sendmail als optionale Auswahl)
- Hinweis: IMAP und POP3 sind reine Abruf-Protokolle (kein Versand) und werden fuer den E-Mail-Ausgang nicht benoetigt.

### 2.3 Individuell an- und abwaehlbare Mail-Ausloeser

Pro Traeger/Einrichtung aktivierbar (und fuer persoenliche Zustellung zusaetzlich pro Nutzer unter `/account/security` steuerbar; fiktive Login-Adressen ohne echtes Postfach werden sauber uebersprungen!):

- [ ] **Benachrichtigungen:** Eingehende Tauschanfragen, Zeitanpassungs-Antraege, offene Vier-Augen-Korrekturen.
- [ ] **Antrags-Entscheidungen:** Annahme oder Ablehnung (Diensttausch, Zeitanpassung, Urlaub, AZV, RT, Mehrzeitabbau, Zeitkorrektur) inkl. optionalem Grund.
- [ ] **Eigene Dienstplanaenderungen:** Automatischer Hinweis, wenn die eigene Dienstzeit im Plan nachtraeglich geaendert wurde.
- [ ] **Dienstplan "Fertigstellen & Senden":** Button im Wochenplan fuer Planer/Leitung -> Mitarbeitende mit aktiviertem Mail-Opt-In erhalten ihren Plan direkt per E-Mail; alle anderen erhalten ausschliesslich eine In-App-Benachrichtigung in der Glocke.
- [ ] **Passwort vergessen (optional):** Selbstbedienungs-Passwort-Reset per zeitlich begrenztem Einmal-Token (pro Traeger / global abschaltbar, damit Traeger-IT auf Wunsch die volle Kontrolle ueber Passwort-Resets behaelt).
