<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reporting;

use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use App\ShiftPlanning\Infrastructure\Persistence\Entity\ShiftChangeProposalEntity;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Twig\Environment;

final class DashboardAndErrorPagesTest extends DatabaseWebTestCase
{
    public function testSmartRootRedirectRoutesSingleFacilityUsersToDashboardAndGlobalOrCarrierToFacilities(): void
    {
        $carrier = $this->createCarrier('Traeger Nord');
        $facility = $this->createFacility('Kita Sonnenschein', carrierId: $carrier->getId());

        $mitarbeiter = $this->createUser(
            email: 'ma-redirect@example.test',
            displayName: 'MA Redirect',
            plainPassword: 'Password123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($mitarbeiter);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');

        $leitung = $this->createUser(
            email: 'leitung-redirect@example.test',
            displayName: 'Leitung Redirect',
            plainPassword: 'Password123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );
        $this->client->loginUser($leitung);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');

        $admin = $this->createUser(
            email: 'admin-redirect@example.test',
            displayName: 'Admin Redirect',
            plainPassword: 'Password123!',
            role: UserRole::Admin,
            facilityId: null,
        );
        $this->loginUserWithMfa($admin);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/carriers');

        $carrierUser = $this->createUser(
            email: 'carrier-redirect@example.test',
            displayName: 'Carrier Redirect',
            plainPassword: 'Password123!',
            role: UserRole::Carrier,
            facilityId: null,
            carrierId: $carrier->getId(),
        );
        $this->loginUserWithMfa($carrierUser);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/carriers/'.$carrier->getIdString().'/dashboard');

        $regionalUser = $this->createUser(
            email: 'regional-redirect@example.test',
            displayName: 'Regional Redirect',
            plainPassword: 'Password123!',
            role: UserRole::RegionalLead,
            facilityId: null,
            carrierId: $carrier->getId(),
            regionalFacilityIds: [$facility->getId()],
        );
        $this->loginUserWithMfa($regionalUser);
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/region/dashboard');
    }

    public function testMitarbeiterDashboardShowsOwnShiftAndCalloutsWithoutManagementOrForeignSensitiveData(): void
    {
        $this->client->disableReboot();
        $today = new \DateTimeImmutable('2026-06-15 09:00:00');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow($today);

        $facility = $this->createFacility('Kita Regenbogen', planningYear: 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: FacilityType::Kita,
            planningYear: 2026,
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $ownStaffId = StaffId::fromString('01950000-0000-7000-8000-000000000501');
        $otherStaffId = StaffId::fromString('01950000-0000-7000-8000-000000000502');

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $isoWeek = IsoWeek::fromDate($today);
        $updated = $snapshot
            ->withStaffMembers([
                new StaffMemberRecord(
                    id: $ownStaffId,
                    displayName: 'Mitarbeiter Eins',
                    personnelNumber: null,
                    areaId: $area->getId(),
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
                    displayName: 'Mitarbeiter Zwei',
                    personnelNumber: null,
                    areaId: $area->getId(),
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
                    kitaRoles: [
                        new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, '2026-06-20'),
                    ],
                ),
            ])
            ->withWeeks([
                (new WeekScheduleRecord(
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
                                        id: 'ev-own',
                                        templateId: null,
                                        code: 'EG',
                                        title: 'Elterngespraech',
                                        startHour: 10,
                                        startMinute: 0,
                                        endHour: 10,
                                        endMinute: 30,
                                        countsInGroupCoverage: false,
                                        targetAreaId: null,
                                        note: 'Raum 1',
                                        privateNote: 'Eigene Privatnotiz 123',
                                        enteredByEmployee: true,
                                    ),
                                ],
                            ),
                        ]),
                        new EmployeeWeekRecord($otherStaffId, [
                            1 => new DayEntryRecord(
                                dayOfWeek: 1,
                                block1: null,
                                block2: null,
                                dayNote: 'Krank mit Attest',
                                dayEvents: [
                                    new DayEventRecord(
                                        id: 'ev-foreign',
                                        templateId: null,
                                        code: 'EG',
                                        title: 'Fremdgespraech',
                                        startHour: 11,
                                        startMinute: 0,
                                        endHour: 11,
                                        endMinute: 30,
                                        countsInGroupCoverage: false,
                                        targetAreaId: null,
                                        note: null,
                                        privateNote: 'FREMDE_GEHEIME_NOTIZ',
                                        enteredByEmployee: false,
                                    ),
                                ],
                            ),
                        ]),
                    ],
                ))->markPublished(new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC'))),
            ]);
        $workspaceRepo->save($updated);

        $maUser = $this->createUser(
            email: 'ma-dash@example.test',
            displayName: 'Mitarbeiter Eins',
            plainPassword: 'Password123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $ownStaffId,
        );
        $otherUser = $this->createUser(
            email: 'ma-other@example.test',
            displayName: 'Mitarbeiter Zwei',
            plainPassword: 'Password123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $otherStaffId,
        );

        // Pending four-eyes time record confirmation for ownStaff
        $timeRecord = new TimeRecordEntity(
            id: '01950000-0000-7000-8000-000000000601',
            facilityId: $facility->getId(),
            staffId: $ownStaffId,
            workDate: new \DateTimeImmutable('2026-06-12'),
            now: $today,
        );
        $segments = [new TimeInterval(new \DateTimeImmutable('2026-06-12 08:00:00'), new \DateTimeImmutable('2026-06-12 15:00:00'))];
        $breaks = [new TimeInterval(new \DateTimeImmutable('2026-06-12 12:00:00'), new \DateTimeImmutable('2026-06-12 12:30:00'))];
        $calc = (new TrackedWorkTimeCalculator())->calculate(
            segments: $segments,
            breaks: $breaks,
            isMinor: false,
            breakMode: BreakCalculationMode::MinuteExact,
            breakGracePeriodMinutes: 0,
        );
        $timeRecord->applyRetroactiveEdit($segments, $breaks, $calc, $today);
        $this->entityManager->persist($timeRecord);

        // Incoming shift swap proposal awaiting ownStaff's consent
        $swap = new ShiftChangeProposalEntity(
            id: '01950000-0000-7000-8000-000000000701',
            facilityId: $facility->getId(),
            workDate: new \DateTimeImmutable('2026-06-17'),
            type: ShiftChangeProposalType::ShiftSwap,
            initialStatus: ShiftChangeProposalStatus::PendingPartner,
            initiatorStaffId: $otherStaffId,
            initiatorUserId: $otherUser->getId(),
            partnerStaffId: $ownStaffId,
            initiatorOriginalSummary: '08:00-15:00',
            initiatorProposedBlock1: new ShiftBlockRecord(7, 30, 14, 0),
            initiatorProposedBlock2: null,
            partnerOriginalSummary: '07:30-14:00',
            partnerProposedBlock1: new ShiftBlockRecord(8, 0, 15, 0),
            partnerProposedBlock2: null,
            reason: 'Arzttermin',
            coverageWarningSummary: null,
            createdAt: $today,
        );
        $this->entityManager->persist($swap);
        $this->entityManager->flush();

        $this->client->loginUser($maUser);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/dashboard');

        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();

        self::assertStringContainsString('07:30 - 14:00', $content);
        self::assertStringContainsString('Eigene Privatnotiz 123', $content);
        self::assertStringContainsString('1 Zeitkorrektur(en) warten auf deine Bestaetigung', $content);
        self::assertStringContainsString('1 Diensttausch-Anfrage(n) warten auf deine Zustimmung', $content);
        self::assertStringContainsString('Zum Hauptinhalt springen', $content);

        // Strictly ZERO management sections or foreign sensitive data
        self::assertStringNotContainsString('Leitungs- &amp; Planungs-Aktionszentrum', $content);
        self::assertStringNotContainsString('Schnellstart-Checkliste', $content);
        self::assertStringNotContainsString('Ersthelfer', $content);
        self::assertStringNotContainsString('FREMDE_GEHEIME_NOTIZ', $content);
        self::assertStringNotContainsString('Krank mit Attest', $content);
    }

    public function testLeitungDashboardDisplaysOnboardingChecklistAndLiveActionBadges(): void
    {
        $this->client->disableReboot();
        $today = new \DateTimeImmutable('2026-06-15 09:00:00');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow($today);

        $facility = $this->createFacility('Kita Neubau', planningYear: 2026);
        $leitung = $this->createUser(
            email: 'leitung-dash@example.test',
            displayName: 'Leitung Neubau',
            plainPassword: 'Password123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        // 1. Fresh facility shows guided onboarding checklist
        $this->client->loginUser($leitung);
        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();
        $freshContent = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Schnellstart-Checkliste fuer diese Einrichtung', $freshContent);
        self::assertStringContainsString('0 / 4 erledigt', $freshContent);

        // 2. Add staff with expiring Ersthelfer cert, pending absence request, and pending shift swap
        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000000551');
        $staffUser = $this->createUser(
            email: 'staff-dash@example.test',
            displayName: 'Fachkraft Test',
            plainPassword: 'Password123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $workspaceRepo->save($snapshot->withStaffMembers([
            new StaffMemberRecord(
                id: $staffId,
                displayName: 'Fachkraft Test',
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
                sortOrder: 1,
                isActive: true,
                kitaRoles: [
                    new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, '2026-07-10'),
                ],
            ),
        ]));

        $absenceRequest = new AbsenceRequestEntity(
            id: '01950000-0000-7000-8000-000000000801',
            facilityId: $facility->getId(),
            staffId: $staffId,
            requestedByUserId: $staffUser->getId(),
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-07-01'),
            endDate: new \DateTimeImmutable('2026-07-03'),
            createdAt: $today,
        );
        $this->entityManager->persist($absenceRequest);

        $proposal = new ShiftChangeProposalEntity(
            id: '01950000-0000-7000-8000-000000000802',
            facilityId: $facility->getId(),
            workDate: new \DateTimeImmutable('2026-06-18'),
            type: ShiftChangeProposalType::ShiftExtension,
            initialStatus: ShiftChangeProposalStatus::PendingApproval,
            initiatorStaffId: $staffId,
            initiatorUserId: $staffUser->getId(),
            partnerStaffId: null,
            initiatorOriginalSummary: '08:00-14:00',
            initiatorProposedBlock1: new ShiftBlockRecord(8, 0, 16, 0),
            initiatorProposedBlock2: null,
            partnerOriginalSummary: null,
            partnerProposedBlock1: null,
            partnerProposedBlock2: null,
            reason: 'Ausflug',
            coverageWarningSummary: null,
            createdAt: $today,
        );
        $this->entityManager->persist($proposal);
        $this->entityManager->flush();

        $this->client->request('GET', '/facilities/'.$facility->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();
        $liveContent = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('1 / 4 erledigt', $liveContent);
        self::assertStringContainsString('Offene Antraege', $liveContent);
        self::assertStringContainsString('1 offen', $liveContent);
        self::assertStringContainsString('Ersthelfer', $liveContent);
        self::assertStringContainsString('Laeuft ab: 10.07.2026', $liveContent);
    }

    public function testPlanerQuickStartOmitsForbiddenCtaLinks(): void
    {
        $this->client->disableReboot();
        $today = new \DateTimeImmutable('2026-06-15 09:00:00');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow($today);

        $facility = $this->createFacility('Kita Planer QuickStart', planningYear: 2026);
        $planer = $this->createUser(
            email: 'planer-quickstart@example.test',
            displayName: 'Planer QuickStart',
            plainPassword: 'PasswordPlaner123!',
            role: UserRole::Planer,
            facilityId: $facility->getId(),
        );

        $this->client->loginUser($planer);
        $crawler = $this->client->request('GET', '/facilities/'.$facility->getIdString().'/dashboard');
        self::assertResponseIsSuccessful();

        $quickStartLinks = $crawler->filter('.quickstart-list a[href]');
        self::assertCount(2, $quickStartLinks, 'Planer without FacilityManageSettings/StaffCreate should only see Automation + Schedule CTAs.');

        $hrefs = [];
        foreach ($quickStartLinks as $linkNode) {
            self::assertInstanceOf(\DOMElement::class, $linkNode);
            $href = $linkNode->getAttribute('href');
            $hrefs[] = $href;
            self::assertStringNotContainsString('/settings', $href);
            self::assertStringNotContainsString('/staff/new', $href);
        }

        // Every rendered Quick-Start CTA MUST be accessible (200/302, never 403!)
        foreach ($hrefs as $href) {
            $this->client->request('GET', $href);
            self::assertNotSame(403, $this->client->getResponse()->getStatusCode(), sprintf('Quick-Start CTA %s returned 403 for Planer.', $href));
        }
    }

    public function testCrossTenantDashboardAccessIsForbidden(): void
    {
        $facilityA = $this->createFacility('Kita Alpha');
        $facilityB = $this->createFacility('Kita Beta');

        $leitungA = $this->createUser(
            email: 'leitung-alpha@example.test',
            displayName: 'Leitung Alpha',
            plainPassword: 'Password123!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );

        $this->client->loginUser($leitungA);
        $this->client->request('GET', '/facilities/'.$facilityB->getIdString().'/dashboard');

        self::assertResponseStatusCodeSame(403);
    }

    public function testCustomErrorTemplatesRenderCleanlyWithoutUserOrInlineEventHandlers(): void
    {
        /** @var Environment $twig */
        $twig = static::getContainer()->get('twig');

        $html403 = $twig->render('bundles/TwigBundle/Exception/error403.html.twig', [
            'status_code' => 403,
            'status_text' => 'Forbidden',
        ]);
        self::assertStringContainsString('<!DOCTYPE html>', $html403);
        self::assertStringContainsString('Zugriff verweigert - 403', $html403);
        self::assertStringContainsString('href="/"', $html403);
        self::assertStringContainsString('href="/login"', $html403);
        self::assertStringNotContainsString('onclick=', $html403);
        self::assertStringNotContainsString('<script', $html403);

        $html404 = $twig->render('bundles/TwigBundle/Exception/error404.html.twig', [
            'status_code' => 404,
            'status_text' => 'Not Found',
        ]);
        self::assertStringContainsString('<!DOCTYPE html>', $html404);
        self::assertStringContainsString('Seite nicht gefunden - 404', $html404);
        self::assertStringContainsString('href="/"', $html404);
        self::assertStringContainsString('href="/login"', $html404);
        self::assertStringNotContainsString('onclick=', $html404);
        self::assertStringNotContainsString('<script', $html404);

        $html500 = $twig->render('bundles/TwigBundle/Exception/error.html.twig', [
            'status_code' => 500,
            'status_text' => 'Internal Server Error',
        ]);
        self::assertStringContainsString('<!DOCTYPE html>', $html500);
        self::assertStringContainsString('Ein unerwarteter Fehler ist aufgetreten - 500', $html500);
        self::assertStringContainsString('href="/"', $html500);
        self::assertStringContainsString('href="/login"', $html500);
        self::assertStringNotContainsString('onclick=', $html500);
        self::assertStringNotContainsString('<script', $html500);
    }
}
