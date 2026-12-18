<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

/**
 * Configures the email content scope when publishing a weekly schedule via "Freigeben & Benachrichtigen".
 *
 * Privacy-by-design defaults:
 * - OwnOnly is the default scope so employees receive strictly their own shifts unless opted-in to wider visibility.
 * - OwnArea and EntireFacility include colleague schedules strictly masked (short/display name only, neutral "Abwesend"
 *   for all absences, zero balances, zero private notes, zero colleague email addresses) and are always delivered as
 *   1-to-1 individual emails.
 */
enum SchedulePublishEmailScope: string
{
    case OwnOnly = 'own_only';
    case OwnArea = 'own_area';
    case EntireFacility = 'entire_facility';

    public static function defaultScope(): self
    {
        return self::OwnOnly;
    }

    public function label(): string
    {
        return match ($this) {
            self::OwnOnly => 'Nur eigener Dienstplan (Datenschutz-Standard)',
            self::OwnArea => 'Eigener Bereich / Etage (Kolleginnen nur mit Kurznamen)',
            self::EntireFacility => 'Gesamte Einrichtung (alle Bereiche, Kolleginnen nur mit Kurznamen)',
        };
    }

    public function shortLabel(): string
    {
        return match ($this) {
            self::OwnOnly => 'Nur eigener Dienstplan',
            self::OwnArea => 'Eigener Bereich / Etage',
            self::EntireFacility => 'Gesamte Einrichtung',
        };
    }

    public function publishBadgeHint(): string
    {
        return match ($this) {
            self::OwnOnly => 'Versandumfang: Nur eigener Dienstplan (Einzel-E-Mails)',
            self::OwnArea => 'Versandumfang: Eigener Bereich / Etage (Kolleginnen anonymisiert, Einzel-E-Mails)',
            self::EntireFacility => 'Versandumfang: Gesamte Einrichtung (Kolleginnen anonymisiert, Einzel-E-Mails)',
        };
    }

    /**
     * Resolves the effective schedule publish email scope for a facility.
     *
     * Rules:
     * - If a carrier exists and locked overrides ($allowFacilityOverride === false), ALWAYS enforce the carrier's scope
     *   (ignoring any stale facility override).
     * - Otherwise, if the facility has a non-null override, return that override.
     * - Otherwise, fall back to the carrier's scope, or OwnOnly when the facility has no carrier.
     */
    public static function resolveEffectiveSchedulePublishEmailScope(
        ?self $carrierScope,
        bool $allowFacilityOverride,
        ?self $facilityOverride,
    ): self {
        if ($carrierScope !== null && !$allowFacilityOverride) {
            return $carrierScope;
        }

        if ($facilityOverride !== null) {
            return $facilityOverride;
        }

        return $carrierScope ?? self::OwnOnly;
    }

    public static function isFacilityOverrideActive(
        ?self $carrierScope,
        bool $allowFacilityOverride,
        ?self $facilityOverride,
    ): bool {
        if ($facilityOverride === null) {
            return false;
        }

        if ($carrierScope !== null && !$allowFacilityOverride) {
            return false;
        }

        return true;
    }
}
