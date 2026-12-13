<?php

declare(strict_types=1);

namespace App\Tests\Unit\WorkspaceStorage;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\InvalidWorkspaceArchiveException;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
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
        self::assertSame(FacilityType::Kita, $decoded->facilityType);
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
