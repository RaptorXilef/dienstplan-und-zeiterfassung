<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;

final class TimeTrackingWorkflowTest extends DatabaseWebTestCase
{
    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testDualStorageGuardrailRejectsTimeTrackingInFileZipModeAndAutoDisablesOnSwitch(): void
    {
        $fileZipFacility = $this->createFacility(
            name: 'Kita ZIP-Modus',
            planningYear: 2026,
            storageMode: FacilityStorageMode::FileZip,
        );
        $dbFacility = $this->createFacility(
            name: 'Kita DB-Modus',
            planningYear: 2026,
            storageMode: FacilityStorageMode::Database,
        );

        $admin = $this->createUser(
            email: 'admin-tt-guard@example.test',
            displayName: 'Admin Guard',
            plainPassword: 'Password12345!',
            role: UserRole::Admin,
        );
        $this->loginUserWithMfa($admin);

        // 1. Attempting to enable time tracking on FileZip facility MUST be rejected
        $crawler = $this->client->request('GET', '/facilities/'.$fileZipFacility->getIdString().'/settings');
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('form[action$="/settings"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$fileZipFacility->getIdString().'/settings', [
            '_token' => $csrfToken,
            'name' => $fileZipFacility->getName(),
            'type' => $fileZipFacility->getType()->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
            'time_tracking_enabled' => '1',
            'overtime_calculation_source' => OvertimeCalculationSource::TrackedTime->value,
        ]);
        self::assertResponseRedirects('/facilities/'.$fileZipFacility->getIdString().'/settings');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Datenbank-Modus');

        $this->entityManager->clear();
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $reloadedZip = $facilityRepo->findById($fileZipFacility->getId());
        self::assertNotNull($reloadedZip);
        self::assertFalse($reloadedZip->isTimeTrackingEnabled());

        // 2. Enabling on Database facility succeeds, then switching to FileZip auto-disables & resets overtime source
        $dbCrawler = $this->client->request('GET', '/facilities/'.$dbFacility->getIdString().'/settings');
        self::assertResponseIsSuccessful();
        $dbCsrf = $dbCrawler->filter('form[action$="/settings"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$dbFacility->getIdString().'/settings', [
            '_token' => $dbCsrf,
            'name' => $dbFacility->getName(),
            'type' => $dbFacility->getType()->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
            'time_tracking_enabled' => '1',
            'overtime_calculation_source' => OvertimeCalculationSource::TrackedTime->value,
        ]);
        self::assertResponseRedirects('/facilities/'.$dbFacility->getIdString().'/settings');

        /** @var FacilityRepositoryInterface $freshFacilityRepo */
        $freshFacilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $reloadedDb = $freshFacilityRepo->findById($dbFacility->getId());
        self::assertNotNull($reloadedDb);
        self::assertTrue($reloadedDb->isTimeTrackingEnabled());
        self::assertSame(OvertimeCalculationSource::TrackedTime, $reloadedDb->getOvertimeCalculationSource());

        // Switch Database -> FileZip
        $switchCrawler = $this->client->request('GET', '/facilities/'.$dbFacility->getIdString().'/settings');
        $switchCsrf = $switchCrawler->filter('form[action$="/storage-mode"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$dbFacility->getIdString().'/storage-mode', [
            '_token' => $switchCsrf,
            'storage_mode' => FacilityStorageMode::FileZip->value,
        ]);
        self::assertResponseRedirects('/facilities/'.$dbFacility->getIdString().'/settings');

        /** @var FacilityRepositoryInterface $afterSwitchRepo */
        $afterSwitchRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $afterSwitch = $afterSwitchRepo->findById($dbFacility->getId());
        self::assertNotNull($afterSwitch);
        self::assertSame(FacilityStorageMode::FileZip, $afterSwitch->getStorageMode());
        self::assertFalse($afterSwitch->isTimeTrackingEnabled());
        self::assertSame(OvertimeCalculationSource::Schedule, $afterSwitch->getOvertimeCalculationSource());
    }

    public function testEndToEndPunchClockRetroactiveEditFourEyesAndReportingIntegration(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $testClock */
        $testClock = static::getContainer()->get(MutableClock::class);
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 08:00:00', $utc));

        $facility = $this->createFacility(
            name: 'Kita Stempel-Test',
            planningYear: 2026,
            storageMode: FacilityStorageMode::Database,
        );

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000000aa01');

        // Seed workspace with employee + scheduled shift on 2026-06-15 (KW 25 Monday) and holiday on 2026-06-16 (Tuesday)
        $isoWeek = IsoWeek::fromDate(new \DateTimeImmutable('2026-06-15'));
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0)],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Test Mitarbeiter Eins',
                    personnelNumber: 'PN-100',
                    areaId: $area->getId(),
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
                    weekNumber: $isoWeek->week,
                    facilityDayNotices: [2 => 'Feiertag'],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(
                                    dayOfWeek: 1,
                                    block1: new ShiftBlockRecord(8, 0, 16, 30),
                                ),
                            ],
                        ),
                    ],
                ),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-tt@example.test',
            displayName: 'Leitung Test',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $employee = $this->createUser(
            email: 'ma-tt@example.test',
            displayName: 'Test Mitarbeiter Eins',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        // Step 1: Leitung enables timeTrackingEnabled in settings
        $this->loginUserWithMfa($leitung);
        $settingsCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/settings');
        self::assertResponseIsSuccessful();
        $settingsToken = $settingsCrawler->filter('form[action$="/settings"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/settings', [
            '_token' => $settingsToken,
            'name' => $facility->getName(),
            'type' => $facility->getType()->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
            'time_tracking_enabled' => '1',
            'overtime_calculation_source' => OvertimeCalculationSource::Schedule->value,
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/settings');

        // Step 2: Employee punches CheckIn (08:00) -> StartBreak (12:00) -> EndBreak (12:20) -> CheckOut (16:30)
        // Gross = 510 min, stampedBreak = 20 min, statutoryBreak = 30 min (ArbZG), effectiveBreak = 30 min, net = 480 min
        $this->loginUserWithMfa($employee);
        $dashCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        $punchToken = $dashCrawler->filter('form[action$="/punch"] input[name="_token"]')->first()->attr('value');

        $testClock->setNow(new \DateTimeImmutable('2026-06-15 08:00:00', $utc));
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        $testClock->setNow(new \DateTimeImmutable('2026-06-15 12:00:00', $utc));
        $this->loginUserWithMfa($employee);
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'start_break',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        $testClock->setNow(new \DateTimeImmutable('2026-06-15 12:20:00', $utc));
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'end_break',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        $testClock->setNow(new \DateTimeImmutable('2026-06-15 16:30:00', $utc));
        $this->loginUserWithMfa($employee);
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'check_out',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        $this->entityManager->clear();
        /** @var TimeRecordRepositoryInterface $recordRepo */
        $recordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $record = $recordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-15'));
        self::assertNotNull($record);
        self::assertSame(PunchSessionStatus::CheckedOut, $record->getStatus());
        self::assertSame(510, $record->getGrossMinutes());
        self::assertSame(20, $record->getStampedBreakMinutes());
        self::assertSame(30, $record->getEffectiveBreakMinutes());
        self::assertSame(480, $record->getNetMinutes());
        self::assertFalse($record->wasRetroactivelyEdited());
        self::assertSame(TimeEntryConfirmationStatus::NotModified, $record->getConfirmationStatus());

        // Step 3: Leitung retroactively edits the record (08:00 - 17:30, 30 min break -> gross 570, statutory 45 -> net 525)
        $this->loginUserWithMfa($leitung);
        $testClock->setNow(new \DateTimeImmutable('2026-06-16 09:00:00', $utc));
        $overviewCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06');
        self::assertResponseIsSuccessful();
        $editToken = $overviewCrawler->filter('form[action$="/records/edit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/records/edit', [
            '_token' => $editToken,
            'staff_id' => $staffId->toString(),
            'work_date' => '2026-06-15',
            'block1_start' => '08:00',
            'block1_end' => '17:30',
            'block2_start' => '',
            'block2_end' => '',
            'stamped_break_minutes' => '30',
            'reason' => 'Spaetdienst bis 17:30 laut Dienstbuch nachgetragen',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $editedRecord = $recordRepo->findById($record->getId());
        self::assertNotNull($editedRecord);
        self::assertTrue($editedRecord->wasRetroactivelyEdited());
        self::assertSame(TimeEntryConfirmationStatus::PendingEmployeeConfirmation, $editedRecord->getConfirmationStatus());
        self::assertSame(570, $editedRecord->getGrossMinutes());
        self::assertSame(45, $editedRecord->getEffectiveBreakMinutes());
        self::assertSame(525, $editedRecord->getNetMinutes());

        /** @var TimeRecordRevisionRepositoryInterface $revisionRepo */
        $revisionRepo = static::getContainer()->get(TimeRecordRevisionRepositoryInterface::class);
        $revisions = $revisionRepo->findByTimeRecordIds([$record->getId()])[$record->getId()] ?? [];
        self::assertCount(1, $revisions);
        self::assertSame('Leitung Test', $revisions[0]->getEditedByDisplayName());
        self::assertSame('Spaetdienst bis 17:30 laut Dienstbuch nachgetragen', $revisions[0]->getReason());
        self::assertSame(480, $revisions[0]->getPreviousSnapshotJson()['netMinutes'] ?? null);
        self::assertSame(525, $revisions[0]->getNewSnapshotJson()['netMinutes'] ?? null);

        // Step 4: Verify Leitung CANNOT confirm the edit on behalf of the employee (403!)
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/records/'.$record->getId().'/respond', [
            '_token' => 'any-token',
            'decision' => 'confirm',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Step 5: Switch facility overtimeCalculationSource to TrackedTime and verify Timesheet shows tracked IST + "Korrektur unbestaetigt"
        $settingsCrawler2 = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/settings');
        $settingsToken2 = $settingsCrawler2->filter('form[action$="/settings"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/settings', [
            '_token' => $settingsToken2,
            'name' => $facility->getName(),
            'type' => $facility->getType()->value,
            'planning_year' => '2026',
            'break_calculation_mode' => BreakCalculationSetting::MinuteExact->value,
            'default_view_detail_level' => '3',
            'time_tracking_enabled' => '1',
            'overtime_calculation_source' => OvertimeCalculationSource::TrackedTime->value,
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/settings');

        $timesheetCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/reports/timesheet/'.$staffId->toString().'/2026/6');
        self::assertResponseIsSuccessful();
        $timesheetText = $timesheetCrawler->text();
        self::assertStringContainsString('Gestempelte Ist-Zeiten', $timesheetText);
        self::assertStringContainsString('Korrektur unbestaetigt', $timesheetText);
        self::assertStringContainsString('08:45', $timesheetText); // 525 min = 08:45 tracked IST!
        self::assertStringContainsString('17:30', $timesheetText);

        // Step 6: Employee disputes with comment -> DisputedByEmployee visible in overview
        $this->loginUserWithMfa($employee);
        $testClock->setNow(new \DateTimeImmutable('2026-06-16 10:00:00', $utc));
        $empDash = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Spaetdienst bis 17:30 laut Dienstbuch nachgetragen', $empDash->text());
        $empRespondToken = $empDash->filter('form[action$="/respond"] input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/records/'.$record->getId().'/respond', [
            '_token' => $empRespondToken,
            'decision' => 'dispute',
            'note' => 'Ich habe um 17:15 aufgehoert, nicht um 17:30.',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        $this->entityManager->clear();
        $disputedRecord = $recordRepo->findById($record->getId());
        self::assertNotNull($disputedRecord);
        self::assertSame(TimeEntryConfirmationStatus::DisputedByEmployee, $disputedRecord->getConfirmationStatus());
        self::assertSame('Ich habe um 17:15 aufgehoert, nicht um 17:30.', $disputedRecord->getEmployeeDisputeNote());

        // Step 7: Leitung sees disputed record in overview and submits 2nd correction (08:00 - 17:15, 45 min break -> net 510)
        $this->loginUserWithMfa($leitung);
        $testClock->setNow(new \DateTimeImmutable('2026-06-16 11:00:00', $utc));
        $disputedOverview = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06&status=disputed');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ich habe um 17:15 aufgehoert, nicht um 17:30.', $disputedOverview->text());
        $editToken2 = $disputedOverview->filter('form[action$="/records/edit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/records/edit', [
            '_token' => $editToken2,
            'staff_id' => $staffId->toString(),
            'work_date' => '2026-06-15',
            'block1_start' => '08:00',
            'block1_end' => '17:15',
            'block2_start' => '',
            'block2_end' => '',
            'stamped_break_minutes' => '45',
            'reason' => 'Nach Rueckfrage auf 17:15 korrigiert',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $revisionsAfterSecond = $revisionRepo->findByTimeRecordIds([$record->getId()])[$record->getId()] ?? [];
        self::assertCount(2, $revisionsAfterSecond); // Append-only: 2 immutable revisions exist!
        self::assertSame('Nach Rueckfrage auf 17:15 korrigiert', $revisionsAfterSecond[0]->getReason());
        self::assertSame(TimeRecordRevisionEntity::DECISION_DISPUTED, $revisionsAfterSecond[1]->getEmployeeDecision());

        // Step 8: Employee confirms the 2nd correction -> ConfirmedByEmployee with timestamp
        $this->loginUserWithMfa($employee);
        $testClock->setNow(new \DateTimeImmutable('2026-06-16 12:00:00', $utc));
        $empDash2 = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        $empRespondToken2 = $empDash2->filter('form[action$="/respond"] input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/records/'.$record->getId().'/respond', [
            '_token' => $empRespondToken2,
            'decision' => 'confirm',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        $this->entityManager->clear();
        $confirmedRecord = $recordRepo->findById($record->getId());
        self::assertNotNull($confirmedRecord);
        self::assertSame(TimeEntryConfirmationStatus::ConfirmedByEmployee, $confirmedRecord->getConfirmationStatus());
        self::assertNotNull($confirmedRecord->getConfirmedAt());
        self::assertSame(510, $confirmedRecord->getNetMinutes());

        $finalRevisions = $revisionRepo->findByTimeRecordIds([$record->getId()])[$record->getId()] ?? [];
        self::assertCount(2, $finalRevisions);
        self::assertSame(TimeRecordRevisionEntity::DECISION_CONFIRMED, $finalRevisions[0]->getEmployeeDecision());
    }
}
