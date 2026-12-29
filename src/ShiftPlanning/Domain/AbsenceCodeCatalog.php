<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;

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
        'azv0,25' => AbsenceCategory::PartialQuarter,
        'regenerationstag 0,25' => AbsenceCategory::PartialQuarter,
        'rt 0,25' => AbsenceCategory::PartialQuarter,
        'rt0,25' => AbsenceCategory::PartialQuarter,
        'u 0,25' => AbsenceCategory::PartialQuarter,
        'u0,25' => AbsenceCategory::PartialQuarter,
        'urlaub 0,25' => AbsenceCategory::PartialQuarter,

        'azv 0,50' => AbsenceCategory::PartialHalf,
        'azv0,50' => AbsenceCategory::PartialHalf,
        'regenerationstag 0,50' => AbsenceCategory::PartialHalf,
        'rt 0,50' => AbsenceCategory::PartialHalf,
        'rt0,50' => AbsenceCategory::PartialHalf,
        'u 0,50' => AbsenceCategory::PartialHalf,
        'u0,50' => AbsenceCategory::PartialHalf,
        'urlaub 0,50' => AbsenceCategory::PartialHalf,

        'azv 0,75' => AbsenceCategory::PartialThreeQuarters,
        'azv0,75' => AbsenceCategory::PartialThreeQuarters,
        'regenerationstag 0,75' => AbsenceCategory::PartialThreeQuarters,
        'rt 0,75' => AbsenceCategory::PartialThreeQuarters,
        'rt0,75' => AbsenceCategory::PartialThreeQuarters,
        'u 0,75' => AbsenceCategory::PartialThreeQuarters,
        'u0,75' => AbsenceCategory::PartialThreeQuarters,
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
        'etagenbesprechung' => AbsenceCategory::InfoOnly,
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
        'rt0,25' => 'Regenerationstag 0,25',
        'rt 0,50' => 'Regenerationstag 0,5',
        'rt0,50' => 'Regenerationstag 0,5',
        'rt 0,75' => 'Regenerationstag 0,75',
        'rt0,75' => 'Regenerationstag 0,75',
        's' => 'Schule',
        'team fobi' => 'Team-Fortbildung',
        't-fobi' => 'Team-Fortbildung',
        'u' => 'Urlaub',
        'u 0,25' => 'Urlaub 0,25',
        'u0,25' => 'Urlaub 0,25',
        'u 0,50' => 'Urlaub 0,5',
        'u0,50' => 'Urlaub 0,5',
        'u 0,75' => 'Urlaub 0,75',
        'u0,75' => 'Urlaub 0,75',
    ];

    /** @var array<string, RollingAccountType> */
    private const array ROLLING_ACCOUNT_MAP = [
        'urlaub' => RollingAccountType::Vacation,
        'u' => RollingAccountType::Vacation,
        'urlaub 0,25' => RollingAccountType::Vacation,
        'u 0,25' => RollingAccountType::Vacation,
        'u0,25' => RollingAccountType::Vacation,
        'urlaub 0,50' => RollingAccountType::Vacation,
        'u 0,50' => RollingAccountType::Vacation,
        'u0,50' => RollingAccountType::Vacation,
        'urlaub 0,75' => RollingAccountType::Vacation,
        'u 0,75' => RollingAccountType::Vacation,
        'u0,75' => RollingAccountType::Vacation,

        'azv' => RollingAccountType::Azv,
        'azv 0,25' => RollingAccountType::Azv,
        'azv0,25' => RollingAccountType::Azv,
        'azv 0,50' => RollingAccountType::Azv,
        'azv0,50' => RollingAccountType::Azv,
        'azv 0,75' => RollingAccountType::Azv,
        'azv0,75' => RollingAccountType::Azv,

        'regenerationstag' => RollingAccountType::Regeneration,
        'rt' => RollingAccountType::Regeneration,
        'regenerationstag 0,25' => RollingAccountType::Regeneration,
        'rt 0,25' => RollingAccountType::Regeneration,
        'rt0,25' => RollingAccountType::Regeneration,
        'regenerationstag 0,50' => RollingAccountType::Regeneration,
        'rt 0,50' => RollingAccountType::Regeneration,
        'rt0,50' => RollingAccountType::Regeneration,
        'regenerationstag 0,75' => RollingAccountType::Regeneration,
        'rt 0,75' => RollingAccountType::Regeneration,
        'rt0,75' => RollingAccountType::Regeneration,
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

    /**
     * Genuine full-day absences that block tracked-time override (unlike work-like codes HO, Fobi, BS).
     *
     * @var array<string, true>
     */
    private const array TRUE_FULL_DAY_ABSENCE_NOTES = [
        'ae' => true,
        'azv' => true,
        'bildungsurlaub' => true,
        'bu' => true,
        'feiertag' => true,
        'ka' => true,
        'karenztag' => true,
        'ko' => true,
        'krank ohne attest' => true,
        'kindkrank' => true,
        'kk' => true,
        'krank kind' => true,
        'krank' => true,
        'k' => true,
        'krank mit attest' => true,
        'regenerationstag' => true,
        'rt' => true,
        'urlaub' => true,
        'u' => true,
    ];

    /**
     * Work-like info tokens that count as a full contractual workday when unstamped (no shift blocks),
     * while regular worked/stamped hours take precedence whenever present.
     *
     * @var array<string, true>
     */
    private const array WORK_LIKE_INFO_NOTES = [
        'it' => true,
        'mpa' => true,
        'mittelbare paed. arbeit' => true,
    ];

    /** @var list<string> */
    private const array SUGGESTED_NOTES = [
        'Urlaub',
        'U',
        'Urlaub 0,25',
        'Urlaub 0,5',
        'U0,5',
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

    public function __construct(
        private ?ScheduleCodeCatalog $customCatalog = null,
    ) {
    }

    public static function withScheduleCodeCatalog(?ScheduleCodeCatalog $customCatalog): self
    {
        return new self($customCatalog);
    }

    public function customCatalog(): ?ScheduleCodeCatalog
    {
        return $this->customCatalog;
    }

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
        return ScheduleCodeDefinition::normalizeToken($note);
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

    /**
     * Returns an explicit partial paid fraction (0 < f < 1) when matched via a custom ScheduleCodeDefinition.
     */
    public function paidAbsenceFraction(?string $note): ?float
    {
        if ($this->customCatalog === null) {
            return null;
        }

        $tokens = $this->splitTokens($note);
        if ($tokens === []) {
            return null;
        }

        $bestFraction = null;
        $bestRank = PHP_INT_MAX;

        foreach ($tokens as $token) {
            $category = $this->classifySingleToken($token);
            $rank = $this->categoryPriorityRank($category);
            if ($rank < $bestRank) {
                $bestRank = $rank;
                $customDef = $this->customCatalog->matchCustomToken($token);
                $bestFraction = ($customDef !== null && $customDef->effect === ScheduleCodeEffect::PartialPaidAbsence)
                    ? $customDef->effectiveAbsenceFraction()
                    : null;
            }
        }

        return $bestFraction;
    }

    /**
     * Returns true when the winning PaidNeutralDay token is a custom non-rolling-account definition
     * (e.g. custom "FOBI" / "Konzeptionstag"), meaning any worked hours entered on that day add on top
     * of the full daily target instead of triggering the Excel rolling-account partial-deduction rule.
     */
    public function addsWorkedTimeOnPaidNeutralDay(?string $note): bool
    {
        if ($this->customCatalog === null) {
            return false;
        }

        $tokens = $this->splitTokens($note);
        if ($tokens === []) {
            return false;
        }

        $bestMatches = false;
        $bestRank = PHP_INT_MAX;

        foreach ($tokens as $token) {
            $category = $this->classifySingleToken($token);
            $rank = $this->categoryPriorityRank($category);
            if ($rank < $bestRank) {
                $bestRank = $rank;
                $customDef = $this->customCatalog->matchCustomToken($token);
                $bestMatches = $customDef !== null
                    && $customDef->effect === ScheduleCodeEffect::PaidNeutralDay
                    && !$customDef->counter->isRollingAccount();
            }
        }

        return $bestMatches;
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

        if ($this->addsWorkedTimeOnPaidNeutralDay($note)) {
            return false;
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
            $customDef = $this->customCatalog?->matchCustomToken($token);
            if ($customDef !== null) {
                $expanded[] = $customDef->fullName;
                continue;
            }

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
            $account = $this->rollingAccountTypeForToken($token);
            if ($account === null) {
                continue;
            }

            $rank = $this->categoryPriorityRank($this->classifySingleToken($token));
            if ($rank < $bestRank) {
                $bestRank = $rank;
                $bestAccount = $account;
            }
        }

        return $bestAccount;
    }

    /**
     * Resolves an explicit rolling-account deduction when triggered by a custom ScheduleCodeDefinition.
     * Returns null when built-in Excel rules should apply unchanged.
     */
    public function rollingAccountDeductionOverride(
        ?string $note,
        Minutes $dailyTarget,
        Minutes $workedTime,
    ): ?float {
        if ($this->customCatalog === null) {
            return null;
        }

        $tokens = $this->splitTokens($note);
        if ($tokens === []) {
            return null;
        }

        $bestDef = null;
        $bestRank = PHP_INT_MAX;

        foreach ($tokens as $token) {
            $account = $this->rollingAccountTypeForToken($token);
            if ($account === null) {
                continue;
            }

            $rank = $this->categoryPriorityRank($this->classifySingleToken($token));
            if ($rank < $bestRank) {
                $bestRank = $rank;
                $bestDef = $this->customCatalog->matchCustomToken($token);
            }
        }

        if ($bestDef === null || !$bestDef->counter->isRollingAccount()) {
            return null;
        }

        $delta = $bestDef->effectiveCounterDelta();
        if ($bestDef->effect === ScheduleCodeEffect::PaidNeutralDay && $workedTime->isPositive()) {
            if (!$dailyTarget->isPositive()) {
                return 0.0;
            }

            return round(max(0.0, ($dailyTarget->value - $workedTime->value) / $dailyTarget->value) * $delta, 4);
        }

        return $delta;
    }

    public function annualCounterType(?string $note): ?AnnualCounterType
    {
        foreach ($this->splitTokens($note) as $token) {
            $counterType = $this->annualCounterTypeForToken($token);
            if ($counterType !== null) {
                return $counterType;
            }
        }

        return null;
    }

    public function annualCounterIncrement(?string $note): int
    {
        if ($this->customCatalog === null) {
            return 1;
        }

        foreach ($this->splitTokens($note) as $token) {
            $customDef = $this->customCatalog->matchCustomToken($token);
            if ($customDef !== null && $customDef->counter->isAnnualCounter()) {
                $delta = $customDef->effectiveCounterDelta();

                return $delta > 0.0 ? max(1, (int) round($delta)) : 0;
            }
            if ($this->annualCounterTypeForToken($token) !== null) {
                return 1;
            }
        }

        return 1;
    }

    /** @var list<string> */
    private const array EXTRA_HEALTH_MASKING_KEYWORDS = [
        'kind krank',
        'beschaeftigungsverbot',
        'mutterschutz',
        'kur',
        'reha',
        'krank',
    ];

    /** @var list<string> */
    private const array EXTRA_ABSENCE_MASKING_KEYWORDS = [
        'kind krank',
        'beschaeftigungsverbot',
        'mutterschutz',
        'elternzeit',
        'sonderurlaub',
        'kur',
        'reha',
        'krank',
    ];

    public function isSensitiveAbsenceNote(?string $note): bool
    {
        foreach ($this->splitTokens($note) as $token) {
            $customDef = $this->customCatalog?->matchCustomToken($token);
            if ($customDef !== null) {
                if ($customDef->isSensitive) {
                    return true;
                }
                continue;
            }

            $normalized = $this->normalize($token);
            if (isset(self::SENSITIVE_ABSENCE_NOTES[$normalized])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns true for Art. 9 health/sensitive absence notes (including free-text medical keywords
     * like Mutterschutz, Beschaeftigungsverbot, Kur, Reha, Kind krank) that must never appear in
     * external email transport.
     */
    public function isSensitiveHealthNote(?string $note): bool
    {
        if ($note === null || trim($note) === '') {
            return false;
        }

        if ($this->isSensitiveAbsenceNote($note)) {
            return true;
        }

        foreach ($this->splitTokens($note) as $token) {
            $normalized = $this->normalize($token);
            foreach (self::EXTRA_HEALTH_MASKING_KEYWORDS as $keyword) {
                if ($normalized === $keyword || preg_match('/(?:^|\b)'.preg_quote($keyword, '/').'(?:\b|$)/', $normalized) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Returns true for ANY absence or sensitive note that must be uniformly collapsed to neutral
     * "Abwesend" for colleague or out-of-area viewers (eliminating the "Abwesend = Sick" side-channel).
     */
    public function isAbsenceNoteForColleagueMasking(?string $note): bool
    {
        if ($note === null || trim($note) === '') {
            return false;
        }

        if ($this->isSensitiveAbsenceNote($note)) {
            return true;
        }

        $category = $this->classify($note);
        if (in_array(
            $category,
            [
                AbsenceCategory::FullPaid,
                AbsenceCategory::PartialQuarter,
                AbsenceCategory::PartialHalf,
                AbsenceCategory::PartialThreeQuarters,
                AbsenceCategory::NonWorkingDayTargetReduction,
                AbsenceCategory::UnpaidNoTargetReduction,
            ],
            true,
        )) {
            return true;
        }

        foreach ($this->splitTokens($note) as $token) {
            $normalized = $this->normalize($token);
            foreach (self::EXTRA_ABSENCE_MASKING_KEYWORDS as $keyword) {
                if ($normalized === $keyword || preg_match('/(?:^|\b)'.preg_quote($keyword, '/').'(?:\b|$)/', $normalized) === 1) {
                    return true;
                }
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
            $counterType = $this->annualCounterTypeForToken($token);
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

    public function isTrueFullDayAbsence(?string $note): bool
    {
        foreach ($this->splitTokens($note) as $token) {
            $customDef = $this->customCatalog?->matchCustomToken($token);
            if ($customDef !== null) {
                if (
                    $customDef->effect === ScheduleCodeEffect::PaidNeutralDay
                    && (
                        $customDef->counter->isRollingAccount()
                        || $customDef->counter->isAnnualCounter()
                        || $customDef->isSensitive
                    )
                ) {
                    return true;
                }
                continue;
            }

            $normalized = $this->normalize($token);
            if (isset(self::TRUE_FULL_DAY_ABSENCE_NOTES[$normalized])) {
                return true;
            }
        }

        return false;
    }

    public function isWorkLikeInfoNote(?string $note): bool
    {
        foreach ($this->splitTokens($note) as $token) {
            $customDef = $this->customCatalog?->matchCustomToken($token);
            if ($customDef !== null) {
                continue;
            }

            $normalized = $this->normalize($token);
            if (isset(self::WORK_LIKE_INFO_NOTES[$normalized])) {
                return true;
            }
        }

        return false;
    }

    public function isLeaveOrHolidayNote(?string $note): bool
    {
        if ($this->rollingAccountType($note) !== null) {
            return true;
        }

        if ($this->annualCounterType($note) === AnnualCounterType::Bildungsurlaub) {
            return true;
        }

        foreach ($this->splitTokens($note) as $token) {
            if ($this->normalize($token) === 'feiertag') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $disabledBuiltInCodes Optional normalized built-in codes to omit from quick-pick suggestions only
     *
     * @return list<string>
     */
    public function suggestedNotes(array $disabledBuiltInCodes = []): array
    {
        /** @var array<string, true> $disabledSet */
        $disabledSet = [];
        foreach ($disabledBuiltInCodes as $rawDisabled) {
            $norm = $this->normalize($rawDisabled);
            if ($norm !== '') {
                $disabledSet[$norm] = true;
            }
        }

        if ($this->customCatalog === null || !$this->customCatalog->hasAnyCustomDefinitions()) {
            if ($disabledSet === []) {
                return self::SUGGESTED_NOTES;
            }

            return array_values(array_filter(
                self::SUGGESTED_NOTES,
                fn (string $note): bool => !isset($disabledSet[$this->normalize($note)]),
            ));
        }

        $seen = [];
        $result = [];

        foreach ($this->customCatalog->suggestedOptions($disabledBuiltInCodes) as $opt) {
            $key = $this->normalize($opt['code']);
            if ($key !== '' && !isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $opt['code'];
            }
        }

        foreach (self::SUGGESTED_NOTES as $note) {
            $key = $this->normalize($note);
            if ($key !== '' && !isset($disabledSet[$key]) && !isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $note;
            }
        }

        return $result;
    }

    private function classifySingleToken(string $token): AbsenceCategory
    {
        $customDef = $this->customCatalog?->matchCustomToken($token);
        if ($customDef !== null) {
            return $this->mapDefinitionToCategory($customDef);
        }

        $normalized = $this->normalize($token);

        return self::CATEGORY_MAP[$normalized] ?? AbsenceCategory::InfoOnly;
    }

    private function mapDefinitionToCategory(ScheduleCodeDefinition $definition): AbsenceCategory
    {
        return match ($definition->effect) {
            ScheduleCodeEffect::PaidNeutralDay => AbsenceCategory::FullPaid,
            ScheduleCodeEffect::PartialPaidAbsence => $this->mapFractionToPartialCategory($definition->effectiveAbsenceFraction()),
            ScheduleCodeEffect::TargetReduction => AbsenceCategory::NonWorkingDayTargetReduction,
            ScheduleCodeEffect::NoBreakOverride => AbsenceCategory::NoBreakOverride,
            ScheduleCodeEffect::HintOnly => AbsenceCategory::InfoOnly,
        };
    }

    private function mapFractionToPartialCategory(float $fraction): AbsenceCategory
    {
        if ($fraction >= 0.999) {
            return AbsenceCategory::FullPaid;
        }
        if ($fraction <= 0.375) {
            return AbsenceCategory::PartialQuarter;
        }
        if ($fraction <= 0.625) {
            return AbsenceCategory::PartialHalf;
        }

        return AbsenceCategory::PartialThreeQuarters;
    }

    private function rollingAccountTypeForToken(string $token): ?RollingAccountType
    {
        $customDef = $this->customCatalog?->matchCustomToken($token);
        if ($customDef !== null) {
            return match ($customDef->counter) {
                ScheduleCodeCounter::Urlaub => RollingAccountType::Vacation,
                ScheduleCodeCounter::Azv => RollingAccountType::Azv,
                ScheduleCodeCounter::Rt => RollingAccountType::Regeneration,
                default => null,
            };
        }

        $normalized = $this->normalize($token);

        return self::ROLLING_ACCOUNT_MAP[$normalized] ?? null;
    }

    private function annualCounterTypeForToken(string $token): ?AnnualCounterType
    {
        $customDef = $this->customCatalog?->matchCustomToken($token);
        if ($customDef !== null) {
            return match ($customDef->counter) {
                ScheduleCodeCounter::Bildungsurlaub => AnnualCounterType::Bildungsurlaub,
                ScheduleCodeCounter::Krank => AnnualCounterType::Krank,
                ScheduleCodeCounter::KindKrank => AnnualCounterType::Kindkrank,
                ScheduleCodeCounter::KrankArbeit => AnnualCounterType::KrankMitAttest,
                ScheduleCodeCounter::KrankOhneAttest => AnnualCounterType::Karenztag,
                default => null,
            };
        }

        $normalized = $this->normalize($token);

        return self::ANNUAL_COUNTER_MAP[$normalized] ?? null;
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
