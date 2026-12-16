<?php

declare(strict_types=1);

namespace App\Tests\Unit\Facility;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Facility\Application\KeywordColorDefaults;
use App\Facility\Infrastructure\Persistence\Entity\FacilityAreaEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use PHPUnit\Framework\TestCase;

final class FacilityEntityTest extends TestCase
{
    public function testConstructWithDefaults(): void
    {
        $facility = new FacilityEntity(
            id: FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001'),
            name: 'Kita Sonnenschein',
            type: FacilityType::Kita,
            planningYear: 2026,
        );

        self::assertSame('Kita Sonnenschein', $facility->getName());
        self::assertSame('kita', $facility->getType());
        self::assertSame(2026, $facility->getPlanningYear());
        self::assertSame(FacilityStorageMode::Database, $facility->getStorageMode());
        self::assertSame(BreakCalculationSetting::MinuteExact->value, $facility->getBreakCalculationMode());
        self::assertSame(3, $facility->getDefaultViewDetailLevel());
        self::assertCount(4, $facility->getKeywordColorGroups());
    }

    public function testUpdateSettingsAndSwitchStorageMode(): void
    {
        $facility = new FacilityEntity(
            id: FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001'),
            name: 'Kita Nord',
            type: FacilityType::Kita,
            planningYear: 2026,
        );

        $facility->updateSettings(
            name: 'Hort Nord',
            type: FacilityType::Hort,
            planningYear: 2027,
            breakCalculationMode: BreakCalculationSetting::FullDeduction->value,
            defaultViewDetailLevel: 6,
        );
        $facility->switchStorageMode(FacilityStorageMode::FileZip);

        self::assertSame('Hort Nord', $facility->getName());
        self::assertSame('hort', $facility->getType());
        self::assertSame(2027, $facility->getPlanningYear());
        self::assertSame(BreakCalculationSetting::FullDeduction->value, $facility->getBreakCalculationMode());
        self::assertSame(6, $facility->getDefaultViewDetailLevel());
        self::assertSame(FacilityStorageMode::FileZip, $facility->getStorageMode());
    }

    public function testAreaLifecycleAddRenameReorderDelete(): void
    {
        $facility = new FacilityEntity(
            id: FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001'),
            name: 'Kita Mitte',
            type: FacilityType::Kita,
            planningYear: 2026,
        );

        $area1Id = AreaId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000101');
        $area2Id = AreaId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000102');
        $area3Id = AreaId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000103');

        $area1 = $facility->addArea($area1Id, 'EG / Krippe');
        $area2 = $facility->addArea($area2Id, '1. OG / Elementar');
        $facility->addArea($area3Id, 'Kueche');

        self::assertSame(0, $area1->getSortOrder());
        self::assertSame(1, $area2->getSortOrder());

        $area1->rename('EG / Nestgruppe');
        self::assertSame('EG / Nestgruppe', $area1->getName());

        $facility->reorderAreas([$area3Id, $area1Id, $area2Id]);
        $orderedNames = array_map(static fn (FacilityAreaEntity $area): string => $area->getName(), $facility->getAreas());
        self::assertSame(['Kueche', 'EG / Nestgruppe', '1. OG / Elementar'], $orderedNames);

        $facility->removeArea($area2Id);
        self::assertCount(2, $facility->getAreas());
        self::assertNull($facility->findArea($area2Id));
    }

    public function testInvalidBreakModeThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FacilityEntity(
            id: FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001'),
            name: 'Kita Test',
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: 'invalid_mode',
        );
    }

    public function testInvalidDetailLevelThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FacilityEntity(
            id: FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001'),
            name: 'Kita Test',
            type: FacilityType::Kita,
            planningYear: 2026,
            defaultViewDetailLevel: 7,
        );
    }

    public function testInvalidPlanningYearThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FacilityEntity(
            id: FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001'),
            name: 'Kita Test',
            type: FacilityType::Kita,
            planningYear: 1995,
        );
    }

    public function testEmptyFacilityNameThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new FacilityEntity(
            id: FacilityId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000000001'),
            name: '   ',
            type: FacilityType::School,
            planningYear: 2026,
        );
    }

    public function testKeywordColorGroupsNormalization(): void
    {
        $normalized = KeywordColorDefaults::normalize([
            ['key' => 'Custom', 'label' => 'Sonderdienst', 'color' => 'not-hex', 'keywords' => [' SD ', 'SD', '']],
            ['key' => 'empty', 'label' => '   ', 'color' => '#ffffff', 'keywords' => ['X']],
        ]);

        self::assertCount(1, $normalized);
        self::assertSame('custom', $normalized[0]['key']);
        self::assertSame('#e2e8f0', $normalized[0]['color']);
        self::assertSame(['SD'], $normalized[0]['keywords']);
    }
}
