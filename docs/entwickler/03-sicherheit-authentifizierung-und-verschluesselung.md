# 03 - Sicherheit, Authentifizierung & Verschluesselung

Die Anwendung verarbeitet sensible Personal- und Arbeitszeitdaten in gemeinsam genutzten Kita- und Schulumgebungen. Sicherheit ist daher durchgaengig nach dem Prinzip **Defense in Depth** umgesetzt und durch `tests/Functional/SecurityHardeningTest.php` sowie spezialisierte Unit- und Funktionaltests abgesichert.

---

## 1. 6-Stufen-RBAC, Voter & `DelegationCeiling`

### Rollen, Berechtigungen & Effektive Rechteaufloesung

- **Basis-Rollen (`App\Contracts\Security\UserRole`):** `ROLE_SUPER_ADMIN`, `ROLE_ADMIN`, `ROLE_CARRIER`, `ROLE_LEITUNG`, `ROLE_PLANER`, `ROLE_MITARBEITER`.
- **Granulare Berechtigungen (`App\Contracts\Security\Permission`):** 27 typisierte Rechte, klar getrennt in **globale Rechte** (z. B. `system.manage_super_admins`, `system.manage_permission_groups`, `system.view_audit_log`, `facility.create`, `carrier.manage`) und **einrichtungsbezogene Rechte** (z. B. `staff.view_sensitive_data`, `staff.delete`, `schedule.edit`, `time_tracking.edit_retroactive`, `absence_request.manage`).
- **3-Schichten-Aufloesung (`EffectivePermissionResolver`):**
  1. Basis-Rechte aus `RoleDefaultPermissions::forRole(...)`
  2. Optional Rechte aus zugewiesener `PermissionGroupEntity` (sofern Zielrolle passt)
  3. Optional explizite Einzel-Delegationen am `UserEntity`
  - **Harte Obergrenze (`DelegationCeiling`):** Jede resultierende Berechtigung wird gegen `DelegationCeiling::maxAllowedPermissionsForRole(...)` geschnitten. Selbst eine fehlerhafte oder manipulierte Gruppen-/Delegationskonfiguration kann die Rollengrenzen niemals ueberschreiten (z. B. erhaelt `ROLE_PLANER` maximal `StaffCreate`, `StaffEdit`, `TimeTrackingEditRetroactive`, niemals `StaffDelete`).
- **Schutzregeln (`UserManagementPolicy`):** Verhindert Privilege Escalation (`PrivilegeEscalationException`, z. B. kann `ROLE_ADMIN` keinen `ROLE_SUPER_ADMIN` anlegen oder aendern) und schuetzt das letzte aktive Superadmin-Konto (`LastSuperAdminProtectionException`).

### Symfony Security Voter & Firewalls (`config/packages/security.yaml`)

- **Voter:** `SystemPermissionVoter`, `FacilityAccessVoter` und `FacilityCreationVoter` pruefen sowohl Rolle/Permission als auch Mandanten-Zugehoerigkeit (`facility_id` / `carrier_id` / optionaler Planer-Bereich).
- **Firewalls:**
  - `deploy` (`^/deploy`): bewusst `security: false`, vollstaendig isoliert von `app_user` und Sessions, damit Post-Deploy-Migrationen auch bei ausstehenden Schema-Aenderungen an `app_user` funktionieren (Token-gesichert via `DeployTokenPolicy`).
  - `main`: `form_login` mit CSRF, `ActiveUserChecker` (blockiert deaktivierte Konten), CSRF-geschuetzter `POST /logout`, Default-Access `IS_AUTHENTICATED_FULLY` fuer `^/` mit expliziter `PUBLIC_ACCESS`-Whitelist fuer `/setup`, `/login`, `/login/passkey/*`, `/forgot-password`, `/reset-password/*` und die oeffentlichen Kiosk-Einstiegsrouten.

---

## 2. Pflicht-MFA (TOTP RFC 6238, Recovery-Codes & WebAuthn-Passkeys)

- **Durchsetzung (`MfaEnforcementPolicy` + `MfaEnforcementSubscriber` + `MfaSessionState`):**
  - `ROLE_SUPER_ADMIN` und `ROLE_ADMIN` unterliegen der MFA-Pflicht: Ohne eingerichteten zweiten Faktor erfolgt eine Zwangsweiterleitung auf `/account/security`; bei aktiviertem MFA wird nach Passwort-Login die Sitzung bis zur erfolgreichen Pruefung auf `/mfa/verify` gesperrt.
- **TOTP nach RFC 6238 (`TotpService`):**
  - Konfigurierbar ueber `/admin/security-settings` (`SystemSecuritySettingsEntity`): Algorithmus (`sha1`, `sha256`, `sha512`), Ziffern (`6` oder `8`), Periode (Standard `30s`).
  - QR-Code-Auslieferung serverseitig ueber `chillerlan/php-qrcode` unter `GET /account/security/totp/qr` (keine externen QR-Dienste, keine Inline-Data-URIs noetig).
  - TOTP-Secrets liegen AES-256-GCM-verschluesselt in `app_user`.
- **Wiederherstellungscodes (`RecoveryCodeGenerator`):** 8 Einmal-Codes, gehasht gespeichert; jeder verwendete Code wird sofort entwertet.
- **WebAuthn-Passkeys (`WebAuthnPasskeyService` auf Basis von `web-auth/webauthn-lib`):**
  - Unterstuetzt passwortlosen Login (`/login/passkey/*`), MFA-Bestaetigung (`/mfa/passkey/*`) und Step-Up (`/admin/system/step-up/passkey/*`).
  - Relying-Party-ID wird ueber `WEBAUTHN_RP_ID` konfiguriert; Sign-Count und Credential-ID-Hash werden in `user_passkeys` geprueft.

---

## 3. Kiosk-PIN-Session-Isolation (`KioskSessionRestrictionSubscriber`)

Der Kiosk-Modus fuer geteilte Einrichtungs-Geraete trennt schnelle Stempel-Logins strikt von normalen Arbeitsplatz-Sitzungen:

- **Geraetebindung:** `KioskDeviceCookieManager` bindet gemerkte Karten ueber ein HttpOnly-Geraete-Cookie (gespeichert als SHA-256-Hash `device_token_hash` in `kiosk_device_enrollments`).
- **PIN- & Merkdauer-Regeln:** `KioskPinPolicy` erzwingt **4 bis 12 Ziffern** (`0-9`), gehasht mit dem Symfony Password Hasher. `KioskRetentionPolicy` erlaubt **1 bis 3650 Tage** oder **unbegrenzt** (Standard `30 Tage`, konfigurierbar am Traeger).
- **Session-Isolation (`KioskSessionRestrictionSubscriber`, Prioritaet 7 auf `KernelEvents::REQUEST`):**
  - Bei erfolgreichem PIN-Login setzt das System `KioskSessionKeys::PUNCH_ONLY_FACILITY_ID` in der Session.
  - Solange dieser Marker aktiv ist, sind **ausschliesslich** `GET|POST /kiosk/{facilityId}/punch`, `POST /kiosk/{facilityId}/logout`, `POST /logout`, `GET /kiosk/{facilityId}/avatar/{userId}`, `GET /kiosk/{facilityId}/manifest.webmanifest`, `GET /kiosk/{facilityId}/sw.js`, `GET /impressum` und `GET /datenschutz` erlaubt (sowie Weiterleitung von `/` nach `/kiosk/{facilityId}/punch`).
  - Jeder Zugriff auf eine andere Route wird mit **`HTTP 403 Forbidden`** geblockt.
  - Nach **`120` Sekunden** Inaktivitaet (`KIOSK_IDLE_TIMEOUT_SECONDS = 120`) wird das Security-Token geleert, die Session invalidiert und zur Kiosk-Kartenuebersicht umgeleitet.
- **Kiosk-Origin-Logout-Redirect (`KioskLogoutRedirectSubscriber`):**
  - Sowohl `KioskController::pinLogin()` als auch `KioskController::passwordLogin()` setzen `KioskSessionKeys::ORIGIN_KIOSK_FACILITY_ID` in der Session.
  - `KioskLogoutRedirectSubscriber` (`#[AsEventListener(event: LogoutEvent::class, priority: 128)]`) liest diese Herkunfts-Einrichtung vor `DefaultLogoutListener` (Prioritaet `64`) und `SessionLogoutListener` (Prioritaet `0`) aus und leitet beim Abmelden ueber `/logout` automatisch zurueck nach `/kiosk/{facilityId}` statt `/login`.
- **Datenschutzsicherer `/kiosk`-Einstieg & Kiosk-PWA:**
  - `GET/POST /kiosk` (`PUBLIC_ACCESS`) veroeffentlicht keine Mandantenliste: Auto-Redirect nur bei aktivem eigenem Geraete-Cookie (`findActiveFacilityIdsForDevice`) oder bereits authentifiziertem Einrichtungs-Konto, sonst neutrale Code-Suche ueber `facility.kiosk_code`.
  - Der dynamische Service Worker (`/kiosk/{facilityId}/sw.js`, Header `Service-Worker-Allowed: /kiosk/{facilityId}`) speichert keinerlei authentifizierte Antworten oder Stempeldaten in Cache Storage (strikt network-only mit minimaler Offline-Hinweisseite bei GET-Navigationsfehlern).
- **Rate-Limiting:** `CacheKioskPinRateLimiter` bremst Brute-Force-Versuche auf Kiosk-PINs aus.

---

## 4. Strikte CSP, Security-Header, Idle-Timeout & Rate-Limiter

### `SecurityHeadersPolicy` & `SecurityHeadersSubscriber`

Jede HTTP-Antwort erhaelt automatische Schutz-Header:

- **Basis-Header (immer):**
  - `X-Content-Type-Options: nosniff`
  - `X-Frame-Options: DENY`
  - `Referrer-Policy: strict-origin-when-cross-origin`
  - `Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()`
- **Content-Security-Policy (Produktion & Test):**
  - `default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; manifest-src 'self'; worker-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'` (in `prod` ueber HTTPS zusaetzlich `upgrade-insecure-requests`).
  - `manifest-src 'self'` und `worker-src 'self'` ermoeglichen die installierbare Kiosk-PWA ausschliesslich von der eigenen Origin - ohne jede Aufweichung von `script-src` oder `style-src`.
  - Kein `'unsafe-inline'`, kein `'unsafe-eval'`.
  - In `dev` werden zusaetzlich `http://localhost:5173` / `ws://localhost:5173` fuer Vite HMR freigegeben; Symfony Profiler-Pfade (`/_profiler`, `/_wdt`) bleiben im Dev-Modus ausgenommen.
- **HSTS:** In `prod` bei HTTPS `Strict-Transport-Security: max-age=31536000; includeSubDomains`.
- **Datenschutz-Cache:** Authentifizierte Antworten erhalten `Cache-Control: no-store, private` und `Pragma: no-cache` (ausgenommen Dateidownloads und privat gecachte Profilbilder), sodass der Browser-Zurueck-Button auf geteilten Kita-PCs keine fremden Personaldaten zeigt.

### Idle-Timeout & Rate-Limiting

- **`SessionIdleTimeoutSubscriber`:** Beendet inaktive regulaere Sitzungen nach `APP_SESSION_IDLE_TIMEOUT` Sekunden (Standard `7200` = 2 Stunden; `0` deaktiviert).
- **Rate-Limiter:**
  - `CacheKioskPinRateLimiter` fuer Kiosk-PIN-Eingaben.
  - `CacheDeployRateLimiter` fuer `/deploy` und `/deploy/migrate` (max. 5 Fehlversuche pro IP in 15 Minuten -> `HTTP 429`, DB-unabhaengig).
  - `PasswordResetRateLimiter` fuer `/forgot-password`.

---

## 5. AES-256-GCM Verschluesselung & Schluesselrotation

Sensible Geheimnisse in der Datenbank (TOTP-Secrets in `app_user` und Mail-Zugangsdaten in `mail_configurations`) werden symmetrisch mit **AES-256-GCM** ueber `OpenSslSecretCipher` (`SecretEncryptorInterface`) verschluesselt:

- **Schluesselkonfiguration:** `APP_ENCRYPTION_KEY` (64-Zeichen-Hex = 32 Byte) in `.env.prod.local` bzw. `.env.local`; optional `APP_ENCRYPTION_KEY_PREVIOUS` fuer unterbrechungsfreie Rotation.
- **Transparenter Fallback beim Lesen:** Ist `APP_ENCRYPTION_KEY_PREVIOUS` gesetzt, kann `OpenSslSecretCipher` Alt-Ciphertexte lesen und bei der Rotation sauber neu verschluesseln.
- **Slice-uebergreifende Rotation (`SecretRotationParticipantInterface`):**
  - `RotateEncryptionKeyHandler` (erreichbar per CLI `app:security:rotate-encryption-key` und per Browser unter `/admin/system`) ruft neben den TOTP-Secrets automatisch alle registrierten Teilnehmer ueber das Contract-Interface auf - darunter `MailSecretRotationParticipant` aus dem `Notifications`-Slice.
  - Unterstuetzt einen gefahrlosen **Dry-Run** vor der eigentlichen Transaktion.

---

## 6. `FictionalEmailGuard`, Passwort-Reset, Step-Up & Audit-Log

- **`FictionalEmailGuard` (`Notifications\Domain\Mail`):** Implementiert `FictionalEmailCheckerInterface` und verhindert jeden E-Mail-Versand an nicht zustellbare Endungen (`.local`, `.invalid`, `.test`, `.localhost`, `localhost`) sowie an fiktive Traeger-Login-Domains (`[short_code].[domain_suffix]`).
- **Passwort-Reset-Tokens (`PasswordResetTokenPolicy` & `PasswordResetService`):**
  - Erzeugt kryptografisch zufaellige 32-Byte-Tokens (`64` Hex-Zeichen), speichert in `password_reset_tokens` ausschliesslich den **SHA-256-Hash** (Konstantzeit-Vergleich via `hash_equals`), erzwingt **60 Minuten TTL** (`TOKEN_TTL_SECONDS = 3600`), Einmalverwendung (`used_at`) und mindestens **12 Zeichen** Passwortlaenge.
  - Neutrale Rueckmeldung auf `/forgot-password` gegen Account-Enumeration; MFA bleibt beim Passwort-Reset unveraendert aktiv.
- **Step-Up-Authentifizierung (`StepUpAuthenticator` + `SessionStepUpProofStore`):** Schuetzt kritische Wartungsaktionen unter `/admin/system` durch eine frische Bestaetigung aus aktuellem Passwort **und** frischem zweiten Faktor (TOTP oder Passkey).
- **Sicherheits-Audit-Log (`SecurityAuditLogger` -> `security_audit_logs`):** Append-Only-Protokollierung aller sicherheitsrelevanten Aktionen (`SecurityAuditAction`), einsehbar unter `/admin/audit-log` (nur `ROLE_SUPER_ADMIN`).

---

**Zurueck:** [02 - Domain-Rechenkern & Datenmodell](02-domain-rechenkern-und-datenmodell.md) | **Weiter:** [04 - Frontend, Styling & CSP](04-frontend-styling-und-csp.md)
