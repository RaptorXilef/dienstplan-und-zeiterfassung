<?php

declare(strict_types=1);

namespace App\Tests\Functional\ShiftPlanning;

use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityAreaEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Infrastructure\Persistence\Entity\PermissionGroupEntity;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfHandler;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfQuery;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use Twig\Environment;

final class ScheduleSimpleViewAndPdfExportTest extends DatabaseWebTestCase
{
    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testSimpleWebViewNeutralizesAllAbsencesAndOmitsPlanningMetricsForManagement(): void
    {
        $this->setClockToJan2026();
        $fixture = $this->createRichScheduleFixture();

        $this->client->loginUser($fixture['leitung']);

        // Standard view has view switcher + PDF links in Weitere Aktionen
        $standardCrawler = $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/2026/2', $fixture['facilityId']),
        );
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-schedule-view-simple-link]');
        self::assertSelectorExists('[data-schedule-pdf-normal-link]');
        self::assertSelectorExists('[data-schedule-pdf-simple-link]');

        // Navigate to Schlicht (Aushang) view
        $simpleUrl = (string) $standardCrawler->filter('[data-schedule-view-simple-link]')->attr('href');
        self::assertStringContainsString('view=simple', $simpleUrl);

        $simpleCrawler = $this->client->request('GET', $simpleUrl);
        self::assertResponseIsSuccessful();

        self::assertSelectorExists('[data-simple-schedule-view]');
        self::assertSelectorNotExists('[data-schedule-matrix]');
        self::assertSelectorExists('button[data-print-trigger]');
        self::assertSelectorExists('[data-simple-pdf-link]');
        self::assertSelectorExists('[data-normal-pdf-link]');

        $html = (string) $this->client->getResponse()->getContent();
        // CSP compliance: zero inline style= or on*= handlers
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html);

        $sheetText = $simpleCrawler->filter('[data-simple-schedule-sheet]')->text();
        // Included: weekdays, areas, names, working times, neutral Abwesend
        self::assertStringContainsString('Krippe EG', $sheetText);
        self::assertStringContainsString('Elementar OG', $sheetText);
        self::assertStringContainsString('Anna Leitung', $sheetText);
        self::assertStringContainsString('Berta Erzieherin', $sheetText);
        self::assertStringContainsString('Carl Springer', $sheetText);
        self::assertStringContainsString('07:30 - 15:30', $sheetText);
        self::assertStringContainsString('08:00 - 12:00', $sheetText);
        self::assertStringContainsString('13:00 - 16:30', $sheetText);
        self::assertStringContainsString('Abwesend', $sheetText);

        // Strictly omitted: ALL absence reasons, custom codes, private notes, metrics, balances, notices
        foreach ([
            'Urlaub',
            'Krank',
            'KO',
            'KA',
            'Fortbildung',
            'AZV',
            'RT',
            'KONZ',
            'Konzeptionstag',
            'SOND',
            'Sonderurlaub',
            'Geheimer Hinweis',
            'Pause',
            'Netto',
            'Soll',
            'Saldo',
            '+12:30',
            'Einrichtungs-Info',
            'Schliesstag Intern',
        ] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $sheetText,
                sprintf('Simple view sheet must never leak "%s".', $forbidden),
            );
        }

        // Week navigation preserves view=simple & area filter
        $filteredCrawler = $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/2026/2?view=simple&area=%s', $fixture['facilityId'], $fixture['area1Id']),
        );
        self::assertResponseIsSuccessful();
        $filteredHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('view=simple', $filteredHtml);
        self::assertStringContainsString('area='.$fixture['area1Id'], $filteredHtml);
        $filteredSheet = $filteredCrawler->filter('[data-simple-schedule-sheet]')->text();
        self::assertStringContainsString('Krippe EG', $filteredSheet);
        self::assertStringNotContainsString('Carl Springer', $filteredSheet);
    }

    public function testSimpleWebViewRespectsEmployeeTeamPrivacyAndBlocksEmployeePdfExport(): void
    {
        $this->setClockToJan2026();
        $fixture = $this->createRichScheduleFixture(employeesCanViewTeamSchedule: false);

        $this->client->loginUser($fixture['employee']);

        // 1. Unpublished draft week (KW 3) -> shows ONLY unpublished notice even in view=simple
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/2026/3?view=simple', $fixture['facilityId']),
        );
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-unpublished-week-notice]');
        self::assertSelectorNotExists('[data-simple-schedule-sheet]');

        // 2. Published week (KW 2) with team schedule DISABLED -> own row ONLY, zero colleagues, zero PDF links
        $crawlerOff = $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/2026/2?view=simple', $fixture['facilityId']),
        );
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-simple-pdf-link]');
        self::assertSelectorNotExists('[data-normal-pdf-link]');
        self::assertCount(1, $crawlerOff->filter('[data-simple-employee-row]'));
        $sheetOffText = $crawlerOff->filter('[data-simple-schedule-sheet]')->text();
        self::assertStringContainsString('Berta Erzieherin', $sheetOffText);
        self::assertStringNotContainsString('Anna Leitung', $sheetOffText);
        self::assertStringNotContainsString('Carl Springer', $sheetOffText);

        // 3. Employee gets 403 on PDF export endpoint (both simple & normal)
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/2/pdf?mode=simple', $fixture['facilityId']),
        );
        self::assertResponseStatusCodeSame(403);

        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/2/pdf?mode=normal', $fixture['facilityId']),
        );
        self::assertResponseStatusCodeSame(403);

        // 4. Enable employeesCanViewTeamSchedule -> sees team in simple mode with shortName and neutral Abwesend
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $managedFacility = $facilityRepo->findById($fixture['facility']->getId());
        self::assertNotNull($managedFacility);
        $managedFacility->updateSettings(
            name: $managedFacility->getName(),
            type: $managedFacility->getType(),
            planningYear: 2026,
            breakCalculationMode: $managedFacility->getBreakCalculationMode(),
            defaultViewDetailLevel: $managedFacility->getDefaultViewDetailLevel(),
            employeesCanViewTeamSchedule: true,
        );
        $facilityRepo->save($managedFacility);

        $crawlerOn = $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/2026/2?view=simple', $fixture['facilityId']),
        );
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-simple-pdf-link]');
        self::assertSelectorNotExists('[data-normal-pdf-link]');
        $sheetOnText = $crawlerOn->filter('[data-simple-schedule-sheet]')->text();
        self::assertStringContainsString('Berta Erzieherin', $sheetOnText);
        // Colleague Carl has shortName "CS" -> publicScheduleName() used
        self::assertStringContainsString('CS', $sheetOnText);
        self::assertStringNotContainsString('Carl Springer', $sheetOnText);
        self::assertStringContainsString('Abwesend', $sheetOnText);
        self::assertStringNotContainsString('Urlaub', $sheetOnText);
        self::assertStringNotContainsString('Krank', $sheetOnText);
        self::assertStringNotContainsString('Geheimer Hinweis', $sheetOnText);
    }

    public function testWeeklySchedulePdfExportsNormalAndSimpleWithStrictHeadersAndZeroLeakage(): void
    {
        $this->setClockToJan2026();
        $fixture = $this->createRichScheduleFixture();

        $this->client->loginUser($fixture['leitung']);

        // 1. Simple (Aushang) PDF download
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/2/pdf?mode=simple', $fixture['facilityId']),
        );
        self::assertResponseIsSuccessful();
        $simpleResponse = $this->client->getResponse();
        self::assertSame('application/pdf', $simpleResponse->headers->get('Content-Type'));
        self::assertSame('nosniff', $simpleResponse->headers->get('X-Content-Type-Options'));
        $simpleCacheControl = (string) $simpleResponse->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $simpleCacheControl);
        self::assertStringContainsString('private', $simpleCacheControl);
        self::assertStringContainsString(
            'dienstplan-kw02-2026-aushang.pdf',
            (string) $simpleResponse->headers->get('Content-Disposition'),
        );
        self::assertStringStartsWith('%PDF-', (string) $simpleResponse->getContent());

        // 2. Normal PDF download
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/2/pdf?mode=normal&detail=6', $fixture['facilityId']),
        );
        self::assertResponseIsSuccessful();
        $normalResponse = $this->client->getResponse();
        self::assertSame('application/pdf', $normalResponse->headers->get('Content-Type'));
        self::assertSame('nosniff', $normalResponse->headers->get('X-Content-Type-Options'));
        $normalCacheControl = (string) $normalResponse->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $normalCacheControl);
        self::assertStringContainsString('private', $normalCacheControl);
        self::assertStringContainsString(
            'dienstplan-kw02-2026-normal.pdf',
            (string) $normalResponse->headers->get('Content-Disposition'),
        );
        self::assertStringStartsWith('%PDF-', (string) $normalResponse->getContent());

        // 3. Direct template render check on mode=simple HTML fed into Dompdf -> strict zero leakage
        /** @var BuildWeeklySchedulePdfHandler $pdfHandler */
        $pdfHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);

        $simpleView = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $fixture['facility']->getId(),
            year: 2026,
            weekNumber: 2,
            actor: $fixture['leitung'],
            mode: BuildWeeklySchedulePdfQuery::MODE_SIMPLE,
        ));
        $simpleHtml = $twig->render('reporting/pdf/weekly_schedule_simple.html.twig', [
            'report' => $simpleView,
            'generatedAt' => '06.01.2026 09:00',
        ]);

        self::assertStringContainsString('07:30 - 15:30', $simpleHtml);
        self::assertStringContainsString('08:00 - 12:00', $simpleHtml);
        self::assertStringContainsString('13:00 - 16:30', $simpleHtml);
        self::assertStringContainsString('Abwesend', $simpleHtml);
        foreach ([
            'Urlaub',
            'Krank',
            'KO',
            'KA',
            'Fortbildung',
            'AZV',
            'RT',
            'KONZ',
            'SOND',
            'Geheimer Hinweis',
            'Pause',
            'Netto',
            'Saldo',
            'Soll',
            'Schliesstag Intern',
        ] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $simpleHtml,
                sprintf('Simple PDF HTML must never contain "%s".', $forbidden),
            );
        }

        // 4. Direct template render check on mode=normal HTML -> includes notes & metrics
        $normalView = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $fixture['facility']->getId(),
            year: 2026,
            weekNumber: 2,
            actor: $fixture['leitung'],
            mode: BuildWeeklySchedulePdfQuery::MODE_NORMAL,
            requestedDetailLevel: 6,
        ));
        $normalHtml = $twig->render('reporting/pdf/weekly_schedule_normal.html.twig', [
            'report' => $normalView,
            'generatedAt' => '06.01.2026 09:00',
        ]);

        self::assertStringContainsString('07:30 - 15:30', $normalHtml);
        self::assertStringContainsString('Urlaub', $normalHtml);
        self::assertStringContainsString('Ist / Soll', $normalHtml);
        self::assertStringContainsString('Saldo', $normalHtml);
    }

    public function testPlannerAreaScopingDetailCapAndCrossTenantRbac(): void
    {
        $this->setClockToJan2026();
        $fixture = $this->createRichScheduleFixture();

        // Restricted planner with access ONLY to area1 (Krippe EG)
        $planer = $this->createUser(
            email: 'planer-scoped-17d2@example.test',
            displayName: 'Paula Planerin',
            plainPassword: 'PasswordPlaner123!',
            role: UserRole::Planer,
            facilityId: $fixture['facility']->getId(),
            allowedAreaIds: [$fixture['area1']->getId()],
        );
        $this->client->loginUser($planer);

        // 1. Simple web view shows ONLY area1, never area2 staff
        $crawler = $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/2026/2?view=simple', $fixture['facilityId']),
        );
        self::assertResponseIsSuccessful();
        $sheetText = $crawler->filter('[data-simple-schedule-sheet]')->text();
        self::assertStringContainsString('Krippe EG', $sheetText);
        self::assertStringContainsString('Berta Erzieherin', $sheetText);
        self::assertStringNotContainsString('Elementar OG', $sheetText);
        self::assertStringNotContainsString('Carl Springer', $sheetText);

        // 2. Foreign area query in view=simple -> 403
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/2026/2?view=simple&area=%s', $fixture['facilityId'], $fixture['area2Id']),
        );
        self::assertResponseStatusCodeSame(403);

        // 3. Foreign area query in PDF endpoint -> 403
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/2/pdf?mode=simple&area=%s', $fixture['facilityId'], $fixture['area2Id']),
        );
        self::assertResponseStatusCodeSame(403);

        // 4. Planner PDF normal mode caps detail=6 down to 3 (no Saldo / Konten / Zaehler) and scopes to area1
        /** @var BuildWeeklySchedulePdfHandler $pdfHandler */
        $pdfHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        $planerPdfView = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $fixture['facility']->getId(),
            year: 2026,
            weekNumber: 2,
            actor: $planer,
            mode: BuildWeeklySchedulePdfQuery::MODE_NORMAL,
            requestedDetailLevel: 6,
        ));
        self::assertSame(3, $planerPdfView->detailLevel);
        self::assertFalse($planerPdfView->hasSensitiveAccess);
        self::assertCount(1, $planerPdfView->areaGroups);
        self::assertSame('Krippe EG', $planerPdfView->areaGroups[0]->areaName);
        foreach ($planerPdfView->areaGroups[0]->rows as $row) {
            self::assertNull($row->overtimeBalanceFormatted);
            self::assertNull($row->remainingLeaveDays);
            self::assertNull($row->counterK);
        }

        // 5. Cross-tenant Leitung from Facility B gets 403 on Facility A PDF
        $otherFacility = $this->createFacility('Kita Fremd', FacilityType::Kita, 2026);
        $otherLeitung = $this->createUser(
            email: 'leitung-fremd-17d2@example.test',
            displayName: 'Fremde Leitung',
            plainPassword: 'PasswordFremd123!',
            role: UserRole::Leitung,
            facilityId: $otherFacility->getId(),
        );
        $this->client->loginUser($otherLeitung);

        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/2/pdf?mode=simple', $fixture['facilityId']),
        );
        self::assertResponseStatusCodeSame(403);
    }

    public function testPersonalHomeManagerSeesPdfButtonAndCannotBypassIntoDraftWeeklySchedulePdf(): void
    {
        $this->setClockToJan2026();
        $carrier = $this->createCarrier('Traeger Personal Home PDF');
        $homeFacility = $this->createFacility('Kita Heimat PDF', FacilityType::Kita, 2026, $carrier->getId());
        $managedFacility = $this->createFacility('Kita Leitung PDF', FacilityType::Kita, 2026, $carrier->getId());

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $homeArea = $createArea->handle(new CreateAreaCommand($homeFacility->getId(), 'Heimatgruppe'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $homeStaff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $homeFacility->getId(),
            displayName: 'Lina Heimatleitung',
            areaId: $homeArea->getId(),
            isMinor: false,
            weeklyWorkDays: 5,
            weeklyHours: 38.5,
            annualLeaveDays: 30.0,
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($homeFacility->getId(), 2026);
        self::assertNotNull($snapshot);

        // KW 2: published with 08:00-15:00, then edited in unpublished draft to 09:30-17:30 + secret note
        $week2Published = (new WeekScheduleRecord(
            weekNumber: 2,
            employeeRows: [
                new EmployeeWeekRecord($homeStaff->id, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 15, 0), dayNote: 'Publiziert'),
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-01-04 10:00:00', new \DateTimeZone('UTC')));

        $week2Modified = $week2Published->withDraftContent([], [
            new EmployeeWeekRecord($homeStaff->id, [
                1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 30, 17, 30), dayNote: 'GEHEIMER_ENTWURF_M1'),
            ]),
        ]);

        // KW 3: completely unpublished draft
        $week3DraftOnly = new WeekScheduleRecord(
            weekNumber: 3,
            employeeRows: [
                new EmployeeWeekRecord($homeStaff->id, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(7, 0, 14, 0), dayNote: 'UNVEROEFFENTLICHT_KW3'),
                ]),
            ],
        );

        $workspaceRepo->save($snapshot->withWeeks([$week2Modified, $week3DraftOnly]));

        // Leitung of managedFacility whose linked personal staff record lives in homeFacility (same carrier)
        $personalHomeLeitung = $this->createUser(
            email: 'leitung-home-pdf@example.test',
            displayName: 'Lina Heimatleitung',
            plainPassword: 'PasswordHomePdf123!',
            role: UserRole::Leitung,
            facilityId: $managedFacility->getId(),
            linkedStaffId: $homeStaff->id,
        );
        $this->client->loginUser($personalHomeLeitung);

        // L3: Personal home schedule view renders "Als PDF speichern" with explicit source=published
        $crawler = $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/2026/2?view=personal', $homeFacility->getIdString()),
        );
        self::assertResponseIsSuccessful();
        $pdfLink = $crawler->filter('[data-schedule-pdf-save-link]');
        self::assertCount(1, $pdfLink);
        self::assertStringContainsString('Als PDF speichern', $pdfLink->text());
        $pdfHref = (string) $pdfLink->attr('href');
        self::assertStringContainsString('view=personal', $pdfHref);
        self::assertStringContainsString('source=published', $pdfHref);

        // Published personal PDF succeeds (200 OK)
        $this->client->request('GET', $pdfHref);
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

        // M1: Attempting ?view=personal&source=draft MUST force SOURCE_PUBLISHED and NEVER leak draft shift/note
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/2/pdf?view=personal&source=draft', $homeFacility->getIdString()),
        );
        self::assertResponseIsSuccessful();

        /** @var BuildWeeklySchedulePdfHandler $pdfHandler */
        $pdfHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);
        $forcedPublishedView = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $homeFacility->getId(),
            year: 2026,
            weekNumber: 2,
            actor: $personalHomeLeitung,
            mode: BuildWeeklySchedulePdfQuery::MODE_NORMAL,
            source: BuildWeeklySchedulePdfQuery::SOURCE_DRAFT,
            personalOnly: true,
            targetStaffId: $homeStaff->id,
        ));
        self::assertSame(BuildWeeklySchedulePdfQuery::SOURCE_PUBLISHED, $forcedPublishedView->source);
        $renderedHtml = $twig->render('reporting/pdf/weekly_schedule_normal.html.twig', [
            'report' => $forcedPublishedView,
            'generatedAt' => '06.01.2026 09:00',
        ]);
        self::assertStringContainsString('08:00', $renderedHtml);
        self::assertStringContainsString('15:00', $renderedHtml);
        self::assertStringNotContainsString('09:30', $renderedHtml);
        self::assertStringNotContainsString('17:30', $renderedHtml);
        self::assertStringNotContainsString('GEHEIMER_ENTWURF_M1', $renderedHtml);

        // M1: Unpublished KW 3 with ?view=personal&source=draft MUST NOT return draft (404 because no published version)
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/3/pdf?view=personal&source=draft', $homeFacility->getIdString()),
        );
        self::assertResponseStatusCodeSame(404);

        // M1: Custom restricted Planer without ScheduleEdit and without ScheduleViewSensitive is also blocked from draft PDF
        $restrictedGroup = new PermissionGroupEntity(
            id: '01950000-0000-7000-8000-00000000c111',
            code: 'planer_public_only_m1',
            name: 'Nur Planansicht',
            description: null,
            targetRole: UserRole::Planer,
            permissions: [Permission::FacilityView, Permission::ScheduleViewPublic],
        );
        $this->entityManager->persist($restrictedGroup);
        $this->entityManager->flush();

        $restrictedPlaner = $this->createUser(
            email: 'planer-restricted-pdf@example.test',
            displayName: 'Eingeschraenkter Planer',
            plainPassword: 'PasswordPlanerRest1!',
            role: UserRole::Planer,
            facilityId: $homeFacility->getId(),
            permissionGroupId: $restrictedGroup->getId(),
        );
        /** @var ReportingAccessPolicy $accessPolicy */
        $accessPolicy = static::getContainer()->get(ReportingAccessPolicy::class);
        self::assertFalse($accessPolicy->canViewDraftWeeklySchedulePdf($personalHomeLeitung, $homeFacility->getId(), $carrier->getId()));
        self::assertFalse($accessPolicy->canViewDraftWeeklySchedulePdf($restrictedPlaner, $homeFacility->getId(), $carrier->getId()));
    }

    public function testReleaseOverviewShowsPdfLinksForReleasedWeeksAndExportsFrozenPublishedSnapshot(): void
    {
        $this->setClockToJan2026();
        $fixture = $this->createRichScheduleFixture();

        // Add modified-after-publish week (KW 4): published with 08:00 - 16:00, then draft edited to 09:30 - 17:30
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($fixture['facility']->getId(), 2026);
        self::assertNotNull($snapshot);

        $publishedWeek4 = (new WeekScheduleRecord(
            weekNumber: 4,
            employeeRows: [
                new EmployeeWeekRecord($fixture['staff2']->id, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(8, 0, 16, 0)),
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-01-05 08:00:00', new \DateTimeZone('UTC')));

        $modifiedWeek4 = $publishedWeek4->withDraftContent(
            facilityDayNotices: [],
            employeeRows: [
                new EmployeeWeekRecord($fixture['staff2']->id, [
                    1 => new DayEntryRecord(1, new ShiftBlockRecord(9, 30, 17, 30)),
                ]),
            ],
        );

        $weeks = $snapshot->weeks;
        $weeks[] = $modifiedWeek4;
        $workspaceRepo->save($snapshot->withWeeks($weeks));

        $this->client->loginUser($fixture['leitung']);

        $crawler = $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/releases?year=2026', $fixture['facilityId']),
        );
        self::assertResponseIsSuccessful();

        // KW 2 (published): has BOTH PDF (Normal) and PDF (Aushang) links
        $kw2Card = $crawler->filter('[data-week-key="2026-W02"]');
        self::assertCount(1, $kw2Card);
        self::assertCount(1, $kw2Card->filter('[data-release-pdf-normal]'));
        self::assertCount(1, $kw2Card->filter('[data-release-pdf-simple]'));

        $kw2NormalHref = (string) $kw2Card->filter('[data-release-pdf-normal]')->attr('href');
        $kw2SimpleHref = (string) $kw2Card->filter('[data-release-pdf-simple]')->attr('href');
        self::assertStringContainsString('mode=normal', $kw2NormalHref);
        self::assertStringContainsString('source=published', $kw2NormalHref);
        self::assertStringContainsString('mode=simple', $kw2SimpleHref);
        self::assertStringContainsString('source=published', $kw2SimpleHref);

        // KW 4 (modified_after_publish): also shows BOTH PDF links (exporting frozen published snapshot!)
        $kw4Card = $crawler->filter('[data-week-key="2026-W04"]');
        self::assertCount(1, $kw4Card);
        self::assertCount(1, $kw4Card->filter('[data-release-pdf-normal]'));
        self::assertCount(1, $kw4Card->filter('[data-release-pdf-simple]'));

        // KW 3 (draft, never published): MUST NOT show PDF action links
        $kw3Card = $crawler->filter('[data-week-key="2026-W03"]');
        self::assertCount(1, $kw3Card);
        self::assertCount(0, $kw3Card->filter('[data-release-pdf-actions]'));

        // Clicking both PDF links on KW 2 returns 200 OK valid PDFs
        $this->client->request('GET', $kw2NormalHref);
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', $kw2SimpleHref);
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        // Verify KW 4 source=published exports frozen snapshot (08:00 - 16:00), NEVER draft (09:30 - 17:30)
        /** @var BuildWeeklySchedulePdfHandler $pdfHandler */
        $pdfHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        $kw4PublishedView = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $fixture['facility']->getId(),
            year: 2026,
            weekNumber: 4,
            actor: $fixture['leitung'],
            mode: BuildWeeklySchedulePdfQuery::MODE_SIMPLE,
            source: BuildWeeklySchedulePdfQuery::SOURCE_PUBLISHED,
        ));
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);
        $kw4Html = $twig->render('reporting/pdf/weekly_schedule_simple.html.twig', [
            'report' => $kw4PublishedView,
            'generatedAt' => '06.01.2026 09:00',
        ]);
        self::assertStringContainsString('08:00 - 16:00', $kw4Html);
        self::assertStringNotContainsString('09:30 - 17:30', $kw4Html);

        // Requesting source=published on unpublished draft KW 3 returns 404
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/3/pdf?mode=simple&source=published', $fixture['facilityId']),
        );
        self::assertResponseStatusCodeSame(404);
    }

    public function testEmployeePersonalAndMaskedTeamWeeklySchedulePdfWithRbacAndKioskFirewall(): void
    {
        $this->setClockToJan2026();
        $fixture = $this->createRichScheduleFixture(employeesCanViewTeamSchedule: false);

        // 1. ROLE_MITARBEITER with employeesCanViewTeamSchedule = false
        $this->client->loginUser($fixture['employee']);

        $empCrawler = $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/2026/2', $fixture['facilityId']),
        );
        self::assertResponseIsSuccessful();

        // Unified side-by-side Drucken + Als PDF speichern + landscape print stylesheet
        self::assertSelectorExists('button[data-print-trigger]');
        self::assertSelectorTextContains('button[data-print-trigger]', 'Drucken');
        self::assertSelectorExists('a[data-schedule-pdf-save-link]');
        self::assertSelectorTextContains('a[data-schedule-pdf-save-link]', 'Als PDF speichern');
        self::assertSelectorExists('link[href*="print-landscape"]');

        $personalPdfHref = (string) $empCrawler->filter('a[data-schedule-pdf-save-link]')->attr('href');
        self::assertStringContainsString('view=personal', $personalPdfHref);
        self::assertStringContainsString('staff='.$fixture['staff2']->id->toString(), $personalPdfHref);

        // Own personal PDF -> 200 OK valid A4 landscape PDF
        $this->client->request('GET', $personalPdfHref);
        self::assertResponseIsSuccessful();
        $personalResp = $this->client->getResponse();
        self::assertSame('application/pdf', $personalResp->headers->get('Content-Type'));
        self::assertSame('nosniff', $personalResp->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('no-store', (string) $personalResp->headers->get('Cache-Control'));
        self::assertStringStartsWith('%PDF-', (string) $personalResp->getContent());

        // Verify Dompdf HTML contains ONLY own row + general facility notice, NEVER colleagues or sensitive codes
        /** @var BuildWeeklySchedulePdfHandler $pdfHandler */
        $pdfHandler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);

        $personalView = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $fixture['facility']->getId(),
            year: 2026,
            weekNumber: 2,
            actor: $fixture['employee'],
            mode: BuildWeeklySchedulePdfQuery::MODE_NORMAL,
            source: BuildWeeklySchedulePdfQuery::SOURCE_DRAFT, // must be forced to published!
            personalOnly: true,
            targetStaffId: $fixture['staff2']->id,
        ));
        self::assertTrue($personalView->personalOnly);
        self::assertSame(BuildWeeklySchedulePdfQuery::SOURCE_PUBLISHED, $personalView->source);
        self::assertCount(1, $personalView->areaGroups);
        self::assertCount(1, $personalView->areaGroups[0]->rows);
        self::assertSame($fixture['staff2']->id->toString(), $personalView->areaGroups[0]->rows[0]->staffId);

        $personalHtml = $twig->render('reporting/pdf/weekly_schedule_normal.html.twig', [
            'report' => $personalView,
            'generatedAt' => '06.01.2026 09:00',
        ]);
        self::assertStringContainsString('Berta Erzieherin', $personalHtml);
        self::assertStringContainsString('08:00 - 12:00', $personalHtml);
        self::assertStringContainsString('13:00 - 16:30', $personalHtml);
        self::assertStringContainsString('Schliesstag Intern', $personalHtml);
        foreach (['Anna Leitung', 'Carl Springer', '07:30 - 15:30', 'Krank', 'SOND', 'Geheimer Hinweis'] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $personalHtml,
                sprintf('Personal employee PDF must never leak colleague data "%s".', $forbidden),
            );
        }

        // Foreign staff ID in personal PDF -> 403 Forbidden
        $this->client->request(
            'GET',
            sprintf(
                '/facilities/%s/reports/weekly-schedule/2026/2/pdf?view=personal&staff=%s',
                $fixture['facilityId'],
                $fixture['staff1']->id->toString(),
            ),
        );
        self::assertResponseStatusCodeSame(403);

        // Unpermitted team PDF while employeesCanViewTeamSchedule = false -> 403 Forbidden
        $this->client->request(
            'GET',
            sprintf('/facilities/%s/reports/weekly-schedule/2026/2/pdf?mode=normal', $fixture['facilityId']),
        );
        self::assertResponseStatusCodeSame(403);

        // Unpublished draft week (KW 3) -> 404 (never leaks draft shifts to ROLE_MITARBEITER even if source=draft requested)
        $this->client->request(
            'GET',
            sprintf(
                '/facilities/%s/reports/weekly-schedule/2026/3/pdf?view=personal&staff=%s&source=draft',
                $fixture['facilityId'],
                $fixture['staff2']->id->toString(),
            ),
        );
        self::assertResponseStatusCodeSame(404);

        // 2. Enable employeesCanViewTeamSchedule = true -> masked team PDF 200 OK
        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $managedFacility = $facilityRepo->findById($fixture['facility']->getId());
        self::assertNotNull($managedFacility);
        $managedFacility->updateSettings(
            name: $managedFacility->getName(),
            type: $managedFacility->getType(),
            planningYear: 2026,
            breakCalculationMode: $managedFacility->getBreakCalculationMode(),
            defaultViewDetailLevel: $managedFacility->getDefaultViewDetailLevel(),
            employeesCanViewTeamSchedule: true,
        );
        $facilityRepo->save($managedFacility);

        $teamEmpCrawler = $this->client->request(
            'GET',
            sprintf('/facilities/%s/schedule/2026/2', $fixture['facilityId']),
        );
        self::assertResponseIsSuccessful();
        $teamPdfHref = (string) $teamEmpCrawler->filter('a[data-schedule-pdf-save-link]')->attr('href');
        self::assertStringContainsString('mode=normal', $teamPdfHref);

        $this->client->request('GET', $teamPdfHref);
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        // Verify masked team PDF HTML: colleagues use shortName, sensitive absence codes & private notes masked!
        $maskedTeamView = $pdfHandler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $fixture['facility']->getId(),
            year: 2026,
            weekNumber: 2,
            actor: $fixture['employee'],
            mode: BuildWeeklySchedulePdfQuery::MODE_NORMAL,
        ));
        self::assertSame(1, $maskedTeamView->detailLevel);
        $maskedTeamHtml = $twig->render('reporting/pdf/weekly_schedule_normal.html.twig', [
            'report' => $maskedTeamView,
            'generatedAt' => '06.01.2026 09:00',
        ]);
        self::assertStringContainsString('Berta Erzieherin', $maskedTeamHtml);
        self::assertStringContainsString('AL', $maskedTeamHtml);
        self::assertStringContainsString('CS', $maskedTeamHtml);
        self::assertStringContainsString('Abwesend', $maskedTeamHtml);
        foreach (['Anna Leitung', 'Carl Springer', 'Krank', 'SOND', 'Geheimer Hinweis', 'Ist / Soll', 'Saldo'] as $forbidden) {
            self::assertStringNotContainsString(
                $forbidden,
                $maskedTeamHtml,
                sprintf('Masked employee team PDF must never leak "%s".', $forbidden),
            );
        }

        // 3. Planer area scoping on personal PDF (allowed area1 -> 200, foreign area2 -> 403)
        $planer = $this->createUser(
            email: 'planer-personal-pdf@example.test',
            displayName: 'Paula Planer Personal',
            plainPassword: 'PasswordPlaner123!',
            role: UserRole::Planer,
            facilityId: $fixture['facility']->getId(),
            allowedAreaIds: [$fixture['area1']->getId()],
        );
        $this->client->loginUser($planer);

        $this->client->request(
            'GET',
            sprintf(
                '/facilities/%s/reports/weekly-schedule/2026/2/pdf?view=personal&staff=%s',
                $fixture['facilityId'],
                $fixture['staff2']->id->toString(),
            ),
        );
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));

        $this->client->request(
            'GET',
            sprintf(
                '/facilities/%s/reports/weekly-schedule/2026/2/pdf?view=personal&staff=%s',
                $fixture['facilityId'],
                $fixture['staff3']->id->toString(),
            ),
        );
        self::assertResponseStatusCodeSame(403);

        // 4. Kiosk Hard Firewall blocks weekly schedule PDF download with 403
        $this->client->loginUser($fixture['employee']);
        $this->client->request('GET', sprintf('/facilities/%s/schedule/2026/2', $fixture['facilityId']));
        $session = $this->client->getRequest()->getSession();
        $session->set(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID, $fixture['facilityId']);
        $session->save();

        $this->client->request(
            'GET',
            sprintf(
                '/facilities/%s/reports/weekly-schedule/2026/2/pdf?view=personal&staff=%s',
                $fixture['facilityId'],
                $fixture['staff2']->id->toString(),
            ),
        );
        self::assertResponseStatusCodeSame(403);
    }

    private function setClockToJan2026(): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-01-06 09:00:00', new \DateTimeZone('Europe/Berlin')));
    }

    /**
     * @return array{
     *     facility: FacilityEntity,
     *     facilityId: string,
     *     area1: FacilityAreaEntity,
     *     area1Id: string,
     *     area2: FacilityAreaEntity,
     *     area2Id: string,
     *     staff1: StaffMemberRecord,
     *     staff2: StaffMemberRecord,
     *     staff3: StaffMemberRecord,
     *     leitung: UserEntity,
     *     employee: UserEntity,
     * }
     */
    private function createRichScheduleFixture(bool $employeesCanViewTeamSchedule = true): array
    {
        $facility = $this->createFacility('Kita Aushang Test', FacilityType::Kita, 2026);
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: 2026,
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: 3,
            employeesCanViewTeamSchedule: $employeesCanViewTeamSchedule,
        );
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area1 = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe EG'));
        $area2 = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Elementar OG'));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff1 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Anna Leitung',
            areaId: $area1->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 40.0,
            annualLeaveDays: 30.0,
            overtimeCarryoverMinutes: 750,
            shortName: 'AL',
        ));
        $staff2 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Berta Erzieherin',
            areaId: $area1->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 38.5,
            annualLeaveDays: 28.0,
            azvDays: 2.0,
            regenerationDays: 2.0,
            shortName: 'BE',
        ));
        $staff3 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Carl Springer',
            areaId: $area2->getId(),
            weeklyWorkDays: 5,
            weeklyHours: 35.0,
            annualLeaveDays: 26.0,
            shortName: 'CS',
        ));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $snapshot = $workspaceRepo->load($facility->getId(), 2026);
        self::assertNotNull($snapshot);

        $customCodes = [
            new ScheduleCodeDefinition(
                id: 'code-konz',
                code: 'KONZ',
                fullName: 'Konzeptionstag',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                isSensitive: false,
            ),
            new ScheduleCodeDefinition(
                id: 'code-sond',
                code: 'SOND',
                fullName: 'Sonderurlaub',
                effect: ScheduleCodeEffect::PaidNeutralDay,
                counter: ScheduleCodeCounter::None,
                isSensitive: true,
            ),
        ];

        $week2 = (new WeekScheduleRecord(
            weekNumber: 2,
            facilityDayNotices: [
                1 => 'Schliesstag Intern',
            ],
            employeeRows: [
                new EmployeeWeekRecord($staff1->id, [
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(7, 30, 15, 30),
                        dayNote: 'MPA',
                        dayEvents: [
                            new DayEventRecord(
                                id: 'evt-1',
                                templateId: null,
                                code: 'TERM',
                                title: 'Elterngespraech',
                                startHour: 10,
                                startMinute: 0,
                                endHour: 11,
                                endMinute: 0,
                                note: 'Geheimer Hinweis',
                            ),
                        ],
                    ),
                    2 => new DayEntryRecord(2, dayNote: 'Urlaub'),
                    3 => new DayEntryRecord(3, dayNote: 'Krank'),
                    4 => new DayEntryRecord(4, dayNote: 'KO'),
                    5 => new DayEntryRecord(5, dayNote: 'KA'),
                ]),
                new EmployeeWeekRecord($staff2->id, [
                    1 => new DayEntryRecord(
                        dayOfWeek: 1,
                        block1: new ShiftBlockRecord(8, 0, 12, 0),
                        block2: new ShiftBlockRecord(13, 0, 16, 30),
                        dayNote: 'DB',
                    ),
                    2 => new DayEntryRecord(2, dayNote: 'Fortbildung'),
                    3 => new DayEntryRecord(3, dayNote: 'AZV'),
                    4 => new DayEntryRecord(4, dayNote: 'RT'),
                    5 => new DayEntryRecord(5, dayNote: 'KONZ'),
                ]),
                new EmployeeWeekRecord($staff3->id, [
                    1 => new DayEntryRecord(1, dayNote: 'SOND'),
                    2 => new DayEntryRecord(2, dayNote: 'Geheimer Hinweis'),
                    3 => new DayEntryRecord(3, block1: new ShiftBlockRecord(9, 0, 17, 0)),
                ]),
            ],
        ))->markPublished(new \DateTimeImmutable('2026-01-04 10:00:00', new \DateTimeZone('UTC')));

        // KW 3: unpublished draft
        $week3Draft = new WeekScheduleRecord(
            weekNumber: 3,
            employeeRows: [
                new EmployeeWeekRecord($staff2->id, [
                    1 => new DayEntryRecord(1, block1: new ShiftBlockRecord(8, 30, 16, 30)),
                ]),
            ],
        );

        $workspaceRepo->save(
            $snapshot
                ->withScheduleCodeTemplates($customCodes)
                ->withWeeks([$week2, $week3Draft]),
        );

        $leitung = $this->createUser(
            email: 'leitung-17d2@example.test',
            displayName: 'Anna Leitung',
            plainPassword: 'PasswordLeitung123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
            linkedStaffId: $staff1->id,
        );

        $employee = $this->createUser(
            email: 'ma-17d2@example.test',
            displayName: 'Berta Erzieherin',
            plainPassword: 'PasswordMa123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staff2->id,
        );

        return [
            'facility' => $facility,
            'facilityId' => $facility->getIdString(),
            'area1' => $area1,
            'area1Id' => $area1->getIdString(),
            'area2' => $area2,
            'area2Id' => $area2->getIdString(),
            'staff1' => $staff1,
            'staff2' => $staff2,
            'staff3' => $staff3,
            'leitung' => $leitung,
            'employee' => $employee,
        ];
    }
}
