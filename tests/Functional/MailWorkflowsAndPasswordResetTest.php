<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\UserMailPreferences;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Http\PasswordResetController;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\CapturingMailSender;
use App\Tests\Support\MutableClock;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Uid\Uuid;

final class MailWorkflowsAndPasswordResetTest extends DatabaseWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CapturingMailSender::enable();

        /** @var CacheItemPoolInterface $cache */
        $cache = static::getContainer()->get('cache.app');
        $cache->clear();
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

    public function testScenario1SwapAndRequestDecisionsSkipFictionalEmailsAndRespectUserPreferences(): void
    {
        $carrier = $this->createCarrierWithShortCode('Jugend & Soziales', 'jus', 'de');
        $facility = $this->createFacility('Kita Tausch-Mail', FacilityType::Kita, 2026, $carrier->getId());
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Gruppe Blau', 1);
        $this->entityManager->flush();

        $this->seedActiveCarrierMailConfig(
            carrierId: $carrier->getId(),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: false,
                schedulePublish: false,
                passwordReset: false,
            ),
        );

        $staffAId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBId = StaffId::fromString(Uuid::v7()->toRfc4122());

        $this->seedWorkspace($facility, [
            new FacilityAreaSummary($areaId, $facility->getId(), 'Gruppe Blau', 1),
        ], [
            $this->makeStaff($staffAId, 'Anna Echt', 'PN-001', 'A.E.', $areaId, 1),
            $this->makeStaff($staffBId, 'Ben Fiktiv', '1234', 'B.F.', $areaId, 2),
        ], [
            new WeekScheduleRecord(
                weekNumber: 10,
                employeeRows: [
                    new EmployeeWeekRecord(
                        staffId: $staffAId,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
                            2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 14, 0)),
                        ],
                    ),
                    new EmployeeWeekRecord(
                        staffId: $staffBId,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(10, 0, 16, 0)),
                        ],
                    ),
                ],
            ),
        ]);

        $employeeA = $this->createUser(
            email: 'anna@example.org',
            displayName: 'Anna Echt',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffAId,
        );
        $employeeB = $this->createUser(
            email: '1234@jus.de',
            displayName: 'Ben Fiktiv',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffBId,
        );

        // Fictional-email user sees informational banner on /account/security
        $this->loginUserWithMfa($employeeB);
        $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Ihr Konto nutzt eine fiktive Login-Adresse ohne Postfach (kein E-Mail-Versand)',
            (string) $this->client->getResponse()->getContent(),
        );

        // Employee A (real email) requests shift swap with Employee B (fictional 1234@jus.de)
        $this->loginUserWithMfa($employeeA);
        $weekUrl = sprintf('/facilities/%s/schedule/2026/10', $facility->getIdString());
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();

        $swapForm = $crawler->filter('[data-direct-swap-form]')->form([
            'type' => 'shift_swap',
            'work_date' => '2026-03-02',
            'partner_work_date' => '2026-03-02',
            'initiator_staff_id' => $staffAId->toString(),
            'partner_staff_id' => $staffBId->toString(),
            'initiator_block1_start' => '10:00',
            'initiator_block1_end' => '16:00',
            'partner_block1_start' => '08:00',
            'partner_block1_end' => '14:00',
            'reason' => 'Arzttermin am Vormittag',
        ]);
        $this->client->submit($swapForm);
        self::assertResponseRedirects();

        // Employee B gets Bell notification, ZERO emails attempted for fictional 1234@jus.de!
        $this->drainMailOutbox();
        $bNotifications = $this->findNotificationsForUser($employeeB->getIdString());
        self::assertCount(1, $bNotifications);
        self::assertSame(NotificationType::ShiftSwapRequested, $bNotifications[0]->getType());
        self::assertCount(0, CapturingMailSender::capturedMessages());

        // Employee B rejects with reason -> Employee A gets Bell notification AND RequestDecisions email!
        $this->loginUserWithMfa($employeeB);
        $changesUrl = sprintf('/facilities/%s/schedule/changes', $facility->getIdString());
        $changesCrawler = $this->client->request('GET', $changesUrl);
        self::assertResponseIsSuccessful();
        $rejectForm = $changesCrawler->filter('dialog[id^="reject-partner-"] form')->form([
            'decision_reason' => 'Habe morgens selbst einen Termin',
        ]);
        $this->client->submit($rejectForm);
        self::assertResponseRedirects($changesUrl);

        $aNotifications = $this->findNotificationsForUser($employeeA->getIdString());
        self::assertCount(1, $aNotifications);
        self::assertSame(NotificationType::ShiftSwapRejected, $aNotifications[0]->getType());

        $this->drainMailOutbox();
        $emailsAfterReject = CapturingMailSender::capturedMessages();
        self::assertCount(1, $emailsAfterReject);
        self::assertSame('anna@example.org', $emailsAfterReject[0]->toEmail);
        self::assertStringContainsString('Habe morgens selbst einen Termin', $emailsAfterReject[0]->textBody);

        // Now Employee A disables receive_request_decision_emails under /account/security
        CapturingMailSender::clearCaptured();
        $this->loginUserWithMfa($employeeA);
        $secCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $prefForm = $secCrawler->selectButton('E-Mail-Einstellungen speichern')->form();
        $decisionCheckbox = $prefForm->get('receive_request_decision_emails');
        self::assertInstanceOf(ChoiceFormField::class, $decisionCheckbox);
        $decisionCheckbox->untick();
        $this->client->submit($prefForm);
        self::assertResponseRedirects('/account/security');

        // Submit another swap A -> B, B rejects -> Bell notification STILL created for A, but ZERO emails sent!
        $crawler2 = $this->client->request('GET', $weekUrl);
        $this->client->submit($crawler2->filter('[data-direct-swap-form]')->form([
            'type' => 'shift_swap',
            'work_date' => '2026-03-02',
            'partner_work_date' => '2026-03-02',
            'initiator_staff_id' => $staffAId->toString(),
            'partner_staff_id' => $staffBId->toString(),
            'initiator_block1_start' => '10:00',
            'initiator_block1_end' => '16:00',
            'partner_block1_start' => '08:00',
            'partner_block1_end' => '14:00',
            'reason' => 'Zweiter Versuch',
        ]));
        self::assertResponseRedirects();

        $this->loginUserWithMfa($employeeB);
        $changesCrawler2 = $this->client->request('GET', $changesUrl);
        $this->client->submit($changesCrawler2->filter('dialog[id^="reject-partner-"] form')->form([
            'decision_reason' => 'Passt leider wieder nicht',
        ]));
        self::assertResponseRedirects($changesUrl);

        $this->drainMailOutbox();
        $aNotificationsAfterOptOut = $this->findNotificationsForUser($employeeA->getIdString());
        self::assertCount(2, $aNotificationsAfterOptOut);
        self::assertCount(0, CapturingMailSender::capturedMessages());
    }

    public function testScenario2RetroactiveTimeRecordEditSendsFourEyesBellAndEmail(): void
    {
        $carrier = $this->createCarrierWithShortCode('Traeger Zeit', 'tz', 'de');
        $facility = $this->createFacility('Kita Stempelmail', FacilityType::Kita, 2026, $carrier->getId());
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Gruppe Gelb', 1);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );
        $this->entityManager->flush();

        $this->seedActiveCarrierMailConfig(
            carrierId: $carrier->getId(),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: false,
                ownScheduleChanges: false,
                schedulePublish: false,
                passwordReset: false,
            ),
        );

        $staffId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $this->seedWorkspace($facility, [
            new FacilityAreaSummary($areaId, $facility->getId(), 'Gruppe Gelb', 1),
        ], [
            $this->makeStaff($staffId, 'Clara Stempel', 'PN-301', 'C.S.', $areaId, 1),
        ], []);

        $employee = $this->createUser(
            email: 'clara.stempel@example.org',
            displayName: 'Clara Stempel',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );
        $leitung = $this->createUser(
            email: 'leitung.stempel@example.org',
            displayName: 'Leitung Stempel',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $this->loginUserWithMfa($leitung);
        $overviewCrawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/time-tracking/overview?month=2026-06');
        self::assertResponseIsSuccessful();
        $editToken = (string) $overviewCrawler->filter('form[action$="/records/edit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facility->getIdString().'/time-tracking/records/edit', [
            '_token' => $editToken,
            'staff_id' => $staffId->toString(),
            'work_date' => '2026-06-15',
            'block1_start' => '08:00',
            'block1_end' => '16:30',
            'block2_start' => '',
            'block2_end' => '',
            'stamped_break_minutes' => '30',
            'reason' => 'Stempelung morgens vergessen',
        ]);
        self::assertResponseRedirects();

        $notifications = $this->findNotificationsForUser($employee->getIdString());
        self::assertCount(1, $notifications);
        self::assertSame(NotificationType::TimeRecordEditConfirmationRequired, $notifications[0]->getType());
        self::assertSame('/facilities/'.$facility->getIdString().'/time-tracking', $notifications[0]->getActionUrl());
        self::assertStringContainsString('Stempelung morgens vergessen', $notifications[0]->getBody());

        $this->drainMailOutbox();
        $emails = CapturingMailSender::capturedMessages();
        self::assertCount(1, $emails);
        self::assertSame('clara.stempel@example.org', $emails[0]->toEmail);
        self::assertStringContainsString('15.06.2026', $emails[0]->subject);
        self::assertStringContainsString('Stempelung morgens vergessen', $emails[0]->textBody);
    }

    public function testScenario3OwnScheduleChangedNotifiesOnlyAffectedEmployee(): void
    {
        $carrier = $this->createCarrierWithShortCode('Traeger Plan', 'tp', 'de');
        $facility = $this->createFacility('Kita Planaenderung', FacilityType::Kita, 2026, $carrier->getId());
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Gruppe Rot', 1);
        $this->entityManager->flush();

        $this->seedActiveCarrierMailConfig(
            carrierId: $carrier->getId(),
            triggers: new MailTriggerSettings(
                notifications: false,
                requestDecisions: false,
                ownScheduleChanges: true,
                schedulePublish: false,
                passwordReset: false,
            ),
        );

        $staffAId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBId = StaffId::fromString(Uuid::v7()->toRfc4122());

        $this->seedWorkspace($facility, [
            new FacilityAreaSummary($areaId, $facility->getId(), 'Gruppe Rot', 1),
        ], [
            $this->makeStaff($staffAId, 'Anna Plan', 'PN-401', 'A.P.', $areaId, 1),
            $this->makeStaff($staffBId, 'Berta Unveraendert', 'PN-402', 'B.U.', $areaId, 2),
        ], [
            (new WeekScheduleRecord(
                weekNumber: 12,
                employeeRows: [
                    new EmployeeWeekRecord(
                        staffId: $staffAId,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0)),
                        ],
                    ),
                    new EmployeeWeekRecord(
                        staffId: $staffBId,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 15, 0)),
                        ],
                    ),
                ],
            ))->markPublished(new \DateTimeImmutable('2026-03-01 08:00:00', new \DateTimeZone('UTC'))),
        ]);

        $employeeA = $this->createUser(
            email: 'anna.plan@example.org',
            displayName: 'Anna Plan',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffAId,
        );
        $employeeB = $this->createUser(
            email: 'berta.plan@example.org',
            displayName: 'Berta Unveraendert',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffBId,
        );
        $planer = $this->createUser(
            email: 'planer.plan@example.org',
            displayName: 'Planer Test',
            plainPassword: 'Password12345!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
        );

        $this->loginUserWithMfa($planer);
        $weekUrl = sprintf('/facilities/%s/schedule/2026/12', $facility->getIdString());
        $crawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // Modify Employee A's Monday shift (08:00-14:00 -> 09:00-15:00), leave Employee B untouched (09:00-15:00)
        $payload = json_encode([
            'facilityDayNotices' => [],
            'rows' => [
                [
                    'staffId' => $staffAId->toString(),
                    'days' => [
                        '1' => [
                            'dayOfWeek' => 1,
                            'block1Start' => '09:00',
                            'block1End' => '15:00',
                        ],
                    ],
                ],
                [
                    'staffId' => $staffBId->toString(),
                    'days' => [
                        '1' => [
                            'dayOfWeek' => 1,
                            'block1Start' => '09:00',
                            'block1End' => '15:00',
                        ],
                    ],
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/12/save', $facility->getIdString()),
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            $payload,
        );
        self::assertResponseIsSuccessful();

        // Saving draft alone MUST send ZERO Bell notifications and ZERO emails!
        $this->drainMailOutbox();
        self::assertCount(0, $this->findNotificationsForUser($employeeA->getIdString()));
        self::assertCount(0, $this->findNotificationsForUser($employeeB->getIdString()));
        self::assertCount(0, CapturingMailSender::capturedMessages());

        // Now release via "Freigeben & Benachrichtigen" -> ONLY affected Employee A receives Bell + email!
        $crawlerAfterSave = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawlerAfterSave->selectButton('Jetzt freigeben & benachrichtigen')->form());
        self::assertResponseRedirects();

        // Employee A received Bell + email with day diff summary
        $aNotifications = $this->findNotificationsForUser($employeeA->getIdString());
        self::assertCount(1, $aNotifications);
        self::assertSame(NotificationType::OwnScheduleChanged, $aNotifications[0]->getType());
        self::assertStringContainsString('Mo: 08:00-14:00 -> 09:00-15:00', $aNotifications[0]->getBody());

        // Employee B received NOTHING
        self::assertCount(0, $this->findNotificationsForUser($employeeB->getIdString()));

        $this->drainMailOutbox();
        $emails = CapturingMailSender::capturedMessages();
        self::assertCount(1, $emails);
        self::assertSame('anna.plan@example.org', $emails[0]->toEmail);
        self::assertStringContainsString('Mo: 08:00-14:00 -> 09:00-15:00', $emails[0]->textBody);
    }

    public function testScenario4PublishScheduleSendsEmailOnlyToOptedInEmployeeWithStrictOwnDataIsolation(): void
    {
        $carrier = $this->createCarrierWithShortCode('Traeger Publish', 'pub', 'de');
        $facility = $this->createFacility('Kita Veroeffentlichung', FacilityType::Kita, 2026, $carrier->getId());
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Gruppe Sonne', 1);
        $this->entityManager->flush();

        $this->seedActiveCarrierMailConfig(
            carrierId: $carrier->getId(),
            triggers: new MailTriggerSettings(
                notifications: false,
                requestDecisions: false,
                ownScheduleChanges: false,
                schedulePublish: true,
                passwordReset: false,
            ),
        );

        $staffAId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBId = StaffId::fromString(Uuid::v7()->toRfc4122());

        $this->seedWorkspace($facility, [
            new FacilityAreaSummary($areaId, $facility->getId(), 'Gruppe Sonne', 1),
        ], [
            $this->makeStaff($staffAId, 'Anna OptIn', 'PN-501', 'A.O.', $areaId, 1),
            $this->makeStaff($staffBId, 'Berta GlockeOnly', 'PN-502', 'B.G.', $areaId, 2),
        ], [
            new WeekScheduleRecord(
                weekNumber: 15,
                facilityDayNotices: [3 => 'Sommerfest-Vorbereitung'],
                employeeRows: [
                    new EmployeeWeekRecord(
                        staffId: $staffAId,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 13, 30), dayNote: 'Fruehdienst Anna'),
                        ],
                    ),
                    new EmployeeWeekRecord(
                        staffId: $staffBId,
                        days: [
                            2 => new DayEntryRecord(2, new ShiftBlockRecord(11, 15, 17, 45), dayNote: 'Geheime Notiz Berta'),
                        ],
                    ),
                ],
            ),
        ]);

        $employeeA = $this->createUser(
            email: 'anna.optin@example.org',
            displayName: 'Anna OptIn',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffAId,
        );
        $employeeB = $this->createUser(
            email: 'berta.bell@example.org',
            displayName: 'Berta GlockeOnly',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffBId,
        );
        $planer = $this->createUser(
            email: 'planer.publish@example.org',
            displayName: 'Planer Publish',
            plainPassword: 'Password12345!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
        );

        // Employee A explicitly enables schedule-publish Opt-In under /account/security
        $this->loginUserWithMfa($employeeA);
        $secCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $prefForm = $secCrawler->selectButton('E-Mail-Einstellungen speichern')->form();
        $publishOptIn = $prefForm->get('receive_schedule_publish_email');
        self::assertInstanceOf(ChoiceFormField::class, $publishOptIn);
        $publishOptIn->tick();
        $this->client->submit($prefForm);
        self::assertResponseRedirects('/account/security');

        // Employee B leaves receive_schedule_publish_email at default false
        // Planner submits "Freigeben & Benachrichtigen"
        $this->loginUserWithMfa($planer);
        $weekUrl = sprintf('/facilities/%s/schedule/2026/15', $facility->getIdString());
        $weekCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();

        $publishForm = $weekCrawler->selectButton('Jetzt freigeben & benachrichtigen')->form([
            'publish_note' => 'Bitte pruefen - Teammeeting am Mittwoch.',
        ]);
        $this->client->submit($publishForm);
        self::assertResponseRedirects();

        $afterPublish = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Dienstplan KW 15/2026 freigegeben: 2 Benachrichtigungen (Glocke), 1 E-Mails zum Versand eingereiht.',
            $afterPublish->text(),
        );

        // BOTH A and B received Bell notifications
        $aNotifications = $this->findNotificationsForUser($employeeA->getIdString());
        $bNotifications = $this->findNotificationsForUser($employeeB->getIdString());
        self::assertCount(1, $aNotifications);
        self::assertCount(1, $bNotifications);
        self::assertSame(NotificationType::SchedulePublished, $aNotifications[0]->getType());
        self::assertSame(NotificationType::SchedulePublished, $bNotifications[0]->getType());

        // ONLY A received an email, containing ONLY A's shifts and ZERO data from B!
        $this->drainMailOutbox();
        $emails = CapturingMailSender::capturedMessages();
        self::assertCount(1, $emails);
        self::assertSame('anna.optin@example.org', $emails[0]->toEmail);
        self::assertStringContainsString('07:30-13:30', $emails[0]->textBody);
        self::assertStringContainsString('Fruehdienst Anna', $emails[0]->textBody);
        self::assertStringContainsString('Bitte pruefen - Teammeeting am Mittwoch.', $emails[0]->textBody);
        self::assertStringNotContainsString('11:15-17:45', $emails[0]->textBody);
        self::assertStringNotContainsString('Geheime Notiz Berta', $emails[0]->textBody);
        self::assertStringNotContainsString('Berta', $emails[0]->textBody);
        self::assertNotNull($emails[0]->htmlBody);
        self::assertStringContainsString('07:30-13:30', $emails[0]->htmlBody);
        self::assertStringNotContainsString('Geheime Notiz Berta', $emails[0]->htmlBody);
    }

    public function testScenario5FailSafeDeliveryDoesNotCrashWorkflowOrRollBackBellNotifications(): void
    {
        $carrier = $this->createCarrierWithShortCode('Traeger FailSafe', 'fs', 'de');
        $facility = $this->createFacility('Kita FailSafe', FacilityType::Kita, 2026, $carrier->getId());
        $areaId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaId, 'Gruppe Gruen', 1);
        $this->entityManager->flush();

        $this->seedActiveCarrierMailConfig(
            carrierId: $carrier->getId(),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: true,
                passwordReset: false,
            ),
        );

        $staffAId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffBId = StaffId::fromString(Uuid::v7()->toRfc4122());

        $this->seedWorkspace($facility, [
            new FacilityAreaSummary($areaId, $facility->getId(), 'Gruppe Gruen', 1),
        ], [
            $this->makeStaff($staffAId, 'Anna FailSafe', 'PN-601', 'A.F.', $areaId, 1),
            $this->makeStaff($staffBId, 'Berta FailSafe', 'PN-602', 'B.F.', $areaId, 2),
        ], [
            new WeekScheduleRecord(
                weekNumber: 16,
                employeeRows: [
                    new EmployeeWeekRecord($staffAId, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0))]),
                    new EmployeeWeekRecord($staffBId, [1 => new DayEntryRecord(1, new ShiftBlockRecord(10, 0, 16, 0))]),
                ],
            ),
        ]);

        $employeeA = $this->createUser('anna.fs@example.org', 'Anna FailSafe', 'Password12345!', UserRole::Mitarbeiter, $facility->getId(), $staffAId);
        $employeeB = $this->createUser('berta.fs@example.org', 'Berta FailSafe', 'Password12345!', UserRole::Mitarbeiter, $facility->getId(), $staffBId);
        $leitung = $this->createUser('leitung.fs@example.org', 'Leitung FailSafe', 'Password12345!', UserRole::Leitung, $facility->getId());

        // Enable publish opt-in for Employee A
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managedA = $userRepo->findById($employeeA->getId());
        self::assertNotNull($managedA);
        $managedA->setMailPreferences(new UserMailPreferences(
            receiveNotificationEmails: true,
            receiveRequestDecisionEmails: true,
            receiveOwnScheduleChangeEmails: true,
            receiveSchedulePublishEmail: true,
        ));
        $userRepo->save($managedA);

        // Simulate broken transport throwing exception on every send!
        CapturingMailSender::failWith('Simulated SMTP connection refused');

        // 1) Swap submit + partner accept + Leitung approve STILL succeeds and persists Bell notifications
        $this->loginUserWithMfa($employeeA);
        $weekUrl = sprintf('/facilities/%s/schedule/2026/16', $facility->getIdString());
        $crawler = $this->client->request('GET', $weekUrl);
        $this->client->submit($crawler->filter('[data-direct-swap-form]')->form([
            'type' => 'shift_swap',
            'work_date' => '2026-04-13',
            'partner_work_date' => '2026-04-13',
            'initiator_staff_id' => $staffAId->toString(),
            'partner_staff_id' => $staffBId->toString(),
            'initiator_block1_start' => '10:00',
            'initiator_block1_end' => '16:00',
            'partner_block1_start' => '08:00',
            'partner_block1_end' => '14:00',
            'reason' => 'FailSafe Tausch',
        ]));
        self::assertResponseRedirects();

        $this->loginUserWithMfa($employeeB);
        $changesUrl = sprintf('/facilities/%s/schedule/changes', $facility->getIdString());
        $changesCrawler = $this->client->request('GET', $changesUrl);
        $this->client->submit($changesCrawler->selectButton('Tausch zustimmen')->form());
        self::assertResponseRedirects($changesUrl);

        // 2) Schedule publish STILL succeeds with 2 Bell notifications and queues 1 email; outbox worker catches failure cleanly and schedules retry!
        $this->loginUserWithMfa($leitung);
        $weekCrawler = $this->client->request('GET', $weekUrl);
        $this->client->submit($weekCrawler->selectButton('Jetzt freigeben & benachrichtigen')->form());
        self::assertResponseRedirects();
        $afterPublish = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Dienstplan KW 16/2026 freigegeben: 2 Benachrichtigungen (Glocke), 1 E-Mails zum Versand eingereiht.',
            $afterPublish->text(),
        );

        $outboxSummary = $this->drainMailOutbox();
        self::assertSame(0, $outboxSummary->sent);
        self::assertGreaterThanOrEqual(1, $outboxSummary->retried);
        self::assertCount(0, CapturingMailSender::capturedMessages());

        self::assertGreaterThanOrEqual(2, count($this->findNotificationsForUser($employeeA->getIdString())));
        self::assertGreaterThanOrEqual(2, count($this->findNotificationsForUser($employeeB->getIdString())));
    }

    public function testScenario6PasswordResetEndToEndNonEnumerationExpiryReuseAndMfaPreservation(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-12-16 10:00:00', $utc));

        $carrier = $this->createCarrierWithShortCode('Traeger Reset', 'jus', 'de');
        $facility = $this->createFacility('Kita Reset', FacilityType::Kita, 2026, $carrier->getId());

        // Start with PasswordReset DISABLED on carrier config
        $configEntity = $this->seedActiveCarrierMailConfig(
            carrierId: $carrier->getId(),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: false,
                passwordReset: false,
            ),
        );

        $userWithMfa = $this->createUser(
            email: 'reset.user@example.org',
            displayName: 'Reset User',
            plainPassword: 'OldPassword12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->enrollTotpForUser($userWithMfa);

        $this->createUser(
            email: '1234@jus.de',
            displayName: 'Fiktiv Reset',
            plainPassword: 'OldPassword12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        // 1) When PasswordReset is disabled, /login hides "Passwort vergessen?" link
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Passwort vergessen?', (string) $this->client->getResponse()->getContent());

        // Requesting reset while trigger disabled returns generic confirmation and sends 0 emails
        $forgotCrawler1 = $this->client->request('GET', '/forgot-password');
        self::assertResponseIsSuccessful();
        $this->client->submit($forgotCrawler1->selectButton('Reset-Link anfordern')->form([
            'email' => 'reset.user@example.org',
        ]));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            PasswordResetController::GENERIC_REQUEST_CONFIRMATION,
            (string) $this->client->getResponse()->getContent(),
        );
        self::assertCount(0, CapturingMailSender::capturedMessages());

        // 2) Enable PasswordReset trigger -> /login now shows "Passwort vergessen?" link!
        /** @var MailConfigurationRepositoryInterface $mailRepo */
        $mailRepo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);
        $managedConfig = $mailRepo->findByCarrierId($carrier->getId());
        self::assertNotNull($managedConfig);
        $managedConfig->updateConfiguration(
            isActive: true,
            driver: $managedConfig->getDriver(),
            fromEmail: $managedConfig->getFromEmail(),
            fromName: $managedConfig->getFromName(),
            replyToEmail: $managedConfig->getReplyToEmail(),
            settings: $managedConfig->getTransportSettings(),
            encryptedSecretsJson: $managedConfig->getEncryptedSecretsJson(),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: false,
                passwordReset: true,
            ),
            updatedByDisplayName: 'Test Admin',
            now: $clock->now(),
        );
        $mailRepo->save($managedConfig);

        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Passwort vergessen?', (string) $this->client->getResponse()->getContent());

        // 3) Request reset for fictional email 1234@jus.de and unknown email -> identical generic message, 0 emails!
        foreach (['1234@jus.de', 'nobody-here@example.org'] as $nonRoutableOrUnknown) {
            $crawler = $this->client->request('GET', '/forgot-password', [], [], ['REMOTE_ADDR' => '198.51.100.10']);
            $this->client->submit($crawler->selectButton('Reset-Link anfordern')->form([
                'email' => $nonRoutableOrUnknown,
            ]));
            self::assertResponseIsSuccessful();
            self::assertStringContainsString(
                PasswordResetController::GENERIC_REQUEST_CONFIRMATION,
                (string) $this->client->getResponse()->getContent(),
            );
        }
        self::assertCount(0, CapturingMailSender::capturedMessages());

        // 4) Request reset for real user -> 1 email captured with 64-hex token!
        $forgotCrawler2 = $this->client->request('GET', '/forgot-password', [], [], ['REMOTE_ADDR' => '198.51.100.11']);
        $this->client->submit($forgotCrawler2->selectButton('Reset-Link anfordern')->form([
            'email' => 'reset.user@example.org',
        ]));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            PasswordResetController::GENERIC_REQUEST_CONFIRMATION,
            (string) $this->client->getResponse()->getContent(),
        );

        $this->drainMailOutbox();
        $captured = CapturingMailSender::capturedMessages();
        self::assertCount(1, $captured);
        self::assertSame('reset.user@example.org', $captured[0]->toEmail);
        self::assertMatchesRegularExpression('#/reset-password/([0-9a-f]{64})#', $captured[0]->textBody);
        self::assertSame(1, preg_match('#/reset-password/([0-9a-f]{64})#', $captured[0]->textBody, $matches));
        $firstToken = $matches[1];

        // 5) Submit new 12+ char password on /reset-password/{token}
        $resetCrawler = $this->client->request('GET', '/reset-password/'.$firstToken);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Passwort speichern', (string) $this->client->getResponse()->getContent());
        $this->client->submit($resetCrawler->selectButton('Passwort speichern')->form([
            'new_password' => 'BrandNewSecurePass!2026',
            'confirm_password' => 'BrandNewSecurePass!2026',
        ]));
        self::assertResponseRedirects('/login');

        // 6) Reusing the exact same token MUST fail!
        $reuseCrawler = $this->client->request('GET', '/reset-password/'.$firstToken);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('ungueltig, abgelaufen oder wurde bereits verwendet', $reuseCrawler->text());

        // 7) Old password fails login, new password succeeds, and TOTP MFA remains enabled!
        $this->submitLoginForm('reset.user@example.org', 'OldPassword12345!');
        self::assertResponseRedirects('http://localhost/login');

        $this->submitLoginForm('reset.user@example.org', 'BrandNewSecurePass!2026');
        self::assertResponseRedirects('http://localhost/');
        // Following redirect triggers MFA verify because TOTP MFA was preserved!
        $this->client->followRedirect();
        self::assertResponseRedirects('/mfa/verify');

        // Verify in DB that TOTP is still enabled
        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedUser = $userRepo->findById($userWithMfa->getId());
        self::assertNotNull($reloadedUser);
        self::assertTrue($reloadedUser->isTotpEnabled());

        // Logout / clear session for expired-token check
        $this->client->getCookieJar()->clear();

        // 8) Request a second token, advance MutableClock by 61 minutes -> expired token MUST fail!
        CapturingMailSender::clearCaptured();
        $forgotCrawler3 = $this->client->request('GET', '/forgot-password', [], [], ['REMOTE_ADDR' => '198.51.100.12']);
        $this->client->submit($forgotCrawler3->selectButton('Reset-Link anfordern')->form([
            'email' => 'reset.user@example.org',
        ]));
        self::assertResponseIsSuccessful();
        $this->drainMailOutbox();
        $captured2 = CapturingMailSender::capturedMessages();
        self::assertCount(1, $captured2);
        self::assertSame(1, preg_match('#/reset-password/([0-9a-f]{64})#', $captured2[0]->textBody, $matches2));
        $secondToken = $matches2[1];

        // Advance clock by 61 minutes (> 60 min TTL)
        $clock->setNow(new \DateTimeImmutable('2026-12-16 11:01:00', $utc));

        $expiredCrawler = $this->client->request('GET', '/reset-password/'.$secondToken);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('ungueltig, abgelaufen oder wurde bereits verwendet', $expiredCrawler->text());

        // Ensure config entity reference was used cleanly
        self::assertSame(MailScopeType::Carrier, $configEntity->getScopeType());
    }

    private function createCarrierWithShortCode(string $name, string $shortCode, string $suffix): CarrierEntity
    {
        $carrier = $this->createCarrier($name);
        $carrier->updateDetails(
            name: $name,
            shortCode: $shortCode,
            loginDomainSuffix: $suffix,
            now: new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')),
        );
        $this->entityManager->flush();

        return $carrier;
    }

    private function seedActiveCarrierMailConfig(CarrierId $carrierId, MailTriggerSettings $triggers): MailConfigurationEntity
    {
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);

        $encrypted = $codec->encrypt(new MailSecretCredentials(apiKey: 're_test_key_12345'));
        $entity = new MailConfigurationEntity(
            id: Uuid::v7()->toRfc4122(),
            scopeType: MailScopeType::Carrier,
            scopeTargetId: $carrierId->toString(),
            isActive: true,
            globalFallbackAllowed: true,
            driver: MailDriverType::ResendApi,
            fromEmail: 'dienstplan@example.org',
            fromName: 'Dienstplan Test',
            replyToEmail: null,
            settings: new MailTransportSettings(),
            encryptedSecretsJson: $encrypted,
            triggers: $triggers,
            updatedByDisplayName: 'Test Seed',
            now: new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')),
        );
        $repo->save($entity);

        return $entity;
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     * @param list<StaffMemberRecord>   $staffMembers
     * @param list<WeekScheduleRecord>  $weeks
     */
    private function seedWorkspace(
        FacilityEntity $facility,
        array $areas,
        array $staffMembers,
        array $weeks,
    ): void {
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: $facility->getPlanningYear(),
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: $areas,
            staffMembers: $staffMembers,
            weeks: $weeks,
        ));
    }

    private function makeStaff(
        StaffId $id,
        string $name,
        string $personnelNumber,
        string $shortCode,
        AreaId $areaId,
        int $sortOrder,
    ): StaffMemberRecord {
        return new StaffMemberRecord(
            id: $id,
            displayName: $name,
            personnelNumber: $personnelNumber,
            areaId: $areaId,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 2.0,
            sortOrder: $sortOrder,
            isActive: true,
            shortName: $shortCode,
        );
    }

    /**
     * @return list<NotificationEntity>
     */
    private function findNotificationsForUser(string $userId): array
    {
        $this->entityManager->clear();

        /** @var list<NotificationEntity> $notifications */
        $notifications = $this->entityManager
            ->getRepository(NotificationEntity::class)
            ->findBy(['recipientUserId' => $userId], ['createdAt' => 'ASC']);

        return $notifications;
    }
}
