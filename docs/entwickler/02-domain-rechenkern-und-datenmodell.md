# 02 - Domain-Rechenkern & Datenmodell

Dieses Kapitel beschreibt die zentralen fachlichen Rechenkerne in den reinen Domain-Layern sowie das relationale Datenbankmodell (Doctrine ORM + Multi-Plattform-Migrationen).

---

## 1. Pausen-Engine (`App\ShiftPlanning\Domain\BreakCalculator`)

`BreakCalculator` berechnet gesetzliche Pausen deterministisch aus den Arbeitszeitbloecken eines Tages, dem Altersstatus (`isYouth`), der Einrichtungs-Pausen-Variante (`BreakCalculationMode`), der Tagesnotiz, Einrichtungs-Tageshinweisen und optionaler manueller Pausenkorrektur.

### Gesetzliche Schwellenwerte

| Regelwerk                         | 1. Schwelle         | 1. Stufe Pause | 2. Schwelle         | Maximalpause |
| :-------------------------------- | :------------------ | :------------- | :------------------ | :----------- |
| **Erwachsene (`ArbZG`)**          | `360 Min.` (6:00 h) | `30 Min.`      | `540 Min.` (9:00 h) | `45 Min.`    |
| **Jugendliche < 18 (`JArbSchG`)** | `270 Min.` (4:30 h) | `30 Min.`      | `360 Min.` (6:00 h) | `60 Min.`    |

### Pausen-Varianten (`BreakCalculationMode`)

1. **Variante 1 - Stufenweiser Ramp-Up (Standard):** Zwischen Schwelle und Schwelle + Pausenstufe steigt der Pausenabzug minutengenau an (Erwachsene: `361..389 Min.` -> `1..29 Min.` Pause, `541..554 Min.` -> `31..44 Min.`; Jugendliche: `271..299 Min.` -> `1..29 Min.`, `361..389 Min.` -> `31..59 Min.`), sodass niemand durch 5 Minuten Mehrarbeit weniger Nettozeit erhaelt.
2. **Variante 2 - Voller Abzug (`BreakCalculationMode::FullDeduction`):** Ab Ueberschreiten der Schwelle wird sofort die volle gesetzliche Pause (`30 Min.` bzw. `45`/`60 Min.`) abgezogen.

### Lueckenregel (`870` Sekunden) & 2 vs. 3+ Zeitbloecke

- **Lueckenanrechnung:** Eine Unterbrechung zwischen zwei Zeitbloecken wird ab **`870` Sekunden (14,5 Minuten)** als gesetzliche Pause angerechnet (`MIN_CREDITED_GAP_SECONDS = 870`).
- **Bis zu 2 Bloecke (`additionalBlocks === []`):**
  - **Fall B (mindestens ein Einzelblock >= Block-Schwelle 360 bzw. 270 Min.):** Jeder Block wird einzeln gegen die Pausentabelle gerechnet und auf die Maximalpause gedeckelt.
  - **Fall A (beide Einzelbloecke < Block-Schwelle):** Die Gesamtdauer wird nach Tabelle bewertet; eine angerechnete Luecke >= 870s zwischen Block 1 und Block 2 reduziert die automatische Pause (bis auf 0).
- **3+ Zeitbloecke (`additionalBlocks !== []`):** Alle gueltigen Bloecke werden chronologisch nach Startzeit sortiert. Berechnet werden sowohl die Summe der intrinsischen Einzelblock-Pausen (`intrinsicBlockBreak`, gedeckelt auf Maximalpause) als auch die um alle angerechneten Luecken >= 870s reduzierte Tages-Tabellenpause (`gapReducedDayBreak`). Ergebnis ist `min(maxBreak, max(intrinsicBlockBreak, gapReducedDayBreak))`.
- **Pausenbefreiung & Korrektur:** Bei Einrichtungs-Freitagen (`Frei`/`Feiertag`), Abwesenheiten mit Pausenverzicht oder dem Token `ohne Pause` (`oP`) betraegt die automatische Pause `0 Min.`. Anschliessend wird `manualCorrection` addiert (`max(0, automaticBreak + manualCorrection)`).

---

## 2. Arbeitszeit-, Vertrags- & Salden-Engine

- **`IsoWeek` (`SharedKernel\Domain`):** Bietet neben `monday()`..`friday()` nun vollstaendige 7-Tage-Unterstuetzung ueber `saturday()`, `sunday()`, `dayDate(int $dayOfWeek)` (`1..7`) und `allDays()`.
- **`DailyWorkTimeCalculator` & `WeeklyBalanceCalculator` (`ShiftPlanning\Domain`):** Berechnen pro Tag Bruttozeit, Pause, Netto-Ist, bezahlte Abwesenheitsgutschriften (voll oder `0,25`/`0,50`/`0,75`), effektives Tages- und Wochen-Soll sowie den laufenden Wochen- und Ueberstunden-Saldo. `WeeklyCalculationInput` und `EmployeeWeekDraft` akzeptieren abwaertskompatibel sowohl 5-Tage- als auch 7-Tage-Arrays (`DAYS_PER_WEEK = 7`):
  - **Wochenend-Soll-/Ist-Regel (Samstag `6` & Sonntag `7`):** Das vertragliche Wochen-Soll sowie Soll-Reduktionen und Konten-Abbuchungen bleiben strikt an Montag bis Freitag (`dayOfWeek 1..5`) verankert. Fuer Samstag und Sonntag gilt `dailyTarget = Minutes::zero()`; dort geleistete Arbeitsbloecke durchlaufen regulaer `BreakCalculator` (ArbZG/JArbSchG) und werden vollstaendig dem `weeklyActual` und damit dem Ueberstunden-Saldo gutgeschrieben, ohne das Wochen-Soll kuenstlich zu erhoehen.
- **`StaffEmploymentResolver` (`Contracts\Workspace`):** Loest fuer jedes Datum bzw. alle 7 Tage einer Kalenderwoche (`1..7`) exakt auf:
  - Ist der Mitarbeitende im aktiven Ein-/Austrittszeitraum und nicht in einer `InactivePeriodRecord`-Phase?
  - Gilt fuer dieses Datum `ArbZG` oder `JArbSchG` (abgeleitet aus dem Geburtsdatum)?
  - Welche zeitraumbezogene `ContractPhaseRecord` gilt, welches `DailyDistributionMode`-Modell (gleichmaessig vs. individuelle Tagesstunden) und welche `NonFacilityDayRuleRecord` (`Frei` vs. externer Arbeitstag wie `IT-Tag`/`Schule`) greifen? `averageWeeklyHours` wird weiterhin strikt aus Montag bis Freitag berechnet (`dailyTargetNetMinutes[6..7] = 0`).
- **`ProRataLeaveCalculator` (`Contracts\Workspace`):** Berechnet anteilige Urlaubstage bei unterjaehrigem Ein- oder Austritt.
- **`RollingAccounts` & `AnnualCounters` (`ShiftPlanning\Domain`):** Fuehren fortlaufend Resturlaub, AZV und Regenerationstage (RT) sowie Jahreszaehler fuer `Bildungsurlaub`, `Krank`, `Kindkrank`, `Krank mit Attest` und `Karenztag`.
- **`AnnualCutoffDate` & `AnnualSummaryPeriod` (`SharedKernel\Domain`):** Reine, unveraenderliche Domain-Wertobjekte fuer den konfigurierbaren Jahresabschluss-Stichtag (Standard `31.12.`, z. B. `31.07.` fuer das Kita-Jahr `01.08. - 31.07.` oder beliebige weitere gueltige Kalendertage).
  - Unmoegliche Datumspaare (wie `30.02.`, `31.02.`, `31.04.`) werden sofort abgelehnt; `29.02.` wird in Nicht-Schaltjahren deterministisch auf `28.02.` geklemmt, sodass aufeinanderfolgende Perioden luecken- und ueberlappungsfrei bleiben.
  - `resolvePeriodByEndYear(int $endYear)` und `resolvePeriodForDate(\DateTimeInterface $date)` liefern eine `AnnualSummaryPeriod` mit exaktem `startDate`, `endDate`, `periodKey` (z. B. `"2026"` oder `"2025/2026"`), deutscher Bezeichnung (`displayLabel`), `involvedCalendarYears()` und `isoWeeks()`.
  - **ISO-8601-Wochenzuordnung:** Jede ISO-Kalenderwoche wird ueber ihren Donnerstag (`$isoWeek->thursday()`) eindeutig einer einzigen `AnnualSummaryPeriod` zugeordnet. Fuer `31.12.` entspricht dies exakt `KW 01 .. IsoWeek::weeksInYear($endYear)`; fuer unterjaehrige Stichtage wie `31.07.` garantiert es eine lueckenlose Partitionierung ohne Doppelzaehlung ueber Jahresgrenzen hinweg.
- **Mehrjahres-Speicherung & Dual-Storage (`MultiYearWorkspaceCatalogInterface`, `WorkspaceYearData`, `MultiYearScheduleWorkspaceResolver`, `MultiYearReportingWorkspaceResolver`):**
  - **Datenbank-Modus (`DatabaseWorkspaceAdapter`):** Speichert Wochen und Personal je `(facility_id, planning_year)` nebeneinander, ohne bestehende Jahre zu ueberschreiben. `listAvailableYears()` ermittelt alle belegten Jahre; beim Navigieren in ein noch uninitialisiertes Folgejahr (z. B. `KW 01/2027`) uebernehmen die Resolver transparent den aktiven Personalstamm und die Automatisierungskonfiguration des naechstgelegenen Jahres. `WeekScheduleCalculatorService` und `AnnualWorkspaceProjectionService::projectPeriod()` aggregieren laufende Salden ueber alle beteiligten Jahre der aktiven `AnnualSummaryPeriod`.
  - **Datei-/ZIP-Modus (`FileSessionWorkspaceAdapter`, `WorkspaceSnapshotSerializer`, `ZipWorkspaceArchiveCodec`):** Jedes bearbeitete Jahr liegt unter einem eigenen Sitzungsschluessel (`dpz_workspace.{facilityId}.{year}`). Beim ZIP-Export buendelt `FileSessionWorkspaceAdapter::exportArchive()` alle geladenen Jahre der Einrichtung ueber das optionale Feld `additional_years` in `workspace.json` (plus `included_years` in `manifest.json`) unter Beibehaltung von Schema-Version `1.0`. Bestehende Einzeljahr-`.zip`-Archive ohne `additional_years` bleiben 100 % abwaertskompatibel.
  - **7-Tage-Abwaertskompatibilitaet (DB & FileZip ohne Schema-Migration):** Sowohl `employee_week_entries.days_data` als auch `week_schedules.facility_day_notices` (sowie `workspace.json` im `.zip`-Archiv) speichern Tagesdaten als JSON-Maps (`dayOfWeek` `1..7`), ohne Datenbank-`CHECK`-Restriktion auf `<= 5`. Bestehende 5-Tage-Datenbankzeilen und `.zip`-Archive laden und speichern nahtlos weiter; `WeekScheduleRecord::hasWeekendEntries()` erkennt automatisch jede Woche mit Samstags-/Sonntagseintraegen oder -hinweisen fuer automatisches Einblenden in Matrix und Bereichsplan.
- **`ShiftValidator`:** Validiert Zeitbloecke fuer alle 7 Wochentage (`1..7`: gueltige Uhrzeiten, Ende nach Beginn, keine Ueberlappung zwischen Bloecken desselben Tages) sowie die gesetzliche Mindestruhezeit (`ShiftValidationErrorCode::RestPeriodViolation`: `11 h` nach ArbZG bzw. `12 h` nach JArbSchG) zwischen aufeinanderfolgenden Tagen (`Mo -> Di -> ... -> Fr -> Sa -> So`) und ueber Wochenwechsel hinweg (`Vorwoche So/Sa/Fr -> Montag`).

---

## 3. `AbsenceCodeCatalog` (`|`-Tokens, Prioritaet & DSGVO-Maskierung)

`AbsenceCodeCatalog` parst und klassifiziert alle Tagesnotizen zentral:

1. **Token-Zerlegung (`splitTokens`):** Teilt Mehrfach-Notizen am Trennzeichen `|` (z. B. `W1 | Urlaub 0,5 | DB`) und trimmt jedes Segment.
2. **Normalisierung (`normalize`):** Kleinschreibung, Zusammenfassen von Leerzeichen, Umlaut-Vereinheitlichung (`ae`/`oe`/`ue`/`ss`) und Vereinheitlichung von Teilwerten (`0.5`, `0,5`, `0.50` -> `0,50`).
3. **8-stufige Prioritaetsrangfolge (`categoryPriorityRank`):** Bei kombinierten Tokens bestimmt das hoechstpriorisierte Token die Tageskategorie:
   1. `FullPaid` (z. B. `Urlaub`, `U`, `AZV`, `RT`, `Krank`, `KA`, `KK`, `KO`, `Fobi`, `BU`, `HO`, `Feiertag`)
   2. `PartialThreeQuarters` (`... 0,75`)
   3. `PartialHalf` (`... 0,50`)
   4. `PartialQuarter` (`... 0,25`)
   5. `NonWorkingDayTargetReduction` (`Frei`, `Schule`, `S`)
   6. `UnpaidNoTargetReduction` (`Mehrzeit`, `Ueberstunden`, `UeS`, `Fehlt unentschuldigt`)
   7. `NoBreakOverride` (`ohne Pause`, `ohnepause`, `oP` - wirkt zudem tokenuebergreifend in `isBreakExempt`)
   8. `InfoOnly` (`DB`, `MPA`, `Elterngespraech`, `Jour-Fixe`, Freitext)
4. **Kurzform-Expansion (`expandLabel` / `expandForTimesheet`):** Erweitert Kuerzel wie `U`, `KA`, `MPA`, `DB` fuer lesbare Berichte und Zeiterfassungen.
5. **DSGVO-Maskierung (`isSensitiveAbsenceNote`):** Markiert `Krank`/`K`, `Kindkrank`/`KK`, `Krank mit Attest`/`KA`, `Karenztag`/`KO`/`Krank ohne Attest` und `Fehlt unentschuldigt` als sensibel, sodass oeffentliche Ansichten fuer Kolleginnen diese Gruende neutral ausblenden.

---

## 4. Besetzungspruefung & Auto-Scheduler (`Automation\Domain`)

- **`CoverageIntervalSplitter` & `StaffingCoverageEvaluator`:**
  - Zerlegen alle Arbeitsbloecke, aktiven Besetzungsregeln und `Springen / Aushelfen`-Tagesereignisse eines Tages in elementare, nicht ueberlappende Zeitintervalle.
  - Pruefen fuer jedes Teilintervall Mindestanzahl anwesender Personen sowie Mindestanzahl paedagogischer Fachkraefte pro Bereich bzw. Gesamthaus und liefern `WeekCoverageReport` mit `CoverageStatus` (`Ok`, `Warning`, `Critical`).
- **`AutoScheduleSolver` & `DailyShiftDurationCalculator`:**
  - Arbeitet im **15-Minuten-Raster** (`START_TIME_STEP_MINUTES = 15`) ueber frei waehlbare Wochenbereiche (`fromWeek..toWeek`).
  - Beruecksichtigt aktive Besetzungsregeln (Frueh-/Kern-/Spaet-/Spaetschicht-Fenster), Vertragsphasen, individuelle Tagesstunden, Nicht-Einrichtungstage, bestehende Eintraege (abhaengig von `ApplyConflictMode`), Mitarbeiter-Planungsprofile (`earliestStart`, `latestEnd`, erlaubte Schichttypen, **Monatslimits**), sowie historische Freitags-Spaetdienste fuer faire Rotation.
  - **Strikte Wochenend-Leitplanke (`includeWeekend: bool = false`):** Standardmaessig planen `AutoScheduleSolver`, `ScheduleApplicationEngine` (Wochenvorlagen, wiederkehrende Muster, rollende Dienste) und `AutomationConfigService::saveWeekAsTemplate()` ausschliesslich **Montag bis Freitag (`1..5`)**. Bestehende manuelle Samstags- und Sonntagsschichten werden in beiden Modi niemals ueberschrieben oder geloescht, fliessen jedoch stets in die Ruhezeitpruefung (`extractPreviousWeekEndInfo()` / `satisfiesRestPeriod()` fuer `Fr -> Sa`, `Sa -> So` und `Vorwoche So -> Mo`) ein. Erst bei explizitem Einzel-Opt-In (`includeWeekend = true` in `AutoScheduleRequest`, `GenerateAutoScheduleDraftCommand` bzw. `AutoScheduleFillPortInterface::fillRemainingWeek()`) fuellt Phase 3 (`assignWeekendOptInShifts()`) offene Wochenend-Besetzungsregeln fuer genau diesen Lauf auf.
  - Wird sowohl vom Mehrwochen-Assistenten (`/automation/auto-schedule` mit Zwischenspeicherung im `SessionAutoScheduleDraftStore`) als auch ueber den Port `AutoScheduleFillPortInterface` fuer den 1-Klick-Button **"Rest automatisch ergaenzen"** genutzt.

---

## 5. Das 3-Ebenen-Zeitmodell (`TimeTracking\Domain`)

Die Live-Stempeluhr speichert und bewertet pro Mitarbeiter und Tag drei getrennte Ebenen:

1. **Ebene 1 - Originalplan:** Abgerufen ueber `PlannedShiftLookupInterface` (`PlannedShiftForDay`, inkl. `additionalBlocks` und voller 7-Tage-Unterstuetzung fuer Samstag/Sonntag) aus dem Workspace.
2. **Ebene 2 - Abgerechnetes Ist (`segments_json`, `breaks_json`):** Entsteht durch `PunchStateMachine` und `BillingTimeChoiceEvaluator` (2er-Auswahl beim Check-in, 2er-/4er-Auswahl beim Check-out ab konfigurierbarer Abweichungsschwelle, Standard `5 Min.`). Berechnet durch `TrackedWorkTimeCalculator` inkl. Pausen-Karenzzeit (Standard `10 Min.`).
3. **Ebene 3 - Physische Anwesenheit (`physical_segments_json` / Zeitstempel):** Reale Stempelzeitpunkte fuer Dokumentation und Kontrolle.

Zusaetzliche Bausteine:

- **Lese-Vorschau "Heute & Naechster geplanter Dienst" (`Contracts\TimeTracking\PlannedShiftPreview`, `EmployeeUpcomingScheduleSummary`, `ShiftPlanning\Domain\NextPlannedShiftResolver`):**
  - Ueber `PlannedShiftLookupInterface::findUpcomingScheduleSummary()` (implementiert in `WorkspacePlannedShiftLookup`) laedt `LoadEmployeeClockDashboardHandler` rein lesend die heutige Schichtvorschau (`today`) sowie den naechsten geplanten Arbeitseinsatz (`nextWorkday`) fuer bis zu `21` Tage im Voraus - nahtlos ueber Wochen- und Jahresgrenzen hinweg (laedt bei Bedarf Folgejahres-Snapshots).
  - `NextPlannedShiftResolver` (pure Domain) wertet fuer jeden Tag alle Zeitbloecke (`Block 1`, `Block 2`, `additionalBlocks`) ueber `BreakCalculator` aus, filtert private/sensible Notizen (`privateNote` und `AbsenceCodeCatalog::isSensitiveAbsenceNote()`) strikt heraus, beruecksichtigt geplante Samstags-/Sonntags-Events (zeigt am Freitag automatisch Samstag statt Montag, sobald ein Samstagsdienst existiert), ueberspringt leere Tage sowie `Frei` und fasst dazwischenliegende Abwesenheiten (`Urlaub`, `AZV`, `RT`, `Fortbildung`) optional als `interveningAbsenceSummary` zusammen.
  - Die Darstellung ueber `templates/time_tracking/_upcoming_schedule_strip.html.twig` ist auf `/kiosk/{facilityId}/punch` und `/facilities/{facilityId}/time-tracking` strikt schreibgeschuetzt und enthaelt keinerlei Links auf `/schedule` oder andere Routen ausserhalb des Kiosk-Bereichs.

- **`LiveDayWorkSummaryCalculator` & `LiveDayWorkSummary`:** Pure-Domain-Rechner fuer die vollstaendige Live-Tagesaufschluesselung auf `/kiosk/{facilityId}/punch` und `/facilities/{facilityId}/time-tracking`. Schliesst offene Arbeits- bzw. Pausenintervalle virtuell zum aktuellen Zeitstempel (`ClockInterface::now()`) ab, berechnet ueber `BreakCalculator` das geplante Tages-Netto-Soll (`plannedTargetNetMinutes`) und ueber `TrackedWorkTimeCalculator` Brutto-Anwesenheit (`presenceGrossMinutes`), alle gestempelten Pausen (`stampedBreakMinutes`), wirksame Pausen (`effectiveBreakMinutes` inkl. ArbZG/JArbSchG-Mindestpause, Karenz und dokumentierter spontaner Mehrzeit ohne Pause), Netto-Arbeitszeit (`creditedNetMinutes`) sowie das Live-Mehrzeit-Delta (`overtimeDeltaMinutes`). Vergleicht zusaetzlich die physische Ankunft mit dem aktuellen Abrechnungsbeginn (`physicalCheckInLabel`, `billingStartLabel`) und liefert das Flag `showEarlyArrivalDeficitHint` (`physicalFirstCheckIn < billingStart && overtimeDeltaMinutes < 0`) fuer den intelligenten Check-out-Defizit-Hinweis.
- **`SameDayBillingAdjustmentPolicy` & `TimeTrackingReasonPresets`:** Pure-Domain-Regelwerk fuer die revisionssichere tagesgleiche Eigenanpassung innerhalb der unveraenderlichen physischen Anwesenheitsgrenzen (`workDate === today`, physischer Check-in vorhanden, keine offene/strittige Leitungs-Korrektur, `physicalCheckIn <= newBillingStart <= firstBreakOrEnd`, `lastBreakOrStart <= newBillingEnd <= physicalCheckOut`, Pflichtbegruendung 3-500 Zeichen, explizite Wahrheitsbestaetigung `truthfulnessConfirmed === true`, unmittelbare ArbZG-/JArbSchG-Neuberechnung ueber `TrackedWorkTimeCalculator`). Die Endpunkt-Anbindung erfolgt KISS-konform ueber `action=adjust_same_day_billing` an den bestehenden Punch-Endpunkten (`POST /kiosk/{facilityId}/punch` und `POST /facilities/{facilityId}/time-tracking/punch`), sodass Kiosk-PIN-Sitzungen ohne jede Firewall-Erweiterung isoliert bleiben.
- **`ManagementAlertEvaluator`:** Wertet rollierend (Standard `30 Tage`) haeufige Pausen-Hinweise (`BreakWarningFrequency`, Standard >= `3`) und spontane Mehrzeit-Summen (`SpontaneousOvertimeVolume`, Standard >= `120 Min.`) aus. Beruecksichtigt fruehe Arbeitsbeginne (`earlyStartMinutes`, `earlyStartReason`) symmetrisch zur spaeteren Mehrzeit (`max(spontaneousOvertimeMinutes, earlyStartMinutes)` ohne Doppelzaehlung).
- **`RetroactiveEditValidator` & `TimeRecordRevisionEntity`:** Erzwingen Pflichtbegruendung bei nachtraeglichen Aenderungen, schreiben unveraenderliche Append-Only-Revisionen mit explizitem `revision_type` (`retroactive_edit` fuer Leitungs-Korrekturen mit Vier-Augen-Status `PendingEmployeeConfirmation` vs. `employee_same_day_adjustment` fuer tagesgleiche Eigenanpassungen innerhalb der physischen Anwesenheit) und sichern die volle Nachvollziehbarkeit in `/time-tracking/overview`.

---

## 6. Doctrine-Datenmodell & Multi-Plattform-Migrationen

### Uebersicht aller Doctrine-Tabellen

| Slice                | Tabelle                       | Zweck                                                                                                                                                                                                                                                                                                                                              |
| :------------------- | :---------------------------- | :------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Identity**         | `app_user`                    | Benutzerkonten, Rollen, Zuordnungen, verschluesselte TOTP-Secrets, Recovery-Codes, Kiosk-PIN-Hash, Avatar-Dateiname, `mail_preferences_json`.                                                                                                                                                                                                      |
| **Identity**         | `permission_groups`           | Vom Superadmin gepflegte Berechtigungsgruppen pro Zielrolle.                                                                                                                                                                                                                                                                                       |
| **Identity**         | `user_passkeys`               | Registrierte WebAuthn-Passkeys (`credential_id_hash`, Public Key, Sign-Count).                                                                                                                                                                                                                                                                     |
| **Identity**         | `kiosk_device_enrollments`    | Gemerkte Kiosk-Karten je Geraete-Token-Hash, Einrichtung und Benutzer inkl. Ablaufdatum.                                                                                                                                                                                                                                                           |
| **Identity**         | `password_reset_tokens`       | Einmal-Tokens fuer "Passwort vergessen" (nur SHA-256-Hash, 60 Min. TTL, `used_at`).                                                                                                                                                                                                                                                                |
| **Identity**         | `system_security_settings`    | Singleton (`id = 'default'`) fuer globale TOTP-Standardparameter.                                                                                                                                                                                                                                                                                  |
| **Identity**         | `security_audit_logs`         | Unveraenderliches Sicherheits-Audit-Log (Logins, MFA, Konten, Kiosk, Mail, Wartung).                                                                                                                                                                                                                                                               |
| **Facility**         | `carriers`                    | Traeger inkl. `short_code`, `login_domain_suffix`, `kiosk_pin_retention_days` sowie Standard-Jahresabschluss-Stichtag (`annual_summary_cutoff_month` DEFAULT `12`, `annual_summary_cutoff_day` DEFAULT `31`).                                                                                                                                      |
| **Facility**         | `facility`                    | Einrichtungen inkl. Typ, Referenz-Startjahr (`planning_year`), Speichermodus, optionaler Stichtags-Ueberschreibung (`annual_summary_cutoff_month`/`annual_summary_cutoff_day` NULLABLE), Pausen-/Detailgrad-/Stempeluhr-/Alarm-Einstellungen, optionalem eindeutigem `kiosk_code` (`uniq_facility_kiosk_code`), Keyword-Farben, eigenen Katalogen. |
| **Facility**         | `facility_area`               | Bereiche/Etagen je Einrichtung mit Sortierreihenfolge.                                                                                                                                                                                                                                                                                             |
| **Facility**         | `facility_types`              | Dynamische Einrichtungstypen inkl. Fallback-/Standard-Flag.                                                                                                                                                                                                                                                                                        |
| **WorkspaceStorage** | `staff_members`               | Mitarbeiter-Stammdaten je Einrichtung & Planungsjahr inkl. erweitertem Profil-JSON (Vertragsphasen, Qualifikationen, Kita-Rollen, ruhende Phasen).                                                                                                                                                                                                 |
| **WorkspaceStorage** | `week_schedules`              | Wochenkoepfe je Einrichtung/Jahr/KW inkl. `facility_day_notices`.                                                                                                                                                                                                                                                                                  |
| **WorkspaceStorage** | `employee_week_entries`       | Wochen- und Tagesdaten je Mitarbeiter (`days_data` inkl. 3+ Bloecke, Notizen, Tagesereignisse, Bemerkungen).                                                                                                                                                                                                                                       |
| **WorkspaceStorage** | `facility_automation_configs` | Schichttypen, Besetzungsregeln, Vorlagen, Muster, Rotationen, Tagesereignis-Vorlagen, Fairness-Policy & Mitarbeiter-Profile je Jahr.                                                                                                                                                                                                               |
| **ShiftPlanning**    | `shift_change_proposals`      | Diensttausch-, Vertretungs- und Zeitanpassungs-Vorschlaege inkl. Partner- und Leitungsstatus.                                                                                                                                                                                                                                                      |
| **TimeTracking**     | `time_records`                | Stempeldatensaetze pro Einrichtung, Mitarbeiter und Datum (3-Ebenen-Daten, Fruehbeginn-Grund/-Minuten `early_start_reason`/`early_start_minutes`, Status, Vier-Augen-Status).                                                                                                                                                                      |
| **TimeTracking**     | `time_record_revisions`       | Unveraenderliche Append-Only-Revisionshistorie fuer Leitungs-Korrekturen (`retroactive_edit`) und tagesgleiche Eigenanpassungen (`employee_same_day_adjustment`).                                                                                                                                                                                  |
| **AbsenceRequests**  | `absence_requests`            | Abwesenheitsantraege (Urlaub, AZV, RT, Mehrzeitabbau - tage-/stundenweise).                                                                                                                                                                                                                                                                        |
| **AbsenceRequests**  | `absence_quota_rules`         | Ferien- und Haus-/Bereichs-Kontingentregeln.                                                                                                                                                                                                                                                                                                       |
| **AbsenceRequests**  | `sick_leave_records`          | Ueber den Krankmeldungs-Assistenten erfasste Krankheitszeitraeume.                                                                                                                                                                                                                                                                                 |
| **AbsenceRequests**  | `time_correction_requests`    | Von Mitarbeitenden eingereichte Zeitkorrektur-Antraege.                                                                                                                                                                                                                                                                                            |
| **Notifications**    | `user_notifications`          | In-App-Benachrichtigungsposteingang je Empfaenger (`is_read`, `action_url`).                                                                                                                                                                                                                                                                       |
| **Notifications**    | `mail_configurations`         | 3-Stufen-Mail-Ausgangskonfigurationen (Global/Traeger/Einrichtung) mit verschluesselten Zugangsdaten.                                                                                                                                                                                                                                              |

### Regeln fuer Multi-Plattform-Migrationen (MariaDB + SQLite)

Alle Doctrine-Migrationen unter `migrations/` muessen sowohl auf **MariaDB/MySQL** (XAMPP & IONOS Produktion) als auch auf **SQLite** (schnelle PHPUnit-Funktionaltests) fehlerfrei laufen:

- Plattform explizit pruefen: `$isSqlite = $this->connection->getDatabasePlatform() instanceof SQLitePlatform;`.
- Datentypen plattformgerecht waehlen (z. B. `JSON` unter MariaDB vs. `CLOB` unter SQLite; `CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB` nur fuer MariaDB; kein `AFTER ...` in SQLite).
- Defensive Schema-Checks (`$schema->hasTable(...)`, `$schema->getTable(...)->hasColumn(...)`), damit Migrationen robust bleiben.
- Automatische Absicherung: `tests/Functional/MigrationsSchemaSyncTest.php` fuehrt alle Migrationen auf einer frischen Datenbank aus und prueft gegen das Doctrine-Entity-Metadata-Schema.

---

**Zurueck:** [01 - Architektur & Vertical Slices](01-architektur-und-slices.md) | **Weiter:** [03 - Sicherheit, Authentifizierung & Verschluesselung](03-sicherheit-authentifizierung-und-verschluesselung.md)
