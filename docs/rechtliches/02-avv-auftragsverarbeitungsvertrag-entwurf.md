# Vertrag zur Auftragsverarbeitung (AVV) gemaess Art. 28 DSGVO

> **Status: ENTWURF ZUR JURISTISCHEN PRUEFUNG - KEINE RECHTSBERATUNG**
> Bitte vor Unterzeichnung vollstaendig ausfuellen und juristisch pruefen lassen.

---

## Vertragsparteien

**Verantwortlicher (Auftraggeber):**
`[NAME DES KITA-TRAEGERS / DER INSTITUTION]`
`[STRASSE, HAUSNUMMER]`
`[PLZ, ORT]`
Vertreten durch: `[GESCHAEFTSFUEHRUNG / VORSTAND]`
Datenschutzbeauftragte/r (sofern benannt): `[NAME, E-MAIL]`

- nachfolgend **"Auftraggeber"** genannt -

und

**Auftragsverarbeiter (Auftragnehmer):**
`[DEIN NAME / DEINE FIRMA]`
`[STRASSE, HAUSNUMMER]`
`[PLZ, ORT]`
E-Mail fuer Datenschutzanfragen: `[DEINE DATENSCHUTZ-E-MAIL]`

- nachfolgend **"Auftragnehmer"** genannt -

---

## 1. Gegenstand und Dauer des Auftrags

1. Gegenstand dieses Vertrags ist die Verarbeitung personenbezogener Daten durch den Auftragnehmer im Auftrag des Auftraggebers im Rahmen der Bereitstellung, des Hostings, der Wartung und des technischen Supports der Webanwendung **"Dienstplan & Zeiterfassung"** gemaess dem zugrunde liegenden Hauptvertrag (`[HAUPTVERTRAG / TESTVEREINBARUNG VOM DATUM]`).
2. Die Dauer dieser Auftragsverarbeitung entspricht der Laufzeit des Hauptvertrags (einschliesslich einer etwaigen vereinbarten Testphase), sofern sich aus den Bestimmungen dieses Vertrags nicht darueber hinausgehende Verpflichtungen ergeben.

---

## 2. Art und Zweck der Verarbeitung, Art der Daten und Kategorien betroffener Personen

### 2.1 Art und Zweck der Verarbeitung

Erfassung, Speicherung, Strukturierung, Berechnung, Anzeige, Bereitstellung, Benachrichtigung (In-App und optional per E-Mail), Auswertung, Export (AES-256-verschluesselte Archive, PDF/Druck) sowie Sperrung und Loeschung/Anonymisierung personenbezogener Daten zum Zweck der:

- Dienst-, Schicht- und Vertretungsplanung in Kindertagesstaetten, Horten und Schulen,
- Erfassung und Abrechnung von Arbeitszeiten, Pausen, Ruhezeiten (ArbZG / JArbSchG) und Mehrzeit-Gutschriften,
- Verwaltung von Urlaubs-, AZV-, RT-, Abwesenheits-, Diensttausch- und Krankmeldungsprozessen,
- Erstellung gesetzlicher Arbeitszeitnachweise und periodenbezogener Jahreszusammenfassungen.

### 2.2 Kategorien personenbezogener Daten

- **Stammdaten & Kontodaten:** Name, Kurz-/Anzeigename, Personalnummer (optional), E-Mail-Adresse (dienstlich oder fiktive Traeger-Kennung), Benutzerrolle, Berechtigungsgruppe, Einrichtungs- und Bereichszuordnung, optionale Profilbilder (WebP).
- **Vertrags- und Personaldaten:** Vertragsstunden, Vertragsphasen, Arbeitszeitmodelle, Qualifikationen, Kita-Zusatzfunktionen, Ein- und Austrittsdaten, Urlaubs-/AZV-/RT-/Mehrstundenkonten, Geburtsdatum (zur Pruefung ArbZG vs. JArbSchG).
- **Planungs- und Arbeitszeitdaten:** Geplante Schichten, Tagesereignisse, physische und abgerechnete Stempelzeiten (Check-in, Pausen, Check-out), Begruendungen fuer Fruehstart/Mehrzeit/Eigenanpassungen, Revisionshistorien, Mehrzeit-Gutschriften.
- **Besondere Kategorien personenbezogener Daten (Art. 9 DSGVO):** Abwesenheits- und Krankheitszeiten bzw. Krankheitskategorien (`K`, `KK`, `KA`, `KO`, `BU` o. ae.) sowie freiwillige oder erforderliche Bemerkungen im Rahmen der Krankmeldung und Dienstplanung.
- **Sicherheits- und Protokolldaten:** Authentifizierungsdaten (Passwort-Hashes, MFA-Daten, WebAuthn-Passkeys, gehashte Kiosk-PINs), Sitzungsdaten sowie Sicherheits-Audit-Logs.

### 2.3 Kategorien betroffener Personen

- Beschaeftigte der Einrichtungen des Auftraggebers (paedagogische Fach- und Ergaenzungskraefte, Auszubildende, Praktikanten, Leitungen, Hauswirtschafts-/Verwaltungspersonal),
- Externe oder traegerseitige Dienstplanerinnen/Dienstplaner sowie Administratoren des Auftraggebers.

---

## 3. Weisungsrecht des Auftraggebers

1. Der Auftragnehmer verarbeitet personenbezogene Daten ausschliesslich auf dokumentierte Weisung des Auftraggebers (einschliesslich der Konfigurationen innerhalb der Anwendung, z. B. Berechtigungen, Stichtage, Versandumfaenge und Loeschfristen), sofern er nicht nach dem Recht der Union oder der Mitgliedstaaten zur Verarbeitung verpflichtet ist.
2. Weisungen werden grundsaetzlich in Textform (z. B. E-Mail oder Ticket) oder ueber die Funktionen der Anwendung erteilt. Muendliche Weisungen werden unverzueglich in Textform bestaetigt.
3. Ist der Auftragnehmer der Auffassung, dass eine Weisung gegen Datenschutzvorschriften verstoesst, weist er den Auftraggeber unverzueglich darauf hin und darf die Durchfuehrung der Weisung bis zur Bestaetigung oder Aenderung aussetzen.

---

## 4. Pflichten des Auftragnehmers

1. **Vertraulichkeit:** Der Auftragnehmer gewaehrleistet, dass sich alle zur Verarbeitung der personenbezogenen Daten befugten Personen zur Vertraulichkeit verpflichtet haben oder einer angemessenen gesetzlichen Verschwiegenheitspflicht unterliegen.
2. **Technische und organisatorische Massnahmen (Art. 32 DSGVO):** Der Auftragnehmer setzt die in **Anlage 1** (`docs/rechtliches/01-tom-technische-und-organisatorische-massnahmen.md`) beschriebenen technischen und organisatorischen Massnahmen um und haelt diese auf dem Stand der Technik. Aenderungen sind zulaessig, sofern das vereinbarte Sicherheitsniveau nicht unterschritten wird.
3. **Unterstuetzung bei Betroffenenrechten:** Der Auftragnehmer unterstuetzt den Auftraggeber im Rahmen seiner technischen Moeglichkeiten (insbesondere durch die eingebaute, AES-256-geschuetzte Einzel-Mitarbeiter-Exportfunktion nach Art. 15/20 DSGVO sowie Loesch-/Anonymisierungsfunktionen) bei der Erfuellung von Antraegen betroffener Personen. Wendet sich eine betroffene Person unmittelbar an den Auftragnehmer, leitet dieser das Ersuchen unverzueglich an den Auftraggeber weiter.
4. **Meldepflicht bei Verletzungen des Schutzes personenbezogener Daten:** Der Auftragnehmer meldet dem Auftraggeber bekannt gewordene Verletzungen des Schutzes personenbezogener Daten unverzueglich (nach Moeglichkeit innerhalb von 24 Stunden ab Kenntnisnahme) in Textform, einschliesslich Art des Vorfalls, betroffener Datenkategorien und bereits ergriffener Abhilfemassnahmen.
5. **Unterstuetzung bei Art. 32-36 DSGVO:** Der Auftragnehmer unterstuetzt den Auftraggeber im erforderlichen Umfang bei Datenschutz-Folgenabschaetzungen (Art. 35 DSGVO) und vorherigen Konsultationen mit Aufsichtsbehoerden (Art. 36 DSGVO).
6. **Ort der Verarbeitung:** Die Verarbeitung erfolgt ausschliesslich in Mitgliedstaaten der Europaeischen Union oder des Europaeischen Wirtschaftsraums (EWR). Eine Uebermittlung in Drittlaender findet ohne vorherige ausdrueckliche Weisung und geeignete Garantien nach Art. 44 ff. DSGVO nicht statt.

---

## 5. Pflichten des Auftraggebers

1. Der Auftraggeber ist im Rahmen dieses Vertrags fuer die Rechtmaessigkeit der Datenverarbeitung (insbesondere Rechtsgrundlagen nach Art. 6, Art. 9 DSGVO, Sec. 26 BDSG sowie etwaige betriebsverfassungs- oder mitarbeitervertretungsrechtliche Beteiligungen) allein verantwortlich.
2. Der Auftraggeber verwaltet Benutzerkonten, Rollen, Delegationen (insbesondere das Recht `facility.export_data`), Export-Passwoerter, Austrittsdaten sowie die Auswahl etwaiger eigener E-Mail-Versandprovider eigenverantwortlich innerhalb der Anwendung.

---

## 6. Unterauftragsverhaeltnisse (Art. 28 Abs. 2 und 4 DSGVO)

1. Der Auftraggeber erteilt dem Auftragnehmer die allgemeine Genehmigung zur Beauftragung weiterer Auftragsverarbeiter. Die zum Zeitpunkt des Vertragsschlusses eingesetzten Unterauftragsverarbeiter sind in **Anlage 2** aufgefuehrt.
2. Der Auftragnehmer informiert den Auftraggeber ueber jede beabsichtigte Aenderung in Bezug auf die Hinzuziehung oder Ersetzung von Unterauftragsverarbeitern mindestens `[30 TAGE]` im Voraus in Textform. Der Auftraggeber kann aus wichtigem datenschutzrechtlichem Grund innerhalb von `[14 TAGEN]` Einspruch erheben.
3. Der Auftragnehmer verpflichtet jeden Unterauftragsverarbeiter vertraglich auf mindestens gleichwertige Datenschutzpflichten gemaess Art. 28 Abs. 4 DSGVO.
4. _Hinweis zu E-Mail-Providern:_ Konfiguriert der Auftraggeber in der Anwendung einen eigenen E-Mail-Ausgangsserver oder API-Dienst (z. B. eigenen SMTP-Server, Microsoft Graph, Brevo, Resend), handelt es sich dabei um einen vom Auftraggeber selbst gewaehlten Dienstleister und nicht um einen Unterauftragsverarbeiter des Auftragnehmers.

---

## 7. Kontroll- und Pruefrechte des Auftraggebers

1. Der Auftragnehmer stellt dem Auftraggeber alle erforderlichen Informationen zum Nachweis der Einhaltung der Pflichten aus Art. 28 DSGVO zur Verfuegung (insbesondere aktuelle TOM-Dokumentation, Zertifikate des Rechenzentrumsbetreibers).
2. Ueberpruefungen und Inspektionen durch den Auftraggeber oder einen von ihm beauftragten, zur Verschwiegenheit verpflichteten Pruefer sind nach vorheriger Ankuendigung mit angemessener Frist (`[z. B. 14 WERKTAGE]`) waehrend der ueblichen Geschaeftszeiten ohne unnoetige Stoerung des Betriebs moeglich.

---

## 8. Rueckgabe und Loeschung von Daten nach Vertragsende

1. Nach Beendigung der Erbringung der Verarbeitungsleistungen loescht der Auftragnehmer nach Wahl des Auftraggebers alle personenbezogenen Daten oder gibt sie dem Auftraggeber in einem strukturierten, gaengigen und maschinenlesbaren Format (AES-256-verschluesseltes JSON-Exportarchiv) zurueck und loescht bestehende Kopien innerhalb von `[30 TAGEN]`, sofern nicht eine gesetzliche Aufbewahrungspflicht besteht.
2. Backups, die technisch bedingt noch Kopien enthalten, werden spaetestens nach Ablauf des regulaeren Backup-Rotationszyklus (`[z. B. 30 TAGE]`) ueberschrieben und geloescht.

---

## 9. Haftung und Schlussbestimmungen

1. Die Haftung der Parteien richtet sich nach Art. 82 DSGVO sowie den Regelungen des Hauptvertrags.
2. Aenderungen und Ergaenzungen dieses Vertrags beduerfen der Textform (einschliesslich elektronischer Form).
3. Sollten einzelne Bestimmungen unwirksam sein, bleibt die Wirksamkeit der uebrigen Bestimmungen unberuehrt.

---

## Anlage 1: Technische und organisatorische Massnahmen (TOM)

Es gelten die in `docs/rechtliches/01-tom-technische-und-organisatorische-massnahmen.md` dokumentierten Massnahmen in der jeweils aktuellen Fassung.

## Anlage 2: Genehmigte Unterauftragsverarbeiter

| Unterauftragsverarbeiter                                                  | Leistung / Zweck                                                                                                | Serverstandort      | Status                |
| :------------------------------------------------------------------------ | :-------------------------------------------------------------------------------------------------------------- | :------------------ | :-------------------- |
| `[z. B. IONOS SE / Hetzner Online GmbH, Anschrift]`                       | Rechenzentrum, Webserver, Datenbank-Hosting & Infrastruktur-Backups                                             | Deutschland (EU)    | Aktiv                 |
| `[OPTIONAL: cron-job.org / FastCron - ENTFAELLT bei eigenem Server-Cron]` | Zeitgesteuerter HTTP-Aufruf des Endpunkts `/cron/account-retention` (ohne Uebertragung personenbezogener Daten) | `[EU / DE PRUEFEN]` | `[Nur falls genutzt]` |
| `[OPTIONAL: Backup-Storage-Anbieter, z. B. Hetzner Storage Box]`          | Verschluesselte Offsite-Datenbank-Backups                                                                       | Deutschland (EU)    | `[Nur falls genutzt]` |

---

`[ORT, DATUM]`

`______________________________` `______________________________`
Auftraggeber Auftragnehmer
