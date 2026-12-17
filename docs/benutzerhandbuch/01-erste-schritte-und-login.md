# 01 - Erste Schritte, Login, Konto & Sicherheit

Dieses Kapitel richtet sich an **alle 6 Benutzerrollen** (Superadmin, System-Admin, Traeger, Einrichtungsleitung, Dienstplaner und Mitarbeitende). Es erklaert den Anmeldeprozess, den Umgang mit Zweifaktor-Authentifizierung (TOTP & Passkeys), die Benachrichtigungs-Glocke, persoenliche Kontoeinstellungen sowie die Bedienung am Smartphone.

---

## 1. Anmeldung (`/login`) und Startseite (`/`)

### Standard-Anmeldung mit E-Mail und Passwort

1. Oeffne die Anmeldeseite unter `/login`.
2. Gib deine **E-Mail-Adresse** (oder deine fiktive Traeger-Login-Adresse) sowie dein **Passwort** ein.
3. Bestaetige mit **"Anmelden"**.

### Fiktive Traeger-Login-Adressen (Konten ohne eigene E-Mail)

Nicht alle Mitarbeitenden in Kita, Hort oder Schule besitzen eine dienstliche E-Mail-Adresse. Wenn dein Traeger ein Kuerzel samt Domain-Endung hinterlegt hat (z. B. Kuerzel `jus`, Endung `de`), kann die Leitung beim Anlegen deines Kontos eine **fiktive Login-Adresse** nach dem Muster `[Personalnummer]@[Traegerkuerzel].[Endung]` vergeben - zum Beispiel `1234@jus.de`.

- Diese Adresse dient **ausschliesslich als Benutzername** fuer die Anmeldung auf `/login` oder am Kiosk.
- An solche Adressen werden aus Datenschutz- und Sicherheitsgruenden **niemals E-Mails versendet**.
- Falls du dein Passwort vergisst, wende dich direkt an deine Einrichtungsleitung oder Administration, die unter `/accounts` ein neues Startpasswort vergeben kann.

### Intelligente Startseiten-Weiterleitung (`/`)

Nach erfolgreicher Anmeldung leitet die Startseite `/` automatisch an den passenden Einstiegspunkt weiter:

- **Einrichtungsleitung, Dienstplaner und Mitarbeitende** landen direkt auf dem Heute-Dashboard ihrer Einrichtung (`/facilities/{facilityId}/dashboard`).
- **Superadmin, System-Admin und Traeger** gelangen auf die Einrichtungsuebersicht (`/facilities`).

### Automatische Abmeldung bei Inaktivitaet

Zum Schutz personenbezogener Personaldaten auf gemeinsam genutzten Kita-PCs meldet dich die Anwendung nach einer festgelegten Zeit ohne Aktivitaet automatisch ab (Standard: 2 Stunden). Melde dich an geteilten Geraeten nach Abschluss deiner Arbeit dennoch immer aktiv ueber **"Abmelden"** ab.

### Automatische Seitenaktualisierung & sichere CSRF-Erneuerung auf `/login`

Bleibt die Anmeldeseite `/login` laengere Zeit ungenutzt im Browser geoeffnet (z. B. ueber Nacht oder nach einem Browser-Ruhezustand), sorgt die Anwendung automatisch fuer einen reibungslosen Login ohne kryptische Fehlermeldungen:

- **20-Minuten-Leerlauf-Aktualisierung:** Solange keine Eingaben im E-Mail- oder Passwortfeld stehen und kein Dialog geoeffnet ist, laedt sich `/login` nach **20 Minuten Inaktivitaet** (sowie beim Wiederaufwecken des Tabs) automatisch sauber neu und haelt das Sicherheits-Token (CSRF) frisch. Laufende Eingaben werden niemals unterbrochen.
- **Freundliche Wiederherstellung bei abgelaufenem Sicherheits-Token:** Sollte das Formular dennoch einmal mit einem abgelaufenen Sitzungs-Token abgesendet werden, zeigt `/login` einen klaren deutschen Hinweis (_"Die Anmeldeseite war laenger geoeffnet und wurde automatisch aktualisiert. Bitte melden Sie sich erneut an."_) zusammen mit einem frisch erzeugten Token an. Dieser Vorgang zaehlt **nicht** als Fehlversuch fuer die Brute-Force-Sperre, sodass die sofortige erneute Anmeldung direkt gelingt.

---

## 2. Passkeys & Zweifaktor-Authentifizierung (TOTP-MFA)

Zusaetzlich zum Passwort unterstuetzt die Anwendung zwei moderne Sicherheitsverfahren, die du unter `/account/security` einrichten kannst:

### Pflicht-MFA fuer Superadmin und System-Admin

Fuer Konten mit der Rolle **Superadmin** (`ROLE_SUPER_ADMIN`) oder **System-Admin** (`ROLE_ADMIN`) gilt eine verpflichtende Zwei-Faktor-Authentifizierung:

- Solange weder TOTP noch ein Passkey eingerichtet ist, leitet das System nach dem Login automatisch auf `/account/security` weiter.
- Erst nach Abschluss mindestens eines zweiten Faktors werden die Verwaltungsbereiche freigeschaltet.
- Fuer Traeger, Einrichtungsleitung, Dienstplaner und Mitarbeitende ist MFA freiwillig, wird aber fuer Leitungs- und Planer-Konten ausdruecklich empfohlen.

### Authenticator-App (TOTP) einrichten

1. Oeffne `/account/security` und starte im Bereich **"Authenticator-App (TOTP)"** die Einrichtung.
2. Scanne den angezeigten QR-Code mit einer Authenticator-App (z. B. Aegis, 2FAS, Microsoft Authenticator, Google Authenticator oder KeePassXC).
3. Gib den aktuellen 6-stelligen (bzw. systemweit konfigurierten) Zahlencode zur Bestaetigung ein.
4. **Wichtig - Wiederherstellungscodes sichern:** Nach erfolgreicher Aktivierung zeigt die Anwendung **8 Einmal-Wiederherstellungscodes** an. Drucke diese aus oder bewahre sie in einem sicheren Passwortmanager auf. Jeder Code kann im Notfall (z. B. bei Smartphone-Verlust) genau einmal unter `/mfa/verify` genutzt werden.
5. Du kannst jederzeit neue Wiederherstellungscodes erzeugen; bisherige ungenutzte Codes verlieren dadurch sofort ihre Gueltigkeit.

### Passkeys (Windows Hello, Touch ID, Face ID, Sicherheitsschluessel)

1. Oeffne `/account/security` und klicke im Bereich **"Passkeys"** auf **"Passkey hinzufuegen"**.
2. Vergib einen sprechenden Namen (z. B. `Dienst-Laptop Windows Hello` oder `YubiKey Buero`) und bestaetige am Geraet.
3. Ein registrierter Passkey kann anschliessend doppelt genutzt werden:
   - **Passwortloser Direkt-Login:** Klicke auf `/login` auf **"Mit Passkey anmelden"**.
   - **Zweiter Faktor / Step-Up:** Nutze den Passkey auf `/mfa/verify` oder bei kritischen Superadmin-Aktionen unter `/admin/system`.

---

## 3. Passwort vergessen (`/forgot-password`)

Der Self-Service zum Zuruecksetzen des Passworts ist **optional** und nur dann verfuegbar, wenn fuer deine Einrichtung, deinen Traeger oder den globalen System-Fallback ein aktiver E-Mail-Ausgang mit freigegebenem Ausloeser **"Passwort vergessen"** konfiguriert ist.

- Ist die Funktion aktiviert, erscheint auf `/login` automatisch der Link **"Passwort vergessen?"**.
- Nach Eingabe deiner realen E-Mail-Adresse auf `/forgot-password` erhaeltst du - sofern ein passendes aktives Konto mit echter E-Mail-Adresse existiert - einen **Einmal-Link** (`/reset-password/{token}`). Aus Datenschutzgruenden zeigt das Formular immer dieselbe neutrale Bestaetigungsmeldung.
- Der Link ist **60 Minuten gueltig** und nur einmal verwendbar.
- Das neue Passwort muss mindestens **12 Zeichen** lang sein.
- **Sicherheitshinweis:** Ein Passwort-Reset setzt niemals deine bestehende MFA (TOTP/Passkeys) zurueck. Bei Verlust des zweiten Faktors muss deine Leitung oder Administration MFA gezielt unter `/accounts` zuruecksetzen.

---

## 4. Benachrichtigungs-Glocke (`/notifications`)

In der oberen Navigationsleiste zeigt das **Glocken-Symbol** mit rotem Zaehler-Badge ungelesene Meldungen an. Ein Klick oeffnet deinen persoenlichen Posteingang unter `/notifications`.

Dort laufen unter anderem folgende Ereignisse zusammen:

- Neue oder beantwortete **Diensttausch- und Zeitanpassungs-Anfragen**.
- **Entscheidungen ueber Abwesenheits- und Zeitkorrektur-Antraege** (Genehmigung oder Ablehnung inkl. Begruendung).
- **Offene Vier-Augen-Bestaetigungen** nach nachtraeglicher Korrektur deiner Stempelzeiten.
- **Veroeffentlichte oder geaenderte Dienstplaene** (z. B. ueber "Fertigstellen & Senden").

Du kannst jede Meldung direkt ueber den enthaltenen Ziel-Link oeffnen, einzeln als gelesen markieren oder ueber **"Alle als gelesen markieren"** den gesamten Posteingang abhaken.

---

## 5. Konto & Sicherheit (`/account/security`)

Unter `/account/security` verwaltest du alle persoenlichen Kontoeinstellungen an einem zentralen Ort:

- **Passwort aendern:** Benoetigt dein aktuelles Passwort sowie ein neues Passwort (mindestens 12 Zeichen).
- **Eigene E-Mail-Adresse aendern:** Aktualisiert deine Login-Adresse (sofern keine zentrale Sperre durch den Traeger greift; bestaetigt durch dein aktuelles Passwort).
- **1:1-Profilbild (Avatar):**
  - Lade ein Foto im Format **JPEG, PNG oder WebP** (maximal **2 MB**) hoch.
  - Die Anwendung schneidet das Bild automatisch mittig auf **1:1 (256 x 256 Pixel)** zu und entfernt Metadaten.
  - Das Profilbild erscheint unter anderem auf deiner Karte im Einrichtungs-Kiosk (`/kiosk/{facilityId}`) und in der Kontouebersicht. Du kannst es jederzeit wieder entfernen.
- **Kiosk-PIN & gemerkte Geraete:**
  - Lege eine **4- bis 12-stellige Ziffern-PIN** fest, um dich am gemeinsam genutzten Einrichtungs-Tablet schnell zum Stempeln anzumelden (siehe [Kapitel 05 - Stempeluhr & Kiosk](05-stempeluhr-kiosk-und-antraege.md)).
  - Du kannst deine PIN hier jederzeit aendern oder vollstaendig loeschen.
- **Persoenliche E-Mail-Einstellungen (Opt-In):**
  - Wenn deine Einrichtung/dein Traeger E-Mail-Versand nutzt und du eine reale E-Mail-Adresse hinterlegt hast, steuerst du hier granular, ueber welche Ereignisse du zusaetzlich zur In-App-Glocke per E-Mail informiert werden moechtest (z. B. Antragsentscheidungen, eigene Dienstplanaenderungen, Plan-Veroeffentlichung).
  - Ohne deine Zustimmung (Opt-In) bzw. bei fiktiven Traeger-Login-Adressen werden keine optionalen Benachrichtigungs-E-Mails versendet.

---

## 6. Bedienung am Smartphone & Tablet

Die Oberflaeche ist vollstaendig fuer Smartphones, Tablets und Desktop-Monitore ausgelegt:

- **Mobiles Navigationsmenue:** Auf schmalen Bildschirmen klappt die Hauptnavigation in ein uebersichtliches Menue oben rechts ein, waehrend die Benachrichtigungs-Glocke direkt erreichbar bleibt.
- **Touch-optimierte Ansichten:** Das Heute-Dashboard, die Live-Stempeluhr, die Antragsstellung und die Kiosk-Karten sind fuer die Einhand- und Touch-Bedienung optimiert.
- **Grosse Tabellen & Wochenplaene:** Umfangreiche Tabellen (z. B. die Wochen-Planungsmatrix oder die Monats-Zeiterfassung) lassen sich horizontal wischen, ohne das Gesamtlayout zu sprengen. Fuer die intensive Dienstplanung mehrerer Gruppen empfiehlt sich dennoch ein Tablet im Querformat oder ein Desktop-Bildschirm.

---

**Weiter:** [02 - Administration: Traeger, Einrichtungen, Konten, E-Mail & Systemwartung](02-admin-traeger-und-einrichtungen.md) | [URL-Uebersicht](../url-uebersicht.md)
