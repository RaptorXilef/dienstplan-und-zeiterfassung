# 05 - Live-Stempeluhr, Einrichtungs-Kiosk, Antraege & Krankmeldungen

Alle Funktionen dieses Kapitels sind im **Datenbank-Modus (`database`)** verfuegbar. Die Live-Stempeluhr ist optional und wird pro Einrichtung unter `/facilities/{id}/settings` aktiviert.

---

## 1. Das 3-Ebenen-Zeitmodell

Um gleichzeitig rechtssicher, transparent und praxistauglich fuer Kita, Hort und Schule zu bleiben, trennt die Anwendung Arbeitszeiten konsequent in **drei Ebenen**:

1. **Ebene 1 - Originalplan (freigegebene Soll-Schicht):** Die im **freigegebenen** Wochenplan hinterlegte Dienstzeit (z. B. `08:00 - 15:00`). Sie bleibt als Referenz fuer Planung und Besetzungsauswertungen erhalten. Unveroeffentlichte Arbeitsentwuerfe oder noch nicht freigegebene Entwurfs-Aenderungen werden in der Stempeluhr und am Kiosk strikt ignoriert, bis die Planerin die Woche ueber **"Freigeben & Benachrichtigen"** freigibt.
2. **Ebene 2 - Abgerechnetes Ist:** Die fuer Zeiterfassung, Monatsbericht und Ueberstundenkonto massgebliche Arbeitszeit (entsteht aus den gestempelten und ggf. beim Ein-/Auschecken bestaetigten Abrechnungszeiten oder aus genehmigten Korrekturen).
3. **Ebene 3 - Physische Anwesenheit:** Die exakten, unverfaelschten Zeitstempel, wann die Person das Haus tatsaechlich betreten und verlassen hat (z. B. `07:48` eingestempelt, Abrechnungsbeginn `08:00` gewaehlt).

Fuer die Abrechnung gilt dabei eine klare, automatische Vorrangregel (ohne zusaetzlichen Umschalter unter `/facilities/{id}/settings`):

- **Live-Stempeluhr aktiv:** Abgeschlossene (ausgestempelte) Stempelzeiten haben **immer Vorrang** vor geplanten Schichtzeiten - das gilt fuer regulaere Arbeitstage, Gleitzeittage sowie fuer arbeitsaehnliche Tagescodes wie **`HO` / `Homeoffice`**, **`IT`**, **`MPA`**, **`Fobi` / `Fortbildung`**, **`BS`** und konfigurierte externe Arbeitstage (`ExternalWorkDay`). Alle gestempelten Arbeitsbloecke (inklusive Mehrfachbloecken & Homeoffice-`HO`-Kennzeichnung) und wirksamen Pausen erscheinen exakt in der Monats-Zeiterfassung und bestimmen `IST` sowie das taegliche Mehrzeit-Saldo.
- **Unbestempelte arbeitsaehnliche Tage (`Fobi`, `HO`, `MPA`, `IT`, `ExternalWorkDay`):** Liegt an einem solchen Tag keine Stempelung vor, zaehlt der Tag automatisch als voller vertraglicher Arbeitstag (Gutschrift des vollen Tages-Solls bzw. der hinterlegten externen Stunden, `00:00` Pausenabzug, `+/- 0` Saldo).
- **Unbestempelte bezahlte Abwesenheiten & Feiertage (`U`, `K`/`KK`/`KA`/`KO`, `AZV`, `RT`, `BU`, Einrichtungs-Feiertag):** Schreiben weiterhin unveraendert das volle vertragliche Tages-Soll (`+/- 0`) gut.
- **Unbestempelte regulaere Arbeitstage bei aktiver Stempeluhr (Startdatum-Schutz & `"Nicht gestempelt"`):**
  - **Tage streng vor `Stempeluhr aktiv ab` (`time_tracking_enabled_from`):** Wurde unter `/facilities/{id}/settings` das Startdatum `Stempeluhr aktiv ab` hinterlegt, rechnen alle Kalendertage streng **vor** diesem Datum unveraendert nach dem geplanten Dienstplan, sodass historische Monate und Ueberstunden-Salden beim Einfuehren der Stempeluhr vollstaendig intakt bleiben.
  - **Vergangene Arbeitstage ab `Stempeluhr aktiv ab` (`Datum < heute`, ohne Startdatum fuer alle vergangenen Tage):** Liegt an einem vergangenen aktiven Vertragstag keine abgeschlossene Stempelung, keine offene Vortags-Stempelung, keine bezahlte/anteilige/unbezahlte Abwesenheit (`U`, `K`/`KK`/`KA`/`KO`, `AZV`, `RT`, `BU`, `Mehrzeit`, `Frei`, `Feiertag`) und kein arbeitsaehnlicher Tagescode (`Fobi`, `HO`, `IT`, `MPA`, `BS`, externer Arbeitstag) vor, faellt das System **nicht** mehr stillschweigend auf geplante Schichtzeiten (`07:30-15:00` + `Auto 30 m`) zurueck. Stattdessen zaehlt der Tag ehrlich mit **`00:00` Ist**, **`-` Pause** und **`-Tagessoll`** und wird in der Monats-Zeiterfassung eindeutig als **`Nicht gestempelt`** (mit direktem Korrektur-Link im Browser) hervorgehoben.
  - **Heute (`Datum = heute`) und kuenftige Tage (`Datum > heute`):** Zeigen niemals `Nicht gestempelt` (an Gleitzeittagen bleibt der Ist-Wert ohne Stempelung wie gewohnt `00:00`, an regulaeren Schichten bleibt der geplante Dienst fuer Vorschau/Planung sichtbar).
- **Live-Stempeluhr deaktiviert:** Es gelten wie gewohnt die geplanten Dienstzeiten inklusive manueller `Ist-Korrekturen`.

---

## 2. Persoenliche Live-Stempeluhr (`/facilities/{facilityId}/time-tracking`)

Auf `/facilities/{facilityId}/time-tracking` (sowie ueber das Heute-Dashboard) stempeln Mitarbeitende ihren Arbeitstag:

- **Einstempeln (Arbeitsbeginn)**
- **Pause starten / Pause beenden** (auch mehrere getrennte Pausen pro Tag werden minutengenau summiert und als einzelne Pausen-Zeitfenster dokumentiert)
- **Ausstempeln (Arbeitsende)** (beliebig viele getrennte Arbeitsbloecke pro Tag - Block 1, Block 2, Block 3, Block 4+ - jeweils mit eigenem Arbeitsort `Vor Ort` oder `Homeoffice / Telearbeit`)

### Automatische Warnung bei vergessenem Ausstempeln (Vortage)

Wird an einem vergangenen Arbeitstag (`workDate < heute`) vergessen auszustempeln (Status noch `Eingestempelt` oder `In Pause`), erkennt das System den offenen Eintrag automatisch und warnt an allen relevanten Stellen unuebersehbar:

- **Heute-Dashboard ("Mein Tag", `/facilities/{facilityId}/dashboard`) & Persoenliche Stempeluhr (`/facilities/{facilityId}/time-tracking`):** Ein ruhiges bernsteinfarbenes Warnbanner nennt das exakte Datum und die offene Einstempelzeit (z. B. `Offene Stempelung vom 17.12.2026 (eingestempelt ab 10:37 Uhr - nicht ausgestempelt)`), weist darauf hin, dass der Tag ohne Ausstempelzeit nicht genau abgerechnet werden kann, und bietet den direkten 1-Klick-Button **"Zeitkorrektur beantragen"** (verlinkt vorgefiltert auf `/facilities/{facilityId}/requests?tab=requests&date=JJJJ-MM-TT#time-correction-form`).
- **Einrichtungs-Kiosk (`/kiosk/{facilityId}/punch`):** Zeigt denselben eindeutigen Warnhinweis mit Datum und Einstempelzeit sowie dem Hinweis, im regulaeren Browser eine Zeitkorrektur zu beantragen oder die Leitung zu informieren - **streng ohne externe Links** (Kiosk-Firewall bleibt zu 100 % geschlossen).
- **Team-Uebersicht (`/facilities/{facilityId}/time-tracking/overview`) & Leitungs-Dashboard:** Hebt alle offenen Vortags-Stempelungen im eigenen Abschnitt **"Offene Stempelungen aus Vortagen (nicht ausgestempelt)"** mit direktem 1-Klick-Button **"Korrigieren"** (oeffnet den Korrektur-Dialog bereits vorausgefuellt) sowie als Zaehler auf dem Leitungs-Dashboard hervor.
- **Monatliche Zeiterfassung (Web, Sammelansicht & PDF):** Offene Vortage werden niemals stillschweigend versteckt, sondern mit bernsteinfarbener Zeilenmarkierung, dem Eintrag `HH:MM-? (offen)` in `Arbeitszeiten` (hinter eventuell bereits abgeschlossenen frueheren Bloecken) und dem Badge **`Nicht ausgestempelt`** in `Bemerkungen & Korr.` (inkl. Direktlink `Korrektur beantragen` bzw. `Korrigieren` in der Web-Einzelansicht) klar sichtbar markiert.

### Live-Tagesuebersicht (Brutto, Pausen, Netto & Mehrzeit heute)

Sowohl auf der persoenlichen Stempeluhr (`/facilities/{facilityId}/time-tracking`) als auch auf dem Kiosk-Stempelbildschirm (`/kiosk/{facilityId}/punch`) zeigt eine ruhige, kompakte horizontale Kennzahlenleiste (`.punch-metrics-bar` direkt unter den Stempel-Buttons; auf mobilen Bildschirmen automatisch als aufgeraeumtes 2-Spalten-Raster mit vollbreiter Mehrzeit-Zeile) alle wichtigen Tageswerte jederzeit live an (inklusive mitlaufender Werte waehrend eines laufenden Arbeitsblocks oder einer laufenden Pause):

1. **Geplanter Dienst / Gleitzeit-Tagessoll:** Geplantes Schichtfenster (`von - bis`) sowie das geplante Tages-Netto-Soll (z. B. `08:00 - 14:00`, `Soll: 06:00 h`). An **Gleitzeittagen** (Reine Gleitzeit oder Hybrid-Gleitzeittag) erscheint statt `"Kein Dienst geplant"` automatisch das vertragliche Tages-Soll (z. B. `Tages-Soll (Gleitzeit): 08:00` bzw. `Gleitzeit - Homeoffice (Soll: 08:00)`), sodass die Live-Mehrzeit direkt gegen das echte Tagessoll mitlaeuft. An sonstigen ungeplanten Tagen erscheint `Kein Dienst geplant` mit `00:00 h Soll`.
2. **Anwesenheit (Brutto):** Gesamte bisherige Anwesenheitszeit im Haus inklusive aller gestempelten Pausen (mit Kennzeichnung `Brutto (live)`, solange die Schicht laeuft).
3. **Pausen:** Exakte Summe **aller** gestempelten Pausen (auch kurze Rauch- oder Zwischenpausen von 1-5 Minuten) sowie direkt darunter die fuer die Berechnung **wirksam abgezogene Pause** (`gest. / X min wirks.`) inklusive Kennzeichnung von Pausen-Karenz (`-X min Karenz`). **Kein automatischer Pausenabzug bei gestempelten Zeiten:** Wurde im Kita-Alltag keine oder eine kuerzere Pause gestempelt, wird **ausschliesslich** die tatsaechlich genommene (ggf. um Pausen-Karenz reduzierte) Pause abgezogen - es entsteht keine kuenstliche Minusstunden-Strafe fuer nicht genommene Pausen. Die gesetzlichen **ArbZG-/JArbSchG-Pausenwarnungen** (ab `> 6 Std.` -> `< 30 Min.`, ab `> 9 Std.` -> `< 45 Min.`; Jugendliche ab `> 4,5 Std.` -> `< 30 Min.`, ab `> 6 Std.` -> `< 60 Min.`, unter Anrechnung gesetzlich gueltiger Arbeitsblock-Luecken ab `14,5 Min.`) sowie die **Leitungs-Alarme** bei Haeufung von Pausen-Hinweisen bleiben davon unberuehrt zu 100 % aktiv.
4. **Arbeitszeit (Netto):** Effektive angerechnete Netto-Arbeitszeit (`Anwesenheit minus wirksame Pausen`, laeuft live mit).
5. **Mehrzeit:** Live-Abweichung zum Tagessoll (`Netto-Arbeitszeit minus Tages-Soll`) mit eindeutigem `+`- oder `-`-Vorzeichen, dezenter farblicher Toenung (gruen bei Plus, bernstein bei offenem Tagessoll, neutral bei exaktem Ausgleich) und eindeutigem Hinweis (`+Mehrzeit bei Feierabend jetzt`, `Noch offen bis Tagessoll` bzw. `Tagessoll exakt erreicht`).

Auf dem Kiosk-Stempelbildschirm (`/kiosk/{facilityId}/punch`) sind Kopfzeile (1:1-Avatar/Initialen, Mitarbeitername, Status-Badge und grosse Live-Uhr mit Datum und laufender Zeit), die vier Stempel-Buttons (`Einchecken`, `Pause starten`, `Pause beenden`, `Auschecken`), die horizontale Kennzahlenleiste, die kompakte **2-Spur-Tagestimeline** und direkt darunter die reine Lese-Vorschau **"Dein Dienstplan (Heute & Naechster Dienst)"** in einer zentrierten, ruhigen Hauptkarte zusammengefasst. Darunter folgen uebersichtlich die heutigen Stempelbloecke sowie die Abmelde-Schaltflaeche **"Fertig / Abmelden (zurueck zur Auswahl)"**.

### Visuelle 2-Spur-Tagestimeline (Soll vs. Ist, 100 % CSP-sicher)

Direkt unterhalb der Live-Kennzahlenleiste visualisiert eine ruhige, rein serverseitig gerenderte **2-Spur-SVG-Tagestimeline** den gesamten Arbeitstag auf einen Blick - sowohl auf der persoenlichen Stempeluhr (`/facilities/{facilityId}/time-tracking`), in kompakter Form am Einrichtungs-Kiosk (`/kiosk/{facilityId}/punch`), fuer die Leitung ueber den **"Verlauf"**-Dialog in der Team-Uebersicht (`/facilities/{facilityId}/time-tracking/overview`) als auch direkt im **Tagesdetail-Dialog des Monatskalenders** (`/facilities/{facilityId}/calendar/month/{year}/{month}/{staffId}` fuer alle geplanten, gestempelten und korrigierten Tage):

- **Dynamische Zeitachse:** Standardmaessig `06:00` bis `18:00` Uhr; beginnt eine Schicht oder Stempelung frueher oder endet spaeter, erweitert sich die Achse automatisch in vollen Stundenschritten (z. B. `05:00` bis `21:00` Uhr).
- **Spur 1 (`Soll`):**
  - An festen Schichttagen: zeigt jeden geplanten Schichtblock in ruhigem Stahlblau-Pastell.
  - An **Gleitzeittagen** (Reine Gleitzeit oder Hybrid-Gleitzeittag): zeigt statt eines starren Blocks einen proportionalen **Tagessoll-Fortschrittsbalken** inklusive Klartext-Zusammenfassung (z. B. `Soll (Gleitzeit - Homeoffice): 08:00 h - 05:30 h erreicht`).
  - An ungeplanten Tagen: ruhige neutrale Spur (`Kein fester Plan`).
- **Spur 2 (`Ist`):**
  - Zeigt jeden gestempelten Arbeitsblock farblich getrennt nach Arbeitsort: **Salbeigruen** fuer `Vor Ort` und **Schiefer-Violett** (mit kompaktem `HO`-Kuerzel) fuer `Homeoffice / Telearbeit`.
  - Zeigt gestempelte Pausen als dezente Markierung innerhalb der Ist-Spur sowie bei laufender Schicht bzw. Pause eine klare rote **"Jetzt"**-Markierungslinie.

### Homeoffice / Telearbeit pro Arbeitsblock, persoenliche Voreinstellung & 1-Klick-Freigabe

Arbeitsorte werden **pro einzelnem Arbeitsblock (Segment)** erfasst, sodass gemischte Tage (z. B. `08:00 - 12:00 Vor Ort`, anschliessend `13:00 - 16:00 Homeoffice / Telearbeit`) lueckenlos und revisionssicher dokumentiert sind:

- **Persoenliche Stempeluhr (`/facilities/{facilityId}/time-tracking`):**
  - Sobald dein Profil fuer Homeoffice / Telearbeit freigeschaltet ist, erscheint direkt ueber **"Einchecken"** (sowie im Check-in-Abweichungsdialog) ein touch-freundlicher 2-Wege-Umschalter **`Vor Ort` | `Homeoffice / Telearbeit`**, automatisch vorausgewaehlt auf deinen unter `/account/security` hinterlegten Standard-Arbeitsort.
  - Auch in der tagesgleichen Eigenanpassung ("Abrechnungszeit heute anpassen") sowie bei nachtraeglichen Leitungs-Korrekturen laesst sich der Arbeitsort pro Block revisionssicher anpassen.
- **Self-Service-Antrag fuer noch nicht freigeschaltete Mitarbeitende:**
  - Ist Homeoffice / Telearbeit noch nicht freigeschaltet, lehnt der Server jeden Homeoffice-Stempelversuch strikt ab (Fail-Closed). Direkt unter den Stempelbuttons (sowie unter `/facilities/{facilityId}/requests` und verlinkt aus `/account/security`) steht der Button **"Homeoffice / Telearbeit beantragen"** (mit optionaler Kurz-Begruendung) bereit.
  - Waehrend der offenen Pruefung erscheint das ruhige Status-Badge `"Homeoffice-Freischaltung beantragt (wartet auf Leitung)"` (Doppelantraege werden verhindert). Die Einrichtungsleitung erhaelt eine Glocken-Benachrichtigung (und opt-in E-Mail) und kann den Antrag unter `/facilities/{facilityId}/requests?tab=approvals` mit **1 Klick ("Freischalten")** genehmigen oder mit optionaler Begruendung ablehnen. Nach der Freischaltung wird das Flag `Homeoffice / Telearbeit erlaubt` im Mitarbeiterprofil sofort aktiviert und du wirst automatisch benachrichtigt.

### Lese-Vorschau "Dein Dienstplan (Heute & Naechster Dienst)" (Kiosk & Stempeluhr)

Sowohl auf dem Kiosk-Stempelbildschirm (`/kiosk/{facilityId}/punch`) als auch auf der persoenlichen Live-Stempeluhr (`/facilities/{facilityId}/time-tracking`) sehen Mitarbeitende auf einen Blick ihre aktuelle und kommende Schichtplanung in einer kompakten 2-Spalten-Leiste (auf Smartphones sauber untereinander gestapelt):

1. **Mein Dienst heute:**
   - Zeigt Wochentag und Datum, alle geplanten Zeitbloecke des heutigen Tages (auch bei 2 oder 3+ getrennten Bloecken wie `07:30 - 13:30` & `14:00 - 16:00`), das geplante Tages-Netto-Soll (z. B. `07:30 h Soll`) sowie nicht-sensible Tagesnotizen, Tagesereignisse oder Bereichsangaben (z. B. `Kita Sommerfest`, `Krippe`).
   - Ist fuer heute kein Arbeitsdienst eingetragen, erscheint je nach Eintrag ein klarer Hinweis (`Kein Dienst geplant` bzw. das eingetragene Status-Label wie `Urlaub` oder `Frei`).
   - Auch an **Samstagen und Sonntagen** (z. B. bei einem geplanten Kita-Sommerfest) erkennt die Stempeluhr den geplanten Wochenenddienst vollstaendig fuer die Vorschau, das Tages-Soll und die Check-in-/Check-out-Logik.
2. **Naechster geplanter Dienst:**
   - Sucht ab dem morgigen Tag automatisch bis zu **21 Tage** im Voraus den naechsten echten Arbeitseinsatz - nahtlos ueber **Wochen- und Jahresgrenzen** hinweg (z. B. von Freitag, `31.12.` direkt auf Montag, `03.01.`).
   - **Wochenend-bewusste Logik:** An einem normalen Freitag ohne Wochenenddienst ueberspringt die Vorschau automatisch das freie Wochenende und zeigt direkt den **Montag** (z. B. `Montag, 21.12.2026: 07:30 - 15:30`). Ist fuer die Mitarbeiterin jedoch ein **Samstags- oder Sonntagsdienst** (z. B. Kita-Sommerfest) eingetragen, zeigt die Vorschau am Freitag automatisch **Samstag** (`Samstag, 19.12.2026: 09:00 - 14:00`) statt ihn zu ueberspringen.
   - **Leere Tage, `Frei` & dazwischenliegende Abwesenheiten:** Leere Tage und `Frei`-Tage werden uebersprungen; liegen vor dem naechsten Arbeitstag geplante Abwesenheiten (`Urlaub`, `AZV`, `RT`, `Fortbildung`), wird dies dezent als Zusatzhinweis angezeigt (z. B. `Dazwischen: Urlaub`). Ist innerhalb der naechsten 21 Tage noch kein Dienst eingetragen, erscheint ruhig `Noch kein naechster Dienst eingetragen`.
3. **Strikt nur lesend, nur freigegebene Plaene & 100 % Kiosk-Firewall-konform:**
   - **Ausschliesslich freigegebene Wochen:** Sowohl der heutige geplante Dienst (fuer Live-Tagessoll und Check-in-/Check-out-Rueckfragen) als auch die 21-Tage-Vorschau **"Heute & Naechster Dienst"** lesen strikt ausschliesslich aus dem **zuletzt freigegebenen Stand** (`publishedSnapshot`). Unveroeffentlichte Planungs-Entwuerfe oder noch nicht freigegebene Aenderungen der Leitung erscheinen am Kiosk und in der persoenlichen Stempeluhr niemals vorzeitig.
   - Die Dienstplan-Vorschau enthaelt bewusst **keinerlei Links, Buttons oder Bearbeitungsformulare** (insbesondere keinen Link zu `/schedule`), sodass die strenge Isolation von Kiosk-PIN-Sitzungen (`/kiosk/{facilityId}/punch` only) vollstaendig erhalten bleibt. Interne/private Planungsnotizen und sensible Abwesenheitsgruende werden dort niemals ausgegeben.

### Check-in- und Check-out-Rueckfragen (2er- & 4er-Auswahl)

Weicht der physische Stempelzeitpunkt um mindestens die eingestellte **Abweichungsschwelle** vom Dienstplan ab (Standard: **5 Minuten**, konfigurierbar zwischen 0 und 60 Minuten), fragt das System gezielt nach:

- **Beim Einstempeln (2er-Auswahl inkl. Fruehbeginn-Begruendung):** Beispiel: Dienstplan beginnt `08:00`, Stempelzeit ist `07:45`. Du waehlst zwischen:
  1. `Ab 08:00 Uhr (geplanter Beginn)` - du bist frueher angekommen, Arbeitszeit zaehlt ab Dienstbeginn.
  2. `Ab 07:45 Uhr (sofort)` - du arbeitest ab sofort ("Ab jetzt (Ist-Zeit) als Arbeitszeit werten"). Bei fruehem Check-in vor Planbeginn bietet der Dialog direkt Kita-Schnellauswahl-Buttons fuer den Grund (`Spontane Vertretung`, `Vorbereitung / Dienstuebergabe`, `Fruehdienst / Kind uebernommen`, `Elterngespraech vor Dienstbeginn`, `Anordnung Leitung`, `Sonstiges`). Ein Klick auf einen Standardgrund genuegt vollstaendig - es muss kein zusaetzlicher Freitext getippt werden. Das Freitextfeld bleibt standardmaessig ausgeblendet und oeffnet sich (als Pflichtfeld mit mindestens 3 Zeichen und direktem Fokus) erst bei Auswahl von **"Sonstiges"**. Der angegebene Grund und die fruehen Mehrzeit-Minuten werden fuer die Leitung in `/time-tracking/overview` transparent angezeigt und symmetrisch zur spaeteren Mehrzeit in den Leitungs-Alarmen beruecksichtigt.
- **Beim Ausstempeln (2er- oder 4er-Auswahl & intelligenter Defizit-Hinweis):**
  - Gab es nur am Ende (oder nur am Beginn) eine Abweichung, erscheinen **2 Optionen** (geplante vs. tatsaechliche Zeit).
  - Gab es sowohl beim Beginn als auch beim Ende eine Abweichung, bietet die **4er-Auswahl** alle gueltigen Kombinationen an (`Geplant/Geplant`, `Tatsaechlich/Tatsaechlich`, `Geplanter Beginn / tatsaechliches Ende`, `Tatsaechlicher Beginn / geplantes Ende`).
  - **Intelligenter Defizit-Hinweis bei frueher Ankunft:** Wurde beim fruehen Einstempeln zunaechst aus Entgegenkommen der spaetere Planbeginn gewaehlt (z. B. physischer Check-in `07:15`, Abrechnungsbeginn `07:30`) und liegt die heutige Netto-Arbeitszeit unter dem Tagessoll (z. B. weil die Mittagspause 45 statt 30 Minuten dauerte), blendet die Stempeluhr sowohl in der Live-Tagesuebersicht als auch im Check-out-Dialog einen ruhigen Hinweis mit direktem Knopf zur tagesgleichen Anpassung ein.
- **Verhalten an Gleitzeittagen (Reine Gleitzeit & Hybrid-Gleitzeittage):**
  - **Keine unnoetigen Schichtbeginn-/Schichtende-Rueckfragen:** Da an einem Gleitzeittag kein fester Schichtbeginn und kein festes Schichtende existiert, unterdrueckt die Stempeluhr automatisch Fruehbeginn-Rueckfragen, Spaetende-Rueckfragen und "ungeplanter Dienst"-Warnungen.
  - **Automatische Stempelzeit-Abrechnung:** Sofern die Stempeluhr fuer die Einrichtung aktiviert ist, rechnet die Monats-Zeiterfassung und Jahreszusammenfassung automatisch die gestempelten Netto-Zeiten gegen das vertragliche Tages-Soll ab - sowohl an Gleitzeittagen als auch an regulaeren Arbeitstagen und bestempelten `HO`/`IT`/`MPA`/`Fobi`-Tagen.
  - **Gesetzlicher Arbeitsschutz bleibt zu 100 % aktiv:** Die gesetzlichen Pausen-Schwellen nach ArbZG (`> 6 h` / `> 9 h`) bzw. JArbSchG (`> 4,5 h` / `> 6 h`), automatische Pausenwarnungen fuer Mitarbeitende und Leitungs-Alarme (ohne automatischen Pausenabzug bei gestempelten Zeiten), 11h-/12h-Ruhezeitpruefung, Trennung zwischen physischer Anwesenheit und Abrechnungszeit, tagesgleiche Eigenanpassung sowie die lueckenlose Revisionshistorie greifen an Gleitzeittagen uneingeschraenkt.
  - **Urlaub, Krankheit & Gleittage ohne feste Schichtzeiten:** `U`, `K`/`KK`/`KA`/`KO`, `AZV`, `RT`, `BU` und Feiertage schreiben automatisch das exakte vertragliche Tages-Soll gut (`+/- 0` Mehrzeit, korrekte Konten-/Zaehlerbuchung); ein ganzer `Gleittag` / Mehrzeitabbau (`Mehrzeit` / `UeS` ohne Stempelung) zieht exakt `-Tages-Soll` vom Ueberstundenkonto ab.

### Tagesgleiche Eigenanpassung innerhalb der physischen Anwesenheit

Nur am **aktuellen Kalendertag** (und sofern keine offene nachtraegliche Leitungs-Korrektur vorliegt) koennen Mitarbeitende sowohl auf `/facilities/{facilityId}/time-tracking` als auch direkt im Kiosk (`/kiosk/{facilityId}/punch`) ueber **"Abrechnungszeit heute anpassen"** den gewerteten Abrechnungsbeginn (und nach dem Auschecken auch das Abrechnungsende) nachtraeglich anpassen - strikt geschuetzt durch harte rechtliche Leitplanken:

- **Unveraenderliche physische Grenzen:** Der neue Abrechnungsbeginn darf niemals vor dem physischen Check-in oder nach Beginn der ersten Pause liegen; das neue Abrechnungsende darf niemals nach dem physischen Check-out oder vor Ende der letzten Pause liegen. Die physischen Stempelzeitstempel bleiben dabei **vollstaendig unveraendert**.
- **Pflichtbegruendung & Wahrheitsbestaetigung:** Jede Eigenanpassung erfordert zwingend eine Begruendung per 1-Klick-Schnellauswahl (`Kind akut betreut / Uebergabe`, `Elterngespraech ging laenger`, `Eltern spaet abgeholt / Aufsichtspflicht`, `Abloesung verspaetet`, `Spontane Vertretung`, `Vorbereitung / Dienstuebergabe`, `Team- / Dienstbesprechung`, `Anordnung Leitung`, `Sonstiges`; dieselben Kita-Presets stehen auch im Check-out-Dialog inkl. spontaner Mehrzeit ohne Pause bereit) sowie das aktive Ankreuzen der Bestaetigung: _"Ich bestaetige, dass ich in dem angepassten Zeitraum tatsaechlich gearbeitet habe."_ Bei Auswahl eines Standardgrundes ist **keine zusaetzliche Texteingabe** noetig - das Freitextfeld bleibt bewusst ausgeblendet. Nur wenn **"Sonstiges"** gewaehlt wird, blendet der Dialog das eigene Begruendungsfeld ein, markiert es als Pflichtfeld (mindestens 3 Zeichen) und setzt den Cursor direkt hinein. Ein reines Absenden von `"Sonstiges"` ohne eigene Erlaeuterung wird abgewiesen; beim Wechsel zurueck auf einen Standardgrund wird das Freitextfeld wieder verborgen und geleert.
- **Revisionssicheres Protokoll & automatische ArbZG-/JArbSchG-Neuberechnung:** Jede Anpassung schreibt sofort einen unveraenderlichen Revisionseintrag vom Typ **"Tagesgleiche Eigenanpassung innerhalb Anwesenheit"** (Vorher vs. Nachher, Grund, Zeitstempel), der fuer die Leitung in `/time-tracking/overview` eindeutig als `Eigenanpassung (tagesgleich)` markiert ist. Gesetzliche Mindestpausen (6h/9h fuer Erwachsene bzw. 4,5h/6h fuer Jugendliche) und Netto-Arbeitszeiten werden unmittelbar neu berechnet.
- **Vergangene Tage gesperrt:** Ab dem naechsten Kalendertag ist die tagesgleiche Eigenanpassung technisch gesperrt; fuer vergangene Tage steht weiterhin der regulaere Zeitkorrektur-Antrag unter `/facilities/{facilityId}/requests` zur Verfuegung.

### Pausen-Karenzzeit, kein automatischer Pausenabzug & spontane Mehrzeit ohne Pause

- **Kein automatischer Pausenabzug auf gestempelte Zeiten (bei aktivem ArbZG-/JArbSchG-Warnsystem):** Bei gestempelter Arbeitszeit (Live-Stempeluhr, Kiosk und nachtraeglich korrigierte Stempelzeiten) entspricht die wirksam abgezogene Pause stets exakt der tatsaechlich gestempelten bzw. korrigierten Pause (ggf. abzueglich Pausen-Karenz; `0 Min.`, wenn im Kita-Alltag keine Pause genommen werden konnte). So entstehen z. B. bei `07:30 - 15:00` ohne Pause keine ungerechten `-00:30` Minusstunden gegen ein `07:30`-Tagessoll. Gleichzeitig bleiben saemtliche gesetzlichen **ArbZG-/JArbSchG-Warnhinweise** auf dem Stempeluhr-Dashboard sowie die rollierenden **Leitungs-Alarme (`Haeufung von Pausen-Hinweisen`)** zu 100 % aktiv, sobald eine Schicht die gesetzlichen Schwellen ueberschreitet und nicht durch gestempelte Pausen oder gueltige Block-Luecken gedeckt ist. Im reinen Dienstplan-Modus (ohne Stempeluhr) bleibt die automatische gesetzliche Pausenberechnung unveraendert aktiv.
- **Pausen-Karenzzeit:** In den Einrichtungs-Einstellungen (Standard: **10 Minuten**, einstellbar 0-30 Minuten) kann eine Karenzzeit hinterlegt werden, damit minimale Ueberschreitungen einer genommenen gesetzlichen Pause im Alltag sauber behandelt werden.
- **Spontane Mehrzeit ohne Pause:** Ueberschreitet die gewaehlte Arbeitszeit beim Ausstempeln sowohl die geplante Schicht als auch die gesetzliche Pausenschwelle (6 Stunden fuer Erwachsene bzw. 4,5 Stunden fuer Jugendliche) und es wurde **keine Pause gestempelt**, bietet der Dialog die Option **"Spontane Mehrzeit ohne Pause"** inklusive Begruendungsfeld an. Das Ereignis wird mit Grund dokumentiert und loest den gesetzlichen Pausenhinweis sowie bei Haeufung den Hinweis fuer die Leitung aus.

---

## 3. Leitungs-Uebersicht, Alarme, Vier-Augen-Prinzip & Historie

Die Einrichtungsleitung (sowie berechtigte Planer/Traeger) oeffnet die Team-Uebersicht unter `/facilities/{facilityId}/time-tracking/overview`:

- **Vollstaendige 3-Ebenen-Sicht:** Vergleiche fuer jeden Tag Plan, Abgerechnetes Ist und Physische Anwesenheit inklusive Pausen und Status.
- **Automatische Leitungs-Alarme:** In einem rollierenden Beobachtungsfenster (Standard: **30 Tage**, einstellbar 7-365 Tage) meldet das System pro Mitarbeiter zwei Arten von Auffaelligkeiten:
  1. **Haeufung von Pausen-Hinweisen:** Ab der konfigurierten Anzahl (Standard: **3 Hinweise** im Zeitfenster).
  2. **Spontane Mehrzeit-Summe:** Ab der konfigurierten Minuten-Schwelle (Standard: **120 Minuten** im Zeitfenster). Hierzu zaehlen symmetrisch sowohl spaetere Ausstempel-Mehrzeiten als auch bewusst gewertete fruehere Arbeitsbeginne vor Planbeginn (inkl. der dokumentierten Fruehbeginn-Gruende, ohne Doppelzaehlung am selben Tag).
     Die wichtigsten Alarme erscheinen auch direkt als Warnung auf dem Heute-Dashboard.
- **Nachtraegliche Korrekturen & Vier-Augen-Bestaetigung (inkl. 3+ Bloecke & Pausen-Erhalt):**
  - Wurde ein Stempel vergessen oder falsch gesetzt, kann die Leitung (bzw. ein berechtigter Planer) den Eintrag ueber die Uebersicht nachtraeglich korrigieren - immer mit **Pflichtbegruendung**.
  - Der Korrektur-Dialog unterstuetzt vollstaendig **3 oder mehr Arbeitsbloecke** (ueber **"+ Weiteren Arbeitsblock hinzufuegen"** inkl. eigenem Arbeitsort `Vor Ort` / `Homeoffice / Telearbeit` pro Block), sodass bestehende Bloecke 3+ beim Speichern niemals verloren gehen. Alle gueltigen gestempelten Pausenintervalle innerhalb der neuen Arbeitsbloecke bleiben fuer die `Pausenzeit`-Spalte erhalten, und die gesetzliche Pausenpruefung beruecksichtigt altersgenau (`isMinorOnDate`) die Vorgaben nach ArbZG bzw. JArbSchG.
  - Jede Aenderung wird in der **unveraenderlichen Revisionshistorie** (`Vorher -> Nachher`, Wer, Wann, Grund) festgehalten.
  - Die betroffene Mitarbeiterin erhaelt sofort eine Benachrichtigung (Glocke + Dashboard) und prueft die Korrektur im **Vier-Augen-Verfahren**: Sie kann die Aenderung auf `/facilities/{facilityId}/time-tracking` **bestaetigen** oder mit Kommentar **Einspruch einlegen**.

---

## 4. Einrichtungs-Kiosk- / Karten-Login mit PIN (`/kiosk` & `/kiosk/{facilityId}`)

Fuer gemeinsam genutzte Tablets oder PCs im Eingangsbereich bietet jede Einrichtung (im DB-Modus bei aktiver Stempeluhr) eine eigene Kiosk-Seite unter `/kiosk/{facilityId}`.

> **Hinweis zu den Einstellungen:** In `/facilities/{id}/settings` aktiviert die Option **"Live-Stempeluhr fuer diese Einrichtung aktivieren (aktiviert auch die Kiosk- / Karten-Login-Seite)"** sowohl die persoenliche Stempeluhr als auch den Einrichtungs-Kiosk. Auf dem Einrichtungs-Dashboard (`/facilities/{facilityId}/dashboard`) erscheint bei aktivem Kiosk zusaetzlich ein direkter Shortcut-Button **"Stempeluhr-Kiosk oeffnen"**.

### Datenschutzsicherer Einstieg ueber `/kiosk` & merkfaehiger Kiosk-Code

Direkt auf der Anmeldeseite (`/login`) befindet sich der Link **"Zum Stempeluhr-Kiosk"** (`/kiosk`). Die Seite `/kiosk` zeigt bewusst keine Liste aller Einrichtungen und schuetzt so vor Mandanten-Ausspaehung:

1. **Bereits eingerichtetes Kiosk-Geraet (`kiosk_device_id`-Cookie):** Ist der Browser genau einer aktiven Kiosk-Einrichtung zugeordnet, leitet `/kiosk` automatisch direkt auf `/kiosk/{facilityId}` weiter. Bei mehreren freigeschalteten Einrichtungen werden ausschliesslich diese eigenen Einrichtungskarten angezeigt.
2. **Bereits angemeldetes Konto:** Ist bereits eine Person angemeldet, deren Einrichtung den Kiosk aktiv hat, leitet `/kiosk` direkt zu ihrer Kiosk-Seite weiter.
3. **Einrichtungs-Code (Kiosk-Kuerzel):** In `/facilities/{id}/settings` kann die Leitung optional einen eindeutigen, merkfaehigen **Kiosk-Code** hinterlegen (3 bis 40 Zeichen, Kleinbuchstaben `a-z`, Ziffern `0-9` und Bindestrich `-`, z. B. `kita-sonne` oder `1042`). Mitarbeitende geben diesen Code auf `/kiosk` ein und gelangen ohne lange Einrichtungs-UUID direkt auf `/kiosk/{facilityId}`. Unbekannte oder deaktivierte Codes liefern lediglich einen neutralen Hinweis.

### So funktioniert der Kiosk im Alltag

1. **Erste Anmeldung am Kiosk-Geraet:**
   - Nutze die Karte **"Normaler Login (E-Mail & Passwort)"** und melde dich mit deiner Login-Adresse (auch fiktive Traeger-Adresse moeglich) und deinem Passwort an.
   - Im anschliessenden Schritt `/kiosk/{facilityId}/pin-setup` kannst du optional deine **4- bis 12-stellige Ziffern-PIN** fuer dieses Geraet aktivieren oder den Schritt ueberspringen, um normal im Dienstplan/Dashboard zu arbeiten.
2. **Schnelles Stempeln per Karte + PIN:**
   - Beim naechsten Mal tippst du einfach auf deine Karte (mit deinem Namen und optionalem 1:1-Profilbild) und gibst deine Ziffern-PIN ein.
   - Du landest auf dem reduzierten Stempeluhr-Bildschirm `/kiosk/{facilityId}/punch`, auf dem **ausschliesslich** Einchecken (inkl. Fruehbeginn-Begruendung), Pause, Auschecken, die tagesgleiche Eigenanpassung innerhalb der physischen Anwesenheit inklusive Live-Tagesuebersicht (Brutto, Pausen, Netto, Mehrzeit heute), die kompakte 2-Spur-Tagestimeline sowie die reine Lese-Vorschau **"Dein Dienstplan (Heute & Naechster Dienst)"** (ohne Links zu anderen Bereichen) moeglich sind.
   - **Sicherer Kiosk-Standard fuer Arbeitsort (`Vor Ort`):** Am gemeinsamen Einrichtungs-Kiosk ist der Arbeitsort beim Einchecken **immer sicher auf `Vor Ort` voreingestellt** - auch wenn du fuer deine persoenliche Stempeluhr `Homeoffice / Telearbeit` als Standard gewaehlt hast. Die manuelle Umschaltung **`Vor Ort` | `Homeoffice / Telearbeit`** erscheint am Kiosk ausschliesslich dann, wenn **sowohl** die Leitungs-Freigabe `Homeoffice / Telearbeit erlaubt` aktiv ist **als auch** du selbst unter `/account/security` die Option _"Manuelle Homeoffice-Umschaltung am Einrichtungs-Kiosk erlauben"_ aktiviert hast (und bleibt selbst dann auf `Vor Ort` vorausgewaehlt). Links zu Homeoffice-Antraegen erscheinen am Kiosk niemals (Kiosk-Firewall).
3. **Strikte Kiosk-Sicherheit, isolierte Touch-Shell & automatische Rueckkehr beim Abmelden:**
   - **Vollstaendige UI-Isolation & Touch-Ergonomie (`>= 44px`):** Alle Kiosk-Ansichten (`/kiosk`, `/kiosk/{facilityId}`, `/kiosk/{facilityId}/pin-setup`, `/kiosk/{facilityId}/punch` und die Hinweis-Seite bei deaktiviertem Kiosk) laufen in einer komplett ablenkungsfreien Touch-Shell **ohne** App-Sidebar, **ohne** Topbar und mit **0 Links** zu Dienstplaenen, Antraegen oder Kontodaten. Alle Kiosk-Karten, Ziffernfeld-Tasten, Sortier-Buttons, Stempel-Schaltflaechen und Dialog-Buttons bieten mindestens `44px` Touch-Hoehe sowie ruhig gestaltete `tabular-nums`-Anzeigen in der einheitlichen Markenpalette (`#2b5b84` / `#f4f6f8`).
   - Eine PIN-Sitzung ist vollstaendig isoliert: Alle anderen Seiten (Dienstplan, Antraege, Kontoeinstellungen, Verwaltung) sind in dieser Sitzung gesperrt (`HTTP 403`).
   - Nach **120 Sekunden ohne Eingabe** meldet das System die Kiosk-Sitzung automatisch ab und kehrt zur Kartenuebersicht zurueck.
   - **Kiosk-Rueckkehr fuer alle Kiosk-Anmeldungen:** Wer sich ueber `/kiosk/{facilityId}` anmeldet - egal ob per **Kiosk-PIN** oder per **E-Mail + Passwort** (mit oder ohne PIN-Aktivierung sowie mit oder ohne Zwei-Faktor-Pruefung `/mfa/verify`) - landet beim Abmelden (`/logout` oder `/kiosk/{facilityId}/logout`) sowie nach Ablauf der Sitzungs-Inaktivitaet automatisch wieder auf der Kiosk-Seite `/kiosk/{facilityId}` statt auf `/login`. Selbst wenn ein Kiosk-Logout nach abgelaufenem CSRF-Token, nach dem 120-Sekunden-Kiosk-Timeout oder bei bereits abgelaufener Sitzung ausgeloest wird, fuehrt der Weg immer sauber zurueck auf `/kiosk/{facilityId}` (niemals auf `/login` oder eine Fehlerseite).
   - **Wechsel zur normalen Anmeldung:** Sowohl auf der Kiosk-Einstiegsseite `/kiosk` als auch direkt im Kopfbereich von `/kiosk/{facilityId}` steht ein klar sichtbarer Button **"Zur normalen Anmeldung"** (`/login`) bereit, ueber den man bei Bedarf gezielt zur regulaeren Anmeldeseite wechseln kann.
   - Wie lange eine Karte auf dem Geraet gespeichert bleibt, richtet sich nach der **Kiosk-PIN-Merkdauer** des Traegers (Standard: 30 Tage). Jede Person kann ihre Karte am Kiosk oder unter `/account/security` jederzeit selbst entfernen.
   - Die **Sortierung der Kiosk-Karten** (alphabetisch A-Z oder zuletzt angemeldet) laesst sich unter `/facilities/{id}/settings` als Standard setzen und direkt auf der Kiosk-Seite umschalten.
   - **Automatische Kiosk-Aktualisierung & sichere Sitzungserneuerung im Dauerbetrieb:** Laeuft ein Kiosk-Tablet oder -PC den ganzen Tag oder ueber Nacht im Eingangsbereich, prueft die Kiosk-Startseite (`/kiosk/{facilityId}`) regelmaessig die Inaktivitaet und laedt sich nach **20 Minuten Leerlauf** automatisch sauber neu (sowie beim Wiederaufwecken des Bildschirms), sofern kein PIN- oder Entfernen-Dialog geoeffnet ist und keine Eingaben im E-Mail- oder Passwortfeld stehen. Dadurch bleiben das Sicherheits-Token (CSRF) und die gemerkten Mitarbeiterkarten stets aktuell. Sollte eine Kiosk-Sitzung dennoch einmal vor dem Absenden abgelaufen sein, erhaelt die Person keinen Fehlerbildschirm, sondern wird automatisch auf die aktualisierte Kiosk-Seite mit einem klaren Hinweis zurueckgeleitet und kann sich sofort erneut anmelden.

### Optionale 1:1-Profilbilder fuer Kiosk-Karten & Stempelbildschirm

Fuer eine schnelle Wiedererkennung am Einrichtungs-Tablet kann fuer jedes Benutzerkonto optional ein quadratisches **1:1-Profilbild** hinterlegt werden - entweder selbststaendig unter **`/account/security`** oder durch Einrichtungsleitung/Administration unter **`/accounts/{id}/edit`**:

- **Interaktiver 1:1-Browser-Zuschnitt:** Nach Auswahl einer Bilddatei (**JPEG, PNG, GIF, WebP, BMP, AVIF, ICO oder SVG**) oeffnet sich der Dialog **"Profilbild zuschneiden (1:1)"** mit Ziehen-zum-Verschieben (Maus, Touch und Tastatur), Zoom-Regler (`100 %` bis `400 %`) und einer runden Vorschau-Hilfslinie passend zu den Kiosk-Karten.
- **Automatische Optimierung (> 2 MB -> kompaktes WebP):** Grosse Fotos werden bereits im Browser (und bei deaktiviertem JavaScript zusaetzlich serverseitig bis 12 MB Rohgroesse) automatisch auf **`512 x 512 px`** verkleinert, von Kamera-/GPS-Metadaten befreit und einheitlich als **WebP (`<= 2 MB`)** ausserhalb des oeffentlichen Webroots gespeichert.
- **Geraetegeschuetzte Auslieferung & Initialen-Fallback:** Auf `/kiosk/{facilityId}` und `/kiosk/{facilityId}/punch` werden Profilbilder ausschliesslich fuer das freigeschaltete Kiosk-Geraet (`kiosk_device_id`-Cookie) ausgeliefert. Ohne Profilbild erscheinen automatisch gut lesbare Initialen.

### Installation als Kiosk-App (PWA fuer Windows, Android & iOS/iPadOS) & getrennte App-/Kiosk-Icons

Die Kiosk-Seite `/kiosk/{facilityId}` ist eine installierbare **Progressive Web App (PWA)** mit eigenem Einrichtungs-Manifest (`manifest.webmanifest`, Markenfarben `theme_color: #2b5b84` und `background_color: #f4f6f8`) und einem vollstaendig zustandslosen, datenschutzsicheren Service Worker (`sw.js`, strikt network-only ohne lokale Zwischenspeicherung von Mitarbeiter- oder Stempeldaten und ohne Zugriff auf die PHP-Sitzung, sodass parallele Service-Worker-Updatepruefungen laufende Kiosk-Sitzungen niemals beeinflussen):

- **Windows (Edge / Chrome):** Auf `/kiosk/{facilityId}` erscheint in unterstuetzten Browsern automatisch der Button **"Als App installieren (Windows / Mobil)"** (alternativ ueber das Installations-Symbol in der Adressleiste). Die Kiosk-Stempeluhr oeffnet sich im eigenen Standalone-Fenster ohne Browser-Adressleiste. Fuer den automatischen Start beim Windows-Login kann die Verknuepfung der installierten App in `shell:startup` (`Win + R`) abgelegt oder in Edge unter `edge://apps` fuer den Autostart aktiviert werden.
- **Android (Chrome / Edge):** Installation direkt ueber den Button **"Als App installieren (Windows / Mobil)"** oder das Browser-Menue ("App installieren").
- **iOS / iPadOS (Safari):** Im Teilen-Menue **"Zum Home-Bildschirm"** waehlen; die Stempeluhr startet anschliessend im Vollbildmodus mit eigenem Kiosk-App-Icon. Eine ausklappbare Kurzanleitung steht direkt unten auf der Kiosk-Seite bereit.
- **Getrennte Favicons & Touch-Icons fuer App vs. Kiosk (direkt austauschbar ohne Build):** Die regulaere Web-Anwendung und der Stempeluhr-Kiosk nutzen bewusst getrennte statische Icon-Dateien unter `public/favicon.ico` sowie `public/brand-icons/`, damit Browser-Tabs, Lesezeichen, Desktop-Verknuepfungen und Home-Screen-Icons klar unterscheidbar bleiben und jederzeit durch eigene Einrichtungs- oder Traeger-Icons ersetzt werden koennen. Der Pfad `/brand-icons/` wird bewusst statt `/icons/` verwendet, weil Apache-Webserver (z. B. lokales XAMPP) das Praefix `/icons/` global ueber `Alias /icons/` fuer eigene Verzeichnis-Icons reservieren und dort liegende Projekt-Icons sonst mit `404` fehlschlagen:
  - **Normale Anwendung (11 Dateien):**
    - `public/favicon.ico` (`sizes="any"`, Browser-Standard-Favicon im Webroot)
    - Browser-Favicons: `public/brand-icons/app-favicon-16x16.png` (`16x16`), `public/brand-icons/app-favicon-32x32.png` (`32x32`), `public/brand-icons/app-favicon-48x48.png` (`48x48`), `public/brand-icons/app-favicon-96x96.png` (`96x96`)
    - Android- / Chrome-Icons: `public/brand-icons/app-android-chrome-192x192.png` (`192x192`), `public/brand-icons/app-android-chrome-512x512.png` (`512x512`)
    - Apple-Touch-Icons (iOS / iPadOS): `public/brand-icons/app-apple-touch-icon.png` (`180x180`), `public/brand-icons/app-apple-touch-icon-167x167.png` (`167x167`), `public/brand-icons/app-apple-touch-icon-152x152.png` (`152x152`), `public/brand-icons/app-apple-touch-icon-120x120.png` (`120x120`)
  - **Kiosk-Bereich (`/kiosk*`) & PWA-Manifest (10 Dateien):**
    - Browser-Favicons: `public/brand-icons/kiosk-favicon-16x16.png` (`16x16`), `public/brand-icons/kiosk-favicon-32x32.png` (`32x32`), `public/brand-icons/kiosk-favicon-48x48.png` (`48x48`), `public/brand-icons/kiosk-favicon-96x96.png` (`96x96`)
    - Apple-Touch-Icons (iOS / iPadOS): `public/brand-icons/kiosk-apple-touch-icon.png` (`180x180`), `public/brand-icons/kiosk-apple-touch-icon-167x167.png` (`167x167`), `public/brand-icons/kiosk-apple-touch-icon-152x152.png` (`152x152`), `public/brand-icons/kiosk-apple-touch-icon-120x120.png` (`120x120`)
    - PWA-Manifest-Icons (`GET /kiosk/{facilityId}/manifest.webmanifest`): `public/brand-icons/kiosk-android-chrome-192x192.png` (`192x192`, `purpose: "any"`) und `public/brand-icons/kiosk-android-chrome-512x512.png` (`512x512`, `purpose: "any maskable"`).

---

## 5. Abwesenheits-, Krankmeldungs-, Ruecknahme- & Zeitkorrektur-Antraege (`/facilities/{facilityId}/requests`)

### Fuer Mitarbeitende (12-Monate-Kapazitaetskalender, Direkt-Aktionsleiste, Krankmeldung & Ruecknahme)

Unter `/facilities/{facilityId}/requests` (Tab **`Meine Antraege & Kalender`**) steuern Mitarbeitende saemtliche Abwesenheiten und Krankmeldungen direkt ueber einen modernen, ruhigen **12-Monate-Jahres-Kapazitaetskalender**:

- **Kompakte Konten- & Kontingent-Leiste direkt ueber dem Kalender:** Zeigt auf einen Blick in `tabular-nums` alle eigenen Reststaende fuer das gewaehlte Kalenderjahr: **`Urlaub Rest`**, **`Zeitkonto`**, **`Karenztage JJJJ: X / Y`** (bereits genutzte Karenztage ohne Attest `KO` gegen das wirksame Jahreslimit aus Traeger-Vorgabe bzw. Einrichtungs-Ueberschreibung) sowie bedingt **`AZV`** und **`RT`**. Ist `AZV` oder `RT` fuer die Einrichtung deaktiviert, wird die jeweilige Kachel nur ausgeblendet, wenn der eigene Reststand `0,00` betraegt - besteht noch ein Rest-/Altbestand ungleich `0`, bleibt die Kachel mit dem ruhigen Hinweis **`Altbestand`** sichtbar.
- **12-Monate-Jahres-Kapazitaetskalender mit Jahresumschalter (`?year=JJJJ`, z. B. `2025 | 2026 | 2027`):**
  - Zeigt alle 12 Monate des gewaehlten Jahres uebersichtlich nebeneinander (3x4 auf Desktop, 2x6 auf Tablets, 1x12 auf Smartphones) - vollstaendig **DSGVO-anonymisiert** ohne Namen oder Krankheitsstatus anderer Kolleginnen.
  - Jeder Kalendertag zeigt die Kapazitaets-Toenung (**`Frei`**, **`Knapp`**, **`Belegt`**, **`Feiertag`**, **`Wochenende`**) sowie deutliche eigene Markierungen fuer bereits genehmigte Abwesenheiten (`U`, `AZV`, `RT`, `Mehrzeit`), offene Antraege und eigene Krankmeldungen (`KA`, `KK`, `KO`) samt aussagekraeftigem Detail-Tooltip.
- **Intuitive Klick- & Bereichsauswahl + Direkte Aktionsleiste + Bestaetigungsdialog (`#calendar-action-dialog`):**
  1. **1. Klick** auf einen Tag markiert diesen Einzeltag (`Start = Ende`).
  2. **2. Klick** auf einen weiteren Tag markiert den gesamten inklusiven Zeitraum (`Start - Ende`).
  3. **3. Klick** startet eine frische Auswahl (zusaetzlich steht der Button **"Auswahl aufheben"** bereit).
  4. In der **Direkten Aktionsleiste** (alle Buttons touch-freundlich `>= 44px`) waehlst du direkt die gewuenschte Aktion fuer den markierten Zeitraum:
     - **Dauerhaft aktive Kernarten:** **`Urlaub`**, **`Mehrzeitabbau`** (ganztaegig) und **`Mehrzeitabbau (Std.)`** (stundenweise mit `Von Uhrzeit` / `Bis Uhrzeit` im Dialog) sowie die sofortige Selbst-Krankmeldung (**`Krank (Attest)` (`KA`)**, **`Krank (Kind)` (`KK`)** und **`Krank (Karenz)` (`KO`)**, mit Anzeige der verbleibenden Karenztage und Sperre bei Limit `0` bzw. Ausschoepfung).
     - **Konfigurierbare optionale Konten (`AZV`, `RT`, `BU`):** Die Buttons **`AZV`**, **`RT`** und **`BU`** (**Bildungsurlaub**) erscheinen ausschliesslich dann, wenn das jeweilige Konto fuer die Einrichtung aktiv ist (Traeger-Standard bzw. Einrichtungs-Ueberschreibung). Bei deaktivierten Konten weist der Server auch manipulierte POST-Anfragen strikt ab, waehrend bereits frueher eingereichte oder genehmigte Antraege in der Historie sichtbar, entscheidbar und zur Ruecknahme beantragbar bleiben. Genehmigter **Bildungsurlaub (`BU`)** wird automatisch als `Bildungsurlaub` in den Wochenplan eingetragen, im Jahreszaehler `BU` gezaehlt und bei genehmigter Ruecknahme wieder sauber entfernt.
     - **Eigene antragsfaehige Code-Vorlagen aus "Notiz- & Code-Vorlagen":** Jede aktive Traeger- oder Einrichtungs-Vorlage mit aktivierter Option **"Auf der Antragsseite als Button anbieten"** erscheint automatisch als eigener Button direkt in der Aktionsleiste (z. B. **`Sonderurlaub`** fuer Kuerzel `SU`) und im Auswahlfeld von `#calendar-action-dialog`. Nach Genehmigung durch die Leitung traegt das System das genaue Kuerzel in den Wochenplan ein (bei `HintOnly`/`NoBreakOverride` bleiben bestehende Schichtbloecke und andere `|`-Notizen erhalten); sensible eigene Codes werden fuer Kolleginnen im Gesamtplan strikt DSGVO-neutral als `"Abwesend"` maskiert. Bei genehmigter Ruecknahme entfernt das System ausschliesslich dieses Code-Token aus dem Dienstplan. Nicht als antragsfaehig markierte Codes werden serverseitig abgelehnt.
     - **`Ruecknahme beantragen`** _(aktiv, sobald der ausgewaehlte Zeitraum zu einer eigenen bereits genehmigten Abwesenheit gehoert)_.
  5. Der barrierefreie **Bestaetigungsdialog (`#calendar-action-dialog`)** zeigt Aktion, exakten Zeitraum (auch direkt ueber Datumsfelder bearbeitbar fuer Tastatur- und Screenreader-Bedienung), berechnete Arbeitstage sowie die Kontingent-Wirkung und sendet den Antrag CSRF-geschuetzt ab. Fuer Urlaub, AZV, RT, BU, eigene Code-Vorlagen, Mehrzeitabbau und Ruecknahme ist ein optionales Feld `"Hinweis / Begruendung (optional)"` verfuegbar (AES-256-GCM verschluesselt gespeichert).
- **Sofortige Selbst-Krankmeldung (`KA`, `KK`, `KO`) - EFZG-konform & DSGVO-streng ohne Grund:**
  - Mitarbeitende melden sich direkt selbst fuer **`Krank (Attest)` (`KA`)**, **`Krank (Kind)` (`KK`)** oder **`Krank (Karenz)` (`KO`)** krank.
  - **Strikte DSGVO-Regel (kein Grund-/Diagnosefeld):** Bei `KA`, `KK` und `KO` wird bewusst **keinerlei Grund-, Notiz- oder Diagnosefeld** angeboten, akzeptiert oder gespeichert.
  - **Sofortige Aktivierung im Dienstplan:** Die Krankmeldung wird ohne Genehmigungswartezeit unmittelbar im System protokolliert, traegt `KA` / `KK` / `KO` direkt an allen betroffenen Arbeitstagen in die zugehoerigen Wochenplaene ein (fuer Kolleginnen strikt als neutrales `"Abwesend"` maskiert) und benachrichtigt die Einrichtungsleitung sofort per Glocke (und opt-in E-Mail).
  - **Karenztag-Limit (`KO`):** Das System zaehlt serverseitig alle bereits genutzten `KO`-Arbeitstage im jeweiligen Kalenderjahr (aus Wochenplan und aktiven Krankmeldungen ohne Doppelzaehlung). Wuerde eine neue `KO`-Meldung das wirksame Jahreslimit ueberschreiten (oder ist das Limit `0`), weist der Server die Meldung mit einem klaren deutschen Hinweis auf **`Krank (Attest)` (`KA`)** ab.
- **Stornierung & Ruecknahme-Antrag fuer genehmigte Abwesenheiten:**
  - Solange ein Abwesenheitsantrag noch **offen (`pending`)** ist, kann er wie gewohnt mit 1 Klick sofort selbst storniert werden.
  - Fuer bereits **genehmigte** Abwesenheiten (`U`, `AZV`, `RT`, `Mehrzeitabbau` / stundenweiser `Mehrzeitabbau`) koennen Mitarbeitende ueber den Kalender oder direkt in der Antragsliste eine **Ruecknahme beantragen** (`Ruecknahme beantragen`, optional mit kurzem Hinweis, AES-256-GCM verschluesselt gespeichert). Doppelte offene Ruecknahme-Antraege fuer dieselbe Abwesenheit werden verhindert; die Einrichtungsleitung wird sofort benachrichtigt.
- **Arbeitszeitkorrektur beantragen - jetzt gebuendelt unter `"Tausch & Zeit anpassen"` (`/facilities/{facilityId}/schedule/changes#time-correction-form`):**
  - Um `Meine Antraege` uebersichtlich auf Abwesenheiten, Krankmeldungen und Homeoffice-Freischaltung zu fokussieren, befindet sich das Formular **`Arbeitszeitkorrektur beantragen (Stempeluhr)`** samt der Liste **"Meine Arbeitszeitkorrektur-Antraege"** (`#own-time-corrections`) direkt auf der Seite **`Tausch & Zeit anpassen`** (`/facilities/{facilityId}/schedule/changes`). Alle Buttons `"Zeitkorrektur beantragen"` bzw. `"Korrektur beantragen"` auf dem Dashboard, der Stempeluhr (bei vergessener Ausstempelung) und in der Monats-Zeiterfassung (`Nicht gestempelt` / `Nicht ausgestempelt`) fuehren mit vorausgefuelltem Datum (`?date=JJJJ-MM-TT#time-correction-form`) direkt dorthin.
  - **Idiotensichere Live-Tagesvorschau direkt ueber den Eingabefeldern:** Schon beim Oeffnen der Seite (und sofort bei jedem Datumswechsel per eigenem JSON-Endpunkt) zeigt eine ruhige Informationsbox genau an, was am gewaehlten Tag aktuell gestempelt wurde - inklusive aller Arbeitsbloecke (mit `[HO]`-Kennzeichnung bei Homeoffice), aller gestempelten Pausenintervalle samt Gesamtpause in Minuten, des Sitzungsstatus (`Ausgestempelt`, `Offene Stempelung ab HH:MM Uhr (nicht ausgestempelt)` oder `Keine Stempelung erfasst`) sowie der freigegebenen geplanten Schicht als Kontext.
  - **1-Klick `"Aktuelle Zeiten uebernehmen"`:** Uebernimmt Beginn, Ende und gestempelte Pausenminuten sofort in die Korrekturfelder, sodass nur noch die fehlerhafte Uhrzeit angepasst und die Pflichtbegruendung (mind. 5 Zeichen) eingetragen werden muss.
  - **Datenschutz & Sicherheit:** Die Live-Tagesvorschau zeigt ausschliesslich die eigenen Daten des angemeldeten verknuepften Mitarbeiterkontos (niemals Daten anderer Kolleginnen; im Kiosk-PIN-Modus strikt `403`).
- **Homeoffice- / Telearbeit-Freischaltung beantragen (`#remote-work-request-form`):** Ist Homeoffice / Telearbeit fuer dein Profil noch nicht freigeschaltet, kannst du unter `#remote-work-request-form` (oder direkt auf `/facilities/{facilityId}/time-tracking`) eine einmalige Freischaltung mit optionaler Begruendung beantragen und den Status deiner Anfragen verfolgen.

### Fuer Einrichtungsleitung (Genehmigen, `"Attest verlangen"`, Ruecknahmen, Kontingente & Krankmeldungs-Assistent)

Auf derselben Seite `/facilities/{facilityId}/requests` (Tab **`Genehmigungen & Kontingente`**) sieht die Leitung zusaetzlich alle Verwaltungs- und Entscheidungsbereiche:

- **Antraege pruefen & entscheiden:** Genehmigen oder Ablehnen (mit optionalem/erklaerendem Ablehnungsgrund im `#request-reject-dialog`) fuer Abwesenheitsantraege, Arbeitszeitkorrektur-Antraege (zusaetzlich auch direkt unter **`Tausch & Freigaben`** `/facilities/{facilityId}/schedule/changes#management-time-corrections` erreichbar) sowie **Homeoffice- / Telearbeit-Freigabeantraege** (1-Klick-Button **"Freischalten"** aktiviert sofort `Homeoffice / Telearbeit erlaubt` im Mitarbeiterprofil und benachrichtigt den Mitarbeitenden).
  - Bei **Genehmigung eines Abwesenheitsantrags** traegt das System die Abwesenheit automatisch an allen betroffenen Arbeitstagen in die entsprechenden Wochenplaene ein und informiert den Mitarbeitenden per Glocke (und optional per E-Mail).
- **1-Klick `"Attest verlangen"` bei aktiven Karenztag-Krankmeldungen (`KO`):**
  - Aktive Karenztag-Krankmeldungen (`KO`) erscheinen uebersichtlich im Genehmigungs-Tab mit dem Button **"Attest verlangen"**.
  - Im CSP-sicheren Dialog (`#require-certificate-dialog`) kann optional eine kurze administrative Notiz (z. B. `"Bitte aerztliches Attest ab dem 1. Tag einreichen"`, AES-256-GCM verschluesselt gespeichert) ergaenzt werden.
  - Beim Bestaetigen wandelt das System alle betroffenen Tage im Wochenplan sauber von **`KO` -> `KA`** um (die Krankmeldung bleibt aktiv und wird niemals geloescht!), aktualisiert den Status der Krankmeldung auf `Attest angefordert`, **gibt das Karenztag-Kontingent des Mitarbeitenden sofort wieder frei** und benachrichtigt den Mitarbeitenden per Glocke (und opt-in E-Mail).
- **Ruecknahme-Antraege entscheiden (`Ruecknahme genehmigen` / `Ablehnen`):**
  - Offene Ruecknahme-Antraege fuer genehmigte Abwesenheiten erscheinen im Genehmigungs-Tab mit 1-Klick-Aktion **"Ruecknahme genehmigen"** sowie **"Ablehnen"** (`#request-reject-dialog`).
  - **Bei Genehmigung:** Das System entfernt gezielt das Abwesenheitskuerzel bzw. den stundenweisen Mehrzeitabbau aus allen betroffenen Wochenplaenen (unbeteiligte Tagesereignisse, sonstige `|`-Notizen, Bemerkungen und Stempelzeiten bleiben vollstaendig erhalten), sodass Urlaubs-, AZV-, RT- bzw. Mehrzeitkonten automatisch wieder gutgeschrieben werden, setzt den Antrag auf storniert und benachrichtigt den Mitarbeitenden.
  - **Bei Ablehnung:** Die urspruenglich genehmigte Abwesenheit bleibt unveraendert bestehen und der Mitarbeitende erhaelt die Ablehnungs-Benachrichtigung inklusive Grund.
- **Ferien- & Haus-Kontingente pflegen:** Definiere maximale gleichzeitige Abwesenheiten fuer das gesamte Haus oder fuer einzelne Bereiche - dauerhaft oder fuer konkrete Zeitraeume (z. B. Sommerferien, Brueckentage). Das System zeigt bereits bei der Antragspruefung sofort an, ob eine Kontingentregel eingehalten oder ueberschritten wird.
- **Krankmeldungs-Assistent durch die Leitung (`von - bis`):**
  - Waehle Mitarbeiterin, Zeitraum (`von - bis`) und Art (`Krank`, `Krank mit Attest`, `Karenztag` oder `Kindkrank`).
  - Der Assistent traegt die Krankmeldung mit einem Klick ueber alle betroffenen Arbeitstage (auch wochenuebergreifend) im Dienstplan ein, aktualisiert die Jahreszaehler und weist auf nun unbesetzte Schichten hin.

---

## 6. Revisionssichere Mehrzeit-Gutschriften durch die Einrichtungsleitung (`/facilities/{facilityId}/overtime-credits`)

In der Kita-Praxis faellt geplante MPA (mittelbare paedagogische Arbeitszeit) bei Personalengpaessen haeufig aus, sodass Mitarbeitende ein anstehendes Entwicklungsgespraech, Portfolio-Dokumentation oder Sonderaufgaben nach Absprache zu Hause oder ausserhalb regulaerer Schichten erledigen. Unter **`/facilities/{facilityId}/overtime-credits`** (auch direkt ueber die linke Seitennavigation in der Gruppe **"Einrichtung & Personal"** -> **"Mehrzeit-Gutschriften"** sowie ueber die Team-Stempelzeiten-Uebersicht erreichbar) kann die Einrichtungsleitung diese vereinbarte Zeit revisionssicher auf das Mehrstundenkonto gutschreiben.

### Berechtigungen & Datenschutz (DSGVO)

- **Verwaltung nur fuer berechtigte Leitungsrollen:** Ausschliesslich Rollen mit dem Recht `overtime_credit.manage` (**Einrichtungsleitung**, **Admin**, **Superadmin** sowie **Traeger** mit delegiertem Recht) koennen die Verwaltungsseite oeffnen, Gutschriften vergeben oder stornieren. **Dienstplaner** und **Mitarbeitende** erhalten stets `403 Forbidden` und sehen den Navigationspunkt nicht.
- **Strikte DSGVO-Isolation:** Mitarbeitende sehen ausschliesslich ihre **eigenen** Mehrzeit-Gutschriften (unter `/facilities/{facilityId}/time-tracking` im Abschnitt **"Meine Mehrzeit-Gutschriften (Leitung)"** sowie in ihrer eigenen Monats-Zeiterfassung). Kolleginnen, Bereichs-/Etagenplaene und Kiosk-Karten zeigen niemals Gutschriften anderer Personen an.
- **Dual-Storage-Unterstuetzung:** Mehrzeit-Gutschriften funktionieren vollstaendig sowohl im **Datenbank-Modus** als auch im **Datei-/ZIP-Modus** (inkl. Export/Import in der `.zip`-Arbeitsdatei und Moduswechsel) - auch dann, wenn die optionale Live-Stempeluhr ausgeschaltet ist.

### Mehrzeit gutschreiben ("Mehrzeit gutschreiben")

1. Waehle **Mitarbeiter/in** (aktive Mitarbeitende dieser Einrichtung) und das **Bezugsdatum** (bestimmt eindeutig die Kalenderwoche, den Monat und die Abrechnungsperiode laut Jahresabschluss-Stichtag).
2. Trage die vereinbarte Dauer in **Stunden (`0..24`)** und **Minuten (`0..59`)** ein (z. B. `1` Std. `30` Min. fuer `+01:30 h`; `00:00 h` und mehr als `24:00 h` pro Einzelbuchung werden abgelehnt).
3. Waehle mit **einem Klick** eine passende Kita-Vorlage als Grund:
   - `MPA nachgearbeitet (Entwicklungsgespraech / Portfolio)`
   - `Vorbereitung / Dokumentation zu Hause`
   - `Sonderarbeit ausserhalb der Dienstzeit`
   - `Elternabend / Veranstaltung`
   - `Fortbildung / Fachliteratur ausserhalb Dienstzeit`
   - `Sonstiges`
4. **Freitext nur bei `"Sonstiges"`:** Alle Standard-Vorlagen koennen sofort mit 1 Klick gespeichert werden. Erst bei Auswahl von `"Sonstiges"` blendet sich das Freitextfeld ein und verlangt eine eigene Begruendung (mind. 3, max. 500 Zeichen).
5. **Reine Netto-Mehrzeit:** Aktive Gutschriften zaehlen als reine Netto-Mehrzeit (`+HH:MM h`) direkt im Ueberstunden-Saldo. Sie erhoehen **niemals** das vertragliche Wochen-Soll, veraendern **niemals** physische Kiosk-Stempelzeiten und loesen **keine** kuenstlichen ArbZG-Pausenabzuege aus.

### Revisionssichere Stornierung & Benachrichtigungen

- **Kein stilles Loeschen:** Einmal vergebene Gutschriften werden niemals geloescht. Bei einem Fehler klickt die Leitung auf **"Stornieren"**, traegt im Dialog einen verpflichtenden **Stornierungsgrund** (mind. 3 Zeichen) ein und bestaetigt.
- **Sofortige Saldenkorrektur & Protokoll:** Stornierte Gutschriften bleiben im Protokoll sowie in der Zeiterfassung mit Status **`Storniert`**, Zeitstempel, Namen der stornierenden Person und Stornierungsgrund sichtbar, fliessen jedoch sofort mit **`00:00 h`** in Wochenplan, Zeiterfassung, Jahreszusammenfassung und Jahreswechsel ein. Sowohl Vergabe (`overtime_credit.granted`) als auch Stornierung (`overtime_credit.revoked`) werden zusaetzlich im Sicherheits-Audit-Log protokolliert.
- **Transparente Mitarbeiter-Benachrichtigung:** Bei jeder Vergabe und jeder Stornierung erhaelt der verknuepfte aktive Mitarbeiter-Account automatisch eine **In-App-Benachrichtigung** (Glocke) mit Datum, Dauer, Begruendung bzw. Stornierungsgrund und Namen der freigebenden Leitung sowie - sofern konfiguriert, nicht fiktiv und per Mail-Opt-in aktiviert - eine **E-Mail-Benachrichtigung**.

---

**Zurueck:** [04 - Dienstplanung & Automatisierung](04-dienstplanung-und-automatisierung.md) | **Weiter:** [06 - Berichte, Zeiterfassung & Jahreswechsel](06-berichte-zeiterfassung-und-jahreswechsel.md)
