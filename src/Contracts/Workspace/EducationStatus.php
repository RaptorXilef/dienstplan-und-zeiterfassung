<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

enum EducationStatus: string
{
    case SchuelerPraktikant = 'schueler_praktikant';
    case Auszubildender = 'auszubildender';
    case FsjBfd = 'fsj_bfd';
    case Erzieherhelfer = 'erzieherhelfer';
    case Ergaenzungskraft = 'ergaenzungskraft';
    case StaatlichAnerkannterErzieher = 'staatlich_anerkannter_erzieher';
    case Facherzieher = 'facherzieher';
    case SozialKindheitspaedagoge = 'sozial_kindheitspaedagoge';
    case Sonstige = 'sonstige';

    public function label(): string
    {
        return match ($this) {
            self::SchuelerPraktikant => 'Schueler/Praktikant',
            self::Auszubildender => 'Auszubildender',
            self::FsjBfd => 'FSJ/BFD',
            self::Erzieherhelfer => 'Erzieherhelfer',
            self::Ergaenzungskraft => 'Ergaenzungskraft',
            self::StaatlichAnerkannterErzieher => 'Staatlich anerkannter Erzieher',
            self::Facherzieher => 'Facherzieher',
            self::SozialKindheitspaedagoge => 'Sozial-/Kindheitspaedagoge',
            self::Sonstige => 'Sonstige',
        };
    }

    public function defaultCountsAsQualifiedSpecialist(): bool
    {
        return match ($this) {
            self::Ergaenzungskraft,
            self::StaatlichAnerkannterErzieher,
            self::Facherzieher,
            self::SozialKindheitspaedagoge => true,
            self::SchuelerPraktikant,
            self::Auszubildender,
            self::FsjBfd,
            self::Erzieherhelfer,
            self::Sonstige => false,
        };
    }

    public function toLegacyQualification(): StaffQualification
    {
        return match ($this) {
            self::StaatlichAnerkannterErzieher,
            self::Facherzieher,
            self::SozialKindheitspaedagoge => StaffQualification::Fachkraft,
            self::Ergaenzungskraft => StaffQualification::Ergaenzungskraft,
            self::Auszubildender => StaffQualification::Auszubildender,
            self::SchuelerPraktikant,
            self::FsjBfd,
            self::Erzieherhelfer,
            self::Sonstige => StaffQualification::SchuelerPraktikant,
        };
    }

    public static function fromLegacyQualification(StaffQualification $qualification): self
    {
        return match ($qualification) {
            StaffQualification::Fachkraft => self::StaatlichAnerkannterErzieher,
            StaffQualification::Ergaenzungskraft => self::Ergaenzungskraft,
            StaffQualification::Auszubildender => self::Auszubildender,
            StaffQualification::SchuelerPraktikant => self::SchuelerPraktikant,
        };
    }
}
