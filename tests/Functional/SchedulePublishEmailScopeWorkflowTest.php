<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\OutboundEmailMessage;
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
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\CapturingMailSender;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Uid\Uuid;

final class SchedulePublishEmailScopeWorkflowTest extends DatabaseWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CapturingMailSender::enable();
    }

    protected function tearDown(): void
    {
        CapturingMailSender::resetAndDisable();
        parent::tearDown();
    }

    public function testEndToEndEmailScopeHierarchyDsgvoMasking1To1PrivacyAndCarrierLock(): void
    {
        $carrier = new CarrierEntity(
            id: CarrierId::fromString(Uuid::v7()->toRfc4122()),
            name: 'Traeger Scope Test',
            shortCode: 'tsc',
            loginDomainSuffix: 'de',
        );
        $this->entityManager->persist($carrier);

        $facility = $this->createFacility(
            name: 'Kita Scope Test',
            type: FacilityType::Kita,
            planningYear: 2026,
            carrierId: $carrier->getId(),
        );
        $areaAId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $areaBId = AreaId::fromString(Uuid::v7()->toRfc4122());
        $facility->addArea($areaAId, 'Etage A', 1);
        $facility->addArea($areaBId, 'Etage B', 2);
        $this->entityManager->flush();

        // Default Carrier & Facility policy must be OwnOnly with override allowed
        self::assertSame(SchedulePublishEmailScope::OwnOnly, $carrier->getSchedulePublishEmailScope());
        self::assertTrue($carrier->allowFacilityScheduleEmailScopeOverride());
        self::assertNull($facility->getSchedulePublishEmailScopeOverride());

        $this->seedActiveCarrierMailConfig($carrier->getId());

        $staffA1Id = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffA2Id = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffA3DeactivatedId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffA4ExpiredId = StaffId::fromString(Uuid::v7()->toRfc4122());
        $staffB1Id = StaffId::fromString(Uuid::v7()->toRfc4122());

        $this->seedWorkspace($facility, [
            new FacilityAreaSummary($areaAId, $facility->getId(), 'Etage A', 1),
            new FacilityAreaSummary($areaBId, $facility->getId(), 'Etage B', 2),
        ], [
            $this->makeStaff($staffA1Id, 'Anna Eins', 'A.E.', $areaAId, 1),
            $this->makeStaff($staffA2Id, 'Berta Krankheitsfall', 'B.K.', $areaAId, 2),
            $this->makeStaff($staffA3DeactivatedId, 'Charlie Ausgeschieden', 'C.A.', $areaAId, 3),
            $this->makeStaff($staffA4ExpiredId, 'Emil Abgelaufen', 'E.A.', $areaAId, 4),
            $this->makeStaff($staffB1Id, 'Dora Zweitbereich', 'D.Z.', $areaBId, 5),
        ], [
            new WeekScheduleRecord(
                weekNumber: 22,
                employeeRows: [
                    new EmployeeWeekRecord($staffA1Id, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 30, 14, 0), dayNote: 'Fruehdienst Anna'),
                    ]),
                    new EmployeeWeekRecord($staffA2Id, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 30, 15, 30), dayNote: 'Privat Berta'),
                        2 => new DayEntryRecord(2, dayNote: 'Krank'),
                        6 => new DayEntryRecord(6, new ShiftBlockRecord(9, 0, 13, 0), dayNote: 'Sommerfest'),
                    ]),
                    new EmployeeWeekRecord($staffA3DeactivatedId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 12, 0)),
                    ]),
                    new EmployeeWeekRecord($staffA4ExpiredId, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 12, 0)),
                    ]),
                    new EmployeeWeekRecord($staffB1Id, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(10, 0, 16, 30), dayNote: 'Urlaub'),
                        3 => new DayEntryRecord(3, new ShiftBlockRecord(11, 0, 17, 0)),
                    ]),
                ],
            ),
        ]);

        $admin = $this->createUser('admin.scope@example.org', 'Admin Scope', 'Password12345!', UserRole::Admin);
        $leitung = $this->createUser('leitung.scope@example.org', 'Leitung Scope', 'Password12345!', UserRole::Leitung, $facility->getId());

        $userA1 = $this->createOptedInEmployee('anna.scope@example.org', 'Anna Eins', $facility->getId(), $staffA1Id);
        $userA2 = $this->createOptedInEmployee('berta.scope@example.org', 'Berta Krankheitsfall', $facility->getId(), $staffA2Id);
        $userA3Deactivated = $this->createOptedInEmployee('charlie.scope@example.org', 'Charlie Ausgeschieden', $facility->getId(), $staffA3DeactivatedId);
        $userA4Expired = $this->createOptedInEmployee('emil.scope@example.org', 'Emil Abgelaufen', $facility->getId(), $staffA4ExpiredId);
        $userB1 = $this->createOptedInEmployee('dora.scope@example.org', 'Dora Zweitbereich', $facility->getId(), $staffB1Id);

        // Deactivate Charlie and expire Emil (Milestone 13A) -> BOTH must receive ZERO notifications & ZERO emails!
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managedCharlie = $userRepo->findById($userA3Deactivated->getId());
        self::assertNotNull($managedCharlie);
        $managedCharlie->deactivateWithLifecycle(
            now: new \DateTimeImmutable('2026-05-01 08:00:00', new \DateTimeZone('UTC')),
            reason: 'Ausgeschieden',
        );
        $userRepo->save($managedCharlie);

        $managedEmil = $userRepo->findById($userA4Expired->getId());
        self::assertNotNull($managedEmil);
        $managedEmil->configureLifecycle(
            accessEndDate: new \DateTimeImmutable('2020-01-01 00:00:00', new \DateTimeZone('UTC')),
            scheduledDeletionAt: null,
            deactivationReason: 'Befristung abgelaufen',
        );
        $userRepo->save($managedEmil);

        $allEmployeeEmails = [
            'anna.scope@example.org',
            'berta.scope@example.org',
            'charlie.scope@example.org',
            'emil.scope@example.org',
            'dora.scope@example.org',
        ];
        $weekUrl = sprintf('/facilities/%s/schedule/2026/22', $facility->getIdString());

        // ------------------------------------------------------------------
        // STEP 1: Default OwnOnly -> 3 individual 1-to-1 emails (not Charlie!), ONLY own shifts
        // ------------------------------------------------------------------
        $this->loginUserWithMfa($leitung);
        $weekCrawler = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Versandumfang: Nur eigener Dienstplan (Einzel-E-Mails)',
            $weekCrawler->text(),
        );

        $this->client->submit($weekCrawler->selectButton('Jetzt freigeben & benachrichtigen')->form());
        self::assertResponseRedirects();

        self::assertCount(0, $this->findNotificationsForUser($userA3Deactivated->getIdString()));
        self::assertCount(0, $this->findNotificationsForUser($userA4Expired->getIdString()));
        self::assertCount(1, $this->findNotificationsForUser($userA1->getIdString()));
        self::assertCount(1, $this->findNotificationsForUser($userA2->getIdString()));
        self::assertCount(1, $this->findNotificationsForUser($userB1->getIdString()));

        $this->drainMailOutbox();
        $ownOnlyEmails = $this->indexMessagesByRecipient(CapturingMailSender::capturedMessages());
        self::assertCount(3, $ownOnlyEmails);
        self::assertArrayHasKey('anna.scope@example.org', $ownOnlyEmails);
        self::assertArrayHasKey('berta.scope@example.org', $ownOnlyEmails);
        self::assertArrayHasKey('dora.scope@example.org', $ownOnlyEmails);
        self::assertArrayNotHasKey('charlie.scope@example.org', $ownOnlyEmails);
        self::assertArrayNotHasKey('emil.scope@example.org', $ownOnlyEmails);

        $this->assertStrictOneToOnePrivacy($ownOnlyEmails, $allEmployeeEmails);

        $annaOwnOnly = $ownOnlyEmails['anna.scope@example.org'];
        self::assertStringContainsString('07:30-14:00', $annaOwnOnly->textBody);
        self::assertStringContainsString('Fruehdienst Anna', $annaOwnOnly->textBody);
        self::assertStringNotContainsString('B.K.', $annaOwnOnly->textBody);
        self::assertStringNotContainsString('08:30-15:30', $annaOwnOnly->textBody);
        self::assertStringNotContainsString('D.Z.', $annaOwnOnly->textBody);

        // ------------------------------------------------------------------
        // STEP 2: Carrier sets default to OwnArea (override still allowed) -> Facility inherits OwnArea
        // ------------------------------------------------------------------
        CapturingMailSender::clearCaptured();
        $this->loginUserWithMfa($admin);
        $carriersCrawler = $this->client->request('GET', '/carriers');
        self::assertResponseIsSuccessful();

        $carrierEditForm = $carriersCrawler->filter(sprintf('form[action="/carriers/%s/rename"]', $carrier->getIdString()))->form([
            'name' => 'Traeger Scope Test',
            'schedule_publish_email_scope' => SchedulePublishEmailScope::OwnArea->value,
        ]);
        $overrideCb = $carrierEditForm->get('allow_facility_schedule_email_scope_override');
        self::assertInstanceOf(ChoiceFormField::class, $overrideCb);
        $overrideCb->tick();
        $this->client->submit($carrierEditForm);
        self::assertResponseRedirects('/carriers');

        // Publish as Leitung -> Planner shows OwnArea badge, Anna sees Berta (shortName, Saturday, masked Tuesday) & NOT Clara/Dora!
        $this->loginUserWithMfa($leitung);
        $weekCrawler2 = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Versandumfang: Eigener Bereich / Etage (Kolleginnen anonymisiert, Einzel-E-Mails)',
            $weekCrawler2->text(),
        );
        $publishForm2 = $weekCrawler2->selectButton('Jetzt freigeben & benachrichtigen')->form();
        $forceResend2 = $publishForm2->get('force_resend');
        self::assertInstanceOf(ChoiceFormField::class, $forceResend2);
        $forceResend2->tick();
        $this->client->submit($publishForm2);
        self::assertResponseRedirects();

        $this->drainMailOutbox();
        $ownAreaEmails = $this->indexMessagesByRecipient(CapturingMailSender::capturedMessages());
        self::assertCount(3, $ownAreaEmails);
        self::assertArrayNotHasKey('charlie.scope@example.org', $ownAreaEmails);
        $this->assertStrictOneToOnePrivacy($ownAreaEmails, $allEmployeeEmails);

        $annaOwnArea = $ownAreaEmails['anna.scope@example.org'];
        foreach ([$annaOwnArea->textBody, (string) $annaOwnArea->htmlBody] as $body) {
            self::assertStringContainsString('Etage A', $body);
            self::assertStringContainsString('B.K.', $body);
            self::assertStringContainsString('08:30-15:30', $body);
            self::assertStringContainsString('09:00-13:00', $body); // Saturday Sommerfest!
            self::assertStringContainsString('Sa ', $body);
            self::assertStringContainsString('Abwesend', $body);
            // DSGVO & Area Isolation negative checks
            self::assertStringNotContainsString('Krank', $body);
            self::assertStringNotContainsString('Berta Krankheitsfall', $body);
            self::assertStringNotContainsString('Privat Berta', $body);
            self::assertStringNotContainsString('Sommerfest', $body); // Colleague's dayNote is stripped!
            self::assertStringNotContainsString('Etage B', $body);
            self::assertStringNotContainsString('D.Z.', $body);
            self::assertStringNotContainsString('11:00-17:00', $body);
        }

        // ------------------------------------------------------------------
        // STEP 3: Facility Leitung overrides to EntireFacility (allowed by Carrier)
        // ------------------------------------------------------------------
        CapturingMailSender::clearCaptured();
        $settingsUrl = sprintf('/facilities/%s/settings', $facility->getIdString());
        $settingsCrawler = $this->client->request('GET', $settingsUrl);
        self::assertResponseIsSuccessful();
        $settingsForm = $settingsCrawler->selectButton('Einstellungen speichern')->form([
            'schedule_publish_email_scope_override' => SchedulePublishEmailScope::EntireFacility->value,
        ]);
        $this->client->submit($settingsForm);
        self::assertResponseRedirects($settingsUrl);

        $weekCrawler3 = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Versandumfang: Gesamte Einrichtung (Kolleginnen anonymisiert, Einzel-E-Mails)',
            $weekCrawler3->text(),
        );
        $publishForm3 = $weekCrawler3->selectButton('Jetzt freigeben & benachrichtigen')->form();
        $forceResend3 = $publishForm3->get('force_resend');
        self::assertInstanceOf(ChoiceFormField::class, $forceResend3);
        $forceResend3->tick();
        $this->client->submit($publishForm3);
        self::assertResponseRedirects();

        $this->drainMailOutbox();
        $entireFacilityEmails = $this->indexMessagesByRecipient(CapturingMailSender::capturedMessages());
        self::assertCount(3, $entireFacilityEmails);
        $this->assertStrictOneToOnePrivacy($entireFacilityEmails, $allEmployeeEmails);

        $annaEntire = $entireFacilityEmails['anna.scope@example.org'];
        foreach ([$annaEntire->textBody, (string) $annaEntire->htmlBody] as $body) {
            self::assertStringContainsString('Etage A', $body);
            self::assertStringContainsString('Etage B', $body);
            self::assertStringContainsString('B.K.', $body);
            self::assertStringContainsString('D.Z.', $body);
            self::assertStringContainsString('11:00-17:00', $body);
            self::assertStringContainsString('Abwesend', $body);
            self::assertStringNotContainsString('Krank', $body);
            self::assertStringNotContainsString('Urlaub', $body);
            self::assertStringNotContainsString('Berta Krankheitsfall', $body);
            self::assertStringNotContainsString('Dora Zweitbereich', $body);
        }

        // ------------------------------------------------------------------
        // STEP 4: Carrier locks override (allow = false, scope = OwnOnly)
        //         -> Facility Settings shows read-only lock, forged POST rejected, publish enforces OwnOnly!
        // ------------------------------------------------------------------
        CapturingMailSender::clearCaptured();
        $this->loginUserWithMfa($admin);
        $carriersCrawler2 = $this->client->request('GET', '/carriers');
        self::assertResponseIsSuccessful();
        $lockForm = $carriersCrawler2->filter(sprintf('form[action="/carriers/%s/rename"]', $carrier->getIdString()))->form([
            'name' => 'Traeger Scope Test',
            'schedule_publish_email_scope' => SchedulePublishEmailScope::OwnOnly->value,
        ]);
        $lockOverrideCb = $lockForm->get('allow_facility_schedule_email_scope_override');
        self::assertInstanceOf(ChoiceFormField::class, $lockOverrideCb);
        $lockOverrideCb->untick();
        $this->client->submit($lockForm);
        self::assertResponseRedirects('/carriers');

        // Facility Settings shows read-only lock and NO editable select
        $this->loginUserWithMfa($leitung);
        $lockedSettingsCrawler = $this->client->request('GET', $settingsUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Festgelegt durch Traeger: Nur eigener Dienstplan (Datenschutz-Standard) (Abweichung durch Traeger deaktiviert)',
            $lockedSettingsCrawler->text(),
        );
        self::assertCount(0, $lockedSettingsCrawler->filter('#settings-schedule-publish-email-scope'));

        // Forged POST trying to force EntireFacility override is rejected server-side!
        $csrfToken = (string) $lockedSettingsCrawler->filter(sprintf('form[action="%s"] input[name="_token"]', $settingsUrl))->attr('value');
        $this->client->request('POST', $settingsUrl, [
            '_token' => $csrfToken,
            'name' => $facility->getName(),
            'type' => $facility->getType(),
            'planning_year' => (string) $facility->getPlanningYear(),
            'break_calculation_mode' => $facility->getBreakCalculationMode(),
            'default_view_detail_level' => (string) $facility->getDefaultViewDetailLevel(),
            'schedule_publish_email_scope_present' => '1',
            'schedule_publish_email_scope_override' => SchedulePublishEmailScope::EntireFacility->value,
        ]);
        self::assertResponseRedirects($settingsUrl);
        $afterForged = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('verbindlich durch den Traeger vorgegeben', $afterForged->text());

        // Publishing now strictly enforces Carrier's OwnOnly despite any prior stale override!
        $weekCrawler4 = $this->client->request('GET', $weekUrl);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(
            'Versandumfang: Nur eigener Dienstplan (Einzel-E-Mails)',
            $weekCrawler4->text(),
        );
        $publishForm4 = $weekCrawler4->selectButton('Jetzt freigeben & benachrichtigen')->form();
        $forceResend4 = $publishForm4->get('force_resend');
        self::assertInstanceOf(ChoiceFormField::class, $forceResend4);
        $forceResend4->tick();
        $this->client->submit($publishForm4);
        self::assertResponseRedirects();

        $this->drainMailOutbox();
        $lockedEmails = $this->indexMessagesByRecipient(CapturingMailSender::capturedMessages());
        self::assertCount(3, $lockedEmails);
        $this->assertStrictOneToOnePrivacy($lockedEmails, $allEmployeeEmails);

        $annaLocked = $lockedEmails['anna.scope@example.org'];
        self::assertStringContainsString('07:30-14:00', $annaLocked->textBody);
        self::assertStringNotContainsString('B.K.', $annaLocked->textBody);
        self::assertStringNotContainsString('D.Z.', $annaLocked->textBody);
        self::assertStringNotContainsString('08:30-15:30', $annaLocked->textBody);
    }

    /**
     * @param list<OutboundEmailMessage> $messages
     *
     * @return array<string, OutboundEmailMessage>
     */
    private function indexMessagesByRecipient(array $messages): array
    {
        $indexed = [];
        foreach ($messages as $message) {
            self::assertArrayNotHasKey($message->toEmail, $indexed, sprintf('Duplicate email sent to %s', $message->toEmail));
            $indexed[$message->toEmail] = $message;
        }

        return $indexed;
    }

    /**
     * Verifies 1-to-1 individual email privacy: each email has strictly 1 recipient address
     * and NEVER leaks any colleague's email address in headers, subject, textBody, or htmlBody.
     *
     * @param array<string, OutboundEmailMessage> $emailsByRecipient
     * @param list<string>                        $allEmployeeEmails
     */
    private function assertStrictOneToOnePrivacy(array $emailsByRecipient, array $allEmployeeEmails): void
    {
        foreach ($emailsByRecipient as $recipientEmail => $message) {
            self::assertSame($recipientEmail, $message->toEmail);
            self::assertStringNotContainsString(',', $message->toEmail);
            self::assertStringNotContainsString(';', $message->toEmail);

            foreach ($allEmployeeEmails as $otherEmail) {
                if ($otherEmail === $recipientEmail) {
                    continue;
                }

                self::assertStringNotContainsString($otherEmail, $message->subject);
                self::assertStringNotContainsString($otherEmail, $message->textBody);
                self::assertStringNotContainsString($otherEmail, (string) $message->htmlBody);
            }
        }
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
                notifications: false,
                requestDecisions: false,
                ownScheduleChanges: false,
                schedulePublish: true,
                passwordReset: false,
            ),
            updatedByDisplayName: 'Test Seed',
            now: new \DateTimeImmutable('2026-01-01 00:00:00', new \DateTimeZone('UTC')),
        );

        $repo->save($entity);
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
            planningYear: 2026,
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
