<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Notifications\NotificationDispatcherInterface;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\UserRole;
use App\Contracts\ShiftPlanning\ShiftChangeExportProviderInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class SwapsTimeCorrectionAndNotificationsWorkflowTest extends DatabaseWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testTimeCorrectionRelocationLiveDayPreviewAndSecurity(): void
    {
        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-18 09:00:00', $utc));

        $facility = $this->createFacility('Kita Zeitkorrektur 16G', FacilityType::Kita, 2026);
        $this->enableTimeTracking($facility);
        $otherFacility = $this->createFacility('Kita Fremd 16G', FacilityType::Kita, 2026);
        $this->enableTimeTracking($otherFacility);
        $this->entityManager->flush();

        $staffAId = StaffId::fromString('019b1600-0000-7000-8000-000000000001');
        $staffBId = StaffId::fromString('019b1600-0000-7000-8000-000000000002');
        $staffA = $this->makeStaff($staffAId, 'Anna Stempel', 40.0, 0);
        $staffB = $this->makeStaff($staffBId, 'Berta Stempel', 30.0, 1);

        // KW 51 of 2026: Mon 2026-12-14 .. Thu 2026-12-17 (day 4), Fri 2026-12-18 (day 5)
        $publishedRows = [
            new EmployeeWeekRecord($staffAId, [
                3 => new DayEntryRecord(3, new ShiftBlockRecord(8, 0, 16, 30)),
                4 => new DayEntryRecord(4, new ShiftBlockRecord(8, 0, 16, 30)),
                5 => new DayEntryRecord(5, new ShiftBlockRecord(8, 0, 16, 30)),
            ]),
            new EmployeeWeekRecord($staffBId, [
                4 => new DayEntryRecord(4, new ShiftBlockRecord(9, 0, 15, 0)),
            ]),
        ];
        $this->seedWorkspace($facility, [$staffA, $staffB], [
            new WeekScheduleRecord(
                weekNumber: 51,
                employeeRows: $publishedRows,
                publishedAt: new \DateTimeImmutable('2026-12-01 08:00:00', $utc),
                publishedSnapshot: new PublishedWeekSnapshot([], $publishedRows),
            ),
        ]);

        // Seed multi-block checked-out record on 2026-12-17 (OnSite + Remote [HO] + 18 min break)
        $calculator = new TrackedWorkTimeCalculator();
        $dec17Segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 10:37:00', $utc),
                new \DateTimeImmutable('2026-12-17 15:47:00', $utc),
                WorkLocation::OnSite,
            ),
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 18:32:00', $utc),
                new \DateTimeImmutable('2026-12-17 20:00:00', $utc),
                WorkLocation::Remote,
            ),
        ];
        $dec17Breaks = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-17 11:30:00', $utc),
                new \DateTimeImmutable('2026-12-17 11:48:00', $utc),
            ),
        ];
        $dec17State = new PunchState(
            status: PunchSessionStatus::CheckedOut,
            segments: $dec17Segments,
            breaks: $dec17Breaks,
        );
        $dec17Record = new TimeRecordEntity(
            id: '019b1600-0000-7000-8000-000000000101',
            facilityId: $facility->getId(),
            staffId: $staffAId,
            workDate: new \DateTimeImmutable('2026-12-17', $utc),
            now: new \DateTimeImmutable('2026-12-17 20:00:00', $utc),
        );
        $dec17Record->applyPunchTransition(
            newState: $dec17State,
            calculation: $calculator->calculate($dec17Segments, $dec17Breaks, false, BreakCalculationMode::MinuteExact),
            now: new \DateTimeImmutable('2026-12-17 20:00:00', $utc),
            plannedShiftSummary: '08:00-16:30',
        );

        // Seed open past punch on 2026-12-16 (not checked out)
        $dec16Segments = [
            new TimeInterval(
                new \DateTimeImmutable('2026-12-16 10:37:00', $utc),
                null,
                WorkLocation::OnSite,
            ),
        ];
        $dec16State = new PunchState(
            status: PunchSessionStatus::Working,
            segments: $dec16Segments,
            breaks: [],
        );
        $dec16Record = new TimeRecordEntity(
            id: '019b1600-0000-7000-8000-000000000102',
            facilityId: $facility->getId(),
            staffId: $staffAId,
            workDate: new \DateTimeImmutable('2026-12-16', $utc),
            now: new \DateTimeImmutable('2026-12-16 10:37:00', $utc),
        );
        $dec16Record->applyPunchTransition(
            newState: $dec16State,
            calculation: $calculator->calculate($dec16Segments, [], false, BreakCalculationMode::MinuteExact),
            now: new \DateTimeImmutable('2026-12-16 10:37:00', $utc),
        );

        $this->entityManager->persist($dec17Record);
        $this->entityManager->persist($dec16Record);
        $this->entityManager->flush();

        $userA = $this->createUser('anna-tc16g@example.test', 'Anna Stempel', 'Password1234!', UserRole::Mitarbeiter, $facility->getId(), $staffAId);
        $userB = $this->createUser('berta-tc16g@example.test', 'Berta Stempel', 'Password1234!', UserRole::Mitarbeiter, $facility->getId(), $staffBId);
        $unlinkedUser = $this->createUser('unlinked-tc16g@example.test', 'Unlinked User', 'Password1234!', UserRole::Mitarbeiter, $facility->getId());
        $otherTenantUser = $this->createUser('other-tc16g@example.test', 'Other Tenant', 'Password1234!', UserRole::Mitarbeiter, $otherFacility->getId(), $staffAId);
        $leitung = $this->createUser('leitung-tc16g@example.test', 'Leitung 16G', 'Password1234!', UserRole::Leitung, $facility->getId());
        $this->entityManager->flush();

        // 1. Verify /requests Tab 1 no longer renders #time-correction-form
        $this->loginUserWithMfa($userA);
        $requestsCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=requests', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $requestsCrawler->filter('#time-correction-form'));

        // 2. Verify Dashboard, Clock & Timesheet correction links point to /schedule/changes#time-correction-form
        $dashCrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $dashHref = (string) $dashCrawler->filter('[data-open-past-punches-banner] a')->attr('href');
        self::assertStringContainsString('/schedule/changes', $dashHref);
        self::assertStringContainsString('date=2026-12-16', $dashHref);
        self::assertStringContainsString('#time-correction-form', $dashHref);

        $clockCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $clockHref = (string) $clockCrawler->filter('a:contains("Zeitkorrektur beantragen")')->first()->attr('href');
        self::assertStringContainsString('/schedule/changes', $clockHref);
        self::assertStringContainsString('#time-correction-form', $clockHref);

        $tsCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/12', $facility->getIdString(), $staffAId->toString()));
        self::assertResponseIsSuccessful();
        $tsHref = (string) $tsCrawler->filter('a:contains("Korrektur beantragen")')->first()->attr('href');
        self::assertStringContainsString('/schedule/changes', $tsHref);
        self::assertStringContainsString('#time-correction-form', $tsHref);

        // 3. Open /schedule/changes?date=2026-12-17 -> SSR day preview renders blocks ([HO]), break, planned shift & prefill button
        $changesUrl = sprintf('/facilities/%s/schedule/changes?date=2026-12-17', $facility->getIdString());
        $changesCrawler = $this->client->request('GET', $changesUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $changesCrawler->filter('#time-correction-form'));
        self::assertSame('2026-12-17', $changesCrawler->filter('#tc-work-date')->attr('value'));

        $previewText = $changesCrawler->filter('[data-tc-preview-box]')->text();
        self::assertStringContainsString('10:37-15:47', $previewText);
        self::assertStringContainsString('18:32-20:00 [HO]', $previewText);
        self::assertStringContainsString('11:30-11:48', $previewText);
        self::assertStringContainsString('18 min', $previewText);
        self::assertStringContainsString('08:00-16:30', $previewText);
        self::assertCount(1, $changesCrawler->filter('[data-tc-apply-btn]'));

        // 4. JSON day-preview endpoint returns exact structured preview for checked_out, open_punch & no_record
        $previewEndpoint = sprintf('/facilities/%s/schedule/changes/time-correction/day-preview', $facility->getIdString());
        $this->client->request('GET', $previewEndpoint.'?date=2026-12-17');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        /** @var array<string, mixed> $json17 */
        $json17 = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('checked_out', $json17['status']);
        self::assertSame('08:00-16:30', $json17['plannedShiftSummary']);
        self::assertSame(18, $json17['rawStampedBreakMinutes']);
        self::assertIsArray($json17['workBlocks']);
        self::assertCount(2, $json17['workBlocks']);
        self::assertSame('10:37', $json17['workBlocks'][0]['start']);
        self::assertSame('15:47', $json17['workBlocks'][0]['end']);
        self::assertFalse($json17['workBlocks'][0]['isRemote']);
        self::assertSame('18:32', $json17['workBlocks'][1]['start']);
        self::assertSame('20:00', $json17['workBlocks'][1]['end']);
        self::assertTrue($json17['workBlocks'][1]['isRemote']);
        self::assertIsArray($json17['breakIntervals']);
        self::assertCount(1, $json17['breakIntervals']);
        self::assertSame('11:30', $json17['breakIntervals'][0]['start']);
        self::assertSame('11:48', $json17['breakIntervals'][0]['end']);

        $this->client->request('GET', $previewEndpoint.'?date=2026-12-16');
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $json16 */
        $json16 = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('open_punch', $json16['status']);
        self::assertSame('10:37', $json16['openSince']);

        $this->client->request('GET', $previewEndpoint.'?date=2026-12-18');
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $json18 */
        $json18 = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('no_record', $json18['status']);

        $this->client->request('GET', $previewEndpoint.'?date=not-a-date');
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);

        // 5. Submit Time Correction directly from /schedule/changes -> Leitung approves from /schedule/changes
        $tcForm = $changesCrawler->filter('#time-correction-form form')->form([
            'work_date' => '2026-12-16',
            'proposed_start_time' => '10:37',
            'proposed_end_time' => '16:30',
            'proposed_break_minutes' => '30',
            'reason' => 'Ausstempeln nach Spaetdienst vergessen',
        ]);
        $this->client->submit($tcForm);
        self::assertResponseRedirects();
        $afterSubmitCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ausstempeln nach Spaetdienst vergessen', $afterSubmitCrawler->filter('#own-time-corrections')->text());

        /** @var TimeCorrectionRequestRepositoryInterface $tcRepo */
        $tcRepo = static::getContainer()->get(TimeCorrectionRequestRepositoryInterface::class);
        $ownCorrections = $tcRepo->findByFacilityAndStaff($facility->getId(), $staffAId);
        self::assertCount(1, $ownCorrections);
        $tcId = $ownCorrections[0]->getId();

        $this->loginUserWithMfa($leitung);
        $mgmtCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(1, $mgmtCrawler->filter('#management-time-corrections'));
        $approvalsHref = (string) $mgmtCrawler->filter('#management-time-corrections [data-tc-approvals-link]')->attr('href');
        self::assertStringContainsString('tab=approvals', $approvalsHref);

        $approvalsCrawler = $this->client->request('GET', $approvalsHref);
        self::assertResponseIsSuccessful();
        $approveForm = $approvalsCrawler->filter(sprintf('form[action$="/time-correction/%s/decide"]', $tcId))->first()->form();
        $this->client->submit($approveForm);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $approvedTc = $tcRepo->findById($tcId);
        self::assertNotNull($approvedTc);
        self::assertSame(TimeCorrectionRequestStatus::Approved, $approvedTc->getStatus());

        // 6. Security Negative Checks: Employee B cannot read A's preview; unlinked & cross-tenant & Kiosk PIN get 403
        $this->loginUserWithMfa($userB);
        $this->client->request('GET', $previewEndpoint.'?date=2026-12-17&staffId='.$staffAId->toString());
        self::assertResponseIsSuccessful();
        /** @var array<string, mixed> $jsonB */
        $jsonB = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('no_record', $jsonB['status']);
        self::assertSame([], $jsonB['workBlocks']);

        $this->loginUserWithMfa($unlinkedUser);
        $this->client->request('GET', $previewEndpoint.'?date=2026-12-17');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->loginUserWithMfa($otherTenantUser);
        $this->client->request('GET', $previewEndpoint.'?date=2026-12-17');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Kiosk PIN punch-only session MUST receive 403 on day-preview!
        $this->loginAsKioskPinSession($facility->getId(), $userA->getEmail(), 'Password1234!', $userA->getIdString(), '4321');
        $this->client->request('GET', $previewEndpoint.'?date=2026-12-17');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testUnequalHourShiftSwapWithOptionalAdjustmentAndEqualHourVerbatimSwap(): void
    {
        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-03-01 09:00:00', $utc));

        $facility = $this->createFacility('Kita Tausch Stunden 16G', FacilityType::Kita, 2026);
        $this->entityManager->flush();

        $staffAId = StaffId::fromString('019b1600-0000-7000-8000-000000000011');
        $staffBId = StaffId::fromString('019b1600-0000-7000-8000-000000000012');
        $staffA = $this->makeStaff($staffAId, 'Anna Sechsstunden', 30.0, 0);
        $staffB = $this->makeStaff($staffBId, 'Berta Achtstunden', 40.0, 1);

        // KW 10 (2026-03-02 Mon, 2026-03-03 Tue):
        // Mon: A has 07:30-13:30 (6:00 h net), B has 08:00-16:30 (8:00 h net) -> unequal (2:00 h delta!)
        // Tue: A has 08:00-14:00 (6:00 h net), B has 10:00-16:00 (6:00 h net) -> equal (0 delta!)
        $rows = [
            new EmployeeWeekRecord($staffAId, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 13, 30)),
                2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 14, 0)),
            ]),
            new EmployeeWeekRecord($staffBId, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                2 => new DayEntryRecord(2, new ShiftBlockRecord(10, 0, 16, 0)),
            ]),
        ];
        $this->seedWorkspace($facility, [$staffA, $staffB], [
            new WeekScheduleRecord(
                weekNumber: 10,
                employeeRows: $rows,
                publishedAt: new \DateTimeImmutable('2026-02-20 08:00:00', $utc),
                publishedSnapshot: new PublishedWeekSnapshot([], $rows),
            ),
        ]);

        $userA = $this->createUser('anna-swap16g@example.test', 'Anna Sechsstunden', 'Password1234!', UserRole::Mitarbeiter, $facility->getId(), $staffAId);
        $userB = $this->createUser('berta-swap16g@example.test', 'Berta Achtstunden', 'Password1234!', UserRole::Mitarbeiter, $facility->getId(), $staffBId);
        $leitung = $this->createUser('leitung-swap16g@example.test', 'Leitung Swap', 'Password1234!', UserRole::Leitung, $facility->getId());

        $weekUrl = sprintf('/facilities/%s/schedule/2026/10', $facility->getIdString());
        $changesUrl = sprintf('/facilities/%s/schedule/changes', $facility->getIdString());

        // 1. Employee A submits unequal-hours swap (6 h vs. 8 h) with proposed adjusted times:
        //    A -> 08:00-14:00 (6 h), B -> 07:30-16:00 (8 h net)
        $this->loginUserWithMfa($userA);
        $weekCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $weekCrawler->filter('#direct-shift-swap-dialog [data-swap-comparison]'));
        self::assertCount(1, $weekCrawler->filter('#direct-shift-swap-dialog [data-swap-unequal-panel]'));

        $csrfToken = (string) $weekCrawler->filter('[data-direct-swap-form] input[name="_token"]')->attr('value');

        // 1a. Negative validation check: inverted proposed time pair is rejected
        $this->client->request('POST', sprintf('/facilities/%s/schedule/changes/submit', $facility->getIdString()), [
            '_token' => $csrfToken,
            'type' => 'shift_swap',
            'work_date' => '2026-03-02',
            'partner_work_date' => '2026-03-02',
            'initiator_staff_id' => $staffAId->toString(),
            'partner_staff_id' => $staffBId->toString(),
            'initiator_block1_start' => '08:00',
            'initiator_block1_end' => '16:30',
            'partner_block1_start' => '07:30',
            'partner_block1_end' => '13:30',
            'adjust_times_enabled' => '1',
            'proposed_initiator_start_time' => '14:00',
            'proposed_initiator_end_time' => '08:00',
            'proposed_partner_start_time' => '07:30',
            'proposed_partner_end_time' => '16:00',
        ]);
        self::assertResponseRedirects();
        self::assertCount(0, $this->entityManager->getRepository(ShiftChangeProposalEntity::class)->findAll());

        // 1b. Valid adjusted swap submission
        $this->client->request('POST', sprintf('/facilities/%s/schedule/changes/submit', $facility->getIdString()), [
            '_token' => $csrfToken,
            'type' => 'shift_swap',
            'work_date' => '2026-03-02',
            'partner_work_date' => '2026-03-02',
            'initiator_staff_id' => $staffAId->toString(),
            'partner_staff_id' => $staffBId->toString(),
            'initiator_block1_start' => '08:00',
            'initiator_block1_end' => '16:30',
            'partner_block1_start' => '07:30',
            'partner_block1_end' => '13:30',
            'adjust_times_enabled' => '1',
            'proposed_initiator_start_time' => '08:00',
            'proposed_initiator_end_time' => '14:00',
            'proposed_partner_start_time' => '07:30',
            'proposed_partner_end_time' => '16:00',
            'reason' => 'Unterschiedliche Vertragsstunden angepasst',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var list<ShiftChangeProposalEntity> $proposals */
        $proposals = $this->entityManager->getRepository(ShiftChangeProposalEntity::class)->findAll();
        self::assertCount(1, $proposals);
        $adjustedProposal = $proposals[0];
        self::assertTrue($adjustedProposal->hasTimeAdjustmentRequested());
        self::assertSame('08:00', $adjustedProposal->getProposedInitiatorStartTime());
        self::assertSame('14:00', $adjustedProposal->getProposedInitiatorEndTime());
        self::assertSame('07:30', $adjustedProposal->getProposedPartnerStartTime());
        self::assertSame('16:00', $adjustedProposal->getProposedPartnerEndTime());
        self::assertSame(360, $adjustedProposal->getInitiatorOriginalDurationMinutes());
        self::assertSame(480, $adjustedProposal->getPartnerOriginalDurationMinutes());
        self::assertSame(120, $adjustedProposal->getDurationDeltaMinutes());

        // Export provider includes proposed adjusted times & metadata
        /** @var ShiftChangeExportProviderInterface $exportProvider */
        $exportProvider = static::getContainer()->get(ShiftChangeExportProviderInterface::class);
        $exportedSwaps = $exportProvider->exportForFacility($facility->getId());
        self::assertCount(1, $exportedSwaps);
        self::assertTrue($exportedSwaps[0]['time_adjustment_requested']);
        self::assertSame('08:00', $exportedSwaps[0]['proposed_initiator_start_time']);
        self::assertSame('14:00', $exportedSwaps[0]['proposed_initiator_end_time']);
        self::assertSame('07:30', $exportedSwaps[0]['proposed_partner_start_time']);
        self::assertSame('16:00', $exportedSwaps[0]['proposed_partner_end_time']);

        // 2. Leitung sees Zeitanpassung & proposed times in approval queue
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', $changesUrl);
        self::assertResponseIsSuccessful();
        $leitungHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Zeitanpassung', $leitungHtml);
        self::assertStringContainsString('Diff: 2:00 h', $leitungHtml);
        self::assertStringContainsString('08:00-14:00', $leitungHtml);
        self::assertStringContainsString('07:30-16:00', $leitungHtml);

        // 3. Employee B sees notification with "inkl. Zeitanpassung" + partner view + accepts
        $this->loginUserWithMfa($userB);
        $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('inkl. Zeitanpassung', (string) $this->client->getResponse()->getContent());

        $partnerCrawler = $this->client->request('GET', $changesUrl);
        self::assertResponseIsSuccessful();
        $partnerHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Zeitanpassung', $partnerHtml);
        self::assertStringContainsString('08:00-14:00', $partnerHtml);
        self::assertStringContainsString('07:30-16:00', $partnerHtml);

        $this->client->submit($partnerCrawler->selectButton('Tausch zustimmen')->form());
        self::assertResponseRedirects($changesUrl);

        // Verify adjusted shift times applied to BOTH draft AND published snapshot!
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $updatedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($updatedSnapshot);

        $kw10 = null;
        foreach ($updatedSnapshot->weeks as $week) {
            if ($week->weekNumber === 10) {
                $kw10 = $week;
                break;
            }
        }
        self::assertNotNull($kw10);
        self::assertNotNull($kw10->publishedSnapshot);

        foreach ([$kw10->employeeRows, $kw10->publishedSnapshot->employeeRows] as $rowSet) {
            $byId = [];
            foreach ($rowSet as $row) {
                $byId[$row->staffId->toString()] = $row;
            }
            $aBlock = $byId[$staffAId->toString()]->days[1]->block1 ?? null;
            $bBlock = $byId[$staffBId->toString()]->days[1]->block1 ?? null;
            self::assertNotNull($aBlock);
            self::assertSame([8, 0, 14, 0], [$aBlock->startHour, $aBlock->startMinute, $aBlock->endHour, $aBlock->endMinute]);
            self::assertNotNull($bBlock);
            self::assertSame([7, 30, 16, 0], [$bBlock->startHour, $bBlock->startMinute, $bBlock->endHour, $bBlock->endMinute]);
        }

        // 4. Equal-hour 1-click swap on Tuesday (2026-03-03) with null proposed_* times stays verbatim!
        $this->loginUserWithMfa($userA);
        $weekCrawler2 = $this->client->request('GET', $weekUrl);
        $csrfToken2 = (string) $weekCrawler2->filter('[data-direct-swap-form] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/schedule/changes/submit', $facility->getIdString()), [
            '_token' => $csrfToken2,
            'type' => 'shift_swap',
            'work_date' => '2026-03-03',
            'partner_work_date' => '2026-03-03',
            'initiator_staff_id' => $staffAId->toString(),
            'partner_staff_id' => $staffBId->toString(),
            'initiator_block1_start' => '10:00',
            'initiator_block1_end' => '16:00',
            'partner_block1_start' => '08:00',
            'partner_block1_end' => '14:00',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var list<ShiftChangeProposalEntity> $allProposals */
        $allProposals = $this->entityManager->getRepository(ShiftChangeProposalEntity::class)->findBy(
            ['status' => ShiftChangeProposalStatus::PendingPartner],
        );
        self::assertCount(1, $allProposals);
        $equalProposal = $allProposals[0];
        self::assertFalse($equalProposal->hasTimeAdjustmentRequested());
        self::assertNull($equalProposal->getProposedInitiatorStartTime());
        self::assertNull($equalProposal->getProposedPartnerStartTime());
        self::assertSame(0, $equalProposal->getDurationDeltaMinutes());

        $this->loginUserWithMfa($userB);
        $partnerCrawler2 = $this->client->request('GET', $changesUrl);
        $this->client->submit($partnerCrawler2->selectButton('Tausch zustimmen')->form());
        self::assertResponseRedirects($changesUrl);

        $finalSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($finalSnapshot);
        $tueById = [];
        foreach ($finalSnapshot->weeks as $week) {
            if ($week->weekNumber === 10) {
                foreach ($week->employeeRows as $row) {
                    $tueById[$row->staffId->toString()] = $row;
                }
            }
        }
        $aTue = $tueById[$staffAId->toString()]->days[2]->block1 ?? null;
        $bTue = $tueById[$staffBId->toString()]->days[2]->block1 ?? null;
        self::assertNotNull($aTue);
        self::assertSame([10, 0, 16, 0], [$aTue->startHour, $aTue->startMinute, $aTue->endHour, $aTue->endMinute]);
        self::assertNotNull($bTue);
        self::assertSame([8, 0, 14, 0], [$bTue->startHour, $bTue->startMinute, $bTue->endHour, $bTue->endMinute]);
    }

    public function testUpgradedNotificationsInboxReadPersistenceDeleteFlowsAndOwnerIsolation(): void
    {
        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-20 10:00:00', $utc));

        $facility = $this->createFacility('Kita Inbox 16G', FacilityType::Kita, 2026);
        $this->enableTimeTracking($facility);
        $this->entityManager->flush();

        $staffAId = StaffId::fromString('019b1600-0000-7000-8000-000000000021');
        $userA = $this->createUser('anna-inbox16g@example.test', 'Anna Inbox', 'Password1234!', UserRole::Mitarbeiter, $facility->getId(), $staffAId);
        $userB = $this->createUser('berta-inbox16g@example.test', 'Berta Inbox', 'Password1234!', UserRole::Mitarbeiter, $facility->getId());
        $this->entityManager->flush();

        /** @var NotificationDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(NotificationDispatcherInterface::class);
        $dispatcher->dispatch(
            new NotificationDispatchItem($userA->getId(), $facility->getId(), NotificationType::ShiftSwapRequested, 'Meldung Alpha', 'Inhalt Alpha', null),
            new NotificationDispatchItem($userA->getId(), $facility->getId(), NotificationType::ShiftSwapApproved, 'Meldung Beta', 'Inhalt Beta', null),
            new NotificationDispatchItem($userA->getId(), $facility->getId(), NotificationType::TimeCorrectionApproved, 'Meldung Gamma', 'Inhalt Gamma', null),
            new NotificationDispatchItem($userA->getId(), $facility->getId(), NotificationType::AbsenceRequestApproved, 'Meldung Delta', 'Inhalt Delta', null),
            new NotificationDispatchItem($userB->getId(), $facility->getId(), NotificationType::ShiftSwapRequested, 'Meldung Fremd B', 'Inhalt B', null),
        );

        /** @var list<NotificationEntity> $userANotifs */
        $userANotifs = $this->entityManager->getRepository(NotificationEntity::class)->findBy(
            ['recipientUserId' => $userA->getIdString()],
            ['createdAt' => 'ASC'],
        );
        self::assertCount(4, $userANotifs);

        $byTitle = [];
        foreach ($userANotifs as $n) {
            $byTitle[$n->getTitle()] = $n->getId();
        }
        $alphaId = $byTitle['Meldung Alpha'];
        $betaId = $byTitle['Meldung Beta'];
        $gammaId = $byTitle['Meldung Gamma'];
        $deltaId = $byTitle['Meldung Delta'];

        // 1. User A opens /notifications -> sees all 4 unread, badge = 4
        $this->loginUserWithMfa($userA);
        $crawler = $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        self::assertCount(4, $crawler->filter('.notification-item-unread'));
        self::assertCount(0, $crawler->filter('.notification-item-read'));
        self::assertStringContainsString('Benachrichtigungen (4 ungelesen)', (string) $this->client->getResponse()->getContent());

        // 2. Mark Alpha as read -> STAYS visible with .notification-item-read + Gelesen; unread badge drops to 3!
        $readAlphaForm = $crawler->filter(sprintf('form[action="/notifications/%s/read"]', $alphaId))->form();
        $this->client->submit($readAlphaForm);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        self::assertCount(3, $crawler->filter('.notification-item-unread'));
        self::assertCount(1, $crawler->filter('.notification-item-read'));
        $readCardText = $crawler->filter('.notification-item-read')->text();
        self::assertStringContainsString('Meldung Alpha', $readCardText);
        self::assertStringContainsString('Gelesen', $readCardText);
        self::assertCount(0, $crawler->filter(sprintf('form[action="/notifications/%s/read"]', $alphaId)));
        self::assertStringContainsString('Benachrichtigungen (3 ungelesen)', (string) $this->client->getResponse()->getContent());

        // Mark Beta as read too (now Alpha + Beta read; Gamma + Delta unread)
        $readBetaForm = $crawler->filter(sprintf('form[action="/notifications/%s/read"]', $betaId))->form();
        $this->client->submit($readBetaForm);
        $crawler = $this->client->followRedirect();
        self::assertCount(2, $crawler->filter('.notification-item-read'));
        self::assertCount(2, $crawler->filter('.notification-item-unread'));

        // 3. Delete single notification (Gamma)
        $deleteGammaForm = $crawler->filter(sprintf('form[action="/notifications/%s/delete"]', $gammaId))->form();
        $this->client->submit($deleteGammaForm);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Meldung Gamma', (string) $this->client->getResponse()->getContent());
        self::assertCount(3, $crawler->filter('.notification-card'));

        // 4. Bulk delete selected (Alpha + Delta)
        $bulkToken = (string) $crawler->filter('#notifications-bulk-delete-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/notifications/delete-selected', [
            '_token' => $bulkToken,
            'filter' => 'all',
            'ids' => [$alphaId, $deltaId],
        ]);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Meldung Alpha', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Meldung Delta', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('.notification-card'));
        self::assertStringContainsString('Meldung Beta', (string) $this->client->getResponse()->getContent());

        // Dispatch one more unread notification (Epsilon) so we have 1 read (Beta) + 1 unread (Epsilon)
        $dispatcher->dispatch(
            new NotificationDispatchItem($userA->getId(), $facility->getId(), NotificationType::ShiftAdjustmentApproved, 'Meldung Epsilon', 'Inhalt Epsilon', null),
        );
        $crawler = $this->client->request('GET', '/notifications');
        self::assertCount(1, $crawler->filter('.notification-item-read'));
        self::assertCount(1, $crawler->filter('.notification-item-unread'));

        // 5. Delete all read via dialog form -> Beta removed, Epsilon stays!
        $deleteReadForm = $crawler->filter('#notifications-delete-read-dialog form')->form();
        $this->client->submit($deleteReadForm);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Meldung Beta', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Meldung Epsilon', (string) $this->client->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('.notification-item-unread'));
        self::assertCount(0, $crawler->filter('.notification-item-read'));

        // Grab Epsilon ID for cross-user negative tests
        $this->entityManager->clear();
        /** @var NotificationEntity|null $epsilon */
        $epsilon = $this->entityManager->getRepository(NotificationEntity::class)->findOneBy([
            'recipientUserId' => $userA->getIdString(),
        ]);
        self::assertInstanceOf(NotificationEntity::class, $epsilon);
        $epsilonId = $epsilon->getId();

        // 6. Security Negative Tests: User B CANNOT delete User A's notification (single or bulk)!
        $this->loginUserWithMfa($userB);
        $bCrawler = $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();

        $forgedSingleDeleteToken = $this->generateCsrfTokenForSession('notification_delete_'.$epsilonId);
        $this->client->request('POST', sprintf('/notifications/%s/delete', $epsilonId), [
            '_token' => $forgedSingleDeleteToken,
            'filter' => 'all',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $bBulkToken = (string) $bCrawler->filter('#notifications-bulk-delete-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/notifications/delete-selected', [
            '_token' => $bBulkToken,
            'filter' => 'all',
            'ids' => [$epsilonId],
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        self::assertNotNull(
            $this->entityManager->getRepository(NotificationEntity::class)->find($epsilonId),
            'User B must never be able to delete User A notification via single or bulk delete.',
        );

        // 7. Kiosk PIN punch-only session gets 403 on new notification delete endpoints!
        $this->loginAsKioskPinSession($facility->getId(), $userA->getEmail(), 'Password1234!', $userA->getIdString(), '5678');
        $this->client->request('POST', '/notifications/delete-read');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', '/notifications/delete-selected');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', sprintf('/notifications/%s/delete', $epsilonId));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    private function enableTimeTracking(FacilityEntity $facility): void
    {
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            employeesCanViewTeamSchedule: true,
        );
    }

    private function loginAsKioskPinSession(
        FacilityId $facilityId,
        string $email,
        string $plainPassword,
        string $userId,
        string $pin,
    ): void {
        $this->client->restart();
        $kioskUrl = sprintf('/kiosk/%s', $facilityId->toString());
        $crawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $email,
            'password' => $plainPassword,
        ]));
        $setupCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => $pin,
            'pin_confirm' => $pin,
        ]));
        self::assertResponseRedirects();

        // Clear session cookie while preserving kiosk device enrollment cookie
        $kioskCookie = null;
        foreach ($this->client->getCookieJar()->all() as $cookie) {
            if (str_contains($cookie->getName(), 'kiosk')) {
                $kioskCookie = $cookie;
            }
        }
        $this->client->getCookieJar()->clear();
        if ($kioskCookie !== null) {
            $this->client->getCookieJar()->set($kioskCookie);
        }

        $cardCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        $this->client->submit($cardCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $userId,
            'pin' => $pin,
        ]));
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facilityId->toString()));
    }

    private function makeStaff(StaffId $id, string $name, float $weeklyHours, int $sortOrder): StaffMemberRecord
    {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: $weeklyHours,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sortOrder,
            isActive: true,
        );
    }

    /**
     * @param list<StaffMemberRecord>  $staffMembers
     * @param list<WeekScheduleRecord> $weeks
     */
    private function seedWorkspace(FacilityEntity $facility, array $staffMembers, array $weeks): void
    {
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: $facility->getPlanningYear(),
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: $staffMembers,
            weeks: $weeks,
        ));
    }

    private function generateCsrfTokenForSession(string $tokenId): string
    {
        /** @var SessionFactoryInterface $sessionFactory */
        $sessionFactory = static::getContainer()->get('session.factory');
        $session = $sessionFactory->createSession();
        $cookie = $this->client->getCookieJar()->get($session->getName());
        if ($cookie !== null) {
            $session->setId($cookie->getValue());
        }
        $session->start();

        $syntheticRequest = new Request();
        $syntheticRequest->setSession($session);
        /** @var RequestStack $requestStack */
        $requestStack = static::getContainer()->get('request_stack');
        $requestStack->push($syntheticRequest);
        try {
            /** @var CsrfTokenManagerInterface $csrfManager */
            $csrfManager = static::getContainer()->get('security.csrf.token_manager');

            return $csrfManager->getToken($tokenId)->getValue();
        } finally {
            $requestStack->pop();
            $session->save();
        }
    }
}
