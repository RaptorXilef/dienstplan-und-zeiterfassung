<?php

declare(strict_types=1);

namespace App\Tests\Functional\Support;

use App\AbsenceRequests\Application\SelfSickReport\SubmitSelfSickReportCommand;
use App\AbsenceRequests\Application\SelfSickReport\SubmitSelfSickReportHandler;
use App\AbsenceRequests\Application\SubmitAbsenceRequest\SubmitAbsenceRequestCommand;
use App\AbsenceRequests\Application\SubmitAbsenceRequest\SubmitAbsenceRequestHandler;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Notifications\UserMailPreferences;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\LeadApproval\UpdateFacilityLeadApprovalSettingsCommand;
use App\Facility\Application\LeadApproval\UpdateFacilityLeadApprovalSettingsHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Application\DeleteUser\DeleteUserCommand;
use App\Identity\Application\DeleteUser\DeleteUserHandler;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\Retention\ProcessAccountRetentionCommand;
use App\Identity\Application\Retention\ProcessAccountRetentionHandler;
use App\Identity\Application\ToggleUserActive\ToggleUserActiveCommand;
use App\Identity\Application\ToggleUserActive\ToggleUserActiveHandler;
use App\Identity\Application\UpdateUser\UpdateUserCommand;
use App\Identity\Application\UpdateUser\UpdateUserHandler;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\MailOutboxEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\Support\Application\Port\SupportTagRepositoryInterface;
use App\Support\Application\Port\SupportTicketRepositoryInterface;
use App\Support\Domain\SupportTicketStatus;
use App\Support\Domain\SupportTicketUrgency;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketEntity;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\CapturingMailSender;
use App\Tests\Support\MutableClock;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\Uid\Uuid;

final class SupportTicketsAndAdminSilenceWorkflowTest extends DatabaseWebTestCase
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

    public function testAdminRoutineNotificationSilenceDefaultOffOptInAndEmergencyFallback(): void
    {
        $carrier = $this->createCarrier('Traeger Ruhe');
        $facility = $this->createFacility('Kita Ruhe', FacilityType::Kita, 2026, $carrier->getId());

        $empStaffId = StaffId::fromString('019b9000-0000-7000-8000-000000000001');
        $leadStaffId = StaffId::fromString('019b9000-0000-7000-8000-000000000002');
        $this->seedWorkspaceWithStaff($facility->getId(), 2026, [
            ['id' => $empStaffId, 'name' => 'Eva Mitarbeit'],
            ['id' => $leadStaffId, 'name' => 'Laura Leitung'],
        ]);

        $superAdmin = $this->createUser('superadmin-silence@kita-real.de', 'Superadmin Ruhe', 'SuperPass123!', UserRole::SuperAdmin);
        $admin = $this->createUser('admin-silence@kita-real.de', 'Admin Ruhe', 'AdminPass123!', UserRole::Admin);
        $leitung = $this->createUser(
            email: 'leitung-silence@kita-real.de',
            displayName: 'Laura Leitung',
            plainPassword: 'LeadPass123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $leadStaffId,
        );
        $employee = $this->createUser(
            email: 'eva-silence@kita-real.de',
            displayName: 'Eva Mitarbeit',
            plainPassword: 'EmpPass123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $empStaffId,
        );

        // Configure active facility mail + global mail so outbox entries would be created if recipients were notified
        $this->configureActiveMailConfig(MailScopeType::GlobalFallback, null, globalFallbackAllowed: false);
        $this->configureActiveMailConfig(MailScopeType::Facility, $facility->getIdString(), globalFallbackAllowed: false);

        // 1. Default OFF: Employee submits sick report -> Leitung receives In-App + mail_outbox, Admin & SuperAdmin receive 0!
        /** @var SubmitSelfSickReportHandler $sickHandler */
        $sickHandler = static::getContainer()->get(SubmitSelfSickReportHandler::class);
        $sickHandler->handle(new SubmitSelfSickReportCommand(
            facilityId: $facility->getId(),
            sickLeaveType: SickLeaveType::KrankMitAttest,
            startDateIso: '2026-06-08',
            endDateIso: '2026-06-09',
            actor: $employee,
        ));

        /** @var NotificationRepositoryInterface $notificationRepository */
        $notificationRepository = static::getContainer()->get(NotificationRepositoryInterface::class);
        self::assertCount(1, $notificationRepository->findForUser($leitung->getId()));
        self::assertCount(0, $notificationRepository->findForUser($admin->getId()));
        self::assertCount(0, $notificationRepository->findForUser($superAdmin->getId()));
        self::assertSame(1, $this->countOutboxForRecipient($leitung->getEmail()));
        self::assertSame(0, $this->countOutboxForRecipient($admin->getEmail()));
        self::assertSame(0, $this->countOutboxForRecipient($superAdmin->getEmail()));

        // 2. Non-admin does NOT see the admin opt-in toggle on /account/security and cannot enable it
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('receive_admin_facility_notifications', (string) $this->client->getResponse()->getContent());

        // 3. Admin enables opt-in toggle on /account/security -> only that admin receives routine facility notifications
        $this->loginUserWithMfa($admin);
        $adminSecCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Operative Einrichtungs-Benachrichtigungen auch als Admin erhalten (Test-/Kontrollmodus)', (string) $this->client->getResponse()->getContent());

        $secForm = $adminSecCrawler->selectButton('E-Mail-Einstellungen speichern')->form();
        $optInField = $secForm->get('receive_admin_facility_notifications');
        self::assertInstanceOf(ChoiceFormField::class, $optInField);
        $optInField->tick();
        $this->client->submit($secForm);
        self::assertResponseRedirects('/account/security');

        $sickHandler->handle(new SubmitSelfSickReportCommand(
            facilityId: $facility->getId(),
            sickLeaveType: SickLeaveType::KrankMitAttest,
            startDateIso: '2026-06-15',
            endDateIso: '2026-06-15',
            actor: $employee,
        ));

        self::assertCount(1, $notificationRepository->findForUser($admin->getId()));
        self::assertSame(1, $this->countOutboxForRecipient($admin->getEmail()));
        self::assertCount(0, $notificationRepository->findForUser($superAdmin->getId()));
        self::assertSame(0, $this->countOutboxForRecipient($superAdmin->getEmail()));

        // 4. Emergency Fallback STILL reaches SuperAdmin even though SuperAdmin routine opt-in is OFF!
        $carrierApprover = $this->createUser(
            email: 'carrier-approver@kita-real.de',
            displayName: 'Traeger Freigeber',
            plainPassword: 'CarPass123!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
        );

        /** @var UpdateFacilityLeadApprovalSettingsHandler $leadApprovalSettingsHandler */
        $leadApprovalSettingsHandler = static::getContainer()->get(UpdateFacilityLeadApprovalSettingsHandler::class);
        $leadApprovalSettingsHandler->handle(new UpdateFacilityLeadApprovalSettingsCommand(
            actor: $superAdmin,
            facilityId: $facility->getId(),
            leadApprovalRequired: true,
            approverUserIds: [$carrierApprover->getId()],
        ));

        // Deactivating the sole approver triggers emergency fallback to system admins
        /** @var ToggleUserActiveHandler $toggleActiveHandler */
        $toggleActiveHandler = static::getContainer()->get(ToggleUserActiveHandler::class);
        $toggleActiveHandler->handle(new ToggleUserActiveCommand(
            actor: $superAdmin,
            targetUserId: $carrierApprover->getId(),
            active: false,
            reason: 'Ausgeschieden',
        ));

        /** @var SubmitAbsenceRequestHandler $absenceHandler */
        $absenceHandler = static::getContainer()->get(SubmitAbsenceRequestHandler::class);
        $absenceHandler->handle(new SubmitAbsenceRequestCommand(
            facilityId: $facility->getId(),
            type: AbsenceRequestType::Urlaub,
            startDateIso: '2026-07-06',
            endDateIso: '2026-07-07',
            startTime: null,
            endTime: null,
            employeeNote: 'Sommerurlaub Leitung',
            actor: $leitung,
        ));

        /** @var NotificationRepositoryInterface $freshNotificationRepository */
        $freshNotificationRepository = static::getContainer()->get(NotificationRepositoryInterface::class);
        $superAdminNotifs = $freshNotificationRepository->findForUser($superAdmin->getId());
        self::assertCount(1, $superAdminNotifs);
        self::assertSame(NotificationType::LeadApprovalEmergencyFallback, $superAdminNotifs[0]->getType());
    }

    public function testSupportSubmissionRbacKioskFirewallSharedStatusAssignmentTagsAndMailOutbox(): void
    {
        $carrier = $this->createCarrier('Traeger Support');
        $facility = $this->createKioskEnabledFacility('Kita Support', 'kita-support', $carrier->getId());

        $empAStaffId = StaffId::fromString('019b9000-0000-7000-8000-000000000011');
        $empBStaffId = StaffId::fromString('019b9000-0000-7000-8000-000000000012');
        $this->seedWorkspaceWithStaff($facility->getId(), 2026, [
            ['id' => $empAStaffId, 'name' => 'Mia Melder'],
            ['id' => $empBStaffId, 'name' => 'Ben Zweitmelder'],
        ]);

        $superAdmin = $this->createUser('superadmin-sup@kita-real.de', 'Superadmin Eins', 'SuperPass123!', UserRole::SuperAdmin);
        $adminA = $this->createUser('admin-a-sup@kita-real.de', 'Admin Alpha', 'AdminPass123!', UserRole::Admin);
        $adminB = $this->createUser('admin-b-sup@kita-real.de', 'Admin Beta', 'AdminPass123!', UserRole::Admin);
        $adminNoMail = $this->createUser('admin-nomail@kita-real.de', 'Admin Ohne Mail', 'AdminPass123!', UserRole::Admin);
        $leitung = $this->createUser('leitung-sup@kita-real.de', 'Leitung Support', 'LeadPass123!', UserRole::Leitung, facilityId: $facility->getId());
        $regional = $this->createUser('regional-sup@kita-real.de', 'Regional Support', 'RegPass123!', UserRole::RegionalLead, carrierId: $carrier->getId(), regionalFacilityIds: [$facility->getId()]);
        $carrierUser = $this->createUser('carrier-sup@kita-real.de', 'Traeger Support', 'CarPass123!', UserRole::Carrier, carrierId: $carrier->getId());
        $empA = $this->createUser('mia-sup@kita-real.de', 'Mia Melder', 'EmpPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $empAStaffId);
        $empB = $this->createUser('ben-sup@kita-real.de', 'Ben Zweitmelder', 'EmpPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $empBStaffId);

        // Disable support ticket emails for adminNoMail via preferences
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedNoMail = $userRepo->findById($adminNoMail->getId());
        self::assertNotNull($reloadedNoMail);
        $reloadedNoMail->setMailPreferences(new UserMailPreferences(
            receiveNotificationEmails: true,
            receiveRequestDecisionEmails: true,
            receiveOwnScheduleChangeEmails: true,
            receiveSchedulePublishEmail: false,
            receiveSupportTicketEmails: false,
        ));
        $userRepo->save($reloadedNoMail);

        // Configure global system mail with globalFallbackAllowed = false (Support mails MUST still send via isSystemLevelMail=true!)
        $this->configureActiveMailConfig(MailScopeType::GlobalFallback, null, globalFallbackAllowed: false);

        // 1. Kiosk Hard Firewall: Kiosk PIN session gets 403 on /support and /admin/support and has 0 /support links
        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $empA->getEmail(),
            'password' => 'EmpPass123!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '2468',
            'pin_confirm' => '2468',
        ]));
        $pinCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $empA->getIdString(),
            'pin' => '2468',
        ]));
        self::assertResponseRedirects($punchUrl);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('/support', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/support');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/support');
        self::assertResponseStatusCodeSame(403);

        // Exit kiosk session cleanly before continuing with regular authenticated user sessions
        $this->client->getCookieJar()->clear();

        // 2. Non-admin roles can access /support, get 403 on /admin/support, and see no admin Support-Tickets link
        foreach ([$empA, $leitung, $regional, $carrierUser] as $nonAdminUser) {
            $this->loginUserWithMfa($nonAdminUser);
            $this->client->request('GET', '/support');
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('/admin/support', (string) $this->client->getResponse()->getContent());

            $this->client->request('GET', '/admin/support');
            self::assertResponseStatusCodeSame(403);
        }

        // 3. Employee A submits a ticket with query/token in ?from= -> strictly sanitized
        $this->loginUserWithMfa($empA);
        $supportCrawler = $this->client->request('GET', '/support?from=/schedule/week?token=secret123#top');
        self::assertResponseIsSuccessful();
        $submitForm = $supportCrawler->selectButton('Meldung absenden')->form([
            'category' => 'bug',
            'urgency' => 'normal',
            'subject' => 'Wochenplan druckt leere Zeile',
            'description' => 'Beim PDF-Export fehlt die letzte Schichtzeile am Freitag.',
        ]);
        self::assertSame('/schedule/week', $submitForm['context_route']->getValue());
        $this->client->submit($submitForm);
        self::assertResponseRedirects('/support');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Wochenplan druckt leere Zeile', (string) $this->client->getResponse()->getContent());

        // Employee B submits a second ticket -> cannot see Employee A's ticket
        $this->loginUserWithMfa($empB);
        $supportCrawlerB = $this->client->request('GET', '/support');
        self::assertResponseIsSuccessful();
        $htmlB = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Wochenplan druckt leere Zeile', $htmlB);

        $this->client->submit($supportCrawlerB->selectButton('Meldung absenden')->form([
            'category' => 'feature',
            'urgency' => 'low',
            'subject' => 'Tastenkuerzel fuer Kalender',
            'description' => 'Ein Pfeiltasten-Kuerzel waere hilfreich.',
            'context_route' => 'https://evil.example/steal',
        ]));
        self::assertResponseRedirects('/support');

        /** @var SupportTicketRepositoryInterface $ticketRepo */
        $ticketRepo = static::getContainer()->get(SupportTicketRepositoryInterface::class);
        $empATickets = $ticketRepo->findForReporter($empA->getId());
        self::assertCount(1, $empATickets);
        $ticketA = $empATickets[0];
        self::assertSame('/schedule/week', $ticketA->getContextRoute());

        $empBTickets = $ticketRepo->findForReporter($empB->getId());
        self::assertCount(1, $empBTickets);
        $ticketB = $empBTickets[0];
        self::assertNull($ticketB->getContextRoute(), 'External URLs must be rejected by route sanitizer.');

        // Verify Admins received In-App notifications & mail_outbox honored receiveSupportTicketEmails even with globalFallbackAllowed=false
        /** @var NotificationRepositoryInterface $notifRepo */
        $notifRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        self::assertCount(2, $notifRepo->findForUser($adminA->getId(), onlyUnread: true));
        self::assertCount(2, $notifRepo->findForUser($adminB->getId(), onlyUnread: true));
        self::assertCount(2, $notifRepo->findForUser($superAdmin->getId(), onlyUnread: true));
        self::assertCount(2, $notifRepo->findForUser($adminNoMail->getId(), onlyUnread: true));

        self::assertSame(2, $this->countOutboxForRecipient($adminA->getEmail()));
        self::assertSame(2, $this->countOutboxForRecipient($adminB->getEmail()));
        self::assertSame(2, $this->countOutboxForRecipient($superAdmin->getEmail()));
        self::assertSame(0, $this->countOutboxForRecipient($adminNoMail->getEmail()));

        // 4. Shared Status (Single Source of Truth): Admin A sets ticket A to In Arbeit
        $this->loginUserWithMfa($adminA);
        $detailCrawlerA = $this->client->request('GET', '/admin/support/'.$ticketA->getId());
        self::assertResponseIsSuccessful();
        $this->client->submit($detailCrawlerA->selectButton('Aenderungen speichern')->form([
            'status' => SupportTicketStatus::InProgress->value,
            'urgency' => SupportTicketUrgency::Normal->value,
            'assigned_admin_user_id' => $adminA->getIdString(),
            'new_tags' => 'Wochenplan',
            'internal_note' => 'STRENG GEHEIME ADMIN NOTIZ 42',
            'reporter_reply' => 'Wir pruefen den Druckfehler gerade.',
        ]));
        self::assertResponseRedirects('/admin/support/'.$ticketA->getId());

        // Admin B immediately sees "In Arbeit - Admin Alpha" on /admin/support
        $this->loginUserWithMfa($adminB);
        $this->client->request('GET', '/admin/support');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('In Arbeit - Admin Alpha', (string) $this->client->getResponse()->getContent());

        // 5. Admin A assigns Ticket B (Low) and Ticket A (Critical) to Admin B with multiple tags (existing + new)
        /** @var SupportTagRepositoryInterface $tagRepo */
        $tagRepo = static::getContainer()->get(SupportTagRepositoryInterface::class);
        $wochenplanTag = $tagRepo->findBySlug('wochenplan');
        self::assertNotNull($wochenplanTag);

        $this->loginUserWithMfa($adminA);
        $detailCrawlerB = $this->client->request('GET', '/admin/support/'.$ticketB->getId());
        $this->client->submit($detailCrawlerB->selectButton('Aenderungen speichern')->form([
            'status' => SupportTicketStatus::Open->value,
            'urgency' => SupportTicketUrgency::Low->value,
            'assigned_admin_user_id' => $adminB->getIdString(),
            'new_tags' => 'Kalender',
            'internal_note' => '',
            'reporter_reply' => '',
        ]));
        self::assertResponseRedirects('/admin/support/'.$ticketB->getId());

        $detailCrawlerA2 = $this->client->request('GET', '/admin/support/'.$ticketA->getId());
        $updateFormA2 = $detailCrawlerA2->selectButton('Aenderungen speichern')->form();
        $updateFormA2['status'] = SupportTicketStatus::InProgress->value;
        $updateFormA2['urgency'] = SupportTicketUrgency::Critical->value;
        $updateFormA2['assigned_admin_user_id'] = $adminB->getIdString();
        $updateFormA2['new_tags'] = 'PDF-Export, Dark Mode';
        $updateFormA2['internal_note'] = 'STRENG GEHEIME ADMIN NOTIZ 42';
        $updateFormA2['reporter_reply'] = 'Korrektur ist in Arbeit und folgt heute.';
        $this->client->submit($updateFormA2);
        self::assertResponseRedirects('/admin/support/'.$ticketA->getId());

        // Verify Reporter A sees reporter_reply and NEVER internal_note!
        $this->loginUserWithMfa($empA);
        $this->client->request('GET', '/support');
        self::assertResponseIsSuccessful();
        $reporterHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Korrektur ist in Arbeit und folgt heute.', $reporterHtml);
        self::assertStringNotContainsString('STRENG GEHEIME ADMIN NOTIZ 42', $reporterHtml);

        // 6. Admin B opens /notifications -> sees priority card "Mir zugeordnete Support-Meldungen" sorted Critical BEFORE Low!
        $this->loginUserWithMfa($adminB);
        $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        $notifHtmlB = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Mir zugeordnete Support-Meldungen', $notifHtmlB);
        $posCritical = strpos($notifHtmlB, 'Wochenplan druckt leere Zeile');
        $posLow = strpos($notifHtmlB, 'Tastenkuerzel fuer Kalender');
        self::assertIsInt($posCritical);
        self::assertIsInt($posLow);
        self::assertLessThan($posLow, $posCritical, 'Critical assigned ticket must appear above Low assigned ticket.');

        // 7. Admin B filters /admin/support by tag + urgency + assignee=mine
        $pdfTag = $tagRepo->findBySlug('pdf-export');
        self::assertNotNull($pdfTag);
        $this->client->request('GET', sprintf(
            '/admin/support?status=active&urgency=critical&assignee=mine&tags[]=%s&tags[]=%s',
            $wochenplanTag->getId(),
            $pdfTag->getId(),
        ));
        self::assertResponseIsSuccessful();
        $filteredHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Wochenplan druckt leere Zeile', $filteredHtml);
        self::assertStringNotContainsString('Tastenkuerzel fuer Kalender', $filteredHtml);

        // 8. Admin B marks Ticket A as Erledigt -> resolved for Admin A too AND Admin A's unread notifications for Ticket A are marked read!
        $detailCrawlerBResolves = $this->client->request('GET', '/admin/support/'.$ticketA->getId());
        $resolveForm = $detailCrawlerBResolves->selectButton('Aenderungen speichern')->form();
        $resolveForm['status'] = SupportTicketStatus::Resolved->value;
        $resolveForm['reporter_reply'] = 'Der PDF-Druckfehler wurde behoben.';
        $this->client->submit($resolveForm);
        self::assertResponseRedirects('/admin/support/'.$ticketA->getId());

        // Admin A's unread count dropped from 2 to 1 (Ticket A notification cleared automatically!)
        $unreadAdminA = $notifRepo->findForUser($adminA->getId(), onlyUnread: true);
        self::assertCount(1, $unreadAdminA);
        self::assertSame($ticketB->getId(), $unreadAdminA[0]->getReferenceId());

        // Admin A sees Ticket A as Erledigt on /admin/support?status=resolved
        $this->loginUserWithMfa($adminA);
        $this->client->request('GET', '/admin/support?status=resolved');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Wochenplan druckt leere Zeile', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Erledigt', (string) $this->client->getResponse()->getContent());

        // Reporter A received SupportTicketResolved notification (still unread!)
        $empANotifs = $notifRepo->findForUser($empA->getId(), onlyUnread: true);
        self::assertCount(1, $empANotifs);
        self::assertSame(NotificationType::SupportTicketResolved, $empANotifs[0]->getType());
    }

    public function testGdprCleanupAnonymizesReporterAndClearsStaleAdminReferences(): void
    {
        $carrier = $this->createCarrier('Traeger DSGVO');
        $facility = $this->createFacility('Kita DSGVO', FacilityType::Kita, 2026, $carrier->getId());

        $superAdmin = $this->createUser('superadmin-gdpr@kita-real.de', 'Superadmin DSGVO', 'SuperPass123!', UserRole::SuperAdmin);
        $adminToDeactivate = $this->createUser('admin-deact@kita-real.de', 'Admin Weg', 'AdminPass123!', UserRole::Admin);
        $adminToDemote = $this->createUser('admin-demote@kita-real.de', 'Admin Herabgestuft', 'AdminPass123!', UserRole::Admin);
        $reporterToDelete = $this->createUser('melder-del@kita-real.de', 'Melder Geloescht', 'EmpPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId());
        $reporterToAnonymize = $this->createUser('melder-anon@kita-real.de', 'Melder Anon', 'EmpPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId());

        // Reporter 1 submits ticket -> assigned to adminToDeactivate + set In Arbeit
        $this->loginUserWithMfa($reporterToDelete);
        $crawler1 = $this->client->request('GET', '/support');
        $this->client->submit($crawler1->selectButton('Meldung absenden')->form([
            'category' => 'bug',
            'urgency' => 'high',
            'subject' => 'Ticket fuer Loeschtest',
            'description' => 'Beschreibung bleibt als Bug-Historie erhalten.',
        ]));

        // Reporter 2 submits ticket -> assigned to adminToDemote
        $this->loginUserWithMfa($reporterToAnonymize);
        $crawler2 = $this->client->request('GET', '/support');
        $this->client->submit($crawler2->selectButton('Meldung absenden')->form([
            'category' => 'usability',
            'urgency' => 'normal',
            'subject' => 'Ticket fuer Retention-Anonymisierung',
            'description' => 'Auch nach Aufbewahrungsfrist anonym erhalten.',
        ]));

        /** @var SupportTicketRepositoryInterface $ticketRepo */
        $ticketRepo = static::getContainer()->get(SupportTicketRepositoryInterface::class);
        $ticket1 = $ticketRepo->findForReporter($reporterToDelete->getId())[0];
        $ticket2 = $ticketRepo->findForReporter($reporterToAnonymize->getId())[0];

        // Assign Ticket 1 to adminToDeactivate (In Arbeit) and Ticket 2 to adminToDemote (In Arbeit)
        $this->loginUserWithMfa($adminToDeactivate);
        $d1 = $this->client->request('GET', '/admin/support/'.$ticket1->getId());
        $this->client->submit($d1->selectButton('Aenderungen speichern')->form([
            'status' => SupportTicketStatus::InProgress->value,
            'urgency' => SupportTicketUrgency::High->value,
            'assigned_admin_user_id' => $adminToDeactivate->getIdString(),
            'new_tags' => '',
            'internal_note' => '',
            'reporter_reply' => '',
        ]));

        $this->loginUserWithMfa($adminToDemote);
        $d2 = $this->client->request('GET', '/admin/support/'.$ticket2->getId());
        $this->client->submit($d2->selectButton('Aenderungen speichern')->form([
            'status' => SupportTicketStatus::InProgress->value,
            'urgency' => SupportTicketUrgency::Normal->value,
            'assigned_admin_user_id' => $adminToDemote->getIdString(),
            'new_tags' => '',
            'internal_note' => '',
            'reporter_reply' => '',
        ]));

        // 1. Delete reporterToDelete -> Ticket 1 stays intact, reporter PII nulled, UI shows "Geloeschtes Konto"
        /** @var DeleteUserHandler $deleteUserHandler */
        $deleteUserHandler = static::getContainer()->get(DeleteUserHandler::class);
        $deleteUserHandler->handle(new DeleteUserCommand(
            actor: $superAdmin,
            targetUserId: $reporterToDelete->getId(),
        ));

        // 2. Deactivate adminToDeactivate -> assigned_admin_user_id & in_progress_by_user_id cleared on Ticket 1
        /** @var ToggleUserActiveHandler $toggleActiveHandler */
        $toggleActiveHandler = static::getContainer()->get(ToggleUserActiveHandler::class);
        $toggleActiveHandler->handle(new ToggleUserActiveCommand(
            actor: $superAdmin,
            targetUserId: $adminToDeactivate->getId(),
            active: false,
            reason: 'Ausgeschieden',
        ));

        // 3. Demote adminToDemote to Mitarbeiter -> assigned_admin_user_id & in_progress_by_user_id cleared on Ticket 2
        /** @var UpdateUserHandler $updateUserHandler */
        $updateUserHandler = static::getContainer()->get(UpdateUserHandler::class);
        $updateUserHandler->handle(new UpdateUserCommand(
            actor: $superAdmin,
            targetUserId: $adminToDemote->getId(),
            displayName: 'Admin Herabgestuft',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        ));

        // 4. Retention anonymization of reporterToAnonymize -> Ticket 2 reporter PII nulled
        $toggleActiveHandler->handle(new ToggleUserActiveCommand(
            actor: $superAdmin,
            targetUserId: $reporterToAnonymize->getId(),
            active: false,
            reason: 'Austritt',
            scheduledDeletionAt: new \DateTimeImmutable('2026-01-01', new \DateTimeZone('UTC')),
        ));
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-01 10:00:00', new \DateTimeZone('UTC')));

        /** @var ProcessAccountRetentionHandler $retentionHandler */
        $retentionHandler = static::getContainer()->get(ProcessAccountRetentionHandler::class);
        $retentionHandler->handle(new ProcessAccountRetentionCommand(
            actor: $superAdmin,
            dryRun: false,
            source: 'test',
        ));

        $this->entityManager->clear();

        $reloaded1 = $this->entityManager->find(SupportTicketEntity::class, $ticket1->getId());
        self::assertNotNull($reloaded1);
        self::assertNull($reloaded1->getReporterUserIdString());
        self::assertNull($reloaded1->getReporterNameSnapshot());
        self::assertNull($reloaded1->getAssignedAdminUserIdString());
        self::assertNull($reloaded1->getInProgressByUserIdString());

        $reloaded2 = $this->entityManager->find(SupportTicketEntity::class, $ticket2->getId());
        self::assertNotNull($reloaded2);
        self::assertNull($reloaded2->getReporterUserIdString());
        self::assertNull($reloaded2->getReporterNameSnapshot());
        self::assertNull($reloaded2->getAssignedAdminUserIdString());
        self::assertNull($reloaded2->getInProgressByUserIdString());

        // SuperAdmin views /admin/support -> renders "Geloeschtes Konto" (never the deleted user's name!)
        $this->loginUserWithMfa($superAdmin);
        $this->client->request('GET', '/admin/support');
        self::assertResponseIsSuccessful();
        $adminHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Geloeschtes Konto', $adminHtml);
        self::assertStringNotContainsString('Melder Geloescht', $adminHtml);
        self::assertStringNotContainsString('Melder Anon', $adminHtml);
    }

    /**
     * @param list<array{id: StaffId, name: string}> $staffRows
     */
    private function seedWorkspaceWithStaff(FacilityId $facilityId, int $year, array $staffRows): void
    {
        $members = [];
        $order = 0;
        foreach ($staffRows as $row) {
            $members[] = new StaffMemberRecord(
                id: $row['id'],
                displayName: $row['name'],
                personnelNumber: 'M-'.($order + 1),
                areaId: null,
                isMinor: false,
                weeklyWorkDays: 5,
                weeklyHours: 39.0,
                annualLeaveDays: 30.0,
                carryoverLeaveDays: 0.0,
                overtimeCarryoverMinutes: 0,
                azvDays: 0.0,
                regenerationDays: 0.0,
                sortOrder: $order,
                isActive: true,
            );
            ++$order;
        }

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: $year,
            facilityName: 'Test Facility',
            facilityType: FacilityType::Kita->value,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: $members,
        ));
    }

    private function createKioskEnabledFacility(string $name, string $kioskCode, ?CarrierId $carrierId = null): FacilityEntity
    {
        $facility = $this->createFacility($name, FacilityType::Kita, 2026, $carrierId);

        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $name,
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 2,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::Schedule,
            kioskCode: $kioskCode,
            updateKioskCode: true,
        ));

        return $facility;
    }

    private function configureActiveMailConfig(MailScopeType $scopeType, ?string $targetId, bool $globalFallbackAllowed): void
    {
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);

        $now = new \DateTimeImmutable('2026-04-01 08:00:00', new \DateTimeZone('UTC'));
        $entity = new MailConfigurationEntity(
            id: Uuid::v7()->toRfc4122(),
            scopeType: $scopeType,
            scopeTargetId: $targetId,
            isActive: true,
            globalFallbackAllowed: $globalFallbackAllowed,
            driver: MailDriverType::Smtp,
            fromEmail: 'noreply@kita-real.de',
            fromName: 'Dienstplan System',
            replyToEmail: null,
            settings: new MailTransportSettings(
                smtpHost: 'smtp.kita-real.de',
                smtpPort: 587,
                smtpEncryption: 'tls',
                smtpUsername: 'mailer',
            ),
            encryptedSecretsJson: $codec->encrypt(new MailSecretCredentials(smtpPassword: 'secret-test-password')),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: true,
                passwordReset: true,
            ),
            updatedByDisplayName: 'Test Admin',
            now: $now,
        );
        $repo->save($entity);
    }

    private function countOutboxForRecipient(string $email): int
    {
        $count = $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(o.id)')
            ->from(MailOutboxEntity::class, 'o')
            ->where('o.recipientEmail = :email')
            ->setParameter('email', strtolower($email))
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }
}
