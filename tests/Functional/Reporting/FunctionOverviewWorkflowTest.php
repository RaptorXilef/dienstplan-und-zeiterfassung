<?php

declare(strict_types=1);

namespace App\Tests\Functional\Reporting;

use App\Contracts\Facility\BrandLogoPlacementOrder;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\IdleTimeoutSessionKeys;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\KitaRoleAssignmentRecord;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Identity\Infrastructure\Storage\AvatarStorageService;
use App\Reporting\Application\FunctionOverview\BuildFunctionOverviewHandler;
use App\Reporting\Application\FunctionOverview\BuildFunctionOverviewQuery;
use App\Reporting\Application\FunctionOverview\FunctionOverviewScope;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberCommand;
use App\StaffManagement\Application\CreateStaffMember\CreateStaffMemberHandler;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableClock;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Twig\Environment;

final class FunctionOverviewWorkflowTest extends DatabaseWebTestCase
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

    public function testFacilityLevelFilterPhotosPdfCspAndStrictRbac(): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-15 09:00:00', new \DateTimeZone('UTC')));

        $carrierA = $this->createCarrier('Traeger Alpha Funktion');
        $carrierB = $this->createCarrier('Traeger Beta Funktion');

        $facilityA = $this->createFacility('Kita Alpha Eins', FacilityType::Kita, 2026, $carrierA->getId());
        $facilityA->addCustomKitaRole('Sprachfachkraft');
        $facilityB = $this->createFacility('Kita Beta Eins', FacilityType::Kita, 2026, $carrierB->getId());
        $this->entityManager->flush();

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaKrippe = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Krippe', 1));
        $areaElementar = $createArea->handle(new CreateAreaCommand($facilityA->getId(), 'Elementar', 2));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);

        $staffActiveWithAvatar = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Clara Ersthelferin',
            areaId: $areaKrippe->getId(),
            weeklyHours: 39.0,
            personnelNumber: 'SECRET-PNR-001',
            birthDate: '1988-03-21',
            kitaRoles: [
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, '2026-06-01'),
                KitaRoleAssignmentRecord::custom('sprachfachkraft', 'Sprachfachkraft', '2026-07-05'),
            ],
            remoteWorkAllowed: true,
            isKeyHolder: true,
        ));

        $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Berta Brandschutz',
            areaId: $areaElementar->getId(),
            weeklyHours: 35.0,
            kitaRoles: [
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer, '2027-01-15'),
                new KitaRoleAssignmentRecord(KitaAdditionalRole::Brandschutzhelfer),
            ],
        ));

        $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Inaktive Kraft',
            areaId: $areaKrippe->getId(),
            weeklyHours: 30.0,
            isActive: false,
            kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer)],
        ));

        $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facilityA->getId(),
            displayName: 'Ausgetretene Kraft',
            areaId: $areaKrippe->getId(),
            weeklyHours: 30.0,
            exitDate: '2026-05-31',
            kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer)],
        ));

        // Linked user with real avatar file for Clara
        $claraUser = $this->createUser(
            email: 'clara-secret-email@example.test',
            displayName: 'Clara Ersthelferin',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facilityA->getId(),
            linkedStaffId: $staffActiveWithAvatar->id,
        );
        /** @var AvatarStorageService $avatarStorage */
        $avatarStorage = static::getContainer()->get(AvatarStorageService::class);
        $avatarFilename = $avatarStorage->store($claraUser->getId(), $this->createTempPngUpload(200, 200, 34, 96, 140));
        $claraUser->setAvatarFilename($avatarFilename);
        $this->entityManager->flush();

        $leitungA = $this->createUser('leitung-fn-a@example.test', 'Leitung A', 'Password12345!', UserRole::Leitung, facilityId: $facilityA->getId());
        $planerScoped = $this->createUser(
            'planer-fn-scoped@example.test',
            'Planer Krippe',
            'Password12345!',
            UserRole::Planer,
            facilityId: $facilityA->getId(),
            allowedAreaIds: [$areaKrippe->getId()],
        );
        $leitungB = $this->createUser('leitung-fn-b@example.test', 'Leitung B', 'Password12345!', UserRole::Leitung, facilityId: $facilityB->getId());
        $carrierUserB = $this->createUser('carrier-fn-b@example.test', 'Carrier B', 'Password12345!', UserRole::Carrier, carrierId: $carrierB->getId());

        $webUrl = sprintf('/facilities/%s/functions', $facilityA->getIdString());
        $pdfUrl = sprintf('/facilities/%s/reports/functions/pdf', $facilityA->getIdString());

        // 1. Denied roles receive 403 on Facility Web & PDF routes
        foreach ([$claraUser, $leitungB, $carrierUserB] as $deniedUser) {
            $this->loginUserWithMfa($deniedUser);
            $this->client->request('GET', $webUrl);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('GET', $pdfUrl);
            self::assertResponseStatusCodeSame(403);
        }

        // Mitarbeiter also sees ZERO sidebar link to Funktionsuebersicht
        $this->loginUserWithMfa($claraUser);
        $maDash = $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facilityA->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertCount(0, $maDash->filter('nav.app-sidebar-nav a[data-nav-item="reporting_functions"]'));

        // Kiosk PIN session is strictly blocked (403)
        $session = $this->client->getRequest()->getSession();
        $session->set(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID, $facilityA->getIdString());
        $session->set(IdleTimeoutSessionKeys::KIOSK_EXPIRES_AT, time() + 600);
        $session->save();
        $this->client->request('GET', $webUrl);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', $pdfUrl);
        self::assertResponseStatusCodeSame(403);
        $session->remove(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);
        $session->save();

        // 2. Leitung sees all active staff grouped cleanly, zero sensitive data, strict CSP, zero duplicate IDs
        $this->loginUserWithMfa($leitungA);
        $crawler = $this->client->request('GET', $webUrl);
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertDoesNotMatchRegularExpression('/\sstyle\s*=/i', $html);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $html);
        self::assertNoDuplicateHtmlIds($html);

        // Zero sensitive data leakage
        self::assertStringNotContainsString('clara-secret-email@example.test', $html);
        self::assertStringNotContainsString('SECRET-PNR-001', $html);
        self::assertStringNotContainsString('21.03.1988', $html);

        // Active staff included; inactive/exited strictly excluded
        self::assertStringContainsString('Clara Ersthelferin', $html);
        self::assertStringContainsString('Berta Brandschutz', $html);
        self::assertStringContainsString('Sprachfachkraft', $html);
        self::assertStringContainsString('Homeoffice / Telearbeit', $html);
        self::assertStringContainsString('Schluesselberechtigung', $html);
        self::assertStringContainsString('Abgelaufen', $html);
        self::assertStringContainsString('Laeuft bald ab', $html);
        self::assertStringNotContainsString('Inaktive Kraft', $html);
        self::assertStringNotContainsString('Ausgetretene Kraft', $html);
        self::assertCount(0, $crawler->filter('.function-member-avatar'));

        // 3. Multi-function subset + show_photos=1
        $filteredUrl = $webUrl.'?filter_submitted=1&functions[]=ersthelfer&show_photos=1';
        $filteredCrawler = $this->client->request('GET', $filteredUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $filteredCrawler->filter('[data-function-group]'));
        self::assertCount(1, $filteredCrawler->filter('[data-function-group="ersthelfer"]'));
        self::assertCount(1, $filteredCrawler->filter('.function-member-avatar'));
        self::assertSame(
            sprintf('/account/avatar/%s', $claraUser->getIdString()),
            $filteredCrawler->filter('.function-member-avatar')->attr('src'),
        );
        self::assertCount(1, $filteredCrawler->filter('.function-member-avatar-initials'));
        self::assertSame('BB', trim($filteredCrawler->filter('.function-member-avatar-initials')->text()));

        // PDF link carries active filters
        $pdfHref = (string) $filteredCrawler->filter('a:contains("Als PDF speichern")')->attr('href');
        self::assertStringContainsString('show_photos=1', $pdfHref);
        self::assertStringContainsString('ersthelfer', $pdfHref);

        // 4. PDF download response headers & valid %PDF- binary + Dompdf PNG data URI check (never WebP!)
        $this->client->request('GET', $pdfHref);
        self::assertResponseIsSuccessful();
        $pdfResp = $this->client->getResponse();
        self::assertSame('application/pdf', $pdfResp->headers->get('Content-Type'));
        self::assertSame('nosniff', $pdfResp->headers->get('X-Content-Type-Options'));
        $cacheControl = strtolower((string) $pdfResp->headers->get('Cache-Control'));
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('attachment;', (string) $pdfResp->headers->get('Content-Disposition'));
        self::assertStringStartsWith('%PDF-', (string) $pdfResp->getContent());

        $pdfHtml = $this->renderFunctionOverviewPdfHtml(new BuildFunctionOverviewQuery(
            scope: FunctionOverviewScope::Facility,
            actor: $leitungA,
            facilityId: $facilityA->getId(),
            requestedFunctionCodes: ['ersthelfer'],
            filterSubmitted: true,
            showPhotos: true,
            includeAvatarDataUris: true,
        ));
        self::assertStringContainsString('data:image/png;base64,', $pdfHtml);
        self::assertStringNotContainsString('data:image/webp;base64,', $pdfHtml);
        self::assertStringContainsString('Clara Ersthelferin', $pdfHtml);
        self::assertStringContainsString('Berta Brandschutz', $pdfHtml);
        self::assertStringNotContainsString('SECRET-PNR-001', $pdfHtml);
        self::assertStringNotContainsString('clara-secret-email@example.test', $pdfHtml);

        // 5. Empty filter submission shows empty state cleanly
        $emptyCrawler = $this->client->request('GET', $webUrl.'?filter_submitted=1');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $emptyCrawler->filter('[data-function-group]'));
        self::assertStringContainsString('Keine Funktion ausgewaehlt', (string) $this->client->getResponse()->getContent());

        // 6. Area-scoped Planer sees ONLY Krippe staff (Clara), NEVER Elementar staff (Berta)
        $this->loginUserWithMfa($planerScoped);
        $planerCrawler = $this->client->request('GET', $webUrl.'?filter_submitted=1&functions[]=ersthelfer');
        self::assertResponseIsSuccessful();
        $planerHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Clara Ersthelferin', $planerHtml);
        self::assertStringNotContainsString('Berta Brandschutz', $planerHtml);
        self::assertStringContainsString('freigegebenen Bereiche', $planerHtml);
        self::assertSame(1, $planerCrawler->filter('[data-function-group="ersthelfer"] .function-member-item')->count());
    }

    public function testRegionalAndOrganizationLevelsIsolationFacilityFilterAvatarHardeningAndSingleLogoRight(): void
    {
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2026-06-15 09:00:00', new \DateTimeZone('UTC')));

        $carrierA = $this->createCarrier('Traeger Nord Verbund');
        $carrierB = $this->createCarrier('Traeger Sued Verbund');

        $facA1 = $this->createFacility('Kita Nord Eins', FacilityType::Kita, 2026, $carrierA->getId());
        $facA2 = $this->createFacility('Kita Nord Zwei', FacilityType::Kita, 2026, $carrierA->getId());
        $facA3Unassigned = $this->createFacility('Kita Nord Drei', FacilityType::Kita, 2026, $carrierA->getId());
        $facB1 = $this->createFacility('Kita Sued Eins', FacilityType::Kita, 2026, $carrierB->getId());

        /** @var CreateAreaHandler $createArea */
        $createArea = static::getContainer()->get(CreateAreaHandler::class);
        $areaA1 = $createArea->handle(new CreateAreaCommand($facA1->getId(), 'Gruppe 1', 1));
        $areaA2 = $createArea->handle(new CreateAreaCommand($facA2->getId(), 'Gruppe 2', 1));
        $areaA3 = $createArea->handle(new CreateAreaCommand($facA3Unassigned->getId(), 'Gruppe 3', 1));
        $areaB1 = $createArea->handle(new CreateAreaCommand($facB1->getId(), 'Gruppe Sued', 1));

        /** @var CreateStaffMemberHandler $createStaff */
        $createStaff = static::getContainer()->get(CreateStaffMemberHandler::class);
        $staffA1 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facA1->getId(),
            displayName: 'Eva Eins',
            areaId: $areaA1->getId(),
            weeklyHours: 39.0,
            kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer)],
        ));
        $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facA2->getId(),
            displayName: 'Frida Zwei',
            areaId: $areaA2->getId(),
            weeklyHours: 39.0,
            kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer)],
        ));
        $staffA3 = $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facA3Unassigned->getId(),
            displayName: 'Gabi Drei Unassigned',
            areaId: $areaA3->getId(),
            weeklyHours: 39.0,
            kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer)],
        ));
        $createStaff->handle(new CreateStaffMemberCommand(
            facilityId: $facB1->getId(),
            displayName: 'Hanna Foreign Carrier',
            areaId: $areaB1->getId(),
            weeklyHours: 39.0,
            kitaRoles: [new KitaRoleAssignmentRecord(KitaAdditionalRole::Ersthelfer)],
        ));

        // Upload avatars for staff in assigned facA1 and unassigned facA3 to verify AccountAvatarController hardening
        /** @var AvatarStorageService $avatarStorage */
        $avatarStorage = static::getContainer()->get(AvatarStorageService::class);
        $userA1 = $this->createUser('eva-a1@example.test', 'Eva Eins', 'Password12345!', UserRole::Mitarbeiter, facilityId: $facA1->getId(), linkedStaffId: $staffA1->id);
        $userA1->setAvatarFilename($avatarStorage->store($userA1->getId(), $this->createTempPngUpload(120, 120, 40, 120, 80)));
        $userA3 = $this->createUser('gabi-a3@example.test', 'Gabi Drei', 'Password12345!', UserRole::Mitarbeiter, facilityId: $facA3Unassigned->getId(), linkedStaffId: $staffA3->id);
        $userA3->setAvatarFilename($avatarStorage->store($userA3->getId(), $this->createTempPngUpload(120, 120, 120, 40, 80)));
        $this->entityManager->flush();

        $regionalLead = $this->createUser(
            'reg-fn-a@example.test',
            'Regional Nord',
            'Password12345!',
            UserRole::RegionalLead,
            carrierId: $carrierA->getId(),
            regionalFacilityIds: [$facA1->getId(), $facA2->getId()],
        );
        $carrierUserA = $this->createUser('carrier-fn-a@example.test', 'Carrier Nord', 'Password12345!', UserRole::Carrier, carrierId: $carrierA->getId(), delegatedPermissions: [Permission::FacilityManageSettings]);
        $carrierUserB = $this->createUser('carrier-fn-b2@example.test', 'Carrier Sued', 'Password12345!', UserRole::Carrier, carrierId: $carrierB->getId());
        $leitungA1 = $this->createUser('leitung-fn-a1@example.test', 'Leitung Nord 1', 'Password12345!', UserRole::Leitung, facilityId: $facA1->getId());
        $admin = $this->createUser('admin-fn@example.test', 'Admin FN', 'Password12345!', UserRole::Admin);

        // Upload Carrier A logo and set placement to facility_left -> single Carrier logo MUST render in RIGHT slot!
        $this->loginUserWithMfa($carrierUserA);
        $brandingUrl = sprintf('/carriers/%s/branding', $carrierA->getIdString());
        $brandingCrawler = $this->client->request('GET', $brandingUrl);
        $uploadToken = (string) $brandingCrawler->filter(sprintf('form[action="/carriers/%s/logo"] input[name="_token"]', $carrierA->getIdString()))->attr('value');
        $this->client->request('POST', sprintf('/carriers/%s/logo', $carrierA->getIdString()), ['_token' => $uploadToken], ['logo' => $this->createTempPngUpload(200, 100, 30, 58, 95)]);
        self::assertResponseRedirects($brandingUrl);

        $brandingCrawler2 = $this->client->request('GET', $brandingUrl);
        $placementToken = (string) $brandingCrawler2->filter(sprintf('form[action="/carriers/%s/branding/placement"] input[name="_token"]', $carrierA->getIdString()))->attr('value');
        $this->client->request('POST', sprintf('/carriers/%s/branding/placement', $carrierA->getIdString()), [
            '_token' => $placementToken,
            'logo_placement_order' => BrandLogoPlacementOrder::FacilityLeft->value,
        ]);
        self::assertResponseRedirects($brandingUrl);

        // --- 1. Regional Level ---
        $this->loginUserWithMfa($regionalLead);
        $regCrawler = $this->client->request('GET', '/region/functions?filter_submitted=1&functions[]=ersthelfer');
        self::assertResponseIsSuccessful();
        $regHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Eva Eins', $regHtml);
        self::assertStringContainsString('Kita Nord Eins', $regHtml);
        self::assertStringContainsString('Frida Zwei', $regHtml);
        self::assertStringContainsString('Kita Nord Zwei', $regHtml);
        self::assertStringNotContainsString('Gabi Drei Unassigned', $regHtml);
        self::assertStringNotContainsString('Hanna Foreign Carrier', $regHtml);

        // Single Carrier logo with facility_left renders in RIGHT slot on Web!
        self::assertCount(1, $regCrawler->filter('[data-function-overview-sheet] .brand-logo-bar--single-right[data-brand-logo-bar="single"]'));
        self::assertCount(0, $regCrawler->filter('[data-function-overview-sheet] [data-brand-logo-slot="left"]'));
        self::assertSame('carrier', $regCrawler->filter('[data-function-overview-sheet] [data-brand-logo-slot="right"]')->attr('data-brand-logo-kind'));

        // Regional facility filter ignores unassigned facA3 and narrows cleanly to facA1
        $this->client->request('GET', sprintf('/region/functions?filter_submitted=1&functions[]=ersthelfer&facilities[]=%s&facilities[]=%s', $facA1->getIdString(), $facA3Unassigned->getIdString()));
        self::assertResponseIsSuccessful();
        $regFilteredHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Eva Eins', $regFilteredHtml);
        self::assertStringNotContainsString('Frida Zwei', $regFilteredHtml);
        self::assertStringNotContainsString('Gabi Drei Unassigned', $regFilteredHtml);

        // Regional PDF valid & single Carrier logo renders in RIGHT slot in PDF HTML!
        $this->client->request('GET', '/region/reports/functions/pdf?filter_submitted=1&functions[]=ersthelfer');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        $regPdfHtml = $this->renderFunctionOverviewPdfHtml(new BuildFunctionOverviewQuery(
            scope: FunctionOverviewScope::Regional,
            actor: $regionalLead,
            requestedFunctionCodes: ['ersthelfer'],
            filterSubmitted: true,
        ));
        self::assertStringNotContainsString('data-pdf-logo-slot="left"', $regPdfHtml);
        self::assertStringContainsString('data-pdf-logo-slot="right" data-pdf-logo-kind="carrier"', $regPdfHtml);
        self::assertStringContainsString('Kita Nord Eins', $regPdfHtml);
        self::assertStringNotContainsString('Gabi Drei Unassigned', $regPdfHtml);

        // AccountAvatarController hardening: RegionalLead can view assigned facA1 avatar, NEVER unassigned facA3 avatar!
        $this->client->request('GET', sprintf('/account/avatar/%s', $userA1->getIdString()));
        self::assertResponseIsSuccessful();
        $this->client->request('GET', sprintf('/account/avatar/%s', $userA3->getIdString()));
        self::assertResponseStatusCodeSame(403);

        // RegionalLead gets 403 on Organization route & unassigned facility route
        $this->client->request('GET', sprintf('/carriers/%s/functions', $carrierA->getIdString()));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', sprintf('/carriers/%s/reports/functions/pdf', $carrierA->getIdString()));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', sprintf('/facilities/%s/functions', $facA3Unassigned->getIdString()));
        self::assertResponseStatusCodeSame(403);

        // Non-RegionalLead roles get 403 on /region/functions and /region/reports/functions/pdf
        foreach ([$leitungA1, $carrierUserA, $admin, $userA1] as $deniedRegionalUser) {
            $this->loginUserWithMfa($deniedRegionalUser);
            $this->client->request('GET', '/region/functions');
            self::assertResponseStatusCodeSame(403);
            $this->client->request('GET', '/region/reports/functions/pdf');
            self::assertResponseStatusCodeSame(403);
        }

        // --- 2. Organization (Carrier) Level ---
        $carrierWebUrl = sprintf('/carriers/%s/functions', $carrierA->getIdString());
        $carrierPdfUrl = sprintf('/carriers/%s/reports/functions/pdf', $carrierA->getIdString());

        $this->loginUserWithMfa($carrierUserA);
        $carrierCrawler = $this->client->request('GET', $carrierWebUrl.'?filter_submitted=1&functions[]=ersthelfer');
        self::assertResponseIsSuccessful();
        $carrierHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Eva Eins', $carrierHtml);
        self::assertStringContainsString('Frida Zwei', $carrierHtml);
        self::assertStringContainsString('Gabi Drei Unassigned', $carrierHtml);
        self::assertStringNotContainsString('Hanna Foreign Carrier', $carrierHtml);
        self::assertCount(1, $carrierCrawler->filter('[data-function-overview-sheet] .brand-logo-bar--single-right[data-brand-logo-bar="single"]'));
        self::assertSame('carrier', $carrierCrawler->filter('[data-function-overview-sheet] [data-brand-logo-slot="right"]')->attr('data-brand-logo-kind'));

        // Facility filter on Organization level narrows to facA2 and ignores foreign facB1
        $this->client->request('GET', sprintf('%s?filter_submitted=1&functions[]=ersthelfer&facilities[]=%s&facilities[]=%s', $carrierWebUrl, $facA2->getIdString(), $facB1->getIdString()));
        self::assertResponseIsSuccessful();
        $carrierFilteredHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Frida Zwei', $carrierFilteredHtml);
        self::assertStringNotContainsString('Eva Eins', $carrierFilteredHtml);
        self::assertStringNotContainsString('Hanna Foreign Carrier', $carrierFilteredHtml);

        // Organization PDF valid & single Carrier logo in RIGHT slot
        $this->client->request('GET', $carrierPdfUrl.'?filter_submitted=1&functions[]=ersthelfer');
        self::assertResponseIsSuccessful();
        self::assertSame('application/pdf', $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        // Admin also has 200 access to Organization Web & PDF
        $this->loginUserWithMfa($admin);
        $this->client->request('GET', $carrierWebUrl);
        self::assertResponseIsSuccessful();
        $this->client->request('GET', $carrierPdfUrl);
        self::assertResponseIsSuccessful();

        // Foreign Carrier, Leitung, Mitarbeiter receive 403 on Organization Web & PDF
        foreach ([$carrierUserB, $leitungA1, $userA1] as $deniedCarrierUser) {
            $this->loginUserWithMfa($deniedCarrierUser);
            $this->client->request('GET', $carrierWebUrl);
            self::assertResponseStatusCodeSame(403);
            $this->client->request('GET', $carrierPdfUrl);
            self::assertResponseStatusCodeSame(403);
        }
    }

    private function renderFunctionOverviewPdfHtml(BuildFunctionOverviewQuery $query): string
    {
        /** @var BuildFunctionOverviewHandler $handler */
        $handler = static::getContainer()->get(BuildFunctionOverviewHandler::class);
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);

        $report = $handler->handle($query);

        return $twig->render('reporting/pdf/function_overview.html.twig', [
            'report' => $report,
            'generatedAt' => '15.06.2026 09:00',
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
        imagefilledrectangle($img, 5, 5, $width - 5, $height - 5, $fill);

        $path = tempnam(sys_get_temp_dir(), 'dpz_fn_test_');
        self::assertIsString($path);
        $pngPath = $path.'.png';
        @unlink($path);
        imagepng($img, $pngPath, 6);
        $this->tempFiles[] = $pngPath;

        return new UploadedFile($pngPath, 'test-image.png', 'image/png', null, true);
    }

    private function assertNoDuplicateHtmlIds(string $html): void
    {
        preg_match_all('/\bid="([^"]+)"/i', $html, $matches);
        $ids = $matches[1];
        $counts = array_count_values($ids);
        $duplicates = array_keys(array_filter($counts, static fn (int $count): bool => $count > 1));
        self::assertSame([], $duplicates, sprintf('Duplicate HTML IDs found: %s', implode(', ', $duplicates)));
    }
}
