# Architektur

src/
├── Shared/ # Value Objects (TimeRange, Minutes, WorkWeek), Domain Events, Ports
├── Identity/ # Einrichtungen (Tenants), Accounts, Rollen & granulare Policies (Voter)
├── Organization/ # Einrichtungs-Einstellungen, Pausen-Modus, Keyword-Farben, Bereiche/Etagen
├── Staff/ # Mitarbeiter-Stammdaten, Vertrags-/Stundenhistorie, Konten-Startwerte
├── Scheduling/ # Kern-Slice: Wochenplan, Pausen-/Arbeitszeit-Engine, Validierung, Salden
│ ├── Domain/ # Reines PHP (0 Symfony/Doctrine-Abhängigkeiten -> 100% unit-testbar)
│ ├── Application/ # Vertical Slices (Commands/Queries/Handlers, z.B. UpdateShift, ApplyTemplate)
│ └── Infrastructure/ # Doctrine-Adapter + Stateless/JSON-ZIP-Adapter
├── Automation/ # Später: Feste Muster, Rollende Dienste, Mindestbesetzungs-Regeln, Vorlagen
└── Reporting/ # Projektionen & Export: Zeiterfassung, Etagenplan, Einzelplan, Jahresübersicht, PDF
