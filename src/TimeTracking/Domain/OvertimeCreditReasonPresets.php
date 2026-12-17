<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\Contracts\Workspace\OvertimeCreditRecord;

final readonly class OvertimeCreditReasonPresets
{
    public const string PRESET_OTHER = 'Sonstiges';

    /** @var list<string> */
    public const array ALL = [
        'MPA nachgearbeitet (Entwicklungsgespraech / Portfolio)',
        'Vorbereitung / Dokumentation zu Hause',
        'Sonderarbeit ausserhalb der Dienstzeit',
        'Elternabend / Veranstaltung',
        'Fortbildung / Fachliteratur ausserhalb Dienstzeit',
        self::PRESET_OTHER,
    ];

    /**
     * Resolves and validates a 1-click Kita reason preset and optional custom explanation.
     *
     * - Standard presets work immediately with 1 click (empty custom note allowed).
     * - "Sonstiges" strictly requires a custom explanation of at least 3 characters (max 500).
     * - Bare "Sonstiges" without explanation is always rejected.
     *
     * @return array{preset: string, reason: string}
     */
    public static function resolvePresetAndReason(?string $preset, ?string $customNote): array
    {
        $cleanPreset = $preset !== null ? trim($preset) : '';
        $cleanNote = $customNote !== null ? trim($customNote) : '';

        if ($cleanPreset === '' && $cleanNote === '') {
            throw new OvertimeCreditValidationException('Bitte waehlen Sie einen Grund aus oder geben Sie eine Begruendung an.');
        }

        if ($cleanPreset === '') {
            if (mb_strtolower($cleanNote) === mb_strtolower(self::PRESET_OTHER)) {
                throw new OvertimeCreditValidationException(sprintf('Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich (mind. %d Zeichen).', OvertimeCreditRecord::MIN_REASON_LENGTH));
            }

            if (mb_strlen($cleanNote) < OvertimeCreditRecord::MIN_REASON_LENGTH) {
                throw new OvertimeCreditValidationException(sprintf('Die Begruendung muss mindestens %d Zeichen enthalten.', OvertimeCreditRecord::MIN_REASON_LENGTH));
            }

            if (mb_strlen($cleanNote) > OvertimeCreditRecord::MAX_REASON_LENGTH) {
                throw new OvertimeCreditValidationException(sprintf('Die Begruendung darf hoechstens %d Zeichen enthalten.', OvertimeCreditRecord::MAX_REASON_LENGTH));
            }

            return [
                'preset' => self::PRESET_OTHER,
                'reason' => $cleanNote,
            ];
        }

        if (mb_strtolower($cleanPreset) === mb_strtolower(self::PRESET_OTHER)) {
            if (mb_strlen($cleanNote) < OvertimeCreditRecord::MIN_REASON_LENGTH || mb_strtolower($cleanNote) === mb_strtolower(self::PRESET_OTHER)) {
                throw new OvertimeCreditValidationException(sprintf('Bei Auswahl von "Sonstiges" ist eine eigene Begruendung erforderlich (mind. %d Zeichen).', OvertimeCreditRecord::MIN_REASON_LENGTH));
            }

            if (mb_strlen($cleanNote) > OvertimeCreditRecord::MAX_REASON_LENGTH) {
                throw new OvertimeCreditValidationException(sprintf('Die Begruendung darf hoechstens %d Zeichen enthalten.', OvertimeCreditRecord::MAX_REASON_LENGTH));
            }

            return [
                'preset' => self::PRESET_OTHER,
                'reason' => $cleanNote,
            ];
        }

        if (mb_strlen($cleanPreset) > 120) {
            throw new OvertimeCreditValidationException('Die ausgewaehlte Grund-Vorlage ist zu lang.');
        }

        if ($cleanNote === '') {
            return [
                'preset' => $cleanPreset,
                'reason' => $cleanPreset,
            ];
        }

        $combined = ($cleanNote === $cleanPreset || str_starts_with($cleanNote, $cleanPreset.':'))
            ? $cleanNote
            : sprintf('%s: %s', $cleanPreset, $cleanNote);

        if (mb_strlen($combined) > OvertimeCreditRecord::MAX_REASON_LENGTH) {
            throw new OvertimeCreditValidationException(sprintf('Die vollstaendige Begruendung darf hoechstens %d Zeichen enthalten.', OvertimeCreditRecord::MAX_REASON_LENGTH));
        }

        return [
            'preset' => $cleanPreset,
            'reason' => $combined,
        ];
    }
}
