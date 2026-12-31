# Roadmap, Meilensteine & Arbeitsablauf (Antigravity / Chat)

## 1. Phasen-Index

Abgeschlossene Phasen sind unveraendert im Archiv abgelegt (ueber `.antigravityignore` vom Standard-Kontext ausgeschlossen, um Tokens zu sparen):

- **Phasen 0 bis 14H (Abgeschlossen):** [archiv/phase-00-bis-14.md](archiv/phase-00-bis-14.md)
- **Phase 15A bis 15E - Design-System, App Shell, Settings & Mobile (Abgeschlossen):** [archiv/phase-15.md](archiv/phase-15.md)
- **Phase 16A bis 16J - Startseiten, Gleitzeit, Homeoffice, Kalender, Zeiterfassung, Antraege & Nachtschichten (Abgeschlossen):** [archiv/phase-16.md](archiv/phase-16.md)
- **Phase 17A bis 17E - Idle-Timeout, Menuefuehrung, Einstellungsseiten, Wochenplan-Redesign & Dark Mode (Abgeschlossen):** [archiv/phase-17.md](archiv/phase-17.md)
- **Phase 18A/18B** (`docs/todo/archiv/phase-18.md`): QA Welle 2 - Native `node --test` TS-Unit-Tests sowie Playwright & `@axe-core` (Light & Dark Mode, CSP, Mobile 360px) direkt nach Phase 17E.
- **Phase 19** (`docs/todo/archiv/phase-19.md`): Mail-System 2.0 (Double-Opt-In bei Eigen-Aenderung & Fake->Echt, strenger System-Fallback, 1-aus-3-Absenderaufloesung, `mail_outbox` + Rate-Limits, optionaler Mandanten-/Einrichtungs-Cron mit Step-Up & `cron-job.org`-Vorlage, `docs/betrieb-und-cronjobs.md` + Spam-Guide fuer IONOS/Strato/Google/Microsoft/Brevo/Resend).
- **Phase 20** (`docs/todo/archiv/phase-20.md`): Flexibles Begriffs-System (SuperAdmin-Presets & eigene Bezeichnungen pro Organisation), optionale `Regionalleitung`, Anlage-Hierarchie, gesperrte Organisationswahl bei `/facilities/new`, aktivierbare Freigabekette fuer Einrichtungsleitungen sowie Personalmobilitaet (Versetzung, befristete Abordnung, Rollen-Aufstieg).
- **Phase 21** (`docs/todo/archiv/phase-21.md`): Organisations- & Einrichtungs-Logos (inkl. Transparenz in Web, Druck & PDF) sowie "Funktionsuebersicht" (Einrichtung, Region, Organisation) mit Filter, optionalem Profilbild, Drucken und PDF-Export.
- **Phase 22** (`docs/todo/archiv/phase-22.md`): Feinschliff & Betriebserweiterungen
- **Phase 23** (`docs/todo/archiv/phase-23.md`): Kostenfreie Digitale Unterschrift (EES + SHA-256-Hash) fuer Zeiterfassungen mit konfigurierbarer Sichtbarkeit je Ebene.
- **Phase 18C** (`docs/todo/archiv/phase-18.md`, **abgeschlossen**): QA Welle 3 (Pre-1.0-Haertung nach Feature-Freeze) - PHPStan Level 6 -> 8 (0 Baseline), `dead-code-detector`, `deprecation-rules`, N+1-Query-Guards, Domain-Coverage >= 90 %, `infection` Mutation-Tests.
- **Phase 24** (`docs/todo/archiv/phase-24.md`, **abgeschlossen**): Dienstplanung & Automatisierung 2.0 (Drag & Drop mit 4 Tausch-Modi, Zeitvorlagen-Stempel, Auto-Dauer mit Pflichtpause, 100-Schritt-Undo/Redo, zentrales Regel-Studio mit Regelvorlagen & flexiblen Zeitraeumen, Rollender Dienstplan, Neu-Auswuerfeln & Live-Anpassungs-Modus).
- **Phase 25** (`docs/todo/archiv/phase-25.md`, **abgeschlossen**): Dienstplan & Regel-Studio UX-Entruempelung (kompakte Ampel-/Code-Badges, vereinte Live-Besetzungspruefung direkt im Wochenplan, 3 klare Ansichtsmodi inkl. Druck & Aushang, lokaler Auto-Draft-Ausfallschutz, 5 ruhige Regel-Studio-Tabs, "Jeder Bereich einzeln", Sa/So, einheitliche Fairness-Limits, vereinte Tagesvorlagen & Ungespeichert-Schutz).
- **Phase 26** (`docs/todo/archiv/phase-26.md`, **`[x]` abgeschlossen**): Additive Rollen-Navigation, 4 Rollen-Cockpits & projektweiter UX-/Schutznetz-Feinschliff (26A-1, 26A-2, 26B, 26C, 26D erledigt; bereit zur Archivierung vor Phase 27).
- **Phase 27** (`docs/todo/archiv/phase-27.md`, **`[x]` abgeschlossen**): Alle 16 [P3]-Feinschliff-Punkte (27A und 27B) umgesetzt.
- **Phase 28** (`docs/todo/archiv/phase-28.md`, **`[x]` abgeschlossen**): Finales Pre-1.0-Hardening (28A Kiosk-/RBAC-/N+1-Bugs, 28B Wochenplan-Kontrast & WCAG 1.4.11/1.4.3, 28C-1 Sicherheit/RBAC/Crypto, 28C-2 Rechenkerne, EES-Integritaet, `2027-01-01`-Saldo & Concurrency) vollstaendig erledigt - bereit fuer finales NEON Delta-Verify, `composer check-release`, manuelle QA und Tag `v1.0.0`.
- **Phase 29** (`docs/todo/archiv/phase-29.md`, **`[x]` abgeschlossen**): Paranoia-Audit Vollbehebung (29A-29F: alle 62 Funde aus Etappe 1-4 plus 3 Live-Kiosk-Funde `K-01`..`K-03` behoben) - bereit zur Archivierung von `docs/todo/archiv/phase-29.md`, `composer check-release`, Tagging von `v1.0.0-rc.1` sowie abschliessenden Praxis-/Browser-/Kiosk-Abnahmetests.
- **Optionale Ideen / Merkblatt:** [09-optionale-ideen.md](09-optionale-ideen.md)

### Spaetere optionale Ausbaustufen (Backlog)

- [x] PHPStan-Upgrade von Level 6 auf Level 8 (siehe Phase 18C-1 & 18C-2 in `archiv/phase-18.md`, 0 Baseline, inkl. `shipmonk/dead-code-detector` & `phpstan/phpstan-deprecation-rules`)
- **Post-1.0 / Backlog (bewusst auf nach `1.0.0` verschoben):** Stempelquelle (`Kiosk` vs. `Browser/Mobil`) & optionaler Kiosk-Zwang fuer Vor-Ort-Dienste (siehe `09-optionale-ideen.md`)

---

## 2. Arbeitsregeln fuer Antigravity & neue Chats (3-Teile-Workflow)

1. **Kontext klein halten:** Pro Meilenstein immer frische Chats nutzen und ausschliesslich `GEMINI.md`, die aktuelle Briefing-Datei unter `.cache/antigravity/` sowie ggf. `docs/todo/phasen/phase-<nr>.md` einbinden.
2. **3-Teile-Workflow pro Meilenstein:**
   - **Teil 1 (`Helium High`):** Read-Only-Recherche -> `.cache/antigravity/<phase>-briefing.md`
   - **Teil 2 (`Neon High`):** Ausschliesslich Code, Migration, Tests, `composer check-all` (**19/19 OK**), `composer db-migrate` und `composer cache-clear` (keine Doku-Updates!)
   - **Teil 3 (`Helium High`):** Vollstaendige Synchronisierung aller betroffenen Handbuecher (`docs/benutzerhandbuch/`, `docs/entwickler/`, `docs/url-uebersicht.md`) sowie Anhaengen der erledigten Phase in `docs/todo/phasen/phase-<nr>.md` anhand von `git status` / `git diff`.
3. **Qualitaetsgate:** Details und Befehle stehen zentral in `GEMINI.md`. Keine PHPStan-Baseline, keine Befehlsverkettung (`&&`/`;`/`|`).
4. **Commit-Format:** Conventional Commits (`feat(scope): ...`, `fix(...)`, `docs(...)`) mit `[EN]` und `[DE]` Erklaerung, ausschliesslich ASCII-`-` und gerade Anfuehrungszeichen.
