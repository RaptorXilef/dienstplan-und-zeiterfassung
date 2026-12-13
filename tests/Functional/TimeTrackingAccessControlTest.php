<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\RetroactiveEdit\RetroactivelyEditTimeRecordCommand;
use App\TimeTracking\Application\RetroactiveEdit\RetroactivelyEditTimeRecordHandler;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;

final class TimeTrackingAccessControlTest extends DatabaseWebTestCase
{
    public function testMitarbeiterPlanerDelegationAndCrossTenantIsolation(): void
    {
        $facilityA = $this->createFacility('Kita Alpha', planningYear: 2026, storageMode: FacilityStorageMode::Database);
        $facilityB = $this->createFacility('Kita Beta', planningYear: 2026, storageMode: FacilityStorageMode::Database);

        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        foreach ([$facilityA, $facilityB] as $facility) {
            $settingsHandler->handle(new UpdateFacilitySettingsCommand(
                facilityId: $facility->getId(),
                name: $facility->getName(),
                type: $facility->getType(),
                planningYear: 2026,
                breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
                defaultViewDetailLevel: 3,
                timeTrackingEnabled: true,
                overtimeCalculationSource: OvertimeCalculationSource::Schedule,
            ));
        }

        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area1 = $areaHandler->handle(new CreateAreaCommand($facilityA->getId(), 'Krippe'));
        $area2 = $areaHandler->handle(new CreateAreaCommand($facilityA->getId(), 'Elementar'));

        $staffArea1Id = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000000bb01');
        $staffArea2Id = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000000bb02');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facilityA->getId(),
            planningYear: 2026,
            facilityName: $facilityA->getName(),
            facilityType: $facilityA->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [
                new FacilityAreaSummary($area1->getId(), $facilityA->getId(), $area1->getName(), 0),
                new FacilityAreaSummary($area2->getId(), $facilityA->getId(), $area2->getName(), 1),
            ],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffArea1Id,
                    displayName: 'Mitarbeiter Krippe',
                    personnelNumber: null,
                    areaId: $area1->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
                new StaffMemberRecord(
                    id: $staffArea2Id,
                    displayName: 'Mitarbeiter Elementar',
                    personnelNumber: null,
                    areaId: $area2->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 40.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                ),
            ],
            weeks: [],
        ));

        $leitungA = $this->createUser(
            email: 'leitung-a-acl@example.test',
            displayName: 'Leitung Alpha',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );
        $planerArea1 = $this->createUser(
            email: 'planer-a-acl@example.test',
            displayName: 'Planer Krippe',
            plainPassword: 'Password12345!',
            role: UserRole::Planer,
            facilityId: $facilityA->getId(),
            allowedAreaIds: [$area1->getId()],
        );
        $mitarbeiter1 = $this->createUser(
            email: 'ma1-a-acl@example.test',
            displayName: 'Mitarbeiter Krippe',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA->getId(),
            linkedStaffId: $staffArea1Id,
        );
        $mitarbeiter2 = $this->createUser(
            email: 'ma2-a-acl@example.test',
            displayName: 'Mitarbeiter Elementar',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA->getId(),
            linkedStaffId: $staffArea2Id,
        );
        $leitungB = $this->createUser(
            email: 'leitung-b-acl@example.test',
            displayName: 'Leitung Beta',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facilityB->getId(),
        );

        // Seed a retroactively edited record for staffArea2 so we can test cross-employee respond denial
        /** @var RetroactivelyEditTimeRecordHandler $retroHandler */
        $retroHandler = static::getContainer()->get(RetroactivelyEditTimeRecordHandler::class);
        $recordStaff2 = $retroHandler->handle(new RetroactivelyEditTimeRecordCommand(
            facilityId: $facilityA->getId(),
            staffId: $staffArea2Id,
            workDateIso: '2026-06-15',
            block1Start: '08:00',
            block1End: '16:30',
            block2Start: null,
            block2End: null,
            stampedBreakMinutes: 30,
            reason: 'Fehlenden Arbeitstag nachgetragen',
            actor: $leitungA,
        ));

        // 1. ROLE_MITARBEITER gets 403 on /overview, /records/edit, and responding to another employee's record
        $this->loginUserWithMfa($mitarbeiter1);
        $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/time-tracking/overview');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/time-tracking/records/edit', [
            '_token' => 'unauthorized-token',
            'staff_id' => $staffArea1Id->toString(),
            'work_date' => '2026-06-15',
            'block1_start' => '08:00',
            'block1_end' => '16:30',
            'stamped_break_minutes' => '30',
            'reason' => 'Unberechtigter Versuch',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/time-tracking/records/'.$recordStaff2->getId().'/respond', [
            '_token' => 'unauthorized-token',
            'decision' => 'confirm',
        ]);
        self::assertResponseStatusCodeSame(403);

        // 2. ROLE_PLANER without TimeTrackingEditRetroactive gets 403 on /records/edit
        $this->loginUserWithMfa($planerArea1);
        $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/time-tracking/overview?month=2026-06');
        self::assertResponseIsSuccessful();

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/time-tracking/records/edit', [
            '_token' => 'unauthorized-token',
            'staff_id' => $staffArea1Id->toString(),
            'work_date' => '2026-06-15',
            'block1_start' => '08:00',
            'block1_end' => '16:30',
            'stamped_break_minutes' => '30',
            'reason' => 'Planer ohne Delegation',
        ]);
        self::assertResponseStatusCodeSame(403);

        // 3. Leitung delegates TimeTrackingEditRetroactive to Planer via Account Management UI
        $this->loginUserWithMfa($leitungA);
        $editUserCrawler = $this->client->request('GET', '/accounts/'.$planerArea1->getIdString().'/edit');
        self::assertResponseIsSuccessful();
        $userEditToken = $editUserCrawler->filter('form[action$="/edit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/accounts/'.$planerArea1->getIdString().'/edit', [
            '_token' => $userEditToken,
            'display_name' => $planerArea1->getDisplayName(),
            'role' => UserRole::Planer->value,
            'facility_id' => $facilityA->getIdString(),
            'allowed_area_ids' => [$area1->getIdString()],
            'delegated_permissions' => [Permission::TimeTrackingEditRetroactive->value],
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedPlaner = $userRepo->findById($planerArea1->getId());
        self::assertNotNull($reloadedPlaner);
        self::assertTrue($reloadedPlaner->hasEffectivePermission(Permission::TimeTrackingEditRetroactive));

        // 4. Delegated Planer succeeds ONLY for staff in allowedAreaIds (Area 1), gets 403 for Area 2
        $this->loginUserWithMfa($reloadedPlaner);
        $planerOverview = $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/time-tracking/overview?month=2026-06');
        self::assertResponseIsSuccessful();
        $planerEditToken = $planerOverview->filter('form[action$="/records/edit"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/time-tracking/records/edit', [
            '_token' => $planerEditToken,
            'staff_id' => $staffArea1Id->toString(),
            'work_date' => '2026-06-15',
            'block1_start' => '08:00',
            'block1_end' => '16:30',
            'stamped_break_minutes' => '30',
            'reason' => 'Korrektur durch delegierten Planer fuer Krippe',
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var TimeRecordRepositoryInterface $recordRepo */
        $recordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $createdByPlaner = $recordRepo->findByFacilityStaffAndDate($facilityA->getId(), $staffArea1Id, new \DateTimeImmutable('2026-06-15'));
        self::assertNotNull($createdByPlaner);
        self::assertSame(TimeEntryConfirmationStatus::PendingEmployeeConfirmation, $createdByPlaner->getConfirmationStatus());

        // Planer tries editing staff in Area 2 -> MUST be 403!
        $planerOverview2 = $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/time-tracking/overview?month=2026-06');
        $planerEditToken2 = $planerOverview2->filter('form[action$="/records/edit"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/time-tracking/records/edit', [
            '_token' => $planerEditToken2,
            'staff_id' => $staffArea2Id->toString(),
            'work_date' => '2026-06-16',
            'block1_start' => '08:00',
            'block1_end' => '16:30',
            'stamped_break_minutes' => '30',
            'reason' => 'Unzulaessiger Bereich Elementar',
        ]);
        self::assertResponseStatusCodeSame(403);

        // 5. Cross-tenant isolation: Facility B user gets 403 across ALL Facility A time-tracking routes
        $this->loginUserWithMfa($leitungB);
        $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/time-tracking');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/time-tracking/overview');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/time-tracking/punch', [
            '_token' => 'cross-tenant-token',
            'action' => 'check_in',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/time-tracking/records/edit', [
            '_token' => 'cross-tenant-token',
            'staff_id' => $staffArea1Id->toString(),
            'work_date' => '2026-06-15',
            'block1_start' => '08:00',
            'block1_end' => '16:00',
            'stamped_break_minutes' => '30',
            'reason' => 'Fremder Mandant Versuch',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/time-tracking/records/'.$recordStaff2->getId().'/respond', [
            '_token' => 'cross-tenant-token',
            'decision' => 'confirm',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Sanity check that $mitarbeiter2 is used and can confirm own record
        $this->loginUserWithMfa($mitarbeiter2);
        $ma2Dash = $this->client->request('GET', '/facilities/'.$facilityA->getIdString().'/time-tracking');
        self::assertResponseIsSuccessful();
        $ma2Token = $ma2Dash->filter('form[action$="/respond"] input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', '/facilities/'.$facilityA->getIdString().'/time-tracking/records/'.$recordStaff2->getId().'/respond', [
            '_token' => $ma2Token,
            'decision' => 'confirm',
        ]);
        self::assertResponseRedirects('/facilities/'.$facilityA->getIdString().'/time-tracking');
    }
}
