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
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\CapturingMailSender;
use App\Tests\Support\MutableClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

final class ScheduleReleaseCalendarAndBulkPublishWorkflowTest extends DatabaseWebTestCase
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

    public function testReleaseCalendarOverviewToolbarReorganizationLegendsAndBundledBulkPublish(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-05 08:00:00', $utc));

        $carrier = new CarrierEntity(
            id: CarrierId::fromString(Uuid::v7()->toRfc4122()),
            name: 'Traeger Release Calendar',
            shortCode: 'trc',
            loginDomainSuffix: 'de',
        );
        $this->entityManager->persist($carrier);

        $facility = $this->createFacility(
            name: 'Kita Freigabe Kalender',
            type: FacilityType::Kita,
            planningYear: 2027,
            storageMode: FacilityStorageMode::Database,
            carrierId: $carrier->getId(),
        );
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Gruppe Sonne', 1);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2027,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        $facility->setSchedulePublishEmailScopeOverride(SchedulePublishEmailScope::OwnArea);
        $this->entityManager->flush();

        $this->seedActiveCarrierMailConfig($carrier->getId());

        $staffAnnaId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBertaId = StaffId::fromString(Uuid::v7()->toRfc4122());

        $publishedAt = new \DateTimeImmutable('2027-01-02 10:00:00', $utc);

        // KW 01: Published (working draft matches published snapshot)
        $kw01 = (new WeekScheduleRecord(
            weekNumber: 1,
            employeeRows: [
                new EmployeeWeekRecord($staffAnnaId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 15, 0)),
                ]),
                new EmployeeWeekRecord($staffBertaId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 16, 0)),
                ]),
            ],
        ))->markPublished($publishedAt, 'seed-user');

        // KW 02: Draft (planned, never published)
        $kw02 = new WeekScheduleRecord(
            weekNumber: 2,
            facilityDayNotices: [2 => 'Teamtag'],
            employeeRows: [
                new EmployeeWeekRecord($staffAnnaId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 14, 0)),
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 15, 0)),
                ]),
                new EmployeeWeekRecord($staffBertaId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 16, 0)),
                ]),
            ],
        );

        // KW 03: ModifiedAfterPublish (previously published, now modified with a changed shift + sensitive absence)
        $kw03Published = (new WeekScheduleRecord(
            weekNumber: 3,
            employeeRows: [
                new EmployeeWeekRecord($staffAnnaId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 15, 0)),
                ]),
                new EmployeeWeekRecord($staffBertaId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 15, 0)),
                ]),
            ],
        ))->markPublished($publishedAt, 'seed-user');

        $kw03Modified = $kw03Published->withDraftContent(
            facilityDayNotices: [],
            employeeRows: [
                new EmployeeWeekRecord($staffAnnaId, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 0, 14, 30)),
                ]),
                new EmployeeWeekRecord($staffBertaId, [
                    1 => new DayEntryRecord(1, null, dayNote: 'Kind krank'),
                ]),
            ],
        );

        // KW 04: Empty (omitted)

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($areaId, $facility->getId(), 'Gruppe Sonne', 1)],
            staffMembers: [
                $this->makeStaff($staffAnnaId, 'Anna Kalender', 'A.K.', $areaId, 1),
                $this->makeStaff($staffBertaId, 'Berta Maskiert', 'B.M.', $areaId, 2),
            ],
            weeks: [$kw01, $kw02, $kw03Modified],
        ));

        $planer = $this->createUser('planer.release@example.org', 'Planer Release', 'Password12345!', UserRole::Planer, $facility->getId());
        $annaUser = $this->createOptedInEmployee('anna.bulk@example.org', 'Anna Kalender', $facility->getId(), $staffAnnaId);
        $bertaUser = $this->createOptedInEmployee('berta.bulk@example.org', 'Berta Maskiert', $facility->getId(), $staffBertaId);

        $releasesUrl = sprintf('/facilities/%s/schedule/releases?year=2027', $facility->getIdString());
        $bulkPublishUrl = sprintf('/facilities/%s/schedule/releases/publish', $facility->getIdString());

        // 1. Mitarbeiter MUST receive 403 Forbidden on both GET /schedule/releases and POST /schedule/releases/publish
        $this->loginUserWithMfa($annaUser);
        $this->client->request('GET', $releasesUrl);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', $bulkPublishUrl, [
            '_token' => 'invalid',
            'year' => '2027',
            'weeks' => ['2027-W02'],
        ]);
        self::assertResponseStatusCodeSame(403);

        // Before bulk publish, Mitarbeiter cannot see unpublished KW 02 and Kiosk sees no shift on KW 02 Monday
        $kw02Url = sprintf('/facilities/%s/schedule/2027/2', $facility->getIdString());
        $empKw02Crawler = $this->client->request('GET', $kw02Url);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $empKw02Crawler->filter('[data-unpublished-week-notice]'));
        self::assertStringNotContainsString('Freigabe-Uebersicht', $empKw02Crawler->filter('.facility-subnav')->text());

        /** @var PlannedShiftLookupInterface $kioskLookup */
        $kioskLookup = static::getContainer()->get(PlannedShiftLookupInterface::class);
        $kw02MondayIso = (new IsoWeek(2027, 2))->monday()->format('Y-m-d');
        $kw03MondayIso = (new IsoWeek(2027, 3))->monday()->format('Y-m-d');
        self::assertNull($kioskLookup->findForEmployeeOnDate($facility->getId(), $staffAnnaId, $kw02MondayIso));

        // 2. Planer opens Release Calendar Overview -> sees all 4 status classes, edit pencils, checkboxes & legend
        $this->loginUserWithMfa($planer);
        $releasesCrawler = $this->client->request('GET', $releasesUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Freigabe-Uebersicht', $releasesCrawler->filter('.facility-subnav')->text());

        // Verify all 4 week status cards accurately
        $kw01Card = $releasesCrawler->filter('[data-week-key="2027-W01"]');
        $kw02Card = $releasesCrawler->filter('[data-week-key="2027-W02"]');
        $kw03Card = $releasesCrawler->filter('[data-week-key="2027-W03"]');
        $kw04Card = $releasesCrawler->filter('[data-week-key="2027-W04"]');

        self::assertCount(1, $kw01Card);
        self::assertCount(1, $kw02Card);
        self::assertCount(1, $kw03Card);
        self::assertCount(1, $kw04Card);

        self::assertStringContainsString('release-week-status-published', (string) $kw01Card->attr('class'));
        self::assertStringContainsString('Freigegeben', $kw01Card->text());
        self::assertCount(0, $kw01Card->filter('input[type="checkbox"]'));

        self::assertStringContainsString('release-week-status-draft', (string) $kw02Card->attr('class'));
        self::assertStringContainsString('Entwurf - noch nicht freigegeben', $kw02Card->text());
        self::assertCount(1, $kw02Card->filter('input[name="weeks[]"][value="2027-W02"]'));

        self::assertStringContainsString('release-week-status-modified_after_publish', (string) $kw03Card->attr('class'));
        self::assertStringContainsString('Geaendert - Aenderungen nicht freigegeben', $kw03Card->text());
        self::assertStringContainsString('2 Aenderungen', $kw03Card->text());
        self::assertCount(1, $kw03Card->filter('input[name="weeks[]"][value="2027-W03"]'));

        self::assertStringContainsString('release-week-status-empty', (string) $kw04Card->attr('class'));
        self::assertStringContainsString('Nicht geplant', $kw04Card->text());
        self::assertCount(0, $kw04Card->filter('input[type="checkbox"]'));

        // Verify direct edit pencil link points to /facilities/{facilityId}/schedule?year=2027&week=2
        $kw02EditLink = $kw02Card->filter('[data-release-edit-link]');
        self::assertCount(1, $kw02EditLink);
        self::assertSame('KW 02/2027 im Wochenplan bearbeiten', $kw02EditLink->attr('aria-label'));
        $editHref = (string) $kw02EditLink->attr('href');
        self::assertStringContainsString(sprintf('/facilities/%s/schedule', $facility->getIdString()), $editHref);
        self::assertStringContainsString('year=2027', $editHref);
        self::assertStringContainsString('week=2', $editHref);

        // Verify Release Overview Legend is rendered
        $releaseLegend = $releasesCrawler->filter('[data-release-legend]');
        self::assertCount(1, $releaseLegend);
        self::assertStringContainsString('Freigegeben', $releaseLegend->text());
        self::assertStringContainsString('Entwurf - noch nicht freigegeben', $releaseLegend->text());
        self::assertStringContainsString('Geaendert - Aenderungen nicht freigegeben', $releaseLegend->text());
        self::assertStringContainsString('Nicht geplant', $releaseLegend->text());
        self::assertStringContainsString('Stift-Symbol', $releaseLegend->text());

        // 3. Follow edit pencil link -> Weekly Schedule toolbar rows & Weekly Schedule Legend
        $this->client->request('GET', $editHref);
        self::assertResponseRedirects($kw02Url);
        $weekCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Save & Release Row: "Woche speichern" MUST appear BEFORE "Freigeben & Benachrichtigen"
        $saveReleaseRow = $weekCrawler->filter('[data-toolbar-save-release-row]');
        self::assertCount(1, $saveReleaseRow);
        $saveReleaseText = $saveReleaseRow->text();
        $posSave = strpos($saveReleaseText, 'Woche speichern');
        $posPublish = strpos($saveReleaseText, 'Freigeben & Benachrichtigen');
        self::assertIsInt($posSave);
        self::assertIsInt($posPublish);
        self::assertLessThan($posPublish, $posSave, '"Woche speichern" must appear BEFORE "Freigeben & Benachrichtigen".');
        self::assertStringContainsString('Bereit', $saveReleaseText);

        // Dedicated Automation Row: "Rest automatisch ergaenzen" + "Auto-Planer"
        $automationRow = $weekCrawler->filter('[data-toolbar-automation-row]');
        self::assertCount(1, $automationRow);
        self::assertStringContainsString('Rest automatisch ergaenzen', $automationRow->text());
        self::assertStringContainsString('Auto-Planer', $automationRow->text());
        self::assertStringNotContainsString('Woche speichern', $automationRow->text());
        self::assertStringNotContainsString('Freigeben & Benachrichtigen', $automationRow->text());

        // Weekly Schedule Legend renders abbreviations & cell highlight colors
        $weekLegend = $weekCrawler->filter('[data-schedule-legend]');
        self::assertCount(1, $weekLegend);
        $weekLegendText = $weekLegend->text();
        self::assertStringContainsString('P:', $weekLegendText);
        self::assertStringContainsString('Pause', $weekLegendText);
        self::assertStringContainsString('Soll', $weekLegendText);
        self::assertStringContainsString('Ist', $weekLegendText);
        self::assertStringContainsString('Entwurf (noch nicht freigegeben)', $weekLegendText);
        self::assertStringContainsString('Unveroeffentlichte Aenderung', $weekLegendText);
        self::assertStringContainsString('ohnePause', $weekLegendText);
        self::assertStringContainsString('MPA', $weekLegendText);

        // 4. Bulk-publish KW 02 and KW 03 together (also send already-published KW 01 & empty KW 04 to test safe skip)
        $bulkToken = (string) $releasesCrawler->filter('[data-release-bulk-form] input[name="_token"]')->attr('value');
        CapturingMailSender::clearCaptured();

        $this->client->request('POST', $bulkPublishUrl, [
            '_token' => $bulkToken,
            'year' => '2027',
            'weeks' => ['2027-W01', '2027-W02', '2027-W03', '2027-W04'],
            'publish_note' => 'Januar-Plaene sind freigegeben.',
        ]);
        self::assertResponseRedirects($releasesUrl);
        $afterPublishCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-success', '2 Woche(n) freigegeben (KW 02/2027, KW 03/2027)');

        // BOTH KW 02 and KW 03 are now Published on the calendar overview!
        self::assertStringContainsString('release-week-status-published', (string) $afterPublishCrawler->filter('[data-week-key="2027-W02"]')->attr('class'));
        self::assertStringContainsString('release-week-status-published', (string) $afterPublishCrawler->filter('[data-week-key="2027-W03"]')->attr('class'));
        self::assertStringContainsString('release-week-status-empty', (string) $afterPublishCrawler->filter('[data-week-key="2027-W04"]')->attr('class'));

        // Anti-Spam Verification: each opted-in active employee receives EXACTLY 1 bundled Bell notification & 1 bundled 1-to-1 email!
        $annaNotifications = $this->findNotificationsForUser($annaUser->getIdString());
        $bertaNotifications = $this->findNotificationsForUser($bertaUser->getIdString());
        self::assertCount(1, $annaNotifications, 'Anna must receive exactly 1 bundled notification, not 2.');
        self::assertCount(1, $bertaNotifications, 'Berta must receive exactly 1 bundled notification, not 2.');
        self::assertStringContainsString('KW 02/2027, KW 03/2027', $annaNotifications[0]->getTitle());

        $sentEmails = CapturingMailSender::capturedMessages();
        self::assertCount(2, $sentEmails, 'Expected exactly 1 bundled 1-to-1 email per active opted-in employee (2 total, not 4!).');

        $emailsByRecipient = [];
        foreach ($sentEmails as $email) {
            $emailsByRecipient[$email->toEmail][] = $email;
        }
        self::assertArrayHasKey('anna.bulk@example.org', $emailsByRecipient);
        self::assertArrayHasKey('berta.bulk@example.org', $emailsByRecipient);
        self::assertCount(1, $emailsByRecipient['anna.bulk@example.org']);
        self::assertCount(1, $emailsByRecipient['berta.bulk@example.org']);

        $annaEmail = $emailsByRecipient['anna.bulk@example.org'][0];
        foreach ([$annaEmail->textBody, $annaEmail->htmlBody] as $body) {
            $pos02 = strpos($body, 'KW 02/2027');
            $pos03 = strpos($body, 'KW 03/2027');
            self::assertIsInt($pos02);
            self::assertIsInt($pos03);
            self::assertLessThan($pos03, $pos02);
            self::assertStringContainsString('07:30-14:00', $body);
            self::assertStringContainsString('07:00-14:30', $body);
            self::assertStringContainsString('B.M.', $body);
            self::assertStringContainsString('Abwesend', $body);
            // Strict 13C DSGVO check: zero colleague email address, zero full name, zero sick reason!
            self::assertStringNotContainsString('berta.bulk@example.org', $body);
            self::assertStringNotContainsString('Berta Maskiert', $body);
            self::assertStringNotContainsString('Kind krank', $body);
        }

        // Employee & Kiosk now see BOTH KW 02 and KW 03!
        /** @var PlannedShiftLookupInterface $kioskLookupAfter */
        $kioskLookupAfter = static::getContainer()->get(PlannedShiftLookupInterface::class);
        $kioskKw02 = $kioskLookupAfter->findForEmployeeOnDate($facility->getId(), $staffAnnaId, $kw02MondayIso);
        $kioskKw03 = $kioskLookupAfter->findForEmployeeOnDate($facility->getId(), $staffAnnaId, $kw03MondayIso);
        self::assertNotNull($kioskKw02);
        self::assertSame('07:30-14:00', $kioskKw02->formatSummary());
        self::assertNotNull($kioskKw03);
        self::assertSame('07:00-14:30', $kioskKw03->formatSummary());

        $this->loginUserWithMfa($annaUser);
        $empKw02After = $this->client->request('GET', $kw02Url);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $empKw02After->filter('[data-unpublished-week-notice]'));
        self::assertStringContainsString('07:30 - 14:00', $empKw02After->text());

        $empKw03After = $this->client->request('GET', sprintf('/facilities/%s/schedule/2027/3', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('07:00 - 14:30', $empKw03After->text());
    }

    public function testBulkPublishWorksCleanlyInFileZipModeWithoutSendingEmails(): void
    {
        $this->client->disableReboot();

        $facility = $this->createFacility(
            name: 'Kita ZIP Bulk Release',
            type: FacilityType::Kita,
            planningYear: 2027,
            storageMode: FacilityStorageMode::FileZip,
        );
        $leitung = $this->createUser('leitung.zipbulk@example.org', 'Leitung ZipBulk', 'Password12345!', UserRole::Leitung, $facility->getId());
        $this->loginUserWithMfa($leitung);

        // Upload a FileZip workspace containing draft week KW 05/2027 via HTTP /workspace/upload
        $staffId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $zipSnapshot = new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2027,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: [$this->makeStaff($staffId, 'Clara Zip', 'C.Z.', null, 1)],
            weeks: [
                new WeekScheduleRecord(5, [], [
                    new EmployeeWeekRecord($staffId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
                    ]),
                ]),
            ],
        );

        /** @var WorkspaceArchiveCodecInterface $codec */
        $codec = static::getContainer()->get(WorkspaceArchiveCodecInterface::class);
        $zipPath = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'dpz_zip_bulk_'.bin2hex(random_bytes(6)).'.zip';
        file_put_contents($zipPath, $codec->encode($zipSnapshot));

        try {
            $wsCrawler = $this->client->request('GET', sprintf('/facilities/%s/workspace?year=2027', $facility->getIdString()));
            self::assertResponseIsSuccessful();
            $uploadForm = $wsCrawler->selectButton('ZIP-Datei hochladen & weiterarbeiten')->form();
            $uploadFile = new UploadedFile($zipPath, 'workspace-2027.zip', 'application/zip', null, true);
            $this->client->request(
                'POST',
                sprintf('/facilities/%s/workspace/upload', $facility->getIdString()),
                ['_token' => $uploadForm['_token']->getValue()],
                ['workspace_archive' => $uploadFile],
            );
            self::assertResponseRedirects();
        } finally {
            if (is_file($zipPath)) {
                @unlink($zipPath);
            }
        }

        $releasesUrl = sprintf('/facilities/%s/schedule/releases?year=2027', $facility->getIdString());
        $crawler = $this->client->request('GET', $releasesUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('release-week-status-draft', (string) $crawler->filter('[data-week-key="2027-W05"]')->attr('class'));

        $token = (string) $crawler->filter('[data-release-bulk-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/schedule/releases/publish', $facility->getIdString()), [
            '_token' => $token,
            'year' => '2027',
            'weeks' => ['2027-W05'],
        ]);
        self::assertResponseRedirects($releasesUrl);
        $afterCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash-success', '1 Woche(n) im Datei-/ZIP-Modus freigegeben (KW 05/2027)');
        self::assertStringContainsString('release-week-status-published', (string) $afterCrawler->filter('[data-week-key="2027-W05"]')->attr('class'));
        self::assertCount(0, CapturingMailSender::capturedMessages());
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
            now: new \DateTimeImmutable('2027-01-01 00:00:00', new \DateTimeZone('UTC')),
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
