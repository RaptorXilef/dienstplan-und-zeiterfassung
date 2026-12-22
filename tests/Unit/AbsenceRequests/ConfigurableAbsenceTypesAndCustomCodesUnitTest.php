<?php

declare(strict_types=1);

namespace App\Tests\Unit\AbsenceRequests;

use App\AbsenceRequests\Domain\AbsenceScheduleApplier;
use App\AbsenceRequests\Domain\WorkdaySlot;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeOrigin;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\AnnualCounterType;
use App\ShiftPlanning\Domain\RollingAccountType;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use PHPUnit\Framework\TestCase;

final class ConfigurableAbsenceTypesAndCustomCodesUnitTest extends TestCase
{
    public function testCarrierDefaultAndFacilityOverrideInheritanceForAzvRtBu(): void
    {
        $carrier = new CarrierEntity(
            id: CarrierId::fromString('01950000-0000-7000-8000-000000016801'),
            name: 'Traeger 16H Unit',
            defaultAzvEnabled: false,
            defaultRtEnabled: true,
            defaultBuEnabled: false,
        );

        self::assertFalse($carrier->isDefaultAzvEnabled());
        self::assertTrue($carrier->isDefaultRtEnabled());
        self::assertFalse($carrier->isDefaultBuEnabled());

        $facilityInherit = new FacilityEntity(
            id: FacilityId::fromString('01950000-0000-7000-8000-000000016802'),
            name: 'Kita Inherit',
            type: 'kita',
            planningYear: 2026,
            carrierId: $carrier->getId(),
        );
        self::assertNull($facilityInherit->getAzvEnabledOverride());
        self::assertNull($facilityInherit->getRtEnabledOverride());
        self::assertNull($facilityInherit->getBuEnabledOverride());

        $resolveEffective = static fn (?bool $override, bool $carrierDefault): bool => $override ?? $carrierDefault;

        // Null inherits from Carrier
        self::assertFalse($resolveEffective($facilityInherit->getAzvEnabledOverride(), $carrier->isDefaultAzvEnabled()));
        self::assertTrue($resolveEffective($facilityInherit->getRtEnabledOverride(), $carrier->isDefaultRtEnabled()));
        self::assertFalse($resolveEffective($facilityInherit->getBuEnabledOverride(), $carrier->isDefaultBuEnabled()));

        // Explicit Facility overrides win over Carrier defaults
        $facilityInherit->setAzvEnabledOverride(true);
        $facilityInherit->setRtEnabledOverride(false);
        $facilityInherit->setBuEnabledOverride(true);

        self::assertTrue($resolveEffective($facilityInherit->getAzvEnabledOverride(), $carrier->isDefaultAzvEnabled()));
        self::assertFalse($resolveEffective($facilityInherit->getRtEnabledOverride(), $carrier->isDefaultRtEnabled()));
        self::assertTrue($resolveEffective($facilityInherit->getBuEnabledOverride(), $carrier->isDefaultBuEnabled()));

        // Resetting back to null restores inheritance
        $facilityInherit->setAzvEnabledOverride(null);
        self::assertFalse($resolveEffective($facilityInherit->getAzvEnabledOverride(), $carrier->isDefaultAzvEnabled()));
    }

    public function testAbsenceScheduleApplierHandlesBuAndCustomCodesTokenSafely(): void
    {
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000016810');
        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000016811');

        $suDef = new ScheduleCodeDefinition(
            id: '01950000-0000-7000-8000-000000016812',
            code: 'SU',
            fullName: 'Sonderurlaub',
            effect: ScheduleCodeEffect::PaidNeutralDay,
            counter: ScheduleCodeCounter::None,
            origin: ScheduleCodeOrigin::Facility,
            aliases: ['Sonderurlaub'],
            requestableOnAbsenceHub: true,
            showInAnnualSummary: true,
        );
        $teamDef = new ScheduleCodeDefinition(
            id: '01950000-0000-7000-8000-000000016813',
            code: 'TEAM',
            fullName: 'Teamtag',
            effect: ScheduleCodeEffect::HintOnly,
            counter: ScheduleCodeCounter::None,
            origin: ScheduleCodeOrigin::Facility,
            requestableOnAbsenceHub: true,
            showInAnnualSummary: true,
        );

        $codeCatalog = ScheduleCodeCatalog::merge(facilityCodes: [$suDef, $teamDef]);
        $absenceCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog($codeCatalog);
        $applier = new AbsenceScheduleApplier($absenceCatalog);

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Applier 16H',
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord($staffId, 'Max Test', 'P-1', null, false, 5, 40.0, 30.0, 0.0, 0, 0.0, 0.0, 0, true),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 20,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0), dayNote: 'DB'),
                                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 0), dayNote: 'DB'),
                                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 0), dayNote: 'DB'),
                            ],
                        ),
                    ],
                ),
            ],
            scheduleCodeTemplates: [$suDef, $teamDef],
        );

        // 1) HintOnly custom code preserves shift blocks and unrelated note "DB"
        $monSlot = new WorkdaySlot('2026-05-11', 2026, 20, 1);
        $afterHint = $applier->applyCustomCodeToken($snapshot, $staffId, [$monSlot], 'TEAM', preserveShiftBlocks: true, catalogOverride: $absenceCatalog);
        $monEntry = $afterHint->weeks[0]->employeeRows[0]->days[1] ?? null;
        self::assertNotNull($monEntry);
        self::assertNotNull($monEntry->block1, 'HintOnly custom code must preserve existing shift blocks.');
        self::assertSame('DB | TEAM', $monEntry->dayNote);

        // Removing TEAM preserves DB and shift blocks
        $afterHintRemoved = $applier->removeFullDayAbsence($afterHint, $staffId, [$monSlot], 'TEAM', $absenceCatalog);
        $monAfter = $afterHintRemoved->weeks[0]->employeeRows[0]->days[1] ?? null;
        self::assertNotNull($monAfter);
        self::assertNotNull($monAfter->block1);
        self::assertSame('DB', $monAfter->dayNote);

        // 2) PaidNeutralDay custom code clears shift blocks while preserving unrelated note "DB", and removes cleanly
        $tueSlot = new WorkdaySlot('2026-05-12', 2026, 20, 2);
        $afterSu = $applier->applyCustomCodeToken($afterHintRemoved, $staffId, [$tueSlot], 'SU', preserveShiftBlocks: false, catalogOverride: $absenceCatalog);
        $tueEntry = $afterSu->weeks[0]->employeeRows[0]->days[2] ?? null;
        self::assertNotNull($tueEntry);
        self::assertNull($tueEntry->block1, 'PaidNeutralDay custom code must clear conflicting shift blocks.');
        self::assertSame('DB | SU', $tueEntry->dayNote);

        $afterSuRemoved = $applier->removeFullDayAbsence($afterSu, $staffId, [$tueSlot], 'SU', $absenceCatalog);
        $tueAfter = $afterSuRemoved->weeks[0]->employeeRows[0]->days[2] ?? null;
        self::assertNotNull($tueAfter);
        self::assertSame('DB', $tueAfter->dayNote);

        // 3) Built-in Bildungsurlaub (BU) apply & clean removal (even if edited to "BU | DB")
        $wedSlot = new WorkdaySlot('2026-05-13', 2026, 20, 3);
        $afterBu = $applier->applyFullDayAbsence($afterSuRemoved, $staffId, [$wedSlot], 'Bildungsurlaub');
        $wedEntry = $afterBu->weeks[0]->employeeRows[0]->days[3] ?? null;
        self::assertNotNull($wedEntry);
        self::assertNull($wedEntry->block1);
        self::assertSame('Bildungsurlaub', $wedEntry->dayNote);

        $afterBuRemoved = $applier->removeFullDayAbsence($afterBu, $staffId, [$wedSlot], 'Bildungsurlaub', $absenceCatalog);
        self::assertArrayNotHasKey(3, $afterBuRemoved->weeks[0]->employeeRows[0]->days);
    }

    public function testScheduleCodeDefinitionBackwardCompatibleSerializationAndSuggestionFiltering(): void
    {
        $serializer = new WorkspaceSnapshotSerializer();
        $facilityId = FacilityId::fromString('01950000-0000-7000-8000-000000016820');

        $def = new ScheduleCodeDefinition(
            id: '01950000-0000-7000-8000-000000016821',
            code: 'SU',
            fullName: 'Sonderurlaub',
            effect: ScheduleCodeEffect::PaidNeutralDay,
            counter: ScheduleCodeCounter::None,
            origin: ScheduleCodeOrigin::Facility,
            requestableOnAbsenceHub: true,
            showInAnnualSummary: true,
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Serialization 16H',
            facilityType: 'kita',
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            scheduleCodeTemplates: [$def],
        );

        // Roundtrip preserves both new flags
        $payload = $serializer->toArray($snapshot);
        $roundtripped = $serializer->fromArray($payload);
        self::assertCount(1, $roundtripped->scheduleCodeTemplates);
        self::assertTrue($roundtripped->scheduleCodeTemplates[0]->requestableOnAbsenceHub);
        self::assertTrue($roundtripped->scheduleCodeTemplates[0]->showInAnnualSummary);

        // Legacy archive JSON without the 2 new keys defaults cleanly to false
        /** @var array<int, array<string, mixed>> $legacyTemplates */
        $legacyTemplates = $payload['schedule_code_templates'];
        unset($legacyTemplates[0]['requestable_on_absence_hub'], $legacyTemplates[0]['show_in_annual_summary']);
        $payload['schedule_code_templates'] = $legacyTemplates;

        $fromLegacy = $serializer->fromArray($payload);
        self::assertCount(1, $fromLegacy->scheduleCodeTemplates);
        self::assertFalse($fromLegacy->scheduleCodeTemplates[0]->requestableOnAbsenceHub);
        self::assertFalse($fromLegacy->scheduleCodeTemplates[0]->showInAnnualSummary);

        // Disabled built-in tokens omit AZV & BU from suggestions ONLY, never breaking historical token resolution
        $disabled = ScheduleCodeCatalog::disabledBuiltInSuggestionTokens(
            azvEnabled: false,
            rtEnabled: true,
            buEnabled: false,
        );
        $catalog = ScheduleCodeCatalog::merge(facilityCodes: [$def]);
        $options = $catalog->suggestedOptions($disabled);
        $optionCodes = array_column($options, 'code');
        self::assertNotContains('AZV', $optionCodes);
        self::assertNotContains('AZV 0,5', $optionCodes);
        self::assertNotContains('BU', $optionCodes);
        self::assertContains('RT', $optionCodes);
        self::assertContains('U', $optionCodes);
        self::assertContains('SU', $optionCodes);

        $absenceCatalog = AbsenceCodeCatalog::withScheduleCodeCatalog($catalog);
        $notes = $absenceCatalog->suggestedNotes($disabled);
        self::assertNotContains('AZV', $notes);
        self::assertNotContains('Bildungsurlaub', $notes);
        self::assertNotContains('BU', $notes);
        self::assertContains('RT', $notes);
        self::assertContains('Urlaub', $notes);

        // Historical parsing & calculation still recognize AZV and BU 100%
        self::assertNotNull($catalog->matchToken('AZV'));
        self::assertNotNull($catalog->matchToken('BU'));
        self::assertSame(RollingAccountType::Azv, $absenceCatalog->rollingAccountType('AZV'));
        self::assertSame(AnnualCounterType::Bildungsurlaub, $absenceCatalog->annualCounterType('BU'));
    }
}
