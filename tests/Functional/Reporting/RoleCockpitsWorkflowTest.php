<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reporting;

use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\RemoteWorkAuthorizationRequestEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\SickLeaveRecordEntity;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\Uid\Uuid;

final class RoleCockpitsWorkflowTest extends DatabaseWebTestCase
{
    private const string PASSWORD = 'CockpitTestPassword2026!';

    public function testEmployeeCockpitShowsEesReminderWeekHighlightsOwnRequestsAndHidesKioskAndForeignSickLeave(): void
    {
        $this->client->disableReboot();
        $today = new \DateTimeImmutable('2026-06-15 09:00:00', new \DateTimeZone('Europe/Berlin')); // Monday KW 25
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow($today);

        $carrier = $this->createCarrier('Traeger Cockpit MA');
        $facility = $this->createFacility('Kita Heimat Cockpit', planningYear: 2026, carrierId: $carrier->getId());
        $guestFacility = $this->createFacility('Kita Gast Cockpit', planningYear: 2026, carrierId: $carrier->getId());
        $facility->updateSettings(
            name: $facility->getName(),
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            timeTrackingEnabledFrom: new \DateTimeImmutable('2026-05-01'),
        );
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $krippe = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));
        $elementar = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Elementar'));

        $ownStaffId = StaffId::fromString('0195c000-0000-7000-8000-000000000101');
        $otherStaffId = StaffId::fromString('0195c000-0000-7000-8000-000000000102');

        $employee = $this->createUser(
            email: 'ma-cockpit@example.test',
            displayName: 'Erika Muster',
            plainPassword: self::PASSWORD,
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $ownStaffId,
        );
        $lead = $this->createUser(
            email: 'leitung-cockpit-helper@example.test',
            displayName: 'Leitung Helper',
            plainPassword: self::PASSWORD,
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $isoWeek = IsoWeek::fromDate($today);
        $week = (new WeekScheduleRecord(
            weekNumber: $isoWeek->week,
            facilityDayNotices: [],
            employeeRows: [
                new EmployeeWeekRecord($ownStaffId, [
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(7, 30, 14, 0),
                        block2: null,
                        dayNote: 'Fruehdienst',
                        dayEvents: [
                            new DayEventRecord(
                                id: 'evt-eg',
                                templateId: null,
                                code: 'EG',
                                title: 'Entwicklungsgespraech',
                                startHour: 10,
                                startMinute: 0,
                                endHour: 10,
                                endMinute: 30,
                                countsInGroupCoverage: false,
                                targetAreaId: $elementar->getId(),
                            ),
                        ],
                    ),
                    2 => new DayEntryRecord(
                        dayOfWeek: 2,
                        block1: new ShiftBlockRecord(8, 0, 15, 0),
                        block2: null,
                        dayNote: null,
                    ),
                ]),
                new EmployeeWeekRecord($otherStaffId, [
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: null,
                        block2: null,
                        dayNote: 'Krank mit Attest - Grippe',
                    ),
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC')));

        $workspaceRepo->save($snapshot
            ->withStaffMembers([
                new StaffMemberRecord(
                    id: $ownStaffId,
                    displayName: 'Erika Muster',
                    personnelNumber: 'E-01',
                    areaId: $krippe->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 38.5,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                ),
                new StaffMemberRecord(
                    id: $otherStaffId,
                    displayName: 'Kollege Geheim',
                    personnelNumber: 'E-02',
                    areaId: $krippe->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 38.5,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 2,
                    isActive: true,
                ),
            ])
            ->withWeeks([$week]));

        /** @var StaffSecondmentRepositoryInterface $secondmentRepo */
        $secondmentRepo = static::getContainer()->get(StaffSecondmentRepositoryInterface::class);
        $secondmentRepo->save(new StaffSecondmentRecord(
            id: Uuid::v7()->toRfc4122(),
            carrierId: $carrier->getIdString(),
            staffId: $ownStaffId->toString(),
            sourceFacilityId: $facility->getIdString(),
            targetFacilityId: $guestFacility->getIdString(),
            startDate: '2026-06-17',
            endDate: '2026-06-17',
            createdByUserId: $lead->getIdString(),
            createdAt: $today,
        ));

        // Open absence request + recently approved absence request + open remote work request
        $openAbsence = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $ownStaffId,
            requestedByUserId: $employee->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-07-06'),
            endDate: new \DateTimeImmutable('2026-07-10'),
            createdAt: $today->modify('-2 days'),
        );
        $decidedAbsence = new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $ownStaffId,
            requestedByUserId: $employee->getId(),
            type: AbsenceRequestType::Bildungsurlaub,
            startDate: new \DateTimeImmutable('2026-06-25'),
            endDate: new \DateTimeImmutable('2026-06-25'),
            createdAt: $today->modify('-5 days'),
        );
        $decidedAbsence->approve($lead->getId(), 'Leitung Helper', $today->modify('-3 days'), 'Passt gut');

        $remoteReq = new RemoteWorkAuthorizationRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $ownStaffId,
            requestedByUserId: $employee->getId(),
            reason: 'Konzeptionsarbeit',
            createdAt: $today->modify('-1 day'),
        );

        $this->entityManager->persist($openAbsence);
        $this->entityManager->persist($decidedAbsence);
        $this->entityManager->persist($remoteReq);
        $this->entityManager->flush();

        $this->client->loginUser($employee);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();

        $html = (string) $this->client->getResponse()->getContent();

        // 1. EES signature reminder for May 2026 with direct timesheet link
        self::assertStringContainsString('Monatsbogen Mai 2026 noch nicht unterschrieben (EES)', $html);
        self::assertStringContainsString(
            sprintf('/facilities/%s/reports/timesheet/%s/2026/5', $facility->getIdString(), $ownStaffId->toString()),
            $html,
        );

        // 2. Mein Tag & Meine Woche highlights (area override, event, secondment)
        self::assertStringContainsString('Mein Tag &amp; Meine Woche (Erika Muster)', $html);
        self::assertStringContainsString('Bereich: Elementar', $html);
        self::assertStringContainsString('Entwicklungsgespraech', $html);
        self::assertStringContainsString('Abordnung: Kita Gast Cockpit', $html);

        // 3. Meine Antraege & Tausch (open + recently decided)
        self::assertStringContainsString('Meine Antraege &amp; Tausch', $html);
        self::assertStringContainsString('Homeoffice-Freigabe', $html);
        self::assertStringContainsString('Bildungsurlaub (BU)', $html);
        self::assertStringContainsString('Bewilligt', $html);

        // 4. Strictly NO Kiosk button and NO foreign sick-leave details
        self::assertStringNotContainsString('Stempeluhr-Kiosk oeffnen', $html);
        self::assertStringNotContainsString('Kollege Geheim', $html);
        self::assertStringNotContainsString('Krank mit Attest - Grippe', $html);
        self::assertStringNotContainsString('Leitungs- &amp; Planungs-Aktionszentrum', $html);
    }

    public function testFacilityLeadAndAreaPlanerCockpitOrderLivePresenceDsgvoMaskingAndQuickStartLinks(): void
    {
        $this->client->disableReboot();
        $today = new \DateTimeImmutable('2026-06-15 09:30:00', new \DateTimeZone('Europe/Berlin'));
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow($today);

        $facility = $this->createFacility('Kita Leitung Cockpit', planningYear: 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        // First check QuickStart deep-links on fresh empty facility (0 areas, 0 staff)
        $leitungEmpty = $this->createUser(
            email: 'leitung-qs@example.test',
            displayName: 'Leitung QuickStart',
            plainPassword: self::PASSWORD,
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitungEmpty);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();
        $emptyHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('/facilities/'.$facility->getIdString().'/settings#tab-bereiche', $emptyHtml);
        self::assertStringContainsString('/facilities/'.$facility->getIdString().'/staff/new', $emptyHtml);
        self::assertStringContainsString('Stempeluhr-Kiosk oeffnen', $emptyHtml);

        // Now populate areas, staff, active punches, and sensitive sick-leave dayNote
        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaA = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));
        $areaB = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Hort'));

        $leadStaffId = StaffId::fromString('0195c000-0000-7000-8000-000000000201');
        $sickStaffId = StaffId::fromString('0195c000-0000-7000-8000-000000000202');
        $areaBStaffId = StaffId::fromString('0195c000-0000-7000-8000-000000000203');

        $linkedLeitung = $this->createUser(
            email: 'leitung-linked@example.test',
            displayName: 'Leitung Linked',
            plainPassword: self::PASSWORD,
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $leadStaffId,
        );
        $areaPlaner = $this->createUser(
            email: 'planer-krippe@example.test',
            displayName: 'Planer Krippe',
            plainPassword: self::PASSWORD,
            role: UserRole::Planer,
            facilityId: $facility->getId(),
            allowedAreaIds: [$areaA->getId()],
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $isoWeek = IsoWeek::fromDate($today);
        $workspaceRepo->save($snapshot
            ->withStaffMembers([
                new StaffMemberRecord($leadStaffId, 'Leitung Linked', null, $areaA->getId(), false, 5, 39.0, 30.0, 0.0, 0, 0.0, 0.0, 1, true),
                new StaffMemberRecord($sickStaffId, 'Susi Abwesend', null, $areaA->getId(), false, 5, 39.0, 30.0, 0.0, 0, 0.0, 0.0, 2, true),
                new StaffMemberRecord($areaBStaffId, 'Hugo Hort', null, $areaB->getId(), false, 5, 39.0, 30.0, 0.0, 0, 0.0, 0.0, 3, true),
            ])
            ->withWeeks([
                new WeekScheduleRecord(
                    weekNumber: $isoWeek->week,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord($leadStaffId, [1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0), null, null)]),
                        new EmployeeWeekRecord($sickStaffId, [1 => new DayEntryRecord(1, null, null, 'Krank mit Attest')]),
                        new EmployeeWeekRecord($areaBStaffId, [1 => new DayEntryRecord(1, new ShiftBlockRecord(10, 0, 17, 0), null, null)]),
                    ],
                ),
            ]));

        // Live working punch (Remote) for Leitung Linked
        $workingRecord = new TimeRecordEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facility->getId(),
            staffId: $leadStaffId,
            workDate: $today->setTime(0, 0, 0),
            now: $today,
        );
        $punchState = new PunchState(
            status: PunchSessionStatus::Working,
            segments: [new TimeInterval($today->setTime(8, 15, 0), null, WorkLocation::Remote)],
            breaks: [],
        );
        $calculator = new TrackedWorkTimeCalculator();
        $workingRecord->applyPunchTransition(
            newState: $punchState,
            calculation: $calculator->calculate($punchState->segments, $punchState->breaks, false, BreakCalculationMode::MinuteExact),
            now: $today,
        );
        $this->entityManager->persist($workingRecord);
        $this->entityManager->flush();

        // 1. Linked Leitung: Action Center MUST render BEFORE Mein Tag & Meine Woche; DSGVO-neutral presence card
        $this->client->loginUser($linkedLeitung);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();
        $leadHtml = (string) $this->client->getResponse()->getContent();

        $mgmtPos = strpos($leadHtml, 'data-management-cockpit');
        $empPos = strpos($leadHtml, 'data-employee-cockpit');
        self::assertNotFalse($mgmtPos);
        self::assertNotFalse($empPos);
        self::assertLessThan($empPos, $mgmtPos, 'Leitungs- & Planungs-Aktionszentrum must appear ABOVE Mein Tag & Meine Woche.');

        self::assertStringContainsString('Wer ist gerade da?', $leadHtml);
        self::assertStringContainsString('seit 08:15', $leadHtml);
        self::assertStringContainsString('Homeoffice', $leadHtml);
        self::assertStringContainsString('Susi Abwesend', $leadHtml);
        self::assertStringContainsString('Hugo Hort', $leadHtml);
        self::assertStringNotContainsString('Krank mit Attest', $leadHtml);

        // 2. Area-restricted Planer (Krippe only): sees Susi Abwesend (Krippe) but NEVER Hugo Hort (Hort)!
        $this->client->loginUser($areaPlaner);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();
        $planerHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Nur eigene Bereiche', $planerHtml);
        self::assertStringContainsString('Susi Abwesend', $planerHtml);
        self::assertStringNotContainsString('Hugo Hort', $planerHtml);
        self::assertStringNotContainsString('Krank mit Attest', $planerHtml);
    }

    public function testRegionalAndCarrierCockpitsEnforceStrictRbacAndMultiTenantIsolation(): void
    {
        $this->client->disableReboot();
        $today = new \DateTimeImmutable('2026-06-15 09:00:00', new \DateTimeZone('Europe/Berlin'));
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow($today);

        $carrierA = $this->createCarrier('Traeger Alpha');
        $carrierB = $this->createCarrier('Traeger Beta');

        $facA1 = $this->createFacility('Kita Alpha Eins', planningYear: 2026, carrierId: $carrierA->getId());
        $facA2 = $this->createFacility('Kita Alpha Zwei', planningYear: 2026, carrierId: $carrierA->getId());
        $this->createFacility('Kita Beta Eins', planningYear: 2026, carrierId: $carrierB->getId());

        $leadA1 = $this->createUser('lead-a1@example.test', 'Frau Leitung Eins', self::PASSWORD, UserRole::Leitung, $facA1->getId());
        $this->createUser('lead-a2@example.test', 'Herr Leitung Zwei', self::PASSWORD, UserRole::Leitung, $facA2->getId());
        $planerA1 = $this->createUser('planer-a1@example.test', 'Planer A1', self::PASSWORD, UserRole::Planer, $facA1->getId());
        $maA1 = $this->createUser('ma-a1@example.test', 'MA A1', self::PASSWORD, UserRole::Mitarbeiter, $facA1->getId());

        $regionalA = $this->createUser(
            email: 'reg-a@example.test',
            displayName: 'Regionalleitung Nord',
            plainPassword: self::PASSWORD,
            role: UserRole::RegionalLead,
            facilityId: null,
            carrierId: $carrierA->getId(),
            regionalFacilityIds: [$facA1->getId()],
        );

        $carrierUserA = $this->createUser('carrier-a@example.test', 'Traeger A', self::PASSWORD, UserRole::Carrier, facilityId: null, carrierId: $carrierA->getId());
        $carrierUserB = $this->createUser('carrier-b@example.test', 'Traeger B', self::PASSWORD, UserRole::Carrier, facilityId: null, carrierId: $carrierB->getId());
        $admin = $this->createUser('admin-cockpits@example.test', 'System Admin', self::PASSWORD, UserRole::Admin);

        // Seed 1 pending absence + 1 pending time correction + 1 Karenztag (KO) in facA1
        $staffA1 = StaffId::fromString('0195c000-0000-7000-8000-000000000301');
        $this->entityManager->persist(new AbsenceRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facA1->getId(),
            staffId: $staffA1,
            requestedByUserId: $maA1->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-07-01'),
            endDate: new \DateTimeImmutable('2026-07-02'),
            createdAt: $today,
        ));
        $this->entityManager->persist(new TimeCorrectionRequestEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facA1->getId(),
            staffId: $staffA1,
            requestedByUserId: $maA1->getId(),
            workDate: new \DateTimeImmutable('2026-06-12'),
            proposedStartHour: 8,
            proposedStartMinute: 0,
            proposedEndHour: 15,
            proposedEndMinute: 0,
            proposedBreakMinutes: 30,
            reason: 'Ausstempeln vergessen',
            createdAt: $today,
        ));
        $this->entityManager->persist(new SickLeaveRecordEntity(
            id: Uuid::v7()->toRfc4122(),
            facilityId: $facA1->getId(),
            staffId: $staffA1,
            sickLeaveType: SickLeaveType::Karenztag,
            startDate: new \DateTimeImmutable('2026-06-15'),
            endDate: new \DateTimeImmutable('2026-06-15'),
            recordedByUserId: $leadA1->getId(),
            createdAt: $today,
        ));
        $this->entityManager->flush();

        // 1. Regional Cockpit: RegionalLead sees ONLY assigned Kita Alpha Eins + Frau Leitung Eins
        $this->loginUserWithMfa($regionalA);
        $this->client->request('GET', '/region/dashboard');
        self::assertResponseIsSuccessful();
        $regHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Regional-Uebersicht (Traeger Alpha)', $regHtml);
        self::assertStringContainsString('Kita Alpha Eins', $regHtml);
        self::assertStringContainsString('Frau Leitung Eins', $regHtml);
        self::assertStringNotContainsString('Kita Alpha Zwei', $regHtml);
        self::assertStringNotContainsString('Kita Beta Eins', $regHtml);
        self::assertStringContainsString('/facilities/'.$facA1->getIdString().'/dashboard', $regHtml);
        self::assertStringContainsString('/facilities/'.$facA1->getIdString().'/schedule', $regHtml);
        self::assertStringContainsString('/facilities/'.$facA1->getIdString().'/functions', $regHtml);

        // RegionalLead must get 403 on Carrier Cockpit
        $this->client->request('GET', '/carriers/'.$carrierA->getIdString().'/dashboard');
        self::assertResponseStatusCodeSame(403);

        // 2. Carrier Cockpit: Carrier A sees own regional leads + both Alpha facilities + leads + shortcuts
        $this->loginUserWithMfa($carrierUserA);
        $this->client->request('GET', '/carriers/'.$carrierA->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();
        $carHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Organisations-Uebersicht: Traeger Alpha', $carHtml);
        self::assertStringContainsString('Regionalleitung Nord', $carHtml);
        self::assertStringContainsString('Kita Alpha Eins', $carHtml);
        self::assertStringContainsString('Kita Alpha Zwei', $carHtml);
        self::assertStringContainsString('Frau Leitung Eins', $carHtml);
        self::assertStringContainsString('Herr Leitung Zwei', $carHtml);
        self::assertStringNotContainsString('Kita Beta Eins', $carHtml);
        self::assertStringContainsString('/carriers/'.$carrierA->getIdString().'/branding', $carHtml);
        self::assertStringContainsString('/carriers/'.$carrierA->getIdString().'/terminology', $carHtml);

        // Carrier A gets 403 on Regional Cockpit and 403 on Foreign Carrier B Cockpit
        $this->client->request('GET', '/region/dashboard');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/carriers/'.$carrierB->getIdString().'/dashboard');
        self::assertResponseStatusCodeSame(403);

        // Carrier B gets 403 on Carrier A Cockpit
        $this->loginUserWithMfa($carrierUserB);
        $this->client->request('GET', '/carriers/'.$carrierA->getIdString().'/dashboard');
        self::assertResponseStatusCodeSame(403);

        // Admin gets 200 on Carrier Cockpit, 403 on Regional Cockpit, 404 on invalid/unknown Carrier UUID
        $this->loginUserWithMfa($admin);
        $this->client->request('GET', '/carriers/'.$carrierA->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/region/dashboard');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/carriers/not-a-uuid/dashboard');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/carriers/0195c000-0000-7000-8000-999999999999/dashboard');
        self::assertResponseStatusCodeSame(404);

        // Facility roles get 403 on BOTH /region/dashboard and /carriers/{id}/dashboard
        foreach ([$maA1, $planerA1, $leadA1] as $facilityUser) {
            $this->client->loginUser($facilityUser);
            $this->client->request('GET', '/region/dashboard');
            self::assertResponseStatusCodeSame(403);
            $this->client->request('GET', '/carriers/'.$carrierA->getIdString().'/dashboard');
            self::assertResponseStatusCodeSame(403);
        }

        // Kiosk PIN session receives 403 on ALL 3 cockpit routes!
        $this->client->loginUser($maA1);
        $this->client->request('GET', '/facilities/'.$facA1->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();
        $session = $this->client->getRequest()->getSession();
        $session->set(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID, $facA1->getIdString());
        $session->save();

        foreach ([
            '/facilities/'.$facA1->getIdString().'/dashboard',
            '/region/dashboard',
            '/carriers/'.$carrierA->getIdString().'/dashboard',
        ] as $cockpitUrl) {
            $this->client->request('GET', $cockpitUrl);
            self::assertResponseStatusCodeSame(403, sprintf('Kiosk PIN session must be blocked on %s.', $cockpitUrl));
        }
    }
}
