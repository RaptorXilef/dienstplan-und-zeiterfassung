<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

final readonly class ScheduleCodeCatalog
{
    /** @var list<ScheduleCodeDefinition> */
    private array $systemDefinitions;

    /** @var list<ScheduleCodeDefinition> */
    private array $carrierDefinitions;

    /** @var list<ScheduleCodeDefinition> */
    private array $facilityDefinitions;

    /** @var array<string, ScheduleCodeDefinition> */
    private array $activeByNormalizedToken;

    /** @var array<string, ScheduleCodeDefinition> */
    private array $customActiveByNormalizedToken;

    /** @var list<ScheduleCodeDefinition> */
    private array $allActiveDefinitions;

    /**
     * @param list<ScheduleCodeDefinition> $systemDefinitions
     * @param list<ScheduleCodeDefinition> $carrierDefinitions
     * @param list<ScheduleCodeDefinition> $facilityDefinitions
     */
    private function __construct(
        array $systemDefinitions,
        array $carrierDefinitions,
        array $facilityDefinitions,
        bool $throwOnCarrierFacilityCollision = false,
    ) {
        $this->systemDefinitions = self::sortDefinitions($systemDefinitions);
        $this->carrierDefinitions = self::sortDefinitions($carrierDefinitions);
        $this->facilityDefinitions = self::sortDefinitions($facilityDefinitions);

        /** @var array<string, ScheduleCodeDefinition> $carrierTokenMap */
        $carrierTokenMap = [];
        foreach ($this->carrierDefinitions as $def) {
            foreach ($def->allNormalizedTokens() as $token) {
                $carrierTokenMap[$token] = $def;
            }
        }

        if ($throwOnCarrierFacilityCollision) {
            foreach ($this->facilityDefinitions as $facDef) {
                foreach ($facDef->allNormalizedTokens() as $token) {
                    if (isset($carrierTokenMap[$token])) {
                        throw new \InvalidArgumentException('Dieses Kuerzel ist bereits durch den Traeger vorgegeben.');
                    }
                }
            }
        }

        /** @var array<string, ScheduleCodeDefinition> $activeTokenMap */
        $activeTokenMap = [];
        /** @var array<string, ScheduleCodeDefinition> $customTokenMap */
        $customTokenMap = [];
        /** @var array<string, ScheduleCodeDefinition> $effectiveByCode */
        $effectiveByCode = [];

        // Layer 1 (lowest precedence): System Defaults
        foreach ($this->systemDefinitions as $def) {
            if (!$def->isActive) {
                continue;
            }
            $effectiveByCode[$def->normalizedCode()] = $def;
            foreach ($def->allNormalizedTokens() as $token) {
                $activeTokenMap[$token] = $def;
            }
        }

        // Layer 2 (facility overrides system defaults, but NEVER overrides carrier codes)
        foreach ($this->facilityDefinitions as $def) {
            if (!$def->isActive) {
                continue;
            }
            $collidesWithActiveCarrier = false;
            foreach ($def->allNormalizedTokens() as $token) {
                if (isset($carrierTokenMap[$token]) && $carrierTokenMap[$token]->isActive) {
                    $collidesWithActiveCarrier = true;
                    break;
                }
            }
            if ($collidesWithActiveCarrier) {
                continue;
            }
            $effectiveByCode[$def->normalizedCode()] = $def;
            foreach ($def->allNormalizedTokens() as $token) {
                $activeTokenMap[$token] = $def;
                $customTokenMap[$token] = $def;
            }
        }

        // Layer 3 (highest precedence): Carrier Codes (inherited & non-overridable by facilities)
        foreach ($this->carrierDefinitions as $def) {
            if (!$def->isActive) {
                continue;
            }
            $effectiveByCode[$def->normalizedCode()] = $def;
            foreach ($def->allNormalizedTokens() as $token) {
                $activeTokenMap[$token] = $def;
                $customTokenMap[$token] = $def;
            }
        }

        $this->activeByNormalizedToken = $activeTokenMap;
        $this->customActiveByNormalizedToken = $customTokenMap;
        $this->allActiveDefinitions = self::sortDefinitions(array_values($effectiveByCode));
    }

    public static function systemDefaults(): self
    {
        return new self(
            systemDefinitions: self::builtInSystemDefinitions(),
            carrierDefinitions: [],
            facilityDefinitions: [],
        );
    }

    /**
     * @param list<ScheduleCodeDefinition> $carrierCodes
     * @param list<ScheduleCodeDefinition> $facilityCodes
     */
    public static function merge(
        array $carrierCodes = [],
        array $facilityCodes = [],
        bool $throwOnCarrierFacilityCollision = false,
    ): self {
        return new self(
            systemDefinitions: self::builtInSystemDefinitions(),
            carrierDefinitions: $carrierCodes,
            facilityDefinitions: $facilityCodes,
            throwOnCarrierFacilityCollision: $throwOnCarrierFacilityCollision,
        );
    }

    /**
     * @return list<ScheduleCodeDefinition>
     */
    public static function builtInSystemDefinitions(): array
    {
        return [
            new ScheduleCodeDefinition(
                id: 'sys_u',
                code: 'U',
                fullName: 'Urlaub',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::Urlaub,
                counterDelta: 1.0,
                absenceFraction: 1.0,
                isSensitive: false,
                textColorHex: '#166534',
                badgeBackgroundHex: '#dcfce7',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 10,
                aliases: ['Urlaub'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_u_050',
                code: 'U0,5',
                fullName: 'Halber Urlaubstag',
                effect: ScheduleCodeEffect::PartialPaidAbsence,
                counter: ScheduleCodeCounter::Urlaub,
                counterDelta: 0.5,
                absenceFraction: 0.5,
                isSensitive: false,
                textColorHex: '#166534',
                badgeBackgroundHex: '#dcfce7',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 15,
                aliases: ['U 0,5', 'U 0,50', 'U0,50', 'Urlaub 0,5', 'Urlaub 0,50'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_u_025',
                code: 'U0,25',
                fullName: 'Viertel Urlaubstag',
                effect: ScheduleCodeEffect::PartialPaidAbsence,
                counter: ScheduleCodeCounter::Urlaub,
                counterDelta: 0.25,
                absenceFraction: 0.25,
                isSensitive: false,
                textColorHex: '#166534',
                badgeBackgroundHex: '#dcfce7',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 16,
                aliases: ['U 0,25', 'Urlaub 0,25'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_u_075',
                code: 'U0,75',
                fullName: 'Dreiviertel Urlaubstag',
                effect: ScheduleCodeEffect::PartialPaidAbsence,
                counter: ScheduleCodeCounter::Urlaub,
                counterDelta: 0.75,
                absenceFraction: 0.75,
                isSensitive: false,
                textColorHex: '#166534',
                badgeBackgroundHex: '#dcfce7',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 17,
                aliases: ['U 0,75', 'Urlaub 0,75'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_azv',
                code: 'AZV',
                fullName: 'Arbeitszeitverkuerzung',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::Azv,
                counterDelta: 1.0,
                absenceFraction: 1.0,
                isSensitive: false,
                textColorHex: '#115e59',
                badgeBackgroundHex: '#ccfbf1',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 20,
            ),
            new ScheduleCodeDefinition(
                id: 'sys_azv_050',
                code: 'AZV 0,5',
                fullName: 'Halber AZV-Tag',
                effect: ScheduleCodeEffect::PartialPaidAbsence,
                counter: ScheduleCodeCounter::Azv,
                counterDelta: 0.5,
                absenceFraction: 0.5,
                isSensitive: false,
                textColorHex: '#115e59',
                badgeBackgroundHex: '#ccfbf1',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 25,
                aliases: ['AZV0,5', 'AZV 0,50', 'AZV0,50'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_rt',
                code: 'RT',
                fullName: 'Regenerationstag',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::Rt,
                counterDelta: 1.0,
                absenceFraction: 1.0,
                isSensitive: false,
                textColorHex: '#115e59',
                badgeBackgroundHex: '#ccfbf1',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 30,
                aliases: ['Regenerationstag'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_rt_050',
                code: 'RT 0,5',
                fullName: 'Halber Regenerationstag',
                effect: ScheduleCodeEffect::PartialPaidAbsence,
                counter: ScheduleCodeCounter::Rt,
                counterDelta: 0.5,
                absenceFraction: 0.5,
                isSensitive: false,
                textColorHex: '#115e59',
                badgeBackgroundHex: '#ccfbf1',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 35,
                aliases: ['RT0,5', 'RT 0,50', 'Regenerationstag 0,5', 'Regenerationstag 0,50'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_bu',
                code: 'BU',
                fullName: 'Bildungsurlaub',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::Bildungsurlaub,
                counterDelta: 1.0,
                absenceFraction: 1.0,
                isSensitive: false,
                textColorHex: '#1e40af',
                badgeBackgroundHex: '#dbeafe',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 40,
                aliases: ['Bildungsurlaub'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_k',
                code: 'K',
                fullName: 'Krankheit',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::Krank,
                counterDelta: 1.0,
                absenceFraction: 1.0,
                isSensitive: true,
                textColorHex: '#991b1b',
                badgeBackgroundHex: '#fee2e2',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 50,
                aliases: ['Krank'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_kk',
                code: 'KK',
                fullName: 'Kind krank',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::KindKrank,
                counterDelta: 1.0,
                absenceFraction: 1.0,
                isSensitive: true,
                textColorHex: '#991b1b',
                badgeBackgroundHex: '#fee2e2',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 55,
                aliases: ['Kindkrank', 'Krank Kind'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_ka',
                code: 'KA',
                fullName: 'Krank mit Attest',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::KrankArbeit,
                counterDelta: 1.0,
                absenceFraction: 1.0,
                isSensitive: true,
                textColorHex: '#991b1b',
                badgeBackgroundHex: '#fee2e2',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 60,
                aliases: ['Krank mit Attest'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_ko',
                code: 'KO',
                fullName: 'Karenztag / Krank ohne Attest',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::KrankOhneAttest,
                counterDelta: 1.0,
                absenceFraction: 1.0,
                isSensitive: true,
                textColorHex: '#991b1b',
                badgeBackgroundHex: '#fee2e2',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 65,
                aliases: ['Karenztag', 'Krank ohne Attest'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_fortbildung',
                code: 'Fortbildung',
                fullName: 'Fortbildung',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 1.0,
                isSensitive: false,
                textColorHex: '#1e40af',
                badgeBackgroundHex: '#dbeafe',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 70,
                aliases: ['Fobi', 'Team-Fortbildung', 'Team Fobi', 'T-Fobi'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_homeoffice',
                code: 'Homeoffice',
                fullName: 'Homeoffice',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 1.0,
                isSensitive: false,
                textColorHex: '#3730a3',
                badgeBackgroundHex: '#e0e7ff',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 75,
                aliases: ['HO'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_feiertag',
                code: 'Feiertag',
                fullName: 'Feiertag',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 1.0,
                isSensitive: false,
                textColorHex: '#0f766e',
                badgeBackgroundHex: '#ccfbf1',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 80,
            ),
            new ScheduleCodeDefinition(
                id: 'sys_frei',
                code: 'Frei',
                fullName: 'Freier Tag (Soll-Reduktion)',
                effect: ScheduleCodeEffect::TargetReduction,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 0.0,
                isSensitive: false,
                textColorHex: '#475569',
                badgeBackgroundHex: '#f1f5f9',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 85,
            ),
            new ScheduleCodeDefinition(
                id: 'sys_schule',
                code: 'Schule',
                fullName: 'Schule / Berufsschule',
                effect: ScheduleCodeEffect::TargetReduction,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 0.0,
                isSensitive: false,
                textColorHex: '#475569',
                badgeBackgroundHex: '#f1f5f9',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 90,
                aliases: ['S'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_ohne_pause',
                code: 'ohnePause',
                fullName: 'Ohne automatischen Pausenabzug',
                effect: ScheduleCodeEffect::NoBreakOverride,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 0.0,
                isSensitive: false,
                textColorHex: '#92400e',
                badgeBackgroundHex: '#fef3c7',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 95,
                aliases: ['ohne Pause', 'oP'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_db',
                code: 'DB',
                fullName: 'Dienstberatung',
                effect: ScheduleCodeEffect::HintOnly,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 0.0,
                isSensitive: false,
                textColorHex: '#6b21a8',
                badgeBackgroundHex: '#f3e8ff',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 100,
                aliases: ['Dienstberatung'],
            ),
            new ScheduleCodeDefinition(
                id: 'sys_mpa',
                code: 'MPA',
                fullName: 'Mittelbare paedagogische Arbeit',
                effect: ScheduleCodeEffect::HintOnly,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 0.0,
                isSensitive: false,
                textColorHex: '#92400e',
                badgeBackgroundHex: '#fef3c7',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 105,
            ),
            new ScheduleCodeDefinition(
                id: 'sys_elterngespraech',
                code: 'Elterngespraech',
                fullName: 'Elterngespraech',
                effect: ScheduleCodeEffect::HintOnly,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 0.0,
                isSensitive: false,
                textColorHex: '#075985',
                badgeBackgroundHex: '#e0f2fe',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 110,
            ),
            new ScheduleCodeDefinition(
                id: 'sys_jour_fixe',
                code: 'Jour-Fixe',
                fullName: 'Jour-Fixe',
                effect: ScheduleCodeEffect::HintOnly,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 0.0,
                isSensitive: false,
                textColorHex: '#374151',
                badgeBackgroundHex: '#f3f4f6',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 115,
            ),
            new ScheduleCodeDefinition(
                id: 'sys_etagenbesprechung',
                code: 'Etagenbesprechung',
                fullName: 'Etagenbesprechung',
                effect: ScheduleCodeEffect::HintOnly,
                counter: ScheduleCodeCounter::None,
                counterDelta: 0.0,
                absenceFraction: 0.0,
                isSensitive: false,
                textColorHex: '#374151',
                badgeBackgroundHex: '#f3f4f6',
                origin: ScheduleCodeOrigin::SystemDefault,
                sortOrder: 120,
                aliases: ['Etagen-Meeting', 'Team-Meeting'],
            ),
        ];
    }

    public function matchToken(string $rawToken): ?ScheduleCodeDefinition
    {
        $normalized = ScheduleCodeDefinition::normalizeToken($rawToken);
        if ($normalized === '') {
            return null;
        }

        return $this->activeByNormalizedToken[$normalized] ?? null;
    }

    public function matchCustomToken(string $rawToken): ?ScheduleCodeDefinition
    {
        $normalized = ScheduleCodeDefinition::normalizeToken($rawToken);
        if ($normalized === '') {
            return null;
        }

        return $this->customActiveByNormalizedToken[$normalized] ?? null;
    }

    /**
     * Resolves every matched ScheduleCodeDefinition inside a single or pipe-separated ("|") note in order.
     *
     * @return list<ScheduleCodeDefinition>
     */
    public function resolveTokensInNote(?string $note): array
    {
        if ($note === null || trim($note) === '') {
            return [];
        }

        /** @var list<ScheduleCodeDefinition> $matched */
        $matched = [];
        foreach (explode('|', $note) as $segment) {
            $trimmed = trim($segment);
            if ($trimmed === '') {
                continue;
            }
            $def = $this->matchToken($trimmed);
            if ($def !== null) {
                $matched[] = $def;
            }
        }

        return $matched;
    }

    /**
     * Splits a note into structured segments (each either a matched badge or plain text).
     *
     * @return list<array{raw: string, definition: ?ScheduleCodeDefinition}>
     */
    public function parseNoteSegments(?string $note): array
    {
        if ($note === null || trim($note) === '') {
            return [];
        }

        $segments = [];
        foreach (explode('|', $note) as $part) {
            $trimmed = trim($part);
            if ($trimmed === '') {
                continue;
            }
            $segments[] = [
                'raw' => $trimmed,
                'definition' => $this->matchToken($trimmed),
            ];
        }

        return $segments;
    }

    /**
     * @return list<ScheduleCodeDefinition>
     */
    public function systemDefinitions(): array
    {
        return $this->systemDefinitions;
    }

    /**
     * @return list<ScheduleCodeDefinition>
     */
    public function carrierDefinitions(): array
    {
        return $this->carrierDefinitions;
    }

    /**
     * @return list<ScheduleCodeDefinition>
     */
    public function facilityDefinitions(): array
    {
        return $this->facilityDefinitions;
    }

    /**
     * @return list<ScheduleCodeDefinition>
     */
    public function customDefinitions(): array
    {
        return array_merge($this->carrierDefinitions, $this->facilityDefinitions);
    }

    /**
     * Active custom definitions (Carrier + Facility) enabled as request buttons on the absence hub.
     *
     * @return list<ScheduleCodeDefinition>
     */
    public function requestableCustomDefinitions(): array
    {
        return array_values(array_filter(
            $this->allActiveDefinitions,
            static fn (ScheduleCodeDefinition $def): bool => $def->origin !== ScheduleCodeOrigin::SystemDefault && $def->requestableOnAbsenceHub,
        ));
    }

    public function findRequestableCustomDefinition(string $rawCode): ?ScheduleCodeDefinition
    {
        $normalized = ScheduleCodeDefinition::normalizeToken($rawCode);
        if ($normalized === '') {
            return null;
        }

        foreach ($this->requestableCustomDefinitions() as $def) {
            if ($def->normalizedCode() === $normalized) {
                return $def;
            }
        }

        return null;
    }

    /**
     * Active custom definitions (Carrier + Facility) marked as optional annual counters in Annual Summary.
     *
     * @return list<ScheduleCodeDefinition>
     */
    public function annualSummaryCustomDefinitions(): array
    {
        return array_values(array_filter(
            $this->allActiveDefinitions,
            static fn (ScheduleCodeDefinition $def): bool => $def->origin !== ScheduleCodeOrigin::SystemDefault && $def->showInAnnualSummary,
        ));
    }

    /**
     * Deduplicated Carrier + Facility custom definitions including inactive ones for history-protected reporting.
     *
     * @return list<ScheduleCodeDefinition>
     */
    public function allCustomDefinitionsForHistory(): array
    {
        /** @var array<string, ScheduleCodeDefinition> $byCode */
        $byCode = [];
        foreach ($this->facilityDefinitions as $def) {
            $byCode[$def->normalizedCode()] = $def;
        }
        foreach ($this->carrierDefinitions as $def) {
            $byCode[$def->normalizedCode()] = $def;
        }

        return self::sortDefinitions(array_values($byCode));
    }

    /**
     * Normalized built-in tokens to hide from quick-pick suggestions when AZV/RT/BU are disabled.
     * Historical parsing and calculation always remain unaffected.
     *
     * @return list<string>
     */
    public static function disabledBuiltInSuggestionTokens(
        bool $azvEnabled,
        bool $rtEnabled,
        bool $buEnabled,
    ): array {
        $tokens = [];
        if (!$azvEnabled) {
            array_push($tokens, 'azv', 'azv 0,25', 'azv0,25', 'azv 0,50', 'azv0,50', 'azv 0,75', 'azv0,75');
        }
        if (!$rtEnabled) {
            array_push(
                $tokens,
                'rt',
                'regenerationstag',
                'rt 0,25',
                'rt0,25',
                'rt 0,50',
                'rt0,50',
                'rt 0,75',
                'rt0,75',
                'regenerationstag 0,25',
                'regenerationstag 0,50',
                'regenerationstag 0,75',
            );
        }
        if (!$buEnabled) {
            array_push($tokens, 'bu', 'bildungsurlaub');
        }

        return $tokens;
    }

    /**
     * @return list<ScheduleCodeDefinition>
     */
    public function allActive(): array
    {
        return $this->allActiveDefinitions;
    }

    /**
     * All active definitions including custom overrides plus all system defaults for stylesheet rendering.
     *
     * @return list<ScheduleCodeDefinition>
     */
    public function allDefinitionsForStylesheet(): array
    {
        /** @var array<string, ScheduleCodeDefinition> $bySlug */
        $bySlug = [];
        foreach ($this->systemDefinitions as $def) {
            $bySlug[$def->cssSlug()] = $def;
        }
        foreach ($this->facilityDefinitions as $def) {
            $bySlug[$def->cssSlug()] = $def;
        }
        foreach ($this->carrierDefinitions as $def) {
            $bySlug[$def->cssSlug()] = $def;
        }

        return array_values($bySlug);
    }

    public function hasAnyCustomDefinitions(): bool
    {
        return $this->carrierDefinitions !== [] || $this->facilityDefinitions !== [];
    }

    public function stylesheetVersionHash(): string
    {
        $parts = [];
        foreach ($this->allDefinitionsForStylesheet() as $def) {
            $parts[] = sprintf(
                '%s:%s:%s:%d',
                $def->cssSlug(),
                $def->textColorHex ?? '',
                $def->badgeBackgroundHex ?? '',
                $def->isActive ? 1 : 0,
            );
        }

        return substr(hash('sha256', implode('|', $parts)), 0, 12);
    }

    /**
     * Structured suggestion items for datalist and "Tagesdetails" quick-append selector.
     *
     * @param list<string> $disabledBuiltInCodes Optional normalized built-in codes to omit from quick-pick suggestions only
     *
     * @return list<array{code: string, fullName: string, label: string, effectSummary: string, cssSlug: string, origin: string}>
     */
    public function suggestedOptions(array $disabledBuiltInCodes = []): array
    {
        /** @var array<string, true> $disabledSet */
        $disabledSet = [];
        foreach ($disabledBuiltInCodes as $rawDisabled) {
            $norm = ScheduleCodeDefinition::normalizeToken($rawDisabled);
            if ($norm !== '') {
                $disabledSet[$norm] = true;
            }
        }

        $options = [];
        // Show custom (Carrier + Facility) codes first so customized codes are immediately discoverable
        $ordered = array_merge(
            array_filter($this->allActiveDefinitions, static fn (ScheduleCodeDefinition $d): bool => $d->origin === ScheduleCodeOrigin::Facility),
            array_filter($this->allActiveDefinitions, static fn (ScheduleCodeDefinition $d): bool => $d->origin === ScheduleCodeOrigin::Carrier),
            array_filter($this->allActiveDefinitions, static fn (ScheduleCodeDefinition $d): bool => $d->origin === ScheduleCodeOrigin::SystemDefault),
        );

        foreach ($ordered as $def) {
            if ($def->origin === ScheduleCodeOrigin::SystemDefault && isset($disabledSet[$def->normalizedCode()])) {
                continue;
            }

            $label = mb_strtolower($def->code, 'UTF-8') === mb_strtolower($def->fullName, 'UTF-8')
                ? $def->code
                : sprintf('%s - %s', $def->code, $def->fullName);

            $options[] = [
                'code' => $def->code,
                'fullName' => $def->fullName,
                'label' => $label,
                'effectSummary' => $def->effectSummaryLabel(),
                'cssSlug' => $def->cssSlug(),
                'origin' => $def->origin->value,
            ];
        }

        return $options;
    }

    /**
     * @param list<ScheduleCodeDefinition> $definitions
     *
     * @return list<ScheduleCodeDefinition>
     */
    private static function sortDefinitions(array $definitions): array
    {
        usort(
            $definitions,
            static fn (ScheduleCodeDefinition $left, ScheduleCodeDefinition $right): int => [
                $left->sortOrder,
                mb_strtolower($left->code, 'UTF-8'),
                $left->id,
            ] <=> [
                $right->sortOrder,
                mb_strtolower($right->code, 'UTF-8'),
                $right->id,
            ],
        );

        return $definitions;
    }
}
