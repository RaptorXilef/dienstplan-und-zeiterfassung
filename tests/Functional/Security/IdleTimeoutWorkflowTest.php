<?php

declare(strict_types=1);

namespace App\Tests\Functional\Security;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Facility\OvertimeCalculationSource;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsCommand;
use App\Facility\Application\UpdateFacilitySettings\UpdateFacilitySettingsHandler;
use App\Identity\Application\Port\KioskDeviceEnrollmentRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Infrastructure\Persistence\Entity\KioskDeviceEnrollmentEntity;
use App\Identity\Infrastructure\Security\KioskDeviceCookieManager;
use App\Identity\Infrastructure\Security\KioskSessionRestrictionSubscriber;
use App\Identity\Infrastructure\Security\SessionIdleTimeoutSubscriber;
use App\SharedKernel\Domain\StaffId;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\MutableIdleTimeoutClock;
use Symfony\Component\BrowserKit\Cookie;

final class IdleTimeoutWorkflowTest extends DatabaseWebTestCase
{
    public function testNormalSessionIdleStatusNonExtendingExpiryAndKeepaliveWorkflow(): void
    {
        $this->client->disableReboot();

        /** @var MutableIdleTimeoutClock $idleClock */
        $idleClock = static::getContainer()->get(MutableIdleTimeoutClock::class);
        $idleClock->freeze(1_766_500_000);

        $facility = $this->createFacility('Kita Idle Normal', FacilityType::Kita, 2026);
        $leitung = $this->createUser(
            email: 'leitung-idle@example.test',
            displayName: 'Leitung Idle',
            plainPassword: 'Password12345!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $dashboardPath = sprintf('/facilities/%s/dashboard', $facility->getIdString());

        $this->submitLoginForm($leitung->getEmail(), 'Password12345!');
        self::assertResponseRedirects();

        $crawler = $this->client->request('GET', $dashboardPath);
        self::assertResponseIsSuccessful();

        // 1. Verify data-idle-* attributes, countdown pill, and warning dialog markup
        $dialog = $crawler->filter('#idle-timeout-warning-dialog[data-idle-timeout-root]');
        self::assertCount(1, $dialog);
        self::assertSame('normal', $dialog->attr('data-idle-scope'));
        self::assertSame('/session/idle-status', $dialog->attr('data-idle-status-url'));
        self::assertSame('/session/keepalive', $dialog->attr('data-idle-keepalive-url'));
        self::assertSame('900', $dialog->attr('data-idle-timeout-seconds'));
        self::assertSame('30', $dialog->attr('data-idle-warning-seconds'));
        self::assertSame('/login?reason=timeout', $dialog->attr('data-idle-redirect-url'));
        $keepaliveCsrf = (string) $dialog->attr('data-idle-keepalive-csrf');
        self::assertNotSame('', $keepaliveCsrf);

        self::assertSelectorExists('[data-idle-countdown]');
        self::assertSelectorTextContains('#idle-timeout-dialog-title', 'Sitzung laeuft in Kuerze ab');
        self::assertSelectorExists('[data-idle-stay-logged-in]');
        self::assertSelectorExists('[data-idle-logout-now]');

        // 2. GET /session/idle-status returns 200 JSON WITHOUT extending expiry
        $this->client->request('GET', '/session/idle-status', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(200);
        $cacheControl = strtolower((string) $this->client->getResponse()->headers->get('Cache-Control', ''));
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);

        /** @var array<string, mixed> $status1 */
        $status1 = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($status1['authenticated'] ?? null);
        self::assertSame(900, $status1['timeoutSeconds'] ?? null);
        self::assertSame(30, $status1['warningSeconds'] ?? null);
        self::assertSame(900, $status1['remainingSeconds'] ?? null);
        $initialExpiresAtMs = $status1['expiresAtMs'];

        // Advance 120s and call idle-status again: expiresAtMs MUST NOT move!
        $idleClock->advanceSeconds(120);
        $this->client->request('GET', '/session/idle-status', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(200);
        /** @var array<string, mixed> $status2 */
        $status2 = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($initialExpiresAtMs, $status2['expiresAtMs']);
        self::assertSame(780, $status2['remainingSeconds']);

        // 3. Advance to 80% (total 720s elapsed, 180s left) -> invalid CSRF rejected (403) without extending
        $idleClock->advanceSeconds(600);
        $this->client->request(
            'POST',
            '/session/keepalive',
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => 'invalid-csrf-token',
            ],
        );
        self::assertResponseStatusCodeSame(403);

        // Verify expiry was NOT extended by invalid CSRF
        $this->client->request('GET', '/session/idle-status', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(200);
        /** @var array<string, mixed> $statusAfterBadCsrf */
        $statusAfterBadCsrf = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($initialExpiresAtMs, $statusAfterBadCsrf['expiresAtMs']);
        self::assertSame(180, $statusAfterBadCsrf['remainingSeconds']);

        // 4. POST /session/keepalive with valid CSRF slides deadline (+900s from now)
        $this->client->request(
            'POST',
            '/session/keepalive',
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $keepaliveCsrf,
            ],
        );
        self::assertResponseStatusCodeSame(200);
        /** @var array<string, mixed> $keepalivePayload */
        $keepalivePayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($keepalivePayload['authenticated'] ?? null);
        self::assertSame(900, $keepalivePayload['remainingSeconds'] ?? null);
        self::assertGreaterThan($initialExpiresAtMs, $keepalivePayload['expiresAtMs']);

        // Survives past original 900s deadline (+300s -> 1020s since login, 600s left)
        $idleClock->advanceSeconds(300);
        $this->client->request('GET', '/session/idle-status', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(200);
        /** @var array<string, mixed> $statusAfterOriginal */
        $statusAfterOriginal = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(600, $statusAfterOriginal['remainingSeconds']);

        // 5. Advance past extended expiry -> GET /session/idle-status returns 401 JSON & invalidates
        $idleClock->advanceSeconds(601);
        $this->client->request('GET', '/session/idle-status', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(401);
        /** @var array<string, mixed> $expiredPayload */
        $expiredPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($expiredPayload['authenticated'] ?? null);
        self::assertTrue($expiredPayload['expired'] ?? null);
        self::assertSame('/login?reason=timeout', $expiredPayload['redirectUrl'] ?? null);

        // Already-expired / logged-out POST /session/keepalive also returns 401 JSON (never HTML 302)
        $this->client->request(
            'POST',
            '/session/keepalive',
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $keepaliveCsrf,
            ],
        );
        self::assertResponseStatusCodeSame(401);

        // Re-login and verify direct expired HTML request redirects to /login?reason=timeout with calm German notice
        $this->submitLoginForm($leitung->getEmail(), 'Password12345!');
        self::assertResponseRedirects();
        $this->client->request('GET', $dashboardPath);
        self::assertResponseIsSuccessful();

        $idleClock->advanceSeconds(901);
        $this->client->request('GET', $dashboardPath);
        self::assertResponseRedirects('/login?reason=timeout');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-login-timeout-notice]', SessionIdleTimeoutSubscriber::EXPIRED_MESSAGE);
    }

    public function testSuperAdminBoundsUserPreferencesAndRuntimeClamping(): void
    {
        $this->client->disableReboot();

        /** @var MutableIdleTimeoutClock $idleClock */
        $idleClock = static::getContainer()->get(MutableIdleTimeoutClock::class);
        $idleClock->freeze(1_766_600_000);

        $facility = $this->createFacility('Kita Bounds', FacilityType::Kita, 2026);
        $superAdmin = $this->createUser(
            email: 'superadmin-bounds@example.test',
            displayName: 'Superadmin Bounds',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $employee = $this->createUser(
            email: 'employee-bounds@example.test',
            displayName: 'Fachkraft Bounds',
            plainPassword: 'UserPassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        // 1. SuperAdmin updates global bounds to [45, 600], normal default = 300, kiosk default = 45, warning = 20
        $this->loginUserWithMfa($superAdmin);
        $crawler = $this->client->request('GET', '/admin/security-settings');
        self::assertResponseIsSuccessful();

        // Reject invalid bounds (min > max)
        $badForm = $crawler->selectButton('Sicherheitsrichtlinie speichern')->form([
            'idle_timeout_min_seconds' => '500',
            'idle_timeout_max_seconds' => '200',
            'idle_timeout_default_seconds' => '300',
            'kiosk_idle_timeout_default_seconds' => '300',
            'idle_warning_default_seconds' => '20',
        ]);
        $this->client->submit($badForm);
        self::assertResponseRedirects('/admin/security-settings');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', 'Untergrenze');

        // Save valid custom bounds
        $goodForm = $crawler->selectButton('Sicherheitsrichtlinie speichern')->form([
            'idle_timeout_min_seconds' => '45',
            'idle_timeout_max_seconds' => '600',
            'idle_timeout_default_seconds' => '300',
            'kiosk_idle_timeout_default_seconds' => '45',
            'idle_warning_default_seconds' => '20',
        ]);
        $this->client->submit($goodForm);
        self::assertResponseRedirects('/admin/security-settings');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Globale Sicherheitsrichtlinie');

        // 2. Employee logs in and saves valid personal timeout (120s) + warning (25s)
        $this->loginUserWithMfa($employee);
        $secCrawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#session-idle-timeout-settings', '45 bis 600 Sekunden');

        // Reject out-of-bounds value (999s > 600s)
        $badUserForm = $secCrawler->selectButton('Abmeldezeit speichern')->form([
            'idle_timeout_seconds' => '999',
            'idle_warning_seconds' => '25',
        ]);
        $this->client->submit($badUserForm);
        self::assertResponseRedirects('/account/security');
        $secCrawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', '45 und 600 Sekunden');

        // Save valid custom preference (120s / 25s)
        $goodUserForm = $secCrawler->selectButton('Abmeldezeit speichern')->form([
            'idle_timeout_seconds' => '120',
            'idle_warning_seconds' => '25',
        ]);
        $this->client->submit($goodUserForm);
        self::assertResponseRedirects('/account/security');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'effektiv: 120 Sekunden');

        // Reflected immediately in /session/idle-status (120s timeout -> dynamic warning cap 20s)
        $this->client->request('GET', '/session/idle-status', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(200);
        /** @var array<string, mixed> $userStatus */
        $userStatus = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(120, $userStatus['timeoutSeconds']);
        self::assertSame(20, $userStatus['warningSeconds']);

        // 3. SuperAdmin tightens max down to 40s -> previously saved 120s clamps at runtime to 40s and warning 25s caps dynamically to 10s!
        $this->loginUserWithMfa($superAdmin);
        $crawler = $this->client->request('GET', '/admin/security-settings');
        $tightForm = $crawler->selectButton('Sicherheitsrichtlinie speichern')->form([
            'idle_timeout_min_seconds' => '30',
            'idle_timeout_max_seconds' => '40',
            'idle_timeout_default_seconds' => '40',
            'kiosk_idle_timeout_default_seconds' => '35',
            'idle_warning_default_seconds' => '30',
        ]);
        $this->client->submit($tightForm);
        self::assertResponseRedirects('/admin/security-settings');

        $this->loginUserWithMfa($employee);
        $this->client->request('GET', '/session/idle-status', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(200);
        /** @var array<string, mixed> $clampedStatus */
        $clampedStatus = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(40, $clampedStatus['timeoutSeconds']);
        self::assertSame(10, $clampedStatus['warningSeconds']);
    }

    public function testKioskIdleTimeoutOverrideHardFirewallAndTimeoutRedirect(): void
    {
        $this->client->disableReboot();

        /** @var MutableIdleTimeoutClock $idleClock */
        $idleClock = static::getContainer()->get(MutableIdleTimeoutClock::class);
        $idleClock->freeze(1_766_700_000);

        $facility = $this->createFacility('Kita Kiosk Idle', FacilityType::Kita, 2026);
        $otherFacility = $this->createFacility('Kita Andere Kiosk', FacilityType::Kita, 2026);

        /** @var UpdateFacilitySettingsHandler $facilitySettingsHandler */
        $facilitySettingsHandler = static::getContainer()->get(UpdateFacilitySettingsHandler::class);
        $facilitySettingsHandler->handle(new UpdateFacilitySettingsCommand(
            facilityId: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationMode: BreakCalculationSetting::MinuteExact->value,
            defaultViewDetailLevel: 3,
            timeTrackingEnabled: true,
            overtimeCalculationSource: OvertimeCalculationSource::TrackedTime,
            kioskIdleTimeoutSecondsOverride: 50,
            updateKioskIdleTimeoutSecondsOverride: true,
        ));

        $staffId = StaffId::fromString('019b1000-0000-7000-8000-000000000777');
        /** @var PlanningWorkspaceRepositoryInterface $workspaceRepo */
        $workspaceRepo = static::getContainer()->get(PlanningWorkspaceRepositoryInterface::class);
        $workspaceRepo->save(new WorkspaceSnapshot(
            facilityId: $facility->getId(),
            planningYear: 2026,
            facilityName: $facility->getName(),
            facilityType: $facility->getType(),
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
            staffMembers: [
                new StaffMemberRecord(
                    id: $staffId,
                    displayName: 'Kiosk Fachkraft',
                    personnelNumber: 'K-77',
                    areaId: null,
                    isMinor: false,
                    weeklyWorkDays: 5,
                    weeklyHours: 39.0,
                    annualLeaveDays: 30.0,
                    carryoverLeaveDays: 0.0,
                    overtimeCarryoverMinutes: 0,
                    azvDays: 0.0,
                    regenerationDays: 0.0,
                    sortOrder: 0,
                    isActive: true,
                ),
            ],
        ));

        $employee = $this->createUser(
            email: 'kiosk-idle@example.test',
            displayName: 'Kiosk Fachkraft',
            plainPassword: 'Password12345!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
            linkedStaffId: $staffId,
        );

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $managedEmployee = $userRepo->findById($employee->getId()) ?? $employee;
        $managedEmployee->setKioskPinHash(password_hash('4321', PASSWORD_BCRYPT), new \DateTimeImmutable('2026-12-23 10:00:00', new \DateTimeZone('UTC')));
        $userRepo->save($managedEmployee);

        $rawDeviceToken = str_repeat('a1', 32);
        /** @var KioskDeviceEnrollmentRepositoryInterface $enrollmentRepo */
        $enrollmentRepo = static::getContainer()->get(KioskDeviceEnrollmentRepositoryInterface::class);
        $enrollmentRepo->save(new KioskDeviceEnrollmentEntity(
            id: '019b1000-0000-7000-8000-000000000778',
            deviceTokenHash: KioskDeviceCookieManager::hashToken($rawDeviceToken),
            facilityId: $facility->getId(),
            userId: $managedEmployee->getId(),
            createdAt: new \DateTimeImmutable('2026-12-23 10:00:00', new \DateTimeZone('UTC')),
            expiresAt: new \DateTimeImmutable('2027-12-23 10:00:00', new \DateTimeZone('UTC')),
        ));

        $this->client->getCookieJar()->set(new Cookie(KioskDeviceCookieManager::COOKIE_NAME, $rawDeviceToken));

        $kioskUrl = sprintf('/kiosk/%s', $facility->getIdString());
        $punchUrl = sprintf('/kiosk/%s/punch', $facility->getIdString());
        $kioskStatusUrl = sprintf('/kiosk/%s/session/idle-status', $facility->getIdString());
        $kioskKeepaliveUrl = sprintf('/kiosk/%s/session/keepalive', $facility->getIdString());

        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        self::assertResponseIsSuccessful();

        $this->client->submit($kioskCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $managedEmployee->getIdString(),
            'pin' => '4321',
        ]));
        self::assertResponseRedirects($punchUrl);

        $punchCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // 1. Verify Kiosk scope, override timeout (50s -> dynamic warning 10s), and ZERO external <a href> links
        $dialog = $punchCrawler->filter('#idle-timeout-warning-dialog[data-idle-timeout-root]');
        self::assertCount(1, $dialog);
        self::assertSame('kiosk', $dialog->attr('data-idle-scope'));
        self::assertSame($kioskStatusUrl, $dialog->attr('data-idle-status-url'));
        self::assertSame($kioskKeepaliveUrl, $dialog->attr('data-idle-keepalive-url'));
        self::assertSame('50', $dialog->attr('data-idle-timeout-seconds'));
        self::assertSame('10', $dialog->attr('data-idle-warning-seconds'));
        $kioskKeepaliveCsrf = (string) $dialog->attr('data-idle-keepalive-csrf');
        self::assertNotSame('', $kioskKeepaliveCsrf);

        self::assertSelectorExists('[data-idle-countdown]');
        $externalLinks = [];
        foreach ($punchCrawler->filter('main a[href]') as $anchor) {
            if ($anchor instanceof \DOMElement) {
                $href = $anchor->getAttribute('href');
                if ($href !== '' && !str_starts_with($href, '#')) {
                    $externalLinks[] = $href;
                }
            }
        }
        self::assertSame([], $externalLinks, 'Kiosk PIN punch page must contain ZERO external <a href> links.');

        // 2. Kiosk Hard Firewall: normal /session/* and cross-facility kiosk idle endpoints MUST return 403!
        $this->client->request('GET', '/session/idle-status', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/session/keepalive', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request(
            'GET',
            sprintf('/kiosk/%s/session/idle-status', $otherFacility->getIdString()),
            server: ['HTTP_ACCEPT' => 'application/json'],
        );
        self::assertResponseStatusCodeSame(403);

        // 3. Kiosk idle-status (non-extending) & keepalive (CSRF-protected) work cleanly
        $idleClock->advanceSeconds(20);
        $this->client->request('GET', $kioskStatusUrl, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(200);
        /** @var array<string, mixed> $kStatus */
        $kStatus = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($kStatus['authenticated'] ?? null);
        self::assertSame(50, $kStatus['timeoutSeconds']);
        self::assertSame(10, $kStatus['warningSeconds']);
        self::assertSame(30, $kStatus['remainingSeconds']);

        // Invalid CSRF on kiosk keepalive -> 403
        $this->client->request(
            'POST',
            $kioskKeepaliveUrl,
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => 'wrong-token',
            ],
        );
        self::assertResponseStatusCodeSame(403);

        // Valid CSRF extends kiosk session back to 50s
        $this->client->request(
            'POST',
            $kioskKeepaliveUrl,
            server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $kioskKeepaliveCsrf,
            ],
        );
        self::assertResponseStatusCodeSame(200);
        /** @var array<string, mixed> $kKeepalive */
        $kKeepalive = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(50, $kKeepalive['remainingSeconds']);

        // 4. Advance past 50s -> kiosk idle-status returns 401 JSON & invalidates
        $idleClock->advanceSeconds(51);
        $this->client->request('GET', $kioskStatusUrl, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(401);
        /** @var array<string, mixed> $kExpired */
        $kExpired = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($kExpired['authenticated'] ?? null);
        self::assertTrue($kExpired['expired'] ?? null);
        self::assertSame($kioskUrl.'?reason=timeout', $kExpired['redirectUrl'] ?? null);

        // Re-login and verify direct expired HTML request on /kiosk/{id}/punch redirects to /kiosk/{id}?reason=timeout with notice
        $kioskCrawler = $this->client->request('GET', $kioskUrl);
        $this->client->submit($kioskCrawler->filter('[data-kiosk-pin-form]')->form([
            'user_id' => $managedEmployee->getIdString(),
            'pin' => '4321',
        ]));
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $idleClock->advanceSeconds(51);
        $this->client->request('GET', $punchUrl);
        self::assertResponseRedirects($kioskUrl.'?reason=timeout');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-kiosk-timeout-notice]', KioskSessionRestrictionSubscriber::IDLE_EXPIRED_MESSAGE);
    }
}
