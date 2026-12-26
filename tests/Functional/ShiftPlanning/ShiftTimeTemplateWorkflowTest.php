<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DailyDistributionMode;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\StaffManagement\Application\UpdateStaffMember\UpdateStaffMemberCommand;
use App\StaffManagement\Application\UpdateStaffMember\UpdateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class ShiftTimeTemplateWorkflowTest extends DatabaseWebTestCase
{
    public function testFacilityAndStaffTemplatesCrudPersistenceUpdatePreservationAndSimpleViewHygiene(): void
    {
        $facility = $this->createFacility('Kita Zeitvorlagen', FacilityType::Kita, 2026);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Anna Vorlage',
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
        ));

        $leitung = $this->createUser(
            email: 'leitung-tpl@example.test',
            displayName: 'Leitung Vorlagen',
            plainPassword: 'PasswordTpl123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $matrix = $crawler->filter('[data-schedule-matrix]');
        $csrfToken = (string) $matrix->attr('data-time-template-csrf-token');
        self::assertNotSame('', $csrfToken);
        self::assertSame('1', $matrix->attr('data-can-edit-facility-templates'));
        self::assertSelectorExists('[data-time-template-bar]');
        self::assertSelectorExists('#schedule-swap-mode-dialog');
        self::assertSelectorExists('#schedule-templates-dialog');

        // 1. Create facility default templates (start_only, end_only, fixed_range)
        $facilitySaveUrl = sprintf('/facilities/%s/schedule/time-templates/facility', $facility->getIdString());
        $facilityDeleteUrl = sprintf('/facilities/%s/schedule/time-templates/facility/delete', $facility->getIdString());

        $this->postJson($facilitySaveUrl, $csrfToken, [
            'label' => 'Fruehdienst',
            'mode' => 'start_only',
            'startTime' => '06:30',
            'endTime' => null,
        ]);
        self::assertResponseIsSuccessful();
        $res1 = $this->decodeJsonResponse();
        self::assertTrue($res1['ok']);
        self::assertSame('facility', $res1['scope']);
        self::assertCount(1, $res1['templates']);
        $earlyId = $res1['templates'][0]['id'];
        self::assertSame('06:30', $res1['templates'][0]['startTime']);

        // Update existing template in-place
        $this->postJson($facilitySaveUrl, $csrfToken, [
            'id' => $earlyId,
            'label' => 'Frueh 06:45',
            'mode' => 'start_only',
            'startTime' => '06:45',
            'endTime' => null,
        ]);
        self::assertResponseIsSuccessful();
        $resUpdated = $this->decodeJsonResponse();
        self::assertCount(1, $resUpdated['templates']);
        self::assertSame($earlyId, $resUpdated['templates'][0]['id']);
        self::assertSame('06:45', $resUpdated['templates'][0]['startTime']);

        $this->postJson($facilitySaveUrl, $csrfToken, [
            'label' => 'Spaet',
            'mode' => 'end_only',
            'startTime' => null,
            'endTime' => '17:30',
        ]);
        self::assertResponseIsSuccessful();

        $this->postJson($facilitySaveUrl, $csrfToken, [
            'label' => 'Kern',
            'mode' => 'fixed_range',
            'startTime' => '08:00',
            'endTime' => '14:00',
        ]);
        self::assertResponseIsSuccessful();
        $res3 = $this->decodeJsonResponse();
        self::assertCount(3, $res3['templates']);

        // 2. Create per-staff personal template
        $staffSaveUrl = sprintf('/facilities/%s/schedule/time-templates/staff/%s', $facility->getIdString(), $staff->id->toString());
        $staffDeleteUrl = sprintf('/facilities/%s/schedule/time-templates/staff/%s/delete', $facility->getIdString(), $staff->id->toString());

        $this->postJson($staffSaveUrl, $csrfToken, [
            'label' => 'Anna Mittel',
            'mode' => 'fixed_range',
            'startTime' => '09:00',
            'endTime' => '15:00',
            'year' => 2026,
        ]);
        self::assertResponseIsSuccessful();
        $staffRes = $this->decodeJsonResponse();
        self::assertSame('staff', $staffRes['scope']);
        self::assertSame($staff->id->toString(), $staffRes['staffId']);
        self::assertCount(1, $staffRes['templates']);
        $staffTplId = $staffRes['templates'][0]['id'];

        // 3. Reload schedule after clearing EM -> both facility and staff templates appear cleanly
        $this->entityManager->clear();
        $reloadedCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $facilityJson = (string) $reloadedCrawler->filter('[data-schedule-matrix]')->attr('data-facility-time-templates');
        self::assertStringContainsString('Frueh 06:45', $facilityJson);
        self::assertStringContainsString('Spaet', $facilityJson);
        self::assertStringContainsString('Kern', $facilityJson);

        $rowJson = (string) $reloadedCrawler->filter(sprintf('tr[data-employee-row][data-staff-id="%s"]', $staff->id->toString()))->attr('data-staff-time-templates');
        self::assertStringContainsString('Anna Mittel', $rowJson);

        // 4. Verify UpdateStaffMemberHandler preserves personal templates
        /** @var UpdateStaffMemberHandler $updateStaff */
        $updateStaff = static::getContainer()->get(UpdateStaffMemberHandler::class);
        $updatedStaff = $updateStaff->handle(new UpdateStaffMemberCommand(
            facilityId: $facility->getId(),
            staffId: $staff->id,
            displayName: 'Anna Vorlage-Aktualisiert',
            personnelNumber: null,
            areaId: null,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 38.5,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 0.0,
            overtimeCarryoverMinutes: 0,
            azvDays: 0.0,
            regenerationDays: 0.0,
            isActive: true,
            defaultDistributionMode: DailyDistributionMode::Even,
        ));
        self::assertCount(1, $updatedStaff->shiftTimeTemplates);
        self::assertSame('Anna Mittel', $updatedStaff->shiftTimeTemplates[0]->label);

        // 5. Verify Aushangmodus (?view=simple) cleanly omits planning template bar & dialogs
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1?view=simple', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $simpleBody = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('data-time-template-bar', $simpleBody);
        self::assertStringNotContainsString('schedule-swap-mode-dialog', $simpleBody);
        self::assertStringNotContainsString('schedule-templates-dialog', $simpleBody);

        // 6. Delete facility & staff templates
        $this->postJson($facilityDeleteUrl, $csrfToken, ['id' => $earlyId]);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $this->decodeJsonResponse()['templates']);

        $this->postJson($staffDeleteUrl, $csrfToken, ['id' => $staffTplId, 'year' => 2026]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $this->decodeJsonResponse()['templates']);
    }

    public function testValidationReturns422OnInvalidModesTimesAndCapExceeded(): void
    {
        $facility = $this->createFacility('Kita Validation Tpl', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-val@example.test',
            displayName: 'Leitung Val',
            plainPassword: 'PasswordVal123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);

        $crawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facility->getIdString()));
        $csrfToken = (string) $crawler->filter('[data-schedule-matrix]')->attr('data-time-template-csrf-token');
        $saveUrl = sprintf('/facilities/%s/schedule/time-templates/facility', $facility->getIdString());

        // Missing startTime on start_only
        $this->postJson($saveUrl, $csrfToken, [
            'label' => 'Ohne Start',
            'mode' => 'start_only',
            'startTime' => null,
            'endTime' => null,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // Unexpected endTime on start_only
        $this->postJson($saveUrl, $csrfToken, [
            'label' => 'Mit Ende',
            'mode' => 'start_only',
            'startTime' => '07:00',
            'endTime' => '15:00',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // end <= start on fixed_range
        $this->postJson($saveUrl, $csrfToken, [
            'label' => 'Rueckwaerts',
            'mode' => 'fixed_range',
            'startTime' => '15:00',
            'endTime' => '12:00',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);

        // Exceeding MAX_TEMPLATES_PER_SCOPE (12) returns 422
        for ($i = 1; $i <= ShiftTimeTemplateRecord::MAX_TEMPLATES_PER_SCOPE; ++$i) {
            $this->postJson($saveUrl, $csrfToken, [
                'label' => sprintf('Standard %d', $i),
                'mode' => 'start_only',
                'startTime' => '07:00',
                'endTime' => null,
            ]);
            self::assertResponseIsSuccessful();
        }

        $this->postJson($saveUrl, $csrfToken, [
            'label' => 'Dreizehnte',
            'mode' => 'start_only',
            'startTime' => '07:30',
            'endTime' => null,
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function testStrictRbacTenantKioskAndCsrfIsolationReturns403(): void
    {
        $facilityA = $this->createFacility('Kita RBAC A', FacilityType::Kita, 2026);
        $facilityB = $this->createFacility('Kita RBAC B', FacilityType::Kita, 2026);

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaAllowed = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Krippe'));
        $areaForbidden = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Hort'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffAllowed = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Ben Krippe',
            areaId: $areaAllowed->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
        ));
        $staffForbidden = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Clara Hort',
            areaId: $areaForbidden->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
        ));

        $facilitySaveUrl = sprintf('/facilities/%s/schedule/time-templates/facility', $facilityA->getIdString());
        $staffAllowedSaveUrl = sprintf('/facilities/%s/schedule/time-templates/staff/%s', $facilityA->getIdString(), $staffAllowed->id->toString());
        $staffForbiddenSaveUrl = sprintf('/facilities/%s/schedule/time-templates/staff/%s', $facilityA->getIdString(), $staffForbidden->id->toString());

        $validPayload = [
            'label' => 'Frueh',
            'mode' => 'start_only',
            'startTime' => '07:00',
            'endTime' => null,
            'year' => 2026,
        ];

        // 1. Invalid CSRF token for authorized Leitung -> 403
        $leitungA = $this->createUser(
            email: 'leitung-rbac-a@example.test',
            displayName: 'Leitung A',
            plainPassword: 'PasswordA123!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );
        $this->client->loginUser($leitungA);
        $this->postJson($facilitySaveUrl, 'invalid-csrf-token', $validPayload);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->postJson($staffAllowedSaveUrl, 'invalid-csrf-token', $validPayload);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. ROLE_MITARBEITER -> 403 on all endpoints & schedule view omits planning template bar
        $mitarbeiter = $this->createUser(
            email: 'ma-rbac-a@example.test',
            displayName: 'Ben Krippe',
            plainPassword: 'PasswordMa123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA->getId(),
            linkedStaffId: $staffAllowed->id,
        );
        $this->client->loginUser($mitarbeiter);

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();
        $maBody = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('data-time-template-bar', $maBody);
        self::assertStringNotContainsString('schedule-swap-mode-dialog', $maBody);

        $this->postJson($facilitySaveUrl, 'any', $validPayload);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->postJson($staffAllowedSaveUrl, 'any', $validPayload);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. Area-restricted ROLE_PLANER -> 403 on facility defaults & foreign-area staff, 200 on own-area staff
        $planer = $this->createUser(
            email: 'planer-rbac-a@example.test',
            displayName: 'Planer Krippe',
            plainPassword: 'PasswordPlaner123!',
            role: UserRole::Planer,
            facilityId: $facilityA->getId(),
            allowedAreaIds: [$areaAllowed->getId()],
        );
        $this->client->loginUser($planer);

        $planerCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('0', $planerCrawler->filter('[data-schedule-matrix]')->attr('data-can-edit-facility-templates'));
        $planerCsrf = (string) $planerCrawler->filter('[data-schedule-matrix]')->attr('data-time-template-csrf-token');

        $this->postJson($facilitySaveUrl, $planerCsrf, $validPayload);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->postJson($staffForbiddenSaveUrl, $planerCsrf, $validPayload);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->postJson($staffAllowedSaveUrl, $planerCsrf, $validPayload);
        self::assertResponseIsSuccessful();

        // 4. Foreign tenant Leitung B -> 403
        $leitungB = $this->createUser(
            email: 'leitung-rbac-b@example.test',
            displayName: 'Leitung B',
            plainPassword: 'PasswordB123!',
            role: UserRole::Leitung,
            facilityId: $facilityB->getId(),
        );
        $this->client->loginUser($leitungB);

        $this->postJson($facilitySaveUrl, 'any', $validPayload);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->postJson($staffAllowedSaveUrl, 'any', $validPayload);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 5. Kiosk PIN session -> 403 via KioskSessionRestrictionSubscriber
        $this->client->loginUser($leitungA);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/1', $facilityA->getIdString()));
        $session = $this->client->getRequest()->getSession();
        $session->set(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID, $facilityA->getIdString());
        $session->save();

        $this->postJson($facilitySaveUrl, 'any', $validPayload);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->postJson($staffAllowedSaveUrl, 'any', $validPayload);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function postJson(string $url, string $csrfToken, array $payload): void
    {
        $this->client->request(
            'POST',
            $url,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrfToken,
            ],
            content: json_encode($payload, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array{ok: bool, scope: string, staffId: ?string, templates: list<array{id: string, label: string, mode: string, startTime: ?string, endTime: ?string, sortOrder: int}>}
     */
    private function decodeJsonResponse(): array
    {
        /** @var array{ok: bool, scope: string, staffId: ?string, templates: list<array{id: string, label: string, mode: string, startTime: ?string, endTime: ?string, sortOrder: int}>} $decoded */
        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
