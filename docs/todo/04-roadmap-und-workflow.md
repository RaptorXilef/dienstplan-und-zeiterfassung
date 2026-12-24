# Roadmap, Meilensteine & Arbeitsablauf (Antigravity / Chat)

## 1. Phasen-Index

Abgeschlossene Phasen sind unveraendert im Archiv abgelegt (ueber `.antigravityignore` vom Standard-Kontext ausgeschlossen, um Tokens zu sparen):

- **Phasen 0 bis 14H (Abgeschlossen):** [archiv/phase-00-bis-14.md](archiv/phase-00-bis-14.md)
- **Phase 15A bis 15E - Design-System, App Shell, Settings & Mobile (Abgeschlossen):** [archiv/phase-15.md](archiv/phase-15.md)
- **Phase 16A bis 16J - Startseiten, Gleitzeit, Homeoffice, Kalender, Zeiterfassung, Antraege & Nachtschichten (Abgeschlossen):** [archiv/phase-16.md](archiv/phase-16.md)
- **Phase 17A bis 17E - Idle-Timeout, Menuefuehrung, Einstellungsseiten, Wochenplan-Redesign & Dark Mode (Aktiv):** [phasen/phase-17.md](phasen/phase-17.md)
- **Phase 18 (18A bis 18C) - QA Wave 2 & Wave 3: TS Unit Tests, Playwright/WCAG (Light & Dark) & Backend Hardening (Geplant nach Phase 17E):** [phasen/phase-18.md](phasen/phase-18.md)
- **Optionale Ideen / Merkblatt:** [09-optionale-ideen.md](09-optionale-ideen.md)

### Spaetere optionale Ausbaustufen (Backlog)

- [ ] PHPStan-Upgrade von Level 6 auf Level 8 (siehe Phase 18C in `phasen/phase-18.md`, nach Feature-Abschluss)
- [ ] Stempelquelle (`Kiosk` vs. `Browser/Mobil`) & optionaler Kiosk-Zwang fuer Vor-Ort-Dienste (siehe `09-optionale-ideen.md`)

---

## 2. Arbeitsregeln fuer Antigravity & neue Chats (3-Teile-Workflow)

1. **Kontext klein halten:** Pro Meilenstein immer frische Chats nutzen und ausschliesslich `GEMINI.md`, die aktuelle Briefing-Datei unter `.cache/antigravity/` sowie ggf. `docs/todo/phasen/phase-17.md` einbinden.
2. **3-Teile-Workflow pro Meilenstein:**
   - **Teil 1 (`Helium High`):** Read-Only-Recherche -> `.cache/antigravity/<phase>-briefing.md`
   - **Teil 2 (`Neon High`):** Ausschliesslich Code, Migration, Tests, `composer check-all` (**18/18 OK**), `composer db-migrate` und `composer cache-clear` (keine Doku-Updates!)
   - **Teil 3 (`Helium High`):** Vollstaendige Synchronisierung aller betroffenen Handbuecher (`docs/benutzerhandbuch/`, `docs/entwickler/`, `docs/url-uebersicht.md`) sowie Anhaengen der erledigten Phase in `docs/todo/phasen/phase-17.md` anhand von `git status` / `git diff`.
3. **Qualitaetsgate:** Details und Befehle stehen zentral in `GEMINI.md`. Keine PHPStan-Baseline, keine Befehlsverkettung (`&&`/`;`/`|`).
4. **Commit-Format:** Conventional Commits (`feat(scope): ...`, `fix(...)`, `docs(...)`) mit `[EN]` und `[DE]` Erklaerung, ausschliesslich ASCII-`-` und gerade Anfuehrungszeichen.
