<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageCarriers\CreateCarrierCommand;
use App\Facility\Application\ManageCarriers\CreateCarrierHandler;
use App\Identity\Application\CreateUser\CreateUserCommand;
use App\Identity\Application\CreateUser\CreateUserHandler;
use App\Identity\Application\ManagePermissionGroups\CreatePermissionGroupCommand;
use App\Identity\Application\ManagePermissionGroups\CreatePermissionGroupHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetQuery;
use App\SharedKernel\Domain\StaffId;

final class NavigationAndAccountUxTest extends DatabaseWebTestCase
{
    public function testTopLevelNavigationPlacesCarrierBeforeFacilitiesForAdmins(): void
    {
        $admin = $this->createUser('admin-nav@example.test', 'Admin Nav', 'Password12345!', UserRole::Admin);
        $this->loginUserWithMfa($admin);

        $crawler = $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();

        $groupKeys = $crawler->filter('nav.app-sidebar-nav [data-nav-group]')->each(
            static fn ($node): string => (string) $node->attr('data-nav-group'),
        );
        self::assertSame(['carrier', 'system'], $groupKeys);

        $orgLinks = $crawler->filter('nav.app-sidebar-nav [data-nav-group="carrier"] a.app-sidebar-link')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertSame(['Einrichtungen', 'Traeger verwalten'], $orgLinks);

        $systemLinks = $crawler->filter('nav.app-sidebar-nav [data-nav-group="system"] a.app-sidebar-link')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertSame(['Benutzerkonten', 'Support-Postfach', 'Einrichtungstypen'], $systemLinks);
        self::assertNotContains('System & Wartung', $systemLinks);
        self::assertNotContains('Audit-Log', $systemLinks);
    }

    public function testFacilityPagesRenderSingleUnifiedSubnavWithAccountsForLeitungAndNoLegacyBar(): void
    {
        $facility = $this->createFacility('Kita Subnav Test', 'kita', 2026);
        $leitung = $this->createUser(
            email: 'leitung-subnav@example.test',
            displayName: 'Leitung Subnav',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        $facilityPages = [
            sprintf('/facilities/%s/dashboard', $facility->getIdString()),
            sprintf('/facilities/%s/settings', $facility->getIdString()),
            sprintf('/facilities/%s/staff', $facility->getIdString()),
            sprintf('/facilities/%s/reports', $facility->getIdString()),
            sprintf('/facilities/%s/requests', $facility->getIdString()),
        ];

        foreach ($facilityPages as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();

            // Exactly ONE unified sidebar navigation
            self::assertSame(1, $crawler->filter('nav.app-sidebar-nav')->count(), sprintf('Expected 1 app-sidebar-nav on %s', $url));

            // Sidebar includes Einrichtungs-Konten for Leitung
            $subnavTexts = $crawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
                static fn ($node): string => trim($node->text()),
            );
            self::assertContains('Einrichtungs-Konten', $subnavTexts, sprintf('Expected Einrichtungs-Konten in sidebar on %s', $url));

            // Page header must NOT duplicate main facility tabs (no legacy "Leiste 1")
            $headerActionTexts = $crawler->filter('.page-header .card-actions a')->each(
                static fn ($node): string => trim($node->text()),
            );
            self::assertNotContains('Wochenplan', $headerActionTexts, sprintf('Found legacy duplicate Wochenplan button on %s', $url));
            self::assertNotContains('Berichte', $headerActionTexts, sprintf('Found legacy duplicate Berichte button on %s', $url));
            self::assertNotContains('Einstellungen', $headerActionTexts, sprintf('Found legacy duplicate Einstellungen button on %s', $url));
        }
    }

    public function testCarrierShortCodeAndFictionalLoginEmailAllowEmployeeLogin(): void
    {
        $admin = $this->createUser('admin-fict@example.test', 'Admin Fict', 'Password12345!', UserRole::Admin);
        $this->loginUserWithMfa($admin);

        // 1. Create carrier with shortCode = 'jus' and loginDomainSuffix = 'de' via UI
        $crawler = $this->client->request('GET', '/carriers');
        self::assertResponseIsSuccessful();
        $carrierForm = $crawler->selectButton('Traeger anlegen')->form([
            'name' => 'Jugend und Soziales',
            'short_code' => 'jus',
            'login_domain_suffix' => 'de',
        ]);
        $this->client->submit($carrierForm);
        self::assertResponseRedirects('/carriers');

        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('*@jus.de', (string) $this->client->getResponse()->getContent());

        /** @var CreateCarrierHandler $carrierHandler */
        $carrierHandler = static::getContainer()->get(CreateCarrierHandler::class);
        $carrier2 = $carrierHandler->handle(new CreateCarrierCommand('Traeger Zwei', 't2', 'org'));
        self::assertSame('t2.org', $carrier2->getLoginDomain());

        $facility = $this->createFacility('Kita JUS', 'kita', 2026, carrierId: $carrier2->getId());

        // 2. Create ROLE_MITARBEITER account with fictional email 1234@jus.de
        $this->createUser(
            email: '1234@jus.de',
            displayName: 'Mitarbeiter Fiktiv',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        // 3. Log out admin and log in with fictional login email 1234@jus.de
        $this->client->getCookieJar()->clear();
        $this->submitLoginForm('1234@jus.de', 'Password12345!');
        self::assertResponseRedirects();

        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Mitarbeiter Fiktiv', (string) $this->client->getResponse()->getContent());
    }

    public function testServerRejectsPermissionGroupTargetRoleMismatch(): void
    {
        $superAdmin = $this->createUser('sa-pg@example.test', 'Superadmin PG', 'Password12345!', UserRole::SuperAdmin);
        $facility = $this->createFacility('Kita PG Mismatch', 'kita', 2026);

        /** @var CreatePermissionGroupHandler $groupHandler */
        $groupHandler = static::getContainer()->get(CreatePermissionGroupHandler::class);
        $planerGroup = $groupHandler->handle(new CreatePermissionGroupCommand(
            actor: $superAdmin,
            code: 'planer_plus',
            name: 'Planer Plus',
            description: 'Nur fuer Planer',
            targetRole: UserRole::Planer,
            permissions: [Permission::FacilityView, Permission::ScheduleViewPublic, Permission::ScheduleEdit, Permission::StaffEdit],
        ));

        /** @var CreateUserHandler $userHandler */
        $userHandler = static::getContainer()->get(CreateUserHandler::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('passt nicht zur');

        $userHandler->handle(new CreateUserCommand(
            email: 'ma-mismatch@example.test',
            displayName: 'Mismatch User',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            permissionGroupId: $planerGroup->getId(),
            actor: $superAdmin,
        ));
    }

    public function testNewFacilityDefaultsToTrackedTimeWhileReportingUsesScheduleWhenTimeTrackingDisabled(): void
    {
        $facility = $this->createFacility('Kita Default Tracked', 'kita', 2026);

        // Default overtimeCalculationSource is now TrackedTime while timeTrackingEnabled is false
        self::assertFalse($facility->isTimeTrackingEnabled());
        self::assertSame(OvertimeCalculationSource::TrackedTime, $facility->getOvertimeCalculationSource());

        $leitung = $this->createUser(
            email: 'leitung-default@example.test',
            displayName: 'Leitung Default',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $staffId = StaffId::fromString('019b1000-0000-7000-8000-0000000000bb');
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Testkraft Report',
                    personnelNumber: 'R-10',
                    areaId: null,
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
            ],
        ));

        /** @var BuildEmployeeTimesheetHandler $timesheetHandler */
        $timesheetHandler = static::getContainer()->get(BuildEmployeeTimesheetHandler::class);
        $timesheet = $timesheetHandler->handle(new BuildEmployeeTimesheetQuery(
            facilityId: $facility->getId(),
            staffId: $staffId,
            year: 2026,
            month: 5,
            actor: $leitung,
        ));

        // Guard remains active: since timeTrackingEnabled === false, reporting does NOT use tracked time
        self::assertFalse($timesheet->usesTrackedTime);
    }
}
