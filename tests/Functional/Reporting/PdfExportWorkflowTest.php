<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reporting;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Reporting\Application\AreaSchedule\BuildAreaScheduleHandler;
use App\Reporting\Application\AreaSchedule\BuildAreaScheduleQuery;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final class PdfExportWorkflowTest extends DatabaseWebTestCase
{
    public function testAuthorizedLeitungDownloadsAllFourPdfReportsWithKitaCutoffCreditsAndWeekendWork(): void
    {
        $facility = $this->createFacility('Kita PDF Export', FacilityType::Kita, 2026);
        $facility->setAnnualSummaryCutoffOverride(new AnnualCutoffDate(7, 31));
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createAreaHandler */
        $createAreaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaEg = $createAreaHandler->handle(new CreateAreaCommand($facility->getId(), 'EG / Krippe'));

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Clara Mueller',
            shortName: 'Clara M.',
            personnelNumber: 'PDF-101',
            areaId: $areaEg->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            carryoverLeaveDays: 2.0,
            overtimeCarryoverMinutes: 60,
            azvDays: 2.0,
            regenerationDays: 1.0,
            isActive: true,
        ));

        $leitung = $this->createUser(
            email: 'leitung-pdf@example.test',
            displayName: 'Leitung PDF',
            plainPassword: 'PasswordPdf123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepository */
        $workspaceRepository = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepository->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        // KW 10 (2026-03-02 .. 2026-03-08): multi-block Monday + worked Saturday (12B) + employee note
        $week10 = new WeekScheduleRecord(
            weekNumber: 10,
            facilityDayNotices: [6 => 'Tag der offenen Tuer'],
            employeeRows: [
                new EmployeeWeekRecord($staff->id, [
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(7, 30, 12, 0),
                        block2: new ShiftBlockRecord(13, 0, 16, 0),
                        dayNote: 'MPA',
                        additionalBlocks: [new ShiftBlockRecord(17, 0, 18, 30)],
                        employeeTimesheetNote: 'Elternabend vorbereitet',
                    ),
                    2 => new DayEntryRecord(2, new ShiftBlockRecord(8, 0, 16, 30)),
                    6 => new DayEntryRecord(6, new ShiftBlockRecord(9, 0, 13, 0), dayNote: 'Samstagsfest'),
                ]),
            ],
        );

        $workspaceRepository->save($snapshot->withWeeks([$week10]));

        /** @var OvertimeCreditRepositoryInterface $creditRepository */
        $creditRepository = static::getContainer()->get(OvertimeCreditRepositoryInterface::class);
        $creditRepository->save(new OvertimeCreditRecord(
            id: 'credit-pdf-2026-03-05',
            facilityId: $facility->getIdString(),
            staffId: $staff->id->toString(),
            creditDate: '2026-03-05',
            minutes: 90,
            reasonPreset: 'MPA nachgearbeitet',
            reason: 'MPA nachgearbeitet fuer Entwicklungsgespraeche',
            grantedByUserId: $leitung->getId()->toString(),
            grantedByName: $leitung->getDisplayName(),
            grantedAt: new \DateTimeImmutable('2026-03-05 14:00:00', new \DateTimeZone('UTC')),
        ));

        $this->client->loginUser($leitung);

        // 1. HTML pages render PDF download buttons (timesheet unified to "Als PDF speichern" in 26C)
        $timesheetUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/3', $facility->getIdString(), $staff->id->toString());
        $this->client->request('GET', $timesheetUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Als PDF speichern');

        // 1b. Download Monthly Timesheet PDF (A4 Portrait)
        $this->client->request('GET', $timesheetUrl.'/pdf');
        $this->assertValidPdfDownloadResponse($this->client->getResponse(), 'zeiterfassung-2026-03');

        // 2. Area Schedule HTML + PDF with query filters (A4 Landscape)
        $areaUrl = sprintf('/facilities/%s/reports/areas/2026/10?area=%s&compact=1&weekend=1', $facility->getIdString(), $areaEg->getId()->toString());
        $this->client->request('GET', $areaUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Als PDF herunterladen');

        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/areas/2026/10/pdf?area=%s&compact=1&weekend=1', $facility->getIdString(), $areaEg->getId()->toString()),
        );
        $this->assertValidPdfDownloadResponse($this->client->getResponse(), 'bereichsplan-2026-kw10');

        // 3. Employee Period Schedule HTML + PDF (A4 Portrait)
        $periodUrl = sprintf('/facilities/%s/reports/employee-schedule/%s?from=2026-03-02&to=2026-03-08', $facility->getIdString(), $staff->id->toString());
        $this->client->request('GET', $periodUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Als PDF herunterladen');

        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/employee-schedule/%s/pdf?from=2026-03-02&to=2026-03-08', $facility->getIdString(), $staff->id->toString()),
        );
        $this->assertValidPdfDownloadResponse($this->client->getResponse(), 'einzelplan-2026-03-02');

        // 4. Annual Summary HTML + PDF with Kita-Jahr cutoff 31.07. (A4 Landscape)
        $annualUrl = sprintf('/facilities/%s/reports/annual/2026', $facility->getIdString());
        $this->client->request('GET', $annualUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Als PDF herunterladen');

        $this->client->request('GET', $annualUrl.'/pdf');
        $this->assertValidPdfDownloadResponse($this->client->getResponse(), 'jahreszusammenfassung-2025-2026');
    }

    public function testPdfRoutesEnforceAuthenticationRbacAndDsgvoColleagueMasking(): void
    {
        $facility = $this->createFacility('Kita PDF RBAC', FacilityType::Kita, 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: FacilityType::Kita,
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            employeesCanViewTeamSchedule: false,
        );
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createAreaHandler */
        $createAreaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $areaEg = $createAreaHandler->handle(new CreateAreaCommand($facility->getId(), 'EG / Elementar'));

        /** @var CreateStaffMemberHandler $createStaffHandler */
        $createStaffHandler = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffOwn = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Anna Eigen',
            shortName: 'Anna E.',
            areaId: $areaEg->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 38.5,
            annualLeaveDays: 30.0,
        ));
        $staffColleague = $createStaffHandler->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Berta Kollegin',
            shortName: 'Berta K.',
            areaId: $areaEg->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 38.5,
            annualLeaveDays: 30.0,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepository */
        $workspaceRepository = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepository->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        // KW 10: published week with colleague sickness (K, KK) and private event note
        $week10Published = (new WeekScheduleRecord(
            weekNumber: 10,
            facilityDayNotices: [],
            employeeRows: [
                new EmployeeWeekRecord($staffOwn->id, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0)),
                ]),
                new EmployeeWeekRecord($staffColleague->id, [
                    1 => new DayEntryRecord(1, dayNote: 'K'),
                    2 => new DayEntryRecord(2, dayNote: 'KK'),
                    3 => new DayEntryRecord(
                        dayOfWeek: 3,
                        block1: new ShiftBlockRecord(8, 0, 15, 0),
                        dayEvents: [new DayEventRecord(
                            id: 'evt-pdf-private-1',
                            templateId: null,
                            code: 'gespraech',
                            title: 'Gespraech',
                            startHour: 10,
                            startMinute: 0,
                            endHour: 11,
                            endMinute: 0,
                            privateNote: 'Vertrauliche Diagnose',
                        )],
                    ),
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-03-01 10:00:00', new \DateTimeZone('UTC')), 'leitung-user-id');

        // KW 11: unpublished draft week (must NEVER leak to Mitarbeiter!)
        $week11Draft = new WeekScheduleRecord(
            weekNumber: 11,
            facilityDayNotices: [],
            employeeRows: [
                new EmployeeWeekRecord($staffOwn->id, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(6, 15, 14, 45)),
                ]),
            ],
        );

        $workspaceRepository->save($snapshot->withWeeks([$week10Published, $week11Draft]));

        $timesheetOwnUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/3/pdf', $facility->getIdString(), $staffOwn->id->toString());
        $timesheetOtherUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/3/pdf', $facility->getIdString(), $staffColleague->id->toString());
        $periodOwnUrl = sprintf('/facilities/%s/reports/employee-schedule/%s/pdf?from=2026-03-02&to=2026-03-08', $facility->getIdString(), $staffOwn->id->toString());
        $periodOtherUrl = sprintf('/facilities/%s/reports/employee-schedule/%s/pdf?from=2026-03-02&to=2026-03-08', $facility->getIdString(), $staffColleague->id->toString());
        $areaWeek10Url = sprintf('/facilities/%s/reports/areas/2026/10/pdf', $facility->getIdString());
        $annualUrl = sprintf('/facilities/%s/reports/annual/2026/pdf', $facility->getIdString());

        // 1. Unauthenticated requests to all 4 PDF routes must redirect to /login
        foreach ([$timesheetOwnUrl, $periodOwnUrl, $areaWeek10Url, $annualUrl] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseRedirects('/login');
        }

        // 2. Log in as ROLE_MITARBEITER linked to $staffOwn
        $employee = $this->createUser(
            email: 'mitarbeiter-pdf@example.test',
            displayName: 'Anna Eigen',
            plainPassword: 'PasswordEmp123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffOwn->id,
        );
        $this->client->loginUser($employee);

        // Own timesheet & own period schedule -> 200 OK PDF
        $this->client->request('GET', $timesheetOwnUrl);
        $this->assertValidPdfDownloadResponse($this->client->getResponse(), 'zeiterfassung-2026-03');

        $this->client->request('GET', $periodOwnUrl);
        $this->assertValidPdfDownloadResponse($this->client->getResponse(), 'einzelplan-2026-03-02');

        // Colleague timesheet & colleague period schedule -> 403 Forbidden
        $this->client->request('GET', $timesheetOtherUrl);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $this->client->request('GET', $periodOtherUrl);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Annual summary -> 403 Forbidden
        $this->client->request('GET', $annualUrl);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Area schedule PDF while employeesCanViewTeamSchedule = false -> 403 Forbidden
        $this->client->request('GET', $areaWeek10Url);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 3. Enable employeesCanViewTeamSchedule = true -> 200 OK PDF + strict DSGVO masking
        $managedFacility = $this->entityManager->find($facility::class, $facility->getIdString());
        self::assertNotNull($managedFacility);
        $managedFacility->updateSettings(
            name: $managedFacility->getName(),
            type: FacilityType::Kita,
            planningYear: $managedFacility->getPlanningYear(),
            breakCalculationMode: $managedFacility->getBreakCalculationMode(),
            defaultViewDetailLevel: $managedFacility->getDefaultViewDetailLevel(),
            employeesCanViewTeamSchedule: true,
        );
        $this->entityManager->flush();

        $this->client->request('GET', $areaWeek10Url);
        $this->assertValidPdfDownloadResponse($this->client->getResponse(), 'bereichsplan-2026-kw10');

        // Verify the exact Twig HTML rendered for Dompdf never leaks colleague sickness, private notes, or unpublished drafts
        /** @var BuildAreaScheduleHandler $areaHandler */
        $areaHandler = static::getContainer()->get(BuildAreaScheduleHandler::class);
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);

        $publishedView = $areaHandler->handle(new BuildAreaScheduleQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 10,
            selectedAreaId: null,
            actor: $employee,
        ));
        $publishedHtml = $twig->render('reporting/pdf/area_schedule.html.twig', [
            'report' => $publishedView,
            'generatedAt' => '05.03.2026 12:00',
        ]);

        self::assertStringContainsString('Berta K.', $publishedHtml);
        self::assertStringContainsString('Abwesend', $publishedHtml);
        self::assertStringNotContainsString('Berta Kollegin', $publishedHtml);
        self::assertStringNotContainsString('Krank', $publishedHtml);
        self::assertStringNotContainsString('Kindkrank', $publishedHtml);
        self::assertStringNotContainsString('Vertrauliche Diagnose', $publishedHtml);

        $draftView = $areaHandler->handle(new BuildAreaScheduleQuery(
            facilityId: $facility->getId(),
            year: 2026,
            weekNumber: 11,
            selectedAreaId: null,
            actor: $employee,
        ));
        $draftHtml = $twig->render('reporting/pdf/area_schedule.html.twig', [
            'report' => $draftView,
            'generatedAt' => '05.03.2026 12:00',
        ]);

        self::assertStringContainsString('Fuer diese Woche wurde noch kein Dienstplan freigegeben.', $draftHtml);
        self::assertStringNotContainsString('06:15', $draftHtml);
        self::assertStringNotContainsString('14:45', $draftHtml);
    }

    private function assertValidPdfDownloadResponse(Response $response, string $expectedFilenamePrefix): void
    {
        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));

        $disposition = (string) $response->headers->get('Content-Disposition', '');
        self::assertStringContainsString('attachment', strtolower($disposition));
        self::assertStringContainsString($expectedFilenamePrefix, strtolower($disposition));
        self::assertStringContainsString('.pdf', strtolower($disposition));

        $cacheControl = strtolower((string) $response->headers->get('Cache-Control', ''));
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));

        $content = (string) $response->getContent();
        self::assertStringStartsWith('%PDF-1.', $content);
        self::assertGreaterThan(1000, strlen($content));
        self::assertStringContainsString('%%EOF', $content);
    }
}
