<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\UserMailPreferences;
use App\Contracts\Security\UserRole;
use App\Contracts\TimeTracking\PlannedShiftLookupInterface;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\WeekDraftDiffEvaluator;
use App\ShiftPlanning\Domain\WeekPublicationStatus;
use App\Tests\Support\CapturingMailSender;
use App\Tests\Support\MutableClock;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use Symfony\Component\Uid\Uuid;

final class ScheduleDraftAndReleaseWorkflowTest extends DatabaseWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CapturingMailSender::enable();
    }

    protected function tearDown(): void
    {
        CapturingMailSender::resetAndDisable();

        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testStrictTwoStageDraftToReleaseWorkflowWithVisibilitySeparationAndCellDiffs(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        // KW 20 / 2026 starts Monday 2026-05-11, Tuesday is 2026-05-12
        $clock->setNow(new \DateTimeImmutable('2026-05-11 07:00:00', $utc));

        $carrier = new CarrierEntity(
            id: CarrierId::fromString(Uuid::v7()->toRfc4122()),
            name: 'Traeger Draft Release',
            shortCode: 'tdr',
            loginDomainSuffix: 'de',
        );
        $this->entityManager->persist($carrier);

        $facility = $this->createFacility(
            name: 'Kita Entwurf & Freigabe',
            type: FacilityType::Kita,
            planningYear: 2026,
            storageMode: FacilityStorageMode::Database,
            carrierId: $carrier->getId(),
        );
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Gruppe Mond', 1);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        $this->seedActiveCarrierMailConfig($carrier->getId());

        $staffAId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBId = StaffId::fromString(Uuid::v7()->toRfc4122());

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facility->getId(), 'Gruppe Mond', 1)],
            staffMembers: [
                $this->makeStaff($staffAId, 'Anna Entwurf', 'A.E.', $areaId, 1),
                $this->makeStaff($staffBId, 'Berta Stabil', 'B.S.', $areaId, 2),
            ],
            weeks: [],
        ));

        $planer = $this->createUser('planer.draft@example.org', 'Planer Draft', 'Password12345!', UserRole::Planer, $facility->getId());
        $employeeA = $this->createOptedInEmployee('anna.draft@example.org', 'Anna Entwurf', $facility->getId(), $staffAId);
        $employeeB = $this->createOptedInEmployee('berta.draft@example.org', 'Berta Stabil', $facility->getId(), $staffBId);

        $weekUrl = sprintf('/facilities/%s/schedule/2026/20', $facility->getIdString());
        $saveUrl = sprintf('/facilities/%s/schedule/2026/20/save', $facility->getIdString());
        $areaReportUrl = sprintf('/facilities/%s/reports/areas/2026/20', $facility->getIdString());
        $periodReportUrl = sprintf('/facilities/%s/reports/employee-schedule/%s?from=2026-05-11&to=2026-05-15', $facility->getIdString(), $staffAId->toString());

        // =========================================================================
        // STAGE 1: Planner saves a brand-new week ("Woche speichern") -> DRAFT ONLY
        // =========================================================================
        $this->loginUserWithMfa($planer);
        $plannerCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $csrfToken = (string) $plannerCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        $savePayload1 = json_encode([
            'facilityDayNotices' => [],
            'rows' => [
                [
                    'staffId' => $staffAId->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '07:30', 'block1End' => '14:00'],
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '08:00', 'block1End' => '15:00'],
                    ],
                ],
                [
                    'staffId' => $staffBId->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '09:00', 'block1End' => '16:00'],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->client->request('POST', $saveUrl, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $csrfToken,
        ], $savePayload1);
        self::assertResponseIsSuccessful();
        $saveJson1 = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('draft', $saveJson1['schedule']['publicationStatus']);

        // Reload planner page: status badge is "draft", draft cells have .cell-unpublished-draft!
        $plannerDraftCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('draft', $plannerDraftCrawler->filter('[data-week-publication-badge]')->attr('data-status'));
        self::assertStringContainsString('Entwurf', $plannerDraftCrawler->filter('[data-week-publication-badge]')->text());
        self::assertStringContainsString('Freigeben & Benachrichtigen', $plannerDraftCrawler->text());
        self::assertStringNotContainsString('Fertigstellen & Senden', $plannerDraftCrawler->text());
        self::assertCount(1, $plannerDraftCrawler->filter(sprintf('td.cell-unpublished-draft[data-staff-id="%s"][data-day="1"]', $staffAId->toString())));
        self::assertCount(1, $plannerDraftCrawler->filter(sprintf('td.cell-unpublished-draft[data-staff-id="%s"][data-day="2"]', $staffAId->toString())));
        self::assertCount(0, $plannerDraftCrawler->filter(sprintf('td.cell-unpublished-draft[data-staff-id="%s"][data-day="3"]', $staffAId->toString())));

        // ZERO Bell notifications and ZERO emails sent on save!
        self::assertCount(0, $this->findNotificationsForUser($employeeA->getIdString()));
        self::assertCount(0, $this->findNotificationsForUser($employeeB->getIdString()));
        self::assertCount(0, CapturingMailSender::capturedMessages());

        // Kiosk & PlannedShiftLookup MUST see ZERO draft shifts!
        /** @var PlannedShiftLookupInterface $shiftLookup */
        $shiftLookup = static::getContainer()->get(PlannedShiftLookupInterface::class);
        self::assertNull($shiftLookup->findForEmployeeOnDate($facility->getId(), $staffAId, '2026-05-11'));
        $upcomingBeforePublish = $shiftLookup->findUpcomingScheduleSummary($facility->getId(), $staffAId, '2026-05-11');
        self::assertFalse($upcomingBeforePublish->today->hasWorkShift);
        self::assertSame([], $upcomingBeforePublish->today->timeBlocks);
        self::assertNull($upcomingBeforePublish->nextWorkday);

        // Employee logging into /schedule, /reports/areas, /reports/employee-schedule, /time-tracking sees ZERO draft shifts!
        $this->loginUserWithMfa($employeeA);
        $empScheduleDraft = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Fuer diese Woche wurde noch kein Dienstplan freigegeben.', $empScheduleDraft->text());
        self::assertStringNotContainsString('07:30', $empScheduleDraft->text());
        self::assertStringNotContainsString('08:00', $empScheduleDraft->text());
        self::assertStringNotContainsString('09:00', $empScheduleDraft->text());

        $empClockDraft = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('07:30', $empClockDraft->text());
        self::assertStringNotContainsString('08:00', $empClockDraft->text());

        $empAreaDraft = $this->client->request('GET', $areaReportUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Fuer diese Woche wurde noch kein Dienstplan freigegeben.', $empAreaDraft->text());
        self::assertStringNotContainsString('07:30', $empAreaDraft->text());

        $empPeriodDraft = $this->client->request('GET', $periodReportUrl);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('07:30', $empPeriodDraft->text());
        self::assertStringNotContainsString('08:00', $empPeriodDraft->text());

        // =========================================================================
        // STAGE 2: Planner clicks "Freigeben & Benachrichtigen" -> PUBLISHED
        // =========================================================================
        $this->loginUserWithMfa($planer);
        $plannerBeforePublish = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $publishForm = $plannerBeforePublish->selectButton('Jetzt freigeben & benachrichtigen')->form([
            'publish_note' => 'KW 20 ist jetzt freigegeben.',
        ]);
        $this->client->submit($publishForm);
        self::assertResponseRedirects();

        $afterPublishCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('published', $afterPublishCrawler->filter('[data-week-publication-badge]')->attr('data-status'));
        self::assertStringContainsString('Freigegeben', $afterPublishCrawler->filter('[data-week-publication-badge]')->text());
        self::assertCount(0, $afterPublishCrawler->filter('td.cell-unpublished-draft'));
        self::assertCount(0, $afterPublishCrawler->filter('td.cell-unpublished-change'));

        // Both active opted-in employees received Bell notification + 1-to-1 email!
        $aNotifs1 = $this->findNotificationsForUser($employeeA->getIdString());
        $bNotifs1 = $this->findNotificationsForUser($employeeB->getIdString());
        self::assertCount(1, $aNotifs1);
        self::assertCount(1, $bNotifs1);
        self::assertSame(NotificationType::SchedulePublished, $aNotifs1[0]->getType());
        self::assertStringContainsString('Dienstplan KW 20/2026 freigegeben', $aNotifs1[0]->getTitle());

        $emailsAfterPublish1 = CapturingMailSender::capturedMessages();
        self::assertCount(2, $emailsAfterPublish1);

        // Kiosk & Employee now IMMEDIATELY see the published shifts!
        /** @var PlannedShiftLookupInterface $shiftLookupAfterPublish */
        $shiftLookupAfterPublish = static::getContainer()->get(PlannedShiftLookupInterface::class);
        $plannedMon = $shiftLookupAfterPublish->findForEmployeeOnDate($facility->getId(), $staffAId, '2026-05-11');
        self::assertNotNull($plannedMon);
        self::assertSame('07:30-14:00', $plannedMon->formatSummary());
        $upcomingAfterPublish = $shiftLookupAfterPublish->findUpcomingScheduleSummary($facility->getId(), $staffAId, '2026-05-11');
        self::assertTrue($upcomingAfterPublish->today->hasWorkShift);
        self::assertSame(['07:30 - 14:00'], $upcomingAfterPublish->today->timeBlocks);
        self::assertNotNull($upcomingAfterPublish->nextWorkday);
        self::assertSame(['08:00 - 15:00'], $upcomingAfterPublish->nextWorkday->timeBlocks);

        $this->loginUserWithMfa($employeeA);
        $empSchedulePub = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Fuer diese Woche wurde noch kein Dienstplan freigegeben.', $empSchedulePub->text());
        self::assertStringContainsString('07:30 - 14:00', $empSchedulePub->text());
        self::assertStringContainsString('08:00 - 15:00', $empSchedulePub->text());

        $empPeriodPub = $this->client->request('GET', $periodReportUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('07:30 - 14:00', $empPeriodPub->text());

        // =========================================================================
        // STAGE 3: No-Op Guard (re-submitting publish with 0 changes sends NOTHING!)
        // =========================================================================
        CapturingMailSender::clearCaptured();
        $this->loginUserWithMfa($planer);
        $plannerPublishedCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $this->client->submit($plannerPublishedCrawler->selectButton('Jetzt freigeben & benachrichtigen')->form());
        self::assertResponseRedirects();
        $afterNoOpCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('bereits freigegeben', $afterNoOpCrawler->text());
        self::assertCount(1, $this->findNotificationsForUser($employeeA->getIdString()));
        self::assertCount(1, $this->findNotificationsForUser($employeeB->getIdString()));
        self::assertCount(0, CapturingMailSender::capturedMessages());

        // =========================================================================
        // STAGE 4: Planner modifies Anna's Tuesday shift and clicks "Woche speichern"
        //          -> ModifiedAfterPublish, ONLY Tuesday highlighted, 0 notifs/emails,
        //             Employee & Kiosk STILL see OLD Tuesday (08:00-15:00)!
        // =========================================================================
        $csrfToken2 = (string) $afterNoOpCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        $savePayload2 = json_encode([
            'facilityDayNotices' => [],
            'rows' => [
                [
                    'staffId' => $staffAId->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '07:30', 'block1End' => '14:00'],
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '10:00', 'block1End' => '17:00'],
                    ],
                ],
                [
                    'staffId' => $staffBId->toString(),
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '09:00', 'block1End' => '16:00'],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->client->request('POST', $saveUrl, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CSRF_TOKEN' => $csrfToken2,
        ], $savePayload2);
        self::assertResponseIsSuccessful();
        $saveJson2 = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('modified_after_publish', $saveJson2['schedule']['publicationStatus']);

        $plannerModCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('modified_after_publish', $plannerModCrawler->filter('[data-week-publication-badge]')->attr('data-status'));
        self::assertCount(0, $plannerModCrawler->filter(sprintf('td.cell-unpublished-change[data-staff-id="%s"][data-day="1"]', $staffAId->toString())));
        self::assertCount(1, $plannerModCrawler->filter(sprintf('td.cell-unpublished-change[data-staff-id="%s"][data-day="2"]', $staffAId->toString())));
        self::assertCount(0, $plannerModCrawler->filter(sprintf('td.cell-unpublished-change[data-staff-id="%s"][data-day="1"]', $staffBId->toString())));

        // Still ZERO new notifications or emails on save!
        self::assertCount(1, $this->findNotificationsForUser($employeeA->getIdString()));
        self::assertCount(1, $this->findNotificationsForUser($employeeB->getIdString()));
        self::assertCount(0, CapturingMailSender::capturedMessages());

        // Kiosk & Employee STILL see the OLD published Tuesday shift (08:00 - 15:00), NOT 10:00 - 17:00!
        $plannedTueBeforeRelease = $shiftLookup->findForEmployeeOnDate($facility->getId(), $staffAId, '2026-05-12');
        self::assertNotNull($plannedTueBeforeRelease);
        self::assertSame('08:00-15:00', $plannedTueBeforeRelease->formatSummary());

        $this->loginUserWithMfa($employeeA);
        $empScheduleDuringEdit = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('08:00 - 15:00', $empScheduleDuringEdit->text());
        self::assertStringNotContainsString('10:00 - 17:00', $empScheduleDuringEdit->text());

        // =========================================================================
        // STAGE 5: Planner clicks "Freigeben & Benachrichtigen" again -> RE-PUBLISH
        //          -> Status flips back to Published, ONLY Anna gets change notif + email,
        //             Employee & Kiosk now see updated Tuesday (10:00 - 17:00)!
        // =========================================================================
        $this->loginUserWithMfa($planer);
        $plannerBeforeRepublish = $this->client->request('GET', $weekUrl);
        $this->client->submit($plannerBeforeRepublish->selectButton('Jetzt freigeben & benachrichtigen')->form());
        self::assertResponseRedirects();
        $afterRepublishCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame('published', $afterRepublishCrawler->filter('[data-week-publication-badge]')->attr('data-status'));
        self::assertCount(0, $afterRepublishCrawler->filter('td.cell-unpublished-change'));

        // Anna received diff-aware OwnScheduleChanged Bell + Email; untouched Berta received ZERO new notifications/emails!
        $aNotifs2 = $this->findNotificationsForUser($employeeA->getIdString());
        $bNotifs2 = $this->findNotificationsForUser($employeeB->getIdString());
        self::assertCount(2, $aNotifs2);
        self::assertCount(1, $bNotifs2);
        self::assertSame(NotificationType::OwnScheduleChanged, $aNotifs2[1]->getType());
        self::assertStringContainsString('Di: 08:00-15:00 -> 10:00-17:00', $aNotifs2[1]->getBody());

        $republishEmails = CapturingMailSender::capturedMessages();
        self::assertCount(1, $republishEmails);
        self::assertSame('anna.draft@example.org', $republishEmails[0]->toEmail);
        self::assertStringContainsString('Di: 08:00-15:00 -> 10:00-17:00', $republishEmails[0]->textBody);

        // Kiosk & Employee now see updated Tuesday (10:00 - 17:00)!
        $plannedTueAfterRelease = $shiftLookup->findForEmployeeOnDate($facility->getId(), $staffAId, '2026-05-12');
        self::assertNotNull($plannedTueAfterRelease);
        self::assertSame('10:00-17:00', $plannedTueAfterRelease->formatSummary());

        $this->loginUserWithMfa($employeeA);
        $empScheduleAfterRepublish = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('10:00 - 17:00', $empScheduleAfterRepublish->text());
    }

    public function testFileZipRoundtripPreservesPublicationStateAndImportsLegacyZipAsPublished(): void
    {
        /** @var WorkspaceArchiveCodecInterface $codec */
        $codec = static::getContainer()->get(WorkspaceArchiveCodecInterface::class);
        /** @var WorkspaceSnapshotSerializer $serializer */
        $serializer = static::getContainer()->get(WorkspaceSnapshotSerializer::class);
        $evaluator = new WeekDraftDiffEvaluator();

        $facilityId = FacilityId::fromString(Uuid::v7()->toRfc4122());
        $staffId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $publishedAt = new \DateTimeImmutable('2026-06-01 09:30:00', new \DateTimeZone('UTC'));

        // Week 1: Draft (never published)
        $weekDraft = new WeekScheduleRecord(
            weekNumber: 1,
            employeeRows: [new EmployeeWeekRecord($staffId, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0))])],
        );

        // Week 2: Published (matching snapshot)
        $weekPublished = (new WeekScheduleRecord(
            weekNumber: 2,
            employeeRows: [new EmployeeWeekRecord($staffId, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0))])],
        ))->markPublished($publishedAt, 'user-publisher-1');

        // Week 3: ModifiedAfterPublish (draft differs from publishedSnapshot)
        $weekModified = (new WeekScheduleRecord(
            weekNumber: 3,
            employeeRows: [new EmployeeWeekRecord($staffId, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0))])],
        ))->markPublished($publishedAt, 'user-publisher-1')->withDraftContent(
            facilityDayNotices: [],
            employeeRows: [new EmployeeWeekRecord($staffId, [1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 15, 0))])],
        );

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: 2026,
            facilityName: 'Kita ZIP Roundtrip',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [$this->makeStaff($staffId, 'Anna Zip', 'A.Z.', null, 1)],
            weeks: [$weekDraft, $weekPublished, $weekModified],
        );

        $zipBinary = $codec->encode($snapshot);
        $decoded = $codec->decode($zipBinary, $facilityId);

        self::assertCount(3, $decoded->weeks);
        self::assertSame(WeekPublicationStatus::Draft, $evaluator->evaluate($decoded->weeks[0])->status);
        self::assertFalse($decoded->weeks[0]->isPublished());

        self::assertSame(WeekPublicationStatus::Published, $evaluator->evaluate($decoded->weeks[1])->status);
        self::assertTrue($decoded->weeks[1]->isPublished());
        self::assertSame('user-publisher-1', $decoded->weeks[1]->publishedByUserId);
        self::assertSame('2026-06-01T09:30:00+00:00', $decoded->weeks[1]->publishedAt?->format(\DateTimeInterface::ATOM));

        $modDiff = $evaluator->evaluate($decoded->weeks[2]);
        self::assertSame(WeekPublicationStatus::ModifiedAfterPublish, $modDiff->status);
        self::assertSame(1, $modDiff->changedCellCount());
        self::assertSame(8, $decoded->weeks[2]->publishedSnapshot?->employeeRows[0]->days[1]->block1?->startHour);
        self::assertSame(9, $decoded->weeks[2]->employeeRows[0]->days[1]->block1?->startHour);

        // Legacy archive compatibility: strip published_at / published_by_user_id / published_snapshot from serialized payload
        $legacyArray = $serializer->toArray($snapshot);
        unset(
            $legacyArray['weeks'][0]['published_at'],
            $legacyArray['weeks'][0]['published_by_user_id'],
            $legacyArray['weeks'][0]['published_snapshot'],
        );
        $decodedLegacy = $serializer->fromArray($legacyArray);
        self::assertTrue($decodedLegacy->weeks[0]->isPublished());
        self::assertSame(WeekPublicationStatus::Published, $evaluator->evaluate($decodedLegacy->weeks[0])->status);
    }

    private function createOptedInEmployee(
        string $email,
        string $displayName,
        FacilityId $facilityId,
        StaffId $staffId,
    ): UserEntity {
        $user = $this->createUser(
            email: $email,
            displayName: $displayName,
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityId,
            linkedStaffId: $staffId,
        );

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managed = $userRepo->findById($user->getId());
        self::assertNotNull($managed);
        $managed->setMailPreferences(new UserMailPreferences(
            receiveNotificationEmails: true,
            receiveRequestDecisionEmails: true,
            receiveOwnScheduleChangeEmails: true,
            receiveSchedulePublishEmail: true,
        ));
        $userRepo->save($managed);

        return $managed;
    }

    private function seedActiveCarrierMailConfig(CarrierId $carrierId): void
    {
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);

        $entity = new MailConfigurationEntity(
            id: Uuid::v7()->toRfc4122(),
            scopeType: MailScopeType::Carrier,
            scopeTargetId: $carrierId->toString(),
            isActive: true,
            globalFallbackAllowed: true,
            driver: MailDriverType::Smtp,
            fromEmail: 'noreply@example.org',
            fromName: 'Dienstplan Test',
            replyToEmail: null,
            settings: new MailTransportSettings(
                smtpHost: 'smtp.example.org',
                smtpPort: 587,
                smtpEncryption: MailTransportSettings::ENCRYPTION_TLS,
                smtpUsername: 'noreply@example.org',
            ),
            encryptedSecretsJson: $codec->encrypt(new MailSecretCredentials(smtpPassword: 'secret-pass')),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: true,
                passwordReset: false,
            ),
            updatedByDisplayName: 'Test Seed',
            now: new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')),
        );

        $repo->save($entity);
    }

    private function makeStaff(
        StaffId $id,
        string $displayName,
        string $shortName,
        ?AreaId $areaId,
        int $sortOrder,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $id,
            displayName: $displayName,
            personnelNumber: null,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            sortOrder: $sortOrder,
            isActive: true,
            shortName: $shortName,
        );
    }

    /**
     * @return list<NotificationEntity>
     */
    private function findNotificationsForUser(string $userId): array
    {
        $this->entityManager->clear();

        /** @var list<NotificationEntity> $result */
        $result = $this->entityManager
            ->getRepository(NotificationEntity::class)
            ->findBy(['recipientUserId' => $userId], ['createdAt' => 'ASC']);

        return $result;
    }
}
