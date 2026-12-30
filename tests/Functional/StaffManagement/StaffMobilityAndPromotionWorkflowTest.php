<?php

declare(strict_types=1);

namespace App\Tests\Functional\StaffManagement;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\Contracts\Workspace\StaffTransferRepositoryInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\Retention\ProcessAccountRetentionCommand;
use App\Identity\Application\Retention\ProcessAccountRetentionHandler;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfHandler;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfQuery;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ThemePreference;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use Symfony\Component\HttpFoundation\Response;

final class StaffMobilityAndPromotionWorkflowTest extends DatabaseWebTestCase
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

    public function testPermanentTransferPreservesHistoryRebindsUserAndEnforcesRbac(): void
    {
        $this->setClock('2026-02-01 09:00:00');

        $carrier1 = $this->createCarrier('Traeger Eins');
        $carrier2 = $this->createCarrier('Traeger Zwei');

        $facA = $this->createFacility('Kita Alpha', FacilityType::Kita, 2026, $carrier1->getId());
        $facB = $this->createFacility('Kita Beta', FacilityType::Kita, 2026, $carrier1->getId());
        $facC = $this->createFacility('Kita Gamma', FacilityType::Kita, 2026, $carrier1->getId());
        $facForeign = $this->createFacility('Kita Fremd', FacilityType::Kita, 2026, $carrier2->getId());
        $facStandalone = $this->createFacility('Kita Eigenstaendig', FacilityType::Kita, 2026, null);

        $areaA = $this->createArea($facA->getId(), 'Krippe A');
        $areaB = $this->createArea($facB->getId(), 'Elementar B');

        $staffA = $this->createStaff($facA->getId(), 'Klara Wechsel', $areaA, '2025-01-01');
        $staffFuture = $this->createStaff($facA->getId(), 'Tom Zukunft', $areaA, '2025-01-01');
        $staffStandalone = $this->createStaff($facStandalone->getId(), 'Solo Kraft', null, '2025-01-01');

        // Persist historical week schedule in Facility A (KW 2 / 2026) BEFORE transfer
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapA = $workspaceRepo->load($facA->getId(), 2026);
        self::assertNotNull($snapA);
        $workspaceRepo->save($snapA->withWeeks([
            new WeekScheduleRecord(
                weekNumber: 2,
                facilityDayNotices: [],
                employeeRows: [
                    new EmployeeWeekRecord(
                        staffId: $staffA->id,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0)),
                        ],
                    ),
                ],
            ),
        ]));

        // Linked user for Klara Wechsel (Planer with TOTP + dark theme + allowedAreaIds in A)
        $linkedUser = $this->createUser(
            email: 'klara.wechsel@example.test',
            displayName: 'Klara Wechsel',
            plainPassword: 'KlaraSecretPassword123!',
            role: UserRole::Planer,
            facilityId: $facA->getId(),
            linkedStaffId: $staffA->id,
            allowedAreaIds: [$areaA],
        );
        $linkedUser->setThemePreference(ThemePreference::Dark);
        $linkedUser->enableTotp('enc-totp-klara', ['rec1', 'rec2']);
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $userRepo->save($linkedUser);
        $originalPasswordHash = $linkedUser->getPassword();

        $this->createUser(
            email: 'tom.zukunft@example.test',
            displayName: 'Tom Zukunft',
            plainPassword: 'TomSecretPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facA->getId(),
            linkedStaffId: $staffFuture->id,
        );

        $carrierWriter = $this->createUser(
            email: 'carrier.writer@example.test',
            displayName: 'Traeger Schreibrecht',
            plainPassword: 'CarrierPass123!',
            role: UserRole::Carrier,
            carrierId: $carrier1->getId(),
            delegatedPermissions: [Permission::StaffEdit],
        );
        $carrierReadOnly = $this->createUser(
            email: 'carrier.ro@example.test',
            displayName: 'Traeger Leserecht',
            plainPassword: 'CarrierPass123!',
            role: UserRole::Carrier,
            carrierId: $carrier1->getId(),
        );
        $regionalAB = $this->createUser(
            email: 'regional.ab@example.test',
            displayName: 'Regional AB',
            plainPassword: 'RegionalPass123!',
            role: UserRole::RegionalLead,
            carrierId: $carrier1->getId(),
            regionalFacilityIds: [$facA->getId(), $facB->getId()],
        );
        $leitungA = $this->createUser(
            email: 'leitung.a@example.test',
            displayName: 'Leitung A',
            plainPassword: 'LeitungPass123!',
            role: UserRole::Leitung,
            facilityId: $facA->getId(),
        );

        $admin = $this->createUser('admin@example.test', 'Admin', 'AdminPass123!', UserRole::Admin);

        // 1. Standalone facility & unauthorized roles -> strict 403 and hidden UI link
        $this->client->loginUser($leitungA);
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('/mobility', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', sprintf('/facilities/%s/staff/%s/mobility', $facA->getIdString(), $staffA->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->loginUser($carrierReadOnly);
        $this->client->request('GET', sprintf('/facilities/%s/staff/%s/mobility', $facA->getIdString(), $staffA->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->loginUserWithMfa($admin);
        $this->client->request('GET', sprintf('/facilities/%s/staff/%s/mobility', $facStandalone->getIdString(), $staffStandalone->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. ROLE_CARRIER (write) visits mobility page -> 0 duplicate IDs & CSP clean
        $this->client->loginUser($carrierWriter);
        $mobilityUrl = sprintf('/facilities/%s/staff/%s/mobility', $facA->getIdString(), $staffA->id->toString());
        $crawler = $this->client->request('GET', $mobilityUrl);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        $this->assertZeroDuplicateHtmlIds($html);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html);
        self::assertStringContainsString('klara.wechsel@example.test', $html);

        $transferCsrf = (string) $crawler->filter('[data-staff-transfer-card] input[name="_token"]')->attr('value');

        // 3. Cross-carrier transfer -> strict 403
        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/transfer', $facA->getIdString(), $staffA->id->toString()), [
            '_token' => $transferCsrf,
            'target_facility_id' => $facForeign->getIdString(),
            'effective_date' => '2026-02-01',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 4. ROLE_REGIONAL_LEAD transferring to unassigned facility C -> strict 403
        $this->client->loginUser($regionalAB);
        $regCrawler = $this->client->request('GET', $mobilityUrl);
        self::assertResponseIsSuccessful();
        $regCsrf = (string) $regCrawler->filter('[data-staff-transfer-card] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/transfer', $facA->getIdString(), $staffA->id->toString()), [
            '_token' => $regCsrf,
            'target_facility_id' => $facC->getIdString(),
            'effective_date' => '2026-02-01',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 5. Execute immediate permanent transfer (A -> B on 2026-02-01 with carryover balances)
        $this->client->loginUser($carrierWriter);
        $crawler = $this->client->request('GET', $mobilityUrl);
        $transferCsrf = (string) $crawler->filter('[data-staff-transfer-card] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/transfer', $facA->getIdString(), $staffA->id->toString()), [
            '_token' => $transferCsrf,
            'target_facility_id' => $facB->getIdString(),
            'target_area_id' => $areaB->toString(),
            'effective_date' => '2026-02-01',
            'carryover_leave_days' => '4.5',
            'overtime_carryover_minutes' => '90',
            'azv_days' => '1.0',
            'regeneration_days' => '0.5',
            'note' => 'Versetzung in Kita Beta',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facB->getIdString()));

        // Verify Facility A source record closed at 2026-01-31 & historical KW 2 schedule 100% intact
        $reloadedSnapA = $workspaceRepo->load($facA->getId(), 2026);
        self::assertNotNull($reloadedSnapA);
        $closedSource = null;
        foreach ($reloadedSnapA->staffMembers as $m) {
            if ($m->id->equals($staffA->id)) {
                $closedSource = $m;
                break;
            }
        }
        self::assertNotNull($closedSource);
        self::assertSame('2026-01-31', $closedSource->exitDate);
        self::assertCount(1, $reloadedSnapA->weeks);
        self::assertSame(2, $reloadedSnapA->weeks[0]->weekNumber);
        self::assertSame(8, $reloadedSnapA->weeks[0]->employeeRows[0]->days[1]->block1?->startHour);

        // Verify Facility B successor created with exact balances and target area
        $reloadedSnapB = $workspaceRepo->load($facB->getId(), 2026);
        self::assertNotNull($reloadedSnapB);
        $successor = null;
        foreach ($reloadedSnapB->staffMembers as $m) {
            if ($m->displayName === 'Klara Wechsel') {
                $successor = $m;
                break;
            }
        }
        self::assertNotNull($successor);
        self::assertFalse($successor->id->equals($staffA->id));
        self::assertSame('2026-02-01', $successor->entryDate);
        self::assertNull($successor->exitDate);
        self::assertSame($areaB->toString(), $successor->areaId?->toString());
        self::assertEqualsWithDelta(4.5, $successor->carryoverLeaveDays, 0.001);
        self::assertSame(90, $successor->overtimeCarryoverMinutes);
        self::assertEqualsWithDelta(1.0, $successor->azvDays, 0.001);
        self::assertEqualsWithDelta(0.5, $successor->regenerationDays, 0.001);

        // Verify linked user seamlessly rebound to Facility B with credentials, TOTP, theme preserved & stale area cleared
        $this->entityManager->clear();
        $reloadedUser = $userRepo->findByEmail('klara.wechsel@example.test');
        self::assertNotNull($reloadedUser);
        self::assertSame($facB->getIdString(), $reloadedUser->getFacilityIdString());
        self::assertSame($successor->id->toString(), $reloadedUser->getLinkedStaffIdString());
        self::assertSame([], $reloadedUser->getAllowedAreaIdStrings());
        self::assertSame($originalPasswordHash, $reloadedUser->getPassword());
        self::assertTrue($reloadedUser->isTotpEnabled());
        self::assertSame('enc-totp-klara', $reloadedUser->getTotpSecretEncrypted());
        self::assertSame(ThemePreference::Dark, $reloadedUser->getThemePreference());

        // Verify seamless login with original credentials & MFA preserved
        $this->loginUserWithMfa($reloadedUser);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/6', $facB->getIdString()));
        self::assertResponseIsSuccessful();

        // 6. Future transfer (deferred account relink via retention processor on effectiveDate)
        $this->client->disableReboot();
        $this->setClock('2026-02-01 09:00:00');
        $this->client->loginUser($carrierWriter);
        $futureCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/%s/mobility', $facA->getIdString(), $staffFuture->id->toString()));
        self::assertResponseIsSuccessful();
        $futureCsrf = (string) $futureCrawler->filter('[data-staff-transfer-card] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/transfer', $facA->getIdString(), $staffFuture->id->toString()), [
            '_token' => $futureCsrf,
            'target_facility_id' => $facB->getIdString(),
            'effective_date' => '2026-12-30',
        ]);
        $this->client->enableReboot();
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facB->getIdString()));

        // Before 2026-12-30: user still linked to Facility A!
        $this->entityManager->clear();
        /** @var UserRepositoryInterface $freshUserRepo */
        $freshUserRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $tomBefore = $freshUserRepo->findByEmail('tom.zukunft@example.test');
        self::assertNotNull($tomBefore);
        self::assertSame($facA->getIdString(), $tomBefore->getFacilityIdString());

        /** @var StaffTransferRepositoryInterface $transferRepo */
        $transferRepo = static::getContainer()->get(StaffTransferRepositoryInterface::class);
        $tomTransfer = $transferRepo->findByStaffId($staffFuture->id);
        self::assertNotNull($tomTransfer);
        self::assertTrue($tomTransfer->isUserRelinkPending());

        // Advance clock to 2026-12-30 and run ProcessAccountRetentionHandler -> user atomically switches to Facility B
        $this->setClock('2026-12-30 06:00:00');
        /** @var ProcessAccountRetentionHandler $retentionHandler */
        $retentionHandler = static::getContainer()->get(ProcessAccountRetentionHandler::class);
        $retentionHandler->handle(new ProcessAccountRetentionCommand(dryRun: false, source: 'test'));

        $this->entityManager->clear();
        $tomAfter = $freshUserRepo->findByEmail('tom.zukunft@example.test');
        self::assertNotNull($tomAfter);
        self::assertSame($facB->getIdString(), $tomAfter->getFacilityIdString());
        self::assertSame($tomTransfer->targetStaffId, $tomAfter->getLinkedStaffIdString());
        self::assertFalse($transferRepo->findByStaffId($staffFuture->id)?->isUserRelinkPending() ?? true);

        // Audit log contains staff.transferred
        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $auditActions = array_map(
            static fn (SecurityAuditLogEntity $entry): string => $entry->getAction(),
            $auditRepo->findLatest(50),
        );
        self::assertContains(SecurityAuditAction::StaffTransferred->value, $auditActions);
    }

    public function testTemporarySecondmentDoubleBookingGuardAndFailClosedSimpleViewAndPdf(): void
    {
        $this->setClock('2026-01-12 08:00:00');

        $carrier = $this->createCarrier('Traeger Nord');
        $facA = $this->createFacility('Kita Stamm A', FacilityType::Kita, 2026, $carrier->getId());
        $facB = $this->createFacility('Hort Ziel B', FacilityType::Hort, 2026, $carrier->getId());
        $areaA = $this->createArea($facA->getId(), 'Gruppe A1');
        $areaB = $this->createArea($facB->getId(), 'Gruppe B1');

        $staffA = $this->createStaff($facA->getId(), 'Mona Aushilfe', $areaA, '2025-01-01');
        $this->createStaff($facB->getId(), 'Ben Stammkraft', $areaB, '2025-01-01');

        $regional = $this->createUser(
            email: 'regional@example.test',
            displayName: 'Regional Nord',
            plainPassword: 'RegionalPass123!',
            role: UserRole::RegionalLead,
            carrierId: $carrier->getId(),
            regionalFacilityIds: [$facA->getId(), $facB->getId()],
        );
        $leitungA = $this->createUser('leitung.a@example.test', 'Leitung A', 'LeitungPass123!', UserRole::Leitung, $facA->getId());
        $leitungB = $this->createUser('leitung.b@example.test', 'Leitung B', 'LeitungPass123!', UserRole::Leitung, $facB->getId());

        // 1. Create secondment Tue 2026-01-13 .. Thu 2026-01-15 (KW 3/2026)
        $this->client->loginUser($regional);
        $mobilityUrl = sprintf('/facilities/%s/staff/%s/mobility', $facA->getIdString(), $staffA->id->toString());
        $crawler = $this->client->request('GET', $mobilityUrl);
        self::assertResponseIsSuccessful();
        $secCsrf = (string) $crawler->filter('[data-staff-secondment-card] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/secondments', $facA->getIdString(), $staffA->id->toString()), [
            '_token' => $secCsrf,
            'target_facility_id' => $facB->getIdString(),
            'target_area_id' => $areaB->toString(),
            'start_date' => '2026-01-13',
            'end_date' => '2026-01-15',
            'note' => 'Krankheitsvertretung',
        ]);
        self::assertResponseRedirects($mobilityUrl);

        // 2. Overlapping secondment rejected!
        $crawler = $this->client->request('GET', $mobilityUrl);
        $secCsrf2 = (string) $crawler->filter('[data-staff-secondment-card] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/secondments', $facA->getIdString(), $staffA->id->toString()), [
            '_token' => $secCsrf2,
            'target_facility_id' => $facB->getIdString(),
            'start_date' => '2026-01-14',
            'end_date' => '2026-01-16',
        ]);
        self::assertResponseRedirects($mobilityUrl);
        /** @var StaffSecondmentRepositoryInterface $secRepo */
        $secRepo = static::getContainer()->get(StaffSecondmentRepositoryInterface::class);
        self::assertCount(1, $secRepo->listForFacility($facA->getId()));

        // 3. Facility A KW 3: shows seconded badge & REJECTS conflicting shift save on Tue (2026-01-13)
        $this->client->loginUser($leitungA);
        $schedACrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/3', $facA->getIdString()));
        self::assertResponseIsSuccessful();
        $schedAHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Abgeordnet nach Hort Ziel B', $schedAHtml);

        $saveCsrfA = (string) $schedACrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');
        $this->client->request(
            method: 'POST',
            uri: sprintf('/facilities/%s/schedule/2026/3/save', $facA->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $saveCsrfA],
            content: json_encode([
                'selectedAreaId' => null,
                'detailLevel' => 1,
                'rows' => [[
                    'staffId' => $staffA->id->toString(),
                    'weeklyWorkDaysOverride' => null,
                    'extraRowVisible' => false,
                    'days' => [
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '08:00', 'block1End' => '15:00'],
                    ],
                ]],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // 4. Facility B KW 3: renders temporary row, ALLOWS shift on Tue (inside range), REJECTS Mon (outside range)
        $this->client->loginUser($leitungB);
        $schedBCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/3', $facB->getIdString()));
        self::assertResponseIsSuccessful();
        $schedBHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Mona Aushilfe', $schedBHtml);
        self::assertStringContainsString('Aushilfe aus Kita Stamm A', $schedBHtml);

        $saveCsrfB = (string) $schedBCrawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // Reject Mon (day 1 = 2026-01-12, outside [13..15])
        $this->client->request(
            method: 'POST',
            uri: sprintf('/facilities/%s/schedule/2026/3/save', $facB->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $saveCsrfB],
            content: json_encode([
                'selectedAreaId' => null,
                'detailLevel' => 1,
                'rows' => [[
                    'staffId' => $staffA->id->toString(),
                    'weeklyWorkDaysOverride' => null,
                    'extraRowVisible' => false,
                    'days' => [
                        '1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '15:00'],
                    ],
                ]],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // Allow Tue (day 2 = 2026-01-13, inside [13..15])
        $this->client->request(
            method: 'POST',
            uri: sprintf('/facilities/%s/schedule/2026/3/save', $facB->getIdString()),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $saveCsrfB],
            content: json_encode([
                'selectedAreaId' => null,
                'detailLevel' => 1,
                'rows' => [[
                    'staffId' => $staffA->id->toString(),
                    'weeklyWorkDaysOverride' => null,
                    'extraRowVisible' => false,
                    'days' => [
                        '2' => ['dayOfWeek' => 2, 'block1Start' => '08:00', 'block1End' => '15:00'],
                    ],
                ]],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // 5. Simple view (Schlicht / Aushang) & Simple PDF are strictly fail-closed!
        $this->client->loginUser($leitungA);
        $simpleACrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/3?view=simple', $facA->getIdString()));
        self::assertResponseIsSuccessful();
        $simpleAText = $simpleACrawler->filter('[data-simple-schedule-sheet]')->text();
        self::assertStringContainsString('Abwesend', $simpleAText);
        self::assertStringNotContainsString('Hort Ziel B', $simpleAText);
        self::assertStringNotContainsString('Abgeordnet', $simpleAText);

        $this->client->loginUser($leitungB);
        $simpleBCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/3?view=simple', $facB->getIdString()));
        self::assertResponseIsSuccessful();
        $simpleBText = $simpleBCrawler->filter('[data-simple-schedule-sheet]')->text();
        self::assertStringContainsString('Mona Aushilfe', $simpleBText);
        self::assertStringContainsString('08:00 - 15:00', $simpleBText);
        self::assertStringNotContainsString('Kita Stamm A', $simpleBText);

        /** @var BuildWeeklySchedulePdfHandler $pdfHandler */
        $pdfHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        $pdfSimpleA = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $facA->getId(),
            year: 2026,
            weekNumber: 3,
            actor: $leitungA,
            mode: BuildWeeklySchedulePdfQuery::MODE_SIMPLE,
        ));
        self::assertTrue($pdfSimpleA->areaGroups[0]->rows[0]->days[2]->simpleCell?->isAbsent() ?? false);

        // 6. Automatic return in KW 4 (after end_date 2026-01-15)
        $this->client->loginUser($leitungB);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/4', $facB->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Mona Aushilfe', (string) $this->client->getResponse()->getContent());

        // 7. Cancel secondment -> unlocks Facility A immediately
        $secondments = $secRepo->listForFacility($facA->getId());
        $secondmentId = $secondments[0]->id;

        $this->client->loginUser($regional);
        $crawler = $this->client->request('GET', $mobilityUrl);
        $cancelTrigger = $crawler->filter(sprintf(
            'button[data-row-dialog-target="cancel-secondment-dialog"][data-row-action*="%s/cancel"]',
            $secondmentId,
        ));
        self::assertCount(1, $cancelTrigger);
        $cancelCsrf = (string) $cancelTrigger->attr('data-row-csrf');
        self::assertNotSame('', $cancelCsrf);
        $this->client->disableReboot();
        $this->setClock('2026-01-12 08:00:00');
        $this->client->request('POST', sprintf('/facilities/%s/staff/secondments/%s/cancel', $facA->getIdString(), $secondmentId), [
            '_token' => $cancelCsrf,
            'redirect_staff_id' => $staffA->id->toString(),
        ]);
        $this->client->enableReboot();
        self::assertResponseRedirects($mobilityUrl);

        $this->client->loginUser($leitungA);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/3', $facA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Abgeordnet nach Hort Ziel B', (string) $this->client->getResponse()->getContent());
    }

    public function testSeamlessRolePromotionWorkflowAcrossAllHierarchyLevels(): void
    {
        $this->setClock('2026-01-20 10:00:00');

        $carrier = $this->createCarrier('Traeger Aufstieg');
        $facA = $this->createFacility('Kita Aufstieg A', FacilityType::Kita, 2026, $carrier->getId());
        $facB = $this->createFacility('Hort Aufstieg B', FacilityType::Hort, 2026, $carrier->getId());
        $areaA = $this->createArea($facA->getId(), 'Krippe');

        $staff1 = $this->createStaff($facA->getId(), 'Lisa Karriere', $areaA, '2024-01-01');
        $staff2 = $this->createStaff($facA->getId(), 'Paul Freigestellt', $areaA, '2024-01-01');

        $emp1 = $this->createUser(
            email: 'lisa.karriere@example.test',
            displayName: 'Lisa Karriere',
            plainPassword: 'LisaPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facA->getId(),
            linkedStaffId: $staff1->id,
        );
        $emp1->setThemePreference(ThemePreference::Dark);
        $emp1->enableTotp('enc-totp-lisa', ['r1']);

        $emp2 = $this->createUser(
            email: 'paul.freigestellt@example.test',
            displayName: 'Paul Freigestellt',
            plainPassword: 'PaulPassword123!',
            role: UserRole::Planer,
            facilityId: $facA->getId(),
            linkedStaffId: $staff2->id,
            allowedAreaIds: [$areaA],
        );

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $userRepo->save($emp1);
        $userRepo->save($emp2);
        $lisaOriginalHash = $emp1->getPassword();

        $regional = $this->createUser(
            email: 'reg@example.test',
            displayName: 'Regionalleitung',
            plainPassword: 'RegPassword123!',
            role: UserRole::RegionalLead,
            carrierId: $carrier->getId(),
            regionalFacilityIds: [$facA->getId(), $facB->getId()],
        );
        $carrierUser = $this->createUser(
            email: 'carrier@example.test',
            displayName: 'Traeger',
            plainPassword: 'CarrierPassword123!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
        );
        $admin = $this->createUser('admin@example.test', 'Admin', 'AdminPassword123!', UserRole::Admin);
        $otherLeitung = $this->createUser('leitung@example.test', 'Leitung', 'LeitungPass123!', UserRole::Leitung, $facA->getId());

        // 1. ROLE_LEITUNG cannot see promotion card and gets 403 on direct POST
        $this->client->loginUser($otherLeitung);
        $this->client->request('GET', sprintf('/accounts/%s/edit', $emp1->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-account-promote-card]');
        $this->client->request('POST', sprintf('/accounts/%s/promote', $emp1->getIdString()), [
            '_token' => 'any',
            'target_role' => UserRole::Leitung->value,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. ROLE_REGIONAL_LEAD promotes Lisa -> ROLE_LEITUNG (keep staff link) & Paul -> ROLE_LEITUNG (detach staff link)
        $this->client->loginUser($regional);
        $editCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $emp1->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-account-promote-card]');
        $editHtml = (string) $this->client->getResponse()->getContent();
        $this->assertZeroDuplicateHtmlIds($editHtml);
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $editHtml);

        $promoteCsrf1 = (string) $editCrawler->filter('[data-account-promote-form] input[name="_token"]')->attr('value');

        // Attempting promotion to ROLE_REGIONAL_LEAD by ROLE_REGIONAL_LEAD -> 403!
        $this->client->request('POST', sprintf('/accounts/%s/promote', $emp1->getIdString()), [
            '_token' => $promoteCsrf1,
            'target_role' => UserRole::RegionalLead->value,
            'regional_facility_ids' => [$facA->getIdString()],
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Valid promotion to ROLE_LEITUNG (keep)
        $this->client->request('POST', sprintf('/accounts/%s/promote', $emp1->getIdString()), [
            '_token' => $promoteCsrf1,
            'target_role' => UserRole::Leitung->value,
            'target_facility_id' => $facA->getIdString(),
            'staff_link_mode' => 'keep',
        ]);
        self::assertResponseRedirects(sprintf('/accounts/%s/edit', $emp1->getIdString()));

        $this->entityManager->clear();
        $lisaAsLeitung = $userRepo->findByEmail('lisa.karriere@example.test');
        self::assertNotNull($lisaAsLeitung);
        self::assertSame(UserRole::Leitung, $lisaAsLeitung->highestRole());
        self::assertSame($staff1->id->toString(), $lisaAsLeitung->getLinkedStaffIdString());
        self::assertSame($lisaOriginalHash, $lisaAsLeitung->getPassword());
        self::assertTrue($lisaAsLeitung->isTotpEnabled());
        self::assertSame(ThemePreference::Dark, $lisaAsLeitung->getThemePreference());

        // Paul -> ROLE_LEITUNG (detach)
        $editCrawler2 = $this->client->request('GET', sprintf('/accounts/%s/edit', $emp2->getIdString()));
        $promoteCsrf2 = (string) $editCrawler2->filter('[data-account-promote-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/accounts/%s/promote', $emp2->getIdString()), [
            '_token' => $promoteCsrf2,
            'target_role' => UserRole::Leitung->value,
            'target_facility_id' => $facA->getIdString(),
            'staff_link_mode' => 'detach',
        ]);
        self::assertResponseRedirects(sprintf('/accounts/%s/edit', $emp2->getIdString()));

        $this->entityManager->clear();
        $paulAsLeitung = $userRepo->findByEmail('paul.freigestellt@example.test');
        self::assertNotNull($paulAsLeitung);
        self::assertSame(UserRole::Leitung, $paulAsLeitung->highestRole());
        self::assertNull($paulAsLeitung->getLinkedStaffId());
        self::assertSame([], $paulAsLeitung->getAllowedAreaIdStrings());

        // 3. ROLE_CARRIER promotes Lisa (ROLE_LEITUNG) -> ROLE_REGIONAL_LEAD (A & B), preserving staff link by default!
        $this->client->loginUser($carrierUser);
        $carrierEditCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $emp1->getIdString()));
        self::assertResponseIsSuccessful();
        $carrierPromoteCsrf = (string) $carrierEditCrawler->filter('[data-account-promote-form] input[name="_token"]')->attr('value');

        // Carrier attempting promotion to ROLE_CARRIER -> 403!
        $this->client->request('POST', sprintf('/accounts/%s/promote', $emp1->getIdString()), [
            '_token' => $carrierPromoteCsrf,
            'target_role' => UserRole::Carrier->value,
            'target_carrier_id' => $carrier->getIdString(),
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Valid promotion to ROLE_REGIONAL_LEAD (preserves linkedStaffId within same carrier)
        $this->client->request('POST', sprintf('/accounts/%s/promote', $emp1->getIdString()), [
            '_token' => $carrierPromoteCsrf,
            'target_role' => UserRole::RegionalLead->value,
            'target_carrier_id' => $carrier->getIdString(),
            'regional_facility_ids' => [$facA->getIdString(), $facB->getIdString()],
        ]);
        self::assertResponseRedirects(sprintf('/accounts/%s/edit', $emp1->getIdString()));

        $this->entityManager->clear();
        $lisaAsRegional = $userRepo->findByEmail('lisa.karriere@example.test');
        self::assertNotNull($lisaAsRegional);
        self::assertSame(UserRole::RegionalLead, $lisaAsRegional->highestRole());
        self::assertNull($lisaAsRegional->getFacilityId());
        self::assertSame($staff1->id->toString(), $lisaAsRegional->getLinkedStaffIdString());
        self::assertSame($carrier->getIdString(), $lisaAsRegional->getCarrierIdString());
        self::assertSame($lisaOriginalHash, $lisaAsRegional->getPassword());
        self::assertTrue($lisaAsRegional->isTotpEnabled());

        /** @var RegionalLeadScopeLookupInterface $scopeLookup */
        $scopeLookup = static::getContainer()->get(RegionalLeadScopeLookupInterface::class);
        $assignedIds = array_map(
            static fn (FacilityId $fid): string => $fid->toString(),
            $scopeLookup->findAssignedFacilityIds($lisaAsRegional->getId()),
        );
        self::assertCount(2, $assignedIds);
        self::assertContains($facA->getIdString(), $assignedIds);
        self::assertContains($facB->getIdString(), $assignedIds);

        // 4. ROLE_ADMIN promotes Lisa (ROLE_REGIONAL_LEAD) -> ROLE_CARRIER (clears regional facility assignments!)
        $this->loginUserWithMfa($admin);
        $adminEditCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $emp1->getIdString()));
        self::assertResponseIsSuccessful();
        $adminPromoteCsrf = (string) $adminEditCrawler->filter('[data-account-promote-form] input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/promote', $emp1->getIdString()), [
            '_token' => $adminPromoteCsrf,
            'target_role' => UserRole::Carrier->value,
            'target_carrier_id' => $carrier->getIdString(),
        ]);
        self::assertResponseRedirects(sprintf('/accounts/%s/edit', $emp1->getIdString()));

        $this->entityManager->clear();
        $lisaAsCarrier = $userRepo->findByEmail('lisa.karriere@example.test');
        self::assertNotNull($lisaAsCarrier);
        self::assertSame(UserRole::Carrier, $lisaAsCarrier->highestRole());
        self::assertSame($carrier->getIdString(), $lisaAsCarrier->getCarrierIdString());
        self::assertSame($lisaOriginalHash, $lisaAsCarrier->getPassword());
        self::assertTrue($lisaAsCarrier->isTotpEnabled());
        self::assertSame(ThemePreference::Dark, $lisaAsCarrier->getThemePreference());
        self::assertSame([], $scopeLookup->findAssignedFacilityIds($lisaAsCarrier->getId()));

        // Verify historical staff record in Facility A is still 100% intact
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapA = $workspaceRepo->load($facA->getId(), 2026);
        self::assertNotNull($snapA);
        $foundStaff1 = false;
        foreach ($snapA->staffMembers as $m) {
            if ($m->id->equals($staff1->id)) {
                $foundStaff1 = true;
                break;
            }
        }
        self::assertTrue($foundStaff1);

        // Audit log contains user.promoted
        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $auditActions = array_map(
            static fn (SecurityAuditLogEntity $entry): string => $entry->getAction(),
            $auditRepo->findLatest(50),
        );
        self::assertContains(SecurityAuditAction::UserPromoted->value, $auditActions);
    }

    private function setClock(string $dateTime): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable($dateTime, new \DateTimeZone('Europe/Berlin')));
    }

    private function createArea(FacilityId $facilityId, string $name): AreaId
    {
        /** @var CreateAreaHandler $handler */
        $handler = static::getContainer()->get(CreateAreaHandler::class);

        return $handler->handle(new CreateAreaCommand($facilityId, $name))->getId();
    }

    private function createStaff(
        FacilityId $facilityId,
        string $name,
        ?AreaId $areaId,
        string $entryDate,
    ): StaffMemberRecord {
        /** @var CreateStaffMemberHandler $handler */
        $handler = static::getContainer()->get(CreateStaffMemberHandler::class);

        return $handler->handle(new CreateStaffMemberCommand(
            facilityId: $facilityId,
            displayName: $name,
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
            entryDate: $entryDate,
        ));
    }

    private function assertZeroDuplicateHtmlIds(string $html): void
    {
        preg_match_all('/(?<=\s)id="([^"]+)"/', $html, $matches);
        $counts = array_count_values($matches[1]);
        $duplicates = array_filter($counts, static fn (int $count): bool => $count > 1);
        self::assertSame([], $duplicates, 'Duplicate HTML IDs found: '.implode(', ', array_keys($duplicates)));
    }
}
