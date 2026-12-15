<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

final readonly class AbsenceCodeCatalog
{
    /** @var array<string, AbsenceCategory> */
    private const array CATEGORY_MAP = [
        // 1. Voll bezahlte Abwesenheit (Listen!C:C)
        'ae' => AbsenceCategory::FullPaid,
        'azv' => AbsenceCategory::FullPaid,
        'bildungsurlaub' => AbsenceCategory::FullPaid,
        'bu' => AbsenceCategory::FullPaid,
        'blockschule' => AbsenceCategory::FullPaid,
        'bs' => AbsenceCategory::FullPaid,
        'feiertag' => AbsenceCategory::FullPaid,
        'fobi' => AbsenceCategory::FullPaid,
        'fortbildung' => AbsenceCategory::FullPaid,
        'ho' => AbsenceCategory::FullPaid,
        'homeoffice' => AbsenceCategory::FullPaid,
        'ka' => AbsenceCategory::FullPaid,
        'karenztag' => AbsenceCategory::FullPaid,
        'ko' => AbsenceCategory::FullPaid,
        'krank ohne attest' => AbsenceCategory::FullPaid,
        'kindkrank' => AbsenceCategory::FullPaid,
        'kk' => AbsenceCategory::FullPaid,
        'krank kind' => AbsenceCategory::FullPaid,
        'krank' => AbsenceCategory::FullPaid,
        'k' => AbsenceCategory::FullPaid,
        'krank mit attest' => AbsenceCategory::FullPaid,
        'regenerationstag' => AbsenceCategory::FullPaid,
        'rt' => AbsenceCategory::FullPaid,
        'urlaub' => AbsenceCategory::FullPaid,
        'u' => AbsenceCategory::FullPaid,
        'team fobi' => AbsenceCategory::FullPaid,
        't-fobi' => AbsenceCategory::FullPaid,
        'team-fortbildung' => AbsenceCategory::FullPaid,
        'team fortbildung' => AbsenceCategory::FullPaid,

        // 2. Anteilige bezahlte Abwesenheit (Listen!R:R, T:T, V:V)
        'azv 0,25' => AbsenceCategory::PartialQuarter,
        'regenerationstag 0,25' => AbsenceCategory::PartialQuarter,
        'rt 0,25' => AbsenceCategory::PartialQuarter,
        'u 0,25' => AbsenceCategory::PartialQuarter,
        'urlaub 0,25' => AbsenceCategory::PartialQuarter,

        'azv 0,50' => AbsenceCategory::PartialHalf,
        'regenerationstag 0,50' => AbsenceCategory::PartialHalf,
        'rt 0,50' => AbsenceCategory::PartialHalf,
        'u 0,50' => AbsenceCategory::PartialHalf,
        'urlaub 0,50' => AbsenceCategory::PartialHalf,

        'azv 0,75' => AbsenceCategory::PartialThreeQuarters,
        'regenerationstag 0,75' => AbsenceCategory::PartialThreeQuarters,
        'rt 0,75' => AbsenceCategory::PartialThreeQuarters,
        'u 0,75' => AbsenceCategory::PartialThreeQuarters,
        'urlaub 0,75' => AbsenceCategory::PartialThreeQuarters,

        // 3. 0-Stunden-Eintraege mit Soll-Reduktion (reduziert effektive Arbeitstage AZ9)
        'frei' => AbsenceCategory::NonWorkingDayTargetReduction,
        'schule' => AbsenceCategory::NonWorkingDayTargetReduction,
        's' => AbsenceCategory::NonWorkingDayTargetReduction,

        // 4. 0-Stunden-Eintraege ohne Soll-Reduktion (Listen!E:E, baut Ueberstunden ab)
        'mehrzeit' => AbsenceCategory::UnpaidNoTargetReduction,
        'ueberstunden' => AbsenceCategory::UnpaidNoTargetReduction,
        'ues' => AbsenceCategory::UnpaidNoTargetReduction,
        'fehlt unentschuldigt' => AbsenceCategory::UnpaidNoTargetReduction,

        // 5. Sonderfall Pausenbefreiung
        'ohne pause' => AbsenceCategory::NoBreakOverride,
        'ohnepause' => AbsenceCategory::NoBreakOverride,
        'op' => AbsenceCategory::NoBreakOverride,

        // 6. Reiner Infotext (Listen!G:G)
        'abteilungs-meeting' => AbsenceCategory::InfoOnly,
        'db' => AbsenceCategory::InfoOnly,
        'dienstberatung' => AbsenceCategory::InfoOnly,
        'einkaufen' => AbsenceCategory::InfoOnly,
        'elterngespraech' => AbsenceCategory::InfoOnly,
        'entwicklungsgespraech' => AbsenceCategory::InfoOnly,
        'etagen-meeting' => AbsenceCategory::InfoOnly,
        'ewg' => AbsenceCategory::InfoOnly,
        'jour-fixe' => AbsenceCategory::InfoOnly,
        'mpa' => AbsenceCategory::InfoOnly,
        'schluessel' => AbsenceCategory::InfoOnly,
        'team-meeting' => AbsenceCategory::InfoOnly,
        'vorbereitungszeit' => AbsenceCategory::InfoOnly,
    ];

    /** @var array<string, string> */
    private const array EXPANSION_MAP = [
        'bu' => 'Bildungsurlaub',
        'db' => 'Dienstberatung',
        'fobi' => 'Fortbildung',
        'ho' => 'Homeoffice',
        'ka' => 'Krank mit Attest',
        'kk' => 'Kindkrank',
        'ko' => 'Karenztag',
        'mpa' => 'Mittelbare paed. Arbeit',
        'rt' => 'Regenerationstag',
        'rt 0,25' => 'Regenerationstag 0,25',
        'rt 0,50' => 'Regenerationstag 0,5',
        'rt 0,75' => 'Regenerationstag 0,75',
        's' => 'Schule',
        'team fobi' => 'Team-Fortbildung',
        't-fobi' => 'Team-Fortbildung',
        'u' => 'Urlaub',
        'u 0,25' => 'Urlaub 0,25',
        'u 0,50' => 'Urlaub 0,5',
        'u 0,75' => 'Urlaub 0,75',
    ];

    /** @var array<string, RollingAccountType> */
    private const array ROLLING_ACCOUNT_MAP = [
        'urlaub' => RollingAccountType::Vacation,
        'u' => RollingAccountType::Vacation,
        'urlaub 0,25' => RollingAccountType::Vacation,
        'u 0,25' => RollingAccountType::Vacation,
        'urlaub 0,50' => RollingAccountType::Vacation,
        'u 0,50' => RollingAccountType::Vacation,
        'urlaub 0,75' => RollingAccountType::Vacation,
        'u 0,75' => RollingAccountType::Vacation,

        'azv' => RollingAccountType::Azv,
        'azv 0,25' => RollingAccountType::Azv,
        'azv 0,50' => RollingAccountType::Azv,
        'azv 0,75' => RollingAccountType::Azv,

        'regenerationstag' => RollingAccountType::Regeneration,
        'rt' => RollingAccountType::Regeneration,
        'regenerationstag 0,25' => RollingAccountType::Regeneration,
        'rt 0,25' => RollingAccountType::Regeneration,
        'regenerationstag 0,50' => RollingAccountType::Regeneration,
        'rt 0,50' => RollingAccountType::Regeneration,
        'regenerationstag 0,75' => RollingAccountType::Regeneration,
        'rt 0,75' => RollingAccountType::Regeneration,
    ];

    /** @var array<string, AnnualCounterType> */
    private const array ANNUAL_COUNTER_MAP = [
        'bildungsurlaub' => AnnualCounterType::Bildungsurlaub,
        'bu' => AnnualCounterType::Bildungsurlaub,

        'krank' => AnnualCounterType::Krank,
        'k' => AnnualCounterType::Krank,

        'kindkrank' => AnnualCounterType::Kindkrank,
        'kk' => AnnualCounterType::Kindkrank,
        'krank kind' => AnnualCounterType::Kindkrank,

        'krank mit attest' => AnnualCounterType::KrankMitAttest,
        'ka' => AnnualCounterType::KrankMitAttest,

        'karenztag' => AnnualCounterType::Karenztag,
        'ko' => AnnualCounterType::Karenztag,
        'krank ohne attest' => AnnualCounterType::Karenztag,
    ];

    /** @var array<string, true> */
    private const array SENSITIVE_ABSENCE_NOTES = [
        'krank' => true,
        'k' => true,
        'kindkrank' => true,
        'kk' => true,
        'krank kind' => true,
        'krank mit attest' => true,
        'ka' => true,
        'karenztag' => true,
        'ko' => true,
        'krank ohne attest' => true,
        'fehlt unentschuldigt' => true,
    ];

    /** @var list<string> */
    private const array SUGGESTED_NOTES = [
        'Urlaub',
        'U',
        'Urlaub 0,25',
        'Urlaub 0,5',
        'Urlaub 0,75',
        'AZV',
        'AZV 0,5',
        'Regenerationstag',
        'RT',
        'Bildungsurlaub',
        'BU',
        'Krank',
        'K',
        'Kindkrank',
        'KK',
        'Krank mit Attest',
        'KA',
        'Karenztag',
        'KO',
        'Fortbildung',
        'Fobi',
        'Team-Fortbildung',
        'Homeoffice',
        'HO',
        'Schule',
        'S',
        'BlockSchule',
        'Frei',
        'Feiertag',
        'Mehrzeit',
        'Ueberstunden',
        'Fehlt unentschuldigt',
        'ohne Pause',
        'oP',
        'Dienstberatung',
        'DB',
        'Team-Meeting',
        'Vorbereitungszeit',
        'Elterngespraech',
        'MPA',
    ];

    /**
     * @return list<string>
     */
    public function splitTokens(?string $rawNote): array
    {
        if ($rawNote === null) {
            return [];
        }

        $tokens = [];
        foreach (explode('|', $rawNote) as $segment) {
            $trimmed = trim($segment);
            if ($trimmed !== '') {
                $tokens[] = $trimmed;
            }
        }

        return $tokens;
    }

    public function normalize(?string $note): string
    {
        if ($note === null) {
            return '';
        }

        $trimmed = trim($note);
        if ($trimmed === '') {
            return '';
        }

        $collapsed = (string) preg_replace('/\s+/u', ' ', $trimmed);
        $lower = mb_strtolower($collapsed, 'UTF-8');
        $ascii = str_replace(
            ['ä', 'ö', 'ü', 'ß'],
            ['ae', 'oe', 'ue', 'ss'],
            $lower,
        );

        $normalized = (string) preg_replace('/\b0[.,]25$/', '0,25', $ascii);
        $normalized = (string) preg_replace('/\b0[.,]50?$/', '0,50', $normalized);
        $normalized = (string) preg_replace('/\b0[.,]75$/', '0,75', $normalized);

        return $normalized;
    }

    public function classify(?string $note): ?AbsenceCategory
    {
        $tokens = $this->splitTokens($note);
        if ($tokens === []) {
            return null;
        }

        $bestCategory = null;
        $bestRank = PHP_INT_MAX;

        foreach ($tokens as $token) {
            $category = $this->classifySingleToken($token);
            $rank = $this->categoryPriorityRank($category);
            if ($rank < $bestRank) {
                $bestRank = $rank;
                $bestCategory = $category;
            }
        }

        return $bestCategory;
    }

    public function isBreakExempt(?string $note): bool
    {
        $tokens = $this->splitTokens($note);
        if ($tokens === []) {
            return false;
        }

        foreach ($tokens as $token) {
            if ($this->classifySingleToken($token) === AbsenceCategory::NoBreakOverride) {
                return true;
            }
        }

        $category = $this->classify($note);

        return $category !== null && $category->waivesAutomaticBreak();
    }

    public function reducesWeeklyWorkDays(?string $note): bool
    {
        return $this->classify($note) === AbsenceCategory::NonWorkingDayTargetReduction;
    }

    public function isFacilityFreeDay(?string $facilityDayInfo): bool
    {
        foreach ($this->splitTokens($facilityDayInfo) as $token) {
            $normalized = $this->normalize($token);
            if ($normalized === 'frei' || $normalized === 'feiertag') {
                return true;
            }
        }

        return false;
    }

    public function expandLabel(?string $note): string
    {
        $tokens = $this->splitTokens($note);
        if ($tokens === []) {
            return '';
        }

        $expanded = [];
        foreach ($tokens as $token) {
            $normalized = $this->normalize($token);
            $expanded[] = self::EXPANSION_MAP[$normalized] ?? $token;
        }

        return implode(' | ', $expanded);
    }

    public function expandForTimesheet(?string $note): string
    {
        return $this->expandLabel($note);
    }

    public function rollingAccountType(?string $note): ?RollingAccountType
    {
        $tokens = $this->splitTokens($note);
        if ($tokens === []) {
            return null;
        }

        $bestAccount = null;
        $bestRank = PHP_INT_MAX;

        foreach ($tokens as $token) {
            $normalized = $this->normalize($token);
            if (!isset(self::ROLLING_ACCOUNT_MAP[$normalized])) {
                continue;
            }

            $rank = $this->categoryPriorityRank($this->classifySingleToken($token));
            if ($rank < $bestRank) {
                $bestRank = $rank;
                $bestAccount = self::ROLLING_ACCOUNT_MAP[$normalized];
            }
        }

        return $bestAccount;
    }

    public function annualCounterType(?string $note): ?AnnualCounterType
    {
        foreach ($this->splitTokens($note) as $token) {
            $normalized = $this->normalize($token);
            if (isset(self::ANNUAL_COUNTER_MAP[$normalized])) {
                return self::ANNUAL_COUNTER_MAP[$normalized];
            }
        }

        return null;
    }

    public function isSensitiveAbsenceNote(?string $note): bool
    {
        foreach ($this->splitTokens($note) as $token) {
            $normalized = $this->normalize($token);
            if (isset(self::SENSITIVE_ABSENCE_NOTES[$normalized])) {
                return true;
            }
        }

        return false;
    }

    public function isSensitiveForColleagues(?string $note): bool
    {
        return $this->isSensitiveAbsenceNote($note);
    }

    public function isSickLeaveNote(?string $note): bool
    {
        foreach ($this->splitTokens($note) as $token) {
            $normalized = $this->normalize($token);
            $counterType = self::ANNUAL_COUNTER_MAP[$normalized] ?? null;
            if (match ($counterType) {
                AnnualCounterType::Krank,
                AnnualCounterType::Kindkrank,
                AnnualCounterType::KrankMitAttest,
                AnnualCounterType::Karenztag => true,
                default => false,
            }) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function suggestedNotes(): array
    {
        return self::SUGGESTED_NOTES;
    }

    private function classifySingleToken(string $token): AbsenceCategory
    {
        $normalized = $this->normalize($token);

        return self::CATEGORY_MAP[$normalized] ?? AbsenceCategory::InfoOnly;
    }

    private function categoryPriorityRank(AbsenceCategory $category): int
    {
        return match ($category) {
            AbsenceCategory::FullPaid => 1,
            AbsenceCategory::PartialThreeQuarters => 2,
            AbsenceCategory::PartialHalf => 3,
            AbsenceCategory::PartialQuarter => 4,
            AbsenceCategory::NonWorkingDayTargetReduction => 5,
            AbsenceCategory::UnpaidNoTargetReduction => 6,
            AbsenceCategory::NoBreakOverride => 7,
            AbsenceCategory::InfoOnly => 8,
        };
    }
}
