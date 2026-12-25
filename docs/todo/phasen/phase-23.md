# Phase 23: Kostenfreie Digitale Unterschrift fuer die Zeiterfassung (EES)

**Status:** `[ ]` Langfristig geplant (nach Phase 21)
**Fokus:** Kostenfreie, revisionssichere Einfache Elektronische Signatur (EES nach eIDAS, ohne kostenpflichtige Drittanbieter) fuer monatliche Zeiterfassungen mit konfigurierbarer Sichtbarkeit ueber alle Hierarchie-Ebenen.

---

## Checkliste

- [ ] **23A - Revisionssichere Monats-Signatur (EES + SHA-256-Snapshot-Hash)**
- [ ] **23B - Konfigurierbare Sichtbarkeit pro Organisation (Mitarbeiter, Leitung, Regionalleitung, Organisation)**
- [ ] **23C - Signatur-Nachweis in Web-Ansicht, Monats-/Sammel-PDF & Audit-Log**

---

## Detailanforderungen

### 23A: Kostenfreie Einfache Elektronische Signatur (EES)

- Mitarbeitende koennen ihre abgeschlossene Monats-Zeiterfassung direkt in der App digital unterzeichnen (bewusste Bestaetigungs-Checkbox + optional gezeichnete Unterschrift auf einem CSP-sicheren Canvas oder Namenszug).
- **Revisionssicherheit ohne externe Kosten:**
  - Beim Unterzeichnen wird ein unveraenderlicher Snapshot der Monatswerte gebildet und mit **SHA-256-Hash**, exaktem UTC-/Europe-Berlin-Zeitstempel, Benutzer-ID und Signatur-Metadaten in der Datenbank gespeichert (Multi-Plattform-Migration MariaDB/MySQL + SQLite).
  - Wird nachtraeglich eine Zeitkorrektur fuer diesen Monat durchgefuehrt, erkennt das System die Abweichung gegen den gespeicherten Hash automatisch, markiert die Signatur transparent als _"Nach Unterschrift geaendert - erneute Pruefung erforderlich"_ und protokolliert den Vorgang im Audit-Log.

### 23B: Konfigurierbare Sichtbarkeit je Organisation

- **Immer sichtbar:** Der unterzeichnende Mitarbeitende sieht seine eigene unterschriebene Zeiterfassung jederzeit.
- **Einstellbar in der Organisation:**
  - Sichtbarkeit fuer **Organisation** (Standard: aktiv).
  - Optional aktivierbar: Sichtbarkeit fuer zustaendige **Regionalleitung**.
  - Optional aktivierbar: Sichtbarkeit fuer zustaendige **Einrichtungsleitung**.
- Strikte serverseitige Durchsetzung in Web-Ansichten, Sammel-Uebersichten und PDF-Downloads.

### 23C: Darstellung in Web & PDF

- Ruhiger Signatur-Status (offen / unterschrieben / nach Unterschrift geaendert) in der Monats- und Sammel-Zeiterfassung.
- Sauberer Signatur-Block am Ende des Zeiterfassungs-PDFs (Dompdf, reines CSS 2.1) mit Name, Signatur-Zeitstempel, optionalem Unterschriftsbild und verkuerztem Pruef-Hash (inkl. der Logos aus Phase 21).

---

## Umsetzungsprotokoll (append-only)

_(Eintraege werden nach Abschluss der Teilphasen hier angehaengt.)_ .
