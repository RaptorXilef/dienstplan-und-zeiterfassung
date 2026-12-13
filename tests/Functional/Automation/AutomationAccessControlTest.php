<?php

declare(strict_types=1);

namespace App\Tests\Functional\Automation;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffingRuleRecord;
use App\Contracts\Workspace\WeekTemplateRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class AutomationAccessControlTest extends DatabaseWebTestCase
{
    public function testMitarbeiterGets403OnAutomationAndSeesNoCoveragePanelInSchedule(): void
    {
        $facility = $this->createFacility('Kita MA Block', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Max Mitarbeiter'));

        // Seed an active staffing rule so we verify it is NEVER leaked to ROLE_MITARBEITER
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        $workspaceRepo->save($snapshot->withAutomationConfig(
            AutomationConfigRecord::withDefaultShiftTypes()->withStaffingRules([
                new StaffingRuleRecord(
                    id: '0195b6a0-0000-7000-8000-000000009001',
                    name: 'Geheime Leitungsregel',
                    areaId: null,
                    weekdays: [1],
                    shiftTypeId: null,
                    startHour: 6,
                    startMinute: 15,
                    endHour: 7,
                    endMinute: 30,
                    minStaff: 2,
                    minQualifiedAdults: 1,
                ),
            ]),
        ));

        $mitarbeiter = $this->createUser(
            email: 'ma-auto-block@example.test',
            displayName: 'Max Mitarbeiter',
            plainPassword: 'PasswordMa123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staff->id,
        );
        $this->client->loginUser($mitarbeiter);

        $this->client->request('GET', sprintf('/facilities/%s/automation', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/automation/shift-types/save', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Besetzungspruefung (Ampel)', $html);
        self::assertStringNotContainsString('Geheime Leitungsregel', $html);
    }

    public function testCrossTenantUserGets403OnOtherFacilityAutomation(): void
    {
        $facilityA = $this->createFacility('Kita Tenant A', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $facilityB = $this->createFacility('Kita Tenant B', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        $leitungA = $this->createUser(
            email: 'leitung-auto-a@example.test',
            displayName: 'Leitung A',
            plainPassword: 'PasswordA123!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );
        $this->client->loginUser($leitungA);

        $this->client->request('GET', sprintf('/facilities/%s/automation', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/automation/staffing-rules/save', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAreaRestrictedPlanerCannotModifyFacilityRulesAndTemplateApplyIsAreaScoped(): void
    {
        $facility = $this->createFacility('Kita Planer Auto', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaAllowed = $createArea->handle(new CreateAreaCommand($facility->getId(), 'EG Krippe'));
        $areaForbidden = $createArea->handle(new CreateAreaCommand($facility->getId(), 'OG Hort'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffAllowed = $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Erlaubt MA', areaId: $areaAllowed->getId()));
        $staffForbidden = $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Fremd MA', areaId: $areaForbidden->getId()));

        $templateId = '0195b6a0-0000-7000-8000-000000009010';
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        $workspaceRepo->save($snapshot->withAutomationConfig(
            AutomationConfigRecord::withDefaultShiftTypes()->withWeekTemplates([
                new WeekTemplateRecord(
                    id: $templateId,
                    name: 'Gesamthaus Vorlage',
                    rows: [
                        new EmployeeWeekRecord($staffAllowed->id, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 14, 0))]),
                        new EmployeeWeekRecord($staffForbidden->id, [1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 0, 14, 0))]),
                    ],
                ),
            ]),
        ));

        $planer = $this->createUser(
            email: 'planer-scoped-auto@example.test',
            displayName: 'Planer Krippe',
            plainPassword: 'PasswordPlaner123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$areaAllowed->getId()],
        );
        $this->client->loginUser($planer);

        $baseUrl = sprintf('/facilities/%s/automation', $facility->getIdString());

        // Can view Automation Hub
        $crawler = $this->client->request('GET', $baseUrl);
        self::assertResponseIsSuccessful();

        // CANNOT modify facility-wide shift types or staffing rules -> 403
        $this->client->request('POST', $baseUrl.'/shift-types/save', [
            'code' => 'X',
            'name' => 'Verboten',
            'start_time' => '08:00',
            'end_time' => '09:00',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', $baseUrl.'/staffing-rules/save', [
            'name' => 'Verboten Regel',
            'start_time' => '08:00',
            'end_time' => '09:00',
            'weekdays' => ['1'],
            'min_staff' => '1',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // CAN apply week template, and ONLY allowed area staff is modified!
        $applyForm = $crawler->selectButton('Vorlage anwenden')->form([
            'from_week' => '2',
            'to_week' => '2',
        ]);
        $this->client->submit($applyForm);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        $reloaded = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($reloaded);
        self::assertCount(1, $reloaded->weeks);
        self::assertCount(1, $reloaded->weeks[0]->employeeRows);
        self::assertTrue($reloaded->weeks[0]->employeeRows[0]->staffId->equals($staffAllowed->id));
    }

    public function testCarrierReadOnlyGets403OnWritesWhileAuthorizedCarrierSucceeds(): void
    {
        $carrier = $this->createCarrier('Traeger Automation');
        $facility = $this->createFacility('Kita Traeger Auto', FacilityType::Kita, 2026, FacilityStorageMode::Database, $carrier->getId());

        $readOnlyCarrier = $this->createUser(
            email: 'carrier-ro-auto@example.test',
            displayName: 'Traeger ReadOnly',
            plainPassword: 'PasswordCarrier123!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
        );
        $this->loginUserWithMfa($readOnlyCarrier);

        $baseUrl = sprintf('/facilities/%s/automation', $facility->getIdString());

        // Read-only carrier can view /automation
        $this->client->request('GET', $baseUrl);
        self::assertResponseIsSuccessful();

        // Read-only carrier gets 403 on write actions
        $this->client->request('POST', $baseUrl.'/shift-types/restore-defaults');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', $baseUrl.'/staffing-rules/load-defaults');
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Admin-authorized carrier with ScheduleEdit succeeds!
        $writeCarrier = $this->createUser(
            email: 'carrier-rw-auto@example.test',
            displayName: 'Traeger Write',
            plainPassword: 'PasswordCarrier123!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
            delegatedPermissions: [Permission::ScheduleEdit],
        );
        $this->loginUserWithMfa($writeCarrier);

        $crawler = $this->client->request('GET', $baseUrl);
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->selectButton('Kita/Hort Standard-Regelwerk laden')->form());
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Fruehdienst (Mindestbesetzung)');
    }
}
