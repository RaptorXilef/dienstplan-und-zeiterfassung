<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityStorageMode;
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
        $facility = $this->createFacility('Kita Subnav Konsistenz', FacilityType::Kita, 2026, FacilityStorageMode::Database);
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
            'Dashboard',
            'Wochenplan',
            'Freigabe-Uebersicht',
            'Tausch & Vertretung',
            'Berichte',
            'Stempeluhr',
            'Mehrzeit-Gutschriften',
            'Antraege',
            'Automatisierung',
            'Mitarbeitende',
            'Benutzerkonten',
            'Einstellungen',
        ];

        $pages = [
            sprintf('/facilities/%s/dashboard', $id),
            sprintf('/facilities/%s/schedule/2026/10', $id),
            sprintf('/facilities/%s/schedule/releases', $id),
            sprintf('/facilities/%s/schedule/changes', $id),
            sprintf('/facilities/%s/reports', $id),
            sprintf('/facilities/%s/reports/areas/2026/10', $id),
            sprintf('/facilities/%s/reports/annual/2026', $id),
            sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $id, $staffId->toString()),
            sprintf('/facilities/%s/requests', $id),
            sprintf('/facilities/%s/automation', $id),
            sprintf('/facilities/%s/automation/auto-schedule', $id),
            sprintf('/facilities/%s/staff', $id),
            sprintf('/facilities/%s/staff/new', $id),
            sprintf('/facilities/%s/workspace', $id),
            sprintf('/facilities/%s/time-tracking', $id),
            sprintf('/facilities/%s/time-tracking/overview', $id),
            sprintf('/facilities/%s/overtime-credits', $id),
            sprintf('/facilities/%s/settings', $id),
            sprintf('/accounts?facility=%s', $id),
        ];

        foreach ($pages as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful(sprintf('Failed to load %s', $url));
            self::assertSame(1, $crawler->filter('nav.facility-subnav')->count(), sprintf('Expected exactly 1 subnav on %s', $url));

            $actualLinks = $crawler->filter('nav.facility-subnav a.facility-subnav-link')->each(
                static fn ($node): string => trim($node->text()),
            );
            self::assertSame($expectedLinks, $actualLinks, sprintf('Subnav mismatch on %s', $url));
            self::assertSame(1, $crawler->filter('nav.facility-subnav a[aria-current="page"]')->count(), sprintf('Expected active aria-current tab on %s', $url));
        }
    }

    public function testMitarbeiterSeesIdenticalRoleAccurateSubnavAcrossAllAccessibleFacilityPages(): void
    {
        $facility = $this->createFacility('Kita Subnav MA', FacilityType::Kita, 2026, FacilityStorageMode::Database);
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
            'Dashboard',
            'Wochenplan',
            'Tausch & Vertretung',
            'Meine Ereignisse',
            'Berichte',
            'Stempeluhr',
            'Antraege',
        ];

        $pages = [
            sprintf('/facilities/%s/dashboard', $id),
            sprintf('/facilities/%s/schedule/2026/10', $id),
            sprintf('/facilities/%s/schedule/changes', $id),
            sprintf('/facilities/%s/schedule/my-events', $id),
            sprintf('/facilities/%s/reports', $id),
            sprintf('/facilities/%s/requests', $id),
            sprintf('/facilities/%s/time-tracking', $id),
        ];

        foreach ($pages as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful(sprintf('Failed to load %s as ROLE_MITARBEITER', $url));
            self::assertSame(1, $crawler->filter('nav.facility-subnav')->count(), sprintf('Expected 1 subnav on %s', $url));

            $actualLinks = $crawler->filter('nav.facility-subnav a.facility-subnav-link')->each(
                static fn ($node): string => trim($node->text()),
            );
            self::assertSame($expectedLinks, $actualLinks, sprintf('Employee subnav mismatch on %s', $url));
            self::assertNotContains('Freigabe-Uebersicht', $actualLinks);
            self::assertNotContains('Automatisierung', $actualLinks);
            self::assertNotContains('Mehrzeit-Gutschriften', $actualLinks);
            self::assertNotContains('Mitarbeitende', $actualLinks);
            self::assertNotContains('Benutzerkonten', $actualLinks);
            self::assertNotContains('Einstellungen', $actualLinks);
        }
    }
}
