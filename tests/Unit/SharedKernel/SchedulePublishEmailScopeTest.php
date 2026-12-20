<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel;

use App\SharedKernel\Domain\SchedulePublishEmailScope;
use PHPUnit\Framework\TestCase;

final class SchedulePublishEmailScopeTest extends TestCase
{
    public function testDefaultScopeAndLabels(): void
    {
        self::assertSame(SchedulePublishEmailScope::OwnOnly, SchedulePublishEmailScope::defaultScope());
        // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertSame('own_only', SchedulePublishEmailScope::OwnOnly->value);
        // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertSame('own_area', SchedulePublishEmailScope::OwnArea->value);
        // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertSame('entire_facility', SchedulePublishEmailScope::EntireFacility->value);

        self::assertSame(
            'Nur eigener Dienstplan (Datenschutz-Standard)',
            SchedulePublishEmailScope::OwnOnly->label(),
        );
        self::assertSame(
            'Eigener Bereich / Etage (Kolleginnen nur mit Kurznamen)',
            SchedulePublishEmailScope::OwnArea->label(),
        );
        self::assertSame(
            'Gesamte Einrichtung (alle Bereiche, Kolleginnen nur mit Kurznamen)',
            SchedulePublishEmailScope::EntireFacility->label(),
        );

        self::assertStringContainsString('Einzel-E-Mails', SchedulePublishEmailScope::OwnOnly->publishBadgeHint());
        self::assertStringContainsString('Kolleginnen anonymisiert', SchedulePublishEmailScope::OwnArea->publishBadgeHint());
        self::assertStringContainsString('Kolleginnen anonymisiert', SchedulePublishEmailScope::EntireFacility->publishBadgeHint());
    }

    public function testResolveEffectiveScopeWithoutCarrier(): void
    {
        self::assertSame(
            SchedulePublishEmailScope::OwnOnly,
            SchedulePublishEmailScope::resolveEffectiveSchedulePublishEmailScope(
                carrierScope: null,
                allowFacilityOverride: true,
                facilityOverride: null,
            ),
        );
        self::assertFalse(SchedulePublishEmailScope::isFacilityOverrideActive(null, true, null));

        self::assertSame(
            SchedulePublishEmailScope::OwnArea,
            SchedulePublishEmailScope::resolveEffectiveSchedulePublishEmailScope(
                carrierScope: null,
                allowFacilityOverride: false,
                facilityOverride: SchedulePublishEmailScope::OwnArea,
            ),
        );
        self::assertTrue(SchedulePublishEmailScope::isFacilityOverrideActive(null, false, SchedulePublishEmailScope::OwnArea));
    }

    public function testResolveEffectiveScopeWithCarrierAllowingOverride(): void
    {
        self::assertSame(
            SchedulePublishEmailScope::OwnArea,
            SchedulePublishEmailScope::resolveEffectiveSchedulePublishEmailScope(
                carrierScope: SchedulePublishEmailScope::OwnArea,
                allowFacilityOverride: true,
                facilityOverride: null,
            ),
        );
        self::assertFalse(SchedulePublishEmailScope::isFacilityOverrideActive(SchedulePublishEmailScope::OwnArea, true, null));

        self::assertSame(
            SchedulePublishEmailScope::EntireFacility,
            SchedulePublishEmailScope::resolveEffectiveSchedulePublishEmailScope(
                carrierScope: SchedulePublishEmailScope::OwnArea,
                allowFacilityOverride: true,
                facilityOverride: SchedulePublishEmailScope::EntireFacility,
            ),
        );
        self::assertTrue(SchedulePublishEmailScope::isFacilityOverrideActive(
            SchedulePublishEmailScope::OwnArea,
            true,
            SchedulePublishEmailScope::EntireFacility,
        ));
    }

    public function testResolveEffectiveScopeWithCarrierLockIgnoresStaleFacilityOverride(): void
    {
        self::assertSame(
            SchedulePublishEmailScope::OwnOnly,
            SchedulePublishEmailScope::resolveEffectiveSchedulePublishEmailScope(
                carrierScope: SchedulePublishEmailScope::OwnOnly,
                allowFacilityOverride: false,
                facilityOverride: SchedulePublishEmailScope::EntireFacility,
            ),
        );
        self::assertFalse(SchedulePublishEmailScope::isFacilityOverrideActive(
            SchedulePublishEmailScope::OwnOnly,
            false,
            SchedulePublishEmailScope::EntireFacility,
        ));

        self::assertSame(
            SchedulePublishEmailScope::OwnArea,
            SchedulePublishEmailScope::resolveEffectiveSchedulePublishEmailScope(
                carrierScope: SchedulePublishEmailScope::OwnArea,
                allowFacilityOverride: false,
                facilityOverride: SchedulePublishEmailScope::OwnOnly,
            ),
        );
        self::assertFalse(SchedulePublishEmailScope::isFacilityOverrideActive(
            SchedulePublishEmailScope::OwnArea,
            false,
            SchedulePublishEmailScope::OwnOnly,
        ));
    }
}
