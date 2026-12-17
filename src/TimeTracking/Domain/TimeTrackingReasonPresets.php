<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class TimeTrackingReasonPresets
{
    public const string PRESET_OTHER = 'Sonstiges';

    /** @var list<string> */
    public const array EARLY_CHECK_IN = [
        'Spontane Vertretung',
        'Vorbereitung / Dienstuebergabe',
        'Anordnung Leitung',
        self::PRESET_OTHER,
    ];

    /** @var list<string> */
    public const array LATE_CHECK_OUT = [
        'Spontane Vertretung',
        'Vorbereitung / Dienstuebergabe',
        'Abloesung verspaetet',
        'Eltern spaet abgeholt / Uebergabe',
        'Anordnung Leitung',
        self::PRESET_OTHER,
    ];

    /** @var list<string> */
    public const array SAME_DAY_ADJUSTMENT = self::LATE_CHECK_OUT;

    public static function combinePresetAndNote(?string $preset, ?string $note): ?string
    {
        $cleanPreset = $preset !== null ? trim($preset) : '';
        $cleanNote = $note !== null ? trim($note) : '';

        if ($cleanPreset === '' && $cleanNote === '') {
            return null;
        }

        if ($cleanPreset === self::PRESET_OTHER) {
            return $cleanNote !== '' ? $cleanNote : self::PRESET_OTHER;
        }

        if ($cleanPreset === '') {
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
