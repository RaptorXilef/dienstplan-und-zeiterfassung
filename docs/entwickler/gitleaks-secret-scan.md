# Secret-Scanning mit Gitleaks (Lokal & GitHub Actions)

Diese Anleitung beschreibt Einrichtung, lokale Ausfuehrung und den sicheren Umgang mit Treffern von **Gitleaks** im Projekt **"Dienstplan & Zeiterfassung"**.

---

## 1. Zweck & Abgrenzung

Gitleaks durchsucht die gesamte Git-Historie sowie aktuelle Aenderungen nach versehentlich eingecheckten Geheimnissen (z. B. `APP_ENCRYPTION_KEY`, Passwoertern, API-Keys, OAuth-Tokens oder Zugangsdaten aus `.env.prod.local`).

- **In GitHub Actions (`.github/workflows/ci.yml`):** Laeuft automatisch bei jedem Push/PR im Job `security-audit` ueber die Open-Source-CLI (`gitleaks detect --source . --no-banner --redact -v`).
- **Lokal:** Laesst sich jederzeit gezielt ueber `composer check-secrets` (gesamtes Repo) oder `composer check-secrets-staged` (nur gestagte Aenderungen) starten.
- **Bewusst ausserhalb von `composer check-all`:** Damit das lokale 18-Schritte-Quality-Gate unabhaengig von einer globalen `gitleaks`-Installation auf jedem Entwicklungsrechner laeuft.

---

## 2. Installation unter Windows

1. PowerShell oeffnen und Gitleaks ueber `winget` installieren:

   ```powershell
   winget install --id=Gitleaks.Gitleaks -e
   ```

2. PowerShell **einmal komplett schliessen** und ein neues Fenster oeffnen, damit die aktualisierte `PATH`-Variable geladen wird.
3. Installation pruefen:

   ```powershell
   gitleaks version
   ```

   Erwartetes Ergebnis: Ausgabe der installierten Versionsnummer (z. B. `8.30.1`).

**Aktualisieren:**

```powershell
winget upgrade --id=Gitleaks.Gitleaks -e
```

---

## 3. Scan lokal ausfuehren

Im Projektstamm (`C:\xampp\htdocs\dienstplan-und-zeiterfassung`):

```powershell
composer check-secrets
```

_(Entspricht `gitleaks detect --source . --no-banner --redact -v`.)_

Fuer einen schnellen Vorab-Check ausschliesslich der aktuell gestagten Dateien vor einem Commit:

```powershell
composer check-secrets-staged
```

**Bedeutung der Flags:**

- `--source .`: Prueft das aktuelle Repository inklusive Git-Historie.
- `--no-banner`: Kompakte Ausgabe ohne ASCII-Banner.
- `--redact`: Schwaerzt erkannte Werte als `REDACTED`, damit keine Geheimnisse im Klartext im Terminal oder CI-Log landen.
- `-v`: Zeigt Datei, Commit-Hash, Zeilennummer, Regel (`RuleID`) und eindeutigen `Fingerprint` an.

Erfolgreiches Ergebnis: `no leaks found` (Exit-Code `0`).

---

## 4. Umgang mit Treffern (Echte Secrets vs. Fehlalarme)

Sobald Gitleaks Treffer meldet (Exit-Code `1`), muss **jeder einzelne Treffer** geprueft und eindeutig eingeordnet werden:

### Fall A: Echtes Secret gefunden (NIEMALS ignorieren!)

Betrifft z. B. echte Passwoerter, produktive `APP_ENCRYPTION_KEY`-Werte, Mailserver-/OAuth-Zugangsdaten oder FTP-/Server-Secrets:

1. Zugangsdaten bzw. Schluessel **sofort beim Anbieter oder auf dem Zielserver rotieren/widerrufen**.
2. Secret aus den aktuellen Dateien entfernen (Produktionswerte gehoeren ausschliesslich in `.env.prod.local` auf dem Server oder in GitHub Secrets).
3. Falls das Secret bereits in aelteren Commits liegt, die Git-Historie bereinigen (z. B. per `git filter-repo`) und den bereinigten Stand erst nach erfolgter Rotation pushen.
4. **Niemals** echte Secrets ueber `.gitleaksignore` verstecken.

### Fall B: Verifizierter Fehlalarm (False Positive)

Typische harmlose Treffer in Symfony-Projekten:

- Synthetische Test-Keys in `tests/` (z. B. `DatabaseFieldEncryptorTest`, `MailConfigurationWorkflowTest`, `DeployMigrationEndpointTest`, `SetupTokenPolicyTest`)
- Oeffentliche Standard-Testvektoren (z. B. RFC-6238-TOTP-Vektoren in `TotpServiceTest`)
- Dokumentations-Beispiele und `.env*.example`-Vorlagen
- Lokaler Dev-Standardwert in `.env.dev` (solange niemals produktiv genutzt)

**Vorgehen zum gezielten Freigeben ueber `.gitleaksignore`:**

1. Datei `.gitleaksignore` im Projektstamm oeffnen (oder neu anlegen).
2. Pro geprueftem Fehlalarm exakt die von Gitleaks ausgegebene **`Fingerprint:`**-Zeile eintragen (eine Zeile pro Treffer, Schema `<commit-hash>:<dateipfad>:<rule-id>:<zeilennummer>`):

   ```text
   # Verified false positives: synthetic test fixtures & example placeholders
   <commit-hash>:<pfad/zur/datei>:<rule-id>:<zeile>
   ```

3. Erneut pruefen:

   ```powershell
   composer check-secrets
   ```

   Erwartetes Ergebnis: `no leaks found` (Exit-Code `0`).

**Hinweis zur Sicherheit von `.gitleaksignore`:** Ein Fingerprint schaltet ausschliesslich diese eine historische Commit-Zeile frei. Alle kuenftigen Commits und neuen Dateien bleiben weiterhin zu 100 % geschuetzt.

**Optional (`.gitleaks.toml`):** Nur wenn wiederkehrende kuenftige Test-Muster systematisch Fehlalarme erzeugen, kann zusaetzlich eine `.gitleaks.toml` mit `[extend]` und `useDefault = true` angelegt werden, die eng begrenzte Test-Pfade oder konkrete Dummy-Regexes ausnimmt - niemals pauschal `src/` oder `.env*`.

---

## 5. CI- & Release-Integration

- **`.github/workflows/ci.yml` (Job `security-audit`):**
  Laedt die gepinnte Open-Source-Gitleaks-CLI mit SHA-256-Pruefsumme herunter und fuehrt `gitleaks detect --source . --no-banner --redact -v` ueber die gesamte Git-Historie (`fetch-depth: 0`) aus.
- **`.github/workflows/release.yml` (`exclude:`):**
  Enthaelt `**/.gitleaks*`, damit `.gitleaksignore` und eine eventuelle `.gitleaks.toml` nicht auf den Produktivserver ausgerollt werden.
