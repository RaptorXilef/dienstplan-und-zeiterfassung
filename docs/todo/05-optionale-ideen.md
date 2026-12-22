# Optionale Ideen & spaetere Erweiterungen (Merkblatt)

> **Hinweis:** Diese Datei dokumentiert bewusst **optionale Ideen, die vorerst zurueckgestellt** wurden und aktuell **nicht** Teil der aktiven Umsetzungs-Roadmap sind. Sie dienen als fachliches Merkblatt fuer spaetere Ausbaustufen.

---

## 1. Stempelquelle & optionaler Kiosk-Zwang fuer Vor-Ort-Dienste _(optional / vorerst zurueckgestellt)_

### Fachliche Idee

In Einrichtungen mit eigenem Stempeluhr-Kiosk (Tablet oder PC im Eingangsbereich) kann kuenftig der Wunsch aufkommen, fuer regulaere Vor-Ort-Dienste transparent nachzuvollziehen, ueber welchen Kanal gestempelt wurde, oder das Vor-Ort-Stempeln optional auf den Einrichtungs-Kiosk zu begrenzen - strikt DSGVO-konform und ohne Ueberwachungsmechanismen.

### Vorgesehene Bausteine (bei spaeterer Umsetzung)

1. **Transparentes Stempelquellen-Badge in der Team-Stempeluhr (`/facilities/{facilityId}/time-tracking/overview`):**
   - Erfasst pro Arbeitsblock bzw. Stempelung ausschliesslich die technische Kanal-Kategorie **`Kiosk`** vs. **`Browser/Mobil`** vs. **`Homeoffice`** (z. B. kleines ruhiges Variante-A-Badge neben dem Arbeitsblock in der Leitungs-Uebersicht).
   - Vollstaendig DSGVO-konform: Speichert weder GPS-Koordinaten noch IP-Adressen, Geraete-Fingerprints oder Bewegungsprofile.
2. **Optionaler Einrichtungsschalter `"Vor-Ort-Stempeln nur am Kiosk"` (Traeger-/Einrichtungs-gesteuert):**
   - Konfigurierbar nach dem bekannten Vererbungsmodell (Traeger-Standard + optionale Einrichtungs-Ueberschreibung unter `/facilities/{facilityId}/settings`, Standard: **deaktiviert**).
   - Wenn aktiviert, duerfen regulaere `Vor Ort`-Arbeitsbloecke nur noch ueber eine freigeschaltete Kiosk-Sitzung (`/kiosk/{facilityId}/punch`) gestempelt werden; der private Browser zeigt statt der Vor-Ort-Stempelbuttons einen ruhigen Hinweis auf den Einrichtungs-Kiosk.
   - **Automatische Ausnahme fuer genehmigtes Homeoffice:** Mitarbeitende mit freigeschaltetem `Homeoffice / Telearbeit` (`remoteWorkAllowed = true`) koennen Homeoffice-Bloecke weiterhin regulaer ueber den eigenen Browser stempeln.
   - **Individuelles Mitarbeiter-Flag `"Mobiles Stempeln erlaubt"`:** Optionales Flag im Mitarbeiterprofil (z. B. fuer Einrichtungsleitung, IT, Springer, Aussentermine oder Begleitung von Ausfluegen), um gezielt Ausnahmen fuer mobiles Vor-Ort-Stempeln zuzulassen.

### Warum GPS-Geofencing, IP-Whitelisting und MAC-Adressen bewusst NICHT verfolgt werden

- **MAC-Adressen (Browser-Grenzen):** Moderne Webbrowser geben aus Sicherheits- und Datenschutzgruenden grundsaetzlich **keine** Netzwerk- oder Geraete-MAC-Adressen an Webanwendungen heraus.
- **IP-Whitelisting (dynamische DSL-/Mobilfunk-IPs):** Viele Kitas und Schulen arbeiten hinter dynamischen DSL-/Kabel- oder LTE-Anschluessen ohne feste oeffentliche IPv4-Adresse; eine IP-Sperre fuehrt nach Router-Neustarts oder Zwangstrennungen zu vermeidbaren Aussperrungen im Fruehdienst.
- **GPS-Geofencing (Desktop-Ungenauigkeit & Verhaeltnismaessigkeit):** Desktop-PCs und WLAN-Tablets ohne GPS-Modul liefern haeufig Abweichungen von mehreren hundert Metern bis Kilometern. Zudem ist eine Standortueberwachung von Beschaeftigten nach **§ 26 BDSG** und Art. 5 Abs. 1 lit. c DSGVO (Datenminimierung / Erforderlichkeit) im Kita- und Schulumfeld datenschutzrechtlich regelmaessig unverhaeltnismaessig, wenn ein einfacher geraetegebundener Einrichtungs-Kiosk (`kiosk_device_id`) denselben Zweck ohne Standortdaten erfuellt.
