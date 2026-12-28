<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\InactivePeriodRecord;
use App\Contracts\Workspace\InactivePeriodType;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityAreaEntity;
use App\Facility\Infrastructure\Storage\BrandLogoStorageService;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfHandler;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfQuery;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\Minutes;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeResult;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

final class Phase28C1SecurityWorkflowTest extends DatabaseWebTestCase
{
    public function testEncryptedFieldPersistsVersionPrefixedPlaintextAndReloadsWithoutCrash(): void
    {
        $facility = $this->createFacility('Kita Crypto RB04', FacilityType::Kita, 2026);
        $area = $this->createArea($facility->getId(), 'Sonne');
        $staff = $this->createStaff($facility->getId(), 'Erika Muster', $area->getId());

        $employee = $this->createUser(
            email: 'ma-rb04@example.test',
            displayName: 'Erika Muster',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staff->id,
        );
        $leitung = $this->createUser(
            email: 'leitung-rb04@example.test',
            displayName: 'Leitung RB04',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $v2Note = 'v2: korrigierter Urlaubsantrag';
        $v1Note = 'v1: Test';

        $reqV2 = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $employee->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-06-15'),
            endDate: new \DateTimeImmutable('2026-06-16'),
            employeeNote: $v2Note,
        );
        $reqV1 = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $employee->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-06-22'),
            endDate: new \DateTimeImmutable('2026-06-23'),
            employeeNote: $v1Note,
        );

        $reqMultiFlush = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $staff->id,
            requestedByUserId: $employee->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-07-01'),
            endDate: new \DateTimeImmutable('2026-07-02'),
            employeeNote: 'v2: zweiter Flush Test',
        );

        $this->entityManager->persist($reqV2);
        $this->entityManager->persist($reqV1);
        $this->entityManager->persist($reqMultiFlush);
        $this->entityManager->flush();

        // Trigger a second flush on the same managed entity (must NEVER double-encrypt employee_note!)
        $reqMultiFlush->approve(
            decidedByUserId: $leitung->getId(),
            decidedByDisplayName: $leitung->getDisplayName(),
            decidedAt: new \DateTimeImmutable('2026-06-01 10:00:00', new \DateTimeZone('UTC')),
            decisionReason: 'v2: genehmigt',
        );
        $this->entityManager->flush();

        // Inspect raw DB columns directly via DBAL
        $rawMulti = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT employee_note, decision_reason FROM absence_requests WHERE id = :id',
            ['id' => $reqMultiFlush->getId()],
        );
        self::assertIsArray($rawMulti);
        $rawMultiNote = (string) ($rawMulti['employee_note'] ?? '');
        $rawMultiDecision = (string) ($rawMulti['decision_reason'] ?? '');
        self::assertStringStartsWith('v2:', $rawMultiNote);
        self::assertStringNotContainsString('Flush', $rawMultiNote);
        self::assertStringStartsWith('v2:', $rawMultiDecision);
        self::assertStringNotContainsString('genehmigt', $rawMultiDecision);

        $rawV2Note = (string) $this->entityManager->getConnection()->fetchOne(
            'SELECT employee_note FROM absence_requests WHERE id = :id',
            ['id' => $reqV2->getId()],
        );
        self::assertStringStartsWith('v2:', $rawV2Note);
        self::assertStringNotContainsString('korrigierter', $rawV2Note);

        $rawV1Note = (string) $this->entityManager->getConnection()->fetchOne(
            'SELECT employee_note FROM absence_requests WHERE id = :id',
            ['id' => $reqV1->getId()],
        );
        self::assertStringStartsWith('v2:', $rawV1Note);
        self::assertStringNotContainsString('Test', $rawV1Note);

        // Reload via Doctrine after clearing identity map
        $this->entityManager->clear();
        $reloadedV2 = $this->entityManager->find(AbsenceRequestEntity::class, $reqV2->getId());
        $reloadedV1 = $this->entityManager->find(AbsenceRequestEntity::class, $reqV1->getId());
        $reloadedMulti = $this->entityManager->find(AbsenceRequestEntity::class, $reqMultiFlush->getId());
        self::assertInstanceOf(AbsenceRequestEntity::class, $reloadedV2);
        self::assertInstanceOf(AbsenceRequestEntity::class, $reloadedV1);
        self::assertInstanceOf(AbsenceRequestEntity::class, $reloadedMulti);
        self::assertSame($v2Note, $reloadedV2->getEmployeeNote());
        self::assertSame($v1Note, $reloadedV1->getEmployeeNote());
        self::assertSame('v2: zweiter Flush Test', $reloadedMulti->getEmployeeNote());
        self::assertSame('v2: genehmigt', $reloadedMulti->getDecisionReason());

        // HTTP requests overview must render 200 OK with exact original plaintext
        $this->loginUserWithMfa($leitung);
        $this->client->request('GET', sprintf('/facilities/%s/requests', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($v2Note, $body);
        self::assertStringContainsString($v1Note, $body);
    }

    public function testAdminWithMustChangePasswordAndNoMfaCanChangePasswordThenStillFacesMfaSetup(): void
    {
        $admin = $this->createUser(
            email: 'admin-h01@example.test',
            displayName: 'Admin H01',
            plainPassword: 'InitialPassword123!',
            role: UserRole::Admin,
        );

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managedAdmin = $userRepo->findById($admin->getId());
        self::assertNotNull($managedAdmin);
        $managedAdmin->setMustChangePassword(true);
        $userRepo->save($managedAdmin);

        // Form login without MFA -> redirected into mandatory /account/security
        $this->submitLoginForm('admin-h01@example.test', 'InitialPassword123!');
        self::assertResponseRedirects();

        $this->client->request('GET', '/facilities');
        self::assertResponseRedirects('/account/security');

        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();

        $passwordForm = $crawler->filter('form[action="/account/security/password"]');
        self::assertGreaterThan(0, $passwordForm->count());
        $csrfToken = (string) $passwordForm->filter('input[name="_token"]')->attr('value');

        // POST /account/security/password must NOT be intercepted by MfaEnforcementSubscriber!
        $this->client->request('POST', '/account/security/password', [
            '_token' => $csrfToken,
            'current_password' => 'InitialPassword123!',
            'new_password' => 'NewSecurePass2026!',
            'confirm_new_password' => 'NewSecurePass2026!',
        ]);
        self::assertResponseRedirects('/account/security');

        $this->entityManager->clear();
        $reloadedAdmin = $userRepo->findById($admin->getId());
        self::assertNotNull($reloadedAdmin);
        self::assertFalse($reloadedAdmin->mustChangePassword());

        // MFA is still not enrolled, so /facilities MUST STILL redirect to /account/security
        $this->client->request('GET', '/facilities');
        self::assertResponseRedirects('/account/security');
    }

    public function testRestrictedCustomGroupAndReadOnlyPlanerSeeMaskedSickCodesInAreaAndWeeklyPdf(): void
    {
        $facility = $this->createFacility('Kita DSGVO H02', FacilityType::Kita, 2026);
        $area = $this->createArea($facility->getId(), 'Sterne');

        $staffSick = $this->createStaff($facility->getId(), 'Kranke Kraft', $area->getId());
        $staffMaternity = $this->createStaff(
            facilityId: $facility->getId(),
            displayName: 'Ruhende Kraft',
            areaId: $area->getId(),
            inactivePeriods: [
                new InactivePeriodRecord(
                    type: InactivePeriodType::Mutterschutz,
                    fromDate: '2026-06-01',
                    toDate: '2026-06-30',
                ),
            ],
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        // KW 24 / 2026: Monday 2026-06-08 (1), Tuesday 2026-06-09 (2), Wednesday 2026-06-10 (3)
        $sickRow = new EmployeeWeekRecord(
            staffId: $staffSick->id,
            days: [
                1 => new DayEntryRecord(dayOfWeek: 1, dayNote: 'KO'),
                2 => new DayEntryRecord(dayOfWeek: 2, dayNote: 'KA'),
                3 => new DayEntryRecord(dayOfWeek: 3, dayNote: 'KK'),
            ],
        );
        $publishedSnapshot = new PublishedWeekSnapshot(
            facilityDayNotices: [],
            employeeRows: [$sickRow],
        );
        $week24 = new WeekScheduleRecord(
            weekNumber: 24,
            facilityDayNotices: [],
            employeeRows: [$sickRow],
            publishedAt: new \DateTimeImmutable('2026-06-01 10:00:00', new \DateTimeZone('UTC')),
            publishedByUserId: Uuid::v7()->toRfc4122(),
            publishedSnapshot: $publishedSnapshot,
        );
        $workspaceRepo->save($snapshot->withWeeks([$week24]));

        // 1) Custom-group ROLE_LEITUNG WITHOUT ScheduleViewSensitive (only ScheduleViewPublic + ScheduleEdit)
        $restrictedLeitungGroup = new PermissionGroupEntity(
            id: Uuid::v7()->toRfc4122(),
            code: 'leitung_no_sensitive',
            name: 'Leitung ohne sensible Codes',
            description: null,
            targetRole: UserRole::Leitung,
            permissions: [Permission::ScheduleViewPublic, Permission::ScheduleEdit],
        );
        // 2) Custom-group ROLE_PLANER WITHOUT ScheduleEdit (read-only Planer)
        $readOnlyPlanerGroup = new PermissionGroupEntity(
            id: Uuid::v7()->toRfc4122(),
            code: 'planer_readonly',
            name: 'Planer nur lesend',
            description: null,
            targetRole: UserRole::Planer,
            permissions: [Permission::ScheduleViewPublic],
        );
        $this->entityManager->persist($restrictedLeitungGroup);
        $this->entityManager->persist($readOnlyPlanerGroup);
        $this->entityManager->flush();

        $leitungRestricted = $this->createUser(
            email: 'leitung-h02@example.test',
            displayName: 'Leitung Eingeschraenkt',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            permissionGroupId: $restrictedLeitungGroup->getId(),
        );
        $planerReadOnly = $this->createUser(
            email: 'planer-h02@example.test',
            displayName: 'Planer Lesend',
            plainPassword: 'Password12345!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$area->getId()],
            permissionGroupId: $readOnlyPlanerGroup->getId(),
        );

        /** @var BuildWeeklySchedulePdfHandler $weeklyPdfHandler */
        $weeklyPdfHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);

        foreach ([$leitungRestricted, $planerReadOnly] as $actor) {
            $this->loginUserWithMfa($actor);

            // Area Schedule HTML must mask KO/KA/KK and Mutterschutz as Abwesend
            $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2026/24', $facility->getIdString()));
            self::assertResponseIsSuccessful();
            $html = (string) $this->client->getResponse()->getContent();
            self::assertStringContainsString('Abwesend', $html);
            self::assertStringNotContainsString('Mutterschutz', $html);
            self::assertStringNotContainsString('>KO<', $html);
            self::assertStringNotContainsString('>KA<', $html);
            self::assertStringNotContainsString('>KK<', $html);

            // Weekly Schedule PDF view model must mask all sick codes & maternity label
            $pdfView = $weeklyPdfHandler->handle(new BuildWeeklySchedulePdfQuery(
                facilityId: $facility->getId(),
                year: 2026,
                weekNumber: 24,
                actor: $actor,
                source: BuildWeeklySchedulePdfQuery::SOURCE_PUBLISHED,
            ));

            $foundMaskedSick = 0;
            $foundMaskedMaternity = 0;
            foreach ($pdfView->areaGroups as $group) {
                foreach ($group->rows as $row) {
                    foreach ($row->days as $dayCell) {
                        if ($row->staffId === $staffSick->id->toString() && in_array($dayCell->dayOfWeek, [1, 2, 3], true)) {
                            self::assertSame('Abwesend', $dayCell->displayNote);
                            ++$foundMaskedSick;
                        }
                        if ($row->staffId === $staffMaternity->id->toString() && $dayCell->dayOfWeek === 1) {
                            self::assertStringNotContainsString('Mutterschutz', $dayCell->displayNote ?? '');
                            self::assertStringNotContainsString('Mutterschutz', $dayCell->inactiveLabel ?? '');
                            ++$foundMaskedMaternity;
                        }
                    }
                }
            }
            self::assertSame(3, $foundMaskedSick);
            self::assertSame(1, $foundMaskedMaternity);
        }
    }

    public function testAreaRestrictedPlanerWithDelegatedStaffRightsCannotBypassAreaScope(): void
    {
        $facility = $this->createFacility('Kita Planer H03', FacilityType::Kita, 2026);
        $areaA = $this->createArea($facility->getId(), 'Gruppe A');
        $areaB = $this->createArea($facility->getId(), 'Gruppe B');

        $staffA = $this->createStaff($facility->getId(), 'Anna Bereich A', $areaA->getId());
        $staffB = $this->createStaff($facility->getId(), 'Berta Bereich B', $areaB->getId());

        $planerA = $this->createUser(
            email: 'planer-a-h03@example.test',
            displayName: 'Planer Gruppe A',
            plainPassword: 'Password12345!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$areaA->getId()],
            delegatedPermissions: [Permission::StaffCreate, Permission::StaffEdit],
        );

        $this->loginUserWithMfa($planerA);

        // Staff index shows only Area A staff
        $this->client->request('GET', sprintf('/facilities/%s/staff', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $listHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Anna Bereich A', $listHtml);
        self::assertStringNotContainsString('Berta Bereich B', $listHtml);

        // Reorder must be 403 for area-restricted Planer
        $this->client->request('POST', sprintf('/facilities/%s/staff/reorder', $facility->getIdString()), [
            'staff_ids' => [$staffA->id->toString()],
        ]);
        self::assertResponseStatusCodeSame(403);

        // Editing or toggling Area B staff must be 403
        $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staffB->id->toString()));
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/toggle-active', $facility->getIdString(), $staffB->id->toString()), [
            '_token' => 'any-token',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Create form must only expose Area A in the area selector
        $createCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/new', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $areaSelectHtml = $createCrawler->filter('select[name="area_id"]')->html();
        self::assertStringContainsString('Gruppe A', $areaSelectHtml);
        self::assertStringNotContainsString('Gruppe B', $areaSelectHtml);

        $createToken = (string) $createCrawler->filter('input[name="_token"]')->attr('value');

        // Creating staff in forbidden Area B -> 403
        $this->client->request('POST', sprintf('/facilities/%s/staff/new', $facility->getIdString()), [
            '_token' => $createToken,
            'display_name' => 'Schmuggler B',
            'area_id' => $areaB->getIdString(),
            'weekly_work_days' => '5',
            'weekly_hours' => '39',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Creating staff without area -> 403
        $this->client->request('POST', sprintf('/facilities/%s/staff/new', $facility->getIdString()), [
            '_token' => $createToken,
            'display_name' => 'Schmuggler Leer',
            'area_id' => '',
            'weekly_work_days' => '5',
            'weekly_hours' => '39',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Creating staff in allowed Area A -> 302 success
        $this->client->request('POST', sprintf('/facilities/%s/staff/new', $facility->getIdString()), [
            '_token' => $createToken,
            'display_name' => 'Clara Bereich A',
            'area_id' => $areaA->getIdString(),
            'weekly_work_days' => '5',
            'weekly_hours' => '39',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));

        // Editing Staff A: GET succeeds, moving to Area B -> 403, staying in Area A -> 302
        $editCrawler = $this->client->request('GET', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staffA->id->toString()));
        self::assertResponseIsSuccessful();
        $editAreaHtml = $editCrawler->filter('select[name="area_id"]')->html();
        self::assertStringContainsString('Gruppe A', $editAreaHtml);
        self::assertStringNotContainsString('Gruppe B', $editAreaHtml);
        $editToken = (string) $editCrawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staffA->id->toString()), [
            '_token' => $editToken,
            'display_name' => 'Anna Verschoben',
            'area_id' => $areaB->getIdString(),
            'weekly_work_days' => '5',
            'weekly_hours' => '39',
            'is_active' => '1',
        ]);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', sprintf('/facilities/%s/staff/%s/edit', $facility->getIdString(), $staffA->id->toString()), [
            '_token' => $editToken,
            'display_name' => 'Anna Aktualisiert',
            'area_id' => $areaA->getIdString(),
            'weekly_work_days' => '5',
            'weekly_hours' => '39',
            'is_active' => '1',
        ]);
        self::assertResponseRedirects(sprintf('/facilities/%s/staff', $facility->getIdString()));
    }

    public function testPersonalHomeFacilitySelfServiceTimesheetRespondAndLogoWorkWhileColleagueBlocked(): void
    {
        $carrier = $this->createCarrier('Traeger HomeGuard');
        $facilityA = $this->createFacility('Kita Leitung A', FacilityType::Kita, 2026, $carrier->getId());
        $facilityB = $this->createFacility('Kita Heimat B', FacilityType::Kita, 2026, $carrier->getId());

        // Enable time tracking and store a real PNG logo on Facility B
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        /** @var BrandLogoStorageService $logoStorage */
        $logoStorage = static::getContainer()->get(BrandLogoStorageService::class);

        $managedFacB = $facilityRepo->findById($facilityB->getId());
        self::assertNotNull($managedFacB);
        $managedFacB->updateSettings(
            name: $managedFacB->getName(),
            type: $managedFacB->getType(),
            planningYear: $managedFacB->getPlanningYear(),
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 2,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
        );

        $tmpPng = sys_get_temp_dir().'/phase28c1-logo-'.bin2hex(random_bytes(4)).'.png';
        $gdImage = imagecreatetruecolor(64, 64);
        self::assertNotFalse($gdImage);
        imagepng($gdImage, $tmpPng);

        $storedLogoFilename = null;
        try {
            $uploaded = new UploadedFile($tmpPng, 'logo.png', 'image/png', null, true);
            $storedLogoFilename = $logoStorage->storeForFacility($facilityB->getId(), $uploaded);
            $managedFacB->setLogo($storedLogoFilename);
            $facilityRepo->save($managedFacB);

            $areaB = $this->createArea($facilityB->getId(), 'Regenbogen');
            $staffB1 = $this->createStaff($facilityB->getId(), 'Eigene Kraft B1', $areaB->getId());
            $staffB2 = $this->createStaff($facilityB->getId(), 'Kollegin B2', $areaB->getId());

            $leitungA = $this->createUser(
                email: 'leitung-a-h04@example.test',
                displayName: 'Leitung A mit Heimat B',
                plainPassword: 'Password12345!',
                role: UserRole::Leitung,
                facilityId: $facilityA->getId(),
                linkedStaffId: $staffB1->id,
            );

            // Seed retroactively edited TimeRecords for staffB1 and staffB2 in Facility B
            $tz = new \DateTimeZone('Europe/Berlin');
            $seg = new TimeInterval(
                new \DateTimeImmutable('2026-06-10 08:00:00', $tz),
                new \DateTimeImmutable('2026-06-10 16:30:00', $tz),
            );
            $calcResult = new TrackedWorkTimeResult(
                grossMinutes: Minutes::fromInt(510),
                stampedBreakMinutes: Minutes::fromInt(30),
                statutoryBreakMinutes: Minutes::fromInt(30),
                effectiveBreakMinutes: Minutes::fromInt(30),
                statutoryBreakTopUpMinutes: Minutes::fromInt(0),
                netMinutes: Minutes::fromInt(480),
                statutoryBreakWarningTriggered: false,
            );

            $rec1 = new TimeRecordEntity(Uuid::v7()->toRfc4122(), $facilityB->getId(), $staffB1->id, new \DateTimeImmutable('2026-06-10'));
            $rec1->applyRetroactiveEdit([$seg], [], $calcResult, new \DateTimeImmutable('2026-06-11 08:00:00', $tz));
            $rec2 = new TimeRecordEntity(Uuid::v7()->toRfc4122(), $facilityB->getId(), $staffB2->id, new \DateTimeImmutable('2026-06-10'));
            $rec2->applyRetroactiveEdit([$seg], [], $calcResult, new \DateTimeImmutable('2026-06-11 08:00:00', $tz));
            $this->entityManager->persist($rec1);
            $this->entityManager->persist($rec2);
            $this->entityManager->flush();

            $this->loginUserWithMfa($leitungA);

            // 1) app_reporting_timesheet_default redirects cleanly to own timesheet in Facility B
            $this->client->request('GET', sprintf('/facilities/%s/reports/timesheet?year=2026&month=6', $facilityB->getIdString()));
            self::assertResponseRedirects(sprintf(
                '/facilities/%s/reports/timesheet/%s/2026/6',
                $facilityB->getIdString(),
                $staffB1->id->toString(),
            ));

            // 2) Following redirect renders 200 OK with employee own-remarks editor enabled
            $this->client->followRedirect();
            self::assertResponseIsSuccessful();
            $timesheetHtml = (string) $this->client->getResponse()->getContent();
            self::assertStringContainsString('Eigene Kraft B1', $timesheetHtml);
            self::assertStringContainsString('name="employee_remarks[', $timesheetHtml);

            // 3) Colleague's timesheet in Facility B remains strictly 403
            $this->client->request('GET', sprintf(
                '/facilities/%s/reports/timesheet/%s/2026/6',
                $facilityB->getIdString(),
                $staffB2->id->toString(),
            ));
            self::assertResponseStatusCodeSame(403);

            // 4) Time tracking dashboard in Facility B renders own pending confirmation form & respond() succeeds
            $ttCrawler = $this->client->request('GET', sprintf('/facilities/%s/time-tracking', $facilityB->getIdString()));
            self::assertResponseIsSuccessful();
            $respondAction = sprintf('/facilities/%s/time-tracking/records/%s/respond', $facilityB->getIdString(), $rec1->getId());
            $respondForm = $ttCrawler->filter(sprintf('form[action="%s"]', $respondAction));
            self::assertGreaterThan(0, $respondForm->count());
            $respondToken = (string) $respondForm->filter('input[name="_token"]')->attr('value');

            $this->client->request('POST', $respondAction, [
                '_token' => $respondToken,
                'decision' => 'confirm',
            ]);
            self::assertResponseRedirects(sprintf('/facilities/%s/time-tracking', $facilityB->getIdString()));

            $this->entityManager->clear();
            $reloadedRec1 = $this->entityManager->find(TimeRecordEntity::class, $rec1->getId());
            self::assertInstanceOf(TimeRecordEntity::class, $reloadedRec1);
            self::assertSame(TimeEntryConfirmationStatus::ConfirmedByEmployee, $reloadedRec1->getConfirmationStatus());

            // 5) Responding to colleague's record in Facility B remains strictly 403
            $this->client->request('POST', sprintf('/facilities/%s/time-tracking/records/%s/respond', $facilityB->getIdString(), $rec2->getId()), [
                '_token' => 'any-token',
                'decision' => 'confirm',
            ]);
            self::assertResponseStatusCodeSame(403);

            // 6) L-03: Personal home facility logo returns 200 image/png
            $this->client->request('GET', sprintf('/facilities/%s/logo', $facilityB->getIdString()));
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'image/png');
        } finally {
            @unlink($tmpPng);
            if ($storedLogoFilename !== null) {
                $logoStorage->delete($storedLogoFilename);
            }
        }
    }

    public function testLeitungCanEditUserWithAdminPermissionGroupAndReadOnlyRegionalLeadDeniedMobility(): void
    {
        $carrier = $this->createCarrier('Traeger H06 M03');
        $facilityA = $this->createFacility('Kita Alpha', FacilityType::Kita, 2026, $carrier->getId());
        $facilityB = $this->createFacility('Kita Beta', FacilityType::Kita, 2026, $carrier->getId());
        $areaA = $this->createArea($facilityA->getId(), 'Mäuse');
        $staffA1 = $this->createStaff($facilityA->getId(), 'Max Mobil', $areaA->getId());

        // Custom PermissionGroup for Mitarbeiter (assigned by Admin)
        $maGroup = new PermissionGroupEntity(
            id: Uuid::v7()->toRfc4122(),
            code: 'ma_custom_h06',
            name: 'Mitarbeiter Spezial',
            description: null,
            targetRole: UserRole::Mitarbeiter,
            permissions: [Permission::ScheduleViewPublic, Permission::EmployeeViewOwnRecords],
        );
        // Custom PermissionGroup for RegionalLead WITHOUT StaffEdit
        $regionalReadOnlyGroup = new PermissionGroupEntity(
            id: Uuid::v7()->toRfc4122(),
            code: 'regional_no_staff_edit',
            name: 'Regionalleitung ohne Personal-Bearbeitung',
            description: null,
            targetRole: UserRole::RegionalLead,
            permissions: [Permission::StaffViewPlanningData, Permission::ScheduleViewPublic],
        );
        $this->entityManager->persist($maGroup);
        $this->entityManager->persist($regionalReadOnlyGroup);
        $this->entityManager->flush();

        $leitung = $this->createUser(
            email: 'leitung-h06@example.test',
            displayName: 'Leitung H06',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );
        $maUser = $this->createUser(
            email: 'ma-h06@example.test',
            displayName: 'Mitarbeiter Alt',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA->getId(),
            permissionGroupId: $maGroup->getId(),
        );
        $regionalReadOnly = $this->createUser(
            email: 'regional-m03@example.test',
            displayName: 'Regional Lesend',
            plainPassword: 'Password12345!',
            role: UserRole::RegionalLead,
            carrierId: $carrier->getId(),
            permissionGroupId: $regionalReadOnlyGroup->getId(),
            regionalFacilityIds: [$facilityA->getId(), $facilityB->getId()],
        );

        // H-06: Leitung edits displayName on maUser carrying Admin-assigned PermissionGroup -> 302 OK and group stays intact
        $this->loginUserWithMfa($leitung);
        $editCrawler = $this->client->request('GET', sprintf('/accounts/%s/edit', $maUser->getIdString()));
        self::assertResponseIsSuccessful();
        $editToken = (string) $editCrawler->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', sprintf('/accounts/%s/edit', $maUser->getIdString()), [
            '_token' => $editToken,
            'display_name' => 'Mitarbeiter Neu',
            'email' => 'ma-h06@example.test',
            'role' => UserRole::Mitarbeiter->value,
            'facility_id' => $facilityA->getIdString(),
        ]);
        self::assertResponseRedirects();

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedMa = $userRepo->findById($maUser->getId());
        self::assertNotNull($reloadedMa);
        self::assertSame('Mitarbeiter Neu', $reloadedMa->getDisplayName());
        self::assertSame($maGroup->getId(), $reloadedMa->getPermissionGroupIdString());

        // M-03: RegionalLead without StaffEdit gets 403 on staff mobility page
        $this->loginUserWithMfa($regionalReadOnly);
        $this->client->request('GET', sprintf(
            '/facilities/%s/staff/%s/mobility',
            $facilityA->getIdString(),
            $staffA1->id->toString(),
        ));
        self::assertResponseStatusCodeSame(403);
    }

    public function testFacilitiesCardShowsScheduleReleasesButtonOnlyForAuthorizedRoles(): void
    {
        $carrier = $this->createCarrier('Traeger Card UX');
        $facility = $this->createFacility('Kita Freigabe Karte', FacilityType::Kita, 2026, $carrier->getId());
        $area = $this->createArea($facility->getId(), 'Wolken');

        $leitung = $this->createUser(
            email: 'leitung-card@example.test',
            displayName: 'Leitung Karte',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $planerRestricted = $this->createUser(
            email: 'planer-card@example.test',
            displayName: 'Planer Karte',
            plainPassword: 'Password12345!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$area->getId()],
        );
        $carrierReadOnly = $this->createUser(
            email: 'carrier-card@example.test',
            displayName: 'Traeger Lesend',
            plainPassword: 'Password12345!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
        );
        $mitarbeiter = $this->createUser(
            email: 'ma-card@example.test',
            displayName: 'Mitarbeiter Karte',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        $expectedHref = sprintf('/facilities/%s/schedule/releases', $facility->getIdString());

        // Leitung and area-restricted Planer see "Dienstplan-Freigabe-Uebersicht" (NOT "Wochenplan") and can open it with 200 OK
        foreach ([$leitung, $planerRestricted] as $editorActor) {
            $this->loginUserWithMfa($editorActor);
            $crawler = $this->client->request('GET', '/facilities');
            self::assertResponseIsSuccessful();

            $actionsNode = $crawler->filter('.facility-card .card-actions');
            self::assertGreaterThan(0, $actionsNode->count());
            $actionsText = $actionsNode->text();
            self::assertStringContainsString('Dienstplan-Freigabe-Uebersicht', $actionsText);
            self::assertStringNotContainsString('Wochenplan', $actionsText);

            $releaseLinks = $actionsNode->filter(sprintf('a[href="%s"]', $expectedHref));
            self::assertSame(1, $releaseLinks->count());

            $this->client->request('GET', $expectedHref);
            self::assertResponseIsSuccessful();
        }

        // Read-only Carrier and Mitarbeiter must NOT see the schedule releases button on /facilities
        foreach ([$carrierReadOnly, $mitarbeiter] as $readOnlyActor) {
            $this->loginUserWithMfa($readOnlyActor);
            $crawler = $this->client->request('GET', '/facilities');
            self::assertResponseIsSuccessful();

            $actionsNode = $crawler->filter('.facility-card .card-actions');
            if ($actionsNode->count() > 0) {
                self::assertStringNotContainsString('Dienstplan-Freigabe-Uebersicht', $actionsNode->text());
                self::assertSame(0, $actionsNode->filter(sprintf('a[href="%s"]', $expectedHref))->count());
            }
        }
    }

    private function createArea(FacilityId $facilityId, string $name): FacilityAreaEntity
    {
        /** @var CreateAreaHandler $handler */
        $handler = static::getContainer()->get(CreateAreaHandler::class);

        return $handler->handle(new CreateAreaCommand($facilityId, $name));
    }

    /**
     * @param list<InactivePeriodRecord> $inactivePeriods
     */
    private function createStaff(
        FacilityId $facilityId,
        string $displayName,
        ?AreaId $areaId = null,
        array $inactivePeriods = [],
    ): StaffMemberRecord {
        /** @var CreateStaffMemberHandler $handler */
        $handler = static::getContainer()->get(CreateStaffMemberHandler::class);

        return $handler->handle(new CreateStaffMemberCommand(
            facilityId: $facilityId,
            displayName: $displayName,
            areaId: $areaId,
            inactivePeriods: $inactivePeriods,
        ));
    }
}
