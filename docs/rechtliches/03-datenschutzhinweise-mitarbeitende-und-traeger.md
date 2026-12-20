# Datenschutzhinweise fuer Mitarbeitende und Nutzer (Art. 13 und 14 DSGVO)

> **Status: ENTWURF ZUR JURISTISCHEN PRUEFUNG**
> Diese Hinweise sind fuer die interne Information der Beschaeftigten durch den jeweiligen Kita-Traeger (Verantwortlicher) gedacht und koennen ergaenzend zur oeffentlichen Datenschutzerklaerung (`/datenschutz`) ausgehaendigt oder im Intranet hinterlegt werden.

---

## 1. Wer ist fuer die Datenverarbeitung verantwortlich?

Verantwortlicher im Sinne der DSGVO ist Ihr Arbeitgeber / Traeger:

- **Name des Traegers:** `[NAME DES KITA-TRAEGERS]`
- **Anschrift:** `[STRASSE, PLZ, ORT]`
- **Kontakt:** `[E-MAIL / TELEFON]`
- **Datenschutzbeauftragte/r:** `[NAME UND E-MAIL DES/DER DSB, SOFERN BENANNT]`

Die technische Bereitstellung der Webanwendung **"Dienstplan & Zeiterfassung"** erfolgt im Auftrag des Traegers durch einen vertraglich verpflichteten Auftragsverarbeiter (Art. 28 DSGVO) auf Servern in Deutschland.

---

## 2. Welche Daten werden verarbeitet und zu welchem Zweck?

Wir verarbeiten Ihre personenbezogenen Daten ausschliesslich fuer die Durchfuehrung des Beschaeftigungsverhaeltnisses in der Einrichtung:

1. **Dienst- und Einsatzplanung:**
   - Name, Kurzname im Dienstplan, Bereichs-/Gruppenzuordnung, Qualifikationen und Zusatzfunktionen (z. B. Fachkraft, Sprachfachkraft, Brandschutz), Vertragsstunden und Arbeitszeitmodelle, geplante Schichten sowie Tagesereignisse (z. B. MPA, Elterngespraeche, Springen).
2. **Arbeitszeiterfassung, Pausen- und Ruhezeitpruefung (Stempeluhr & Kiosk):**
   - Gestempelte und abgerechnete Arbeits- und Pausenzeiten, gesetzliche Pausenberechnung (ArbZG / JArbSchG - hierfuer wird das Geburtsdatum benoetigt), Begruendungen fuer frueheren Arbeitsbeginn, spontane Mehrzeit oder tagesgleiche Eigenanpassungen, Revisionshistorien sowie Mehrzeit-Gutschriften der Leitung.
3. **Abwesenheiten, Urlaubs- und Krankmeldungen:**
   - Urlaubs-, AZV-, RT- und Mehrzeitabbau-Antraege, Diensttauschanfragen, Krankheits- und Kind-krank-Tage (besondere Kategorie personenbezogener Daten nach Art. 9 DSGVO; es werden keine medizinischen Diagnosen erhoben).
4. **Benutzerkonto, Sicherheit & freiwillige Funktionen:**
   - Anmelde-E-Mail-Adresse (oder interne Traeger-Kennung), Passwort-Hash, optionale Mehr-Faktor-Daten (TOTP / Passkeys), optionale Kiosk-PIN, optional hochgeladenes Profilbild (freiwillig, im Kiosk-Anmeldebildschirm sichtbar; Kamera-/GPS-Metadaten werden beim Hochladen automatisch entfernt) sowie Sicherheits-Protokolle (Audit-Log).

---

## 3. Auf welcher Rechtsgrundlage erfolgt die Verarbeitung?

- **Durchfuehrung des Beschaeftigungsverhaeltnisses:** Art. 6 Abs. 1 lit. b DSGVO i. V. m. Sec. 26 Abs. 1 BDSG (Dienstplanung, Urlaubs- und Stundenkonten, Antraege).
- **Erfuellung rechtlicher Verpflichtungen:** Art. 6 Abs. 1 lit. c DSGVO i. V. m. Sec. 16 Abs. 2 ArbZG (gesetzliche Arbeitszeit- und Pausendokumentation), JArbSchG sowie steuer- und sozialversicherungsrechtlichen Nachweispflichten.
- **Gesundheitsbezogene Abwesenheitsdaten (Krankheitstage):** Art. 9 Abs. 2 lit. b DSGVO i. V. m. Sec. 26 Abs. 3 BDSG.
- **Einwilligung (freiwillige Funktionen):** Art. 6 Abs. 1 lit. a DSGVO i. V. m. Sec. 26 Abs. 2 BDSG fuer freiwillige Zusatzfunktionen wie das Hochladen eines eigenen Profilbilds oder das Aktivieren freiwilliger E-Mail-Benachrichtigungen unter `/account/security`. Eine erteilte Einwilligung kann jederzeit mit Wirkung fuer die Zukunft in den eigenen Kontoeinstellungen widerrufen werden.

---

## 4. Wer kann Ihre Daten sehen? (Datenschutz im Team)

Innerhalb der Anwendung gilt ein strenges Rollen- und Berechtigungskonzept:

- **Sie selbst:** Sie sehen Ihre eigenen freigegebenen Dienstplaene, Ihre Stempelzeiten, Ihre Antraege, Ihre Mehrzeit-Gutschriften und Ihre monatliche Zeiterfassung. Entwuerfe der Dienstplanung bleiben verborgen, bis die Planerin / Leitung sie freigibt.
- **Kolleginnen und Kollegen:**
  - Sehen **niemals** Ihre Krankheitsgruende oder Krankheitskuerzel (`K`, `KK`, `KA`, `KO`, `BU`), Ihre privaten Bemerkungen, Ihr Geburtsdatum, Ihre E-Mail-Adresse oder Ihre Urlaubs- und Stundenkonten.
  - Sofern die Einrichtung die Team-Ansicht oder den Bereichs-/Einrichtungs-E-Mail-Versand aktiviert hat, sehen Kolleginnen und Kollegen ausschliesslich Ihren **Kurznamen** sowie Ihre geplanten Dienstzeiten; jegliche Abwesenheit erscheint neutral als **"Abwesend"**.
  - Dienstplan-E-Mails werden stets als **Einzel-E-Mail** versendet; fremde E-Mail-Adressen sind niemals sichtbar.
- **Dienstplaner, Einrichtungsleitung, Traeger & Administration:** Erhalten ausschliesslich Zugriff auf die fuer ihre jeweilige Aufgabe erforderlichen Bereiche ihrer zugeordneten Einrichtung(en). Datenexporte sind standardmaessig gesperrt und nur durch ausdruecklich vom Traeger berechtigte Personen als AES-256-verschluesseltes Archiv moeglich.
- **Kiosk-Geraet:** Im Kiosk-PIN-Modus sind ausschliesslich Stempeln, die eigene Tagesuebersicht und eine reine Lese-Vorschau des heutigen und naechsten Dienstes zugaenglich; die Sitzung wird nach 120 Sekunden Inaktivitaet automatisch beendet.

---

## 5. Wie lange werden Ihre Daten gespeichert?

- Waehrend Ihres laufenden Beschaeftigungsverhaeltnisses bleiben Ihre Planungs- und Arbeitszeitdaten fuer die laufende Abrechnung und Nachvollziehbarkeit gespeichert.
- **Bei Austritt aus der Einrichtung / dem Traeger:**
  - Ihr Benutzerkonto wird mit Ablauf Ihres letzten Arbeitstages (Austrittsdatum) automatisch gesperrt; ab dem Folgetag ist kein Zugriff ueber Login, Passkey oder Kiosk mehr moeglich.
  - Historische Arbeitszeitnachweise, Dienstplaene und Revisionsprotokolle werden gemaess gesetzlicher Aufbewahrungsfristen (in der Regel **8 bis 10 Jahre** nach Austritt, Standard: 10 Jahre; vgl. ArbZG, AO, HGB) aufbewahrt.
  - Nach Ablauf der festgelegten Aufbewahrungsfrist werden alle verbliebenen Kontodaten, Sicherheitsmerkmale (MFA, Passkeys, PINs) und Profilbilder automatisch und unwiderruflich geloescht bzw. anonymisiert.
- Sicherheits- und Zugriffsprotokolle werden zweckgebunden zur Missbrauchserkennung gespeichert und regelmaessig rotiert/geloescht.

---

## 6. Welche Rechte haben Sie?

Sie haben gegenueber dem Verantwortlichen (Traeger) jederzeit folgende Rechte nach der DSGVO:

- **Recht auf Auskunft** (Art. 15 DSGVO) ueber die zu Ihrer Person gespeicherten Daten (kann durch berechtigte Traeger-Stellen direkt als passwortgeschuetzter Einzel-Export bereitgestellt werden),
- **Recht auf Berichtigung** unrichtiger Daten (Art. 16 DSGVO),
- **Recht auf Loeschung** (Art. 17 DSGVO) oder **Einschraenkung der Verarbeitung** (Art. 18 DSGVO), soweit keine gesetzlichen Aufbewahrungspflichten entgegenstehen,
- **Recht auf Datenuebertragbarkeit** (Art. 20 DSGVO),
- **Widerspruchsrecht** gegen bestimmte Verarbeitungen (Art. 21 DSGVO) sowie **Widerrufsrecht** bei freiwilligen Einwilligungen (Art. 7 Abs. 3 DSGVO),
- **Beschwerderecht bei einer Datenschutz-Aufsichtsbehoerde** (Art. 77 DSGVO), z. B. bei der fuer das Bundesland des Traegers zustaendigen Landesbeauftragten fuer Datenschutz (`[ZUSTAENDIGE AUFSICHTSBEHOERDE, z. B. Berliner Beauftragte fuer Datenschutz und Informationsfreiheit]`).
