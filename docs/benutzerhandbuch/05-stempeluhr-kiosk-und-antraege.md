# 05 - Live-Stempeluhr, Einrichtungs-Kiosk, Antraege & Krankmeldungen

Alle Funktionen dieses Kapitels sind im **Datenbank-Modus (`database`)** verfuegbar. Die Live-Stempeluhr ist optional und wird pro Einrichtung unter `/facilities/{id}/settings` aktiviert.

---

## 1. Das 3-Ebenen-Zeitmodell

Um gleichzeitig rechtssicher, transparent und praxistauglich fuer Kita, Hort und Schule zu bleiben, trennt die Anwendung Arbeitszeiten konsequent in **drei Ebenen**:

1. **Ebene 1 - Originalplan (Soll-Schicht):** Die im Wochenplan geplante Dienstzeit (z. B. `08:00 - 15:00`). Sie bleibt als Referenz fuer Planung und Besetzungsauswertungen erhalten.
2. **Ebene 2 - Abgerechnetes Ist:** Die fuer Zeiterfassung, Monatsbericht und Ueberstundenkonto massgebliche Arbeitszeit (entsteht aus den gestempelten und ggf. beim Ein-/Auschecken bestaetigten Abrechnungszeiten oder aus genehmigten Korrekturen).
3. **Ebene 3 - Physische Anwesenheit:** Die exakten, unverfaelschten Zeitstempel, wann die Person das Haus tatsaechlich betreten und verlassen hat (z. B. `07:48` eingestempelt, Abrechnungsbeginn `08:00` gewaehlt).

Unter `/facilities/{id}/settings` legt die Leitung ausserdem fest, ob das Ueberstundenkonto der Einrichtung auf Basis des Dienstplans oder der abgerechneten Stempelzeiten berechnet wird.

---

## 2. Persoenliche Live-Stempeluhr (`/facilities/{facilityId}/time-tracking`)

Auf `/facilities/{facilityId}/time-tracking` (sowie ueber das Heute-Dashboard) stempeln Mitarbeitende ihren Arbeitstag:

- **Einstempeln (Arbeitsbeginn)**
- **Pause starten / Pause beenden**
- **Ausstempeln (Arbeitsende)**

### Check-in- und Check-out-Rueckfragen (2er- & 4er-Auswahl)

Weicht der physische Stempelzeitpunkt um mindestens die eingestellte **Abweichungsschwelle** vom Dienstplan ab (Standard: **5 Minuten**, konfigurierbar zwischen 0 und 60 Minuten), fragt das System gezielt nach:

- **Beim Einstempeln (2er-Auswahl):** Beispiel: Dienstplan beginnt `08:00`, Stempelzeit ist `07:45`. Du waehlst zwischen:
  1. `Ab 08:00 Uhr (geplanter Beginn)` - du bist frueher angekommen, Arbeitszeit zaehlt ab Dienstbeginn.
  2. `Ab 07:45 Uhr (sofort)` - du arbeitest ab sofort (z. B. abgesprochene Vorarbeit).
- **Beim Ausstempeln (2er- oder 4er-Auswahl):**
  - Gab es nur am Ende (oder nur am Beginn) eine Abweichung, erscheinen **2 Optionen** (geplante vs. tatsaechliche Zeit).
  - Gab es sowohl beim Beginn als auch beim Ende eine Abweichung, bietet die **4er-Auswahl** alle gueltigen Kombinationen an (`Geplant/Geplant`, `Tatsaechlich/Tatsaechlich`, `Geplanter Beginn / tatsaechliches Ende`, `Tatsaechlicher Beginn / geplantes Ende`).

### Pausen-Karenzzeit & spontane Mehrzeit ohne Pause

- **Pausen-Karenzzeit:** In den Einrichtungs-Einstellungen (Standard: **10 Minuten**, einstellbar 0-30 Minuten) kann eine Karenzzeit hinterlegt werden, damit minimale Ueberschreitungen im Alltag sauber behandelt werden.
- **Spontane Mehrzeit ohne Pause:** Ueberschreitet die gewaehlte Arbeitszeit beim Ausstempeln sowohl die geplante Schicht als auch die gesetzliche Pausenschwelle (6 Stunden fuer Erwachsene bzw. 4,5 Stunden fuer Jugendliche) und es wurde **keine Pause gestempelt**, bietet der Dialog die Option **"Spontane Mehrzeit ohne Pause"** inklusive Begruendungsfeld an. Das Ereignis wird dokumentiert und loest bei Bedarf einen Hinweis fuer die Leitung aus.

---

## 3. Leitungs-Uebersicht, Alarme, Vier-Augen-Prinzip & Historie

Die Einrichtungsleitung (sowie berechtigte Planer/Traeger) oeffnet die Team-Uebersicht unter `/facilities/{facilityId}/time-tracking/overview`:

- **Vollstaendige 3-Ebenen-Sicht:** Vergleiche fuer jeden Tag Plan, Abgerechnetes Ist und Physische Anwesenheit inklusive Pausen und Status.
- **Automatische Leitungs-Alarme:** In einem rollierenden Beobachtungsfenster (Standard: **30 Tage**, einstellbar 7-365 Tage) meldet das System pro Mitarbeiter zwei Arten von Auffaelligkeiten:
  1. **Haeufung von Pausen-Hinweisen:** Ab der konfigurierten Anzahl (Standard: **3 Hinweise** im Zeitfenster).
  2. **Spontane Mehrzeit-Summe:** Ab der konfigurierten Minuten-Schwelle (Standard: **120 Minuten** im Zeitfenster).
     Die wichtigsten Alarme erscheinen auch direkt als Warnung auf dem Heute-Dashboard.
- **Nachtraegliche Korrekturen & Vier-Augen-Bestaetigung:**
  - Wurde ein Stempel vergessen oder falsch gesetzt, kann die Leitung (bzw. ein berechtigter Planer) den Eintrag ueber die Uebersicht nachtraeglich korrigieren - immer mit **Pflichtbegruendung**.
  - Jede Aenderung wird in der **unveraenderlichen Revisionshistorie** (`Vorher -> Nachher`, Wer, Wann, Grund) festgehalten.
  - Die betroffene Mitarbeiterin erhaelt sofort eine Benachrichtigung (Glocke + Dashboard) und prueft die Korrektur im **Vier-Augen-Verfahren**: Sie kann die Aenderung auf `/facilities/{facilityId}/time-tracking` **bestaetigen** oder mit Kommentar **Einspruch einlegen**.

---

## 4. Einrichtungs-Kiosk- / Karten-Login mit PIN (`/kiosk/{facilityId}`)

Fuer gemeinsam genutzte Tablets oder PCs im Eingangsbereich bietet jede Einrichtung (im DB-Modus bei aktiver Stempeluhr) eine eigene Kiosk-Seite unter `/kiosk/{facilityId}` (den direkten Link findet die Leitung in der Stempeluhr-Uebersicht).

### So funktioniert der Kiosk im Alltag

1. **Erste Anmeldung am Kiosk-Geraet:**
   - Tippe auf die letzte Karte **"Anderes Konto / Normaler Login"** und melde dich mit deiner Login-Adresse (auch fiktive Traeger-Adresse moeglich) und deinem Passwort an.
   - Setze das Haekchen **"Auf diesem Geraet merken"**, damit deine persoenliche Karte kuenftig direkt auf dem Kiosk erscheint.
   - Hast du noch keine Kiosk-PIN gesetzt, fuehrt dich `/kiosk/{facilityId}/pin-setup` direkt zur Vergabe deiner **4- bis 12-stelligen Ziffern-PIN**.
2. **Schnelles Stempeln per Karte + PIN:**
   - Beim naechsten Mal tippst du einfach auf deine Karte (mit deinem Namen und optionalem 1:1-Profilbild) und gibst deine Ziffern-PIN ein.
   - Du landest auf dem reduzierten Stempeluhr-Bildschirm `/kiosk/{facilityId}/punch`, auf dem **ausschliesslich** Einchecken, Pause und Auschecken moeglich sind.
3. **Strikte Kiosk-Sicherheit:**
   - Eine PIN-Sitzung ist vollstaendig isoliert: Alle anderen Seiten (Dienstplan, Antraege, Kontoeinstellungen, Verwaltung) sind in dieser Sitzung gesperrt (`HTTP 403`).
   - Nach **120 Sekunden ohne Eingabe** meldet das System die Kiosk-Sitzung automatisch ab und kehrt zur Kartenuebersicht zurueck.
   - Wie lange eine Karte auf dem Geraet gespeichert bleibt, richtet sich nach der **Kiosk-PIN-Merkdauer** des Traegers (Standard: 30 Tage). Jede Person kann ihre Karte am Kiosk oder unter `/account/security` jederzeit selbst entfernen.
   - Die **Sortierung der Kiosk-Karten** (z. B. alphabetisch oder nach Bereich) laesst sich unter `/facilities/{id}/settings` anpassen.

---

## 5. Abwesenheits- & Zeitkorrektur-Antraege (`/facilities/{facilityId}/requests`)

### Fuer Mitarbeitende (Antrag stellen & Kapazitaetskalender)

Unter `/facilities/{facilityId}/requests` koennen Mitarbeitende:

- **Abwesenheitsantraege einreichen:**
  - Arten: **Urlaub**, **AZV**, **Regenerationstag (RT)** und **Mehrzeitabbau / Ueberstundenabbau**.
  - Waehlbar **tageweise** (`von - bis`) oder **teilweise / stundenweise** (z. B. `0,25`, `0,5`, `0,75` oder konkreter Zeitraum).
  - Solange ein Antrag noch offen (`pending`) ist, kann er selbst wieder storniert werden.
- **Datenschutzkonformer Kapazitaetskalender:** Zeigt vor dem Antrag farblich an, wie viele Abwesenheitsplaetze an den gewuenschten Tagen noch frei oder bereits belegt sind - vollstaendig anonymisiert ohne Namen oder Abwesenheitsgruende anderer Kolleginnen.
- **Zeitkorrektur-Antrag stellen:** Hast du vergessen zu stempeln oder dich verdrueckt, stelle einen Zeitkorrektur-Antrag mit gewuenschter Zeit und Begruendung (mindestens 5 Zeichen). Bei Genehmigung uebernimmt das System die korrigierten Zeiten direkt in die Stempeluhr (mit Vier-Augen-Nachweis).

### Fuer Einrichtungsleitung (Genehmigen, Kontingente & Krankmeldungs-Assistent)

Auf derselben Seite `/facilities/{facilityId}/requests` sieht die Leitung zusaetzlich die Verwaltungsbereiche:

- **Antraege pruefen & entscheiden:** Genehmigen oder Ablehnen (mit optionalem/erklaerendem Ablehnungsgrund).
  - Bei **Genehmigung eines Abwesenheitsantrags** traegt das System die Abwesenheit automatisch an allen betroffenen Arbeitstagen in die entsprechenden Wochenplaene ein und informiert den Mitarbeitenden per Glocke (und optional per E-Mail).
- **Ferien- & Haus-Kontingente pflegen:** Definiere maximale gleichzeitige Abwesenheiten fuer das gesamte Haus oder fuer einzelne Bereiche - dauerhaft oder fuer konkrete Zeitraeume (z. B. Sommerferien, Brueckentage). Das System zeigt bereits bei der Antragspruefung sofort an, ob eine Kontingentregel eingehalten oder ueberschritten wird.
- **Krankmeldungs-Assistent (`von - bis`):**
  - Waehle Mitarbeiterin, Zeitraum (`von - bis`) und Art (`Krank`, `Krank mit Attest`, `Karenztag` oder `Kindkrank`).
  - Der Assistent traegt die Krankmeldung mit einem Klick ueber alle betroffenen Arbeitstage (auch wochenuebergreifend) im Dienstplan ein, aktualisiert die Jahreszaehler und weist auf nun unbesetzte Schichten hin.

---

**Zurueck:** [04 - Dienstplanung & Automatisierung](04-dienstplanung-und-automatisierung.md) | **Weiter:** [06 - Berichte, Zeiterfassung & Jahreswechsel](06-berichte-zeiterfassung-und-jahreswechsel.md)
