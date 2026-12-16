<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Security\UserRole;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\KioskDeviceEnrollmentEntity;
use App\Identity\Infrastructure\Persistence\Entity\PasswordResetTokenEntity;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use App\Identity\Infrastructure\Security\KioskDeviceCookieManager;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Domain\BreakCalculationMode;
use App\Tests\Support\MutableClock;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Domain\PunchSessionStatus;
use App\TimeTracking\Domain\PunchState;
use App\TimeTracking\Domain\TimeInterval;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use Symfony\Component\BrowserKit\Cookie;

final class GoLiveHardeningTest extends DatabaseWebTestCase
{
    public function testPublicLegalPagesAndFooterLinksAreAccessibleAnonymouslyWithMandatorySections(): void
    {
        $facility = $this->createFacility('Kita Sonnenschein', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $this->enableTimeTracking($facility);

        // Login page has legal footer links
        $loginCrawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $loginCrawler->filter('footer.app-footer a[href="/impressum"]')->count());
        self::assertGreaterThan(0, $loginCrawler->filter('footer.app-footer a[href="/datenschutz"]')->count());

        // Forgot-password page has legal footer links
        $forgotCrawler = $this->client->request('GET', '/forgot-password');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $forgotCrawler->filter('footer.app-footer a[href="/impressum"]')->count());
        self::assertGreaterThan(0, $forgotCrawler->filter('footer.app-footer a[href="/datenschutz"]')->count());

        // Kiosk login page has legal footer links
        $kioskCrawler = $this->client->request('GET', sprintf('/kiosk/%s', $facility->getIdString()));
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $kioskCrawler->filter('footer.app-footer a[href="/impressum"]')->count());
        self::assertGreaterThan(0, $kioskCrawler->filter('footer.app-footer a[href="/datenschutz"]')->count());

        // Public /impressum works before any legal row is saved and shows clear placeholders
        $this->client->request('GET', '/impressum');
        self::assertResponseIsSuccessful();
        $impressumHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Sec. 5 Digitale-Dienste-Gesetz (DDG)', $impressumHtml);
        self::assertStringContainsString('[Noch im Superadmin-Bereich unter /admin/legal einzutragen]', $impressumHtml);

        // Public /datenschutz renders all required sections
        $this->client->request('GET', '/datenschutz');
        self::assertResponseIsSuccessful();
        $privacyHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('DSGVO', $privacyHtml);
        self::assertStringContainsString('IONOS SE', $privacyHtml);
        self::assertStringContainsString('Art. 28 DSGVO', $privacyHtml);
        self::assertStringContainsString('PHPSESSID', $privacyHtml);
        self::assertStringContainsString('kiosk_device_id', $privacyHtml);
        self::assertStringContainsString('Datenbank-Modus', $privacyHtml);
        self::assertStringContainsString('Datei-/ZIP-Modus', $privacyHtml);
        self::assertStringContainsString('Sec. 16 Abs. 2 ArbZG', $privacyHtml);
        self::assertStringContainsString('Art. 15 DSGVO', $privacyHtml);
    }

    public function testKioskPinSessionCanAccessLegalPagesWhileAppRoutesRemainForbidden(): void
    {
        $facility = $this->createFacility('Hort Nord', FacilityType::Hort, 2026, FacilityStorageMode::Database);
        $this->enableTimeTracking($facility);

        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000000099');
        $employee = $this->createUser(
            email: 'kiosk-legal@example.test',
            displayName: 'Kiosk Mitarbeiter',
            plainPassword: 'KioskPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );
        $employee->setKioskPinHash(password_hash('4829', \PASSWORD_DEFAULT));
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $userRepo->save($employee);

        $rawDeviceToken = bin2hex(random_bytes(32));
        $deviceTokenHash = hash('sha256', $rawDeviceToken);
        /** @var KioskDeviceEnrollmentRepositoryInterface $enrollmentRepo */
        $enrollmentRepo = static::getContainer()->get(KioskDeviceEnrollmentRepositoryInterface::class);
        $enrollmentRepo->save(new KioskDeviceEnrollmentEntity(
            id: '01950000-0000-7000-8000-000000000111',
            deviceTokenHash: $deviceTokenHash,
            facilityId: $facility->getId(),
            userId: $employee->getId(),
            createdAt: new \DateTimeImmutable('2026-12-16 08:00:00', new \DateTimeZone('Europe/Berlin')),
            expiresAt: new \DateTimeImmutable('2027-01-15 08:00:00', new \DateTimeZone('Europe/Berlin')),
        ));

        $this->client->getCookieJar()->set(new Cookie(KioskDeviceCookieManager::COOKIE_NAME, $rawDeviceToken));

        $kioskCrawler = $this->client->request('GET', sprintf('/kiosk/%s', $facility->getIdString()));
        self::assertResponseIsSuccessful();

        $csrfToken = (string) $kioskCrawler->filter('form[data-kiosk-pin-form] input[name="_token"]')->attr('value');
        $this->client->request('POST', sprintf('/kiosk/%s/pin-login', $facility->getIdString()), [
            '_token' => $csrfToken,
            'user_id' => $employee->getIdString(),
            'pin' => '4829',
        ]);
        self::assertResponseRedirects(sprintf('/kiosk/%s/punch', $facility->getIdString()));

        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $punchCrawler->filter('footer.app-footer a[href="/impressum"]')->count());
        self::assertGreaterThan(0, $punchCrawler->filter('footer.app-footer a[href="/datenschutz"]')->count());

        // Legal pages MUST remain accessible in kiosk PIN-only mode
        $this->client->request('GET', '/impressum');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/datenschutz');
        self::assertResponseIsSuccessful();

        // Regular app routes MUST remain blocked with 403
        $this->client->request('GET', '/facilities');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdminLegalRouteIsRestrictedToSuperAdminOnly(): void
    {
        $carrier = $this->createCarrier('Traeger Test');
        $facility = $this->createFacility('Kita Test', FacilityType::Kita, 2026, FacilityStorageMode::Database, $carrier->getId());

        $nonSuperAdmins = [
            $this->createUser('admin-legal@example.test', 'Admin', 'Password123!', UserRole::Admin),
            $this->createUser('carrier-legal@example.test', 'Traeger', 'Password123!', UserRole::Carrier, carrierId: $carrier->getId()),
            $this->createUser('leitung-legal@example.test', 'Leitung', 'Password123!', UserRole::Leitung, facilityId: $facility->getId()),
            $this->createUser('planer-legal@example.test', 'Planer', 'Password123!', UserRole::Planer, facilityId: $facility->getId()),
            $this->createUser('staff-legal@example.test', 'Mitarbeiter', 'Password123!', UserRole::Mitarbeiter, facilityId: $facility->getId()),
        ];

        foreach ($nonSuperAdmins as $user) {
            $this->loginUserWithMfa($user);
            $this->client->request('GET', '/admin/legal');
            self::assertResponseStatusCodeSame(403, sprintf('Expected 403 on /admin/legal for role %s', $user->highestRole()->value));
        }

        $superAdmin = $this->createUser('superadmin-legal@example.test', 'Superadmin', 'Password123!', UserRole::SuperAdmin);
        $this->loginUserWithMfa($superAdmin);
        $this->client->request('GET', '/admin/legal');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Mustervorlage - vor Produktivbetrieb mit realen Betreiberdaten ausfuellen und rechtlich pruefen', (string) $this->client->getResponse()->getContent());
    }

    public function testSuperAdminCanUpdateLegalSettingsWithAutoEscapingAndAuditLog(): void
    {
        $superAdmin = $this->createUser('superadmin-edit@example.test', 'Superadmin Editor', 'Password123!', UserRole::SuperAdmin);
        $this->loginUserWithMfa($superAdmin);

        $crawler = $this->client->request('GET', '/admin/legal');
        self::assertResponseIsSuccessful();

        $form = $crawler->selectButton('Rechtliche Angaben speichern')->form([
            'organization_name' => 'Mustertraeger Kita <script>alert(1)</script> gGmbH',
            'street_address' => 'Lindenweg 42',
            'postal_code_city' => '10115 Berlin',
            'country' => 'Deutschland',
            'authorized_representative' => 'Erika Musterfrau',
            'contact_email' => 'kontakt@mustertraeger.example',
            'contact_phone' => '+49 30 5550100',
            'registry_info' => 'Amtsgericht Berlin, HRB 99999',
            'data_protection_officer_contact' => "Max Datenschutz\ndsb@mustertraeger.example",
            'hosting_provider_name' => 'IONOS SE',
            'hosting_provider_details' => 'IONOS SE, Montabaur (AVV abgeschlossen)',
            'retention_work_time_note' => 'Arbeitszeitdaten werden mindestens 2 Jahre nach Sec. 16 Abs. 2 ArbZG aufbewahrt.',
            'additional_impressum_note' => 'Aufsichtsbehoerde: Musteramt',
            'additional_privacy_note' => 'Zusatztext <b>nicht als HTML</b> ausfuehren',
        ]);

        $this->client->submit($form);
        self::assertResponseRedirects('/admin/legal');

        // Verify /impressum reflects saved values and escapes HTML strictly
        $this->client->request('GET', '/impressum');
        self::assertResponseIsSuccessful();
        $impressumHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Lindenweg 42', $impressumHtml);
        self::assertStringContainsString('10115 Berlin', $impressumHtml);
        self::assertStringContainsString('Erika Musterfrau', $impressumHtml);
        self::assertStringContainsString('kontakt@mustertraeger.example', $impressumHtml);
        self::assertStringContainsString('Amtsgericht Berlin, HRB 99999', $impressumHtml);
        self::assertStringContainsString('Mustertraeger Kita &lt;script&gt;alert(1)&lt;/script&gt; gGmbH', $impressumHtml);
        self::assertStringNotContainsString('<script>alert(1)</script>', $impressumHtml);

        // Verify /datenschutz reflects DPO + escaped additional privacy note
        $this->client->request('GET', '/datenschutz');
        self::assertResponseIsSuccessful();
        $privacyHtml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Max Datenschutz', $privacyHtml);
        self::assertStringContainsString('dsb@mustertraeger.example', $privacyHtml);
        self::assertStringContainsString('Zusatztext &lt;b&gt;nicht als HTML&lt;/b&gt; ausfuehren', $privacyHtml);
        self::assertStringNotContainsString('<b>nicht als HTML</b>', $privacyHtml);

        // Verify SecurityAuditAction::LegalSettingsUpdated was logged
        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $logs = $auditRepo->findLatest(10);
        $actions = array_map(static fn (SecurityAuditLogEntity $entry): string => $entry->getAction(), $logs);
        self::assertContains(SecurityAuditAction::LegalSettingsUpdated->value, $actions);
    }

    public function testStandardLoginThrottlesAfterFiveFailuresAndUnblocksAfterWindow(): void
    {
        $this->client->disableReboot();
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $baseTime = new \DateTimeImmutable('2026-12-16 09:00:00', new \DateTimeZone('Europe/Berlin'));
        $clock->setNow($baseTime);

        $facility = $this->createFacility('Kita Login Test');
        $this->createUser(
            email: 'throttle-login@example.test',
            displayName: 'Throttle User',
            plainPassword: 'CorrectPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        try {
            // 5 consecutive failed logins
            for ($attempt = 1; $attempt <= 5; ++$attempt) {
                $this->submitLoginForm('throttle-login@example.test', 'WrongPassword999!');
                self::assertResponseRedirects('/login');
                $this->client->followRedirect();
                self::assertStringContainsString('Ungueltige Anmeldedaten', (string) $this->client->getResponse()->getContent());
            }

            // 6th attempt even with CORRECT password must be throttled!
            $this->submitLoginForm('throttle-login@example.test', 'CorrectPassword123!');
            self::assertResponseRedirects('/login');
            $this->client->followRedirect();
            self::assertStringContainsString('Zu viele fehlgeschlagene Anmeldeversuche', (string) $this->client->getResponse()->getContent());

            /** @var SecurityAuditLogRepositoryInterface $auditRepo */
            $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
            $actions = array_map(static fn (SecurityAuditLogEntity $entry): string => $entry->getAction(), $auditRepo->findLatest(10));
            self::assertContains(SecurityAuditAction::LoginRateLimited->value, $actions);

            // Advance clock past 15-minute window -> login succeeds!
            $clock->setNow($baseTime->modify('+16 minutes'));
            $this->submitLoginForm('throttle-login@example.test', 'CorrectPassword123!');
            self::assertResponseRedirects('/');
        } finally {
            $clock->reset();
        }
    }

    public function testKioskPasswordLoginThrottlesAfterFiveFailures(): void
    {
        $this->client->disableReboot();
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $baseTime = new \DateTimeImmutable('2026-12-16 09:30:00', new \DateTimeZone('Europe/Berlin'));
        $clock->setNow($baseTime);

        $facility = $this->createFacility('Kita Kiosk Throttle', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $this->enableTimeTracking($facility);

        $this->createUser(
            email: 'kiosk-pwd-throttle@example.test',
            displayName: 'Kiosk Password User',
            plainPassword: 'CorrectKioskPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        try {
            $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
            $postUrl = sprintf('/kiosk/%s/password-login', $facility->getIdString());

            for ($attempt = 1; $attempt <= 5; ++$attempt) {
                $crawler = $this->client->request('GET', $kioskUrl);
                self::assertResponseIsSuccessful();
                $csrf = (string) $crawler->filter('article[data-kiosk-password-card] input[name="_token"]')->attr('value');

                $this->client->request('POST', $postUrl, [
                    '_token' => $csrf,
                    'email' => 'kiosk-pwd-throttle@example.test',
                    'password' => 'WrongPassword!',
                ]);
                self::assertResponseRedirects($kioskUrl);
            }

            // 6th attempt even with CORRECT password returns 429 Too Many Requests!
            $crawler = $this->client->request('GET', $kioskUrl);
            $csrf = (string) $crawler->filter('article[data-kiosk-password-card] input[name="_token"]')->attr('value');
            $this->client->request('POST', $postUrl, [
                '_token' => $csrf,
                'email' => 'kiosk-pwd-throttle@example.test',
                'password' => 'CorrectKioskPassword123!',
            ]);
            self::assertResponseStatusCodeSame(429);
            self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
            self::assertStringContainsString('Zu viele fehlgeschlagene Anmeldeversuche', (string) $this->client->getResponse()->getContent());

            // Advance 16 minutes -> unblocked and login succeeds
            $clock->setNow($baseTime->modify('+16 minutes'));
            $crawler = $this->client->request('GET', $kioskUrl);
            $csrf = (string) $crawler->filter('article[data-kiosk-password-card] input[name="_token"]')->attr('value');
            $this->client->request('POST', $postUrl, [
                '_token' => $csrf,
                'email' => 'kiosk-pwd-throttle@example.test',
                'password' => 'CorrectKioskPassword123!',
            ]);
            self::assertResponseRedirects(sprintf('/facilities/%s/dashboard', $facility->getIdString()));
        } finally {
            $clock->reset();
        }
    }

    public function testMfaVerifyThrottlesAfterFiveFailedTotpAttemptsAcrossSessions(): void
    {
        $this->client->disableReboot();
        /** @var MutableClock $clock */
        $clock = static::getContainer()->get(MutableClock::class);
        $baseTime = new \DateTimeImmutable('2026-12-16 10:00:00', new \DateTimeZone('Europe/Berlin'));
        $clock->setNow($baseTime);

        $user = $this->createUser(
            email: 'mfa-throttle@example.test',
            displayName: 'MFA Throttle Admin',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );
        $totpSecret = $this->enrollTotpForUser($user);

        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);

        try {
            // Log in with valid password -> redirected to /mfa/verify
            $this->submitLoginForm('mfa-throttle@example.test', 'AdminPassword123!');
            self::assertResponseRedirects('/');
            $this->client->followRedirect();
            self::assertResponseRedirects('/mfa/verify');

            // 5 consecutive failed TOTP attempts (5th terminates session)
            for ($attempt = 1; $attempt <= 5; ++$attempt) {
                $crawler = $this->client->request('GET', '/mfa/verify');
                self::assertResponseIsSuccessful();
                $csrf = (string) $crawler->filter('form input[name="_token"]')->first()->attr('value');

                $this->client->request('POST', '/mfa/verify', [
                    '_token' => $csrf,
                    'mode' => 'totp',
                    'code' => '000000',
                ]);

                if ($attempt < 5) {
                    self::assertResponseRedirects('/mfa/verify');
                } else {
                    self::assertResponseRedirects('/login');
                }
            }

            // Re-login with valid password -> 6th attempt on /mfa/verify EVEN WITH VALID TOTP CODE is blocked with 429!
            $this->submitLoginForm('mfa-throttle@example.test', 'AdminPassword123!');
            self::assertResponseRedirects('/');
            $this->client->followRedirect();
            self::assertResponseRedirects('/mfa/verify');

            $crawler = $this->client->followRedirect();
            self::assertResponseIsSuccessful();
            self::assertGreaterThan(0, $crawler->filter('[data-mfa-lockout]')->count());
            $csrf = (string) $crawler->filter('form input[name="_token"]')->first()->attr('value');

            $validCode = $totpService->computeCode($totpSecret);
            $this->client->request('POST', '/mfa/verify', [
                '_token' => $csrf,
                'mode' => 'totp',
                'code' => $validCode,
            ]);
            self::assertResponseStatusCodeSame(429);
            self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
            self::assertStringContainsString('Zu viele fehlgeschlagene MFA-Versuche', (string) $this->client->getResponse()->getContent());

            // Advance 16 minutes -> valid TOTP succeeds!
            $clock->setNow($baseTime->modify('+16 minutes'));
            $crawler = $this->client->request('GET', '/mfa/verify');
            $csrf = (string) $crawler->filter('form input[name="_token"]')->first()->attr('value');
            $validCodeAfterWindow = $totpService->computeCode($totpSecret);
            $this->client->request('POST', '/mfa/verify', [
                '_token' => $csrf,
                'mode' => 'totp',
                'code' => $validCodeAfterWindow,
            ]);
            self::assertResponseRedirects('/');
        } finally {
            $clock->reset();
        }
    }

    public function testKernelBootsWithEuropeBerlinAndDatetimeEntitiesRoundtripWithoutOffsetDrift(): void
    {
        self::assertSame('Europe/Berlin', date_default_timezone_get());

        $facility = $this->createFacility('Kita Zeitzone');
        $user = $this->createUser(
            email: 'timezone-user@example.test',
            displayName: 'Zeitzone Test',
            plainPassword: 'TimezonePassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        $berlinNow = new \DateTimeImmutable('2026-12-16 14:30:00', new \DateTimeZone('Europe/Berlin'));

        // 1. PasswordResetTokenEntity roundtrip (UTC-normalized against Berlin wall-clock)
        /** @var PasswordResetTokenRepositoryInterface $resetRepo */
        $resetRepo = static::getContainer()->get(PasswordResetTokenRepositoryInterface::class);
        $tokenHash = hash('sha256', 'timezone-roundtrip-token');
        $resetRepo->save(new PasswordResetTokenEntity(
            id: '01950000-0000-7000-8000-000000000201',
            userId: $user->getId(),
            tokenHash: $tokenHash,
            expiresAt: $berlinNow->modify('+60 minutes'),
            createdAt: $berlinNow,
        ));
        $this->entityManager->clear();

        $validToken = $resetRepo->findValidByTokenHash($tokenHash, $berlinNow->modify('+59 minutes'));
        self::assertNotNull($validToken);
        self::assertSame($berlinNow->modify('+60 minutes')->getTimestamp(), $validToken->getExpiresAt()->getTimestamp());
        self::assertNull($resetRepo->findValidByTokenHash($tokenHash, $berlinNow->modify('+61 minutes')));

        // 2. KioskDeviceEnrollmentEntity roundtrip (zero drift across Europe/Berlin and UTC lookups)
        /** @var KioskDeviceEnrollmentRepositoryInterface $enrollmentRepo */
        $enrollmentRepo = static::getContainer()->get(KioskDeviceEnrollmentRepositoryInterface::class);
        $deviceHash = hash('sha256', 'timezone-device-token');
        $expiresAtBerlin = $berlinNow->modify('+1 day');
        $enrollmentRepo->save(new KioskDeviceEnrollmentEntity(
            id: '01950000-0000-7000-8000-000000000202',
            deviceTokenHash: $deviceHash,
            facilityId: $facility->getId(),
            userId: $user->getId(),
            createdAt: $berlinNow,
            expiresAt: $expiresAtBerlin,
            lastUsedAt: $berlinNow,
        ));
        $this->entityManager->clear();

        $activeFromBerlin = $enrollmentRepo->findActiveForDeviceAndFacility($deviceHash, $facility->getId(), $expiresAtBerlin->modify('-1 minute'));
        self::assertCount(1, $activeFromBerlin);
        self::assertSame($expiresAtBerlin->getTimestamp(), $activeFromBerlin[0]->getExpiresAt()?->getTimestamp());

        $activeFromUtc = $enrollmentRepo->findActiveForDeviceAndFacility(
            $deviceHash,
            $facility->getId(),
            $expiresAtBerlin->modify('-1 minute')->setTimezone(new \DateTimeZone('UTC')),
        );
        self::assertCount(1, $activeFromUtc);
        self::assertCount(0, $enrollmentRepo->findActiveForDeviceAndFacility($deviceHash, $facility->getId(), $expiresAtBerlin->modify('+1 minute')));

        // 3. TimeRecordEntity roundtrip preserves Europe/Berlin punch wall-clock range
        /** @var TimeRecordRepositoryInterface $timeRecordRepo */
        $timeRecordRepo = static::getContainer()->get(TimeRecordRepositoryInterface::class);
        $staffId = StaffId::fromString('01950000-0000-7000-8000-000000000203');
        $workDate = new \DateTimeImmutable('2026-12-16 00:00:00', new \DateTimeZone('Europe/Berlin'));
        $startAt = new \DateTimeImmutable('2026-12-16 08:00:00', new \DateTimeZone('Europe/Berlin'));
        $endAt = new \DateTimeImmutable('2026-12-16 16:30:00', new \DateTimeZone('Europe/Berlin'));
        $interval = new TimeInterval($startAt, $endAt);
        $state = new PunchState(PunchSessionStatus::CheckedOut, [$interval], []);
        $calc = (new TrackedWorkTimeCalculator())->calculate([$interval], [], false, BreakCalculationMode::MinuteExact);

        $record = new TimeRecordEntity(
            id: '01950000-0000-7000-8000-000000000204',
            facilityId: $facility->getId(),
            staffId: $staffId,
            workDate: $workDate,
            now: $endAt,
        );
        $record->applyPunchTransition($state, $calc, $endAt);
        $timeRecordRepo->save($record);
        $this->entityManager->clear();

        $reloaded = $timeRecordRepo->findByFacilityStaffAndDate($facility->getId(), $staffId, $workDate);
        self::assertNotNull($reloaded);
        self::assertSame('2026-12-16', $reloaded->getWorkDateIso());
        $reloadedRange = $reloaded->getSegments()[0]->toTimeRange();
        self::assertNotNull($reloadedRange);
        self::assertSame('08:00', $reloadedRange->start->format());
        self::assertSame('16:30', $reloadedRange->end->format());
        self::assertSame($endAt->getTimestamp(), $reloaded->getUpdatedAt()->getTimestamp());
    }

    private function enableTimeTracking(FacilityEntity $facility): void
    {
        $facility->updateSettings(
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: $facility->getBreakCalculationMode(),
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            timeTrackingEnabled: true,
        );
        $this->entityManager->flush();
    }
}
