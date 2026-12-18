<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class ScheduleAccessControlTest extends DatabaseWebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $facility = $this->createFacility('Kita Anon', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        $this->client->request('GET', sprintf('/facilities/%s/schedule', $facility->getIdString()));
        self::assertResponseRedirects('/login');

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        self::assertResponseRedirects('/login');

        $this->client->request('POST', sprintf('/facilities/%s/schedule/2026/1/save', $facility->getIdString()));
        self::assertResponseRedirects('/login');
    }

    public function testCrossTenantUserGets403OnSchedulePreviewAndSave(): void
    {
        $facilityA = $this->createFacility('Kita Mandant A', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $facilityB = $this->createFacility('Kita Mandant B', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        $leitungA = $this->createUser(
            email: 'leitung-tenant-a@example.test',
            displayName: 'Leitung A',
            plainPassword: 'PasswordA123!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );
        $this->client->loginUser($leitungA);

        $this->client->request('GET', sprintf('/facilities/%s/schedule', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/schedule/2026/1/preview', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/schedule/2026/1/save', $facilityB->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testMitarbeiterGetsServerSidePrivacyFilteringAnd403OnEditEndpoints(): void
    {
        $facility = $this->createFacility('Kita Datenschutz', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);

        $ownStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Hannah Eigene',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 120, // +02:00
        ));

        $colleagueStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Ingo Kollege',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 24.0,
            carryoverLeaveDays: 3.5, // 27,50
            overtimeCarryoverMinutes: 750, // +12:30
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $workspaceRepo->save($snapshot->withWeeks([
            (new WeekScheduleRecord(
                weekNumber: 1,
                employeeRows: [
                    new EmployeeWeekRecord($ownStaff->id, [
                        1 => new DayEntryRecord(1, dayNote: 'Urlaub'),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                    ]),
                    new EmployeeWeekRecord($colleagueStaff->id, [
                        1 => new DayEntryRecord(1, dayNote: 'Krank mit Attest'),
                        2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 0)),
                    ]),
                ],
            ))->markPublished(new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC'))),
        ]));

        $mitarbeiter = $this->createUser(
            email: 'ma-privacy@example.test',
            displayName: 'Hannah Eigene',
            plainPassword: 'PasswordMa123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $ownStaff->id,
        );
        $this->client->loginUser($mitarbeiter);

        // Even if Mitarbeiter explicitly requests ?detail=6, server enforces privacy!
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1?detail=6', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $body = (string) $this->client->getResponse()->getContent();
        // Public info of colleague visible, sensitive sick reason masked to "Abwesend"
        self::assertStringContainsString('Ingo Kollege', $body);
        self::assertStringContainsString('08:00 - 16:00', $body);
        self::assertStringContainsString('Abwesend', $body);
        // Colleague's sensitive HR info MUST NOT appear anywhere in HTML
        self::assertStringNotContainsString('Krank mit Attest', $body);
        self::assertStringNotContainsString('+12:30', $body);
        self::assertStringNotContainsString('27,50', $body);
        // Own row details visible
        self::assertStringContainsString('Hannah Eigene', $body);
        self::assertStringContainsString('Urlaub', $body);
        self::assertStringContainsString('29,00', $body);

        // Strictly read-only: POST /preview and POST /save return 403
        $this->client->request('POST', sprintf('/facilities/%s/schedule/2026/1/preview', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/schedule/2026/1/save', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testAreaRestrictedPlanerGets403WhenSavingForbiddenAreaEmployee(): void
    {
        $facility = $this->createFacility('Kita Planer Scope', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaAllowed = $createArea->handle(new CreateAreaCommand($facility->getId(), 'EG Krippe'));
        $areaForbidden = $createArea->handle(new CreateAreaCommand($facility->getId(), 'OG Hort'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffAllowed = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Jan Krippe',
            areaId: $areaAllowed->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
        ));
        $staffForbidden = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Klara Hort',
            areaId: $areaForbidden->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
        ));

        $planer = $this->createUser(
            email: 'planer-scoped@example.test',
            displayName: 'Planer Krippe',
            plainPassword: 'PasswordPlaner123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$areaAllowed->getId()],
        );
        $this->client->loginUser($planer);

        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-csrf-token');

        // Allowed: saving employee in allowed area succeeds (200)
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/1/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode([
                'rows' => [
                    [
                        'staffId' => $staffAllowed->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        // Forbidden: saving employee in forbidden area returns 403
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/1/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode([
                'rows' => [
                    [
                        'staffId' => $staffForbidden->id->toString(),
                        'days' => [
                            '1' => ['dayOfWeek' => 1, 'block1Start' => '08:00', 'block1End' => '16:30'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Forbidden: modifying facility-wide day notices returns 403
        $this->client->request(
            'POST',
            sprintf('/facilities/%s/schedule/2026/1/save', $facility->getIdString()),
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode([
                'facilityDayNotices' => ['1' => 'Feiertag'],
                'rows' => [],
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
