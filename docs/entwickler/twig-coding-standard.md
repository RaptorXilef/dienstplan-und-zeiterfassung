## Twig Coding Standard & `twig-cs-fixer`

Alle Templates unter `templates/` folgen dem offiziellen Symfony-/Twig-3-Standard und werden automatisch durch `composer lint-twig` (Syntax & Deprecations) sowie `composer twig-cs-check` (`vincentlanglet/twig-cs-fixer`, automatisch Teil von `composer check-all`) geprueft.

### Verbindliche Regeln im Projekt (`.twig-cs-fixer.dist.php`)

- **Einrueckung:** 2 Leerzeichen (`IndentRule(spaceRatio: 2)`, konsistent zu `.editorconfig` und `.vscode/settings.json`).
- **Cache-Pfad:** `.cache/twig-cs-fixer.cache` (in `.gitignore` und `.github/workflows/release.yml` ausgeschlossen).
- **Modernes `include()` statt `{% include %}` (`IncludeFunctionRule`):**
  - **Neu (Standard):**

    ```twig
    {{ include('_partials/_nav_icon.html.twig', {icon: 'lock'}, with_context = false) }}
    ```

  - **Alt (nicht mehr verwenden):**

    ```twig
    {% include '_partials/_nav_icon.html.twig' with {icon: 'lock'} only %}
    ```

  - _Hinweis zu Sicherheit & CSP:_ Die Twig-Funktion `include()` liefert HTML bereits sicher aus - es wird **niemals** `|raw` benoetigt.
- **Einheitliche Formatierung:**
  - Keine Leerzeichen direkt nach `{` oder vor `}` in einzeiligen Hashes (`{icon: 'lock'}`).
  - Abschliessendes Komma (`trailing comma`) bei mehrzeiligen Hashes, Arrays und Parameterlisten.
  - Keine unnoetigen Anfuehrungszeichen um einfache Hash-Keys (`{totpEnabled: false}` statt `{'totpEnabled': false}`).
  - Genau ein Leerzeichen vor `#}` in Twig-Kommentaren (`{# Abschnitt #}`).

### Composer-Befehle

- `composer twig-cs-check`: Prueft alle Templates unter `templates/` ohne Dateien zu veraendern (laeuft automatisch in `composer check-all` und GitHub Actions CI).
- `composer twig-cs-fix`: Behebt automatisch fixbare Formatierungsregeln in `templates/` (bewusst ausserhalb von `composer fix-all`).

### Regel bei Bedarf spaeter gezielt anpassen (Kurzreferenz)

Falls eine Regel in `.twig-cs-fixer.dist.php` spaeter einmal angepasst oder deaktiviert werden soll:

- Regel-Option ueberschreiben: `$ruleset->overrideRule(new IndentRule(spaceRatio: 2));` - Regel komplett abschalten: `$ruleset->removeRule(KlassenName::class);` (in VS Code ggf. `Strg + .` auf dem Klassennamen fuer den passenden `use`-Import nutzen).
