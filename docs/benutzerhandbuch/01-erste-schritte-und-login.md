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

### Intelligente Startseiten-Weiterleitung (`/`) & persoenliche Startseite nach dem Login

Nach erfolgreicher Anmeldung (Passwort-Login, Passkey-Login oder nach Abschluss von MFA) sowie beim Aufruf von `/` leitet die Anwendung automatisch an den passenden Einstiegspunkt weiter. Standardmaessig gilt fuer jede Rolle der **Rollen-Standard**:

- **Superadmin (`ROLE_SUPER_ADMIN`) & System-Admin (`ROLE_ADMIN`):** Traeger-Verwaltung (`/carriers`).
- **Traeger (`ROLE_CARRIER`):** Einrichtungsuebersicht (`/facilities`).
- **Einrichtungsleitung (`ROLE_LEITUNG`):** Einrichtungs-Dashboard (`/facilities/{facilityId}/dashboard`; Fallback `/facilities`, falls keine Einrichtung zugeordnet ist).
- **Dienstplaner (`ROLE_PLANER`):** Jahres-Freigabe-Uebersicht (`/facilities/{facilityId}/schedule/releases`; automatischer Fallback auf `/facilities/{facilityId}/dashboard`, falls `schedule.edit` fehlt).
- **Mitarbeitende (`ROLE_MITARBEITER`):** Persoenliche Live-Stempeluhr (`/facilities/{facilityId}/time-tracking`), **sofern** die Stempeluhr fuer die Einrichtung aktiviert ist, eine Mitarbeiter-Verknuepfung (`linkedStaffId`) besteht und `time_tracking.clock_own` erteilt ist - andernfalls greift automatisch der sichere Fallback auf `/facilities/{facilityId}/dashboard` (**"Mein Tag"**).

Ueber **Konto & Sicherheit (`/account/security`) -> Reiter "Profil & Kiosk-PIN" -> "Startseite nach dem Login"** kann jedes Konto statt des Rollen-Standards eine persoenliche Wunsch-Startseite aus den fuer das Konto aktuell zulaessigen Zielen speichern. Vor jeder Weiterleitung prueft das System live Rolle, wirksame Rechte, `linkedStaffId` und den Stempeluhr-Status der Einrichtung (Fail-Closed): Wird eine frueher gespeicherte Startseite spaeter unzulaessig (z. B. nach Deaktivierung der Stempeluhr oder Rechteaenderung), faellt die Weiterleitung lautlos und ohne `403`-Fehler auf den Rollen-Standard zurueck. Pflicht-MFA-Ersteinrichtungen (`/account/security`), MFA-Pruefungen (`/mfa/verify`) sowie Kiosk-PIN-Logins (`/kiosk/{facilityId}/punch`) werden dadurch niemals umgangen.

### Automatische Abmeldung bei Inaktivitaet (Idle-Timeout & Live-Countdown)

Zum Schutz personenbezogener Personaldaten auf gemeinsam genutzten Kita-, Hort- und Schul-PCs meldet dich die Anwendung nach einer festgelegten Zeit ohne Aktivitaet automatisch ab (Systemstandard fuer normale Anmeldungen: **15 Minuten** = `900 Sekunden`, anpassbar durch den Superadmin unter `/admin/security-settings` sowie individuell im eigenen Konto):

- **Sichtbarer Live-Countdown in der Topbar:** Rechts in der oberen Leiste erscheint eine ruhige Anzeige (**`Sitzung MM:SS`**; auf schmalen Smartphones unter `640px` kompakt ohne Beschriftung). Naehert sich der Ablauf, wechselt sie innerhalb der Vorwarnzeit automatisch auf **Warnfarbe** (gelb/bernstein) und in den letzten **10 Sekunden** auf **kritisch** (rot).
- **Warndialog vor der Abmeldung (`<dialog>`):** Erreicht der Countdown deine Vorwarnzeit (Systemstandard: **30 Sekunden** vor Ablauf, automatisch auf hoechstens die Haelfte der aktiven Timeout-Zeit und mindestens `5 Sekunden` begrenzt), oeffnet sich automatisch der Dialog **"Sitzung laeuft in Kuerze ab"** mit sekundenaktuellem Restzeit-Zaehler. Aus Sicherheitsgruenden laesst sich dieser Dialog weder per `Escape` noch durch Klick neben das Fenster schliessen. Du hast zwei touch-freundliche Schaltflaechen (`>= 44px`):
  - **"Eingeloggt bleiben":** Verlaengert deine Sitzung sofort serverseitig (CSRF-geschuetzt), schliesst den Dialog und setzt den Countdown in allen offenen Tabs zurueck.
  - **"Jetzt abmelden":** Meldet dich sofort ab und synchronisiert die Abmeldung mit allen anderen offenen Tabs.
- **Tab-Aufweck-Abgleich (Wakeup-Resync):** Nach einem Browser-Ruhezustand, Laptop-Standby oder beim Zurueckwechseln in den Tab gleicht die Anwendung den Countdown automatisch gegen den Server ab (`GET /session/idle-status`, ohne die Sitzung unbemerkt zu verlaengern). War die Sitzung serverseitig bereits abgelaufen, erfolgt sofort die saubere Weiterleitung zur Anmeldung.
- **Multi-Tab-Synchronisation:** Arbeitest du in mehreren Browser-Tabs derselben Sitzung, uebertragen alle Tabs echte Aktivitaeten, Verlaengerungen ("Eingeloggt bleiben") und Abmeldungen live untereinander (per `BroadcastChannel` mit `localStorage`-Fallback). Eine echte Nutzung in Tab A haelt daher Tab B synchron mit aktuell; eine Abmeldung oder ein Timeout in Tab A schliesst automatisch auch Tab B.
- **Klare Timeout-Meldung auf `/login`:** Wurde deine Sitzung wegen Inaktivitaet beendet, leitet dich das System automatisch auf **`/login?reason=timeout`** weiter und zeigt oben einen ruhigen gelben Hinweis (_"Ihre Sitzung ist aus Sicherheitsgruenden nach laengerer Inaktivitaet abgelaufen. Bitte melden Sie sich erneut an."_).
- **Persoenliche Einstellung unter `/account/security`:** Im Reiter **"Anmeldung & MFA"** kannst du im Abschnitt **"Automatische Abmeldung bei Inaktivitaet"** optional eine eigene Abmeldezeit (innerhalb der vom Superadmin festgelegten Grenzen, Standard `30` bis `1800 Sekunden`) sowie eine eigene Vorwarnzeit (`5` bis `300 Sekunden`, zur Laufzeit auf hoechstens die Haelfte deiner aktiven Timeout-Zeit begrenzt) speichern. Bleibt ein Feld leer, gilt automatisch der globale Systemstandard. Jede Aenderung wirkt sofort auf deine laufende Sitzung und wird im Sicherheits-Audit-Log festgehalten.

Melde dich an geteilten Geraeten nach Abschluss deiner Arbeit dennoch immer aktiv ueber **"Abmelden"** ab.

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

## 4. Navigation, Topbar & Benachrichtigungs-Glocke (`/notifications`)

Die Anwendung nutzt eine **rollengetrennte App Shell** aus einer einklappbaren **linken Seitennavigation (Sidebar)** und einer schlanken **Kontext-Topbar** (`56px`):

- **Linke Seitennavigation (Sidebar) - additives, relevanzsortiertes 3-Ebenen-Rollen-Menue:** Die Seitennavigation ist konsequent von oben ("Ich") nach unten ("System") aufgebaut und zeigt ausschliesslich die fuer deine Rolle und deine delegierten Rechte freigeschalteten Bereiche:
  - **Feste Reihenfolge von oben nach unten:** **`1. Mein Bereich`** -> **`2. Planung & Team`** -> **`3. Leitung & Einrichtung`** -> **`4. Region`** -> **`5. Organisation / Traeger`** -> **`6. Verwaltung & System`** (bei aktivierter benutzerdefinierter Terminologie passen sich die Bereichsnamen dynamisch an, z. B. `Leitung & Schule` oder deine Organisations- und Regionsbezeichnung).
  - **Additives Rollenprinzip (ohne Umlernen beim Aufstieg):** Steigst du in eine hoehere Rolle auf (z. B. von Mitarbeitende zu Dienstplaner oder Leitung), bleibt dein persoenlicher Block **`Mein Bereich`** unveraendert ganz oben erhalten; hoehere Aufgabenbloecke erscheinen sauber getrennt darunter (getrennt durch den Kontext-Trenner **`Aktive Einrichtung`** / **`Aktiv: <Einheit>`** vor `Planung & Team` / `Leitung & Einrichtung` sowie eine Trennlinie vor `Region` / `Organisation / Traeger` / `Verwaltung & System`). Konten mit hoeheren Rollen (`Planer`, `Leitung`, `Regionalleitung`, `Traeger`, `Admin`, `Superadmin`) **ohne** verknuepften Mitarbeiterdatensatz sehen den Block **`Mein Bereich`** nicht. Fuer unverknuepfte `ROLE_MITARBEITER`-Konten greift ein kompaktes Sicherheitsnetz (`Mein Tag (Uebersicht)`, `Mein Dienstplan` sowie optional `Bereichsplan`).
  - **Maximal 3 Ebenen & Relevanz-Sortierung:**
    - **Ebene 1:** Einklappbare Bereichs-Ueberschrift (Rolle / Aufgabe).
    - **Ebene 2:** Die bis zu 5 wichtigsten Alltags-Menuepunkte in fester Relevanz-Reihenfolge.
    - **Ebene 3:** Eng zugehoerige **direkte Unterpunkte** (geteilte Zeile: Klick auf Text/Symbol oeffnet die Hauptseite, Klick auf den **Pfeil-Schalter** rechts klappt die Unterpunkte ein/aus; per Tastatur `Pfeil rechts` oeffnen, `Pfeil links` / `Escape` schliessen; Zustand bleibt im Browser gespeichert) **oder** ein einklappbarer **`Weiteres`**-Block fuer seltenere Aufgaben (natives Aufklapp-Element, oeffnet sich automatisch, sobald eine enthaltene Seite aktiv ist; keine weitere Verschachtelung).
  - **Entkoppelter persoenlicher Kontext (`1. Mein Bereich` vs. Einrichtungs-Wechsler):** Alle Eintraege in **`1. Mein Bereich`** verweisen immer fest auf die **Stamm-Einrichtung deines verknuepften Mitarbeiterdatensatzes**, unabhaengig davon, welche Einrichtung du gerade oben im Einrichtungs-Wechsler verwaltest. Weicht die aktuell verwaltete Einrichtung von deiner Stamm-Einrichtung ab, erscheint direkt unter **`Mein Bereich`** der ruhige Hinweis **`Stamm: <Einrichtungsname>`**, waehrend **`2. Planung & Team`** und **`3. Leitung & Einrichtung`** sauber der im Wechsler gewaehlten Einrichtung folgen.
  - **Automatische Hervorhebung & Auto-Aufklappen:** Befindest du dich auf einer Unterseite oder einem Eintrag unter **`Weiteres`**, werden sowohl der umgebende Bereich als auch das zugehoerige Untermenue bzw. **`Weiteres`** automatisch aufgeklappt. Auf jeder Seite ist exakt ein Eintrag aktiv markiert; der uebergeordnete Bereich und ggf. der Elternpunkt sind dezent hervorgehoben.
  - **Exakte Menuestruktur nach Bereich (rechte- und funktionsabhaengig):**
    - **`1. Mein Bereich`** _(nur bei verknuepftem Mitarbeiterdatensatz; Links zeigen immer auf die Stamm-Einrichtung)_:
      1. **`Ein- & Ausstempeln`** (nur bei aktiver Live-Stempeluhr und `time_tracking.clock_own`)
      2. **`Mein Dienstplan`** (fuer `Mitarbeitende`: fokussierte **7-Tage-Kartenansicht `Meine Woche`** unter `/facilities/{homeId}/schedule`; fuer hoehere verknuepfte Rollen: Einzelansicht `?view=personal&staff={linkedStaffId}` mit `Woche | Monat | Jahr`)
      3. **`Meine Zeiterfassung (Monat)`** (direkt auf den aktuellen Monat) -> direkter Unterpunkt: **`Archiv & unterschriebene Boegen`** (direkter Einstieg in den Vormonat / EES-Status)
      4. **`Urlaub, Krank & freie Tage`** (`/facilities/{homeId}/requests?tab=requests`)
      5. **`Diensttausch & Zeitkorrektur`** (`/facilities/{homeId}/schedule/changes`)
      - Unter **`Weiteres`**: **`Mein Tag (Uebersicht)`** _(entfaellt auf derselben Einrichtung ab `Planer`, da `Planungs-` / `Leitungs-Uebersicht` in Block 3 steht)_, **`Meine Termine`** (sofern `day_event.submit_own`), **`Mein Kalender`**, sowie fuer `Mitarbeitende` **`Mein Zeitraumplan`** und (bei freigegebener Team-Sicht) **`Bereichsplan`**.
    - **`2. Planung & Team`** _(ab `Planer`, nie fuer `Mitarbeitende`; ohne Doppelung mit `Mein Bereich`)_:
      1. **`Dienstplan-Freigabe-Uebersicht`** (`/facilities/{facilityId}/schedule/releases`, mit `schedule.edit`) -> direkter Unterpunkt: **`Dienstplan erstellen / verwalten`** (`/facilities/{facilityId}/schedule`; fehlt `schedule.edit` bei `schedule.view_sensitive`, steht der Eintrag direkt auf Ebene 2)
      2. **`Team-Antraege & Genehmigungen`** (`/facilities/{facilityId}/requests?tab=approvals`)
      3. **`Regel-Studio & Automatisierung`** (`/facilities/{facilityId}/automation`)
      4. **`Mitarbeitende`** (`/facilities/{facilityId}/staff`)
      - Unter **`Weiteres`**: **`Auto-Planer`**, **`Bereichsplan`**, **`Mehrzeit-Gutschriften`** (bei `overtime_credit.manage`), **`Stempeluhr-Kiosk oeffnen`** (bei aktiver Stempeluhr) sowie **`Diensttausch & Zeitkorrektur`** _(nur falls nicht bereits in `Mein Bereich` auf derselben Einrichtung sichtbar)_.
    - **`3. Leitung & Einrichtung`** _(bzw. `Leitung & <Einheit>`, ab `Planer`)_:
      1. **`Leitungs-Uebersicht`** (fuer `Planer`: **`Planungs-Uebersicht`**)
      2. **`Wer ist gerade da?`** (Live-Anwesenheitsuebersicht `/facilities/{facilityId}/time-tracking/overview`, bei aktiver Stempeluhr und `time_tracking.view_all`; fuer `Planer` zusaetzlich mit `time_tracking.edit_retroactive`)
      3. **`Berichte & Auswertungen`** (fuer `Planer`: **`Team-Berichte`**, `/facilities/{facilityId}/reports`) -> direkte Unterpunkte: **`Monats-Zeiterfassung`**, **`Sammel-Zeiterfassung`** (ab `Leitung`), **`Jahresuebersicht`**, **`Funktionsuebersicht`**, **`Mitarbeiter-Kalender`** _(direkt unter `/facilities/{facilityId}/calendar` ohne `/reports#calendar`-Umweg, sofern nicht bereits als `Mein Kalender` auf derselben Einrichtung sichtbar)_ und **`Jahreswechsel`**
      4. **`Einrichtungs-Einstellungen`** (bzw. `<Einheit>-Einstellungen`)
      - Unter **`Weiteres`**: **`Code-Vorlagen`**, **`Freigabekette`**, **`Einrichtungs-Konten`** (bzw. `<Einheit>-Konten`), **`E-Mail-Ausgang`** und **`Datenexport`**.
    - **`4. Region`** _(nur `Regionalleitung`)_:
      1. **`Meine Einrichtungen`** (bzw. `Meine <Einheiten>`)
      2. **`Regionale Funktionsuebersicht`** (`/region/functions`)
      3. **`Regionalbuero-Benutzerkonten`** (bzw. `<Region>-Benutzerkonten`, bei Kontenverwaltungsrecht)
    - **`5. Organisation / Traeger`** _(`Traeger` sowie `Admin` / `Superadmin` mit Organisationsrecht oder aktivem Traegerkontext)_:
      1. **`Meine Einrichtungen`** (fuer `Traeger`) bzw. **`Einrichtungen`** (fuer globale Admins)
      2. **`Traeger verwalten`** (bzw. `<Organisationen> verwalten`)
      3. **`Organisations-Funktionsuebersicht`** (`/carriers/{carrierId}/functions`, bei aktivem Traegerkontext)
      4. **`Traeger-Benutzerkonten`** (bzw. `<Organisation>-Benutzerkonten`, nur `Traeger` bei Kontenverwaltungsrecht)
      - Unter **`Weiteres`** _(bei aktivem Traegerkontext)_: **`Logo & Branding`**, **`Bezeichnungen`**, **`Code-Vorlagen`**, **`EES-Einstellungen`**, **`Traeger-E-Mail`** und **`Traeger-Export-Passwort`**.
    - **`6. Verwaltung & System`** _(`Admin` / `Superadmin`)_:
      1. **`Benutzerkonten`** (`/accounts`)
      2. **`Support-Postfach`** (`/admin/support`, inkl. Zaehler-Badge fuer offene und in Bearbeitung befindliche Meldungen)
      3. **`System & Wartung`** (`/admin/system`, `Superadmin`)
      4. **`Audit-Log`** (`/admin/audit-log`)
      - Unter **`Weiteres`**: **`Sicherheitsrichtlinie`** (`Superadmin`), **`Berechtigungsgruppen`**, **`Einrichtungstypen`**, **`Terminologie-Vorlagen`** (`Superadmin`), **`System-Mail`** (`Superadmin`) und **`Rechtliches`** (`Superadmin`).
  - **Null-Sichtbarkeits-Regel:** Eintraege ohne Berechtigung, Delegation oder aktives Feature werden gar nicht erst angezeigt. Besitzt ein Bereich nur Eintraege unter `Weiteres`, werden diese automatisch direkt auf Ebene 2 angezeigt.
  - **Kompakter Icon-Rail-Modus (Desktop):** Auf dem Desktop laesst sich die Sidebar ueber den Schalter oben links jederzeit zwischen voller Breite (`256px`) und einem kompakten **Icon-Rail-Modus (`64px`)** umschalten; der Zustand wird im Browser gespeichert (auf `/schedule` startet die Breite `1024px-1440px` ohne gespeicherte Voreinstellung automatisch eingeklappt). Im eingeklappten Rail-Modus werden Trenner, Stamm-Hinweis, Gruppen-Ueberschriften, Pfeil-Schalter, Unterlisten und geschlossene `Weiteres`-Bloecke ausgeblendet, sodass alle Hauptbereiche uebersichtlich als Symbole sichtbar bleiben und der aktive Bereich klar hervorgehoben ist. Im mobilen Slide-Over-Drawer (`< 1024px`) stehen alle aufklappbaren Untermenues und `Weiteres`-Bloecke vollstaendig mit touch-freundlichen `>= 44px`-Zielen zur Verfuegung.
- **Einrichtungs-Kontext & Switcher:** Links in der Topbar sehen Einzel-Einrichtungs-Rollen den Namen ihrer Einrichtung als ruhiges Kontext-Badge. Rollen mit Zugriff auf mehrere Einrichtungen (`Regionalleitung`, `Traeger`, `System-Admin`, `Superadmin`) erhalten dort einen interaktiven **Einrichtungs-Switcher** mit schneller Suchfunktion (ab 6 Einrichtungen). Auf den drei Utility-Seiten zeigt der Breadcrumb in der Topbar einheitlich `Konto / Benachrichtigungen`, `Konto / Konto & Sicherheit` bzw. `Konto / Support / Fehler melden`.
- **Entruempelte Topbar & Sidebar-Fusszeile (je genau eine eindeutige Heimat):**
  - **Benachrichtigungs-Glocke (nur Topbar):** Rechts in der Topbar zeigt das **Glocken-Symbol** mit Zaehler-Badge ungelesene Meldungen an. Ein Klick oeffnet deinen persoenlichen Posteingang unter `/notifications`.
  - **Konto & Sicherheit (nur Profilmenue):** Ganz rechts in der Topbar oeffnet ein Klick auf dein Profilbild bzw. deine Initialen ein kompaktes Menue mit dem Direktlink **"Konto & Sicherheit"** (`/account/security`), dem kompakten **3-Wege-Umschalter fuer den Design-Modus ("Erscheinungsbild": `System` / `Hell` / `Dunkel`)** sowie dem geschuetzten Button **"Abmelden"**.
  - **Support / Fehler melden (nur Sidebar-Fusszeile):** In der Fusszeile der Seitennavigation steht allen angemeldeten Konten ausserhalb des Kiosk-Modus der eindeutige Direktlink **"Support / Fehler melden"** (`/support`) zur Verfuegung. Dabei wird der relative Pfad der Ausgangsseite automatisch als `?from=...` uebergeben (ohne Query-Parameter oder Tokens; ausgenommen `/support*`, `/admin/support*`, `/login*` und `/kiosk*`), damit sich Meldungen schneller einordnen lassen.

### Erscheinungsbild / Design-Modus (`System`, `Hell`, `Dunkel`)

Du kannst die Oberflaeche jederzeit mit einem Klick an deine Arbeitsumgebung anpassen (z. B. hell im Buero, dunkel auf einem Tablet im Ruheraum). Zur Wahl stehen drei Modi:

- **`System` (Standard, "System (geraeteabhaengig)"):** Folgt automatisch der Hell-/Dunkel-Einstellung deines Betriebssystems oder Browsers.
- **`Hell`:** Zeigt die Anwendung dauerhaft im ruhigen hellen Design an.
- **`Dunkel`:** Zeigt die Anwendung dauerhaft im augenschonenden dunklen Design an.

Der Umschalter steht an allen relevanten Einstiegspunkten bereit:

- **Topbar-Profilmenue (eingeloggt):** Ein Klick auf **`System`**, **`Hell`** oder **`Dunkel`** unter **"Erscheinungsbild"** schaltet die Oberflaeche sofort ohne Neuladen um, aktualisiert das Browser-Cookie **`dp_theme`** (fuer flackerfreie Seitenaufrufe) und speichert deine Auswahl dauerhaft in deinem Benutzerkonto (`POST /account/security/theme`), sodass sie beim naechsten Login auf jedem Geraet wieder gilt.
- **Konto & Sicherheit (`/account/security`):** Im Reiter **"Profil & Kiosk-PIN"** findest du den Abschnitt **"Erscheinungsbild / Design-Modus"** mit Auswahlfeld (`System (geraeteabhaengig)`, `Hell`, `Dunkel`), Status-Badge (`Aktiv: ...`), `(i)`-Kita-Beispiel und Button **"Erscheinungsbild speichern"**.
- **Anmeldeseite (`/login`) & Kiosk (`/kiosk/{facilityId}`, `/kiosk/{facilityId}/punch`):** Auf der Anmeldeseite sowie auf den Kiosk-Ansichten steht derselbe 3-Wege-Umschalter bereit. Er wirkt dort bewusst **geraetelokal** ausschliesslich ueber das Cookie `dp_theme` (ohne Konto-Speicherung). Im Kiosk-PIN-Modus bleibt das Erscheinungsbild ebenfalls geraetelokal auf dem gemeinsamen Einrichtungsgeraet und uebernimmt nicht die persoenliche Datenbank-Einstellung einzelner Mitarbeitender.
- **Garantierter Hell-Druck & PDF-Berichte:** Unabhaengig davon, ob du am Bildschirm `Dunkel` oder `System` (dunkel) nutzt, erscheinen Browser-Ausdrucke (`@media print`) und erzeugte PDF-Berichte fuer beste Lesbarkeit und sparsamen Toner-Verbrauch **immer hell auf weissem Papier**. Der TOTP-QR-Code unter `/account/security` behaelt auch im Dunkelmodus eine weisse Ruhezone, damit Smartphone-Apps ihn zuverlaessig scannen koennen.

In deinem Posteingang (`/notifications`) laufen unter anderem folgende Ereignisse zusammen:

- Neue oder beantwortete **Diensttausch- und Zeitanpassungs-Anfragen**.
- **Entscheidungen ueber Abwesenheits- und Zeitkorrektur-Antraege** (Genehmigung oder Ablehnung inkl. Begruendung).
- **Offene Vier-Augen-Bestaetigungen** nach nachtraeglicher Korrektur deiner Stempelzeiten.
- **Veroeffentlichte oder geaenderte Dienstplaene** (z. B. ueber "Fertigstellen & Senden").

Du kannst jede Meldung direkt ueber den enthaltenen Ziel-Link oeffnen, einzeln als gelesen markieren oder ueber **"Alle als gelesen markieren"** alle offenen Meldungen abhaken:

- **Gelesene Meldungen bleiben sichtbar:** Standardmaessig zeigt `/notifications` den Reiter **"Alle"** (ungelesene und gelesene Meldungen gemeinsam, neueste zuerst). Nach dem Klick auf **"Als gelesen markieren"** verschwindet eine Meldung **nicht** mehr aus dem Posteingang, sondern bleibt als ruhig dargestellte Karte mit dem Hinweis **`Gelesen am ...`** sichtbar, waehrend der Zaehler an der **Glocke in der Topbar** weiterhin ausschliesslich **ungelesene** Meldungen zaehlt. Ueber den Reiter **"Ungelesen"** laesst sich die Liste jederzeit auf noch nicht gelesene Eintraege filtern.
- **Gezieltes Loeschen (Einzeln, Mehrfachauswahl & Alle gelesenen):**
  - **Einzel-Loeschung:** Jede Karte besitzt einen eigenen **"Loeschen"**-Button (`POST /notifications/{id}/delete`).
  - **Mehrfachauswahl:** Ueber das Auswahlkaestchen je Meldung sowie **"Alle auswaehlen"** in der Aktionsleiste ueber der Liste lassen sich beliebige Meldungen markieren und per **"Ausgewaehlte loeschen (N)"** (`POST /notifications/delete-selected`) gebuendelt entfernen.
  - **Alle gelesenen loeschen:** Sobald mindestens eine gelesene Meldung vorhanden ist, oeffnet **"Alle gelesenen loeschen (N)"** einen barrierefreien Bestaetigungsdialog (`#notifications-delete-read-dialog`, `POST /notifications/delete-read`), der saemtliche gelesenen Meldungen entfernt und alle ungelesenen Eintraege unberuehrt laesst.
  - **Datenschutz & Isolation:** Jede Loeschaktion ist strikt auf dein eigenes Benutzerkonto begrenzt und im Kiosk-PIN-Modus vollstaendig gesperrt (`403`).

---

## 5. Konto & Sicherheit (`/account/security`)

Unter `/account/security` verwaltest du alle persoenlichen Kontoeinstellungen uebersichtlich aufgeteilt in **vier fokussierte Reiter (Sub-Tabs)** - **`Anmeldung & MFA`**, **`Passwort & E-Mail`**, **`Profil & Kiosk-PIN`** und **`Benachrichtigungen`** (bei Pflicht-MFA-Ersteinrichtung werden die Reiter ausgeblendet, bis der zweite Faktor eingerichtet ist). Alle vier Reiter folgen demselben einheitlichen Einstellungs-Konzept: Jede Einstellung nennt direkt darunter in einem klaren **`"Auswirkung:"`-Satz**, was sich konkret im Alltag aendert, und erlaeutert Sicherheitsbegriffe ueber laienverstaendliche **`(i)`-Info-Popovers** mit konkreten Kita-Beispielen (z. B. Online-Banking-Vergleich bei TOTP, Windows Hello / Face ID bei Passkeys, Elterngespraech am offenen Buero-PC bei automatischer Abmeldung, Flur-Tablet bei Kiosk-PIN oder Schichttausch-Hinweis bei E-Mails).

- **Anmeldung & MFA:** Verwaltung von Authenticator-App (TOTP, `(i)`), Einmal-Wiederherstellungscodes (`(i)`) und WebAuthn-Passkeys (`(i)` inkl. passender Geraete-Bezeichnung) sowie - sobald keine Pflicht-MFA-Ersteinrichtung mehr aussteht - persoenliche Einstellungen fuer die **Automatische Abmeldung bei Inaktivitaet** (`(i)`, `POST /account/security/session-timeout`: optionale eigene Abmeldezeit in Sekunden innerhalb der Systemgrenzen und optionale Vorwarnzeit in Sekunden, jeweils mit sofortiger Wirkung auf die aktive Sitzung und Fallback auf den Systemstandard bei leerem Feld). Weniger haeufig benoetigte Optionen liegen aufgeraeumt in einklappbaren Bereichen: **"Erweiterte App-Einstellungen (Standardwerte passen fuer fast alle Apps)"** (TOTP-Algorithmus & Codelaenge, sofern systemweit freigegeben), **"Gefahrenbereich: Authenticator-App deaktivieren"** (bei aktiver App) sowie **"Erweiterte Einstellung: Vorwarnzeit vor Abmeldung anpassen"** (oeffnet sich automatisch bei gesetzter eigener Vorwarnzeit).
- **Passwort & E-Mail:**
  - **Passwort aendern:** Benoetigt dein aktuelles Passwort sowie ein neues Passwort (mindestens 12 Zeichen, inkl. `(i)`-Praxistipp fuer leicht merkbare Passphrasen und `"Auswirkung:"`-Erklaerungen zu jedem Feld). Wurde dein Konto beim Mitarbeiter-Onboarding mit einem Initialpasswort angelegt, oeffnet die Anwendung automatisch diesen Reiter mit dem Hinweis **"Erstpasswort jetzt aendern"**, bis du dein eigenes Passwort vergeben hast.
  - **Eigene E-Mail-Adresse aendern (Double-Opt-In unter `/account/security`):** Wenn du selbst deine E-Mail-Adresse aenderst, schuetzt ein zweistufiges **Double-Opt-In-Verfahren** dein Konto vor Tippfehlern und unbefugter Uebernahme:
    1. Gib im Reiter **"Passwort & E-Mail"** dein **aktuelles Passwort** und die **neue, echte und zustellbare E-Mail-Adresse** ein (fiktive oder reservierte Login-Domains wie `.local` oder Traeger-Login-Domains sind dafuer nicht zulaessig) und klicke auf **"Bestaetigungslink anfordern"** (`POST /account/security/email`).
    2. Die Anwendung sendet einen **24 Stunden gueltigen Einmal-Link** an die neue Adresse. Bis zur Bestaetigung bleibt deine bisherige Anmelde-Adresse unveraendert aktiv.
    3. Solange die Aenderung offen ist, zeigt `/account/security` einen **Status-Banner** (`"Ausstehende E-Mail-Aenderung"`) mit Ablaufzeitpunkt (`UTC`) sowie zwei geschuetzte Aktionen:
       - **"Bestaetigungslink erneut senden"** (`POST /account/security/email/resend`): erzeugt einen neuen Link (alle vorherigen Links werden dadurch sofort ungueltig).
       - **"Aenderung abbrechen"** (`POST /account/security/email/cancel`): verwirft die ausstehende Anfrage vollstaendig.
       - Zum Schutz vor Spam-Missbrauch gilt ein **Rate-Limit** von maximal **3 Anfragen innerhalb von 15 Minuten** pro Konto sowie eine **Wartezeit von 60 Sekunden** beim erneuten Senden.
    4. Nach Klick auf den Link oeffnet sich die Bestaetigungsseite `/account/email-confirm/{token}` (auch ohne laufenden Login auf dem Smartphone erreichbar). Erst der Klick auf **"E-Mail-Adresse jetzt bestaetigen"** (`POST`) schliesst die Umstellung ab - reine Link-Vorschauen von E-Mail-Scannern verbrauchen den Link nicht. Danach ist die neue Adresse sofort dein neuer Anmeldename; bist du im selben Browser eingeloggt, bleibt deine Sitzung direkt aktualisiert aktiv.
    5. **Automatischer Wechsel von fiktiver Login-Adresse auf echte E-Mail (`Fake -> Real`):** Nutzt dein Konto bisher eine fiktive Login-Adresse ohne Postfach, siehst du einen entsprechenden Hinweisbanner. Mit der erfolgreichen Bestaetigung wird die fiktive Markierung automatisch entfernt - ab diesem Moment stehen dir E-Mail-Benachrichtigungen (gemaess deinen Opt-In-Einstellungen) sowie **"Passwort vergessen?"** automatisch zur Verfuegung.
    6. **Wichtiger Hinweis zu neu angelegten Konten:** Legt deine Einrichtungsleitung, dein Traeger oder die Administration unter `/accounts` bzw. beim Mitarbeiter-Onboarding ein Konto direkt mit einer **echten E-Mail-Adresse** an, ist diese **sofort aktiv ohne Bestaetigungslink**. Das Double-Opt-In gilt ausschliesslich fuer Aenderungen im Selbstservice unter `/account/security`.
    7. **Voraussetzung fuer den Versand:** Ist fuer deinen Bereich aktuell kein aktiver E-Mail-Ausgang konfiguriert, weist das System die Anfrage sauber mit einem Hinweis auf Einrichtungsleitung oder Administration ab, ohne deine bisherige Adresse zu veraendern.
- **Profil & Kiosk-PIN:**
  - **1:1-Profilbild (Avatar):**
    - Lade ein Foto im Format **JPEG, PNG, GIF, WebP, BMP, AVIF, ICO oder SVG** hoch (interaktiver 1:1-Zuschnitt direkt im Browser mit Zoom `100-400 %`).
    - Die Anwendung verkleinert und speichert das Bild automatisch als kompaktes **1:1-WebP (`512 x 512 Pixel`, maximal `2 MB`)** und entfernt Kamera-/GPS-Metadaten.
    - Das Profilbild erscheint unter anderem auf deiner Karte im Einrichtungs-Kiosk (`/kiosk/{facilityId}`), im Profilmenue der Topbar und in der Kontouebersicht. Du kannst es jederzeit wieder entfernen.
  - **Kiosk-PIN & gemerkte Geraete:**
    - Lege eine **4- bis 12-stellige Ziffern-PIN** fest (mit `(i)`-Kita-Beispiel fuer das Stempel-Tablet im Flur und klarem `"Auswirkung:"`-Hinweis), um dich am gemeinsam genutzten Einrichtungs-Tablet schnell zum Stempeln anzumelden (siehe [Kapitel 05 - Stempeluhr & Kiosk](05-stempeluhr-kiosk-und-antraege.md)).
    - Du kannst deine PIN hier jederzeit aendern oder vollstaendig loeschen.
  - **Startseite nach dem Login (`POST /account/security/start-page`):**
    - Waehle hier aus (mit `(i)`-Kita-Beispiel fuer Leitungen vs. Team-Mitarbeitende), welche Seite unmittelbar nach deinem Login (oder beim Aufruf von `/`) geoeffnet wird - entweder **Rollen-Standard** oder eine der fuer dein Konto aktuell berechtigten Zielseiten (z. B. `Traeger-Verwaltung`, `Einrichtungen`, `Einrichtungs-Dashboard / Mein Tag`, `Wochenplan`, `Freigabe-Uebersicht`, `Stempeluhr`, `Antraege & Freie Zeitraeume`, `Mein Kalender (Jahr / Monat)` fuer verknuepfte Mitarbeiterkonten oder `Berichte & Zeiterfassung`).
    - Nicht berechtigte Ziele werden serverseitig gar nicht erst angeboten und bei manipulierten Anfragen abgewiesen. Aendern sich spaeter Rechte oder Einrichtungseinstellungen, greift beim naechsten Login automatisch wieder der Rollen-Standard (Zero-403-Garantie). Waehrend einer verpflichtenden MFA-Ersteinrichtung (`setupRequired = true`) bleibt diese Einstellung ausgeblendet.
  - **Erscheinungsbild / Design-Modus (`POST /account/security/theme`):**
    - Waehle hier fuer dein Konto dauerhaft **`System (geraeteabhaengig)`** (Standard), **`Hell`** oder **`Dunkel`** (inkl. `(i)`-Kita-Beispiel, `"Auswirkung:"`-Hinweis und Live-Badge `Aktiv: ...`). Beim Speichern wird die Einstellung sowohl in deinem Benutzerprofil als auch im Browser-Cookie `dp_theme` hinterlegt; sie synchronisiert sich automatisch mit dem 3-Wege-Umschalter im Topbar-Profilmenue. Ausdrucke und PDF-Exporte bleiben immer hell.
  - **Arbeitsort-Voreinstellung (Stempeluhr & Kiosk, `POST /account/security/work-location-preferences`):**
    - Verfuegbar fuer verknuepfte Mitarbeiterkonten in Einrichtungen mit aktiver Live-Stempeluhr (waehrend einer Pflicht-MFA-Ersteinrichtung ausgeblendet, inkl. `(i)`-Kita-Beispiel und `"Auswirkung:"`-Hinweis):
    - Ist **Homeoffice / Telearbeit** fuer dein Mitarbeiterprofil bereits freigeschaltet, legst du hier deinen **Standard-Arbeitsort auf deiner persoenlichen Stempeluhr** (`Vor Ort` oder `Homeoffice / Telearbeit`) fest. Dieser Wert wird beim Einchecken auf `/facilities/{facilityId}/time-tracking` vorausgewaehlt und laesst sich pro Arbeitsblock jederzeit umstellen.
    - Ueber das optionale Haekchen **"Manuelle Homeoffice-Umschaltung am Einrichtungs-Kiosk erlauben"** (standardmaessig ausgeschaltet) kannst du zusaetzlich die manuelle Umschaltung am gemeinsamen Einrichtungs-Kiosk einblenden. Aus Sicherheitsgruenden startet der Kiosk dabei **immer fest vorausgewaehlt auf `Vor Ort`**.
    - Ist Homeoffice / Telearbeit noch nicht fuer dich freigeschaltet, zeigt die Karte stattdessen einen ruhigen Hinweis samt direktem Link **"Homeoffice / Telearbeit beantragen"** an die Einrichtungsleitung.
- **Benachrichtigungen (Persoenliche E-Mail-Einstellungen / Opt-In):**
  - Wenn deine Einrichtung/dein Traeger E-Mail-Versand nutzt und du eine reale E-Mail-Adresse hinterlegt hast, steuerst du hier granular ueber vier einheitliche Einstellungszeilen (jeweils mit `"Auswirkung:"`-Erklaerung und eigenem **`(i)`-Beispiel** fuer Tauschanfragen, genehmigte Urlaubsantraege, kurzfristige Spaetdienst-Aenderungen und das Opt-In zur Wochenplan-Veroeffentlichung), ueber welche Ereignisse du zusaetzlich zur In-App-Glocke per E-Mail informiert werden moechtest.
  - **Zusaetzliche Schalter fuer Admin & Superadmin:** Fuer Konten mit der Rolle **System-Admin (`ROLE_ADMIN`)** oder **Superadmin (`ROLE_SUPER_ADMIN`)** erscheinen im selben Reiter zwei weitere Einstellungszeilen:
    - **"Operative Einrichtungs-Benachrichtigungen auch als Admin erhalten (Test-/Kontrollmodus)"** (**Standard: AUS**): Haelt den laufenden Betrieb ruhig, indem taegliche Krankmeldungen, Antraege und Zeitanpassungen aus Einrichtungen nicht an Administratoren zugestellt werden. Fuer Tests oder Kontrollen kann der Empfang gezielt fuer das eigene Konto eingeschaltet werden; kritische System-/Notfall-Hinweise (z. B. Leitungs-Freigabe Notfall-Fallback sowie Support-/Bug-Meldungen) werden davon unabhaengig immer zugestellt.
    - **"E-Mail bei neuen Support-/Bug-Meldungen & Zuweisungen erhalten"** (**Standard: EIN**, wirksam bei aktivem globalem System-E-Mail-Ausgang): Steuert, ob bei neuen Meldungen unter `/support` oder direkten Ticket-Zuweisungen zusaetzlich zur Glocke eine System-E-Mail versendet wird.
  - Nutzt dein Konto eine **fiktive Login-Adresse** (mit Traeger-Domain oder explizit als fiktiv markiert, z. B. `einrichtung.local`), erscheint oben im Reiter automatisch der ruhige Info-Hinweis: _"Ihr Konto nutzt eine fiktive Login-Adresse ohne Postfach (kein E-Mail-Versand). In-App-Benachrichtigungen in der Glocke bleiben weiterhin vollstaendig aktiv."_
  - Ohne deine Zustimmung (Opt-In) bzw. bei fiktiven Login-Adressen werden keine optionalen Benachrichtigungs-E-Mails versendet.

---

## 6. Support & Fehler melden (`/support`)

Alle angemeldeten Benutzerkonten (von **Mitarbeitenden** bis **Superadmin**) koennen ueber **`/support`** direkt aus der Anwendung heraus Rueckmeldungen an die System-Administration uebermitteln (Link **"Support / Fehler melden"** in der Fusszeile der Sidebar).

- **Formular fuer eine neue Meldung (`POST /support`):**
  - **Kategorie:** Auswahl zwischen **`Fehler / Bug`**, **`Problem bei der Bedienung`** und **`Verbesserungsvorschlag`**.
  - **4-Stufen-Dringlichkeit:** **`Hat Zeit`**, **`Normal`** (Standard), **`Zeitnah loesen`** und **`Kritisch (Sofort loesen)`**.
  - **Betreff & Beschreibung:** Betreff (`1` bis `180` Zeichen) sowie ausfuehrliche Beschreibung (`1` bis `10.000` Zeichen). Ein gut sichtbarer **Datenschutz-Hinweis** erinnert daran, niemals Passwoerter, Sicherheits-Tokens, PINs oder sensible personenbezogene Gesundheitsdaten einzutragen.
  - **Automatischer, datensparsamer Kontext:** Deine aktive Rolle und dein aktiver Bereich (Einrichtung, Organisation oder `Global / System`) werden automatisch beigefuegt. Optional laesst sich der **relative Pfad der betroffenen Seite** (z. B. `/schedule/week`) eintragen; beim Aufruf ueber die Navigation wird dieser Pfad automatisch ueber `?from=...` (oder per Same-Origin-`Referer`-Fallback, falls `?from=` fehlt) vorbelegt. Query-Parameter, Fragments und eventuelle Tokens werden aus Datenschutzgruenden automatisch entfernt, und Seiten wie `/support*`, `/admin/support*`, `/login*` sowie `/kiosk*` werden niemals selbst als Ausgangsseite vorbelegt. Die uebernommene Ausgangsseite bleibt auch beim Wechsel zwischen den Filter-Tabs und nach Validierungshinweisen erhalten.
- **Eigene Meldungen verfolgen ("Meine gemeldeten Anliegen"):**
  - **Status-Filter-Tabs mit Zaehler-Badges:** Direkt ueber deiner Ticketliste filterst du serverseitig zwischen **`Offen & In Arbeit`** (Standard, `?filter=active`), **`Erledigt`** (`?filter=resolved`) und **`Alle`** (`?filter=all`). Ein eventuell vorbelegtes `?from=...` bleibt beim Tab-Wechsel erhalten.
  - Direkt neben bzw. unter dem Formular siehst du ausschliesslich **deine eigenen** bisher eingereichten Tickets mit fortlaufender Ticketnummer (`SUP-JJJJ-NNNN`), Kategorie, Dringlichkeit, Erstellungszeitpunkt und aktuellem Bearbeitungsstatus (**`Offen`**, **`In Arbeit`** oder **`Erledigt`**). Bei erledigten Meldungen zeigt ein zusaetzliches Badge eindeutig **`Vom Melder erledigt`** oder **`Vom Support erledigt`**.
  - **Zwei-Wege-Nachrichtenverlauf & Antworten auf Admin-Rueckfragen (`POST /support/{id}/messages`):** Zu jedem offenen oder in Bearbeitung befindlichen Ticket kannst du direkt unter dem Verlauf eine **Antwort oder Ergaenzung an den Support** (1 bis `4.000` Zeichen) absenden. Rueckfragen der Administration erscheinen chronologisch im Verlauf und werden bei offenen Tickets mit dem Badge **`Rueckfrage vom Support`** hervorgehoben; gleichzeitig erhaeltst du eine In-App-Benachrichtigung in der Glocke (und - sofern E-Mail-Benachrichtigungen zu Entscheidungen aktiviert sind und keine fiktive Login-Adresse vorliegt - zusaetzlich eine E-Mail). Deine Antwort benachrichtigt gezielt den zugewiesenen Administrator (oder alle aktiven Administratoren, falls das Ticket noch nicht zugewiesen ist) per In-App-Benachrichtigung und optionaler System-E-Mail.
  - Sobald die Administration eine **Rueckmeldung an die meldende Person** speichert, erscheint sie direkt an der jeweiligen Ticket-Karte. Interne Admin-Notizen sind auf `/support` niemals sichtbar.
  - **Selbst als erledigt markieren (`POST /support/{id}/resolve`):** Hat sich dein Anliegen bereits geklaert, kannst du eigene offene oder in Bearbeitung befindliche Meldungen ueber den Button **"Als erledigt markieren"** in einem Bestaetigungsdialog (`<dialog>`) selbst abschliessen - optional mit kurzer **Abschlussnotiz** (bis `4.000` Zeichen), die im Nachrichtenverlauf festgehalten wird. Die Meldung ist danach sofort fuer alle Administratoren als **`Vom Melder erledigt`** abgeschlossen, und offene Admin-Benachrichtigungen dazu werden automatisch als gelesen bereinigt.
  - **Schreibgeschuetzter Verlauf nach Abschluss:** Ist eine Meldung **`Erledigt`**, koennen keine weiteren Antworten mehr gesendet werden; der komplette Nachrichtenverlauf bleibt zur Nachvollziehbarkeit dauerhaft lesbar.
  - Bei Markierung als **`Erledigt`** durch die Administration erhaeltst du zusaetzlich eine In-App-Benachrichtigung in der Glocke (und - sofern E-Mail-Benachrichtigungen zu Entscheidungen aktiv sind - eine E-Mail-Information).
- **Kiosk-Ausschluss (Hard-Firewall):** Am gemeinsamen Einrichtungs-Kiosk (`/kiosk/*`) ist `/support` strikt ausgeschlossen (`403 Forbidden` im Kiosk-PIN-Modus; kein Link auf `/kiosk/{facilityId}/punch`), damit auf gemeinsam genutzten Stempel-Tablets keine Support- oder Ticketdaten zugaenglich sind.

---

## 7. Bedienung am Smartphone & Tablet

Die Oberflaeche ist vollstaendig fuer Smartphones (ab `360px` Breite ohne seitlichen Seiten-Ueberlauf), Tablets und Desktop-/UHD-Monitore ausgelegt:

- **Mobiler Slide-Over-Drawer:** Auf schmalen Bildschirmen (`< 1024px`) oeffnet das Menue-Symbol oben links die komplette Seitennavigation als uebersichtlichen **Slide-Over-Drawer** von links (schliessbar per Schliessen-Button, Tippen auf den abgedunkelten Hintergrund oder `Escape`-Taste mit Fokus-Rueckkehr), waehrend Einrichtungs-Kontext, Benachrichtigungs-Glocke und Profilmenue in der Topbar direkt erreichbar bleiben.
- **Touch-optimierte Ansichten (`>= 44px`):** Alle wichtigen Schaltflaechen, Formularfelder, Reiter, Kiosk-Tasten und Navigationseintraege bieten mindestens `44px` Touch-Hoehe. Das Heute-Dashboard, die Live-Stempeluhr, die Antragsstellung und die Kiosk-Karten sind gezielt fuer die Einhand- und Touch-Bedienung optimiert.
- **Grosse Tabellen & Wochenplaene:** Umfangreiche Tabellen (z. B. die Wochen-Planungsmatrix, der Kapazitaetskalender oder die Monats-Zeiterfassung) lassen sich gezielt innerhalb ihres Tabellenbereichs horizontal wischen, ohne das Gesamtlayout zu sprengen. Fuer die intensive Dienstplanung mehrerer Gruppen empfiehlt sich dennoch ein Tablet im Querformat oder ein Desktop-Bildschirm.

---

**Weiter:** [02 - Administration: Traeger, Einrichtungen, Konten, E-Mail & Systemwartung](02-admin-traeger-und-einrichtungen.md) | [URL-Uebersicht](../url-uebersicht.md)
