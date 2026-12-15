<?php

declare(strict_types=1);

namespace App\Tests\Unit\WorkspaceStorage;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\CustomKitaRoleDefinition;
use App\Contracts\Facility\CustomQualificationDefinition;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\ContractPhaseRecord;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\Contracts\Workspace\EducationStatus;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\InvalidWorkspaceArchiveException;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Contracts\Workspace\NonFacilityDayKind;
use App\Contracts\Workspace\NonFacilityDayMode;
use App\Contracts\Workspace\NonFacilityDayRuleRecord;
use App\Contracts\Workspace\RecurringPatternRecord;
use App\Contracts\Workspace\RollingRotationRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffQualification;
use App\Contracts\Workspace\StaffQualificationAssignmentRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WeekTemplateRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use App\WorkspaceStorage\Infrastructure\Archive\ZipWorkspaceArchiveCodec;
use PHPUnit\Framework\TestCase;

final class ZipWorkspaceArchiveCodecTest extends TestCase
{
    private ZipWorkspaceArchiveCodec $codec;

    protected function setUp(): void
    {
        $this->codec = new ZipWorkspaceArchiveCodec(new WorkspaceSnapshotSerializer());
    }

    public function testFullRoundtripPreservesAllFields(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000000010');
        $staffIdA = StaffId::fromString('0195b6a0-0000-7000-8000-000000000100');
        $staffIdB = StaffId::fromString('0195b6a0-0000-7000-8000-000000000101');

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Sonnenblume',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::FullDeduction,
            areas: [
                new FacilityAreaSummary($areaId, $facilityId, 'EG / Krippe', 0),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffIdA,
                    displayName: 'Alex Beispiel',
                    personnelNumber: 'PN-1001',
                    areaId: $areaId,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.4,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 3.5,
                    overtimeCarryoverMinutes: -75,
                    azvDays: 2.0,
                    regenerationDays: 1.5,
                    sortOrder: 0,
                    isActive: true,
                ),
                new StaffMemberRecord(
                    id: $staffIdB,
                    displayName: 'Robin Praktikum',
                    personnelNumber: null,
                    areaId: null,
                    isMinor: true,
                    weeklyWorkDays: 4,
                    weeklyHours: 24.0,
                    annualLeaveDays: 25.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 45,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: false,
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 12,
                    facilityDayNotices: [1 => 'Feiertag', 5 => 'Frei'],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffIdA,
                            days: [
                                2 => new DayEntryRecord(
                                    dayOfWeek: 2,
                                    block1: new ShiftBlockRecord(7, 30, 12, 0),
                                    block2: new ShiftBlockRecord(13, 15, 16, 45),
                                    dayNote: 'Team-Meeting',
                                    manualBreakCorrectionMinutes: -10,
                                    manualOvertimeCorrectionDecimal: 0.5,
                                    manualOvertimeCorrectionMinutes: 15,
                                    weeklyHoursOverride: 35.0,
                                ),
                                3 => new DayEntryRecord(
                                    dayOfWeek: 3,
                                    block1: null,
                                    block2: null,
                                    dayNote: 'Urlaub 0,5',
                                ),
                            ],
                            weeklyWorkDaysOverride: 4,
                            extraRowVisible: true,
                        ),
                    ],
                ),
            ],
        );

        $zipBinary = $this->codec->encode($snapshot);
        $decoded = $this->codec->decode($zipBinary, expectedFacilityId: $facilityId);

        self::assertTrue($decoded->facilityId->equals($facilityId));
        self::assertSame(2026, $decoded->planningYear);
        self::assertSame('Kita Sonnenblume', $decoded->facilityName);
        self::assertSame('kita', $decoded->facilityType);
        self::assertSame(BreakCalculationSetting::FullDeduction, $decoded->breakCalculationSetting);
        self::assertSame(WorkspaceSnapshot::CURRENT_SCHEMA_VERSION, $decoded->schemaVersion);
        self::assertCount(1, $decoded->areas);
        self::assertSame('EG / Krippe', $decoded->areas[0]->name);

        self::assertCount(2, $decoded->staffMembers);
        $decodedA = $decoded->staffMembers[0];
        self::assertTrue($decodedA->id->equals($staffIdA));
        self::assertSame('Alex Beispiel', $decodedA->displayName);
        self::assertSame('PN-1001', $decodedA->personnelNumber);
        self::assertNotNull($decodedA->areaId);
        self::assertTrue($decodedA->areaId->equals($areaId));
        self::assertFalse($decodedA->isMinor);
        self::assertSame(5, $decodedA->weeklyWorkDays);
        self::assertSame(39.4, $decodedA->weeklyHours);
        self::assertSame(30.0, $decodedA->annualLeaveDays);
        self::assertSame(3.5, $decodedA->carryoverLeaveDays);
        self::assertSame(-75, $decodedA->overtimeCarryoverMinutes);
        self::assertSame(2.0, $decodedA->azvDays);
        self::assertSame(1.5, $decodedA->regenerationDays);
        self::assertTrue($decodedA->isActive);

        $decodedB = $decoded->staffMembers[1];
        self::assertTrue($decodedB->isMinor);
        self::assertFalse($decodedB->isActive);
        self::assertNull($decodedB->personnelNumber);
        self::assertNull($decodedB->areaId);

        self::assertCount(1, $decoded->weeks);
        $week12 = $decoded->weeks[0];
        self::assertSame(12, $week12->weekNumber);
        self::assertSame([1 => 'Feiertag', 5 => 'Frei'], $week12->facilityDayNotices);
        self::assertCount(1, $week12->employeeRows);

        $row = $week12->employeeRows[0];
        self::assertTrue($row->staffId->equals($staffIdA));
        self::assertSame(4, $row->weeklyWorkDaysOverride);
        self::assertTrue($row->extraRowVisible);

        $tuesday = $row->days[2];
        self::assertNotNull($tuesday->block1);
        self::assertSame(7, $tuesday->block1->startHour);
        self::assertSame(30, $tuesday->block1->startMinute);
        self::assertSame(12, $tuesday->block1->endHour);
        self::assertSame(0, $tuesday->block1->endMinute);
        self::assertNotNull($tuesday->block2);
        self::assertSame(13, $tuesday->block2->startHour);
        self::assertSame(15, $tuesday->block2->startMinute);
        self::assertSame(16, $tuesday->block2->endHour);
        self::assertSame(45, $tuesday->block2->endMinute);
        self::assertSame('Team-Meeting', $tuesday->dayNote);
        self::assertSame(-10, $tuesday->manualBreakCorrectionMinutes);
        self::assertSame(0.5, $tuesday->manualOvertimeCorrectionDecimal);
        self::assertSame(15, $tuesday->manualOvertimeCorrectionMinutes);
        self::assertSame(35.0, $tuesday->weeklyHoursOverride);
    }

    public function testTamperedWorkspaceJsonFailsChecksumVerification(): void
    {
        $snapshot = $this->createMinimalSnapshot();
        $zipBinary = $this->codec->encode($snapshot);

        $tamperedZip = $this->mutateZip($zipBinary, static function (\ZipArchive $zip): void {
            $original = $zip->getFromName('workspace.json');
            self::assertIsString($original);
            $tampered = str_replace('Kita Test', 'Kita Manipuliert', $original);
            $zip->addFromString('workspace.json', $tampered);
        });

        $this->expectException(InvalidWorkspaceArchiveException::class);
        $this->expectExceptionMessage('Pruefsumme');
        $this->codec->decode($tamperedZip);
    }

    public function testCorruptNonZipInputIsRejected(): void
    {
        $this->expectException(InvalidWorkspaceArchiveException::class);
        $this->codec->decode('definitely-not-a-valid-zip-binary');
    }

    public function testUnsupportedSchemaVersionIsRejected(): void
    {
        $snapshot = $this->createMinimalSnapshot();
        $zipBinary = $this->codec->encode($snapshot);

        $modifiedZip = $this->mutateZip($zipBinary, static function (\ZipArchive $zip): void {
            $manifestRaw = $zip->getFromName('manifest.json');
            self::assertIsString($manifestRaw);
            /** @var array<string, mixed> $manifest */
            $manifest = json_decode($manifestRaw, true, 16, \JSON_THROW_ON_ERROR);
            $manifest['schema_version'] = '9.9';
            $zip->addFromString('manifest.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
        });

        $this->expectException(InvalidWorkspaceArchiveException::class);
        $this->expectExceptionMessage('Schema-Version');
        $this->codec->decode($modifiedZip);
    }

    public function testMissingManifestOrWorkspaceEntryIsRejected(): void
    {
        $missingManifestZip = $this->buildCustomZip([
            'workspace.json' => '{}',
        ]);

        try {
            $this->codec->decode($missingManifestZip);
            self::fail('Expected InvalidWorkspaceArchiveException for missing manifest.json.');
        } catch (InvalidWorkspaceArchiveException) {
            self::addToAssertionCount(1);
        }

        $missingWorkspaceZip = $this->buildCustomZip([
            'manifest.json' => '{}',
        ]);

        $this->expectException(InvalidWorkspaceArchiveException::class);
        $this->codec->decode($missingWorkspaceZip);
    }

    public function testZipSlipTraversalEntryIsRejected(): void
    {
        $snapshot = $this->createMinimalSnapshot();
        $zipBinary = $this->codec->encode($snapshot);

        $traversalZip = $this->mutateZip($zipBinary, static function (\ZipArchive $zip): void {
            $zip->addFromString('../evil.txt', 'boom');
        });

        $this->expectException(InvalidWorkspaceArchiveException::class);
        $this->expectExceptionMessage('Unsicherer Archivpfad');
        $this->codec->decode($traversalZip);
    }

    public function testFacilityIdMismatchIsRejectedWhenExpectedIdIsProvided(): void
    {
        $snapshot = $this->createMinimalSnapshot();
        $zipBinary = $this->codec->encode($snapshot);
        $otherFacilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000999');

        $this->expectException(InvalidWorkspaceArchiveException::class);
        $this->expectExceptionMessage('anderen Einrichtung');
        $this->codec->decode($zipBinary, expectedFacilityId: $otherFacilityId);
    }

    public function testExplicitRebindFacilityIdRebindsSnapshotAndAreas(): void
    {
        $sourceFacilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $targetFacilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000002');
        $areaId = AreaId::fromString('0195b6a0-0000-7000-8000-000000000010');

        $snapshot = new WorkspaceSnapshot(
            facilityId: $sourceFacilityId,
            planningYear: 2026,
            facilityName: 'Kita Alt',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $sourceFacilityId, 'OG', 0)],
        );

        $zipBinary = $this->codec->encode($snapshot);
        $rebound = $this->codec->decode($zipBinary, expectedFacilityId: null, rebindFacilityId: $targetFacilityId);

        self::assertTrue($rebound->facilityId->equals($targetFacilityId));
        self::assertCount(1, $rebound->areas);
        self::assertTrue($rebound->areas[0]->facilityId->equals($targetFacilityId));
    }

    public function testTimesheetRemarkOverrideRoundtripAndLegacyBackwardsCompatibility(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000100');

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Kompatibel',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Alex Test',
                    personnelNumber: null,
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
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 1,
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(1, dayNote: 'BU', timesheetRemarkOverride: 'x'),
                                2 => new DayEntryRecord(2, dayNote: 'MPA', timesheetRemarkOverride: 'Konzeptarbeit'),
                            ],
                        ),
                    ],
                ),
            ],
        );

        // 1. Roundtrip preserves timesheetRemarkOverride
        $zipBinary = $this->codec->encode($snapshot);
        $decoded = $this->codec->decode($zipBinary, expectedFacilityId: $facilityId);
        $decodedDays = $decoded->weeks[0]->employeeRows[0]->days;
        self::assertSame('x', $decodedDays[1]->timesheetRemarkOverride);
        self::assertSame('Konzeptarbeit', $decodedDays[2]->timesheetRemarkOverride);

        // 2. Legacy schema 1.0 archive WITHOUT timesheet_remark_override key decodes cleanly with null
        $legacyZip = $this->mutateZip($zipBinary, static function (\ZipArchive $zip): void {
            $workspaceRaw = $zip->getFromName('workspace.json');
            self::assertIsString($workspaceRaw);
            /** @var array<string, mixed> $workspace */
            $workspace = json_decode($workspaceRaw, true, 64, \JSON_THROW_ON_ERROR);
            unset($workspace['weeks'][0]['employee_rows'][0]['days']['1']['timesheet_remark_override']);
            unset($workspace['weeks'][0]['employee_rows'][0]['days']['2']['timesheet_remark_override']);
            $updatedWorkspaceJson = json_encode($workspace, \JSON_THROW_ON_ERROR);

            $manifestRaw = $zip->getFromName('manifest.json');
            self::assertIsString($manifestRaw);
            /** @var array<string, mixed> $manifest */
            $manifest = json_decode($manifestRaw, true, 16, \JSON_THROW_ON_ERROR);
            $manifest['checksum_sha256'] = hash('sha256', $updatedWorkspaceJson);

            $zip->addFromString('workspace.json', $updatedWorkspaceJson);
            $zip->addFromString('manifest.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
        });

        $decodedLegacy = $this->codec->decode($legacyZip, expectedFacilityId: $facilityId);
        $legacyDays = $decodedLegacy->weeks[0]->employeeRows[0]->days;
        self::assertNull($legacyDays[1]->timesheetRemarkOverride);
        self::assertNull($legacyDays[2]->timesheetRemarkOverride);
    }

    public function testAutomationConfigAndExtendedStaffRoundtripWithLegacyCompatibility(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $areaA = AreaId::fromString('0195b6a0-0000-7000-8000-000000000010');
        $areaB = AreaId::fromString('0195b6a0-0000-7000-8000-000000000020');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000100');

        $automationConfig = AutomationConfigRecord::withDefaultShiftTypes()
            ->withStaffingRules([
                new StaffingRuleRecord(
                    id: '0195b6a0-0000-7000-8000-000000002001',
                    name: 'Fruehdienst Regel',
                    areaId: $areaA,
                    weekdays: [1, 2, 3, 4, 5],
                    shiftTypeId: '01950000-0000-7000-8000-000000000001',
                    startHour: 6,
                    startMinute: 15,
                    endHour: 7,
                    endMinute: 30,
                    minStaff: 1,
                    idealStaff: 2,
                    maxStaff: 3,
                    minQualifiedAdults: 1,
                    requireKeyHolder: true,
                    isActive: true,
                ),
            ])
            ->withWeekTemplates([
                new WeekTemplateRecord(
                    id: '0195b6a0-0000-7000-8000-000000003001',
                    name: 'Regelwoche',
                    description: 'Kita Standard',
                    rows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(6, 15, 14, 15)),
                        ]),
                    ],
                ),
            ])
            ->withRecurringPatterns([
                new RecurringPatternRecord(
                    id: '0195b6a0-0000-7000-8000-000000004001',
                    name: 'Montag Fix',
                    staffId: $staffId,
                    days: [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(7, 30, 15, 30))],
                    isActive: true,
                ),
            ])
            ->withRollingRotations([
                new RollingRotationRecord(
                    id: '0195b6a0-0000-7000-8000-000000005001',
                    name: 'Fruehdienst Rotation',
                    shiftTypeId: '01950000-0000-7000-8000-000000000001',
                    weekdays: [1, 5],
                    startHour: 6,
                    startMinute: 15,
                    endHour: 7,
                    endMinute: 30,
                    dayNote: 'Schluessel',
                    participantStaffIds: [$staffId],
                    anchorWeek: 1,
                    rotationIntervalWeeks: 2,
                    isActive: true,
                ),
            ]);

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita Automation',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($areaA, $facilityId, 'Krippe', 0),
                new FacilityAreaSummary($areaB, $facilityId, 'Elementar', 1),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Alex Qualifiziert',
                    personnelNumber: null,
                    areaId: $areaA,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                    qualification: StaffQualification::Ergaenzungskraft,
                    isKeyHolder: true,
                    secondaryAreaIds: [$areaB],
                ),
            ],
            automationConfig: $automationConfig,
        );

        // 1. Full roundtrip preserves all automation config & extended staff attributes
        $zipBinary = $this->codec->encode($snapshot);
        $decoded = $this->codec->decode($zipBinary, expectedFacilityId: $facilityId);

        self::assertSame(StaffQualification::Ergaenzungskraft, $decoded->staffMembers[0]->qualification);
        self::assertTrue($decoded->staffMembers[0]->isKeyHolder);
        self::assertCount(1, $decoded->staffMembers[0]->secondaryAreaIds);
        self::assertTrue($decoded->staffMembers[0]->secondaryAreaIds[0]->equals($areaB));

        self::assertNotNull($decoded->automationConfig);
        self::assertCount(5, $decoded->automationConfig->shiftTypes);
        self::assertCount(1, $decoded->automationConfig->staffingRules);
        self::assertSame('Fruehdienst Regel', $decoded->automationConfig->staffingRules[0]->name);
        self::assertTrue($decoded->automationConfig->staffingRules[0]->requireKeyHolder);
        self::assertCount(1, $decoded->automationConfig->weekTemplates);
        self::assertSame('Regelwoche', $decoded->automationConfig->weekTemplates[0]->name);
        self::assertCount(1, $decoded->automationConfig->recurringPatterns);
        self::assertCount(1, $decoded->automationConfig->rollingRotations);
        self::assertSame(2, $decoded->automationConfig->rollingRotations[0]->rotationIntervalWeeks);

        // 2. Legacy schema 1.0 archive WITHOUT automation, qualification, is_key_holder, secondary_area_ids decodes cleanly
        $legacyZip = $this->mutateZip($zipBinary, static function (\ZipArchive $zip): void {
            $workspaceRaw = $zip->getFromName('workspace.json');
            self::assertIsString($workspaceRaw);
            /** @var array<string, mixed> $workspace */
            $workspace = json_decode($workspaceRaw, true, 64, \JSON_THROW_ON_ERROR);
            unset($workspace['automation']);
            unset($workspace['staff_members'][0]['qualification']);
            unset($workspace['staff_members'][0]['is_key_holder']);
            unset($workspace['staff_members'][0]['secondary_area_ids']);
            $updatedWorkspaceJson = json_encode($workspace, \JSON_THROW_ON_ERROR);

            $manifestRaw = $zip->getFromName('manifest.json');
            self::assertIsString($manifestRaw);
            /** @var array<string, mixed> $manifest */
            $manifest = json_decode($manifestRaw, true, 16, \JSON_THROW_ON_ERROR);
            $manifest['checksum_sha256'] = hash('sha256', $updatedWorkspaceJson);

            $zip->addFromString('workspace.json', $updatedWorkspaceJson);
            $zip->addFromString('manifest.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
        });

        $decodedLegacy = $this->codec->decode($legacyZip, expectedFacilityId: $facilityId);
        self::assertNull($decodedLegacy->automationConfig);
        self::assertSame(StaffQualification::Fachkraft, $decodedLegacy->staffMembers[0]->qualification);
        self::assertFalse($decodedLegacy->staffMembers[0]->isKeyHolder);
        self::assertSame([], $decodedLegacy->staffMembers[0]->secondaryAreaIds);
    }

    public function testExtendedStaffMasterDataRoundtripAndLegacySchema10BackwardsCompatibility(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000088');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000000881');

        $staff = new StaffMemberRecord(
            id: $staffId,
            displayName: 'Samira Erweiterung',
            personnelNumber: 'PN-88',
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 35.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 2.0,
            overtimeCarryoverMinutes: 30,
            azvDays: 1.0,
            regenerationDays: 2.0,
            sortOrder: 0,
            isActive: true,
            qualification: StaffQualification::Fachkraft,
            shortName: 'S. Erw',
            birthDate: '2009-05-12',
            educationStatus: EducationStatus::Facherzieher,
            educationSpecialization: 'Integration',
            countsAsQualifiedSpecialist: true,
            entryDate: '2027-02-01',
            exitDate: '2027-11-30',
            contractEndDate: '2027-11-30',
            probationEndDate: '2027-07-31',
            additionalLeaveDays: 5.0,
            contractPhases: [
                new ContractPhaseRecord('2027-01-01', '2027-04-30', 35.0, 5),
                new ContractPhaseRecord(
                    validFrom: '2027-05-01',
                    validTo: '2027-12-31',
                    weeklyHours: 32.0,
                    weeklyWorkDays: 5,
                    distributionMode: DailyDistributionMode::CustomFlexiblePool,
                    flexibleDailyHourPool: [6.0, 6.0, 6.0, 6.0, 8.0],
                ),
            ],
            nonFacilityDayRule: new NonFacilityDayRuleRecord(
                mode: NonFacilityDayMode::AutoFromSelection,
                kind: NonFacilityDayKind::ExternalWorkDay,
                label: 'IT-Tag',
                externalWorkHours: 8.0,
                candidateWeekdays: [3, 4, 5],
                daysPerWeek: 1,
            ),
            kitaRoles: [
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, '2028-06-30'),
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Praxisanleiter, null),
                KitaRoleAssignmentRecord::custom('hygienebeauftragter', 'Hygienebeauftragter', '2027-09-15'),
            ],
            inactivePeriods: [
                new InactivePeriodRecord(InactivePeriodType::Mutterschutz, '2027-08-01', '2027-09-30', 'Vertraulich'),
            ],
            qualifications: [
                StaffQualificationAssignmentRecord::fromEducationStatus(EducationStatus::Facherzieher, 'Integration'),
                StaffQualificationAssignmentRecord::fromEducationStatus(EducationStatus::Facherzieher, 'Sprache'),
                new StaffQualificationAssignmentRecord('betriebsrat', 'Betriebsrat', null, false),
            ],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2027,
            facilityName: 'Kita Extended ZIP',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$staff],
            customQualifications: [
                new CustomQualificationDefinition('betriebsrat', 'Betriebsrat', false),
            ],
            customKitaRoles: [
                new CustomKitaRoleDefinition('hygienebeauftragter', 'Hygienebeauftragter'),
            ],
        );

        $zipBinary = $this->codec->encode($snapshot);
        $decoded = $this->codec->decode($zipBinary, expectedFacilityId: $facilityId);

        self::assertCount(1, $decoded->customQualifications);
        self::assertSame('betriebsrat', $decoded->customQualifications[0]->code);
        self::assertFalse($decoded->customQualifications[0]->defaultCountsAsQualifiedSpecialist);
        self::assertCount(1, $decoded->customKitaRoles);
        self::assertSame('Hygienebeauftragter', $decoded->customKitaRoles[0]->name);

        self::assertCount(1, $decoded->staffMembers);
        $restored = $decoded->staffMembers[0];
        self::assertSame('S. Erw', $restored->shortName);
        self::assertSame('2009-05-12', $restored->birthDate);
        self::assertSame(EducationStatus::Facherzieher, $restored->educationStatus);
        self::assertSame('Integration', $restored->educationSpecialization);
        self::assertTrue($restored->countsAsQualifiedSpecialist);
        self::assertSame('2027-02-01', $restored->entryDate);
        self::assertSame('2027-11-30', $restored->exitDate);
        self::assertSame('2027-11-30', $restored->contractEndDate);
        self::assertSame('2027-07-31', $restored->probationEndDate);
        self::assertSame(5.0, $restored->additionalLeaveDays);
        self::assertCount(2, $restored->contractPhases);
        self::assertSame(DailyDistributionMode::CustomFlexiblePool, $restored->contractPhases[1]->distributionMode);
        self::assertSame([6.0, 6.0, 6.0, 6.0, 8.0], $restored->contractPhases[1]->flexibleDailyHourPool);
        self::assertNotNull($restored->nonFacilityDayRule);
        self::assertSame('IT-Tag', $restored->nonFacilityDayRule->label);
        self::assertSame([3, 4, 5], $restored->nonFacilityDayRule->candidateWeekdays);
        self::assertCount(3, $restored->kitaRoles);
        self::assertSame('2028-06-30', $restored->kitaRoles[0]->validUntil);
        self::assertSame('hygienebeauftragter', $restored->kitaRoles[2]->roleCode);
        self::assertSame('Hygienebeauftragter', $restored->kitaRoles[2]->roleLabel);
        self::assertSame('2027-09-15', $restored->kitaRoles[2]->validUntil);
        self::assertCount(3, $restored->qualifications);
        self::assertSame('Facherzieher (Integration)', $restored->qualifications[0]->formattedLabel());
        self::assertSame('Facherzieher (Sprache)', $restored->qualifications[1]->formattedLabel());
        self::assertSame('Betriebsrat', $restored->qualifications[2]->formattedLabel());
        self::assertCount(1, $restored->inactivePeriods);
        self::assertSame(InactivePeriodType::Mutterschutz, $restored->inactivePeriods[0]->type);

        // Strip all new 8A/10A.2 fields to simulate a pure legacy schema 1.0 archive
        $legacyZip = $this->mutateZip($zipBinary, static function (\ZipArchive $zip): void {
            $workspaceRaw = $zip->getFromName('workspace.json');
            self::assertIsString($workspaceRaw);
            /** @var array<string, mixed> $workspace */
            $workspace = json_decode($workspaceRaw, true, 64, \JSON_THROW_ON_ERROR);
            unset($workspace['custom_qualifications'], $workspace['custom_kita_roles']);
            foreach ([
                'short_name', 'birth_date', 'education_status', 'education_specialization',
                'counts_as_qualified_specialist', 'entry_date', 'exit_date', 'contract_end_date',
                'probation_end_date', 'additional_leave_days', 'contract_phases',
                'non_facility_day_rule', 'kita_roles', 'inactive_periods', 'qualifications',
            ] as $key) {
                unset($workspace['staff_members'][0][$key]);
            }
            $updatedWorkspaceJson = json_encode($workspace, \JSON_THROW_ON_ERROR);
            $manifestRaw = $zip->getFromName('manifest.json');
            self::assertIsString($manifestRaw);
            /** @var array<string, mixed> $manifest */
            $manifest = json_decode($manifestRaw, true, 16, \JSON_THROW_ON_ERROR);
            $manifest['checksum_sha256'] = hash('sha256', $updatedWorkspaceJson);
            $zip->addFromString('workspace.json', $updatedWorkspaceJson);
            $zip->addFromString('manifest.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
        });

        $decodedLegacy = $this->codec->decode($legacyZip, expectedFacilityId: $facilityId);
        self::assertSame([], $decodedLegacy->customQualifications);
        self::assertSame([], $decodedLegacy->customKitaRoles);
        $legacyStaff = $decodedLegacy->staffMembers[0];
        self::assertNull($legacyStaff->shortName);
        self::assertNull($legacyStaff->birthDate);
        self::assertSame(0.0, $legacyStaff->additionalLeaveDays);
        self::assertSame([], $legacyStaff->contractPhases);
        self::assertNull($legacyStaff->nonFacilityDayRule);
        self::assertSame([], $legacyStaff->kitaRoles);
        self::assertSame([], $legacyStaff->inactivePeriods);
        self::assertSame([], $legacyStaff->qualifications);
    }

    public function testDayEventTemplatesAndDayEventsRoundtripAndLegacySchema10Compatibility(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000007701');
        $area1 = AreaId::fromString('0195b6a0-0000-7000-8000-000000007711');
        $area2 = AreaId::fromString('0195b6a0-0000-7000-8000-000000007712');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000007721');

        $counter = 0;
        $templates = DayEventTemplateRecord::defaultTemplates(static function () use (&$counter): string {
            ++$counter;

            return sprintf('0195b6a0-0000-7000-8100-0000000000%02d', $counter);
        });

        $event1 = new DayEventRecord(
            id: '0195b6a0-0000-7000-8200-000000000001',
            templateId: $templates[0]->id,
            code: 'springen',
            title: 'Aushelfen / Springen',
            startHour: 10,
            startMinute: 0,
            endHour: 12,
            endMinute: 0,
            countsInGroupCoverage: true,
            targetAreaId: $area2,
            note: 'Spontane Aushilfe',
            privateNote: null,
            enteredByEmployee: true,
            createdByDisplayName: 'MA Test',
        );
        $event2 = new DayEventRecord(
            id: '0195b6a0-0000-7000-8200-000000000002',
            templateId: $templates[3]->id,
            code: 'elterngespraech',
            title: 'Elterngespraech',
            startHour: 14,
            startMinute: 0,
            endHour: 14,
            endMinute: 45,
            countsInGroupCoverage: false,
            targetAreaId: null,
            note: 'Raum 2',
            privateNote: 'Familie K.',
            enteredByEmployee: true,
            createdByDisplayName: 'MA Test',
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita ZIP Events',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($area1, $facilityId, 'Gruppe 1', 1),
                new FacilityAreaSummary($area2, $facilityId, 'Gruppe 2', 2),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'MA Test',
                    personnelNumber: null,
                    areaId: $area1,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 12,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            2 => new DayEntryRecord(
                                dayOfWeek: 2,
                                block1: new ShiftBlockRecord(8, 0, 16, 0),
                                dayEvents: [$event1, $event2],
                            ),
                        ]),
                    ],
                ),
            ],
            automationConfig: AutomationConfigRecord::withDefaultShiftTypes()->withDayEventTemplates($templates),
        );

        $zipBinary = $this->codec->encode($snapshot);
        $decoded = $this->codec->decode($zipBinary, expectedFacilityId: $facilityId);

        self::assertNotNull($decoded->automationConfig);
        self::assertCount(8, $decoded->automationConfig->dayEventTemplates);
        self::assertSame('springen', $decoded->automationConfig->dayEventTemplates[0]->code);
        self::assertTrue($decoded->automationConfig->dayEventTemplates[0]->requiresTargetArea);
        self::assertTrue($decoded->automationConfig->dayEventTemplates[0]->allowEmployeeSelfEntry);

        $decodedEvents = $decoded->weeks[0]->employeeRows[0]->days[2]->dayEvents;
        self::assertCount(2, $decodedEvents);
        self::assertSame('0195b6a0-0000-7000-8200-000000000001', $decodedEvents[0]->id);
        self::assertTrue($decodedEvents[0]->targetAreaId?->equals($area2) ?? false);
        self::assertTrue($decodedEvents[0]->enteredByEmployee);
        self::assertSame('Familie K.', $decodedEvents[1]->privateNote);
        self::assertFalse($decodedEvents[1]->countsInGroupCoverage);

        // Legacy schema 1.0 ZIP lacking day_event_templates and day_events MUST decode cleanly
        $legacyZip = $this->mutateZip($zipBinary, static function (\ZipArchive $zip): void {
            $workspaceRaw = $zip->getFromName('workspace.json');
            self::assertIsString($workspaceRaw);
            /** @var array<string, mixed> $workspace */
            $workspace = json_decode($workspaceRaw, true, 64, \JSON_THROW_ON_ERROR);
            unset($workspace['automation']['day_event_templates']);
            unset($workspace['weeks'][0]['employee_rows'][0]['days']['2']['day_events']);
            $updatedWorkspaceJson = json_encode($workspace, \JSON_THROW_ON_ERROR);
            $manifestRaw = $zip->getFromName('manifest.json');
            self::assertIsString($manifestRaw);
            /** @var array<string, mixed> $manifest */
            $manifest = json_decode($manifestRaw, true, 16, \JSON_THROW_ON_ERROR);
            $manifest['checksum_sha256'] = hash('sha256', $updatedWorkspaceJson);
            $zip->addFromString('workspace.json', $updatedWorkspaceJson);
            $zip->addFromString('manifest.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
        });

        $decodedLegacy = $this->codec->decode($legacyZip, expectedFacilityId: $facilityId);
        self::assertNotNull($decodedLegacy->automationConfig);
        self::assertSame([], $decodedLegacy->automationConfig->dayEventTemplates);
        self::assertCount(8, $decodedLegacy->automationConfig->effectiveDayEventTemplates());
        self::assertSame([], $decodedLegacy->weeks[0]->employeeRows[0]->days[2]->dayEvents);
    }

    public function testAdditionalBlocksAndEmployeeTimesheetNoteRoundtripWithLegacyCompatibility(): void
    {
        $facilityId = FacilityId::fromString('0195b6a0-0000-7000-8000-000000008801');
        $staffId = StaffId::fromString('0195b6a0-0000-7000-8000-000000008811');

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita 10B ZIP',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Testkraft Multi',
                    personnelNumber: null,
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 10,
                    employeeRows: [
                        new EmployeeWeekRecord($staffId, [
                            1 => new DayEntryRecord(
                                dayOfWeek: 1,
                                block1: new ShiftBlockRecord(7, 30, 13, 30),
                                block2: new ShiftBlockRecord(14, 0, 16, 0),
                                additionalBlocks: [new ShiftBlockRecord(16, 15, 17, 30)],
                                actualBlock1: new ShiftBlockRecord(7, 30, 13, 30),
                                actualBlock2: new ShiftBlockRecord(14, 0, 16, 0),
                                actualAdditionalBlocks: [new ShiftBlockRecord(16, 15, 17, 45)],
                                employeeTimesheetNote: 'Dienstberatung bis 17:30 Uhr',
                            ),
                        ]),
                    ],
                ),
            ],
        );

        $zipBinary = $this->codec->encode($snapshot);
        $decoded = $this->codec->decode($zipBinary, expectedFacilityId: $facilityId);

        $day = $decoded->weeks[0]->employeeRows[0]->days[1];
        self::assertCount(1, $day->additionalBlocks);
        self::assertSame(16, $day->additionalBlocks[0]->startHour);
        self::assertSame(15, $day->additionalBlocks[0]->startMinute);
        self::assertSame(17, $day->additionalBlocks[0]->endHour);
        self::assertSame(30, $day->additionalBlocks[0]->endMinute);
        self::assertCount(1, $day->actualAdditionalBlocks);
        self::assertSame(45, $day->actualAdditionalBlocks[0]->endMinute);
        self::assertSame('Dienstberatung bis 17:30 Uhr', $day->employeeTimesheetNote);

        // Strip 10B fields to verify legacy schema 1.0 backwards compatibility
        $legacyZip = $this->mutateZip($zipBinary, static function (\ZipArchive $zip): void {
            $workspaceRaw = $zip->getFromName('workspace.json');
            self::assertIsString($workspaceRaw);
            /** @var array<string, mixed> $workspace */
            $workspace = json_decode($workspaceRaw, true, 64, \JSON_THROW_ON_ERROR);
            unset(
                $workspace['weeks'][0]['employee_rows'][0]['days']['1']['additional_blocks'],
                $workspace['weeks'][0]['employee_rows'][0]['days']['1']['actual_additional_blocks'],
                $workspace['weeks'][0]['employee_rows'][0]['days']['1']['employee_timesheet_note'],
            );
            $updatedWorkspaceJson = json_encode($workspace, \JSON_THROW_ON_ERROR);
            $manifestRaw = $zip->getFromName('manifest.json');
            self::assertIsString($manifestRaw);
            /** @var array<string, mixed> $manifest */
            $manifest = json_decode($manifestRaw, true, 16, \JSON_THROW_ON_ERROR);
            $manifest['checksum_sha256'] = hash('sha256', $updatedWorkspaceJson);
            $zip->addFromString('workspace.json', $updatedWorkspaceJson);
            $zip->addFromString('manifest.json', json_encode($manifest, \JSON_THROW_ON_ERROR));
        });

        $decodedLegacy = $this->codec->decode($legacyZip, expectedFacilityId: $facilityId);
        $legacyDay = $decodedLegacy->weeks[0]->employeeRows[0]->days[1];
        self::assertSame([], $legacyDay->additionalBlocks);
        self::assertSame([], $legacyDay->actualAdditionalBlocks);
        self::assertNull($legacyDay->employeeTimesheetNote);
    }

    private function createMinimalSnapshot(): WorkspaceSnapshot
    {
        return new WorkspaceSnapshot(
            facilityId: FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001'),
            planningYear: 2026,
            facilityName: 'Kita Test',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
        );
    }

    /**
     * @param callable(\ZipArchive): void $mutator
     */
    private function mutateZip(string $zipBinary, callable $mutator): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'dpz_test_');
        self::assertIsString($tmpFile);

        try {
            file_put_contents($tmpFile, $zipBinary);
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($tmpFile) === true);
            $mutator($zip);
            $zip->close();
            $mutated = file_get_contents($tmpFile);
            self::assertIsString($mutated);

            return $mutated;
        } finally {
            @unlink($tmpFile);
        }
    }

    /**
     * @param array<string, string> $entries
     */
    private function buildCustomZip(array $entries): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'dpz_test_');
        self::assertIsString($tmpFile);

        try {
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($tmpFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
            foreach ($entries as $name => $content) {
                $zip->addFromString($name, $content);
            }
            $zip->close();
            $binary = file_get_contents($tmpFile);
            self::assertIsString($binary);

            return $binary;
        } finally {
            @unlink($tmpFile);
        }
    }
}
