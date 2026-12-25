<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\StaffId;

final class FacilitySubnavConsistencyTest extends DatabaseWebTestCase
{
    public function testLeitungSeesIdenticalCompleteSubnavAcrossAllFacilityPages(): void
    {
        $facility = $this->createFacility('Kita Subnav Konsistenz', FacilityType::Kita, 2026);
        $facility->addArea(AreaId::fromString('019b2000-0000-7000-8000-000000000011'), 'Krippe');
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        $staffId = StaffId::fromString('019b2000-0000-7000-8000-000000000021');
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Testkraft Subnav',
                    personnelNumber: 'S-01',
                    areaId: AreaId::fromString('019b2000-0000-7000-8000-000000000011'),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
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

        $leitung = $this->createUser(
            email: 'leitung-subnav-all@example.test',
            displayName: 'Leitung Subnav All',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->loginUserWithMfa($leitung);

        $id = $facility->getIdString();
        $expectedLinks = [
            'Leitungs-Cockpit',
            'Mitarbeitende',
            'Einrichtungs-Konten',
            'Antraege & Kontingente',
            'Team-Stempeluhr',
            'Mehrzeit-Gutschriften',
            'Berichte & Jahresabschluss',
            'Monats-Zeiterfassung',
            'Sammel-Zeiterfassung',
            'Bereichs- & Etagenplan',
            'Funktionsuebersicht',
            'Mitarbeiter-Kalender',
            'Jahreszusammenfassung',
            'Jahreswechsel',
            'Einstellungen',
            'Notiz- & Code-Vorlagen',
            'Wochen-Planungsmatrix',
            'Freigabe-Uebersicht',
            'Tausch & Freigaben',
            'Automatisierung',
            'Auto-Planer',
        ];

        $pages = [
            sprintf('/facilities/%s/dashboard', $id),
            sprintf('/facilities/%s/schedule/2026/10', $id),
            sprintf('/facilities/%s/schedule/releases', $id),
            sprintf('/facilities/%s/schedule/changes', $id),
            sprintf('/facilities/%s/reports', $id),
            sprintf('/facilities/%s/functions', $id),
            sprintf('/facilities/%s/reports/areas/2026/10', $id),
            sprintf('/facilities/%s/reports/annual/2026', $id),
            sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $id, $staffId->toString()),
            sprintf('/facilities/%s/reports/timesheet/bulk/2026/3', $id),
            sprintf('/facilities/%s/reports/year-rollover/2026', $id),
            sprintf('/facilities/%s/calendar/year/2026/%s', $id, $staffId->toString()),
            sprintf('/facilities/%s/calendar/month/2026/3/%s', $id, $staffId->toString()),
            sprintf('/facilities/%s/requests', $id),
            sprintf('/facilities/%s/automation', $id),
            sprintf('/facilities/%s/automation/auto-schedule', $id),
            sprintf('/facilities/%s/staff', $id),
            sprintf('/facilities/%s/staff/new', $id),
            sprintf('/facilities/%s/time-tracking', $id),
            sprintf('/facilities/%s/time-tracking/overview', $id),
            sprintf('/facilities/%s/overtime-credits', $id),
            sprintf('/facilities/%s/settings', $id),
            sprintf('/facilities/%s/settings/schedule-codes', $id),
            sprintf('/accounts?facility=%s', $id),
        ];

        foreach ($pages as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful(sprintf('Failed to load %s', $url));
            self::assertSame(1, $crawler->filter('nav.app-sidebar-nav')->count(), sprintf('Expected exactly 1 sidebar nav on %s', $url));

            $actualLinks = $crawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
                static fn ($node): string => trim($node->text()),
            );
            $actualHrefs = $crawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
                static fn ($node): string => (string) $node->attr('href'),
            );
            self::assertSame($expectedLinks, $actualLinks, sprintf('Sidebar nav mismatch on %s', $url));
            self::assertSame(array_values(array_unique($actualHrefs)), $actualHrefs, sprintf('Duplicate sidebar hrefs on %s', $url));
            self::assertNotContains('Datenexport', $actualLinks);
            self::assertNotContains('E-Mail-Ausgang', $actualLinks);
            self::assertSame(0, $crawler->filter('[data-nav-group="self_service"]')->count(), sprintf('Unlinked Leitung must not see Mein Bereich on %s', $url));
            self::assertSame(1, $crawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->count(), sprintf('Expected active aria-current link on %s', $url));
            self::assertSame(3, $crawler->filter('nav.app-sidebar-nav [data-nav-sub-toggle]')->count(), sprintf('Expected 3 expandable sub-menus for Leitung on %s', $url));
        }

        // Verify clicking direct sub-item targets from the sidebar returns 200 OK (following 302 where applicable)
        $dashboardCrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $id));
        foreach (['reporting_timesheet', 'reporting_timesheet_bulk', 'reporting_functions', 'reporting_year_rollover'] as $subKey) {
            $href = $dashboardCrawler->filter(sprintf('nav.app-sidebar-nav a[data-nav-item="%s"]', $subKey))->attr('href');
            self::assertNotNull($href);
            $this->client->followRedirects(true);
            $subCrawler = $this->client->request('GET', $href);
            $this->client->followRedirects(false);
            self::assertResponseIsSuccessful(sprintf('Direct sub-item "%s" (%s) must resolve to 200 OK', $subKey, $href));
            self::assertSame(1, $subCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->count());
            self::assertSame('true', $subCrawler->filter('nav.app-sidebar-nav [data-nav-sub-toggle="reporting"]')->attr('aria-expanded'));
        }
    }

    public function testMitarbeiterSeesIdenticalRoleAccurateSubnavAcrossAllAccessibleFacilityPages(): void
    {
        $facility = $this->createFacility('Kita Subnav MA', FacilityType::Kita, 2026);
        $facility->addArea(AreaId::fromString('019b2000-0000-7000-8000-000000000031'), 'Elementar');
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        $staffId = StaffId::fromString('019b2000-0000-7000-8000-000000000041');
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Mitarbeiterin Subnav',
                    personnelNumber: 'M-41',
                    areaId: AreaId::fromString('019b2000-0000-7000-8000-000000000031'),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 35.0,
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

        $employee = $this->createUser(
            email: 'ma-subnav@example.test',
            displayName: 'Mitarbeiterin Subnav',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );
        $this->loginUserWithMfa($employee);

        $id = $facility->getIdString();
        $expectedLinks = [
            'Mein Tag',
            'Meine Stempeluhr',
            'Mein Dienstplan',
            'Mein Kalender',
            'Tausch & Zeit anpassen',
            'Meine Tagesereignisse',
            'Meine Antraege',
            'Meine Zeiterfassung',
            'Mein Zeitraumplan',
            'Bereichsplan',
            'Berichte-Uebersicht',
        ];

        $pages = [
            sprintf('/facilities/%s/dashboard', $id),
            sprintf('/facilities/%s/schedule/2026/10', $id),
            sprintf('/facilities/%s/calendar/year/2026', $id),
            sprintf('/facilities/%s/calendar/month/2026/3', $id),
            sprintf('/facilities/%s/schedule/changes', $id),
            sprintf('/facilities/%s/schedule/my-events', $id),
            sprintf('/facilities/%s/reports', $id),
            sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $id, $staffId->toString()),
            sprintf('/facilities/%s/reports/employee-schedule/%s?preset=month', $id, $staffId->toString()),
            sprintf('/facilities/%s/requests', $id),
            sprintf('/facilities/%s/time-tracking', $id),
        ];

        foreach ($pages as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful(sprintf('Failed to load %s as ROLE_MITARBEITER', $url));
            self::assertSame(1, $crawler->filter('nav.app-sidebar-nav')->count(), sprintf('Expected 1 sidebar nav on %s', $url));
            self::assertSame(1, $crawler->filter('nav.app-sidebar-nav [data-nav-group]')->count(), sprintf('Expected only Mein Bereich group on %s', $url));

            $actualLinks = $crawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
                static fn ($node): string => trim($node->text()),
            );
            $actualHrefs = $crawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
                static fn ($node): string => (string) $node->attr('href'),
            );
            self::assertSame($expectedLinks, $actualLinks, sprintf('Employee sidebar nav mismatch on %s', $url));
            self::assertSame(array_values(array_unique($actualHrefs)), $actualHrefs, sprintf('Duplicate employee sidebar hrefs on %s', $url));
            self::assertNotContains('Freigabe-Uebersicht', $actualLinks);
            self::assertNotContains('Automatisierung', $actualLinks);
            self::assertNotContains('Mehrzeit-Gutschriften', $actualLinks);
            self::assertNotContains('Mitarbeitende', $actualLinks);
            self::assertNotContains('Einrichtungs-Konten', $actualLinks);
            self::assertNotContains('Einstellungen', $actualLinks);
            self::assertNotContains('Datenexport', $actualLinks);
            self::assertNotContains('E-Mail-Ausgang', $actualLinks);
            self::assertSame(1, $crawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->count(), sprintf('Expected active aria-current link on %s', $url));
            self::assertSame(2, $crawler->filter('nav.app-sidebar-nav [data-nav-sub-toggle]')->count(), sprintf('Expected 2 expandable sub-menus for linked Mitarbeiter on %s', $url));
        }

        // Verify employee Meine Zeiterfassung lands directly on own current-month timesheet (never /reports hub)
        $dashCrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $id));
        $myTimesheetHref = $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_reporting"]')->attr('href');
        self::assertSame(sprintf('/facilities/%s/reports/timesheet?staff=%s', $id, $staffId->toString()), $myTimesheetHref);

        $this->client->followRedirects(true);
        $timesheetCrawler = $this->client->request('GET', $myTimesheetHref);
        $this->client->followRedirects(false);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(sprintf('/facilities/%s/reports/timesheet/%s/', $id, $staffId->toString()), $this->client->getRequest()->getPathInfo());
        self::assertSame(
            'Meine Zeiterfassung',
            trim($timesheetCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()),
        );

        // Verify clicking child Mein Zeitraumplan sets aria-expanded="true" & ancestor-active class on parent
        $periodHref = $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_period_schedule"]')->attr('href');
        self::assertNotNull($periodHref);
        $periodCrawler = $this->client->request('GET', $periodHref);
        self::assertResponseIsSuccessful();
        self::assertSame('Mein Zeitraumplan', trim($periodCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()));
        self::assertSame('true', $periodCrawler->filter('nav.app-sidebar-nav [data-nav-sub-toggle="my_reporting"]')->attr('aria-expanded'));
        self::assertSame(1, $periodCrawler->filter('nav.app-sidebar-nav .app-nav-item-row.is-ancestor-active')->count());
    }
}
