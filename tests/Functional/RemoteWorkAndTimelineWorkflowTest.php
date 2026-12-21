<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Application\Port\RemoteWorkRequestRepositoryInterface;
use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Notifications\NotificationType;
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
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\SharedKernel\Domain\FlextimeDayRuleType;
use App\SharedKernel\Domain\FlextimeMode;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Security\FacilityExportMode;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\WorkspaceStorage\Application\Export\FacilityDataExporter;
use App\WorkspaceStorage\Application\Export\FacilityExportRequest;

final class RemoteWorkAndTimelineWorkflowTest extends DatabaseWebTestCase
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

    public function testHybridFlextimeFormPersistsBothFixedAndFlexibleRulesAndRendersHiddenVisibility(): void
    {
        $this->client->disableReboot();

        $facility = $this->createFacility(name: 'Kita Hybrid-Test', planningYear: 2026);
        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Elementar'));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0)],
            staffMembers: [],
            weeks: [],
        ));

        $leitung = $this->createUser(
            email: 'leitung-hybrid@example.test',
            displayName: 'Leitung Hybrid',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        $newCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/staff/new');
        self::assertResponseIsSuccessful();
        $csrfToken = $newCrawler->filter('form input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/staff/new', [
            '_token' => $csrfToken,
            'display_name' => 'Test Hybridkraft',
            'area_id' => $area->getId()->toString(),
            'weekly_work_days' => '5',
            'weekly_hours' => '39.0',
            'annual_leave_days' => '30.0',
            'carryover_leave_days' => '0.0',
            'overtime_carryover_minutes' => '0',
            'azv_days' => '0.0',
            'regeneration_days' => '0.0',
            'is_active' => '1',
            'counts_as_qualified_specialist_present' => '1',
            'counts_as_qualified_specialist' => '1',
            'flextime_mode' => FlextimeMode::HybridFlextime->value,
            'remote_work_allowed' => '1',
            'flextime_rules' => [
                0 => [
                    'id' => 'rule-__INDEX__',
                    'type' => FlextimeDayRuleType::FixedWeekday->value,
                    'label' => 'IT',
                    'fixed_weekday' => '3',
                ],
                1 => [
                    'id' => 'rule-1',
                    'type' => FlextimeDayRuleType::FlexibleChoice->value,
                    'label' => 'Homeoffice',
                    'days_per_week' => '1',
                    'allowed_weekdays' => ['2', '4'],
                ],
            ],
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/staff');

        $reloadedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloadedSnapshot);
        self::assertCount(1, $reloadedSnapshot->staffMembers);
        $savedStaff = $reloadedSnapshot->staffMembers[0];

        self::assertTrue($savedStaff->remoteWorkAllowed);
        self::assertSame(FlextimeMode::HybridFlextime, $savedStaff->flextimeConfig->mode);
        self::assertCount(2, $savedStaff->flextimeConfig->rules);

        $rule0 = $savedStaff->flextimeConfig->rules[0];
        self::assertSame(FlextimeDayRuleType::FixedWeekday, $rule0->type);
        self::assertSame(3, $rule0->fixedWeekday);
        self::assertSame('IT', $rule0->label);
        self::assertStringNotContainsString('__INDEX__', $rule0->id);

        $rule1 = $savedStaff->flextimeConfig->rules[1];
        self::assertSame(FlextimeDayRuleType::FlexibleChoice, $rule1->type);
        self::assertSame(1, $rule1->daysPerWeek);
        self::assertSame([2, 4], $rule1->allowedWeekdays);
        self::assertSame('Homeoffice', $rule1->label);

        $editCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/staff/'.$savedStaff->id->toString().'/edit');
        self::assertResponseIsSuccessful();

        $rows = $editCrawler->filter('[data-flextime-rule-list] [data-flextime-rule-row]');
        self::assertCount(2, $rows);

        // Row 0 is FixedWeekday: fixed fields visible, flexible fields hidden
        self::assertNull($rows->eq(0)->filter('[data-flextime-fixed-fields]')->attr('hidden'));
        self::assertNotNull($rows->eq(0)->filter('[data-flextime-flexible-fields]')->attr('hidden'));

        // Row 1 is FlexibleChoice: fixed fields hidden, flexible fields visible
        self::assertNotNull($rows->eq(1)->filter('[data-flextime-fixed-fields]')->attr('hidden'));
        self::assertNull($rows->eq(1)->filter('[data-flextime-flexible-fields]')->attr('hidden'));
    }

    public function testEndToEndRemoteWorkRequestApprovalStampingTimelineKioskAndExports(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-15 08:00:00', $utc));

        $facility = $this->createFacility(name: 'Kita Remote-Test', planningYear: 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facilityRepo->save($facility);

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Hort'));

        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000000bb01');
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
                    displayName: 'Test Remote Kraft',
                    personnelNumber: 'PN-202',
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
                    remoteWorkAllowed: false,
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
                                    block1: new ShiftBlockRecord(8, 0, 16, 30),
                                ),
                            ],
                        ),
                    ],
                ),
            ],
        ));

        $leitung = $this->createUser(
            email: 'leitung-rw@example.test',
            displayName: 'Leitung Remote',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $employee = $this->createUser(
            email: 'ma-rw@example.test',
            displayName: 'Test Remote Kraft',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        // 1. Unapproved employee cannot punch as remote (fail-closed -> HTTP 403)
        $this->loginUserWithMfa($employee);
        $dashCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Homeoffice / Telearbeit beantragen', (string) $this->client->getResponse()->getContent());

        $punchToken = $dashCrawler->filter('form[action$="/punch"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken,
            'action' => 'check_in',
            'work_location' => 'remote',
        ]);
        self::assertResponseStatusCodeSame(403);

        // 2. Employee submits Homeoffice access request with reason -> stored encrypted (v2:)
        $rwToken = $dashCrawler->filter('form[action$="/requests/remote-work/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/remote-work/submit', [
            '_token' => $rwToken,
            'return_to' => 'time_tracking',
            'reason' => 'Konzeptionsarbeit und Elternbriefe im Homeoffice',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Homeoffice-Freischaltung beantragt (wartet auf Leitung)', (string) $this->client->getResponse()->getContent());

        /** @var list<array{id: string, reason: ?string}> $rawRows */
        $rawRows = $this->entityManager->getConnection()->fetchAllAssociative('SELECT id, reason FROM remote_work_requests');
        self::assertCount(1, $rawRows);
        self::assertNotNull($rawRows[0]['reason']);
        self::assertStringStartsWith('v2:', $rawRows[0]['reason'], 'Expected Phase 14F AES-256-GCM encryption on remote_work_requests.reason');
        $requestId = $rawRows[0]['id'];

        // Verify Leitung received notification
        /** @var NotificationRepositoryInterface $notificationRepo */
        $notificationRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        $leitungNotifications = $notificationRepo->findForUser($leitung->getId(), false, 10);
        self::assertNotEmpty($leitungNotifications);
        self::assertSame(NotificationType::RemoteWorkRequested, $leitungNotifications[0]->getType());

        // 3. Leitung clicks 1-click "Freischalten" on approvals hub
        $this->loginUserWithMfa($leitung);
        $approvalsCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/requests?tab=approvals');
        self::assertResponseIsSuccessful();
        $approveForm = $approvalsCrawler->filter('form[action$="/remote-work/'.$requestId.'/decide"]');
        self::assertCount(1, $approveForm);
        $decideToken = $approveForm->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/requests/remote-work/'.$requestId.'/decide', [
            '_token' => $decideToken,
            'decision' => 'approve',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/requests?tab=approvals');

        /** @var RemoteWorkRequestRepositoryInterface $rwRepo */
        $rwRepo = static::getContainer()->get(RemoteWorkRequestRepositoryInterface::class);
        $approvedRequest = $rwRepo->findById($requestId);
        self::assertNotNull($approvedRequest);
        self::assertSame(RemoteWorkRequestStatus::Approved, $approvedRequest->getStatus());

        $snapshotAfterApprove = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshotAfterApprove);
        self::assertTrue($snapshotAfterApprove->staffMembers[0]->remoteWorkAllowed);

        $empNotifications = $notificationRepo->findForUser($employee->getId(), false, 10);
        self::assertNotEmpty($empNotifications);
        self::assertSame(NotificationType::RemoteWorkApproved, $empNotifications[0]->getType());

        // 4. Approved employee sets personal default to Remote (Kiosk toggle stays OFF)
        $this->loginUserWithMfa($employee);
        $secCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $prefForm = $secCrawler->filter('form[action="/account/security/work-location-preferences"]');
        self::assertCount(1, $prefForm);
        $prefToken = $prefForm->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/account/security/work-location-preferences', [
            '_token' => $prefToken,
            'preferred_work_location' => 'remote',
        ]);
        self::assertResponseRedirects('/account/security');

        // 5. Morning block OnSite (08:00-12:00), afternoon block Remote (13:00-16:00)
        $dashApproved = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        $punchToken2 = $dashApproved->filter('form[action$="/punch"] input[name="_token"]')->attr('value');

        // Check in 08:00 OnSite explicitly
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchToken2,
            'action' => 'check_in',
            'work_location' => 'on_site',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // Check out 12:00 (re-authenticate after >2h SessionIdleTimeout jump)
        $clock->setNow(new \DateTimeImmutable('2026-06-15 12:00:00', $utc));
        $this->loginUserWithMfa($employee);
        $dashBeforeCo1 = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        $punchTokenCo1 = $dashBeforeCo1->filter('form[action$="/punch"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchTokenCo1,
            'action' => 'check_out',
            'billing_start_choice' => 'physical',
            'billing_end_choice' => 'physical',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // Check in 13:00 Remote (personal default = remote when omitted!)
        $clock->setNow(new \DateTimeImmutable('2026-06-15 13:00:00', $utc));
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchTokenCo1,
            'action' => 'check_in',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // Check out 16:00 (re-authenticate after >2h SessionIdleTimeout jump)
        $clock->setNow(new \DateTimeImmutable('2026-06-15 16:00:00', $utc));
        $this->loginUserWithMfa($employee);
        $dashBeforeCo2 = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        $punchTokenCo2 = $dashBeforeCo2->filter('form[action$="/punch"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/punch', [
            '_token' => $punchTokenCo2,
            'action' => 'check_out',
        ]);
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/time-tracking');

        // Verify SVG timeline renders both OnSite and Remote bars with ZERO inline style="..."
        $timelineCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        $timelineHtml = (string) $this->client->getResponse()->getContent();
        self::assertGreaterThan(0, $timelineCrawler->filter('[data-day-timeline] .tl-bar-actual-onsite')->count());
        self::assertGreaterThan(0, $timelineCrawler->filter('[data-day-timeline] .tl-bar-actual-remote')->count());
        self::assertDoesNotMatchRegularExpression('/\bstyle\s*=/i', $timelineHtml, 'Timeline page must contain ZERO inline style attributes.');

        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $todayRec = $timeRecordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, new \DateTimeImmutable('2026-06-15', $utc));
        self::assertNotNull($todayRec);
        $segments = $todayRec->getSegments();
        self::assertCount(2, $segments);
        self::assertSame(WorkLocation::OnSite, $segments[0]->workLocation);
        self::assertSame(WorkLocation::Remote, $segments[1]->workLocation);

        // 6. Kiosk safety: toggle hidden when opt-in is OFF, and remote punch on Kiosk rejected (403)
        $kioskCrawler = $this->client->request('GET', '/kiosk/'.$facility->getIdString().'/punch');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $kioskCrawler->filter('[data-kiosk-work-location-switch]'));
        self::assertGreaterThan(0, $kioskCrawler->filter('[data-day-timeline]')->count());

        $kioskToken = $kioskCrawler->filter('form[action$="/punch"] input[name="_token"]')->attr('value');
        $clock->setNow(new \DateTimeImmutable('2026-06-15 16:30:00', $utc));
        $this->client->request('POST', '/kiosk/'.$facility->getIdString().'/punch', [
            '_token' => $kioskToken,
            'action' => 'check_in',
            'work_location' => 'remote',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Enable Kiosk opt-in and verify Kiosk still preselects Vor Ort
        $secCrawler2 = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $prefToken2 = $secCrawler2->filter('form[action="/account/security/work-location-preferences"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/account/security/work-location-preferences', [
            '_token' => $prefToken2,
            'preferred_work_location' => 'remote',
            'kiosk_allow_remote_toggle' => '1',
        ]);
        self::assertResponseRedirects('/account/security');

        $kioskOptInCrawler = $this->client->request('GET', '/kiosk/'.$facility->getIdString().'/punch');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $kioskOptInCrawler->filter('[data-kiosk-work-location-switch]'));
        self::assertSame(
            'on_site',
            $kioskOptInCrawler->filter('[data-kiosk-work-location-switch] input[type="radio"][checked]')->attr('value'),
            'Kiosk must ALWAYS default safely to on_site even when personal preference is remote.',
        );

        // 7. Monthly Timesheet HTML & PDF contain HO / Homeoffice
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/reports/timesheet/'.$staffId->toString().'/2026/6');
        self::assertResponseIsSuccessful();
        $timesheetHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Homeoffice / Telearbeit', $timesheetHtml);

        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/reports/timesheet/'.$staffId->toString().'/2026/6/pdf');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        // 8. Milestone 14E AES-256 ZIP Export includes work_location, remote_work_allowed & remote_work_requests
        /** @var FacilityDataExporter $exporter */
        $exporter = static::getContainer()->get(FacilityDataExporter::class);
        $exportResult = $exporter->export(
            request: new FacilityExportRequest(
                facilityId: $facility->getId(),
                mode: FacilityExportMode::FullFacility,
                oneTimePassword: 'StrongExportPassword2026!',
                oneTimePasswordConfirmation: 'StrongExportPassword2026!',
            ),
            actor: $leitung,
        );

        $tempZip = tempnam(sys_get_temp_dir(), 'rw_exp_');
        self::assertIsString($tempZip);
        file_put_contents($tempZip, $exportResult->zipBinary);

        $zip = new \ZipArchive();
        self::assertTrue($zip->open($tempZip) === true);
        $zip->setPassword('StrongExportPassword2026!');

        $timeTrackingJson = $zip->getFromName('time_tracking.json');
        self::assertIsString($timeTrackingJson);
        self::assertStringContainsString('"work_location": "remote"', $timeTrackingJson);
        self::assertStringContainsString('"has_remote_work": true', $timeTrackingJson);

        $absenceRequestsJson = $zip->getFromName('absence_requests.json');
        self::assertIsString($absenceRequestsJson);
        self::assertStringContainsString('"remote_work_requests"', $absenceRequestsJson);
        self::assertStringContainsString('Konzeptionsarbeit und Elternbriefe im Homeoffice', $absenceRequestsJson);

        $staffJson = $zip->getFromName('staff.json');
        self::assertIsString($staffJson);
        self::assertStringContainsString('"remote_work_allowed": true', $staffJson);

        $zip->close();
        @unlink($tempZip);
    }
}
