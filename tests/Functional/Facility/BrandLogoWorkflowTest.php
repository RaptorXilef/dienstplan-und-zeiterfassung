<?php

declare(strict_types=1);

namespace App\Tests\Functional\Facility;

use App\Contracts\Facility\BrandLogoPlacementOrder;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\IdleTimeoutSessionKeys;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Storage\BrandLogoStorageService;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfHandler;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfQuery;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Twig\Environment;

final class BrandLogoWorkflowTest extends DatabaseWebTestCase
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

        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        parent::tearDown();
    }

    public function testCarrierLogoUploadReplaceDeleteAndStrictRbac(): void
    {
        $carrierA = $this->createCarrier('Traeger Alpha');
        $carrierB = $this->createCarrier('Traeger Beta');
        $facilityA = $this->createFacility('Kita Alpha Eins', FacilityType::Kita, 2026, $carrierA->getId());

        $carrierUserA = $this->createUser(
            email: 'carrier-a-logo@example.test',
            displayName: 'Traeger A',
            plainPassword: 'Password12345!',
            role: UserRole::Carrier,
            carrierId: $carrierA->getId(),
            delegatedPermissions: [Permission::FacilityManageSettings],
        );
        $carrierUserB = $this->createUser(
            email: 'carrier-b-logo@example.test',
            displayName: 'Traeger B',
            plainPassword: 'Password12345!',
            role: UserRole::Carrier,
            carrierId: $carrierB->getId(),
        );
        $regionalLeadA = $this->createUser(
            email: 'reg-a-logo@example.test',
            displayName: 'Regional A',
            plainPassword: 'Password12345!',
            role: UserRole::RegionalLead,
            carrierId: $carrierA->getId(),
            regionalFacilityIds: [$facilityA->getId()],
        );
        $leitungA = $this->createUser(
            email: 'leitung-a-logo@example.test',
            displayName: 'Leitung A',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facilityA->getId(),
        );

        $brandingUrlA = sprintf('/carriers/%s/branding', $carrierA->getIdString());
        $logoUrlA = sprintf('/carriers/%s/logo', $carrierA->getIdString());

        // 1. Foreign carrier, regional lead, and leitung receive 403 on branding page & upload
        foreach ([$carrierUserB, $regionalLeadA, $leitungA] as $deniedUser) {
            $this->loginUserWithMfa($deniedUser);
            $this->client->request('GET', $brandingUrlA);
            self::assertResponseStatusCodeSame(403);

            $this->client->request('POST', $logoUrlA);
            self::assertResponseStatusCodeSame(403);
        }

        // 2. Own carrier gets 404 before upload; foreign carrier gets 403 (prevents enumeration)
        $this->loginUserWithMfa($carrierUserB);
        $this->client->request('GET', $logoUrlA);
        self::assertResponseStatusCodeSame(403);

        $this->loginUserWithMfa($carrierUserA);
        $this->client->request('GET', $logoUrlA);
        self::assertResponseStatusCodeSame(404);

        // 3. Own carrier uploads valid transparent PNG logo
        $crawler = $this->client->request('GET', $brandingUrlA);
        self::assertResponseIsSuccessful();
        $uploadToken = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $logoUrlA))->attr('value');

        $firstUpload = $this->createTempPngUpload(220, 110, 30, 58, 95);
        $this->client->request('POST', $logoUrlA, ['_token' => $uploadToken], ['logo' => $firstUpload]);
        self::assertResponseRedirects($brandingUrlA);

        /** @var BrandLogoStorageService $storage */
        $storage = static::getContainer()->get(BrandLogoStorageService::class);

        $reloadedCarrier = $this->reloadCarrier($carrierA->getId());
        self::assertNotNull($reloadedCarrier);
        self::assertTrue($reloadedCarrier->hasLogo());
        $firstFilename = $reloadedCarrier->getLogoFilename();
        self::assertNotNull($firstFilename);
        $firstStoredPath = $storage->resolvePath($firstFilename);
        self::assertNotNull($firstStoredPath);
        self::assertFileExists($firstStoredPath);

        // 4. Authenticated GET returns 200 image/png with security headers to own carrier & facility user
        $this->client->request('GET', $logoUrlA);
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertSame('image/png', $response->headers->get('Content-Type'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('inline', $response->headers->get('Content-Disposition'));
        $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('max-age=3600', $cacheControl);
        self::assertInstanceOf(BinaryFileResponse::class, $response);
        $servedBytes = (string) file_get_contents($response->getFile()->getPathname());
        self::assertStringStartsWith("\x89PNG\r\n\x1A\n", $servedBytes);

        // Own facility user (Leitung) can also view carrier logo
        $this->loginUserWithMfa($leitungA);
        $this->client->request('GET', $logoUrlA);
        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));

        // Foreign carrier is still strictly blocked (403)
        $this->loginUserWithMfa($carrierUserB);
        $this->client->request('GET', $logoUrlA);
        self::assertResponseStatusCodeSame(403);

        // 5. Replacement deletes previous file on disk (zero orphans)
        $this->loginUserWithMfa($carrierUserA);
        $crawler = $this->client->request('GET', $brandingUrlA);
        $uploadToken2 = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $logoUrlA))->attr('value');
        $secondUpload = $this->createTempPngUpload(300, 120, 47, 122, 90);
        $this->client->request('POST', $logoUrlA, ['_token' => $uploadToken2], ['logo' => $secondUpload]);
        self::assertResponseRedirects($brandingUrlA);

        $reloadedCarrier2 = $this->reloadCarrier($carrierA->getId());
        self::assertNotNull($reloadedCarrier2);
        $secondFilename = $reloadedCarrier2->getLogoFilename();
        self::assertNotNull($secondFilename);
        self::assertNotSame($firstFilename, $secondFilename);
        self::assertFileDoesNotExist($firstStoredPath);
        $secondStoredPath = $storage->resolvePath($secondFilename);
        self::assertNotNull($secondStoredPath);
        self::assertFileExists($secondStoredPath);

        // 6. Placement order toggle works for Carrier
        $placementUrl = sprintf('/carriers/%s/branding/placement', $carrierA->getIdString());
        $crawler = $this->client->request('GET', $brandingUrlA);
        $placementToken = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $placementUrl))->attr('value');
        $this->client->request('POST', $placementUrl, [
            '_token' => $placementToken,
            'logo_placement_order' => BrandLogoPlacementOrder::FacilityLeft->value,
        ]);
        self::assertResponseRedirects($brandingUrlA);

        $reloadedCarrier3 = $this->reloadCarrier($carrierA->getId());
        self::assertSame(BrandLogoPlacementOrder::FacilityLeft, $reloadedCarrier3?->getLogoPlacementOrder());

        // 7. Delete removes file on disk and clears DB columns
        $deleteUrl = sprintf('/carriers/%s/logo/delete', $carrierA->getIdString());
        $crawler = $this->client->request('GET', $brandingUrlA);
        $deleteToken = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $deleteUrl))->attr('value');
        $this->client->request('POST', $deleteUrl, ['_token' => $deleteToken]);
        self::assertResponseRedirects($brandingUrlA);

        $reloadedCarrier4 = $this->reloadCarrier($carrierA->getId());
        self::assertFalse($reloadedCarrier4?->hasLogo());
        self::assertFileDoesNotExist($secondStoredPath);
    }

    public function testFacilityLogoRbacTenantIsolationAndKioskFirewall(): void
    {
        $carrierA = $this->createCarrier('Traeger Nord');
        $carrierB = $this->createCarrier('Traeger Sued');
        $facilityA = $this->createFacility('Kita Nord Eins', FacilityType::Kita, 2026, $carrierA->getId());
        $facilityA2 = $this->createFacility('Kita Nord Zwei', FacilityType::Kita, 2026, $carrierA->getId());
        $facilityB = $this->createFacility('Kita Sued Eins', FacilityType::Kita, 2026, $carrierB->getId());

        $leitungA = $this->createUser('leitung-fac-a@example.test', 'Leitung A', 'Password12345!', UserRole::Leitung, facilityId: $facilityA->getId());
        $assignedRegional = $this->createUser('reg-assigned@example.test', 'Regional Assigned', 'Password12345!', UserRole::RegionalLead, carrierId: $carrierA->getId(), regionalFacilityIds: [$facilityA->getId()]);
        $unassignedRegional = $this->createUser('reg-unassigned@example.test', 'Regional Unassigned', 'Password12345!', UserRole::RegionalLead, carrierId: $carrierA->getId(), regionalFacilityIds: [$facilityA2->getId()]);
        $planerA = $this->createUser('planer-fac-a@example.test', 'Planer A', 'Password12345!', UserRole::Planer, facilityId: $facilityA->getId());
        $mitarbeiterA = $this->createUser('ma-fac-a@example.test', 'Mitarbeiter A', 'Password12345!', UserRole::Mitarbeiter, facilityId: $facilityA->getId());
        $foreignCarrier = $this->createUser('foreign-carrier@example.test', 'Carrier B', 'Password12345!', UserRole::Carrier, carrierId: $carrierB->getId());
        $foreignLeitung = $this->createUser('foreign-leitung@example.test', 'Leitung B', 'Password12345!', UserRole::Leitung, facilityId: $facilityB->getId());

        $facilityLogoUrl = sprintf('/facilities/%s/logo', $facilityA->getIdString());
        $facilitySettingsUrl = sprintf('/facilities/%s/settings', $facilityA->getIdString());

        // 1. Denied roles receive 403 on upload & delete
        foreach ([$planerA, $mitarbeiterA, $unassignedRegional, $foreignCarrier, $foreignLeitung] as $deniedUser) {
            $this->loginUserWithMfa($deniedUser);
            $this->client->request('POST', $facilityLogoUrl);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('POST', $facilityLogoUrl.'/delete');
            self::assertResponseStatusCodeSame(403);
        }

        // 2. Facility settings page NEVER contains a placement order override input
        $this->loginUserWithMfa($leitungA);
        $settingsCrawler = $this->client->request('GET', $facilitySettingsUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $settingsCrawler->filter('input[name="logo_placement_order"], select[name="logo_placement_order"]'));

        // 3. Leitung uploads facility logo
        $uploadToken = (string) $settingsCrawler->filter(sprintf('form[action="%s"] input[name="_token"]', $facilityLogoUrl))->attr('value');
        $this->client->request('POST', $facilityLogoUrl, ['_token' => $uploadToken], ['logo' => $this->createTempPngUpload(180, 90, 20, 80, 120)]);
        self::assertResponseRedirects($facilitySettingsUrl.'#tab-logo');

        // 4. Own facility employee can GET facility logo (200 image/png), foreign users get 403
        $this->loginUserWithMfa($mitarbeiterA);
        $this->client->request('GET', $facilityLogoUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('image/png', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));

        foreach ([$unassignedRegional, $foreignCarrier, $foreignLeitung] as $foreignUser) {
            $this->loginUserWithMfa($foreignUser);
            $this->client->request('GET', $facilityLogoUrl);
            self::assertResponseStatusCodeSame(403);
        }

        // 5. Kiosk PIN session is strictly blocked (403) on both carrier & facility logo routes
        $this->loginUserWithMfa($mitarbeiterA);
        $this->client->request('GET', $facilityLogoUrl);
        self::assertResponseIsSuccessful();
        $session = $this->client->getRequest()->getSession();
        $session->set(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID, $facilityA->getIdString());
        $session->set(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT, time() + 600);
        $session->save();

        $this->client->request('GET', $facilityLogoUrl);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', sprintf('/carriers/%s/logo', $carrierA->getIdString()));
        self::assertResponseStatusCodeSame(403);

        // Clear kiosk session flag for subsequent requests
        $session->remove(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
        $session->save();

        // 6. Assigned RegionalLead can replace and delete facility logo
        $this->loginUserWithMfa($assignedRegional);
        $regCrawler = $this->client->request('GET', $facilitySettingsUrl);
        self::assertResponseIsSuccessful();
        $deleteToken = (string) $regCrawler->filter(sprintf('form[action="%s/delete"] input[name="_token"]', $facilityLogoUrl))->attr('value');
        $this->client->request('POST', $facilityLogoUrl.'/delete', ['_token' => $deleteToken]);
        self::assertResponseRedirects($facilitySettingsUrl.'#tab-logo');

        /** @var FacilityRepositoryInterface $facilityRepo */
        $facilityRepo = static::getContainer()->get(FacilityRepositoryInterface::class);
        $this->entityManager->clear();
        $reloadedFacility = $facilityRepo->findById($facilityA->getId());
        self::assertFalse($reloadedFacility?->hasLogo());
    }

    public function testWebPrintAndDompdfRenderingAcrossAllLogoStatesAndPlacementOrders(): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-01-14 09:00:00', new \DateTimeZone('UTC')));

        $carrier = $this->createCarrier('Verbund Logo Test');
        $facility = $this->createFacility('Kita Logo Test', FacilityType::Kita, 2026, $carrier->getId());

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $area = $createArea->handle(new CreateAreaCommand($facility->getId(), 'Krippe', 1));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staff = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facility->getId(),
            displayName: 'Mara Muster',
            areaId: $area->getId(),
            weeklyHours: 40.0,
        ));

        $admin = $this->createUser(
            email: 'admin-logo-pdf@example.test',
            displayName: 'Admin Logo PDF',
            plainPassword: 'Password12345!',
            role: UserRole::Admin,
        );

        $this->loginUserWithMfa($admin);

        $scheduleUrl = sprintf('/facilities/%s/schedule/2026/3', $facility->getIdString());
        $simpleScheduleUrl = $scheduleUrl.'?view=simple';
        $normalPdfUrl = sprintf('/facilities/%s/reports/weekly-schedule/2026/3/pdf?mode=normal', $facility->getIdString());
        $simplePdfUrl = sprintf('/facilities/%s/reports/weekly-schedule/2026/3/pdf?mode=simple', $facility->getIdString());
        $timesheetPdfUrl = sprintf('/facilities/%s/reports/timesheet/%s/2026/1/pdf', $facility->getIdString(), $staff->id->toString());

        // --- State 1: Zero logos ---
        $crawler = $this->client->request('GET', $simpleScheduleUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-brand-logo-bar]'));
        $this->assertValidPdfResponse($normalPdfUrl);
        $this->assertValidPdfResponse($simplePdfUrl);
        $this->assertValidPdfResponse($timesheetPdfUrl);

        // --- State 2: Carrier logo only (default carrier_left -> left slot) ---
        $this->uploadCarrierLogoViaHttp($carrier->getIdString());
        $crawler = $this->client->request('GET', $simpleScheduleUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-simple-schedule-sheet] .brand-logo-bar--single-left[data-brand-logo-bar="single"]'));
        self::assertSame(
            'carrier',
            $crawler->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="left"]')->attr('data-brand-logo-kind'),
        );
        self::assertCount(0, $crawler->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="right"]'));
        $pdfHtmlCarrierOnlyLeft = $this->renderWeeklyPdfHtml($facility->getId(), $admin);
        self::assertStringContainsString('data-pdf-logo-slot="left" data-pdf-logo-kind="carrier"', $pdfHtmlCarrierOnlyLeft);
        self::assertStringNotContainsString('data-pdf-logo-slot="right"', $pdfHtmlCarrierOnlyLeft);
        $this->assertValidPdfResponse($normalPdfUrl);
        $this->assertValidPdfResponse($simplePdfUrl);
        $this->assertValidPdfResponse($timesheetPdfUrl);

        // --- State 2b: Carrier logo only with facility_left -> right slot ---
        $this->setCarrierPlacementViaHttp($carrier->getIdString(), BrandLogoPlacementOrder::FacilityLeft);
        $crawlerCarrierRight = $this->client->request('GET', $simpleScheduleUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawlerCarrierRight->filter('[data-simple-schedule-sheet] .brand-logo-bar--single-right[data-brand-logo-bar="single"]'));
        self::assertCount(0, $crawlerCarrierRight->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="left"]'));
        self::assertSame(
            'carrier',
            $crawlerCarrierRight->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="right"]')->attr('data-brand-logo-kind'),
        );
        $pdfHtmlCarrierOnlyRight = $this->renderWeeklyPdfHtml($facility->getId(), $admin);
        self::assertStringNotContainsString('data-pdf-logo-slot="left"', $pdfHtmlCarrierOnlyRight);
        self::assertStringContainsString('data-pdf-logo-slot="right" data-pdf-logo-kind="carrier"', $pdfHtmlCarrierOnlyRight);
        $this->assertValidPdfResponse($normalPdfUrl);
        $this->assertValidPdfResponse($simplePdfUrl);
        $this->assertValidPdfResponse($timesheetPdfUrl);

        // Reset back to default carrier_left for State 3
        $this->setCarrierPlacementViaHttp($carrier->getIdString(), BrandLogoPlacementOrder::CarrierLeft);

        // --- State 3: Both Carrier & Facility logos (default: carrier_left) ---
        $this->uploadFacilityLogoViaHttp($facility->getIdString());

        // Standard schedule view (includes print header) & simple schedule view
        $stdCrawler = $this->client->request('GET', $scheduleUrl);
        self::assertResponseIsSuccessful();
        $stdHtml = (string) $this->client->getResponse()->getContent();
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $stdHtml);
        self::assertCount(1, $stdCrawler->filter('[data-schedule-print-header] [data-brand-logo-bar="dual"]'));
        self::assertSame(
            'carrier',
            $stdCrawler->filter('[data-schedule-print-header] [data-brand-logo-slot="left"]')->attr('data-brand-logo-kind'),
        );
        self::assertSame(
            'facility',
            $stdCrawler->filter('[data-schedule-print-header] [data-brand-logo-slot="right"]')->attr('data-brand-logo-kind'),
        );

        $simpleCrawler = $this->client->request('GET', $simpleScheduleUrl);
        self::assertResponseIsSuccessful();
        self::assertSame(
            'carrier',
            $simpleCrawler->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="left"]')->attr('data-brand-logo-kind'),
        );
        self::assertSame(
            'facility',
            $simpleCrawler->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="right"]')->attr('data-brand-logo-kind'),
        );

        $this->assertValidPdfResponse($normalPdfUrl);
        $this->assertValidPdfResponse($simplePdfUrl);
        $this->assertValidPdfResponse($timesheetPdfUrl);

        // Verify PDF HTML contains inline data:image/png;base64 URIs in carrier_left order
        $pdfHtmlCarrierLeft = $this->renderWeeklyPdfHtml($facility->getId(), $admin);
        self::assertStringContainsString('data:image/png;base64,', $pdfHtmlCarrierLeft);
        self::assertStringContainsString('data-pdf-logo-slot="left" data-pdf-logo-kind="carrier"', $pdfHtmlCarrierLeft);
        self::assertStringContainsString('data-pdf-logo-slot="right" data-pdf-logo-kind="facility"', $pdfHtmlCarrierLeft);

        // --- State 4: Both logos reversed (facility_left) ---
        $this->setCarrierPlacementViaHttp($carrier->getIdString(), BrandLogoPlacementOrder::FacilityLeft);

        $simpleCrawlerReversed = $this->client->request('GET', $simpleScheduleUrl);
        self::assertResponseIsSuccessful();
        self::assertSame(
            'facility',
            $simpleCrawlerReversed->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="left"]')->attr('data-brand-logo-kind'),
        );
        self::assertSame(
            'carrier',
            $simpleCrawlerReversed->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="right"]')->attr('data-brand-logo-kind'),
        );

        $this->assertValidPdfResponse($normalPdfUrl);
        $this->assertValidPdfResponse($simplePdfUrl);
        $this->assertValidPdfResponse($timesheetPdfUrl);

        $pdfHtmlFacilityLeft = $this->renderWeeklyPdfHtml($facility->getId(), $admin);
        self::assertStringContainsString('data-pdf-logo-slot="left" data-pdf-logo-kind="facility"', $pdfHtmlFacilityLeft);
        self::assertStringContainsString('data-pdf-logo-slot="right" data-pdf-logo-kind="carrier"', $pdfHtmlFacilityLeft);

        // --- State 5: Facility logo only (carrier deleted while placement is facility_left -> left slot) ---
        $brandingUrl = sprintf('/carriers/%s/branding', $carrier->getIdString());
        $brandingCrawler = $this->client->request('GET', $brandingUrl);
        $deleteToken = (string) $brandingCrawler->filter(sprintf('form[action="/carriers/%s/logo/delete"] input[name="_token"]', $carrier->getIdString()))->attr('value');
        $this->client->request('POST', sprintf('/carriers/%s/logo/delete', $carrier->getIdString()), ['_token' => $deleteToken]);
        self::assertResponseRedirects($brandingUrl);

        $simpleCrawlerFacOnlyLeft = $this->client->request('GET', $simpleScheduleUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $simpleCrawlerFacOnlyLeft->filter('[data-simple-schedule-sheet] .brand-logo-bar--single-left[data-brand-logo-bar="single"]'));
        self::assertSame(
            'facility',
            $simpleCrawlerFacOnlyLeft->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="left"]')->attr('data-brand-logo-kind'),
        );
        self::assertCount(0, $simpleCrawlerFacOnlyLeft->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="right"]'));
        $pdfHtmlFacOnlyLeft = $this->renderWeeklyPdfHtml($facility->getId(), $admin);
        self::assertStringContainsString('data-pdf-logo-slot="left" data-pdf-logo-kind="facility"', $pdfHtmlFacOnlyLeft);
        self::assertStringNotContainsString('data-pdf-logo-slot="right"', $pdfHtmlFacOnlyLeft);
        $this->assertValidPdfResponse($normalPdfUrl);
        $this->assertValidPdfResponse($timesheetPdfUrl);

        // --- State 5b: Facility logo only with carrier_left -> right slot ---
        $this->setCarrierPlacementViaHttp($carrier->getIdString(), BrandLogoPlacementOrder::CarrierLeft);

        $simpleCrawlerFacOnlyRight = $this->client->request('GET', $simpleScheduleUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $simpleCrawlerFacOnlyRight->filter('[data-simple-schedule-sheet] .brand-logo-bar--single-right[data-brand-logo-bar="single"]'));
        self::assertCount(0, $simpleCrawlerFacOnlyRight->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="left"]'));
        self::assertSame(
            'facility',
            $simpleCrawlerFacOnlyRight->filter('[data-simple-schedule-sheet] [data-brand-logo-slot="right"]')->attr('data-brand-logo-kind'),
        );
        $pdfHtmlFacOnlyRight = $this->renderWeeklyPdfHtml($facility->getId(), $admin);
        self::assertStringNotContainsString('data-pdf-logo-slot="left"', $pdfHtmlFacOnlyRight);
        self::assertStringContainsString('data-pdf-logo-slot="right" data-pdf-logo-kind="facility"', $pdfHtmlFacOnlyRight);
        $this->assertValidPdfResponse($normalPdfUrl);
        $this->assertValidPdfResponse($timesheetPdfUrl);
    }

    private function uploadCarrierLogoViaHttp(string $carrierId): void
    {
        $brandingUrl = sprintf('/carriers/%s/branding', $carrierId);
        $logoUrl = sprintf('/carriers/%s/logo', $carrierId);
        $crawler = $this->client->request('GET', $brandingUrl);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $logoUrl))->attr('value');

        $this->client->request('POST', $logoUrl, ['_token' => $token], ['logo' => $this->createTempPngUpload(200, 100, 43, 91, 132)]);
        self::assertResponseRedirects($brandingUrl);
    }

    private function uploadFacilityLogoViaHttp(string $facilityId): void
    {
        $settingsUrl = sprintf('/facilities/%s/settings', $facilityId);
        $logoUrl = sprintf('/facilities/%s/logo', $facilityId);
        $crawler = $this->client->request('GET', $settingsUrl);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $logoUrl))->attr('value');

        $this->client->request('POST', $logoUrl, ['_token' => $token], ['logo' => $this->createTempPngUpload(160, 80, 47, 122, 90)]);
        self::assertResponseRedirects($settingsUrl.'#tab-logo');
    }

    private function setCarrierPlacementViaHttp(string $carrierId, BrandLogoPlacementOrder $order): void
    {
        $brandingUrl = sprintf('/carriers/%s/branding', $carrierId);
        $placementUrl = sprintf('/carriers/%s/branding/placement', $carrierId);
        $crawler = $this->client->request('GET', $brandingUrl);
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter(sprintf('form[action="%s"] input[name="_token"]', $placementUrl))->attr('value');

        $this->client->request('POST', $placementUrl, [
            '_token' => $token,
            'logo_placement_order' => $order->value,
        ]);
        self::assertResponseRedirects($brandingUrl);
    }

    private function assertValidPdfResponse(string $url): void
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringStartsWith('%PDF-', $content);
        self::assertGreaterThan(500, strlen($content));
    }

    private function renderWeeklyPdfHtml(FacilityId $facilityId, AuthenticatedActorInterface $actor): string
    {
        /** @var BuildWeeklySchedulePdfHandler $handler */
        $handler = static::getContainer()->get(BuildWeeklySchedulePdfHandler::class);
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);

        $report = $handler->handle(new BuildWeeklySchedulePdfQuery(
            facilityId: $facilityId,
            year: 2026,
            weekNumber: 3,
            actor: $actor,
            requestedDetailLevel: 3,
        ));

        return $twig->render('reporting/pdf/weekly_schedule_normal.html.twig', [
            'report' => $report,
            'generatedAt' => '14.01.2026 09:00',
        ]);
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     * @param int<0, 255> $r
     * @param int<0, 255> $g
     * @param int<0, 255> $b
     */
    private function createTempPngUpload(int $width, int $height, int $r, int $g, int $b): UploadedFile
    {
        $img = imagecreatetruecolor($width, $height);
        self::assertInstanceOf(\GdImage::class, $img);
        imagealphablending($img, false);
        imagesavealpha($img, true);

        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        self::assertIsInt($transparent);
        imagefilledrectangle($img, 0, 0, $width, $height, $transparent);

        $fill = imagecolorallocatealpha($img, $r, $g, $b, 0);
        self::assertIsInt($fill);
        imagefilledrectangle($img, 10, 10, $width - 10, $height - 10, $fill);

        $path = tempnam(sys_get_temp_dir(), 'dpz_logo_test_');
        self::assertIsString($path);
        $pngPath = $path.'.png';
        @unlink($path);
        imagepng($img, $pngPath, 6);
        $this->tempFiles[] = $pngPath;

        return new UploadedFile($pngPath, 'brand-logo.png', 'image/png', null, true);
    }

    private function reloadCarrier(CarrierId $carrierId): ?CarrierEntity
    {
        /** @var CarrierRepositoryInterface $carrierRepo */
        $carrierRepo = static::getContainer()->get(CarrierRepositoryInterface::class);

        return $carrierRepo->findById($carrierId);
    }
}
