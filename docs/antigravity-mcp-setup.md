# Antigravity MCP-Einrichtung (Serena MCP fuer PHP & TypeScript)

Diese Anleitung beschreibt die vollstaendige, kostenlose Einrichtung von **Serena MCP (`oraios/serena`)** unter Windows fuer **Antigravity** im Projekt **"Dienstplan & Zeiterfassung"** (Symfony 7.4 / PHP 8.3 Target + TypeScript 7 unter `assets/`).

---

## 1. Zweck & Vorteile im Projekt

Ohne Language-Server-Unterstuetzung (LSP) muessen KI-Agenten fuer Klassendefinitionen, Methodensignaturen und Aufrufer haeufig ganze Dateien per Textsuche einlesen. **Serena MCP** stellt Antigravity gezielte semantische Code-Werkzeuge bereit:

- **PHP & TypeScript in einem Server:** Indiziert sowohl `src/` / `tests/` (PHP via Intelephense Free oder Phpactor) als auch `assets/` (TypeScript).
- **Sparsamer `--context ide`-Modus:** Blendet doppelte Dateisystem- und Shell-Tools aus, sodass nur kompakte Symbol-Werkzeuge (`get_symbols_overview`, `find_symbol`, `find_referencing_symbols`) im Agenten-Kontext liegen.
- **Keine Konflikte mit bestehendem Setup:** Laeuft als isolierter MCP-Hintergrundprozess - dein lokales XAMPP (PHP 8.5/8.6) und bestehende VS-Code-Extensions (`Intelephense`, `Error Lens`, `Xdebug`, `PHP-CS-Fixer`) bleiben komplett unberuehrt.
- **0 EUR Kosten (Open Source):** Keine kostenpflichtige IDE-Lizenz erforderlich.

---

## 2. Voraussetzungen & Repository-Hygiene

Voraussetzungen unter Windows:

- Vorhandenes **Node.js** (im Projekt bereits vorhanden, `>= 26`) und **Git**.
- **uv** (Python-Paket- und Tool-Runner, Installation siehe Abschnitt 3).

Stelle sicher, dass der lokale Serena-Ordner `.serena/` (Projektkonfiguration und Symbol-Index) niemals committet, nicht durch Such-Tools als Kontextballast eingelesen und niemals auf den Produktivserver ausgerollt wird:

1. **`.gitignore`:**

   ```gitignore
   .serena/
   ```

2. **`.antigravityignore`:**

   ```gitignore
   .serena/
   ```

3. **`.github/workflows/release.yml`** (im Abschnitt `exclude:` des FTPS-Deployments):

   ```yaml
   **/.serena/**
   ```

---

## 3. `uv` unter Windows installieren (2 Varianten)

Serena wird ueber `uvx` (Bestandteil von `uv`) in einer isolierten Umgebung gestartet, ohne eine globale Python-Installation vorauszusetzen.

### Variante A: Installation per `winget` (bevorzugt / empfohlen)

Oeffne **PowerShell** (normales Benutzerkonto genuegt, keine Admin-Rechte erforderlich) und fuehre aus:

```powershell
winget install --id=astral-sh.uv -e
```

Vorteil: `uv` laesst sich spaeter zentral ueber `winget upgrade --id=astral-sh.uv -e` aktuell halten.

### Variante B: Installation per offiziellem PowerShell-Skript (Alternative ohne `winget`)

Falls `winget` auf dem Rechner nicht verfuegbar oder gesperrt ist, fuehre in **PowerShell** stattdessen das offizielle Installationsskript aus:

```powershell
powershell -ExecutionPolicy ByPass -c "irm [https://astral.sh/uv/install.ps1](https://astral.sh/uv/install.ps1) | iex"
```

### Pruefung nach der Installation (beide Varianten)

Schliesse das PowerShell-Fenster nach der Installation **einmal komplett** und oeffne ein **neues** PowerShell-Fenster, damit die aktualisierte `PATH`-Variable geladen wird. Pruefe anschliessend:

```powershell
uvx --version
```

Erwartetes Ergebnis: Eine ausgegebene Versionsnummer (z. B. `uvx 0.x.x`).

---

## 4. Projekt initialisieren & vor-indizieren

Wechsle im neuen PowerShell-Fenster in das Projektverzeichnis und starte die einmalige Vor-Indizierung:

```powershell
cd C:\xampp\htdocs\dienstplan-und-zeiterfassung
uvx --from git+[https://github.com/oraios/serena](https://github.com/oraios/serena) serena project index
```

**Hinweis zum ersten Lauf & Sprachauswahl:**

- `uvx` laedt Serena und die benoetigten Abhaengigkeiten einmalig in den lokalen Cache (Dauer ca. 1-3 Minuten).
- PHP wird automatisch als Hauptsprache erkannt. Danach fragt Serena interaktiv nach zusaetzlichen Language Servern - beantworte die Auswahl fuer dieses Projekt exakt so:

```text
Which additional language servers do you want to enable?
Enable typescript (3.02% of source files)? [y/N] y
Enable astro (3.02% of source files)? [y/N] n
Enable svelte (3.02% of source files)? [y/N] n
Enable vue (3.02% of source files)? [y/N] n
```

_(Begruendung: `assets/` nutzt striktes Vanilla-TypeScript; Astro, Svelte und Vue werden im Projekt nicht eingesetzt und wuerden nur unnoetige Language Server starten.)_

Danach erstellt Serena den lokalen Ordner `.serena/` samt `.serena/project.yml` und baut den Symbol-Index fuer PHP und TypeScript auf.

Pruefung:

```powershell
git status
```

`.serena/` darf in `git status` **nicht** als ungetrackte Datei auftauchen.

---

## 5. Projektkonfiguration pruefen (`.serena/project.yml`)

Oeffne die erzeugte Datei `.serena/project.yml` und kontrolliere, dass beide Projektsprachen sowie der `.gitignore`-Schutz aktiv sind (damit `vendor/`, `node_modules/`, `var/` und `.cache/` nicht unnoetig indiziert werden):

```yaml
languages:
  - php
  - typescript
ignore_all_files_in_gitignore: true
```

- Falls eine der beiden Sprachen fehlt, ergaenze sie in `languages:` und fuehre `uvx --from git+https://github.com/oraios/serena serena project index` erneut aus.
- **PHP-Backend (Intelephense vs. Phpactor):** Standardmaessig nutzt Serena fuer PHP Intelephense Free (sehr schnell fuer Definitionen, Referenzen, Hover und Symbole). Wer zusaetzlich kostenlose Interface-Implementierungssuche fuer `src/Contracts/` bevorzugt, kann in `.serena/project.yml` statt `php` alternativ `php_phpactor` pruefen.
- **Optional - Browser-Dashboard abschalten:** Oeffnet Serena beim Start automatisch ein lokales Status-Dashboard im Browser, laesst sich dies in `%USERPROFILE%\.serena\serena_config.yml` ueber `web_dashboard: false` dauerhaft deaktivieren.

---

## 6. Serena MCP in Antigravity einbinden (`--context ide`)

Die globale MCP-Konfigurationsdatei von Antigravity liegt unter:

```text
%USERPROFILE%\.gemini\config\mcp_config.json
```

1. Oeffne die Datei in einem Editor (z. B. per PowerShell `notepad "$env:USERPROFILE\.gemini\config\mcp_config.json"`).
2. Fuege den `serena`-Server unter `"mcpServers"` hinzu (Vorwaerts-Schraegstriche `C:/...` im Pfad sind in JSON unter Windows am stabilsten):

```json
{
  "mcpServers": {
    "serena": {
      "command": "uvx",
      "args": [
        "--from",
        "git+https://github.com/oraios/serena",
        "serena",
        "start-mcp-server",
        "--context",
        "ide",
        "--project",
        "C:/xampp/htdocs/dienstplan-und-zeiterfassung"
      ]
    }
  }
}
```

_(Falls bereits weitere MCP-Server in `"mcpServers"` eingetragen sind, den `"serena": { ... }`-Block einfach mit Komma getrennt ergaenzen.)_

3. Speichere `mcp_config.json` und lade das Antigravity-Fenster neu: `Strg + Shift + P` -> **Developer: Reload Window**.

### Funktionspruefung in Antigravity

Oeffne in Antigravity die Projektansicht (**Projects -> `dienstplan-und-zeiterfassung`**):

- In der Token-Aufschluesselung erscheint **`Mcp Tools`** (bei Serena 2.x mit `REPL`-Interface typischerweise sehr kompakt mit ~`13 tokens` / `0.1%`).
- Beim ersten Start oeffnet sich standardmaessig das lokale Serena-Dashboard (`http://127.0.0.1:24282/dashboard/index.html`) und zeigt `Active Project: dienstplan-und-zeiterfassung`, `Context: ide` sowie `Language Servers: php, typescript`.
- **Browser-Popup abschalten (optional):** Im Dashboard auf **Edit Global Serena Config** klicken (`%USERPROFILE%\.serena\serena_config.yml`) und `web_dashboard_open_on_launch: false` setzen.
- **Sicherheitshinweis (`[untrusted]`):** Der Status `[untrusted]` im Serena-Dashboard darf bewusst bestehen bleiben, damit Serena primaer fuer semantische LSP-Suchen genutzt wird und die Terminal-Allowlist in Antigravity massgeblich bleibt.
- **Optional (Tool-Berechtigungen):** Falls Antigravity im Review-Modus beim ersten Aufruf nach einer Freigabe fuer Serena-Tools fragt, lassen sich diese unter **Settings -> Permissions -> Tool permissions -> MCP tools** gezielt erlauben.

---

## 7. Laufender Betrieb, Re-Indizierung & Updates

- **Im Alltag:** Serena aktualisiert Aenderungen an bearbeiteten Dateien automatisch ueber die Language Server.
- **Nach groesseren Branch-Wechseln oder Refactorings:** Bei Bedarf den Index einmal frisch aufbauen:

  ```powershell
  cd C:\xampp\htdocs\dienstplan-und-zeiterfassung
  uvx --from git+https://github.com/oraios/serena serena project index
  ```

- **Serena aktualisieren:** Da `uvx` Git-Pakete lokal zwischenspeichert, laedt `--refresh` die neueste Version:

  ```powershell
  uvx --refresh --from git+https://github.com/oraios/serena serena --help
  ```

- **`uv` aktualisieren:**
  - Bei Variante A (`winget`): `winget upgrade --id=astral-sh.uv -e`
  - Bei Variante B (Skript): `uv self update`

---

## 8. Fehlerbehebung (Windows)

| Symptom                                                                            | Ursache                                                                                                              | Loesung                                                                                                                                                                                                                                |
| :--------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `WARNING ... Unhandled method 'indexingStarted' / 'indexingEnded'` beim Indizieren | Harmlose Status-Benachrichtigungen des PHP-Language-Servers (Intelephense), fuer die `solidlsp` keinen Handler nutzt | Ignorieren, solange `Indexed files per language:` und `100%` erscheinen.                                                                                                                                                               |
| Antigravity meldet `spawn uvx ENOENT` / `uvx` nicht gefunden                       | Antigravity erbt den aktualisierten Benutzer-`PATH` nicht                                                            | In PowerShell `where.exe uvx` ausfuehren (meist `C:\Users\<NAME>\.local\bin\uvx.exe` bzw. WinGet-Links-Ordner) und den absoluten Pfad mit Vorwaerts-Schraegstrichen (`C:/.../uvx.exe`) als `"command"` in `mcp_config.json` eintragen. |
| Sehr lange Start- oder Indizierungszeit                                            | Windows Defender prueft viele kleine Cache-Dateien                                                                   | Projekt-Cache (`.serena/`) und `%LOCALAPPDATA%\uv` ggf. in den Defender-Ausschluesse-Einstellungen beruecksichtigen.                                                                                                                   |
| Zu viele doppelte Tools im Agenten-Kontext                                         | `--context ide` fehlt in `args`                                                                                      | In `mcp_config.json` pruefen, dass `"--context", "ide"` in `args` steht, danach **Developer: Reload Window**.                                                                                                                          |
| `.serena/` erscheint in `git status`                                               | Eintrag in `.gitignore` fehlt                                                                                        | `.serena/` in `.gitignore` ergaenzen (sowie in `.antigravityignore` und `.github/workflows/release.yml`).                                                                                                                              |

---

## 9. Zusammenspiel mit dem 3-Teile-Workflow (`GEMINI.md`)

- **Teil 1 (Briefing, `Helium High`):** Nutzt Serena-Symbolsuche (`find_symbol`, `find_referencing_symbols`, `get_symbols_overview`) fuer praezise Klassen-, Interface- und Aufrufer-Recherchen und schreibt `.cache/antigravity/<phase>-briefing.md`.
- **Teil 2 (Implementierung, `Neon High`):** Prueft bei Bedarf Signaturen und Referenzen ueber Serena vor `composer check-all`, um unnoetige Korrekturschleifen zu vermeiden.
- **Teil 3 (Dokumentation, `Helium High`):** Aktualisiert `docs/` rein auf Basis von `git status` / `git diff`.
