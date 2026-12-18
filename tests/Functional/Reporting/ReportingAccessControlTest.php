<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reporting;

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

final class ReportingAccessControlTest extends DatabaseWebTestCase
{
    public function testCrossTenantMitarbeiterAndPlanerAccessBoundaries(): void
    {
        $facilityA = $this->createFacility('Kita A Isolation', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $facilityB = $this->createFacility('Kita B Isolation', FacilityType::Kita, 2026, FacilityStorageMode::Database);

        /** @var CreateAreaHandler $createAreaHandler */
        $createAreaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaA1 = $createAreaHandler->handle(new CreateAreaCommand($facilityA->getId(), 'Bereich EG'));
        $areaA2 = $createAreaHandler->handle(new CreateAreaCommand($facilityA->getId(), 'Bereich OG'));

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffOwn = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Mina Eigen',
            areaId: $areaA1->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            overtimeCarryoverMinutes: 120,
        ));
        $staffOther = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Otto Fremd',
            areaId: $areaA2->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            overtimeCarryoverMinutes: 540, // +09:00 foreign balance that MUST never leak
        ));
        $staffB = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facilityB->getId(),
            displayName: 'Bea Mandant',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepository */
        $workspaceRepository = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshotA = $workspaceRepository->load($facilityA->getId(), 2026);
        self::assertNotNull($snapshotA);
        $workspaceRepository->save($snapshotA->withWeeks([
            (new WeekScheduleRecord(
                weekNumber: 1,
                employeeRows: [
                    new EmployeeWeekRecord(
                        staffId: $staffOwn->id,
                        days: [
                            1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 30)),
                        ],
                    ),
                    new EmployeeWeekRecord(
                        staffId: $staffOther->id,
                        days: [
                            1 => new DayEntryRecord(1, dayNote: 'KA'), // Krank mit Attest -> must be masked to Abwesend
                            2 => new DayEntryRecord(2, dayNote: 'KK'), // Kindkrank -> must be masked to Abwesend
                        ],
                    ),
                ],
            ))->markPublished(new \DateTimeImmutable('2026-01-01 08:00:00', new \DateTimeZone('UTC'))),
        ]));

        // 1. Cross-tenant isolation: Leitung of Facility A cannot access Facility B reports
        $leitungA = $this->createUser(
            email: 'leitung-iso-a@example.test',
            displayName: 'Leitung A',
            plainPassword: 'PasswordIsoA1!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );
        $this->client->loginUser($leitungA);

        $crossTenantUrls = [
            sprintf('/facilities/%s/reports', $facilityB->getIdString()),
            sprintf('/facilities/%s/reports/timesheet/%s/2026/1', $facilityB->getIdString(), $staffB->id->toString()),
            sprintf('/facilities/%s/reports/areas/2026/1', $facilityB->getIdString()),
            sprintf('/facilities/%s/reports/employee-schedule/%s', $facilityB->getIdString(), $staffB->id->toString()),
            sprintf('/facilities/%s/reports/annual/2026', $facilityB->getIdString()),
            sprintf('/facilities/%s/reports/year-rollover/2026', $facilityB->getIdString()),
        ];

        foreach ($crossTenantUrls as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, sprintf('Expected 403 for cross-tenant GET %s', $url));
        }

        // 2. ROLE_MITARBEITER boundaries & server-side masking
        $mitarbeiter = $this->createUser(
            email: 'mitarbeiter-iso@example.test',
            displayName: 'Mina Eigen',
            plainPassword: 'PasswordMit123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA->getId(),
            linkedStaffId: $staffOwn->id,
        );
        $this->client->loginUser($mitarbeiter);

        // Allowed: own timesheet & own employee period schedule
        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/1', $facilityA->getIdString(), $staffOwn->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mina Eigen');

        $this->client->request('GET', sprintf('/facilities/%s/reports/employee-schedule/%s', $facilityA->getIdString(), $staffOwn->id->toString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mina Eigen');

        // Forbidden: other employee's timesheet & period schedule, annual summary, year rollover, remarks POST
        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/1', $facilityA->getIdString(), $staffOther->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/reports/employee-schedule/%s', $facilityA->getIdString(), $staffOther->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facilityA->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/reports/year-rollover/2026', $facilityA->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('POST', sprintf('/facilities/%s/reports/timesheet/%s/2026/1/remarks', $facilityA->getIdString(), $staffOwn->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Allowed: Area schedule with verified masking (no sensitive sick notes or foreign balances in HTML)
        $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2026/1', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();
        $areaHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Abwesend', $areaHtml);
        self::assertStringNotContainsString('Krank mit Attest', $areaHtml);
        self::assertStringNotContainsString('Kindkrank', $areaHtml);
        self::assertStringNotContainsString('+09:00', $areaHtml);

        // 3. ROLE_PLANER (scoped to areaA1) boundaries
        $planer = $this->createUser(
            email: 'planer-iso@example.test',
            displayName: 'Paul Planer',
            plainPassword: 'PasswordPlan123!',
            role: UserRole::Planer,
            facilityId: $facilityA->getId(),
            allowedAreaIds: [$areaA1->getId()],
        );
        $this->client->loginUser($planer);

        // Forbidden: timesheet (default & specific), annual summary, year rollover
        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet', $facilityA->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet/%s/2026/1', $facilityA->getIdString(), $staffOwn->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/reports/annual/2026', $facilityA->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/reports/year-rollover/2026', $facilityA->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Allowed: area schedule for areaA1; forbidden for disallowed areaA2
        $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2026/1?area=%s', $facilityA->getIdString(), $areaA1->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Bereich EG');

        $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2026/1?area=%s', $facilityA->getIdString(), $areaA2->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Allowed: employee period schedule for staffOwn (in areaA1) without sensitive HR balances; forbidden for staffOther (in areaA2)
        $this->client->request('GET', sprintf('/facilities/%s/reports/employee-schedule/%s', $facilityA->getIdString(), $staffOwn->id->toString()));
        self::assertResponseIsSuccessful();
        $periodHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Mina Eigen', $periodHtml);
        self::assertStringNotContainsString('+02:00', $periodHtml);

        $this->client->request('GET', sprintf('/facilities/%s/reports/employee-schedule/%s', $facilityA->getIdString(), $staffOther->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }
}
