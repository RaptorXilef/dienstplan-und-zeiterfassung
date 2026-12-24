# Phase 20: Flexible Organisations-Begriffe, Regionalleitung, Freigabekette & Personalmobilitaet

**Status:** `[ ]` Geplant (nach Phase 19)
**Fokus:** Branchenneutrale, frei anpassbare Ebenen-Bezeichnungen pro Organisation, optionale Rollenstufe `Regionalleitung`, vollstaendige Anlage-Hierarchie, gesperrte Organisationswahl bei Einrichtungsanlage, aktivierbare Freigabekette fuer Einrichtungsleitungen sowie Mitarbeiter-Versetzung, befristete Abordnung und Rollen-Aufstieg innerhalb einer Organisation.

---

## Checkliste

- [ ] **20A - Erweiterbares Begriffs-System (SuperAdmin-Presets & freie Anpassung pro Organisation)**
- [ ] **20B - Optionale Rolle `Regionalleitung` (`ROLE_REGIONAL_LEAD`), Anlage-Hierarchie & gesperrte Organisationswahl**
- [ ] **20C - Aktivierbare Freigabekette fuer Einrichtungsleitungen (1-n zustaendige Freigeber)**
- [ ] **20D - Personalmobilitaet: Dauerhafte Versetzung, befristete Abordnung & Rollen-Aufstieg**

---

## Detailanforderungen

### 20A: Branchenneutrales, flexibles Begriffs-System

- **Stabile Technik, freie Oberflaeche:**
  - Interne Datenbanktabellen, Routen, Rollen-Konstanten und PHP-Klassen bleiben stabil (`carrier`, `facility`, `regional_lead`). Ein nachtraegliches Umbenennen bricht niemals URLs, Berechtigungen oder Daten.
- **Globale Begriffsliste im SuperAdmin:**
  - Vordefinierte Presets (z. B. _Kita / Soziales_: `Traeger` / `Regionalbuero` / `Einrichtung`; _Unternehmen_: `Unternehmen` / `Region` / `Standort`; _Handel / Handwerk_: `Firma` / `Bezirk` / `Filiale`), die der SuperAdmin jederzeit um **eigene Begriffe** (Singular & Plural) erweitern kann.
- **Individuelle Bezeichnung pro Organisation (jederzeit aenderbar):**
  - Beim Anlegen und Bearbeiten einer Organisation legt der SuperAdmin/Admin oder die Organisation **selbst** die Bezeichnungen fuer alle 3 Ebenen fest (aus der Vorschlagsliste oder als eigene freie Bezeichnung, z. B. Ebene 1: `Traeger` / `Firma` / `Unternehmen`; Ebene 2: `Region` / `Regionalbuero` / `Niederlassung`; Ebene 3: `Kita` / `Einrichtung` / `Hort` / `Schule` / `Heizwerk` / `Buero` / `Baustelle`).
  - Die gewaehlten Bezeichnungen greifen konsistent in Navigation, Ueberschriften, Formularen, Berichten und PDFs im jeweiligen Organisations-Kontext.

### 20B: Optionale Rollenstufe `Regionalleitung`, Anlage-Hierarchie & `/facilities/new`

- **Neue optionale Rolle `ROLE_REGIONAL_LEAD` (Regionalleitung):**
  - Steht hierarchisch optional zwischen Organisation (`ROLE_CARRIER`) und Einrichtungsleitung (`ROLE_LEITUNG`).
  - Wird genau einer Organisation sowie **1 bis n Einrichtungen** dieser Organisation zugewiesen (Multi-Plattform-Migration MariaDB/MySQL + SQLite).
  - Gibt es keine Regionalleitung, bleibt die Organisation direkt ueber den Einrichtungen (100 % abwaertskompatibel).
- **Durchgaengige Konten-Anlage-Hierarchie (streng serverseitig RBAC-geprueft):**
  - **Organisation (`ROLE_CARRIER`)** darf anlegen: `Regionalleitung`, `Einrichtungsleitung`, `Dienstplaner`, `Mitarbeiter` (im eigenen Organisations-Scope).
  - **Regionalleitung (`ROLE_REGIONAL_LEAD`)** darf anlegen: `Einrichtungsleitung`, `Dienstplaner`, `Mitarbeiter` (strikt auf die eigenen zugewiesenen Einrichtungen begrenzt).
  - **Einrichtungsleitung (`ROLE_LEITUNG`)** darf anlegen: `Dienstplaner`, `Mitarbeiter` (strikt auf die eigene Einrichtung begrenzt).
- **Gesperrte Organisations-Auswahl bei neuer Einrichtung (`/facilities/new`):**
  - Wenn eine Organisation oder Regionalleitung eine neue Einrichtung anlegt, ist die eigene Organisation fest vorausgewaehlt und weder im UI noch serverseitig aenderbar (Regionalleitung wird der neu angelegten Einrichtung auf Wunsch/Standard direkt zugeordnet).
  - Nur `ROLE_ADMIN` und `ROLE_SUPER_ADMIN` duerfen die Organisation frei waehlen.

### 20C: Konfigurierbare Freigabekette fuer Einrichtungsleitungen

- **Aktivierbar / deaktivierbar:**
  - Organisations- oder Einrichtungs-Option _"Antraege und Aenderungen der Einrichtungsleitung muessen freigegeben werden"_.
  - Bei eigenstaendigen Einrichtungen ohne Organisation ist die Freigabepflicht automatisch inaktiv.
- **Zustaendige Freigeber (1 bis n Accounts):**
  - Pro Einrichtung (bzw. Einrichtungsleitung) koennen ein oder mehrere zustaendige **Regionalleitungs-** oder **Organisations-Accounts** als Freigeber festgelegt werden.
  - Reicht eine Einrichtungsleitung eigene Antraege (Urlaub, Abwesenheit, Zeitkorrektur) oder relevante Aenderungen ein, werden ausschliesslich die zustaendigen Freigeber (In-App + optional E-Mail) benachrichtigt und duerfen genehmigen oder ablehnen (mit Audit-Protokoll).

### 20D: Personalmobilitaet & Rollen-Aufstieg innerhalb der Organisation

- **Dauerhafter Einrichtungswechsel (Versetzung):**
  - Organisation oder zustaendige Regionalleitung kann einen Mitarbeitenden zu einem gewaehlten **Stichtag** von Einrichtung A in Einrichtung B derselben Organisation versetzen.
  - Historische Dienstplaene, Zeiterfassungen und Jahresberichte in Einrichtung A bleiben unveraendert erhalten; ab Stichtag ist der Mitarbeitende in Einrichtung B aktiv (optional mit sauberem Uebertrag von Resturlaub/Ueberstunden-Startsaldo).
  - Das bestehende Benutzerkonto (`app_user`, inkl. Login, Passwort, TOTP, Passkeys) bleibt unterbrechungsfrei erhalten und wechselt automatisch auf Einrichtung B.
- **Befristeter Wechsel / Abordnung / Aushilfe (`von - bis`):**
  - Zuweisung eines Mitarbeitenden fuer einen definierten Zeitraum an eine andere Einrichtung derselben Organisation (mit automatischer Rueckkehr zur Stamm-Einrichtung nach Fristablauf).
  - Klare Kennzeichnung im Wochenplan beider Einrichtungen und Schutz vor ungewollten Doppelbuchungen im selben Zeitraum.
- **Rollen-Aufstieg innerhalb der Organisation:**
  - Saubere Hochstufung eines bestehenden Kontos (`Mitarbeiter` / `Dienstplaner` -> `Einrichtungsleitung` -> `Regionalleitung` -> `Organisation`) ohne Verlust von Login-Daten, MFA/Passkeys oder historischen Zeiterfassungen.
  - Wahlweise Beibehaltung der Mitarbeiter-Verknuepfung (z. B. mitarbeitende Leitung) oder saubere Entkopplung bei freigestellter Leitung/Regionalleitung/Organisation, vollstaendig im Audit-Log protokolliert.

---

## Umsetzungsprotokoll (append-only)

_(Eintraege werden nach Abschluss der Teilphasen hier angehaengt.)_ .
