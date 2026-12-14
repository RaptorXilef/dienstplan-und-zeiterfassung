# Rollen, Berechtigungsgruppen & Delegationen

Diese Uebersicht erklaert das 6-stufige Berechtigungssystem von "Dienstplan & Zeiterfassung" und wie Basis-Rollen, Berechtigungsgruppen und Einzel-Delegationen zusammenspielen.

## 1. Das 3-Schichten-Prinzip

1. **Basis-Rolle (Rang & Reichweite):**
   Legt fest, auf welcher Ebene ein Konto arbeitet (Global, Traeger, Einrichtung oder Eigene Person) und welche Rechte standardmaessig gelten.
2. **Berechtigungsgruppe (wiederverwendbares Rechte-Profil):**
   Vom Superadmin verwaltete Vorlage fuer eine bestimmte Basis-Rolle. Ideal, wenn mehrere Personen dasselbe angepasste Rechtepaket erhalten sollen, ohne bei jedem Konto einzelne Haekchen zu pflegen.
3. **Optionale Einzel-Delegation (gezielte Ergaenzung pro Konto):**
   Erlaubt Leitung, Admin oder Superadmin, einem einzelnen Konto zusaetzliche freigegebene Rechte zu erteilen - immer begrenzt durch feste Sicherheitsgrenzen (z. B. darf ein Dienstplaner niemals Mitarbeitende loeschen).

## 2. Die 6 Basis-Rollen im Ueberblick

- **Superadmin (`ROLE_SUPER_ADMIN`):** Volle Systemkontrolle inkl. Verwaltung weiterer Superadmins, Berechtigungsgruppen, Einrichtungstypen, globaler Sicherheitseinstellungen, Audit-Log und Systemwartung (`/admin/system`). Pflicht-MFA.
- **System-Admin (`ROLE_ADMIN`):** Support und globale Verwaltung (Traeger, Einrichtungen, Einrichtungstypen, Benutzerkonten bis Admin, optionale Schreibfreigaben fuer Traeger). Kann Superadmins nicht veraendern oder loeschen. Pflicht-MFA.
- **Traeger (`ROLE_CARRIER`):** Sieht alle Einrichtungen seines Traegers (inkl. Personal, Plaene, Berichte) und kann Leitungen sowie Mitarbeitende anlegen. Schreibrechte in den Einrichtungen (z. B. Einstellungen, Plan bearbeiten, Personal aendern/loeschen) sind erst aktiv, wenn sie durch Admin/Superadmin freigegeben wurden.
- **Einrichtungsleitung (`ROLE_LEITUNG`):** Vollzugriff innerhalb der eigenen Einrichtung (Stammdaten, Dienstplan, Automatisierung, Berichte, Genehmigungen, Kontingente, Stempeluhr, Planer-/MA-Konten).
- **Dienstplaner (`ROLE_PLANER`):** Plant Dienste fuer die gesamte Einrichtung oder zugewiesene Bereiche. Kann durch Leitung+ optional Rechte zum Anlegen/Bearbeiten von Mitarbeitenden oder zur nachtraeglichen Stempeluhr-Korrektur erhalten (niemals Loeschen von Mitarbeitenden).
- **Mitarbeiter (`ROLE_MITARBEITER`):** Sieht oeffentliche Einsatzzeiten, eigene Zeiterfassung, eigene Antraege, Diensttausch-Anfragen, freigegebene Tagesereignisse und die eigene Stempeluhr.

## 3. Praxisbeispiele fuer Berechtigungsgruppen

- **"Traeger - Vollverwaltung" (Zielrolle: Traeger):** Buendelt alle Schreibfreigaben fuer Traeger-Verwaltungskraefte, die auch aktiv in ihren Einrichtungen konfigurieren und planen duerfen.
- **"Stellvertretende Leitung" (Zielrolle: Dienstplaner):** Erweitert einen Dienstplaner gebuendelt um `Mitarbeitende anlegen`, `Mitarbeitende bearbeiten` und `Stempelzeiten nachtraeglich korrigieren`.
- **"Planer - Basis" (Zielrolle: Dienstplaner):** Reine Dienstplanung im zugewiesenen Bereich ohne Stammdaten-Aenderungen.

## 4. Konten ohne eigene E-Mail-Adresse (Traeger-Login-Adressen)

Haben Mitarbeitende keine eigene dienstliche oder private E-Mail-Adresse, kann am Traeger ein Kuerzel samt Domain-Endung hinterlegt werden (z. B. Kuerzel `jus`, Endung `de`). Beim Anlegen eines Benutzerkontos laesst sich daraus automatisch eine fiktive Login-Adresse nach dem Muster `[Personalnummer]@[Traegerkuerzel].[Endung]` erzeugen (z. B. `1234@jus.de`). Diese dient ausschliesslich als eindeutiger Benutzername fuer den Login; es werden keine E-Mails versendet. Passwort-Resets erfolgen weiterhin kontrolliert durch Leitung oder Admin unter `/accounts`.
