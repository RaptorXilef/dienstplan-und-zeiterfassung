<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WeekScheduleRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\ManageAreas\CreateAreaCommand;
use App\Facility\Application\ManageAreas\CreateAreaHandler;
use App\Facility\Application\ManageCarriers\CreateCarrierCommand;
use App\Facility\Application\ManageCarriers\CreateCarrierHandler;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Identity\Infrastructure\Security\KioskDeviceCookieManager;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Support\MutableClock;
use App\Tests\Support\MutableIdleTimeoutClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DomCrawler\Field\FormField;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class KioskLoginAndAvatarWorkflowTest extends DatabaseWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->clearTestAvatarDirectory();
        /** @var CacheItemPoolInterface $cachePool */
        $cachePool = static::getContainer()->get('cache.app');
        $cachePool->clear();
    }

    protected function tearDown(): void
    {
        if (static::getContainer()->has(MutableClock::class)) {
            /** @var MutableClock $clock */
            $clock = static::getContainer()->get(MutableClock::class);
            $clock->reset();
        }

        $this->clearTestAvatarDirectory();
        parent::tearDown();
    }

    public function testKioskIsDisabledWhenTimeTrackingIsDisabled(): void
    {
        $dbDisabledFacility = $this->createFacility(
            name: 'Kita DB Ohne Stempeluhr',
            type: FacilityType::Kita,
            planningYear: 2027,
        );

        $this->client->request('GET', sprintf('/kiosk/%s', $dbDisabledFacility->getIdString()));
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('h1', 'Kiosk-Login nicht verfuegbar');
    }

    public function testGdprDeviceIsolationOptInPinEnrollmentCarrierRetentionAndCardSorting(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:00:00', $utc));

        // Carrier with fictional domain + custom 14-day retention
        $carrier14 = $this->createCarrierWithSettings('Traeger 14 Tage', 'jus', 'de', 14);
        $facility = $this->createKioskEnabledFacility('Kita Sonnenschein Kiosk', $carrier14);

        $bertaStaffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c001');
        $antonStaffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c002');
        $this->seedWorkspaceWithTwoStaff($facility, $bertaStaffId, 'Berta Beispiel', $antonStaffId, 'Anton Anker', '2027-01-11');

        $berta = $this->createUser(
            email: '1234@jus.de',
            displayName: 'Berta Beispiel',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $bertaStaffId,
        );
        $this->createUser(
            email: '5678@jus.de',
            displayName: 'Anton Anker',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $antonStaffId,
        );

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());

        // 1. Stranger without device cookie sees ZERO employee cards and ONLY the normal login card
        $crawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-kiosk-card]'));
        self::assertCount(1, $crawler->filter('[data-kiosk-password-card]'));

        // 2. Berta logs in with fictional carrier email 1234@jus.de -> offered PIN setup -> activates PIN 2468
        $pwForm = $crawler->filter('[data-kiosk-password-card] form')->form([
            'email' => '1234@jus.de',
            'password' => 'Password12345!',
        ]);
        $this->client->submit($pwForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/pin-setup', $facility->getIdString()));

        $setupCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '14 Tage');

        $setupForm = $setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '2468',
            'pin_confirm' => '2468',
        ]);
        $this->client->submit($setupForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));

        $deviceCookie = $this->client->getCookieJar()->get(KioskDeviceCookieManager::COOKIE_NAME, '/kiosk');
        self::assertNotNull($deviceCookie);
        self::assertNotSame('', $deviceCookie->getValue());

        // Verify enrollment expiry matches Carrier 14-day retention
        /** @var KioskDeviceEnrollmentRepositoryInterface $enrollmentRepo */
        $enrollmentRepo = static::getContainer()->get(KioskDeviceEnrollmentRepositoryInterface::class);
        $tokenHash = KioskDeviceCookieManager::hashToken($deviceCookie->getValue());
        $bertaEnrollment = $enrollmentRepo->findOne($tokenHash, $facility->getId(), $berta->getId());
        self::assertNotNull($bertaEnrollment);
        self::assertSame('2027-01-25 08:00:00', $bertaEnrollment->getExpiresAt()?->format('Y-m-d H:i:s'));

        // 3. Log out Berta (keep browser kiosk_device_id cookie!) and enroll Anton on same browser
        $this->logoutCurrentSessionKeepKioskCookie();

        $crawler2 = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler2->filter('[data-kiosk-card]'));

        $antonPwForm = $crawler2->filter('[data-kiosk-password-card] form')->form([
            'email' => '5678@jus.de',
            'password' => 'Password12345!',
        ]);
        $this->client->submit($antonPwForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/pin-setup', $facility->getIdString()));

        $antonSetupCrawler = $this->client->followRedirect();
        $antonSetupForm = $antonSetupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '1357',
            'pin_confirm' => '1357',
        ]);
        $this->client->submit($antonSetupForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));

        $this->logoutCurrentSessionKeepKioskCookie();

        // 4. Default alphabetical sorting: Anton before Berta inside PIN grid; Normal Login separated below in collapsed <details>
        $gridCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        $gridChildren = $gridCrawler->filter('[data-kiosk-card-grid] > article');
        self::assertCount(2, $gridChildren);
        self::assertStringContainsString('Anton Anker', $gridChildren->eq(0)->text());
        self::assertStringContainsString('Berta Beispiel', $gridChildren->eq(1)->text());
        self::assertCount(1, $gridCrawler->filter('[data-kiosk-password-section] [data-kiosk-password-card]'));
        self::assertNull($gridCrawler->filter('[data-kiosk-password-section]')->attr('open'));

        // 5. Berta logs in via PIN at 08:05 -> logout -> ?sort=recent shows Berta before Anton!
        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:05:00', $utc));
        $pinForm = $gridCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $berta->getIdString(),
            'pin' => '2468',
        ]);
        $this->client->submit($pinForm);
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));

        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $logoutForm = $punchCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form();
        $this->client->submit($logoutForm);
        self::assertResponseRedirects($kioskUrl);

        $recentCrawler = $this->client->request('GET', $kioskUrl.'?sort=recent');
        self::assertResponseIsSuccessful();
        $recentCards = $recentCrawler->filter('[data-kiosk-card]');
        self::assertCount(2, $recentCards);
        self::assertStringContainsString('Berta Beispiel', $recentCards->eq(0)->text());
        self::assertStringContainsString('Anton Anker', $recentCards->eq(1)->text());

        // 6. Advance MutableClock past 14-day retention -> cards expire automatically!
        $clock->setNow(new \DateTimeImmutable('2027-01-26 09:00:00', $utc));
        $expiredCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $expiredCrawler->filter('[data-kiosk-card]'));

        // 7. Unlimited retention carrier (null) -> enrollment never expires even 3 years later!
        $carrierUnlimited = $this->createCarrierWithSettings('Traeger Unbegrenzt', 'unb', 'de', null);
        $unlimitedFacility = $this->createKioskEnabledFacility('Kita Unbegrenzt', $carrierUnlimited);
        $unbStaffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c003');
        $this->seedWorkspaceWithTwoStaff($unlimitedFacility, $unbStaffId, 'Clara Dauerhaft', StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c004'), 'Dora Reserve', '2027-01-26');
        $clara = $this->createUser(
            email: '9001@unb.de',
            displayName: 'Clara Dauerhaft',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $unlimitedFacility->getId(),
            linkedStaffId: $unbStaffId,
        );

        $unbKioskUrl = sprintf('/kiosk/%s', $unlimitedFacility->getIdString());
        $unbCrawler = $this->client->request('GET', $unbKioskUrl);
        $this->client->submit($unbCrawler->filter('[data-kiosk-password-card] form')->form([
            'email' => '9001@unb.de',
            'password' => 'Password12345!',
        ]));
        $unbSetupCrawler = $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Unbegrenzt');
        $this->client->submit($unbSetupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '4321',
            'pin_confirm' => '4321',
        ]));

        $unbEnrollment = $enrollmentRepo->findOne($tokenHash, $unlimitedFacility->getId(), $clara->getId());
        self::assertNotNull($unbEnrollment);
        self::assertNull($unbEnrollment->getExpiresAt());

        $this->logoutCurrentSessionKeepKioskCookie();
        $clock->setNow(new \DateTimeImmutable('2030-06-01 08:00:00', $utc));
        $futureCrawler = $this->client->request('GET', $unbKioskUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $futureCrawler->filter('[data-kiosk-card]'));
        self::assertSelectorTextContains('[data-kiosk-card]', 'Clara Dauerhaft');
    }

    public function testStrictPunchOnlyPinSessionEnforcementIdleTimeoutAndBruteForceLockout(): void
    {
        $this->client->disableReboot();

        $utc = new \DateTimeZone('UTC');
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:00:00', $utc));

        $facility = $this->createKioskEnabledFacility('Kita Stempel Kiosk');
        $otherFacility = $this->createKioskEnabledFacility('Kita Andere Einrichtung');

        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c010');
        $otherStaffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c011');
        // Planned shift on 2027-01-11 (Monday): 08:00-14:00
        $this->seedWorkspaceWithTwoStaff($facility, $staffId, 'Erika Stempel', $otherStaffId, 'Frank Kollege', '2027-01-11');

        $erika = $this->createUser(
            email: 'erika.stempel@example.test',
            displayName: 'Erika Stempel',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());

        // Enroll Erika on browser via password + PIN setup
        $crawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($crawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $erika->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '7788',
            'pin_confirm' => '7788',
        ]));
        self::assertResponseRedirects($punchUrl);

        // C1: Immediately after pinSetup(), the session MUST already be in strict punch-only mode!
        $punchAfterSetup = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(0, $punchAfterSetup->filter('main a[href]'), 'pinSetup() must hide "Zurueck zum Dashboard" on punch screen.');

        $this->client->request('GET', sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/account/security');
        self::assertResponseStatusCodeSame(403);

        // C1: 60s kiosk idle timeout also applies immediately after pinSetup()
        /** @var MutableIdleTimeoutClock $setupIdleClock */
        $setupIdleClock = static::getContainer()->get(MutableIdleTimeoutClock::class);
        $setupIdleClock->freeze(time() + 65);
        $this->client->request('GET', $punchUrl);
        self::assertResponseRedirects($kioskUrl.'?reason=timeout');
        $setupIdleClock->reset();

        $this->logoutCurrentSessionKeepKioskCookie();

        // Log in via Card + PIN -> redirects to /kiosk/{facilityId}/punch
        $cardCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($cardCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $erika->getIdString(),
            'pin' => '7788',
        ]));
        self::assertResponseRedirects($punchUrl);

        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Check-in at 08:00
        $this->client->submit($punchCrawler->selectButton('Einchecken')->form());
        self::assertResponseRedirects($punchUrl);
        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Start break at 11:00 (wait: keep within 120s idle timeout by resetting last activity via punches or fresh login - let's test punches within idle window first, then test 7C checkout prompt!)
        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:01:00', $utc));
        $this->client->submit($punchCrawler->selectButton('Pause starten')->form());
        self::assertResponseRedirects($punchUrl);
        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // End break at 08:02
        $clock->setNow(new \DateTimeImmutable('2027-01-11 08:02:00', $utc));
        $this->client->submit($punchCrawler->selectButton('Pause beenden')->form());
        self::assertResponseRedirects($punchUrl);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // Strict Punch-Only Route Blocking: ALL other app routes MUST return 403 Forbidden!
        $blockedUrls = [
            sprintf('/facilities/%s/dashboard', $facility->getIdString()),
            sprintf('/facilities/%s/schedule/2027/1', $facility->getIdString()),
            sprintf('/facilities/%s/reports', $facility->getIdString()),
            sprintf('/facilities/%s/requests', $facility->getIdString()),
            '/account/security',
            '/notifications',
            sprintf('/kiosk/%s/punch', $otherFacility->getIdString()),
        ];

        foreach ($blockedUrls as $blockedUrl) {
            $this->client->request('GET', $blockedUrl);
            self::assertResponseStatusCodeSame(403, sprintf('Expected 403 Forbidden in Kiosk PIN mode for %s', $blockedUrl));
        }

        // Idle timeout > 60s automatically invalidates session and redirects back to /kiosk/{facilityId}?reason=timeout
        /** @var MutableIdleTimeoutClock $idleClock */
        $idleClock = static::getContainer()->get(MutableIdleTimeoutClock::class);
        $idleClock->freeze(time() + 65);
        $this->client->request('GET', $punchUrl);
        self::assertResponseRedirects($kioskUrl.'?reason=timeout');
        $idleClock->reset();

        // Log back in at 14:20 (20 min after planned 14:00 end -> triggers Milestone 7C check-out billing choice!)
        $clock->setNow(new \DateTimeImmutable('2027-01-11 14:20:00', $utc));
        $reloginCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($reloginCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $erika->getIdString(),
            'pin' => '7788',
        ]));
        self::assertResponseRedirects($punchUrl);
        $checkoutCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertCount(1, $checkoutCrawler->filter('#tt-checkout-choice-dialog'));

        $checkoutForm = $checkoutCrawler->filter('[data-checkout-choice-form]')->form([
            'billing_combination' => 'physical:physical',
            'spontaneous_overtime_reason' => 'Kind verspaetet abgeholt',
        ]);
        $this->client->submit($checkoutForm);
        self::assertResponseRedirects($punchUrl);

        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $todayRecord = $timeRecordRepo->findByFacilityStaffAndDate(
            $facility->getId(),
            $staffId,
            new \DateTimeImmutable('2027-01-11', $utc),
        );
        self::assertNotNull($todayRecord);
        self::assertSame('Kind verspaetet abgeholt', $todayRecord->getSpontaneousOvertimeReason());
        self::assertSame('checked_out', $todayRecord->getStatus()->value);

        // Logout back to Kiosk login and trigger 5 wrong PIN attempts -> 6th attempt returns 429 + audit log
        $afterCheckoutCrawler = $this->client->followRedirect();
        $this->client->submit($afterCheckoutCrawler->selectButton('Fertig / Abmelden (zurueck zur Auswahl)')->form());
        self::assertResponseRedirects($kioskUrl);

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $loopCrawler = $this->client->request('GET', $kioskUrl);
            $this->client->submit($loopCrawler->filter('[data-kiosk-pin-form]')->form([
                'user_id' => $erika->getIdString(),
                'pin' => '0000',
            ]));
            self::assertResponseRedirects($kioskUrl);
        }

        // 6th attempt must trigger 429 lockout with lockout notice
        $sixthCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($sixthCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $erika->getIdString(),
            'pin' => '7788',
        ]));
        self::assertResponseStatusCodeSame(429);
        self::assertSelectorTextContains('[data-kiosk-lockout]', 'Zu viele fehlerhafte PIN-Versuche');

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $recentLogs = $auditRepo->findLatest(50, SecurityAuditAction::KioskPinLoginFailed->value);
        $failedPinLogs = array_filter(
            $recentLogs,
            static fn (SecurityAuditLogEntity $entry): bool => $entry->getAction() === SecurityAuditAction::KioskPinLoginFailed->value
                && $entry->getTargetId() === $erika->getIdString(),
        );
        self::assertGreaterThanOrEqual(6, count($failedPinLogs));
    }

    public function testAvatarUploadServingStrictMimeRejectionAndRemoval(): void
    {
        $this->client->disableReboot();

        $facility = $this->createKioskEnabledFacility('Kita Avatar Test');
        $staffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c020');
        $otherStaffId = StaffId::fromString('0194a3b2-c4d5-7e8f-9a0b-00000010c021');
        $this->seedWorkspaceWithTwoStaff($facility, $staffId, 'Greta Bild', $otherStaffId, 'Hans Bild', '2027-01-11');

        $greta = $this->createUser(
            email: 'greta.bild@example.test',
            displayName: 'Greta Bild',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        // 1. Enroll Greta on Kiosk browser
        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $crawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($crawler->filter('[data-kiosk-password-card] form')->form([
            'email' => $greta->getEmail(),
            'password' => 'Password12345!',
        ]));
        $setupCrawler = $this->client->followRedirect();
        $this->client->submit($setupCrawler->selectButton('PIN-Login fuer dieses Geraet aktivieren')->form([
            'pin' => '5566',
            'pin_confirm' => '5566',
        ]));
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));

        // C1: pinSetup() transitions immediately into punch-only isolation, so /account/security returns 403 until standard login
        $this->client->request('GET', '/account/security');
        self::assertResponseStatusCodeSame(403);

        $this->logoutCurrentSessionKeepKioskCookie();
        $this->loginUserWithMfa($greta);

        // 2. Upload SVG disguised as avatar on /account/security -> MUST be strictly rejected!
        $securityCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();

        $svgPath = $this->createTempFile('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'svg');
        $svgUpload = new UploadedFile($svgPath, 'evil.svg', 'image/svg+xml', null, true);

        $uploadForm = $securityCrawler->selectButton('Profilbild speichern')->form();
        $uploadTokenField = $uploadForm['_token'];
        self::assertInstanceOf(FormField::class, $uploadTokenField);
        $this->client->request(
            'POST',
            '/account/security/avatar',
            ['_token' => $uploadTokenField->getValue()],
            ['avatar' => $svgUpload],
        );
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'SVG-Dateien sind aus Sicherheitsgruenden nicht erlaubt');

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedGreta = $userRepo->findById($greta->getId());
        self::assertNotNull($reloadedGreta);
        self::assertNull($reloadedGreta->getAvatarFilename());

        // 3. Upload valid PNG -> stored outside public/, served with nosniff on /account/avatar and enrolled /kiosk avatar
        $pngPath = $this->createValidPngTempFile();
        $pngUpload = new UploadedFile($pngPath, 'portrait.png', 'image/png', null, true);

        $securityCrawler2 = $this->client->request('GET', '/account/security');
        $uploadForm2 = $securityCrawler2->selectButton('Profilbild speichern')->form();
        $uploadTokenField2 = $uploadForm2['_token'];
        self::assertInstanceOf(FormField::class, $uploadTokenField2);
        $this->client->request(
            'POST',
            '/account/security/avatar',
            ['_token' => $uploadTokenField2->getValue()],
            ['avatar' => $pngUpload],
        );
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Ihr Profilbild wurde aktualisiert.');

        $this->entityManager->clear();
        $reloadedGreta = $userRepo->findById($greta->getId());
        self::assertNotNull($reloadedGreta);
        self::assertNotNull($reloadedGreta->getAvatarFilename());

        $storageDir = static::getContainer()->getParameter('app.avatar_storage_dir');
        self::assertIsString($storageDir);
        $storedPath = $storageDir.\DIRECTORY_SEPARATOR.$reloadedGreta->getAvatarFilename();
        self::assertFileExists($storedPath);
        self::assertStringNotContainsString(\DIRECTORY_SEPARATOR.'public'.\DIRECTORY_SEPARATOR, $storedPath);

        // Authenticated avatar endpoint serves image with nosniff
        $this->client->request('GET', sprintf('/account/avatar/%s', $greta->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertStringStartsWith('image/', (string) $this->client->getResponse()->headers->get('Content-Type'));

        // Enrolled kiosk browser sees img tag and gets 200 + nosniff on /kiosk/{facilityId}/avatar/{userId}
        $kioskAvatarUrl = sprintf('/kiosk/%s/avatar/%s', $facility->getIdString(), $greta->getIdString());
        $this->logoutCurrentSessionKeepKioskCookie();

        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $kioskCrawler->filter('[data-kiosk-card] img.avatar-img'));

        $this->client->request('GET', $kioskAvatarUrl);
        self::assertResponseIsSuccessful();
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertStringStartsWith('image/', (string) $this->client->getResponse()->headers->get('Content-Type'));

        // Stranger WITHOUT kiosk_device_id cookie MUST get 404 on /kiosk/{facilityId}/avatar/{userId}!
        $savedKioskCookie = $this->client->getCookieJar()->get(KioskDeviceCookieManager::COOKIE_NAME, '/kiosk');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $kioskAvatarUrl);
        self::assertResponseStatusCodeSame(404);

        // Restore kiosk cookie, log in Greta, remove avatar -> file deleted and falls back to initials
        if ($savedKioskCookie !== null) {
            $this->client->getCookieJar()->set($savedKioskCookie);
        }
        $this->loginUserWithMfa($greta);
        $securityCrawler3 = $this->client->request('GET', '/account/security');
        $deleteForm = $securityCrawler3->selectButton('Profilbild verbindlich entfernen')->form();
        $this->client->submit($deleteForm);
        self::assertResponseRedirects('/account/security');

        self::assertFileDoesNotExist($storedPath);

        $this->logoutCurrentSessionKeepKioskCookie();
        $afterDeleteKiosk = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $afterDeleteKiosk->filter('[data-kiosk-card] img.avatar-img'));
        self::assertSelectorTextContains('[data-kiosk-card] .avatar-initials', 'GB');
    }

    private function createCarrierWithSettings(
        string $name,
        ?string $shortCode,
        ?string $suffix,
        ?int $retentionDays,
    ): CarrierEntity {
        /** @var CreateCarrierHandler $handler */
        $handler = static::getContainer()->get(CreateCarrierHandler::class);

        return $handler->handle(new CreateCarrierCommand(
            name: $name,
            shortCode: $shortCode,
            loginDomainSuffix: $suffix,
            kioskPinRetentionDays: $retentionDays,
        ));
    }

    private function createKioskEnabledFacility(string $name, ?CarrierEntity $carrier = null): FacilityEntity
    {
        $facility = $this->createFacility(
            name: $name,
            type: FacilityType::Kita,
            planningYear: 2027,
            carrierId: $carrier?->getId(),
        );

        /** @var UpdateFacilitySettingsHandler $settingsHandler */
        $settingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);

        return $settingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            punchDeviationPromptThresholdMinutes: 5,
            breakGracePeriodMinutes: 10,
            alertWindowDays: 30,
            breakWarningAlertThresholdCount: 3,
            spontaneousOvertimeAlertThresholdMinutes: 120,
        ));
    }

    private function seedWorkspaceWithTwoStaff(
        FacilityEntity $facility,
        StaffId $staffId1,
        string $name1,
        StaffId $staffId2,
        string $name2,
        string $isoDate,
    ): void {
        /** @var CreateAreaHandler $areaHandler */
        $areaHandler = static::getContainer()->get(CreateAreaHandler::class);
        $area = $areaHandler->handle(new CreateAreaCommand($facility->getId(), 'Krippe'));

        $isoWeek = IsoWeek::fromDate(new \DateTimeImmutable($isoDate));

        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: $facility->getPlanningYear(),
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            areas: [new FacilityAreaSummary($area->getId(), $facility->getId(), $area->getName(), 0)],
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId1,
                    displayName: $name1,
                    personnelNumber: 'PN-1',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 30.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
                new StaffMemberRecord(
                    id: $staffId2,
                    displayName: $name2,
                    personnelNumber: 'PN-2',
                    areaId: $area->getId(),
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 30.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 1,
                    isActive: true,
                ),
            ],
            weeks: [
                (new WeekScheduleRecord(
                    weekNumber: $isoWeek->week,
                    facilityDayNotices: [],
                    employeeRows: [
                        new EmployeeWeekRecord(
                            staffId: $staffId1,
                            days: [
                                1 => new DayEntryRecord(dayOfWeek: 1, block1: new ShiftBlockRecord(8, 0, 14, 0)),
                                2 => new DayEntryRecord(dayOfWeek: 2, block1: new ShiftBlockRecord(8, 0, 14, 0)),
                            ],
                        ),
                        new EmployeeWeekRecord(
                            staffId: $staffId2,
                            days: [
                                1 => new DayEntryRecord(dayOfWeek: 1, block1: new ShiftBlockRecord(8, 0, 14, 0)),
                                2 => new DayEntryRecord(dayOfWeek: 2, block1: new ShiftBlockRecord(8, 0, 14, 0)),
                            ],
                        ),
                    ],
                ))->markPublished(new \DateTimeImmutable('2027-01-01 08:00:00', new \DateTimeZone('UTC'))),
            ],
        ));
    }

    private function logoutCurrentSessionKeepKioskCookie(): void
    {
        $kioskCookie = $this->client->getCookieJar()->get(KioskDeviceCookieManager::COOKIE_NAME, '/kiosk');
        $this->client->getCookieJar()->clear();
        if ($kioskCookie !== null) {
            $this->client->getCookieJar()->set($kioskCookie);
        }
    }

    private function createTempFile(string $content, string $extension): string
    {
        $path = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'kiosk_test_'.bin2hex(random_bytes(6)).'.'.$extension;
        file_put_contents($path, $content);

        return $path;
    }

    private function createValidPngTempFile(): string
    {
        // Valid 1x1 red PNG image bytes (works regardless of ext-gd availability)
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            true,
        );

        return $this->createTempFile((string) $pngBytes, 'png');
    }

    private function clearTestAvatarDirectory(): void
    {
        if (!static::getContainer()->hasParameter('app.avatar_storage_dir')) {
            return;
        }

        $dir = static::getContainer()->getParameter('app.avatar_storage_dir');
        if (!is_string($dir) || !is_dir($dir)) {
            return;
        }

        $files = glob($dir.\DIRECTORY_SEPARATOR.'*') ?: [];
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
