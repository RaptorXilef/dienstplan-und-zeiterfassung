<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionFactoryInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class ShiftChangeWorkflowTest extends DatabaseWebTestCase
{
    public function testShiftSwapAgreedByBothEmployeesAppliesAutomaticallyWithNonBlockingCoverageWarning(): void
    {
        $facility = $this->createFacility('Kita Tausch Konsens', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ma1 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Eins', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));
        $ma2 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Zwei', isMinor: false, weeklyWorkDays: 5, weeklyHours: 30.0, annualLeaveDays: 30.0));

        // Seed KW 6 (2026-02-02 = Monday) with MA1 06:15-14:45 and MA2 08:00-14:00, plus Early Shift rule 06:15-07:30 minStaff=1
        // Swapping MA1 to 07:30-16:00 and MA2 to 11:30-17:30 leaves 06:15-07:30 uncovered -> triggers non-blocking coverage warning!
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $config = AutomationConfigRecord::withDefaultShiftTypes()->withStaffingRules([
            new StaffingRuleRecord(
                id: 'rule-early-0615',
                name: 'Fruehdienst',
                areaId: null,
                weekdays: [1],
                shiftTypeId: null,
                startHour: 6,
                startMinute: 15,
                endHour: 7,
                endMinute: 30,
                minStaff: 1,
                minQualifiedAdults: 1,
            ),
        ]);

        $workspaceRepo->save(
            $snapshot
                ->withAutomationConfig($config)
                ->withWeeks([
                    new WeekScheduleRecord(
                        weekNumber: 6,
                        employeeRows: [
                            new EmployeeWeekRecord($ma1->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(6, 15, 14, 45))]),
                            new EmployeeWeekRecord($ma2->id, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 14, 0))]),
                        ],
                    ),
                ]),
        );

        $userMa1 = $this->createUser('ma1-swap@example.test', 'MA Eins', 'PasswordSwap1!', UserRole::Mitarbeiter, $facility->getId(), $ma1->id);
        $userMa2 = $this->createUser('ma2-swap@example.test', 'MA Zwei', 'PasswordSwap2!', UserRole::Mitarbeiter, $facility->getId(), $ma2->id);

        // 1. MA1 proposes swap with individual custom times
        $this->client->loginUser($userMa1);
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes?date=2026-02-02', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $swapForm = $crawler->selectButton('Diensttausch vorschlagen')->form([
            'work_date' => '2026-02-02',
            'partner_staff_id' => $ma2->id->toString(),
            'initiator_block1_start' => '07:30',
            'initiator_block1_end' => '16:00',
            'partner_block1_start' => '11:30',
            'partner_block1_end' => '17:30',
            'reason' => 'Unterschiedliche Stunden tauschen',
        ]);
        $this->client->submit($swapForm);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        // Non-blocking warning shown on submission
        self::assertSelectorTextContains('body', 'Besetzungshinweis');

        $this->entityManager->clear();
        /** @var list<ShiftChangeProposalEntity> $proposals */
        $proposals = $this->entityManager->getRepository(ShiftChangeProposalEntity::class)->findAll();
        self::assertCount(1, $proposals);
        $proposal = $proposals[0];
        self::assertSame(ShiftChangeProposalStatus::PendingPartner, $proposal->getStatus());
        self::assertNotNull($proposal->getCoverageWarningSummary());

        // 2. MA2 logs in and accepts -> automatically Approved & applied to schedule (no manager required!)
        $this->client->loginUser($userMa2);
        $ma2Crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Offene Tauschanfragen an Sie');
        self::assertSelectorTextContains('body', 'Besetzungshinweis');

        $acceptForm = $ma2Crawler->selectButton('Tausch zustimmen')->form();
        $this->client->submit($acceptForm);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'von beiden Mitarbeitenden bestaetigt');
        self::assertSelectorTextContains('body', 'Besetzungshinweis');

        // Verify persisted status & applied shift times in KW 6
        $this->entityManager->clear();
        $reloadedProposal = $this->entityManager->getRepository(ShiftChangeProposalEntity::class)->find($proposal->getId());
        self::assertNotNull($reloadedProposal);
        self::assertSame(ShiftChangeProposalStatus::Approved, $reloadedProposal->getStatus());

        $updatedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($updatedSnapshot);
        $rowsByStaff = [];
        foreach ($updatedSnapshot->weeks as $week) {
            if ($week->weekNumber === 6) {
                foreach ($week->employeeRows as $row) {
                    $rowsByStaff[$row->staffId->toString()] = $row;
                }
            }
        }

        $ma1Block = $rowsByStaff[$ma1->id->toString()]->days[1]->block1 ?? null;
        $ma2Block = $rowsByStaff[$ma2->id->toString()]->days[1]->block1 ?? null;
        self::assertNotNull($ma1Block);
        self::assertSame([7, 30, 16, 0], [$ma1Block->startHour, $ma1Block->startMinute, $ma1Block->endHour, $ma1Block->endMinute]);
        self::assertNotNull($ma2Block);
        self::assertSame([11, 30, 17, 30], [$ma2Block->startHour, $ma2Block->startMinute, $ma2Block->endHour, $ma2Block->endMinute]);
    }

    public function testShiftSwapConfirmedDirectlyByPlanner(): void
    {
        $facility = $this->createFacility('Kita Tausch Planer', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ma1 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Alpha', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));
        $ma2 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Beta', isMinor: false, weeklyWorkDays: 5, weeklyHours: 30.0, annualLeaveDays: 30.0));

        $userMa1 = $this->createUser('ma-alpha@example.test', 'MA Alpha', 'PasswordAlpha1!', UserRole::Mitarbeiter, $facility->getId(), $ma1->id);
        $planer = $this->createUser('planer-swap@example.test', 'Planer Direct', 'PasswordPlaner1!', UserRole::Planer, $facility->getId());

        $this->client->loginUser($userMa1);
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes?date=2026-02-03', $facility->getIdString()));
        $this->client->submit($crawler->selectButton('Diensttausch vorschlagen')->form([
            'work_date' => '2026-02-03',
            'partner_staff_id' => $ma2->id->toString(),
            'initiator_block1_start' => '07:30',
            'initiator_block1_end' => '16:00',
            'partner_block1_start' => '10:00',
            'partner_block1_end' => '16:00',
        ]));
        self::assertResponseRedirects();

        // Dienstplaner confirms PendingPartner swap directly with 1 click
        $this->client->loginUser($planer);
        $planerCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $this->client->submit($planerCrawler->selectButton('Bestaetigen & Uebernehmen')->form());
        self::assertResponseRedirects();

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $updatedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($updatedSnapshot);

        $rowsByStaff = [];
        foreach ($updatedSnapshot->weeks as $week) {
            if ($week->weekNumber === 6) {
                foreach ($week->employeeRows as $row) {
                    $rowsByStaff[$row->staffId->toString()] = $row;
                }
            }
        }
        $ma1Tue = $rowsByStaff[$ma1->id->toString()]->days[2]->block1 ?? null;
        $ma2Tue = $rowsByStaff[$ma2->id->toString()]->days[2]->block1 ?? null;
        self::assertNotNull($ma1Tue);
        self::assertSame([7, 30, 16, 0], [$ma1Tue->startHour, $ma1Tue->startMinute, $ma1Tue->endHour, $ma1Tue->endMinute]);
        self::assertNotNull($ma2Tue);
        self::assertSame([10, 0, 16, 0], [$ma2Tue->startHour, $ma2Tue->startMinute, $ma2Tue->endHour, $ma2Tue->endMinute]);
    }

    public function testSickCoverageAndShiftExtensionKeepSickEntryUntouchedAndProtectPrivacy(): void
    {
        $facility = $this->createFacility('Kita Vertretung', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ma1 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Krank', isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));
        $ma2 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facility->getId(), displayName: 'MA Helfer', isMinor: false, weeklyWorkDays: 5, weeklyHours: 30.0, annualLeaveDays: 30.0));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        $workspaceRepo->save($snapshot->withWeeks([
            new WeekScheduleRecord(
                weekNumber: 6,
                employeeRows: [
                    new EmployeeWeekRecord($ma1->id, [
                        1 => new DayEntryRecord(1, null, null, 'Krank mit Attest'),
                        2 => new DayEntryRecord(2, null, null, 'Krank'),
                    ]),
                    new EmployeeWeekRecord($ma2->id, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 0, 15, 0)),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(9, 0, 15, 0)),
                    ]),
                ],
            ),
        ]));

        $userMa2 = $this->createUser('ma2-cov@example.test', 'MA Helfer', 'PasswordCov1!', UserRole::Mitarbeiter, $facility->getId(), $ma2->id);
        $leitung = $this->createUser('leitung-cov@example.test', 'Leitung Cov', 'PasswordLeit1!', UserRole::Leitung, $facility->getId());

        // Privacy check: ROLE_MITARBEITER must NOT see "Krank mit Attest", only neutral "Abwesend (Vertretung benoetigt)"
        $this->client->loginUser($userMa2);
        $ma2Crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes?date=2026-02-02', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Krank mit Attest', $html);
        self::assertStringContainsString('Abwesend (Vertretung benoetigt)', $html);

        // MA2 submits SickCoverage / ShiftExtension 07:30-16:00 for 2026-02-02
        $covForm = $ma2Crawler->selectButton('Vertretung / Verlaengerung melden')->form([
            'type' => 'sick_coverage',
            'work_date' => '2026-02-02',
            'partner_staff_id' => $ma1->id->toString(),
            'initiator_block1_start' => '07:30',
            'initiator_block1_end' => '16:00',
            'reason' => 'Uebernahme Gruppe 1',
        ]);
        $this->client->submit($covForm);
        self::assertResponseRedirects();

        // Still masked for MA2 on reload
        $this->client->followRedirect();
        self::assertStringNotContainsString('Krank mit Attest', (string) $this->client->getResponse()->getContent());

        // Leitung confirms -> MA2 updated to 07:30-16:00, MA1 remains "Krank mit Attest"
        $this->client->loginUser($leitung);
        $leitungCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        // Leitung sees full sick reason
        self::assertStringContainsString('Krank mit Attest', (string) $this->client->getResponse()->getContent());

        $this->client->submit($leitungCrawler->selectButton('Bestaetigen & Uebernehmen')->form());
        self::assertResponseRedirects();

        $updatedSnapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($updatedSnapshot);
        $rowsByStaff = [];
        foreach ($updatedSnapshot->weeks as $week) {
            if ($week->weekNumber === 6) {
                foreach ($week->employeeRows as $row) {
                    $rowsByStaff[$row->staffId->toString()] = $row;
                }
            }
        }

        // MA1 still sick with no work block
        self::assertNull($rowsByStaff[$ma1->id->toString()]->days[1]->block1);
        self::assertSame('Krank mit Attest', $rowsByStaff[$ma1->id->toString()]->days[1]->dayNote);

        // MA2 updated to 07:30-16:00
        $ma2Mon = $rowsByStaff[$ma2->id->toString()]->days[1]->block1 ?? null;
        self::assertNotNull($ma2Mon);
        self::assertSame([7, 30, 16, 0], [$ma2Mon->startHour, $ma2Mon->startMinute, $ma2Mon->endHour, $ma2Mon->endMinute]);
    }

    public function testAccessControlEnforcesCrossTenantPartnerIdentityAndAreaRestrictedPlaner(): void
    {
        $facilityA = $this->createFacility('Kita ACL A', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $facilityB = $this->createFacility('Kita ACL B', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area1 = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Gruppe 1'));
        $area2 = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Gruppe 2'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $ma1 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facilityA->getId(), displayName: 'MA G2 Eins', areaId: $area2->getId(), isMinor: false, weeklyWorkDays: 5, weeklyHours: 40.0, annualLeaveDays: 30.0));
        $ma2 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facilityA->getId(), displayName: 'MA G2 Zwei', areaId: $area2->getId(), isMinor: false, weeklyWorkDays: 5, weeklyHours: 30.0, annualLeaveDays: 30.0));
        $ma3 = $createStaff->handle(new CreateStaffMemberCommand(facilityId: $facilityA->getId(), displayName: 'MA G1 Drei', areaId: $area1->getId(), isMinor: false, weeklyWorkDays: 5, weeklyHours: 30.0, annualLeaveDays: 30.0));

        $userMa1 = $this->createUser('ma1-acl@example.test', 'MA G2 Eins', 'PasswordAcl1!', UserRole::Mitarbeiter, $facilityA->getId(), $ma1->id);
        $userMa3 = $this->createUser('ma3-acl@example.test', 'MA G1 Drei', 'PasswordAcl3!', UserRole::Mitarbeiter, $facilityA->getId(), $ma3->id);
        $areaPlaner = $this->createUser('planer-g1@example.test', 'Planer G1', 'PasswordAcl4!', UserRole::Planer, $facilityA->getId(), allowedAreaIds: [$area1->getId()]);
        $otherTenantLeitung = $this->createUser('leitung-b@example.test', 'Leitung B', 'PasswordAcl5!', UserRole::Leitung, $facilityB->getId());

        // MA1 submits swap with MA2 (both in Area 2)
        $this->client->loginUser($userMa1);
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/changes?date=2026-02-02', $facilityA->getIdString()));
        $this->client->submit($crawler->selectButton('Diensttausch vorschlagen')->form([
            'work_date' => '2026-02-02',
            'partner_staff_id' => $ma2->id->toString(),
            'initiator_block1_start' => '07:30',
            'initiator_block1_end' => '16:00',
            'partner_block1_start' => '11:30',
            'partner_block1_end' => '17:30',
        ]));
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var ShiftChangeProposalEntity $proposal */
        $proposal = $this->entityManager->getRepository(ShiftChangeProposalEntity::class)->findAll()[0];

        // 1. Cross-tenant user gets 403
        $this->client->loginUser($otherTenantLeitung);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/changes', $facilityA->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. Unrelated employee MA3 cannot accept MA2's swap -> 403
        $this->client->loginUser($userMa3);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/changes', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();
        $acceptToken = $this->generateCsrfTokenForSession('shift_change_accept_partner_'.$proposal->getId());
        $this->client->request('POST', sprintf('/facilities/%s/schedule/changes/%s/accept-partner', $facilityA->getIdString(), $proposal->getId()), [
            '_token' => $acceptToken,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. Area-restricted ROLE_PLANER (only Area 1) cannot approve proposal for Area 2 staff -> 403
        $this->client->loginUser($areaPlaner);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/changes', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();
        $approveToken = $this->generateCsrfTokenForSession('shift_change_approve_'.$proposal->getId());
        $this->client->request('POST', sprintf('/facilities/%s/schedule/changes/%s/approve', $facilityA->getIdString(), $proposal->getId()), [
            '_token' => $approveToken,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testFileZipModeShowsDatabaseRequiredNoticeOnChangesPage(): void
    {
        $facility = $this->createFacility('Kita FileZip Changes', FacilityType::Kita, 2026, FacilityStorageMode::FileZip);
        $leitung = $this->createUser('leitung-zip-chg@example.test', 'Leitung ZIP', 'PasswordZipChg1!', UserRole::Leitung, $facility->getId());

        $this->client->loginUser($leitung);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/changes', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Datenbank-Modus erforderlich');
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

        /** @var RequestStack $requestStack */
        $requestStack = static::getContainer()->get('request_stack');
        $fakeRequest = Request::create('/');
        $fakeRequest->setSession($session);
        $requestStack->push($fakeRequest);

        try {
            /** @var CsrfTokenManagerInterface $csrfManager */
            $csrfManager = static::getContainer()->get('security.csrf.token_manager');
            $token = $csrfManager->getToken($tokenId)->getValue();
            $session->save();

            return $token;
        } finally {
            $requestStack->pop();
        }
    }
}
