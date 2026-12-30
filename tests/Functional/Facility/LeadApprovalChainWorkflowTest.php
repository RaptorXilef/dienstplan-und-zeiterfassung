<?php

declare(strict_types=1);

namespace App\Tests\Functional\Facility;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Notifications\UserMailPreferences;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\LeadApproval\UpdateFacilityLeadApprovalSettingsCommand;
use App\Facility\Application\LeadApproval\UpdateFacilityLeadApprovalSettingsHandler;
use App\Facility\Application\ManageCarriers\AssignFacilityCarrierCommand;
use App\Facility\Application\ManageCarriers\AssignFacilityCarrierHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\ToggleUserActive\ToggleUserActiveCommand;
use App\Identity\Application\ToggleUserActive\ToggleUserActiveHandler;
use App\Identity\Application\UpdateUser\UpdateUserCommand;
use App\Identity\Application\UpdateUser\UpdateUserHandler;
use App\Identity\Domain\SecurityAuditAction;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\MailOutboxEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeProposalRepositoryInterface;
use App\ShiftPlanning\Application\SaveWeekSchedule\DayScheduleInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\EmployeeWeekInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\SaveWeekScheduleCommand;
use App\ShiftPlanning\Application\SaveWeekSchedule\SaveWeekScheduleHandler;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\CapturingMailSender;
use App\Tests\Support\Doctrine\SqlQueryCounter;
use App\Tests\Support\MutableClock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Uid\Uuid;

final class LeadApprovalChainWorkflowTest extends DatabaseWebTestCase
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

    public function testStandaloneFacilityGuardAndDefaultParity(): void
    {
        $standalone = $this->createFacility('Kita Eigenstaendig', FacilityType::Kita, 2026, null);
        $leadStaffId = StaffId::fromString('00000000-0000-7000-8000-000000001001');
        $this->seedWorkspaceWithStaff($standalone->getId(), 2026, [
            ['id' => $leadStaffId, 'name' => 'Leitung Eigenstaendig'],
        ]);

        $admin = $this->createUser('admin-standalone@example.test', 'Admin Standalone', 'AdminPass123!', UserRole::Admin);
        $lead = $this->createUser(
            email: 'lead-standalone@example.test',
            displayName: 'Leitung Eigenstaendig',
            plainPassword: 'LeadPass123!',
            role: UserRole::Leitung,
            facilityId: $standalone->getId(),
            linkedStaffId: $leadStaffId,
        );

        // Admin views standalone settings: sees read-only standalone notice, zero editable lead-approval controls
        $this->loginUserWithMfa($admin);
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $standalone->getIdString()));
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Automatisch inaktiv', $html);
        self::assertCount(0, $crawler->filter('#facility-lead-approval-form'));

        // Admin GET on legacy lead-approval-settings redirects to /settings#freigabekette (0 edit forms on standalone)
        $this->client->request('GET', sprintf('/facilities/%s/lead-approval-settings', $standalone->getIdString()));
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#freigabekette', $standalone->getIdString()));
        $leadPageCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Automatisch inaktiv', (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $leadPageCrawler->filter('#facility-lead-approval-form'));

        /** @var UpdateFacilityLeadApprovalSettingsHandler $updateHandler */
        $updateHandler = static::getContainer()->get(UpdateFacilityLeadApprovalSettingsHandler::class);
        $this->expectException(\InvalidArgumentException::class);
        try {
            $updateHandler->handle(new UpdateFacilityLeadApprovalSettingsCommand(
                actor: $admin,
                facilityId: $standalone->getId(),
                leadApprovalRequired: true,
                approverUserIds: [],
            ));
        } finally {
            $this->refreshEntityManager();
            /** @var FacilityRepositoryInterface $facilityRepo */
            $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
            $reloaded = $facilityRepo->findById($standalone->getId());
            self::assertNotNull($reloaded);
            self::assertFalse($reloaded->isLeadApprovalRequired());

            // Default parity: ROLE_LEITUNG in standalone facility can still submit and approve own absence request
            $this->client->loginUser($lead);
            $reqCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=requests', $standalone->getIdString()));
            self::assertResponseIsSuccessful();
            $submitToken = (string) $reqCrawler->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');

            $this->client->request('POST', sprintf('/facilities/%s/requests/submit', $standalone->getIdString()), [
                '_token' => $submitToken,
                'type' => AbsenceRequestType::Urlaub->value,
                'start_date' => '2026-07-06',
                'end_date' => '2026-07-06',
            ]);
            self::assertResponseRedirects();

            $this->refreshEntityManager();
            /** @var AbsenceRequestRepositoryInterface $absenceRepo */
            $absenceRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
            $requests = $absenceRepo->findByFacility($standalone->getId());
            self::assertCount(1, $requests);
            $reqId = $requests[0]->getId();

            $approvalsCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=approvals', $standalone->getIdString()));
            self::assertResponseIsSuccessful();
            $decideToken = (string) $approvalsCrawler->filter(sprintf('form[action$="/requests/%s/decide"] input[name="_token"]', $reqId))->attr('value');

            $this->client->request('POST', sprintf('/facilities/%s/requests/%s/decide', $standalone->getIdString(), $reqId), [
                '_token' => $decideToken,
                'decision' => 'approve',
            ]);
            self::assertResponseRedirects();

            $this->refreshEntityManager();
            /** @var AbsenceRequestRepositoryInterface $freshAbsenceRepo */
            $freshAbsenceRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
            $decided = $freshAbsenceRepo->findById($reqId);
            self::assertNotNull($decided);
            self::assertSame(AbsenceRequestStatus::Approved, $decided->getStatus());
        }
    }

    public function testConfigurationRbacValidationAndAuditTrail(): void
    {
        $carrier1 = $this->createCarrier('Traeger Eins');
        $carrier2 = $this->createCarrier('Traeger Zwei');
        $facA = $this->createFacility('Kita Alpha', FacilityType::Kita, 2026, $carrier1->getId());
        $facB = $this->createFacility('Kita Beta', FacilityType::Kita, 2026, $carrier1->getId());

        $carrier1User = $this->createUser('carrier1@example.org', 'Traeger Eins Leitung', 'CarrierPass123!', UserRole::Carrier, carrierId: $carrier1->getId());
        $carrier2User = $this->createUser('carrier2@example.org', 'Traeger Zwei Leitung', 'CarrierPass123!', UserRole::Carrier, carrierId: $carrier2->getId());
        $rlAssigned = $this->createUser('rl-assigned@example.org', 'RL Zugewiesen', 'RegionalPass123!', UserRole::RegionalLead, carrierId: $carrier1->getId(), regionalFacilityIds: [$facA->getId()]);
        $rlUnassigned = $this->createUser('rl-unassigned@example.org', 'RL Andere Kita', 'RegionalPass123!', UserRole::RegionalLead, carrierId: $carrier1->getId(), regionalFacilityIds: [$facB->getId()]);
        $leadUser = $this->createUser('lead-a@example.org', 'Einrichtungsleitung Alpha', 'LeadPass123!', UserRole::Leitung, facilityId: $facA->getId());

        // ROLE_LEITUNG GET redirects to read-only /settings#freigabekette; POST is strictly forbidden (403)
        $this->client->loginUser($leadUser);
        $this->client->request('GET', sprintf('/facilities/%s/lead-approval-settings', $facA->getIdString()));
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#freigabekette', $facA->getIdString()));
        $this->client->request('POST', sprintf('/facilities/%s/lead-approval-settings', $facA->getIdString()), [
            '_token' => 'ignored',
            'lead_approval_required' => '0',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // ROLE_LEITUNG sees calm read-only status card on /facilities/{id}/settings (0 edit controls for lead approval)
        $settingsCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $facA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $settingsCrawler->filter('#facility-lead-approval-form'));
        self::assertStringContainsString('Freigabekette', (string) $this->client->getResponse()->getContent());

        // Assigned ROLE_REGIONAL_LEAD redirects to editable /settings#freigabekette; unassigned RL & foreign CARRIER get 403
        $this->client->loginUser($rlAssigned);
        $this->client->request('GET', sprintf('/facilities/%s/lead-approval-settings', $facA->getIdString()));
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#freigabekette', $facA->getIdString()));
        $rlCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $rlCrawler->filter('#facility-lead-approval-form'));

        $this->client->loginUser($rlUnassigned);
        $this->client->request('POST', sprintf('/facilities/%s/lead-approval-settings', $facA->getIdString()), [
            '_token' => 'ignored',
            'lead_approval_required' => '0',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->loginUser($carrier2User);
        $this->client->request('GET', sprintf('/facilities/%s/lead-approval-settings', $facA->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Own ROLE_CARRIER without FacilityManageSettings redirects to Freigabekette-only /settings#freigabekette
        $this->client->loginUser($carrier1User);
        $this->client->request('GET', sprintf('/facilities/%s/lead-approval-settings', $facA->getIdString()));
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#freigabekette', $facA->getIdString()));
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#facility-settings-form'));
        self::assertCount(1, $crawler->filter('#facility-lead-approval-form'));
        $token = (string) $crawler->filter('#facility-lead-approval-form input[name="_token"]')->attr('value');

        // 1. Enabling with 0 approvers -> rejected cleanly, remains false
        $this->client->request('POST', sprintf('/facilities/%s/lead-approval-settings', $facA->getIdString()), [
            '_token' => $token,
            'lead_approval_required' => '1',
            'approver_user_ids' => [],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#freigabekette', $facA->getIdString()));

        $this->refreshEntityManager();
        /** @var FacilityRepositoryInterface $facilityRepo1 */
        $facilityRepo1 = static::getContainer()->get(FacilityRepositoryInterface::class);
        self::assertFalse($facilityRepo1->findById($facA->getId())?->isLeadApprovalRequired());

        // 2. Assigning unassigned RegionalLead or foreign Carrier -> rejected server-side
        $this->client->request('POST', sprintf('/facilities/%s/lead-approval-settings', $facA->getIdString()), [
            '_token' => $token,
            'lead_approval_required' => '1',
            'approver_user_ids' => [$rlUnassigned->getIdString()],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#freigabekette', $facA->getIdString()));
        $this->refreshEntityManager();
        /** @var FacilityRepositoryInterface $facilityRepo2 */
        $facilityRepo2 = static::getContainer()->get(FacilityRepositoryInterface::class);
        self::assertFalse($facilityRepo2->findById($facA->getId())?->isLeadApprovalRequired());

        $this->client->request('POST', sprintf('/facilities/%s/lead-approval-settings', $facA->getIdString()), [
            '_token' => $token,
            'lead_approval_required' => '1',
            'approver_user_ids' => [$carrier2User->getIdString()],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#freigabekette', $facA->getIdString()));
        $this->refreshEntityManager();
        /** @var FacilityRepositoryInterface $facilityRepo3 */
        $facilityRepo3 = static::getContainer()->get(FacilityRepositoryInterface::class);
        self::assertFalse($facilityRepo3->findById($facA->getId())?->isLeadApprovalRequired());

        // 3. Valid save: 1 assigned RegionalLead + 1 own Carrier -> succeeds + audit logged
        $this->client->request('POST', sprintf('/facilities/%s/lead-approval-settings', $facA->getIdString()), [
            '_token' => $token,
            'lead_approval_required' => '1',
            'approver_user_ids' => [$rlAssigned->getIdString(), $carrier1User->getIdString()],
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/settings#freigabekette', $facA->getIdString()));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('aktiviert und gespeichert', (string) $this->client->getResponse()->getContent());

        $this->refreshEntityManager();
        /** @var FacilityRepositoryInterface $facilityRepo4 */
        $facilityRepo4 = static::getContainer()->get(FacilityRepositoryInterface::class);
        self::assertTrue($facilityRepo4->findById($facA->getId())?->isLeadApprovalRequired());

        /** @var LeadApprovalPolicyInterface $policy */
        $policy = static::getContainer()->get(LeadApprovalPolicyInterface::class);
        $assignedIds = array_map(static fn (UserId $id): string => $id->toString(), $policy->assignedApproverUserIds($facA->getId()));
        self::assertEqualsCanonicalizing([$rlAssigned->getIdString(), $carrier1User->getIdString()], $assignedIds);

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $auditEntries = $auditRepo->findLatest(20, SecurityAuditAction::FacilityLeadApprovalSettingsUpdated->value);
        self::assertCount(1, $auditEntries);

        // ROLE_LEITUNG sees active status + assigned approvers read-only on /facilities/{id}/settings
        $this->client->loginUser($leadUser);
        $leadSettingsCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings', $facA->getIdString()));
        self::assertResponseIsSuccessful();
        $leadHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Freigabepflicht aktiv', $leadHtml);
        self::assertStringContainsString('RL Zugewiesen', $leadHtml);
        self::assertStringContainsString('Traeger Eins Leitung', $leadHtml);
        self::assertCount(0, $leadSettingsCrawler->filter('#facility-lead-approval-form'));
    }

    public function testEndToEndLeadRequestSelfApprovalBlockTargetedNotificationsAndMailOutbox(): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-08 09:00:00', new \DateTimeZone('UTC')));

        $carrier = $this->createCarrier('Traeger E2E');
        $facility = $this->createFacility('Kita E2E', FacilityType::Kita, 2026, $carrier->getId());
        $this->enableTimeTrackingAndAutoApprove($facility);
        $this->seedFacilityMailConfig($facility->getId());

        $leadStaffId = StaffId::fromString('00000000-0000-7000-8000-000000002001');
        $peerLeadStaffId = StaffId::fromString('00000000-0000-7000-8000-000000002002');
        $employeeStaffId = StaffId::fromString('00000000-0000-7000-8000-000000002003');
        $this->seedWorkspaceWithStaff($facility->getId(), 2026, [
            ['id' => $leadStaffId, 'name' => 'Leitung Eins'],
            ['id' => $peerLeadStaffId, 'name' => 'Leitung Zwei'],
            ['id' => $employeeStaffId, 'name' => 'Mitarbeiterin Drei'],
        ]);

        // Users:
        // - Assigned approver 1: ROLE_REGIONAL_LEAD with real routable email + opt-in mail preferences
        $assignedRl = $this->createUser('rl-approver@example.org', 'RL Freigeber', 'RegionalPass123!', UserRole::RegionalLead, carrierId: $carrier->getId(), regionalFacilityIds: [$facility->getId()]);
        $this->enableMailNotificationsForUser($assignedRl->getId(), isFictional: false);

        // - Assigned approver 2: ROLE_CARRIER with fictional email (in-app YES, mail_outbox NO!)
        $assignedCarrier = $this->createUser('carrier-approver@traeger.local', 'Traeger Freigeber', 'CarrierPass123!', UserRole::Carrier, carrierId: $carrier->getId());
        $this->enableMailNotificationsForUser($assignedCarrier->getId(), isFictional: true);

        // - Non-assigned accounts of SAME carrier/facility (must receive 0 notifications & 403 on approve!)
        $unassignedCarrier = $this->createUser('carrier-other@example.org', 'Traeger Nicht Zustaendig', 'CarrierPass123!', UserRole::Carrier, carrierId: $carrier->getId());
        $this->enableMailNotificationsForUser($unassignedCarrier->getId(), isFictional: false);
        $unassignedRl = $this->createUser('rl-other@example.org', 'RL Nicht Zustaendig', 'RegionalPass123!', UserRole::RegionalLead, carrierId: $carrier->getId(), regionalFacilityIds: [$facility->getId()]);
        $this->enableMailNotificationsForUser($unassignedRl->getId(), isFictional: false);

        $leadUser = $this->createUser('lead1@example.org', 'Leitung Eins', 'LeadPass123!', UserRole::Leitung, facilityId: $facility->getId(), linkedStaffId: $leadStaffId);
        $peerLeadUser = $this->createUser('lead2@example.org', 'Leitung Zwei', 'LeadPass123!', UserRole::Leitung, facilityId: $facility->getId(), linkedStaffId: $peerLeadStaffId);
        $planerUser = $this->createUser('planer@example.org', 'Planer Eins', 'PlanerPass123!', UserRole::Planer, facilityId: $facility->getId());
        $employeeUser = $this->createUser('employee@example.org', 'Mitarbeiterin Drei', 'StaffPass123!', UserRole::Mitarbeiter, facilityId: $facility->getId(), linkedStaffId: $employeeStaffId);

        // Activate lead approval chain with ONLY assignedRl + assignedCarrier
        /** @var UpdateFacilityLeadApprovalSettingsHandler $leadConfigHandler */
        $leadConfigHandler = static::getContainer()->get(UpdateFacilityLeadApprovalSettingsHandler::class);
        $leadConfigHandler->handle(new UpdateFacilityLeadApprovalSettingsCommand(
            actor: $assignedCarrier,
            facilityId: $facility->getId(),
            leadApprovalRequired: true,
            approverUserIds: [$assignedRl->getId(), $assignedCarrier->getId()],
        ));

        // Ordinary employee also submits a normal absence request (to verify assignedCarrier cannot approve non-lead requests)
        $this->client->loginUser($employeeUser);
        $empCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=requests', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $empToken = (string) $empCrawler->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/requests/submit', $facility->getIdString()), [
            '_token' => $empToken,
            'type' => AbsenceRequestType::Urlaub->value,
            'start_date' => '2026-07-13',
            'end_date' => '2026-07-13',
        ]);
        self::assertResponseRedirects();

        /** @var AbsenceRequestRepositoryInterface $absenceRepo */
        $absenceRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $empRequests = $absenceRepo->findByFacilityAndStaff($facility->getId(), $employeeStaffId);
        self::assertCount(1, $empRequests);
        $employeeAbsenceId = $empRequests[0]->getId();

        // Now ROLE_LEITUNG submits:
        // 1) Urlaub request
        // 2) Hourly overtime reduction (auto-approve MUST be suppressed!)
        // 3) Time correction request
        // 4) Shift adjustment with apply_immediately = 1 (direct self-apply MUST be suppressed!)
        $this->client->loginUser($leadUser);
        $leadReqCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=requests', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $absenceSubmitToken = (string) $leadReqCrawler->filter('form[action$="/requests/submit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/requests/submit', $facility->getIdString()), [
            '_token' => $absenceSubmitToken,
            'type' => AbsenceRequestType::Urlaub->value,
            'start_date' => '2026-07-06',
            'end_date' => '2026-07-07',
        ]);
        self::assertResponseRedirects();

        $this->client->request('POST', sprintf('/facilities/%s/requests/submit', $facility->getIdString()), [
            '_token' => $absenceSubmitToken,
            'type' => AbsenceRequestType::OvertimeReductionHourly->value,
            'start_date' => '2026-07-08',
            'end_date' => '2026-07-08',
            'start_time' => '14:00',
            'end_time' => '16:00',
        ]);
        self::assertResponseRedirects();

        $changesCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes?date=2026-06-08', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $tcToken = (string) $changesCrawler->filter('form[action$="/time-correction/submit"] input[name="_token"]')->attr('value');
        $shiftSubmitToken = (string) $changesCrawler->filter('form[action$="/schedule/changes/submit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/requests/time-correction/submit', $facility->getIdString()), [
            '_token' => $tcToken,
            'work_date' => '2026-06-08',
            'proposed_start_time' => '08:00',
            'proposed_end_time' => '16:30',
            'proposed_break_minutes' => '30',
            'reason' => 'Ausstempeln nach Elterngespraech vergessen',
        ]);
        self::assertResponseRedirects();

        $this->client->request('POST', sprintf('/facilities/%s/schedule/changes/submit', $facility->getIdString()), [
            '_token' => $shiftSubmitToken,
            'type' => ShiftChangeProposalType::ShiftAdjustment->value,
            'work_date' => '2026-06-08',
            'initiator_staff_id' => $leadStaffId->toString(),
            'initiator_block1_start' => '09:00',
            'initiator_block1_end' => '17:00',
            'reason' => 'Arzttermin am Morgen',
            'apply_immediately' => '1', // MUST NOT self-apply!
        ]);
        self::assertResponseRedirects();

        $this->refreshEntityManager();
        /** @var AbsenceRequestRepositoryInterface $absenceRepo */
        $absenceRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        $leadAbsenceRequests = $absenceRepo->findByFacilityAndStaff($facility->getId(), $leadStaffId);
        self::assertCount(2, $leadAbsenceRequests);
        foreach ($leadAbsenceRequests as $req) {
            self::assertSame(AbsenceRequestStatus::Pending, $req->getStatus());
        }
        $leadUrlRequests = array_values(array_filter(
            $leadAbsenceRequests,
            static fn (AbsenceRequestEntity $r): bool => $r->getType() === AbsenceRequestType::Urlaub,
        ));
        self::assertCount(1, $leadUrlRequests);
        $leadUrlRequest = $leadUrlRequests[0];

        /** @var TimeCorrectionRequestRepositoryInterface $tcRepo */
        $tcRepo = static::getContainer()->get(TimeCorrectionRequestRepositoryInterface::class);
        $leadTimeCorrections = $tcRepo->findByFacilityAndStaff($facility->getId(), $leadStaffId);
        self::assertCount(1, $leadTimeCorrections);
        self::assertSame(TimeCorrectionRequestStatus::Pending, $leadTimeCorrections[0]->getStatus());
        $leadTcId = $leadTimeCorrections[0]->getId();

        /** @var ShiftChangeProposalRepositoryInterface $proposalRepo */
        $proposalRepo = static::getContainer()->get(ShiftChangeProposalRepositoryInterface::class);
        $proposals = $proposalRepo->findByFacility($facility->getId());
        self::assertCount(1, $proposals);
        self::assertSame(ShiftChangeProposalStatus::PendingApproval, $proposals[0]->getStatus());
        $leadProposalId = $proposals[0]->getId();

        // Verify TARGETED NOTIFICATIONS:
        // - ONLY assignedRl and assignedCarrier received 4 notifications each (2 absences + 1 time correction + 1 shift adjustment)
        // - unassignedCarrier, unassignedRl, peerLeadUser, planerUser received 0 notifications!
        /** @var NotificationRepositoryInterface $notifRepo */
        $notifRepo = static::getContainer()->get(NotificationRepositoryInterface::class);
        self::assertCount(4, $notifRepo->findForUser($assignedRl->getId(), false, 20));
        self::assertCount(4, $notifRepo->findForUser($assignedCarrier->getId(), false, 20));
        self::assertCount(0, $notifRepo->findForUser($unassignedCarrier->getId(), false, 20));
        self::assertCount(0, $notifRepo->findForUser($unassignedRl->getId(), false, 20));
        self::assertCount(0, $notifRepo->findForUser($peerLeadUser->getId(), false, 20));
        self::assertCount(0, $notifRepo->findForUser($planerUser->getId(), false, 20));

        // Verify mail_outbox honored is_fictional_email: ONLY assignedRl (real email + opt-in) queued, 0 for fictional carrier or unassigned!
        /** @var EntityManagerInterface $currentEm */
        $currentEm = static::getContainer()->get(EntityManagerInterface::class);
        /** @var list<MailOutboxEntity> $outboxItems */
        $outboxItems = $currentEm->getRepository(MailOutboxEntity::class)->findAll();
        self::assertNotEmpty($outboxItems);
        foreach ($outboxItems as $item) {
            self::assertSame('rl-approver@example.org', $item->getRecipientEmail());
        }

        // Verify HARD SELF-APPROVAL & PEER-LEITUNG & UNASSIGNED APPROVER BLOCKING (403)
        // A) Self-approval by submitting ROLE_LEITUNG -> 403
        $leadApprovalsCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=approvals', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Wartet auf Leitungs-Freigabe', (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $leadApprovalsCrawler->filter(sprintf('form[action$="/requests/%s/decide"]', $leadUrlRequest->getId())));

        // Even forging a valid CSRF token cannot self-approve (handler enforces 403)
        $this->assertPostForbiddenWithSessionCsrf(
            url: sprintf('/facilities/%s/requests/%s/decide', $facility->getIdString(), $leadUrlRequest->getId()),
            tokenId: 'absence_request_decide_'.$leadUrlRequest->getId(),
            payload: ['decision' => 'approve'],
        );
        $this->assertPostForbiddenWithSessionCsrf(
            url: sprintf('/facilities/%s/requests/time-correction/%s/decide', $facility->getIdString(), $leadTcId),
            tokenId: 'time_correction_decide_'.$leadTcId,
            payload: ['decision' => 'approve'],
        );
        $this->assertPostForbiddenWithSessionCsrf(
            url: sprintf('/facilities/%s/schedule/changes/%s/approve', $facility->getIdString(), $leadProposalId),
            tokenId: 'shift_change_approve_'.$leadProposalId,
            payload: [],
        );

        // Direct bypasses blocked for ROLE_LEITUNG: retroactive time edit, overtime credit grant, direct U code in schedule
        $this->assertPostForbiddenWithSessionCsrf(
            url: sprintf('/facilities/%s/time-tracking/records/edit', $facility->getIdString()),
            tokenId: 'time_tracking_edit_'.$facility->getIdString(),
            payload: [
                'staff_id' => $leadStaffId->toString(),
                'work_date' => '2026-06-08',
                'block1_start' => '08:00',
                'block1_end' => '16:00',
                'stamped_break_minutes' => '30',
                'reason' => 'Selbstkorrektur Versuch',
            ],
        );

        /** @var SaveWeekScheduleHandler $saveWeekHandler */
        $saveWeekHandler = static::getContainer()->get(SaveWeekScheduleHandler::class);
        $scheduleBlocked = false;
        try {
            $saveWeekHandler->handle(new SaveWeekScheduleCommand(
                facilityId: $facility->getId(),
                year: 2026,
                weekNumber: 24,
                employeeRows: [
                    new EmployeeWeekInput(
                        staffId: $leadStaffId,
                        days: [
                            1 => new DayScheduleInput(dayNote: 'U'),
                        ],
                    ),
                ],
                actor: $leadUser,
            ));
        } catch (ScheduleAccessDeniedException) {
            $scheduleBlocked = true;
        }
        self::assertTrue($scheduleBlocked, 'ROLE_LEITUNG must not bypass lead approval by writing U directly on own schedule row.');

        // B) Peer ROLE_LEITUNG -> 403
        $this->client->loginUser($peerLeadUser);
        $this->assertPostForbiddenWithSessionCsrf(
            url: sprintf('/facilities/%s/requests/%s/decide', $facility->getIdString(), $leadUrlRequest->getId()),
            tokenId: 'absence_request_decide_'.$leadUrlRequest->getId(),
            payload: ['decision' => 'approve'],
        );

        // C) Unassigned ROLE_CARRIER (same carrier!) -> 403
        $this->client->loginUser($unassignedCarrier);
        $this->assertPostForbiddenWithSessionCsrf(
            url: sprintf('/facilities/%s/requests/%s/decide', $facility->getIdString(), $leadUrlRequest->getId()),
            tokenId: 'absence_request_decide_'.$leadUrlRequest->getId(),
            payload: ['decision' => 'approve'],
        );

        // D) Unassigned ROLE_REGIONAL_LEAD (same carrier + same facility!) -> 403
        $this->client->loginUser($unassignedRl);
        $this->assertPostForbiddenWithSessionCsrf(
            url: sprintf('/facilities/%s/requests/%s/decide', $facility->getIdString(), $leadUrlRequest->getId()),
            tokenId: 'absence_request_decide_'.$leadUrlRequest->getId(),
            payload: ['decision' => 'approve'],
        );

        // E) DESIGNATED ROLE_CARRIER approves lead's absence request cleanly, but CANNOT approve ordinary employee request!
        $this->client->loginUser($assignedCarrier);
        $carrierHubCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=approvals', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $carrierHubHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Leitung Eins', $carrierHubHtml);
        self::assertStringNotContainsString('Mitarbeiterin Drei', $carrierHubHtml);

        $approveLeadToken = (string) $carrierHubCrawler->filter(sprintf('form[action$="/requests/%s/decide"] input[name="_token"]', $leadUrlRequest->getId()))->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/requests/%s/decide', $facility->getIdString(), $leadUrlRequest->getId()), [
            '_token' => $approveLeadToken,
            'decision' => 'approve',
            'decision_reason' => 'Urlaub freigegeben',
        ]);
        self::assertResponseRedirects();

        // Attempting to approve ordinary employee's request as assignedCarrier (without AbsenceRequestManage) -> 403!
        $this->assertPostForbiddenWithSessionCsrf(
            url: sprintf('/facilities/%s/requests/%s/decide', $facility->getIdString(), $employeeAbsenceId),
            tokenId: 'absence_request_decide_'.$employeeAbsenceId,
            payload: ['decision' => 'approve'],
        );

        // F) DESIGNATED ROLE_REGIONAL_LEAD approves lead's time correction AND rejects shift adjustment
        $this->client->loginUser($assignedRl);
        $rlHubCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=approvals', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $tcDecideToken = (string) $rlHubCrawler->filter(sprintf('form[action$="/time-correction/%s/decide"] input[name="_token"]', $leadTcId))->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/requests/time-correction/%s/decide', $facility->getIdString(), $leadTcId), [
            '_token' => $tcDecideToken,
            'decision' => 'approve',
        ]);
        self::assertResponseRedirects();

        $rlChangesCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes?date=2026-06-08', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $rejectShiftToken = (string) $rlChangesCrawler->filter(sprintf('form[action$="/schedule/changes/%s/reject"] input[name="_token"]', $leadProposalId))->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/schedule/changes/%s/reject', $facility->getIdString(), $leadProposalId), [
            '_token' => $rejectShiftToken,
            'decision_reason' => 'Fruehdienst-Besetzung erforderlich',
        ]);
        self::assertResponseRedirects();

        // Verify final states, decision notifications to ROLE_LEITUNG, and audit trail!
        $this->refreshEntityManager();
        /** @var AbsenceRequestRepositoryInterface $finalAbsenceRepo */
        $finalAbsenceRepo = static::getContainer()->get(AbsenceRequestRepositoryInterface::class);
        /** @var TimeCorrectionRequestRepositoryInterface $finalTcRepo */
        $finalTcRepo = static::getContainer()->get(TimeCorrectionRequestRepositoryInterface::class);
        /** @var ShiftChangeProposalRepositoryInterface $finalProposalRepo */
        $finalProposalRepo = static::getContainer()->get(ShiftChangeProposalRepositoryInterface::class);
        /** @var NotificationRepositoryInterface $finalNotifRepo */
        $finalNotifRepo = static::getContainer()->get(NotificationRepositoryInterface::class);

        self::assertSame(AbsenceRequestStatus::Approved, $finalAbsenceRepo->findById($leadUrlRequest->getId())?->getStatus());
        self::assertSame(TimeCorrectionRequestStatus::Approved, $finalTcRepo->findById($leadTcId)?->getStatus());
        self::assertSame(ShiftChangeProposalStatus::Rejected, $finalProposalRepo->findById($facility->getId(), $leadProposalId)?->getStatus());

        // ROLE_LEITUNG received 3 decision notifications (absence approved + time correction approved + shift adjustment rejected)
        self::assertCount(3, $finalNotifRepo->findForUser($leadUser->getId(), false, 20));

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $approvedAudits = $auditRepo->findLatest(30, SecurityAuditAction::LeadRequestApproved->value);
        $rejectedAudits = $auditRepo->findLatest(30, SecurityAuditAction::LeadRequestRejected->value);
        self::assertCount(2, $approvedAudits);
        self::assertCount(1, $rejectedAudits);
    }

    public function testLifecycleCleanupDeactivationRoleChangeAndCarrierDetach(): void
    {
        $carrier = $this->createCarrier('Traeger Lifecycle');
        $facA = $this->createFacility('Kita Lifecycle A', FacilityType::Kita, 2026, $carrier->getId());
        $facB = $this->createFacility('Kita Lifecycle B', FacilityType::Kita, 2026, $carrier->getId());

        $admin = $this->createUser('admin-lc@example.org', 'Admin LC', 'AdminPass123!', UserRole::Admin);
        $carrierUser = $this->createUser('carrier-lc@example.org', 'Carrier LC', 'CarrierPass123!', UserRole::Carrier, carrierId: $carrier->getId());
        $rlUser = $this->createUser('rl-lc@example.org', 'RL LC', 'RegionalPass123!', UserRole::RegionalLead, carrierId: $carrier->getId(), regionalFacilityIds: [$facA->getId(), $facB->getId()]);

        /** @var UpdateFacilityLeadApprovalSettingsHandler $leadConfigHandler */
        $leadConfigHandler = static::getContainer()->get(UpdateFacilityLeadApprovalSettingsHandler::class);
        $leadConfigHandler->handle(new UpdateFacilityLeadApprovalSettingsCommand(
            actor: $admin,
            facilityId: $facA->getId(),
            leadApprovalRequired: true,
            approverUserIds: [$carrierUser->getId(), $rlUser->getId()],
        ));

        /** @var LeadApprovalPolicyInterface $policy */
        $policy = static::getContainer()->get(LeadApprovalPolicyInterface::class);
        /** @var LeadApproverManagerInterface $approverManager */
        $approverManager = static::getContainer()->get(LeadApproverManagerInterface::class);

        self::assertCount(2, $policy->assignedApproverUserIds($facA->getId()));

        // 1. Deactivating carrierUser immediately clears their approver row
        /** @var ToggleUserActiveHandler $toggleActiveHandler */
        $toggleActiveHandler = static::getContainer()->get(ToggleUserActiveHandler::class);
        $toggleActiveHandler->handle(new ToggleUserActiveCommand(
            targetUserId: $carrierUser->getId(),
            active: false,
            actor: $admin,
        ));

        $this->entityManager->clear();
        self::assertSame([$rlUser->getIdString()], array_map(
            static fn (UserId $id): string => $id->toString(),
            $approverManager->findPersistedApproverUserIds($facA->getId()),
        ));

        // 2. Re-scoping rlUser away from facA (only facB retained) immediately removes facA approver row -> emergency fallback active!
        /** @var UpdateUserHandler $updateUserHandler */
        $updateUserHandler = static::getContainer()->get(UpdateUserHandler::class);
        $updateUserHandler->handle(new UpdateUserCommand(
            targetUserId: $rlUser->getId(),
            displayName: $rlUser->getDisplayName(),
            role: UserRole::RegionalLead,
            facilityId: null,
            linkedStaffId: null,
            allowedAreaIds: [],
            actor: $admin,
            carrierId: $carrier->getId(),
            regionalFacilityIds: [$facB->getId()],
        ));

        $this->entityManager->clear();
        self::assertSame([], $approverManager->findPersistedApproverUserIds($facA->getId()));
        self::assertTrue($policy->isEmergencyFallbackActive($facA->getId()));
        self::assertTrue($policy->canActorApproveFacilityLeadRequest($admin, $facA->getId()));

        // 3. Re-enable with rlUser on facB, then detach facB from carrier -> lead_approval_required resets to false & approvers cleared
        $leadConfigHandler->handle(new UpdateFacilityLeadApprovalSettingsCommand(
            actor: $admin,
            facilityId: $facB->getId(),
            leadApprovalRequired: true,
            approverUserIds: [$rlUser->getId()],
        ));
        self::assertTrue($policy->isLeadApprovalRequiredForFacility($facB->getId()));

        /** @var AssignFacilityCarrierHandler $assignCarrierHandler */
        $assignCarrierHandler = static::getContainer()->get(AssignFacilityCarrierHandler::class);
        $assignCarrierHandler->handle(new AssignFacilityCarrierCommand($facB->getId(), null));

        $this->entityManager->clear();
        self::assertFalse($policy->isLeadApprovalRequiredForFacility($facB->getId()));
        self::assertSame([], $approverManager->findPersistedApproverUserIds($facB->getId()));
    }

    public function testShiftChangeHubWithLeadApprovalScalesInConstantQueries(): void
    {
        $this->client->disableReboot();

        $carrier = $this->createCarrier('Traeger ShiftChange O1');
        $facility = $this->createFacility('Kita ShiftChange O1', FacilityType::Kita, 2026, $carrier->getId());
        $leadStaffId = StaffId::fromString('00000000-0000-7000-8000-000000007701');
        $empStaffId = StaffId::fromString('00000000-0000-7000-8000-000000007702');
        $this->seedWorkspaceWithStaff($facility->getId(), 2026, [
            ['id' => $leadStaffId, 'name' => 'Leitung O1'],
            ['id' => $empStaffId, 'name' => 'Mitarbeiter O1'],
        ]);

        $carrierUser = $this->createUser('carrier-sc-o1@example.test', 'Traeger O1', 'CarrierPass123!', UserRole::Carrier, carrierId: $carrier->getId());
        $leadUser = $this->createUser('lead-sc-o1@example.test', 'Leitung O1', 'LeadPass123!', UserRole::Leitung, $facility->getId(), $leadStaffId);
        $empUser = $this->createUser('emp-sc-o1@example.test', 'Mitarbeiter O1', 'EmpPass123!', UserRole::Mitarbeiter, $facility->getId(), $empStaffId);

        /** @var UpdateFacilityLeadApprovalSettingsHandler $updateLeadSettings */
        $updateLeadSettings = static::getContainer()->get(UpdateFacilityLeadApprovalSettingsHandler::class);
        $updateLeadSettings->handle(new UpdateFacilityLeadApprovalSettingsCommand(
            actor: $carrierUser,
            facilityId: $facility->getId(),
            leadApprovalRequired: true,
            approverUserIds: [$carrierUser->getId()],
        ));

        $seedProposals = function (int $from, int $to) use ($facility, $leadStaffId, $leadUser, $empStaffId, $empUser): void {
            $baseDate = new \DateTimeImmutable('2026-06-08 09:00:00', new \DateTimeZone('UTC'));
            for ($i = $from; $i <= $to; ++$i) {
                $isLeadProposal = ($i % 2 === 1);
                $this->entityManager->persist(new ShiftChangeProposalEntity(
                    id: Uuid::v7()->toRfc4122(),
                    facilityId: $facility->getId(),
                    workDate: new \DateTimeImmutable(sprintf('2026-06-%02d', min(28, 8 + $i))),
                    type: ShiftChangeProposalType::ShiftExtension,
                    initialStatus: ShiftChangeProposalStatus::PendingApproval,
                    initiatorStaffId: $isLeadProposal ? $leadStaffId : $empStaffId,
                    initiatorUserId: $isLeadProposal ? $leadUser->getId() : $empUser->getId(),
                    partnerStaffId: null,
                    initiatorOriginalSummary: '08:00-16:00',
                    initiatorProposedBlock1: new ShiftBlockRecord(8, 0, 17, 0),
                    initiatorProposedBlock2: null,
                    partnerOriginalSummary: null,
                    partnerProposedBlock1: null,
                    partnerProposedBlock2: null,
                    reason: sprintf('Grund %d', $i),
                    coverageWarningSummary: null,
                    createdAt: $baseDate->modify(sprintf('+%d minutes', $i)),
                ));
            }
            $this->entityManager->flush();
        };

        $this->loginUserWithMfa($carrierUser);
        $hubUrl = sprintf('/facilities/%s/schedule/changes', $facility->getIdString());

        $seedProposals(1, 2);
        /** @var SqlQueryCounter $counter */
        $counter = static::getContainer()->get(SqlQueryCounter::class);
        $this->entityManager->clear();
        $counter->start();
        try {
            $this->client->request('GET', $hubUrl);
            self::assertResponseIsSuccessful();
        } finally {
            $counter->stop();
        }
        $qSmall = $counter->getCount();

        $seedProposals(3, 10);
        $this->entityManager->clear();
        $counter->start();
        try {
            $this->client->request('GET', $hubUrl);
            self::assertResponseIsSuccessful();
        } finally {
            $counter->stop();
        }
        $qLarge = $counter->getCount();

        self::assertSame($qSmall, $qLarge, sprintf('ShiftChangeProposalService::loadHub() scaled with proposals (small=%d, large=%d).', $qSmall, $qLarge));
    }

    /**
     * @param list<array{id: StaffId, name: string}> $staffSpecs
     */
    private function seedWorkspaceWithStaff(FacilityId $facilityId, int $year, array $staffSpecs): void
    {
        $areaId = AreaId::fromString('00000000-0000-7000-8000-000000009001');
        $staffRecords = [];
        $rows = [];
        foreach ($staffSpecs as $idx => $spec) {
            $staffRecords[] = new StaffMemberRecord(
                id: $spec['id'],
                displayName: $spec['name'],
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
                sortOrder: $idx + 1,
                isActive: true,
                shortName: sprintf('M%d', $idx + 1),
            );
            $rows[] = new EmployeeWeekRecord(
                staffId: $spec['id'],
                days: [
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(8, 0, 16, 0),
                    ),
                ],
            );
        }

        $snapshot = new WorkspaceSnapshot(
            facilityId: $facilityId,
            planningYear: $year,
            facilityName: 'Test Facility',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [],
            staffMembers: $staffRecords,
            weeks: [
                new WeekScheduleRecord(
                    weekNumber: 24,
                    employeeRows: $rows,
                ),
            ],
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save($snapshot);
    }

    private function enableTimeTrackingAndAutoApprove(FacilityEntity $facility): void
    {
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $managed = $facilityRepo->findById($facility->getId());
        self::assertNotNull($managed);
        $managed->updateSettings(
            name: $managed->getName(),
            type: $managed->getType(),
            planningYear: $managed->getPlanningYear(),
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            autoApproveHourlyOvertimeReduction: true,
        );
        $facilityRepo->save($managed);
    }

    private function enableMailNotificationsForUser(UserId $userId, bool $isFictional): void
    {
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $user = $userRepo->findById($userId);
        self::assertNotNull($user);
        $user->setFictionalEmail($isFictional);
        $user->setMailPreferences(new UserMailPreferences(
            receiveNotificationEmails: true,
            receiveRequestDecisionEmails: true,
            receiveOwnScheduleChangeEmails: true,
            receiveSchedulePublishEmail: true,
        ));
        $userRepo->save($user);
    }

    private function seedFacilityMailConfig(FacilityId $facilityId): void
    {
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);

        $config = new MailConfigurationEntity(
            id: Uuid::v7()->toRfc4122(),
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facilityId->toString(),
            isActive: true,
            globalFallbackAllowed: false,
            driver: MailDriverType::Smtp,
            fromEmail: 'kita-e2e@example.org',
            fromName: 'Kita E2E',
            replyToEmail: null,
            settings: new MailTransportSettings(
                smtpHost: 'smtp.example.org',
                smtpPort: 587,
                smtpEncryption: MailTransportSettings::ENCRYPTION_TLS,
                smtpUsername: 'kita-e2e@example.org',
            ),
            encryptedSecretsJson: $codec->encrypt(new MailSecretCredentials(smtpPassword: 'secret-pass')),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: true,
                passwordReset: true,
            ),
            updatedByDisplayName: 'Test Seed',
            now: new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC')),
        );
        $repo->save($config);
    }

    private function refreshEntityManager(): void
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);
        $em->clear();
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function assertPostForbiddenWithSessionCsrf(string $url, string $tokenId, array $payload): void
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
            $token = $csrf->getToken($tokenId)->getValue();
        } finally {
            $requestStack->pop();
            $session->save();
        }

        $this->client->request('POST', $url, array_merge(['_token' => $token], $payload));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, sprintf('Expected HTTP 403 for POST %s', $url));
    }
}
