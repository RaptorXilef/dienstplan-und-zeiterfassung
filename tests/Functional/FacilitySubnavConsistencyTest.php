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
            'Dienstplan-Freigabe-Uebersicht',
            'Dienstplan erstellen / verwalten',
            'Team-Antraege & Genehmigungen',
            'Regel-Studio & Automatisierung',
            'Mitarbeitende',
            'Auto-Planer',
            'Bereichsplan',
            'Mehrzeit-Gutschriften',
            'Stempeluhr-Kiosk oeffnen',
            'Diensttausch & Zeitkorrektur',
            'Leitungs-Uebersicht',
            'Team-Stempelzeiten',
            'Berichte & Auswertungen',
            'Monats-Zeiterfassung',
            'Sammel-Zeiterfassung',
            'Jahresuebersicht',
            'Funktionsuebersicht',
            'Mitarbeiter-Kalender',
            'Jahreswechsel',
            'Einrichtungs-Einstellungen',
            'Code-Vorlagen',
            'Einrichtungs-Konten',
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
            self::assertSame(2, $crawler->filter('nav.app-sidebar-nav [data-nav-sub-toggle]')->count(), sprintf('Expected 2 expandable sub-menus for Leitung on %s', $url));
        }

        // Verify Weiteres <details class="app-nav-more"> auto-opens server-side on Weiteres routes
        $codesCrawler = $this->client->request('GET', sprintf('/facilities/%s/settings/schedule-codes', $id));
        self::assertResponseIsSuccessful();
        self::assertSame(1, $codesCrawler->filter('details.app-nav-more[data-nav-more="facility_management"][open]')->count());
        self::assertSame('Code-Vorlagen', trim($codesCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()));

        $autoScheduleCrawler = $this->client->request('GET', sprintf('/facilities/%s/automation/auto-schedule', $id));
        self::assertResponseIsSuccessful();
        self::assertSame(1, $autoScheduleCrawler->filter('details.app-nav-more[data-nav-more="planning"][open]')->count());
        self::assertSame('Auto-Planer', trim($autoScheduleCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()));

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
            'Ein- & Ausstempeln',
            'Mein Dienstplan',
            'Meine Zeiterfassung (Monat)',
            'Archiv & unterschriebene Boegen',
            'Mein Kalender',
            'Urlaub, Krank & freie Tage',
            'Diensttausch & Zeitkorrektur',
            'Mein Tag (Uebersicht)',
            'Meine Termine',
            'Mein Zeitraumplan',
            'Bereichsplan',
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
            self::assertNotContains('Dienstplan-Freigabe-Uebersicht', $actualLinks);
            self::assertNotContains('Regel-Studio & Automatisierung', $actualLinks);
            self::assertNotContains('Mehrzeit-Gutschriften', $actualLinks);
            self::assertNotContains('Mitarbeitende', $actualLinks);
            self::assertNotContains('Einrichtungs-Konten', $actualLinks);
            self::assertNotContains('Einrichtungs-Einstellungen', $actualLinks);
            self::assertNotContains('Datenexport', $actualLinks);
            self::assertNotContains('E-Mail-Ausgang', $actualLinks);
            self::assertNotContains('Stempeluhr-Kiosk oeffnen', $actualLinks);
            self::assertSame(1, $crawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->count(), sprintf('Expected active aria-current link on %s', $url));
            self::assertSame(1, $crawler->filter('nav.app-sidebar-nav [data-nav-sub-toggle]')->count(), sprintf('Expected 1 expandable sub-menu (my_reporting) for linked Mitarbeiter on %s', $url));
        }

        // Verify employee Meine Zeiterfassung (Monat) lands directly on own current-month timesheet (never /reports hub)
        $dashCrawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $id));
        $myTimesheetHref = $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_reporting"]')->attr('href');
        self::assertSame(sprintf('/facilities/%s/reports/timesheet?staff=%s', $id, $staffId->toString()), $myTimesheetHref);

        // Verify Mein Kalender points directly to /calendar with own staffId (no /reports#calendar detour)
        $myCalendarHref = $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_calendar"]')->attr('href');
        self::assertSame(sprintf('/facilities/%s/calendar?staffId=%s', $id, $staffId->toString()), $myCalendarHref);

        $this->client->followRedirects(true);
        $timesheetCrawler = $this->client->request('GET', $myTimesheetHref);
        $this->client->followRedirects(false);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString(sprintf('/facilities/%s/reports/timesheet/%s/', $id, $staffId->toString()), $this->client->getRequest()->getPathInfo());
        self::assertSame(
            'Meine Zeiterfassung (Monat)',
            trim($timesheetCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()),
        );

        // Verify clicking Archiv & unterschriebene Boegen sets aria-expanded="true" & ancestor-active class on parent
        $archiveHref = $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_reporting_archive"]')->attr('href');
        self::assertNotNull($archiveHref);
        $archiveCrawler = $this->client->request('GET', $archiveHref);
        self::assertResponseIsSuccessful();
        self::assertSame('Archiv & unterschriebene Boegen', trim($archiveCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()));
        self::assertSame('true', $archiveCrawler->filter('nav.app-sidebar-nav [data-nav-sub-toggle="my_reporting"]')->attr('aria-expanded'));
        self::assertSame(1, $archiveCrawler->filter('nav.app-sidebar-nav .app-nav-item-row.is-ancestor-active')->count());

        // Verify visiting a Weiteres item auto-opens <details class="app-nav-more" open>
        $periodHref = $dashCrawler->filter('nav.app-sidebar-nav a[data-nav-item="my_period_schedule"]')->attr('href');
        self::assertNotNull($periodHref);
        $periodCrawler = $this->client->request('GET', $periodHref);
        self::assertResponseIsSuccessful();
        self::assertSame('Mein Zeitraumplan', trim($periodCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()));
        self::assertSame(1, $periodCrawler->filter('details.app-nav-more[data-nav-more="self_service"][open]')->count());
    }

    public function testLinkedLeitungAdditiveOrderDisambiguationAndAppShellDecluttering(): void
    {
        $facility = $this->createFacility('Kita Additiv Leitung', FacilityType::Kita, 2026);
        $facility->addArea(AreaId::fromString('019b2000-0000-7000-8000-000000000051'), 'Krippe');
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        $staffId = StaffId::fromString('019b2000-0000-7000-8000-000000000061');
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
                    displayName: 'Leitung Verbunden',
                    personnelNumber: 'L-61',
                    areaId: AreaId::fromString('019b2000-0000-7000-8000-000000000051'),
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

        $linkedLeitung = $this->createUser(
            email: 'leitung-linked-additive@example.test',
            displayName: 'Leitung Verbunden',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );
        $this->loginUserWithMfa($linkedLeitung);

        $id = $facility->getIdString();
        $crawler = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $id));
        self::assertResponseIsSuccessful();

        // Top-Down Additive Order: Mein Bereich -> Planung & Team -> Leitung & Einrichtung
        $groupOrder = $crawler->filter('nav.app-sidebar-nav [data-nav-group]')->each(
            static fn ($node): string => (string) $node->attr('data-nav-group'),
        );
        self::assertSame(['self_service', 'planning', 'facility_management'], $groupOrder);

        // Zero duplicate hrefs across all 3 blocks
        $allHrefs = $crawler->filter('nav.app-sidebar-nav a.app-sidebar-link')->each(
            static fn ($node): string => (string) $node->attr('href'),
        );
        self::assertSame(array_values(array_unique($allHrefs)), $allHrefs);

        // App-Shell Decluttering: each utility link has exactly ONE home across sidebar & topbar
        $footerLinks = $crawler->filter('.app-sidebar-footer a.app-sidebar-footer-link')->each(
            static fn ($node): string => trim($node->text()),
        );
        self::assertSame(['Support / Fehler melden'], $footerLinks);
        self::assertSame(1, $crawler->filter('aside.app-sidebar a[href^="/support"], header.app-topbar a[href^="/support"]')->count());
        self::assertSame(0, $crawler->filter('#profile-menu-popover a[href^="/support"]')->count());

        self::assertSame(1, $crawler->filter('header.app-topbar a.notification-bell-link[href="/notifications"]')->count());
        self::assertSame(1, $crawler->filter('aside.app-sidebar a[href="/notifications"], header.app-topbar a[href="/notifications"]')->count());
        self::assertSame(0, $crawler->filter('#profile-menu-popover a[href="/notifications"]')->count());

        self::assertSame(1, $crawler->filter('#profile-menu-popover a[href="/account/security"]')->count());
        self::assertSame(1, $crawler->filter('aside.app-sidebar a[href="/account/security"], header.app-topbar a[href="/account/security"]')->count());

        // Active-state disambiguation: ?tab=approvals vs ?tab=requests
        $approvalsCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=approvals', $id));
        self::assertResponseIsSuccessful();
        self::assertSame('Team-Antraege & Genehmigungen', trim($approvalsCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()));

        $ownRequestsCrawler = $this->client->request('GET', sprintf('/facilities/%s/requests?tab=requests', $id));
        self::assertResponseIsSuccessful();
        self::assertSame('Urlaub, Krank & freie Tage', trim($ownRequestsCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()));

        // Active-state disambiguation: ?view=personal vs standard schedule
        $personalScheduleCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/10?view=personal&staff=%s', $id, $staffId->toString()));
        self::assertResponseIsSuccessful();
        self::assertSame('Mein Dienstplan', trim($personalScheduleCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()));

        $teamScheduleCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/10', $id));
        self::assertResponseIsSuccessful();
        self::assertSame('Dienstplan erstellen / verwalten', trim($teamScheduleCrawler->filter('nav.app-sidebar-nav a[aria-current="page"]')->text()));
    }
}
