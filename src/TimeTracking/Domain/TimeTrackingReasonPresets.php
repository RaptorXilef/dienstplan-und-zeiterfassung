<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class TimeTrackingReasonPresets
{
    public const string PRESET_OTHER = 'Sonstiges';
    public const int MIN_CUSTOM_NOTE_LENGTH = 3;

    /** @var list<string> */
    public const array EARLY_CHECK_IN = [
        'Spontane Vertretung',
        'Vorbereitung / Dienstuebergabe',
        'Fruehdienst / Kind uebernommen',
        'Elterngespraech vor Dienstbeginn',
        'Anordnung Leitung',
        self::PRESET_OTHER,
    ];

    /** @var list<string> */
    public const array LATE_CHECK_OUT = [
        'Kind akut betreut / Uebergabe',
        'Elterngespraech ging laenger',
        'Eltern spaet abgeholt / Aufsichtspflicht',
        'Abloesung verspaetet',
        'Spontane Vertretung',
        'Vorbereitung / Dienstuebergabe',
        'Team- / Dienstbesprechung',
        'Anordnung Leitung',
        self::PRESET_OTHER,
    ];

    /** @var list<string> */
    public const array SPONTANEOUS_NO_BREAK = self::LATE_CHECK_OUT;

    /** @var list<string> */
    public const array SAME_DAY_ADJUSTMENT = self::LATE_CHECK_OUT;

    public static function combinePresetAndNote(?string $preset, ?string $note): ?string
    {
        $cleanPreset = $preset !== null ? trim($preset) : '';
        $cleanNote = $note !== null ? trim($note) : '';

        if ($cleanPreset === '' && $cleanNote === '') {
            return null;
        }

        if (mb_strtolower($cleanPreset) === mb_strtolower(self::PRESET_OTHER)) {
            if (mb_strlen($cleanNote) < self::MIN_CUSTOM_NOTE_LENGTH) {
                throw new \InvalidArgumentException(sprintf('Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich (mind. %d Zeichen).', self::MIN_CUSTOM_NOTE_LENGTH));
            }

            return $cleanNote;
        }

        if ($cleanPreset === '') {
            if (mb_strtolower($cleanNote) === mb_strtolower(self::PRESET_OTHER)) {
                throw new \InvalidArgumentException(sprintf('Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich (mind. %d Zeichen).', self::MIN_CUSTOM_NOTE_LENGTH));
            }

            return $cleanNote;
        }

        if ($cleanNote === '') {
            return $cleanPreset;
        }

        if ($cleanNote === $cleanPreset || str_starts_with($cleanNote, $cleanPreset.':')) {
            return $cleanNote;
        }

        return sprintf('%s: %s', $cleanPreset, $cleanNote);
    }
}
