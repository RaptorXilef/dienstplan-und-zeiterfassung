<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AbsenceRequests\Application\SelfSickReport\RequestSickCertificateCommand;
use App\AbsenceRequests\Application\SelfSickReport\RequestSickCertificateHandler;
use App\AbsenceRequests\Application\SelfSickReport\SubmitSelfSickReportCommand;
use App\AbsenceRequests\Application\SelfSickReport\SubmitSelfSickReportHandler;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\FacilityNotificationRecipientLookupInterface;
use App\Contracts\Notifications\MailDriverType;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\MailTriggerSettings;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\PublishedWeekSnapshot;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\PermissionGroupRepositoryInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\KioskDeviceEnrollmentEntity;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;
use App\Identity\Infrastructure\Security\KioskDeviceCookieManager;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Domain\Mail\MailSecretCredentials;
use App\Notifications\Domain\Mail\MailTransportSettings;
use App\Notifications\Infrastructure\Mail\MailCredentialsCodec;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\Notifications\Infrastructure\Persistence\Entity\MailOutboxEntity;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfHandler;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfQuery;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Support\SoftwareWebAuthnAuthenticator;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

final class Phase29ASecurityWorkflowTest extends DatabaseWebTestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->tempFiles = [];

        parent::tearDown();
    }

    public function testS101AndS110SickReportAndAuEmailsAreNeutralRecipientScopedAndEncryptedAtRest(): void
    {
        $carrier = $this->createCarrier('Traeger 29A Art9');
        $facility = $this->createFacility('Kita 29A Art9', FacilityType::Kita, 2026, $carrier->getId());
        $areaA = $this->createArea($facility->getId(), 'Krippe');
        $areaB = $this->createArea($facility->getId(), 'Elementar');

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $empStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Erika Sensibel',
            areaId: $areaA,
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 39.0,
            annualLeaveDays: 30.0,
        ));

        $leitung = $this->createUser('leitung-29a@kita-real.de', 'Lisa Leitung', 'Pass12345678!', UserRole::Leitung, $facility->getId());
        $inAreaPlanerNoSens = $this->createUser('planer-a-nosens@kita-real.de', 'Petra Planer A', 'Pass12345678!', UserRole::Planer, $facility->getId(), allowedAreaIds: [$areaA]);
        $outOfAreaPlaner = $this->createUser('planer-b-out@kita-real.de', 'Paul Planer B', 'Pass12345678!', UserRole::Planer, $facility->getId(), allowedAreaIds: [$areaB]);
        $optInAdmin = $this->createUser('admin-optin-29a@kita-real.de', 'Ada Admin', 'Pass12345678!', UserRole::Admin);
        $optInAdmin->setReceiveAdminFacilityNotifications(true);
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $userRepo->save($optInAdmin);

        $employee = $this->createUser('erika-29a@kita-real.de', 'Erika Sensibel', 'Pass12345678!', UserRole::Mitarbeiter, $facility->getId(), $empStaff->id);

        // Verify recipient scoping directly
        /** @var FacilityNotificationRecipientLookupInterface $recipientLookup */
        $recipientLookup = static::getContainer()->get(FacilityNotificationRecipientLookupInterface::class);
        $sensitiveRecipientIds = array_map(
            static fn (UserId $id): string => $id->toString(),
            $recipientLookup->findSensitiveFacilityRecipientIds($facility->getId(), $areaA),
        );
        self::assertContains($leitung->getIdString(), $sensitiveRecipientIds);
        self::assertNotContains($inAreaPlanerNoSens->getIdString(), $sensitiveRecipientIds);
        self::assertNotContains($outOfAreaPlaner->getIdString(), $sensitiveRecipientIds);
        self::assertNotContains($optInAdmin->getIdString(), $sensitiveRecipientIds);

        // Seed active mail configuration so outbox rows are created
        $this->seedActiveFacilityMailConfig($facility->getId());

        // 1. Employee submits Karenztag (KO) sick report
        /** @var SubmitSelfSickReportHandler $sickHandler */
        $sickHandler = static::getContainer()->get(SubmitSelfSickReportHandler::class);
        $sickHandler->handle(new SubmitSelfSickReportCommand(
            facilityId: $facility->getId(),
            sickLeaveType: SickLeaveType::Karenztag,
            startDateIso: '2026-06-15',
            endDateIso: '2026-06-15',
            actor: $employee,
        ));

        // 2. Leitung requests AU certificate (KO -> KA)
        $sickRecords = $this->entityManager->getRepository(SickLeaveRecordEntity::class)->findAll();
        self::assertCount(1, $sickRecords);
        /** @var RequestSickCertificateHandler $auHandler */
        $auHandler = static::getContainer()->get(RequestSickCertificateHandler::class);
        $auHandler->handle(new RequestSickCertificateCommand(
            facilityId: $facility->getId(),
            sickRecordId: $sickRecords[0]->getId(),
            note: 'Attest bitte bis Donnerstag einreichen',
            actor: $leitung,
        ));

        $this->entityManager->clear();

        /** @var list<MailOutboxEntity> $outboxEntries */
        $outboxEntries = $this->entityManager->getRepository(MailOutboxEntity::class)->findAll();
        self::assertCount(2, $outboxEntries);

        $recipients = [];
        foreach ($outboxEntries as $entry) {
            $recipients[] = $entry->getRecipientEmail();
            $msg = $entry->toOutboundEmailMessage();
            $combined = $msg->subject."\n".$msg->textBody."\n".($msg->htmlBody ?? '');

            if ($entry->getRecipientEmail() === $leitung->getEmail()) {
                self::assertStringNotContainsString('Erika Sensibel', $combined);
            }
            self::assertStringNotContainsString('Krank', $combined);
            self::assertStringNotContainsString('Karenz', $combined);
            self::assertStringNotContainsString('Attest', $combined);
            self::assertStringNotContainsString('(AU)', $combined);
            self::assertStringNotContainsString('[KO]', $combined);
            self::assertStringNotContainsString('[KA]', $combined);
            self::assertStringNotContainsString('15.06.2026', $combined);
            self::assertStringNotContainsString('Donnerstag', $combined);
        }

        self::assertContains($leitung->getEmail(), $recipients);
        self::assertContains($employee->getEmail(), $recipients);
        self::assertNotContains($optInAdmin->getEmail(), $recipients);
        self::assertNotContains($outOfAreaPlaner->getEmail(), $recipients);

        // S1-10: mail_outbox.subject MUST be v2:-encrypted in raw SQL
        /** @var list<array{subject: string, body_text: string}> $rawRows */
        $rawRows = $this->entityManager->getConnection()->fetchAllAssociative('SELECT subject, body_text FROM mail_outbox');
        self::assertCount(2, $rawRows);
        foreach ($rawRows as $rawRow) {
            self::assertStringStartsWith('v2:', $rawRow['subject']);
            self::assertStringStartsWith('v2:', $rawRow['body_text']);
            self::assertStringNotContainsString('Neue Meldung', $rawRow['subject']);
        }
    }

    public function testS102AndS103ShiftChangeHubAndScheduleViewsMaskAllColleagueAbsencesUniformly(): void
    {
        $facility = $this->createFacility('Kita 29A Maskierung', FacilityType::Kita, 2026);
        $areaA = $this->createArea($facility->getId(), 'Krippe');
        $areaB = $this->createArea($facility->getId(), 'Hort');

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffSick = $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Klara Muster', areaId: $areaA, isMinor: false, weeklyWorkDays: 5, weeklyHours: 39.0, annualLeaveDays: 30.0));
        $staffVac = $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Ute Urlaub', areaId: $areaA, isMinor: false, weeklyWorkDays: 5, weeklyHours: 39.0, annualLeaveDays: 30.0));
        $staffOwn = $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Eva Eigene', areaId: $areaA, isMinor: false, weeklyWorkDays: 5, weeklyHours: 39.0, annualLeaveDays: 30.0));
        $staffAreaB = $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Berta BereichB', areaId: $areaB, isMinor: false, weeklyWorkDays: 5, weeklyHours: 39.0, annualLeaveDays: 30.0));

        $publishedRows = [
            new EmployeeWeekRecord($staffSick->id, [
                1 => new DayEntryRecord(1, null, null, 'KA'),
                2 => new DayEntryRecord(2, null, null, 'KO'),
            ]),
            new EmployeeWeekRecord($staffVac->id, [
                1 => new DayEntryRecord(1, null, null, 'U'),
                2 => new DayEntryRecord(2, null, null, 'AZV'),
                3 => new DayEntryRecord(3, null, null, 'RT'),
                4 => new DayEntryRecord(4, null, null, 'Frei'),
                5 => new DayEntryRecord(5, null, null, 'Fortbildung'),
            ]),
            new EmployeeWeekRecord($staffOwn->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0)),
                2 => new DayEntryRecord(2, null, null, 'U'),
            ]),
            new EmployeeWeekRecord($staffAreaB->id, [
                1 => new DayEntryRecord(1, null, null, 'U'),
                2 => new DayEntryRecord(2, new ShiftBlockRecord(9, 0, 17, 0)),
            ]),
        ];

        $draftRows = $publishedRows;
        $draftRows[3] = new EmployeeWeekRecord($staffAreaB->id, [
            1 => new DayEntryRecord(1, null, null, 'U'),
            2 => new DayEntryRecord(2, new ShiftBlockRecord(6, 15, 14, 45), dayNote: 'DRAFT_ONLY_SECRET'),
        ]);

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);
        $workspaceRepo->save($snapshot->withWeeks([
            new WeekScheduleRecord(
                weekNumber: 6,
                employeeRows: $draftRows,
                publishedAt: new \DateTimeImmutable('2026-01-30 12:00:00', new \DateTimeZone('UTC')),
                publishedByUserId: '019c29a0-0000-7000-8000-000000000088',
                publishedSnapshot: new PublishedWeekSnapshot(
                    facilityDayNotices: [],
                    employeeRows: $publishedRows,
                ),
            ),
            // Week 7 is unpublished draft ONLY
            new WeekScheduleRecord(
                weekNumber: 7,
                employeeRows: [
                    new EmployeeWeekRecord($staffSick->id, [
                        1 => new DayEntryRecord(1, new ShiftBlockRecord(6, 45, 15, 15), dayNote: 'UNPUBLISHED_SHIFT_KW7'),
                    ]),
                ],
            ),
        ]));

        // Seed a shift change proposal whose initiatorOriginalSummary has a sick note (S1-02 + S1-10)
        $leitung = $this->createUser('leitung-mask@example.test', 'Leitung Mask', 'Pass12345678!', UserRole::Leitung, $facility->getId());
        $employee = $this->createUser('emp-mask@example.test', 'Eva Eigene', 'Pass12345678!', UserRole::Mitarbeiter, $facility->getId(), $staffOwn->id);
        $planerA = $this->createUser('planer-mask@example.test', 'Planer A', 'Pass12345678!', UserRole::Planer, $facility->getId(), allowedAreaIds: [$areaA]);

        $proposal = new ShiftChangeProposalEntity(
            id: '019c29a0-0000-7000-8000-000000000101',
            facilityId: $facility->getId(),
            workDate: new \DateTimeImmutable('2026-02-02', new \DateTimeZone('UTC')),
            type: ShiftChangeProposalType::ShiftSwap,
            initialStatus: ShiftChangeProposalStatus::PendingPartner,
            initiatorStaffId: $staffSick->id,
            initiatorUserId: $leitung->getId(),
            partnerStaffId: $staffOwn->id,
            initiatorOriginalSummary: '08:00-16:00 / KA',
            initiatorProposedBlock1: new ShiftBlockRecord(9, 0, 17, 0),
            initiatorProposedBlock2: null,
            partnerOriginalSummary: '08:00-16:00',
            partnerProposedBlock1: new ShiftBlockRecord(8, 0, 16, 0),
            partnerProposedBlock2: null,
            reason: 'Tausch',
            coverageWarningSummary: null,
            createdAt: new \DateTimeImmutable('2026-02-01 10:00:00', new \DateTimeZone('UTC')),
        );
        $this->entityManager->persist($proposal);
        $this->entityManager->flush();

        // S1-10: verify raw SQL encryption of original summary columns
        /** @var array{initiator_original_summary: string, partner_original_summary: string}|false $rawProp */
        $rawProp = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT initiator_original_summary, partner_original_summary FROM shift_change_proposals WHERE id = ?',
            [$proposal->getId()],
        );
        self::assertIsArray($rawProp);
        self::assertStringStartsWith('v2:', $rawProp['initiator_original_summary']);
        self::assertStringStartsWith('v2:', $rawProp['partner_original_summary']);

        // S1-02: Employee viewing Shift Change Hub on published KW 6 -> sees uniform "Abwesend" for sick AND vacation, initiatorOriginalSummary masked!
        $this->client->loginUser($employee);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/changes?date=2026-02-02', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $hubHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Abwesend (Vertretung benoetigt)', $hubHtml);
        self::assertStringNotContainsString('08:00-16:00 / KA', $hubHtml);
        self::assertStringContainsString('Klara Muster (Krippe) - Abwesend', $hubHtml);
        self::assertStringContainsString('Ute Urlaub (Krippe) - Abwesend', $hubHtml);

        // S1-02: Employee viewing Shift Change Hub on unpublished draft KW 7 -> ZERO draft leak!
        $this->client->request('GET', sprintf('/facilities/%s/schedule/changes?date=2026-02-09', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $hubDraftHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('06:45-15:15', $hubDraftHtml);
        self::assertStringNotContainsString('UNPUBLISHED_SHIFT_KW7', $hubDraftHtml);

        // S1-03: Employee viewing live schedule KW 6 -> colleague U, AZV, RT, Frei, Fortbildung, KA, KO ALL masked to "Abwesend"; own U stays visible!
        $weekCrawler = $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $scheduleTableHtml = $weekCrawler->filter('table')->first()->html();
        self::assertStringNotContainsString('Fortbildung', $scheduleTableHtml);
        self::assertStringNotContainsString('>AZV<', $scheduleTableHtml);
        self::assertStringNotContainsString('>RT<', $scheduleTableHtml);
        self::assertStringNotContainsString('>KA<', $scheduleTableHtml);
        self::assertStringNotContainsString('>KO<', $scheduleTableHtml);
        self::assertStringContainsString('Abwesend', $scheduleTableHtml);

        // S1-03: Area schedule masks colleague vacation/AZV/RT/Frei/Fortbildung AND sick uniformly
        $areaCrawler = $this->client->request('GET', sprintf('/facilities/%s/reports/areas/2026/6', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $areaTableHtml = $areaCrawler->filter('main table')->first()->html();
        self::assertStringNotContainsString('Fortbildung', $areaTableHtml);
        self::assertStringNotContainsString('Regenerationstag', $areaTableHtml);
        self::assertStringNotContainsString('Krank', $areaTableHtml);
        self::assertStringContainsString('Abwesend', $areaTableHtml);

        // S1-03: Weekly Normal PDF masks colleague absences for Mitarbeiter AND out-of-area Planer
        /** @var BuildWeeklySchedulePdfHandler $pdfHandler */
        $pdfHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        $empPdfView = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 6,
            actor: $employee,
            mode: BuildWeeklySchedulePdfQuery::MODE_NORMAL,
        ));
        $vacPdfRow = null;
        $ownPdfRow = null;
        foreach ($empPdfView->areaGroups as $section) {
            foreach ($section->rows as $row) {
                if ($row->staffId === $staffVac->id->toString()) {
                    $vacPdfRow = $row;
                }
                if ($row->staffId === $staffOwn->id->toString()) {
                    $ownPdfRow = $row;
                }
            }
        }
        self::assertNotNull($vacPdfRow);
        self::assertNotNull($ownPdfRow);
        for ($d = 1; $d <= 5; ++$d) {
            self::assertSame('Abwesend', $vacPdfRow->days[$d]->displayNote);
        }
        self::assertSame('U', $ownPdfRow->days[2]->displayNote);

        // S1-02 & S1-08: Area-restricted Planer (Area A only) cannot see Area B in Shift Change Hub or ?view=personal&staff=AreaB!
        $this->client->loginUser($planerA);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/changes?date=2026-02-02', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Berta BereichB', (string) $this->client->getResponse()->getContent());

        // S1-08: ?view=personal&staff=<AreaB> -> 403 Forbidden; ?view=personal&staff=<AreaA> -> 200 OK
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/6?view=personal&staff=%s', $facility->getIdString(), $staffAreaB->id->toString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/6?view=personal&staff=%s', $facility->getIdString(), $staffVac->id->toString()));
        self::assertResponseIsSuccessful();
    }

    public function testS105AndS106AreaRestrictedPlanerExportBlockedAndCustomPermissionGroupRevocationEnforced(): void
    {
        $carrier = $this->createCarrier('Traeger 29A RBAC');
        $facility = $this->createFacility('Kita 29A RBAC', FacilityType::Kita, 2026, $carrier->getId());
        $areaA = $this->createArea($facility->getId(), 'Krippe');

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $empStaff = $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Max Revoked', areaId: $areaA, isMinor: false, weeklyWorkDays: 5, weeklyHours: 39.0, annualLeaveDays: 30.0));

        // S1-05: Area-restricted Planer gets 403 on export & does not see export link
        $planerA = $this->createUser('planer-exp@example.test', 'Planer Export', 'Pass12345678!', UserRole::Planer, $facility->getId(), allowedAreaIds: [$areaA]);
        $this->client->loginUser($planerA);
        $this->client->request('GET', sprintf('/facilities/%s/export', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->client->request('POST', sprintf('/facilities/%s/export/download', $facility->getIdString()));
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(sprintf('/facilities/%s/export', $facility->getIdString()), (string) $this->client->getResponse()->getContent());

        // S1-06a: ROLE_CARRIER with custom PermissionGroup revoking Mail, Export, and Settings gets 403 on all 4 carrier write pages
        /** @var PermissionGroupRepositoryInterface $groupRepo */
        $groupRepo = static::getContainer()->get(PermissionGroupRepositoryInterface::class);
        $readOnlyCarrierGroup = new PermissionGroupEntity(
            id: '019c29a0-0000-7000-8000-000000000201',
            code: 'carrier_ro_29a',
            name: 'Carrier Read-Only 29A',
            description: 'Revokes mail, export, branding, terminology.',
            targetRole: UserRole::Carrier,
            permissions: [Permission::FacilityView],
        );
        $groupRepo->save($readOnlyCarrierGroup);

        $restrictedCarrier = $this->createUser(
            email: 'carrier-ro-29a@example.test',
            displayName: 'Carrier ReadOnly',
            plainPassword: 'Pass12345678!',
            role: UserRole::Carrier,
            carrierId: $carrier->getId(),
            permissionGroupId: $readOnlyCarrierGroup->getId(),
        );
        $this->loginUserWithMfa($restrictedCarrier);

        foreach ([
            sprintf('/carriers/%s/mail-settings', $carrier->getIdString()),
            sprintf('/carriers/%s/export-password', $carrier->getIdString()),
            sprintf('/carriers/%s/branding', $carrier->getIdString()),
            sprintf('/carriers/%s/terminology', $carrier->getIdString()),
        ] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, sprintf('Expected 403 on %s for restricted Carrier.', $url));
        }

        // S1-06b: ROLE_MITARBEITER with custom PermissionGroup revoking ScheduleViewPublic & EmployeeViewOwnRecords gets 403
        $restrictedEmpGroup = new PermissionGroupEntity(
            id: '019c29a0-0000-7000-8000-000000000202',
            code: 'emp_ro_29a',
            name: 'Employee No Schedule/Records 29A',
            description: 'Revokes ScheduleViewPublic and EmployeeViewOwnRecords.',
            targetRole: UserRole::Mitarbeiter,
            permissions: [Permission::FacilityView],
        );
        $groupRepo->save($restrictedEmpGroup);

        $restrictedEmp = $this->createUser(
            email: 'emp-ro-29a@example.test',
            displayName: 'Max Revoked',
            plainPassword: 'Pass12345678!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $empStaff->id,
            permissionGroupId: $restrictedEmpGroup->getId(),
        );
        $this->client->loginUser($restrictedEmp);

        foreach ([
            sprintf('/facilities/%s/schedule/2026/6?view=personal', $facility->getIdString()),
            sprintf('/facilities/%s/reports/weekly-schedule/2026/6/pdf?view=personal', $facility->getIdString()),
            sprintf('/facilities/%s/calendar/month/2026/2/%s', $facility->getIdString(), $empStaff->id->toString()),
            sprintf('/facilities/%s/reports/employee-schedule/%s', $facility->getIdString(), $empStaff->id->toString()),
        ] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN, sprintf('Expected 403 on %s for restricted Employee.', $url));
        }
    }

    public function testS107ReAuthRequiredForPasskeyEnrollDeleteAndKioskPinOverwrite(): void
    {
        $facility = $this->createFacility('Kita 29A ReAuth', FacilityType::Kita, 2026);
        $password = 'ReAuthPass12345!';
        $user = $this->createUser('reauth-29a@example.test', 'ReAuth User', $password, UserRole::Leitung, $facility->getId());
        $this->enrollTotpForUser($user);

        $this->loginUserWithMfa($user);

        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $passkeyCsrf = (string) $crawler->filter('[data-passkey-register-btn]')->attr('data-csrf-token');
        self::assertNotSame('', $passkeyCsrf);

        // 1. Passkey options without current_password -> 403
        $this->client->request('POST', '/account/security/passkeys/options', [], [], [
            'HTTP_X_CSRF_TOKEN' => $passkeyCsrf,
            'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Direct /passkeys/verify without /options re-auth -> 403
        $this->client->request(
            'POST',
            '/account/security/passkeys/verify',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $passkeyCsrf,
            ],
            json_encode(['label' => 'Bypass', 'credential' => []], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Passkey options WITH valid current_password -> 200 OK & complete registration
        $this->client->request(
            'POST',
            '/account/security/passkeys/options',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $passkeyCsrf,
            ],
            json_encode(['current_password' => $password], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array{challenge: string} $opts */
        $opts = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $authenticator = new SoftwareWebAuthnAuthenticator();
        $attestation = $authenticator->createAttestationCredential(
            challengeBase64Url: $opts['challenge'],
            rpId: 'localhost',
            origin: 'http://localhost',
            signCount: 1,
            userPresent: true,
            userVerified: true,
        );
        $this->client->request(
            'POST',
            '/account/security/passkeys/verify',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $passkeyCsrf,
            ],
            json_encode(['label' => 'ReAuth Key', 'credential' => $attestation], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        /** @var UserPasskeyRepositoryInterface $passkeyRepo */
        $passkeyRepo = static::getContainer()->get(UserPasskeyRepositoryInterface::class);
        $passkeys = $passkeyRepo->findByUserId($user->getId());
        self::assertCount(1, $passkeys);
        $passkeyId = $passkeys[0]->getId();

        // 2. Passkey delete WITHOUT valid password -> must NOT delete
        $secCrawler = $this->client->request('GET', '/account/security');
        $deleteAction = sprintf('/account/security/passkeys/%s/delete', $passkeyId);
        $deleteToken = (string) $secCrawler->filter(sprintf('button[data-row-action="%s"]', $deleteAction))->attr('data-row-csrf');
        $this->client->request('POST', $deleteAction, [
            '_token' => $deleteToken,
            'current_password' => 'WrongPassword!',
        ]);
        self::assertResponseRedirects('/account/security');
        self::assertCount(1, $passkeyRepo->findByUserId($user->getId()));

        // Passkey delete WITH valid password -> deletes passkey
        $this->client->request('POST', $deleteAction, [
            '_token' => $deleteToken,
            'current_password' => $password,
        ]);
        self::assertResponseRedirects('/account/security');
        /** @var UserPasskeyRepositoryInterface $freshPasskeyRepo */
        $freshPasskeyRepo = static::getContainer()->get(UserPasskeyRepositoryInterface::class);
        self::assertCount(0, $freshPasskeyRepo->findByUserId($user->getId()));

        // 3. Initial Kiosk PIN setup works, then overwriting existing Kiosk PIN requires valid current_password!
        $pinCrawler = $this->client->request('GET', '/account/security');
        $pinToken = (string) $pinCrawler->filter('form[action="/account/security/kiosk-pin"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/account/security/kiosk-pin', [
            '_token' => $pinToken,
            'kiosk_pin' => '482913',
            'kiosk_pin_confirm' => '482913',
        ]);
        self::assertResponseRedirects('/account/security');

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedUser = $userRepo->findById($user->getId());
        self::assertNotNull($reloadedUser);
        self::assertTrue(password_verify('482913', (string) $reloadedUser->getKioskPinHash()));

        // Overwrite without valid current_password -> rejected, old PIN preserved!
        $this->client->request('POST', '/account/security/kiosk-pin', [
            '_token' => $pinToken,
            'current_password' => 'WrongPassword!',
            'kiosk_pin' => '937164',
            'kiosk_pin_confirm' => '937164',
        ]);
        self::assertResponseRedirects('/account/security');
        /** @var UserRepositoryInterface $freshUserRepo1 */
        $freshUserRepo1 = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedUser = $freshUserRepo1->findById($user->getId());
        self::assertNotNull($reloadedUser);
        self::assertTrue(password_verify('482913', (string) $reloadedUser->getKioskPinHash()));

        // Overwrite WITH valid current_password -> succeeds!
        $this->client->request('POST', '/account/security/kiosk-pin', [
            '_token' => $pinToken,
            'current_password' => $password,
            'kiosk_pin' => '937164',
            'kiosk_pin_confirm' => '937164',
        ]);
        self::assertResponseRedirects('/account/security');
        $afterOverwriteCrawler = $this->client->followRedirect();
        self::assertStringContainsString('Ihre Kiosk-PIN wurde gespeichert', $afterOverwriteCrawler->text());
        /** @var UserRepositoryInterface $freshUserRepo2 */
        $freshUserRepo2 = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedUser = $freshUserRepo2->findById($user->getId());
        self::assertNotNull($reloadedUser);
        self::assertTrue(password_verify('937164', (string) $reloadedUser->getKioskPinHash()));
    }

    public function testS109AndS111KioskNoStoreHeadersAndRateLimitsOnKioskAndSetup(): void
    {
        $facility = $this->createFacility('Kita 29A Kiosk', FacilityType::Kita, 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $facilityRepo->save($facility);

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand($facility->getId(), 'Kiosk Avatar', isMinor: false, weeklyWorkDays: 5, weeklyHours: 39.0, annualLeaveDays: 30.0));
        $kioskUser = $this->createUser('kiosk-29a@example.test', 'Kiosk Avatar', 'Pass12345678!', UserRole::Mitarbeiter, $facility->getId(), $staff->id);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $kioskUser->setKioskPinHash(password_hash('482913', \PASSWORD_DEFAULT), $now);

        // Store a tiny valid PNG avatar for kioskUser
        /** @var AvatarStorageService $avatarStorage */
        $avatarStorage = static::getContainer()->get(AvatarStorageService::class);
        $pngPath = $this->createTempPngFile();
        $storedFilename = $avatarStorage->store($kioskUser->getId(), new UploadedFile($pngPath, 'avatar.png', 'image/png', null, true));
        $kioskUser->setAvatarFilename($storedFilename);
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $userRepo->save($kioskUser);

        // Enroll a kiosk device cookie so /kiosk/{facilityId}/avatar/{userId} serves the avatar
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        /** @var KioskDeviceEnrollmentRepositoryInterface $enrollmentRepo */
        $enrollmentRepo = static::getContainer()->get(KioskDeviceEnrollmentRepositoryInterface::class);
        $enrollmentRepo->save(new KioskDeviceEnrollmentEntity(
            id: '019c29a0-0000-7000-8000-000000000301',
            deviceTokenHash: $tokenHash,
            facilityId: $facility->getId(),
            userId: $kioskUser->getId(),
            createdAt: $now,
            expiresAt: $now->modify('+30 days'),
        ));

        // S1-09: GET /kiosk/{facilityId} MUST send Cache-Control: no-store, private + Pragma: no-cache
        $this->client->getCookieJar()->set(new Cookie(KioskDeviceCookieManager::COOKIE_NAME, $rawToken));
        $this->client->request('GET', sprintf('/kiosk/%s', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        $kioskCache = strtolower((string) $this->client->getResponse()->headers->get('Cache-Control', ''));
        self::assertStringContainsString('no-store', $kioskCache);
        self::assertStringContainsString('private', $kioskCache);
        self::assertSame('no-cache', strtolower((string) $this->client->getResponse()->headers->get('Pragma', '')));

        // S1-09: GET /kiosk/{facilityId}/avatar/{userId} MUST also send Cache-Control: no-store, private (NO max-age=3600!)
        $this->client->request('GET', sprintf('/kiosk/%s/avatar/%s', $facility->getIdString(), $kioskUser->getIdString()));
        self::assertResponseIsSuccessful();
        $avatarCache = strtolower((string) $this->client->getResponse()->headers->get('Cache-Control', ''));
        self::assertStringContainsString('no-store', $avatarCache);
        self::assertStringContainsString('private', $avatarCache);
        self::assertStringNotContainsString('max-age=3600', $avatarCache);
        self::assertSame('no-cache', strtolower((string) $this->client->getResponse()->headers->get('Pragma', '')));

        // S1-11a: Repeated invalid POST /kiosk code lookups trigger HTTP 429 + Retry-After
        $this->client->getCookieJar()->clear();
        $entryCrawler = $this->client->request('GET', '/kiosk');
        self::assertResponseIsSuccessful();
        $entryToken = (string) $entryCrawler->filter('form[action="/kiosk"] input[name="_token"]')->attr('value');
        self::assertNotSame('', $entryToken);

        $got429 = false;
        for ($i = 1; $i <= 11; ++$i) {
            $this->client->request('POST', '/kiosk', [
                '_token' => $entryToken,
                'kiosk_code' => sprintf('wrong-code-%d', $i),
            ]);
            if ($this->client->getResponse()->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS) {
                $got429 = true;
                self::assertNotSame('', (string) $this->client->getResponse()->headers->get('Retry-After', ''));
                break;
            }
        }
        self::assertTrue($got429, 'Expected HTTP 429 after repeated invalid POST /kiosk code lookups.');

        // S1-11b: Repeated invalid POST /setup/migrate token submissions trigger HTTP 429 + Retry-After
        // Remove all users so SetupState is NoSuperAdmin (uninitialized) and set APP_SETUP_TOKEN
        $this->entityManager->getConnection()->executeStatement('DELETE FROM app_user');
        $prevSetupToken = $_ENV['APP_SETUP_TOKEN'] ?? null;
        $_ENV['APP_SETUP_TOKEN'] = 'SetupTokenPhase29A!123456';
        $_SERVER['APP_SETUP_TOKEN'] = 'SetupTokenPhase29A!123456';

        try {
            $setupCrawler = $this->client->request('GET', '/setup');
            self::assertResponseIsSuccessful();
            $setupCsrf = (string) $setupCrawler->filter('form[action="/setup/migrate"] input[name="_token"]')->attr('value');
            self::assertNotSame('', $setupCsrf);

            $setupGot429 = false;
            for ($i = 1; $i <= 6; ++$i) {
                $this->client->request('POST', '/setup/migrate', [
                    '_token' => $setupCsrf,
                    'setup_token' => 'wrong-setup-token-'.$i,
                ]);
                if ($this->client->getResponse()->getStatusCode() === Response::HTTP_TOO_MANY_REQUESTS) {
                    $setupGot429 = true;
                    self::assertNotSame('', (string) $this->client->getResponse()->headers->get('Retry-After', ''));
                    break;
                }
            }
            self::assertTrue($setupGot429, 'Expected HTTP 429 after repeated invalid POST /setup/migrate attempts.');
        } finally {
            if ($prevSetupToken === null) {
                unset($_ENV['APP_SETUP_TOKEN'], $_SERVER['APP_SETUP_TOKEN']);
            } else {
                $_ENV['APP_SETUP_TOKEN'] = $prevSetupToken;
                $_SERVER['APP_SETUP_TOKEN'] = $prevSetupToken;
            }
        }
    }

    private function createArea(FacilityId $facilityId, string $name): AreaId
    {
        /** @var CreateAreaHandler $handler */
        $handler = static::getContainer()->get(CreateAreaHandler::class);

        return $handler->handle(new CreateAreaCommand($facilityId, $name))->getId();
    }

    private function seedActiveFacilityMailConfig(FacilityId $facilityId): void
    {
        /** @var MailConfigurationRepositoryInterface $repo */
        $repo = static::getContainer()->get(MailConfigurationRepositoryInterface::class);
        /** @var MailCredentialsCodec $codec */
        $codec = static::getContainer()->get(MailCredentialsCodec::class);
        $now = new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC'));

        $config = new MailConfigurationEntity(
            id: '019c29a0-0000-7000-8000-000000000401',
            scopeType: MailScopeType::Facility,
            scopeTargetId: $facilityId->toString(),
            isActive: true,
            globalFallbackAllowed: false,
            driver: MailDriverType::Smtp,
            fromEmail: 'noreply@kita-real.de',
            fromName: 'Kita 29A',
            replyToEmail: null,
            settings: new MailTransportSettings(smtpHost: 'smtp.example.org', smtpPort: 587, smtpEncryption: 'tls'),
            encryptedSecretsJson: $codec->encrypt(MailSecretCredentials::empty()),
            triggers: new MailTriggerSettings(
                notifications: true,
                requestDecisions: true,
                ownScheduleChanges: true,
                schedulePublish: true,
                passwordReset: true,
            ),
            updatedByDisplayName: 'Setup',
            now: $now,
        );
        $repo->save($config);
    }

    private function createTempPngFile(): string
    {
        $path = tempnam(sys_get_temp_dir(), 'dpz_29a_png_');
        self::assertIsString($path);
        $pngPath = $path.'.png';
        @unlink($path);

        $image = imagecreatetruecolor(32, 32);
        self::assertNotFalse($image);
        $color = imagecolorallocate($image, 45, 90, 140);
        self::assertNotFalse($color);
        imagefill($image, 0, 0, $color);
        imagepng($image, $pngPath);

        $this->tempFiles[] = $pngPath;

        return $pngPath;
    }
}
