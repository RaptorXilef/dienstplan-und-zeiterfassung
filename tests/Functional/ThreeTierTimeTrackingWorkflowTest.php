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
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;

final class ThreeTierTimeTrackingWorkflowTest extends DatabaseWebTestCase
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

    public function testScenarioAScheduleModeActualCorrectionPreservesOriginalPlanInDbAndZipAndUpdatesTimesheet(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $testClock */
        $testClock = static::getContainer()->get(MutableClock::class);
        $testClock->setNow(new \DateTimeImmutable('2026-07-05 10:00:00', $utc));

        $facility = $this->createFacility(
            name: 'Kita Drei-Ebenen Planmodus',
            planningYear: 2026,
            storageMode: FacilityStorageMode::Database,
        );

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000007c01');
        $isoWeek = IsoWeek::fromDate(new \DateTimeImmutable('2026-06-15')); // KW 25 Monday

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
                    displayName: 'Test Kraft Plan',
                    personnelNumber: 'PN-7C1',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 30.0, // 6h00 per day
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
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(
                                    dayOfWeek: 1,
                                    block1: new ShiftBlockRecord(8, 0, 14, 0),
                                ),
                                2 => new DayEntryRecord(
                                    dayOfWeek: 2,
                                    block1: new ShiftBlockRecord(8, 0, 14, 0),
                                ),
                                3 => new DayEntryRecord(
                                    dayOfWeek: 3,
                                    block1: new ShiftBlockRecord(8, 0, 14, 0),
                                ),
                                4 => new DayEntryRecord(
                                    dayOfWeek: 4,
                                    block1: new ShiftBlockRecord(8, 0, 14, 0),
                                ),
                                5 => new DayEntryRecord(
                                    dayOfWeek: 5,
                                    block1: new ShiftBlockRecord(8, 0, 14, 0),
                                ),
                            ],
                        ),
                    ],
                ),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-7ca@example.test',
            displayName: 'Leitung Planmodus',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        // Open week schedule to obtain CSRF token
        $weekUrl = sprintf('/facilities/%s/schedule/2026/%d', $facility->getIdString(), $isoWeek->week);
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $csrfToken = $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        self::assertNotNull($csrfToken);

        // Save actual correction on Monday (08:00-14:30, -30 min break corr -> 390 min = +30m overtime) without changing planned 08:00-14:00
        $savePayload = [
            'selectedAreaId' => null,
            'detailLevel' => 4,
            'rows' => [
                [
                    'staffId' => $staffId->toString(),
                    'weeklyWorkDaysOverride' => null,
                    'extraRowVisible' => false,
                    'days' => [
                        '1' => [
                            'dayOfWeek' => 1,
                            'block1Start' => '08:00',
                            'block1End' => '14:00',
                            'block2Start' => null,
                            'block2End' => null,
                            'dayNote' => null,
                            'manualBreakCorrectionMinutes' => 0,
                            'manualOvertimeCorrectionDecimal' => 0,
                            'manualOvertimeCorrectionMinutes' => 0,
                            'weeklyHoursOverride' => null,
                            'actualBlock1Start' => '08:00',
                            'actualBlock1End' => '14:30',
                            'actualBlock2Start' => null,
                            'actualBlock2End' => null,
                            'actualBreakCorrectionMinutes' => -30,
                            'actualCorrectionReason' => 'Kind verspaetet abgeholt',
                        ],
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '08:00', 'block1End' => '14:00'],
                        '3' => ['dayOfWeek' => 3, 'block1Start' => '08:00', 'block1End' => '14:00'],
                        '4' => ['dayOfWeek' => 4, 'block1Start' => '08:00', 'block1End' => '14:00'],
                        '5' => ['dayOfWeek' => 5, 'block1Start' => '08:00', 'block1End' => '14:00'],
                    ],
                ],
            ],
        ];

        $this->client->request(
            'POST',
            $weekUrl.'/save',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($savePayload, JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $json */
        $json = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($json['ok']);
        $rowDto = $json['schedule']['rows'][0];
        $mondayDto = $rowDto['days']['1'];

        // Tier 1 plan untouched, Tier 2 actual correction active & +30m overtime computed
        self::assertSame('08:00', $mondayDto['block1']['start']);
        self::assertSame('14:00', $mondayDto['block1']['end']);
        self::assertSame('08:00', $mondayDto['actualBlock1']['start']);
        self::assertSame('14:30', $mondayDto['actualBlock1']['end']);
        self::assertSame('Kind verspaetet abgeholt', $mondayDto['actualCorrectionReason']);
        self::assertSame(390, $mondayDto['netMinutes']);
        self::assertSame(30, $rowDto['weeklyDeltaMinutes']);

        // Reload weekly HTML and confirm original shift & "Ist: 08:00-14:30" badge both render
        $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-actual-summary]', 'Ist: 08:00-14:30');

        // Verify Employee Timesheet reflects actual billed 08:00-14:30, +00:30 overtime, and Plan note
        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/6', $facility->getIdString(), $staffId->toString()));
        self::assertResponseIsSuccessful();
        $timesheetHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('14:30', $timesheetHtml);
        self::assertStringContainsString('+00:30', $timesheetHtml);
        self::assertStringContainsString('Plan: 08:00-14:00 (Ist-Korrektur)', $timesheetHtml);
        self::assertStringContainsString('Kind verspaetet abgeholt', $timesheetHtml);

        // Verify FileZip archive codec roundtrip preserves Tier 2 fields AND legacy schema 1.0 JSON decodes cleanly
        $this->entityManager->clear();
        $savedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($savedSnapshot);

        /** @var WorkspaceArchiveCodecInterface $codec */
        $codec = static::getContainer()->get(WorkspaceArchiveCodecInterface::class);
        $zipBinary = $codec->encode($savedSnapshot);
        $decodedSnapshot = $codec->decode($zipBinary, $facility->getId());

        $decodedMonday = $decodedSnapshot->weeks[0]->employeeRows[0]->days[1];
        self::assertNotNull($decodedMonday->block1);
        self::assertSame(14, $decodedMonday->block1->endHour);
        self::assertSame(0, $decodedMonday->block1->endMinute);
        self::assertNotNull($decodedMonday->actualBlock1);
        self::assertSame(14, $decodedMonday->actualBlock1->endHour);
        self::assertSame(30, $decodedMonday->actualBlock1->endMinute);
        self::assertSame(-30, $decodedMonday->actualBreakCorrectionMinutes);
        self::assertSame('Kind verspaetet abgeholt', $decodedMonday->actualCorrectionReason);
        self::assertSame('Leitung Planmodus', $decodedMonday->actualRecordedByDisplayName);

        // Legacy schema 1.0 payload without any actual_* fields must still deserialize cleanly
        $serializer = new WorkspaceSnapshotSerializer();
        $rawArray = $serializer->toArray($savedSnapshot);
        unset(
            $rawArray['weeks'][0]['employee_rows'][0]['days'][1]['actual_block1'],
            $rawArray['weeks'][0]['employee_rows'][0]['days'][1]['actual_block2'],
            $rawArray['weeks'][0]['employee_rows'][0]['days'][1]['actual_break_correction_minutes'],
            $rawArray['weeks'][0]['employee_rows'][0]['days'][1]['actual_correction_reason'],
            $rawArray['weeks'][0]['employee_rows'][0]['days'][1]['actual_recorded_by_display_name'],
        );
        $legacyDecoded = $serializer->fromArray($rawArray);
        $legacyMonday = $legacyDecoded->weeks[0]->employeeRows[0]->days[1];
        self::assertNull($legacyMonday->actualBlock1);
        self::assertSame(14, $legacyMonday->block1?->endHour);
    }

    public function testScenarioBPhysicalPresenceImmutableWhileBilledUsesPlannedTimes(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $testClock */
        $testClock = static::getContainer()->get(MutableClock::class);
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 07:20:00', $utc));

        [$facility, $staffId, $leitung, $employee] = $this->seedTimeTrackingFacility(
            plannedBlock: new ShiftBlockRecord(7, 30, 16, 0),
            weeklyHours: 40.0,
        );

        // Step 1: Employee opens dashboard at 07:20 (planned 07:30) -> Check-In prompt shown
        $this->loginUserWithMfa($employee);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#tt-checkin-choice-dialog');
        self::assertSelectorTextContains('#tt-checkin-choice-dialog', 'Ab 07:30 Uhr (geplanter Beginn)');
        self::assertSelectorTextContains('#tt-checkin-choice-dialog', 'Ab 07:20 Uhr (sofort)');

        $punchToken = $crawler->filter('#tt-checkin-choice-dialog input[name="_token"]')->attr('value');

        // Employee checks in at 07:20 choosing planned start (07:30)
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'check_in',
            'billing_start_choice' => 'planned',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // Break 12:00 - 12:30
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 12:00:00', $utc));
        $this->loginUserWithMfa($employee);
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'start_break',
        ]);
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 12:30:00', $utc));
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'end_break',
        ]);

        // Step 2: At 16:20 (planned 16:00) -> Check-Out prompt shown, employee chooses planned (07:30-16:00)
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 16:20:00', $utc));
        $this->loginUserWithMfa($employee);
        $coCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#tt-checkout-choice-dialog');

        $coToken = $coCrawler->filter('#tt-checkout-choice-dialog input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $coToken,
            'action' => 'check_out',
            'billing_combination' => 'planned:planned',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // Assert DB entity: billed = 07:30-16:00 (net 480m), physical = 07:20-16:20!
        $this->entityManager->clear();
        /** @var TimeRecordRepositoryInterface $recordRepo */
        $recordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $record = $recordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-15', $utc));
        self::assertNotNull($record);

        $billedSegments = $record->getSegments();
        $physicalSegments = $record->getPhysicalSegments();
        self::assertCount(1, $billedSegments);
        self::assertCount(1, $physicalSegments);
        self::assertSame('07:30', $billedSegments[0]->startAt->format('H:i'));
        self::assertSame('16:00', $billedSegments[0]->endAt?->format('H:i'));
        self::assertSame('07:20', $physicalSegments[0]->startAt->format('H:i'));
        self::assertSame('16:20', $physicalSegments[0]->endAt?->format('H:i'));
        self::assertSame(480, $record->getNetMinutes());

        // Leitung overview displays both billed Ist (07:30-16:00) and immutable physical presence (07:20-16:20)
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06');
        self::assertResponseIsSuccessful();
        $overviewHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('07:30-16:00', $overviewHtml);
        self::assertStringContainsString('07:20-16:20', $overviewHtml);

        // Reporting timesheet shows 07:30-16:00 billed AND "Anwesend: 07:20-16:20"
        $testClock->setNow(new \DateTimeImmutable('2026-07-05 10:00:00', $utc));
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/6', $facility->getIdString(), $staffId->toString()));
        self::assertResponseIsSuccessful();
        $timesheetHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Anwesend: 07:20-16:20', $timesheetHtml);
    }

    public function testScenarioCFourOptionCheckoutChoiceSavesMixedCombinationAndReason(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $testClock */
        $testClock = static::getContainer()->get(MutableClock::class);
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 07:50:00', $utc));

        [$facility, $staffId, , $employee] = $this->seedTimeTrackingFacility(
            plannedBlock: new ShiftBlockRecord(8, 0, 14, 0),
            weeklyHours: 30.0,
        );

        $this->loginUserWithMfa($employee);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        $punchToken = $crawler->filter('#tt-checkin-choice-dialog input[name="_token"]')->attr('value');

        // Physical check-in at 07:50
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'check_in',
            'billing_start_choice' => 'physical',
        ]);

        // At 14:20 -> all 4 combinations are rendered
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 14:20:00', $utc));
        $this->loginUserWithMfa($employee);
        $coCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        $dialogText = $coCrawler->filter('#tt-checkout-choice-dialog')->text();
        self::assertStringContainsString('08:00 - 14:00', $dialogText);
        self::assertStringContainsString('07:50 - 14:20', $dialogText);
        self::assertStringContainsString('08:00 - 14:20', $dialogText);
        self::assertStringContainsString('07:50 - 14:00', $dialogText);

        // Select planned start (08:00) + physical end (14:20) with reason
        $coToken = $coCrawler->filter('#tt-checkout-choice-dialog input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $coToken,
            'action' => 'check_out',
            'billing_combination' => 'planned:physical',
            'spontaneous_overtime_reason' => 'Kind verspaetet abgeholt',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        $this->entityManager->clear();
        /** @var TimeRecordRepositoryInterface $recordRepo */
        $recordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $record = $recordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-15', $utc));
        self::assertNotNull($record);

        self::assertSame('08:00', $record->getSegments()[0]->startAt->format('H:i'));
        self::assertSame('14:20', $record->getSegments()[0]->endAt?->format('H:i'));
        self::assertSame('07:50', $record->getPhysicalSegments()[0]->startAt->format('H:i'));
        self::assertSame('14:20', $record->getPhysicalSegments()[0]->endAt?->format('H:i'));
        self::assertSame('Kind verspaetet abgeholt', $record->getSpontaneousOvertimeReason());
    }

    public function testScenarioDSpontaneousOvertimeWithoutBreakShowsWarningAndTriggersManagementAlerts(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $testClock */
        $testClock = static::getContainer()->get(MutableClock::class);
        $testClock->setNow(new \DateTimeImmutable('2026-06-15 08:00:00', $utc));

        [$facility, $staffId, $leitung, $employee] = $this->seedTimeTrackingFacility(
            plannedBlock: new ShiftBlockRecord(8, 0, 14, 0),
            weeklyHours: 30.0,
            breakWarningAlertThresholdCount: 2,
            spontaneousOvertimeAlertThresholdMinutes: 50,
            alertWindowDays: 30,
        );

        $this->loginUserWithMfa($employee);

        // Day 1 (Monday 2026-06-15): 08:00 - 14:30 without break, spontaneous flag + reason
        $crawler1 = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        $token1 = $crawler1->filter('form[action$="/punch"] input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $token1,
            'action' => 'check_in',
        ]);

        $testClock->setNow(new \DateTimeImmutable('2026-06-15 14:30:00', $utc));
        $this->loginUserWithMfa($employee);
        $coCrawler1 = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertSelectorExists('#tt-checkout-choice-dialog input[name="spontaneous_overtime_without_break"]');
        $coToken1 = $coCrawler1->filter('#tt-checkout-choice-dialog input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $coToken1,
            'action' => 'check_out',
            'billing_combination' => 'planned:physical',
            'spontaneous_overtime_without_break' => '1',
            'spontaneous_overtime_reason' => 'Spontane Gruppenvertretung',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');
        $this->client->followRedirect();
        self::assertSelectorExists('[data-statutory-break-warning]');
        self::assertSelectorTextContains('[data-statutory-break-warning]', 'ArbZG/JArbSchG');

        $this->entityManager->clear();
        /** @var TimeRecordRepositoryInterface $recordRepo */
        $recordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $day1Record = $recordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-15', $utc));
        self::assertNotNull($day1Record);
        self::assertSame(390, $day1Record->getNetMinutes());
        self::assertSame(0, $day1Record->getEffectiveBreakMinutes());
        self::assertTrue($day1Record->isStatutoryBreakWarningTriggered());
        self::assertSame(30, $day1Record->getSpontaneousOvertimeMinutes());

        // Day 2 (Tuesday 2026-06-16): 08:00 - 14:30 without break, spontaneous flag + reason -> exceeds both thresholds (2 warnings, 60 min >= 50 min)
        $testClock->setNow(new \DateTimeImmutable('2026-06-16 08:00:00', $utc));
        $this->loginUserWithMfa($employee);
        $crawler2 = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        $token2 = $crawler2->filter('form[action$="/punch"] input[name="_token"]')->first()->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $token2,
            'action' => 'check_in',
        ]);

        $testClock->setNow(new \DateTimeImmutable('2026-06-16 14:30:00', $utc));
        $this->loginUserWithMfa($employee);
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $token2,
            'action' => 'check_out',
            'billing_combination' => 'planned:physical',
            'spontaneous_overtime_without_break' => '1',
            'spontaneous_overtime_reason' => 'Kind verspaetet abgeholt',
        ]);

        // Leitung opens /time-tracking/overview and sees active management alert cards!
        $this->loginUserWithMfa($leitung);
        $overviewCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-management-alerts]');
        self::assertSame(2, $overviewCrawler->filter('[data-management-alert-card]')->count());

        $alertsText = $overviewCrawler->filter('[data-management-alerts]')->text();
        self::assertStringContainsString('Haeufung von Pausen-Hinweisen', $alertsText);
        self::assertStringContainsString('Haeufung spontaner Mehrzeit', $alertsText);
        self::assertStringContainsString('Spontane Gruppenvertretung', $alertsText);
        self::assertStringContainsString('Kind verspaetet abgeholt', $alertsText);
    }

    /**
     * @return array{
     *     FacilityEntity,
     *     StaffId,
     *     UserEntity,
     *     UserEntity
     * }
     */
    private function seedTimeTrackingFacility(
        ShiftBlockRecord $plannedBlock,
        float $weeklyHours,
        int $breakWarningAlertThresholdCount = 3,
        int $spontaneousOvertimeAlertThresholdMinutes = 120,
        int $alertWindowDays = 30,
    ): array {
        $facility = $this->createFacility(
            name: 'Kita Stempeluhr 7C',
            planningYear: 2026,
            storageMode: FacilityStorageMode::Database,
        );

        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 4,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            punchDeviationPromptThresholdMinutes: 5,
            breakGracePeriodMinutes: 10,
            alertWindowDays: $alertWindowDays,
            breakWarningAlertThresholdCount: $breakWarningAlertThresholdCount,
            spontaneousOvertimeAlertThresholdMinutes: $spontaneousOvertimeAlertThresholdMinutes,
        ));

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-000000007c99');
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
                    displayName: 'Test Mitarbeiter 7C',
                    personnelNumber: 'PN-7C9',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: $weeklyHours,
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
                (new WeekScheduleRecord(
                    weekNumber: $isoWeek->week,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId,
                            days: [
                                1 => new DayEntryRecord(dayOfWeek: 1, block1: $plannedBlock),
                                2 => new DayEntryRecord(dayOfWeek: 2, block1: $plannedBlock),
                                3 => new DayEntryRecord(dayOfWeek: 3, block1: $plannedBlock),
                                4 => new DayEntryRecord(dayOfWeek: 4, block1: $plannedBlock),
                                5 => new DayEntryRecord(dayOfWeek: 5, block1: $plannedBlock),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC'))),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-7c-'.bin2hex(random_bytes(3)).'@example.test',
            displayName: 'Leitung 7C',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $employee = $this->createUser(
            email: 'ma-7c-'.bin2hex(random_bytes(3)).'@example.test',
            displayName: 'Test Mitarbeiter 7C',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        return [$facility, $staffId, $leitung, $employee];
    }
}
