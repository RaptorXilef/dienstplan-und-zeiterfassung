<?php

declare(strict_types=1);

namespace App\Tests\Functional\Support;

use App\AbsenceRequests\Application\RemoteWork\SubmitRemoteWorkRequestCommand;
use App\AbsenceRequests\Application\RemoteWork\SubmitRemoteWorkRequestHandler;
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
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\MailOutboxEntity;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\Support\Application\Port\SupportTagRepositoryInterface;
use App\Support\Application\Port\SupportTicketRepositoryInterface;
use App\Support\Domain\SupportTicketMessageAuthorSide;
use App\Support\Domain\SupportTicketStatus;
use App\Support\Domain\SupportTicketUrgency;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketEntity;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketMessageEntity;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\CapturingMailSender;
use App\Tests\Support\MutableClock;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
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

        // Art. 9 DSGVO (S1-01): Even with opt-in ON, out-of-facility global Admins NEVER receive sick reports!
        $sickHandler->handle(new SubmitSelfSickReportCommand(
            facilityId: $facility->getId(),
            sickLeaveType: SickLeaveType::KrankMitAttest,
            startDateIso: '2026-06-15',
            endDateIso: '2026-06-15',
            actor: $employee,
        ));
        self::assertCount(0, $notificationRepository->findForUser($admin->getId()));
        self::assertSame(0, $this->countOutboxForRecipient($admin->getEmail()));

        // Routine non-health facility notification (remote-work request) DOES reach opt-in Admin, still NOT SuperAdmin!
        /** @var SubmitRemoteWorkRequestHandler $remoteWorkHandler */
        $remoteWorkHandler = static::getContainer()->get(SubmitRemoteWorkRequestHandler::class);
        $remoteWorkHandler->handle(new SubmitRemoteWorkRequestCommand(
            facilityId: $facility->getId(),
            reason: 'Homeoffice Routine-Antrag',
            actor: $employee,
        ));

        /** @var NotificationRepositoryInterface $freshNotificationRepo */
        $freshNotificationRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        self::assertCount(1, $freshNotificationRepo->findForUser($admin->getId()));
        self::assertSame(1, $this->countOutboxForRecipient($admin->getEmail()));
        self::assertCount(0, $freshNotificationRepo->findForUser($superAdmin->getId()));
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
        $setupPunchCrawler = $this->client->followRedirect();
        $this->client->submit($setupPunchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        $pinCrawler = $this->client->followRedirect();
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
        self::assertSame('/schedule/week', $this->getFormFieldValue($submitForm, 'context_route'));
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
        ]));
        self::assertResponseRedirects('/admin/support/'.$ticketA->getId());

        $detailCrawlerAMsg = $this->client->request('GET', '/admin/support/'.$ticketA->getId());
        $this->client->submit($detailCrawlerAMsg->selectButton('Nachricht an Melder senden')->form([
            'body' => 'Wir pruefen den Druckfehler gerade.',
        ]));
        self::assertResponseRedirects('/admin/support/'.$ticketA->getId().'#messages');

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
        ]));
        self::assertResponseRedirects('/admin/support/'.$ticketB->getId());

        $detailCrawlerA2 = $this->client->request('GET', '/admin/support/'.$ticketA->getId());
        $updateFormA2 = $detailCrawlerA2->selectButton('Aenderungen speichern')->form();
        $updateFormA2['status'] = SupportTicketStatus::InProgress->value;
        $updateFormA2['urgency'] = SupportTicketUrgency::Critical->value;
        $updateFormA2['assigned_admin_user_id'] = $adminB->getIdString();
        $updateFormA2['new_tags'] = 'PDF-Export, Dark Mode';
        $updateFormA2['internal_note'] = 'STRENG GEHEIME ADMIN NOTIZ 42';
        $this->client->submit($updateFormA2);
        self::assertResponseRedirects('/admin/support/'.$ticketA->getId());

        $detailCrawlerA2Msg = $this->client->request('GET', '/admin/support/'.$ticketA->getId());
        $this->client->submit($detailCrawlerA2Msg->selectButton('Nachricht an Melder senden')->form([
            'body' => 'Korrektur ist in Arbeit und folgt heute.',
        ]));
        self::assertResponseRedirects('/admin/support/'.$ticketA->getId().'#messages');

        // Verify Reporter A sees canonical admin message and NEVER internal_note!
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
        $resolvedNotifs = array_values(array_filter(
            $empANotifs,
            static fn (NotificationEntity $n): bool => $n->getType() === NotificationType::SupportTicketResolved,
        ));
        self::assertCount(1, $resolvedNotifs);
    }

    public function testGdprCleanupAnonymizesReporterAndClearsStaleAdminReferences(): void
    {
        $carrier = $this->createCarrier('Traeger DSGVO');
        $facility = $this->createFacility('Kita DSGVO', FacilityType::Kita, 2026, $carrier->getId());

        $superAdmin = $this->createUser('superadmin-gdpr@kita-real.de', 'Superadmin DSGVO', 'SuperPass123!', UserRole::SuperAdmin);
        $adminToDeactivate = $this->createUser('admin-deact@kita-real.de', 'Admin Weg', 'AdminPass123!', UserRole::Admin);
        $adminToDemote = $this->createUser('admin-demote@kita-real.de', 'Admin Herabgestuft', 'AdminPass123!', UserRole::Admin);
        $adminToDelete = $this->createUser('admin-del@kita-real.de', 'Admin Geloescht', 'AdminPass123!', UserRole::Admin);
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
        ]));

        $this->loginUserWithMfa($adminToDemote);
        $d2 = $this->client->request('GET', '/admin/support/'.$ticket2->getId());
        $this->client->submit($d2->selectButton('Aenderungen speichern')->form([
            'status' => SupportTicketStatus::InProgress->value,
            'urgency' => SupportTicketUrgency::Normal->value,
            'assigned_admin_user_id' => $adminToDemote->getIdString(),
            'new_tags' => '',
            'internal_note' => '',
        ]));

        // Post chat messages from deleted admin, deleted reporter, and retention-anonymized reporter
        $this->loginUserWithMfa($adminToDelete);
        $msgDetail1 = $this->client->request('GET', '/admin/support/'.$ticket1->getId());
        $this->client->submit($msgDetail1->selectButton('Nachricht an Melder senden')->form([
            'body' => 'Rueckfrage von Admin Geloescht bleibt erhalten.',
        ]));

        $this->loginUserWithMfa($reporterToDelete);
        $repCrawler1 = $this->client->request('GET', '/support');
        $this->client->submit($repCrawler1->selectButton('Antwort senden')->form([
            'body' => 'Antwort von Melder Geloescht bleibt erhalten.',
        ]));

        $this->loginUserWithMfa($reporterToAnonymize);
        $repCrawler2 = $this->client->request('GET', '/support');
        $this->client->submit($repCrawler2->selectButton('Antwort senden')->form([
            'body' => 'Antwort von Melder Anon bleibt erhalten.',
        ]));

        // 1. Delete reporterToDelete and adminToDelete -> Ticket 1 + messages stay intact, PII nulled
        /** @var DeleteUserHandler $deleteUserHandler */
        $deleteUserHandler = static::getContainer()->get(DeleteUserHandler::class);
        $deleteUserHandler->handle(new DeleteUserCommand(
            actor: $superAdmin,
            targetUserId: $reporterToDelete->getId(),
        ));
        $deleteUserHandler->handle(new DeleteUserCommand(
            actor: $superAdmin,
            targetUserId: $adminToDelete->getId(),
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

        // Verify support_ticket_messages PII was nulled while preserving conversation history
        $ticket1Messages = $ticketRepo->findMessagesByTicketIds([$ticket1->getId()])[$ticket1->getId()] ?? [];
        self::assertCount(2, $ticket1Messages);
        foreach ($ticket1Messages as $msg) {
            self::assertNull($msg->getAuthorUserIdString());
            self::assertNull($msg->getAuthorNameSnapshot());
        }
        self::assertSame(SupportTicketMessageAuthorSide::Admin, $ticket1Messages[0]->getAuthorSide());
        self::assertSame('Rueckfrage von Admin Geloescht bleibt erhalten.', $ticket1Messages[0]->getBody());
        self::assertSame(SupportTicketMessageAuthorSide::Reporter, $ticket1Messages[1]->getAuthorSide());
        self::assertSame('Antwort von Melder Geloescht bleibt erhalten.', $ticket1Messages[1]->getBody());

        $ticket2Messages = $ticketRepo->findMessagesByTicketIds([$ticket2->getId()])[$ticket2->getId()] ?? [];
        self::assertCount(1, $ticket2Messages);
        self::assertNull($ticket2Messages[0]->getAuthorUserIdString());
        self::assertNull($ticket2Messages[0]->getAuthorNameSnapshot());
        self::assertSame('Antwort von Melder Anon bleibt erhalten.', $ticket2Messages[0]->getBody());

        // SuperAdmin views /admin/support and ticket detail -> renders "Geloeschtes Konto" (never deleted users' names!)
        $this->loginUserWithMfa($superAdmin);
        $this->client->request('GET', '/admin/support');
        self::assertResponseIsSuccessful();
        $adminHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Geloeschtes Konto', $adminHtml);
        self::assertStringNotContainsString('Melder Geloescht', $adminHtml);
        self::assertStringNotContainsString('Melder Anon', $adminHtml);

        $this->client->request('GET', '/admin/support/'.$ticket1->getId());
        self::assertResponseIsSuccessful();
        $detailHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Support - Geloeschtes Konto', $detailHtml);
        self::assertStringContainsString('Melder - Geloeschtes Konto', $detailHtml);
        self::assertStringContainsString('Rueckfrage von Admin Geloescht bleibt erhalten.', $detailHtml);
        self::assertStringContainsString('Antwort von Melder Geloescht bleibt erhalten.', $detailHtml);
        self::assertStringNotContainsString('Admin Geloescht', str_replace('Rueckfrage von Admin Geloescht bleibt erhalten.', '', $detailHtml));
    }

    public function testOriginatingPagePrefillFromParamSameOriginRefererAndTabPreservation(): void
    {
        $carrier = $this->createCarrier('Traeger Prefill');
        $facility = $this->createFacility('Kita Prefill', FacilityType::Kita, 2026, $carrier->getId());
        $employee = $this->createUser('prefill-emp@kita-real.de', 'Paula Prefill', 'EmpPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId());
        $admin = $this->createUser('prefill-admin@kita-real.de', 'Admin Prefill', 'AdminPass123!', UserRole::Admin);

        $originPath = sprintf('/facilities/%s/schedule/2026/52', $facility->getIdString());

        $this->loginUserWithMfa($employee);

        // 1. ?from= with query/fragment is stripped cleanly and prefilled
        $crawler = $this->client->request('GET', '/support?from='.rawurlencode($originPath.'?token=secret#sec'));
        self::assertResponseIsSuccessful();
        $form = $crawler->selectButton('Meldung absenden')->form();
        self::assertSame($originPath, $this->getFormFieldValue($form, 'context_route'));

        // 2. Switching to resolved filter tab via link preserves ?from=
        $resolvedTabLink = $crawler->selectLink('Erledigt')->link();
        self::assertStringContainsString('filter=resolved', $resolvedTabLink->getUri());
        self::assertStringContainsString('from='.$originPath, rawurldecode($resolvedTabLink->getUri()));

        $resolvedCrawler = $this->client->click($resolvedTabLink);
        self::assertResponseIsSuccessful();
        self::assertSame($originPath, $this->getFormFieldValue($resolvedCrawler->selectButton('Meldung absenden')->form(), 'context_route'));

        // 3. Validation error re-renders 422 preserving context_route and from
        $invalidForm = $resolvedCrawler->selectButton('Meldung absenden')->form([
            'category' => 'bug',
            'urgency' => 'high',
            'subject' => '   ',
            'description' => 'Beschreibung ohne Betreff',
        ]);
        $this->client->submit($invalidForm);
        self::assertResponseStatusCodeSame(422);
        $errorCrawler = $this->client->getCrawler();
        self::assertSame($originPath, $this->getFormFieldValue($errorCrawler->selectButton('Meldung absenden')->form(), 'context_route'));
        self::assertSame($originPath, $this->getFormFieldValue($errorCrawler->selectButton('Meldung absenden')->form(), 'from'));

        // 4. Same-Origin Referer fallback prefills originating path when ?from= is absent (stripping query tokens)
        $refererCrawler = $this->client->request(
            'GET',
            '/support',
            [],
            [],
            ['HTTP_REFERER' => 'http://localhost'.$originPath.'?token=secret-ref#anchor'],
        );
        self::assertResponseIsSuccessful();
        self::assertSame($originPath, $this->getFormFieldValue($refererCrawler->selectButton('Meldung absenden')->form(), 'context_route'));

        // 5. External Referer is strictly rejected
        $externalRefCrawler = $this->client->request(
            'GET',
            '/support',
            [],
            [],
            ['HTTP_REFERER' => 'https://evil.example'.$originPath],
        );
        self::assertResponseIsSuccessful();
        self::assertSame('', $this->getFormFieldValue($externalRefCrawler->selectButton('Meldung absenden')->form(), 'context_route'));

        // 6. Excluded routes via ?from= or Referer are rejected
        foreach (['/support', '/support/123/messages', '/admin/support', '/admin/support/123', '/login', '/kiosk/123/punch'] as $excluded) {
            $fromExcluded = $this->client->request('GET', '/support?from='.rawurlencode($excluded));
            self::assertResponseIsSuccessful();
            self::assertSame('', $this->getFormFieldValue($fromExcluded->selectButton('Meldung absenden')->form(), 'context_route'));

            $refExcluded = $this->client->request('GET', '/support', [], [], ['HTTP_REFERER' => 'http://localhost'.$excluded]);
            self::assertResponseIsSuccessful();
            self::assertSame('', $this->getFormFieldValue($refExcluded->selectButton('Meldung absenden')->form(), 'context_route'));
        }

        // 7. Sidebar/Topbar link passes ?from= on regular pages, and omits ?from= on /admin/support
        $this->client->request('GET', '/notifications');
        self::assertResponseIsSuccessful();
        $notifHtml = (string) $this->client->getResponse()->getContent();
        self::assertTrue(
            str_contains($notifHtml, '/support?from=/notifications')
            || str_contains($notifHtml, '/support?from=%2Fnotifications'),
            'Expected /support link on /notifications to include ?from=/notifications.',
        );

        $this->loginUserWithMfa($admin);
        $this->client->request('GET', '/admin/support');
        self::assertResponseIsSuccessful();
        $adminSupportHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('/support?from=/admin/support', $adminSupportHtml);
        self::assertStringNotContainsString('/support?from=%2Fadmin%2Fsupport', $adminSupportHtml);
    }

    public function testTwoWayTicketChatTargetedNotificationsOwnershipAndKioskGuard(): void
    {
        $carrier = $this->createCarrier('Traeger Chat');
        $facility = $this->createKioskEnabledFacility('Kita Chat', 'kita-chat', $carrier->getId());

        $empAStaffId = StaffId::fromString('019b9000-0000-7000-8000-000000000021');
        $this->seedWorkspaceWithStaff($facility->getId(), 2026, [
            ['id' => $empAStaffId, 'name' => 'Clara Chat'],
        ]);

        $adminA = $this->createUser('admin-chat-a@kita-real.de', 'Admin Chat A', 'AdminPass123!', UserRole::Admin);
        $adminB = $this->createUser('admin-chat-b@kita-real.de', 'Admin Chat B', 'AdminPass123!', UserRole::Admin);
        $empA = $this->createUser('clara-chat@kita-real.de', 'Clara Chat', 'EmpPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $empAStaffId);
        $empB = $this->createUser('fremd-chat@kita-real.de', 'Fremd Nutzer', 'EmpPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId());
        $fictionalEmp = $this->createUser('9999@fiktiv.test', 'Fiktiv Melder', 'EmpPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId());

        $this->configureActiveMailConfig(MailScopeType::GlobalFallback, null, globalFallbackAllowed: false);

        // Employee A and Fictional Employee each create a ticket
        $this->loginUserWithMfa($empA);
        $crawlerA = $this->client->request('GET', '/support');
        $this->client->submit($crawlerA->selectButton('Meldung absenden')->form([
            'category' => 'bug',
            'urgency' => 'high',
            'subject' => 'Export-Fehler am Montag',
            'description' => 'Montag fehlt im Export.',
        ]));

        $this->loginUserWithMfa($fictionalEmp);
        $crawlerFic = $this->client->request('GET', '/support');
        $this->client->submit($crawlerFic->selectButton('Meldung absenden')->form([
            'category' => 'usability',
            'urgency' => 'normal',
            'subject' => 'Fiktiv-Ticket',
            'description' => 'Test ohne echte Mailadresse.',
        ]));

        /** @var SupportTicketRepositoryInterface $ticketRepo */
        $ticketRepo = static::getContainer()->get(SupportTicketRepositoryInterface::class);
        $ticketA = $ticketRepo->findForReporter($empA->getId())[0];
        $ticketFic = $ticketRepo->findForReporter($fictionalEmp->getId())[0];

        // 1. Admin A saves an internal note AND posts a follow-up question on ticketA + ticketFic
        $this->loginUserWithMfa($adminA);
        $detailA = $this->client->request('GET', '/admin/support/'.$ticketA->getId());
        $this->client->submit($detailA->selectButton('Aenderungen speichern')->form([
            'status' => SupportTicketStatus::Open->value,
            'urgency' => SupportTicketUrgency::High->value,
            'assigned_admin_user_id' => '',
            'new_tags' => '',
            'internal_note' => 'GEHEIME INTERNE ANALYSE 999',
        ]));

        $detailA2 = $this->client->request('GET', '/admin/support/'.$ticketA->getId());
        $this->client->submit($detailA2->selectButton('Nachricht an Melder senden')->form([
            'body' => 'Welche Kalenderwoche war genau betroffen?',
        ]));
        self::assertResponseRedirects('/admin/support/'.$ticketA->getId().'#messages');

        $detailFic = $this->client->request('GET', '/admin/support/'.$ticketFic->getId());
        $this->client->submit($detailFic->selectButton('Nachricht an Melder senden')->form([
            'body' => 'Kurze Rueckfrage an fiktives Konto.',
        ]));

        // Reporter A sees Admin question + badge, NEVER internal_note, and received In-App + mail_outbox!
        /** @var NotificationRepositoryInterface $notifRepo */
        $notifRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        $empANotifs = $notifRepo->findForUser($empA->getId(), onlyUnread: true);
        self::assertCount(1, $empANotifs);
        self::assertSame(NotificationType::SupportTicketAdminReplied, $empANotifs[0]->getType());
        self::assertSame('/support?filter=active#ticket-'.$ticketA->getId(), $empANotifs[0]->getActionUrl());
        self::assertSame(1, $this->countOutboxForRecipient($empA->getEmail()));

        // Fictional reporter received In-App notification, but 0 mail_outbox emails!
        self::assertCount(1, $notifRepo->findForUser($fictionalEmp->getId(), onlyUnread: true));
        self::assertSame(0, $this->countOutboxForRecipient($fictionalEmp->getEmail()));

        $this->loginUserWithMfa($empA);
        $supportHtml = $this->client->request('GET', '/support')->html();
        self::assertStringContainsString('Welche Kalenderwoche war genau betroffen?', $supportHtml);
        self::assertStringContainsString('Rueckfrage vom Support', $supportHtml);
        self::assertStringNotContainsString('GEHEIME INTERNE ANALYSE 999', $supportHtml);

        // 2. Unassigned ticket: Reporter replies -> BOTH active admins (Admin A & Admin B) receive SupportTicketReporterReplied
        $adminARepliesBefore = $this->countNotificationsByType($notifRepo->findForUser($adminA->getId()), NotificationType::SupportTicketReporterReplied);
        $adminBRepliesBefore = $this->countNotificationsByType($notifRepo->findForUser($adminB->getId()), NotificationType::SupportTicketReporterReplied);
        self::assertSame(0, $adminARepliesBefore);
        self::assertSame(0, $adminBRepliesBefore);

        $replyCrawler = $this->client->request('GET', '/support');
        $this->client->submit($replyCrawler->selectButton('Antwort senden')->form([
            'body' => 'Es betrifft Kalenderwoche 52.',
        ]));
        self::assertResponseRedirects('/support?filter=active#ticket-'.$ticketA->getId());

        self::assertSame(1, $this->countNotificationsByType($notifRepo->findForUser($adminA->getId()), NotificationType::SupportTicketReporterReplied));
        self::assertSame(1, $this->countNotificationsByType($notifRepo->findForUser($adminB->getId()), NotificationType::SupportTicketReporterReplied));

        // 3. Assign ticketA to Admin A -> Reporter posts a second reply -> ONLY Admin A gets notified, Admin B gets 0 new!
        $this->loginUserWithMfa($adminA);
        $assignCrawler = $this->client->request('GET', '/admin/support/'.$ticketA->getId());
        $this->client->submit($assignCrawler->selectButton('Aenderungen speichern')->form([
            'status' => SupportTicketStatus::InProgress->value,
            'urgency' => SupportTicketUrgency::High->value,
            'assigned_admin_user_id' => $adminA->getIdString(),
            'new_tags' => '',
            'internal_note' => 'GEHEIME INTERNE ANALYSE 999',
        ]));

        $this->loginUserWithMfa($empA);
        $replyCrawler2 = $this->client->request('GET', '/support');
        $this->client->submit($replyCrawler2->selectButton('Antwort senden')->form([
            'body' => 'Nachtrag: nur beim PDF-Export.',
        ]));

        self::assertSame(2, $this->countNotificationsByType($notifRepo->findForUser($adminA->getId()), NotificationType::SupportTicketReporterReplied));
        self::assertSame(1, $this->countNotificationsByType($notifRepo->findForUser($adminB->getId()), NotificationType::SupportTicketReporterReplied));

        // Admin detail shows full chronological thread
        $this->loginUserWithMfa($adminA);
        $adminThreadHtml = $this->client->request('GET', '/admin/support/'.$ticketA->getId())->html();
        $posQ = strpos($adminThreadHtml, 'Welche Kalenderwoche war genau betroffen?');
        $posR1 = strpos($adminThreadHtml, 'Es betrifft Kalenderwoche 52.');
        $posR2 = strpos($adminThreadHtml, 'Nachtrag: nur beim PDF-Export.');
        self::assertIsInt($posQ);
        self::assertIsInt($posR1);
        self::assertIsInt($posR2);
        self::assertLessThan($posR1, $posQ);
        self::assertLessThan($posR2, $posR1);

        // 4. Foreign user (empB) AND Admin A trying reporter-only routes on ticketA -> 403!
        foreach ([$empB, $adminA] as $otherUser) {
            $this->loginUserWithMfa($otherUser);
            $this->client->request('GET', '/support');
            $validForeignMsgToken = $this->generateSessionCsrfToken('support_ticket_message_'.$ticketA->getId());
            $validForeignResolveToken = $this->generateSessionCsrfToken('support_ticket_resolve_'.$ticketA->getId());

            $this->client->request('POST', '/support/'.$ticketA->getId().'/messages', [
                '_token' => $validForeignMsgToken,
                'body' => 'Fremder Zugriff',
            ]);
            self::assertResponseStatusCodeSame(403);

            $this->client->request('POST', '/support/'.$ticketA->getId().'/resolve', [
                '_token' => $validForeignResolveToken,
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        // 5. Kiosk PIN session gets 403 on POST /support/{id}/messages and POST /support/{id}/resolve
        $this->client->getCookieJar()->clear();
        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $empA->getEmail(),
            'password' => 'EmpPass123!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '1357',
            'pin_confirm' => '1357',
        ]));
        $setupPunchCrawler = $this->client->followRedirect();
        $this->client->submit($setupPunchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        $pinCrawler = $this->client->followRedirect();
        $this->client->submit($pinCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $empA->getIdString(),
            'pin' => '1357',
        ]));
        $this->client->followRedirect();

        $this->client->request('POST', '/support/'.$ticketA->getId().'/messages', ['body' => 'Kiosk-Versuch']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/support/'.$ticketA->getId().'/resolve');
        self::assertResponseStatusCodeSame(403);
    }

    public function testReporterSelfResolveOwnTicketFilterTabsAndClosedTicketGuard(): void
    {
        $carrier = $this->createCarrier('Traeger SelfResolve');
        $facility = $this->createFacility('Kita SelfResolve', FacilityType::Kita, 2026, $carrier->getId());

        $adminA = $this->createUser('admin-sr-a@kita-real.de', 'Admin SR A', 'AdminPass123!', UserRole::Admin);
        $adminB = $this->createUser('admin-sr-b@kita-real.de', 'Admin SR B', 'AdminPass123!', UserRole::Admin);
        $reporter = $this->createUser('reporter-sr@kita-real.de', 'Rita Resolver', 'EmpPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId());

        // Reporter creates 2 tickets
        $this->loginUserWithMfa($reporter);
        $c1 = $this->client->request('GET', '/support');
        $this->client->submit($c1->selectButton('Meldung absenden')->form([
            'category' => 'bug',
            'urgency' => 'normal',
            'subject' => 'Ticket Bleibt Offen',
            'description' => 'Dieses Ticket bleibt aktiv.',
        ]));

        $c2 = $this->client->request('GET', '/support');
        $this->client->submit($c2->selectButton('Meldung absenden')->form([
            'category' => 'usability',
            'urgency' => 'low',
            'subject' => 'Ticket Selbst Erledigt',
            'description' => 'Dieses Ticket erledigt die Melderin selbst.',
        ]));

        /** @var SupportTicketRepositoryInterface $ticketRepo */
        $ticketRepo = static::getContainer()->get(SupportTicketRepositoryInterface::class);
        $tickets = $ticketRepo->findForReporter($reporter->getId());
        self::assertCount(2, $tickets);
        $ticketToResolve = $tickets[0]->getSubject() === 'Ticket Selbst Erledigt' ? $tickets[0] : $tickets[1];
        $ticketActive = $tickets[0]->getSubject() === 'Ticket Bleibt Offen' ? $tickets[0] : $tickets[1];

        /** @var NotificationRepositoryInterface $notifRepo */
        $notifRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        self::assertCount(2, $notifRepo->findForUser($adminA->getId(), onlyUnread: true));
        self::assertCount(2, $notifRepo->findForUser($adminB->getId(), onlyUnread: true));

        // 1. Reporter self-resolves Ticket 2 with optional closing note
        $supportCrawler = $this->client->request('GET', '/support');
        $resolveForm = $supportCrawler
            ->filter('#support-resolve-dialog-'.$ticketToResolve->getId().' form')
            ->form([
                'closing_note' => 'Hat sich nach Browser-Neustart von selbst geklaert.',
            ]);
        $this->client->submit($resolveForm);
        self::assertResponseRedirects('/support?filter=resolved#ticket-'.$ticketToResolve->getId());

        $this->entityManager->clear();
        $reloadedResolved = $this->entityManager->find(SupportTicketEntity::class, $ticketToResolve->getId());
        self::assertNotNull($reloadedResolved);
        self::assertSame(SupportTicketStatus::Resolved, $reloadedResolved->getStatus());
        self::assertTrue($reloadedResolved->isResolvedByReporter());
        self::assertSame($reporter->getIdString(), $reloadedResolved->getResolvedByUserIdString());

        // Closing note stored as reporter message
        $resolvedMessages = $ticketRepo->findMessagesByTicketIds([$ticketToResolve->getId()])[$ticketToResolve->getId()] ?? [];
        self::assertCount(1, $resolvedMessages);
        self::assertSame('Hat sich nach Browser-Neustart von selbst geklaert.', $resolvedMessages[0]->getBody());
        self::assertSame(SupportTicketMessageAuthorSide::Reporter, $resolvedMessages[0]->getAuthorSide());

        // ALL unread admin notifications for Ticket 2 cleared across ALL admins!
        /** @var NotificationRepositoryInterface $freshNotifRepo */
        $freshNotifRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        $unreadAdminA = $freshNotifRepo->findForUser($adminA->getId(), onlyUnread: true);
        $unreadAdminB = $freshNotifRepo->findForUser($adminB->getId(), onlyUnread: true);
        self::assertCount(1, $unreadAdminA);
        self::assertSame($ticketActive->getId(), $unreadAdminA[0]->getReferenceId());
        self::assertCount(1, $unreadAdminB);
        self::assertSame($ticketActive->getId(), $unreadAdminB[0]->getReferenceId());

        // Audit log recorded support.ticket_self_resolved
        $selfResolveAuditCount = (int) $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(a.id)')
            ->from(SecurityAuditLogEntity::class, 'a')
            ->where('a.action = :action')
            ->andWhere('a.targetId = :targetId')
            ->setParameter('action', SecurityAuditAction::SupportTicketSelfResolved->value)
            ->setParameter('targetId', $ticketToResolve->getId())
            ->getQuery()
            ->getSingleScalarResult();
        self::assertSame(1, $selfResolveAuditCount);

        // 2. Own-ticket filter tabs on /support: active (default), resolved, all
        $this->client->request('GET', '/support');
        self::assertResponseIsSuccessful();
        $activeHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Ticket Bleibt Offen', $activeHtml);
        self::assertStringNotContainsString('Ticket Selbst Erledigt', $activeHtml);
        self::assertStringContainsString('Offen &amp; In Arbeit', $activeHtml);

        $this->client->request('GET', '/support?filter=resolved');
        self::assertResponseIsSuccessful();
        $resolvedHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Ticket Selbst Erledigt', $resolvedHtml);
        self::assertStringContainsString('Vom Melder erledigt', $resolvedHtml);
        self::assertStringContainsString('Hat sich nach Browser-Neustart von selbst geklaert.', $resolvedHtml);
        self::assertStringNotContainsString('Ticket Bleibt Offen', $resolvedHtml);

        $this->client->request('GET', '/support?filter=all');
        self::assertResponseIsSuccessful();
        $allHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Ticket Bleibt Offen', $allHtml);
        self::assertStringContainsString('Ticket Selbst Erledigt', $allHtml);

        // 3. Closed-ticket guard: posting messages to resolved ticket is rejected (reporter AND admin)
        $reporterMsgToken = $this->generateSessionCsrfToken('support_ticket_message_'.$ticketToResolve->getId());
        $this->client->request('POST', '/support/'.$ticketToResolve->getId().'/messages', [
            '_token' => $reporterMsgToken,
            'body' => 'Darf nicht gespeichert werden.',
        ]);
        self::assertResponseRedirects('/support?filter=active#ticket-'.$ticketToResolve->getId());

        $this->loginUserWithMfa($adminA);
        $adminResolvedListHtml = $this->client->request('GET', '/admin/support?status=resolved')->html();
        self::assertStringContainsString('Ticket Selbst Erledigt', $adminResolvedListHtml);
        self::assertStringContainsString('Vom Melder erledigt', $adminResolvedListHtml);

        $adminDetailHtml = $this->client->request('GET', '/admin/support/'.$ticketToResolve->getId())->html();
        self::assertStringContainsString('Vom Melder erledigt', $adminDetailHtml);
        self::assertStringContainsString('Dieses Ticket ist erledigt.', $adminDetailHtml);

        $adminMsgToken = $this->generateSessionCsrfToken('admin_support_message_'.$ticketToResolve->getId());
        $this->client->request('POST', '/admin/support/'.$ticketToResolve->getId().'/messages', [
            '_token' => $adminMsgToken,
            'body' => 'Admin darf auch nicht in erledigtes Ticket posten.',
        ]);
        self::assertResponseRedirects('/admin/support/'.$ticketToResolve->getId().'#messages');

        // Still only the original 1 closing-note message!
        $messagesAfterAttempt = $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(m.id)')
            ->from(SupportTicketMessageEntity::class, 'm')
            ->where('m.ticketId = :ticketId')
            ->setParameter('ticketId', $ticketToResolve->getId())
            ->getQuery()
            ->getSingleScalarResult();
        self::assertSame(1, (int) $messagesAfterAttempt);
    }

    /**
     * @param list<NotificationEntity> $notifications
     */
    private function countNotificationsByType(array $notifications, NotificationType $type): int
    {
        $count = 0;
        foreach ($notifications as $notification) {
            if ($notification->getType() === $type) {
                ++$count;
            }
        }

        return $count;
    }

    private function generateSessionCsrfToken(string $tokenId): string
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
            /** @var CsrfTokenManagerInterface $csrf */
            $csrf = static::getContainer()->get('security.csrf.token_manager');

            return $csrf->getToken($tokenId)->getValue();
        } finally {
            $requestStack->pop();
            $session->save();
        }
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

    private function getFormFieldValue(Form $form, string $fieldName): string
    {
        $field = $form[$fieldName];
        self::assertInstanceOf(FormField::class, $field);
        $value = $field->getValue();
        self::assertIsString($value);

        return $value;
    }
}
