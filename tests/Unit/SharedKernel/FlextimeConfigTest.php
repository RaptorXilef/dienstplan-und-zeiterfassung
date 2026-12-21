<?php

declare(strict_types=1);

namespace App\Tests\Unit\SharedKernel;

use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\FlextimeConfig;
use App\SharedKernel\Domain\FlextimeDayRule;
use App\SharedKernel\Domain\FlextimeMode;
use App\SharedKernel\Domain\StaffId;
use App\WorkspaceStorage\Infrastructure\Archive\StaffExtendedProfileCodec;
use PHPUnit\Framework\TestCase;

final class FlextimeConfigTest extends TestCase
{
    public function testLegacyEmptyArrayDefaultsToFixedSchedule(): void
    {
        $config = FlextimeConfig::fromArray([]);
        self::assertTrue($config->isFixedSchedule());
        self::assertFalse($config->isFullFlextime());
        self::assertFalse($config->isHybridFlextime());
        self::assertSame([], $config->rules);
        self::assertSame(0, $config->totalConfiguredFlextimeDays());

        $decoded = StaffExtendedProfileCodec::decodeExtendedProfile([]);
        self::assertTrue($decoded['flextimeConfig']->isFixedSchedule());
    }

    public function testFullFlextimeAndHybridRoundTripSerialization(): void
    {
        $full = FlextimeConfig::fullFlextime();
        self::assertTrue($full->isFullFlextime());
        self::assertEquals($full, FlextimeConfig::fromArray($full->toArray()));

        $hybrid = FlextimeConfig::hybrid([
            FlextimeDayRule::fixed('rule-it', 3, 'IT'),
            FlextimeDayRule::flexible('rule-ho', [4, 2, 3, 2], 1, 'Homeoffice'),
        ]);

        self::assertTrue($hybrid->isHybridFlextime());
        self::assertSame(2, $hybrid->totalConfiguredFlextimeDays());
        self::assertSame('IT', $hybrid->fixedRuleForWeekday(3)?->label);
        self::assertNull($hybrid->fixedRuleForWeekday(2));
        self::assertSame([2, 3, 4], $hybrid->flexibleRules()[0]->allowedWeekdays);

        $restored = FlextimeConfig::fromArray($hybrid->toArray());
        self::assertEquals($hybrid, $restored);

        // StaffExtendedProfileCodec roundtrip
        $staff = new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000006001'),
            displayName: 'Hybrid Kraft',
            personnelNumber: 'H-01',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            flextimeConfig: $hybrid,
        );
        self::assertTrue(StaffExtendedProfileCodec::hasExtendedProfileData($staff));
        $encoded = StaffExtendedProfileCodec::encodeExtendedProfile($staff);
        $decoded = StaffExtendedProfileCodec::decodeExtendedProfile($encoded);
        self::assertEquals($hybrid, $decoded['flextimeConfig']);
    }

    public function testRejectsDuplicateFixedWeekdays(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FlextimeConfig::hybrid([
            FlextimeDayRule::fixed('r1', 3, 'IT'),
            FlextimeDayRule::fixed('r2', 3, 'Buero'),
        ]);
    }

    public function testRejectsDaysPerWeekExceedingAllowedWeekdays(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FlextimeDayRule::flexible('r1', [2, 4], 3, 'Homeoffice');
    }

    public function testRejectsPipeCharacterInLabel(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        FlextimeDayRule::fixed('r1', 3, 'IT | Homeoffice');
    }

    public function testRejectsRulesExceedingContractualWorkdays(): void
    {
        $hybrid = FlextimeConfig::hybrid([
            FlextimeDayRule::fixed('r1', 1, 'IT'),
            FlextimeDayRule::fixed('r2', 3, 'Buero'),
            FlextimeDayRule::flexible('r3', [2, 4, 5], 2, 'Homeoffice'),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        new StaffMemberRecord(
            id: StaffId::fromString('0195b6a0-0000-7000-8000-000000006002'),
            displayName: 'Drei Tage Kraft',
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 3,
            weeklyHours: 24.0,
            annualLeaveDays: 18.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: 0,
            isActive: true,
            flextimeConfig: $hybrid,
        );
    }

    public function testRejectsRulesWithFixedScheduleMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FlextimeConfig(
            mode: FlextimeMode::FixedSchedule,
            rules: [FlextimeDayRule::fixed('r1', 3, 'IT')],
        );
    }
}
