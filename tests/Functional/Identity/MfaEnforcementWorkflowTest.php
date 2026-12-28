<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\Security\AuthRateLimiterInterface;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class MfaEnforcementWorkflowTest extends DatabaseWebTestCase
{
    public function testSuperAdminAndAdminWithoutMfaAreForcedToEnrollBeforeAccessingApp(): void
    {
        $this->createFacility('Kita Nord');
        $superAdmin = $this->createUser(
            email: 'super-mfa@example.test',
            displayName: 'Superadmin MFA',
            plainPassword: 'StrongPassword123!',
            role: UserRole::SuperAdmin,
        );
        $admin = $this->createUser(
            email: 'admin-mfa@example.test',
            displayName: 'Admin MFA',
            plainPassword: 'StrongPassword123!',
            role: UserRole::Admin,
        );

        // 1. Admin logs in without MFA -> blocked from / & /facilities until enrollment
        $this->submitLoginForm($admin->getEmail(), 'StrongPassword123!');
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/account/security');

        $this->client->request('GET', '/facilities');
        self::assertResponseRedirects('/account/security');

        $this->client->request('GET', '/facilities', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // Log out Admin, test SuperAdmin enrollment flow
        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.banner-warning', 'Verpflichtende MFA-Einrichtung');
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        // 2. SuperAdmin logs in without MFA -> blocked from /facilities and /admin/audit-log
        $this->submitLoginForm($superAdmin->getEmail(), 'StrongPassword123!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/account/security');

        $this->client->request('GET', '/admin/audit-log');
        self::assertResponseRedirects('/account/security');

        // 3. Start TOTP setup on /account/security
        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Authenticator-App einrichten')->form());
        self::assertResponseRedirects('/account/security');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $manualSecret = trim($crawler->filter('.mfa-secret-code')->text());
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $manualSecret);

        // 4. SVG QR endpoint returns image/svg+xml with Cache-Control: no-store
        $this->client->request('GET', '/account/security/totp/qr');
        self::assertResponseIsSuccessful();
        $contentType = (string) $this->client->getResponse()->headers->get('Content-Type');
        $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('image/svg+xml', $contentType);
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('<svg', (string) $this->client->getResponse()->getContent());

        // 5. Confirm TOTP with valid 6-digit code
        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        $validCode = $totpService->computeCode($manualSecret);

        $crawler = $this->client->request('GET', '/account/security');
        $confirmForm = $crawler->selectButton('Aktivieren & Codes erzeugen')->form([
            'code' => $validCode,
        ]);
        $this->client->submit($confirmForm);
        self::assertResponseRedirects('/account/security');

        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $recoveryCodeNodes = $crawler->filter('[data-recovery-codes-list] code');
        self::assertCount(8, $recoveryCodeNodes);
        $firstRecoveryCode = trim($recoveryCodeNodes->first()->text());

        // Recovery codes are shown only ONCE
        $this->client->request('GET', '/account/security');
        self::assertSelectorNotExists('[data-recovery-codes-list]');

        // 6. Application access is now unlocked for SuperAdmin
        $this->client->request('GET', '/facilities');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kita Nord');

        $this->client->request('GET', '/admin/audit-log');
        self::assertResponseIsSuccessful();

        // 7. Self-lockout guard: SuperAdmin with TOTP and 0 passkeys gets 403 when trying to disable TOTP
        $crawler = $this->client->request('GET', '/account/security');
        $disableToken = (string) $crawler->filter('form[action="/account/security/totp/disable"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/account/security/totp/disable', [
            '_token' => $disableToken,
            'current_password' => 'StrongPassword123!',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 8. Subsequent login requires /mfa/verify, enforces brute-force lockout after 5 failed attempts
        $crawler = $this->client->request('GET', '/facilities');
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        $this->submitLoginForm($superAdmin->getEmail(), 'StrongPassword123!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/mfa/verify');

        for ($attempt = 1; $attempt <= 5; ++$attempt) {
            $crawler = $this->client->request('GET', '/mfa/verify');
            self::assertResponseIsSuccessful();
            $this->client->submit($crawler->selectButton('Code bestaetigen')->form([
                'code' => '000000',
            ]));

            if ($attempt < 5) {
                self::assertResponseRedirects('/mfa/verify');
            } else {
                // 5th failed attempt invalidates session and redirects to /login
                self::assertResponseRedirects('/login');
            }
        }

        // Session is invalidated -> /facilities redirects to /login
        $this->client->request('GET', '/facilities');
        self::assertResponseRedirects('/login');

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $failedEntries = $auditRepo->findLatest(20, SecurityAuditAction::MfaVerificationFailed->value);
        self::assertGreaterThanOrEqual(5, count($failedEntries));

        // Reset cache-backed MFA rate limit window after verifying Step 8 lockout so Step 9 can test TOTP replay protection.
        /** @var AuthRateLimiterInterface $authRateLimiter */
        $authRateLimiter = static::getContainer()->get(AuthRateLimiterInterface::class);
        self::assertFalse($authRateLimiter->checkMfa($superAdmin->getId(), '127.0.0.1')->allowed);
        $authRateLimiter->resetMfa($superAdmin->getId(), '127.0.0.1');

        // 9. Replaying the same TOTP code used during enrollment in the same 30s window must fail
        $this->submitLoginForm($superAdmin->getEmail(), 'StrongPassword123!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/mfa/verify');

        $crawler = $this->client->request('GET', '/mfa/verify');
        $this->client->submit($crawler->selectButton('Code bestaetigen')->form([
            'code' => $validCode,
        ]));
        self::assertResponseRedirects('/mfa/verify');

        // 10. Advance time-slice (simulate next 30s window by clearing lastTotpTimeSlice to slice-1) -> valid TOTP grants access
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedSuper = $userRepo->findById($superAdmin->getId());
        self::assertNotNull($reloadedSuper);
        $reloadedSuper->recordTotpTimeSlice($totpService->currentTimeSlice() - 1);
        $userRepo->save($reloadedSuper);

        $crawler = $this->client->request('GET', '/mfa/verify');
        $this->client->submit($crawler->selectButton('Code bestaetigen')->form([
            'code' => $totpService->computeCode($manualSecret),
        ]));
        self::assertResponseRedirects('/facilities');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // 11. Recovery code works ONCE and fails on second attempt
        $crawler = $this->client->request('GET', '/facilities');
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        $this->submitLoginForm($superAdmin->getEmail(), 'StrongPassword123!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/mfa/verify');

        $crawler = $this->client->request('GET', '/mfa/verify');
        $this->client->submit($crawler->selectButton('Wiederherstellungscode einloesen')->form([
            'recovery_code' => $firstRecoveryCode,
        ]));
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/carriers');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $recoveryUsedEntries = $auditRepo->findLatest(10, SecurityAuditAction::MfaRecoveryCodeUsed->value);
        self::assertCount(1, $recoveryUsedEntries);

        // Log out & try reusing the same recovery code -> must fail
        $crawler = $this->client->request('GET', '/facilities');
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        $this->submitLoginForm($superAdmin->getEmail(), 'StrongPassword123!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/mfa/verify');

        $crawler = $this->client->request('GET', '/mfa/verify');
        $this->client->submit($crawler->selectButton('Wiederherstellungscode einloesen')->form([
            'recovery_code' => $firstRecoveryCode,
        ]));
        self::assertResponseRedirects('/mfa/verify');
    }

    public function testMitarbeiterOptionalMfaCanBeEnrolledEnforcedAndDisabledAgain(): void
    {
        $facility = $this->createFacility('Kita Sued');
        $employee = $this->createUser(
            email: 'mitarbeiter-mfa@example.test',
            displayName: 'Mitarbeiter Optional',
            plainPassword: 'EmployeePassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        // 1. Without MFA, ROLE_MITARBEITER accesses facility dashboard immediately
        $this->submitLoginForm($employee->getEmail(), 'EmployeePassword123!');
        self::assertResponseRedirects('/');
        $this->client->followRedirect();
        self::assertResponseRedirects('/facilities/'.$facility->getIdString().'/dashboard');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // 2. Voluntarily enroll TOTP on /account/security
        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Authenticator-App einrichten')->form());
        $crawler = $this->client->followRedirect();
        $secret = trim($crawler->filter('.mfa-secret-code')->text());

        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        $this->client->submit($crawler->selectButton('Aktivieren & Codes erzeugen')->form([
            'code' => $totpService->computeCode($secret),
        ]));
        self::assertResponseRedirects('/account/security');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        // 3. Next login enforces /mfa/verify
        $this->client->submit($crawler->selectButton('Abmelden')->form());
        $this->submitLoginForm($employee->getEmail(), 'EmployeePassword123!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/mfa/verify');

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloaded = $userRepo->findById($employee->getId());
        self::assertNotNull($reloaded);
        $reloaded->recordTotpTimeSlice($totpService->currentTimeSlice() - 1);
        $userRepo->save($reloaded);

        $crawler = $this->client->request('GET', '/mfa/verify');
        $this->client->submit($crawler->selectButton('Code bestaetigen')->form([
            'code' => $totpService->computeCode($secret),
        ]));
        self::assertResponseRedirects('/');

        // 4. Optional role CAN disable TOTP again cleanly
        $crawler = $this->client->request('GET', '/account/security');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('Authenticator-App deaktivieren')->form([
            'current_password' => 'EmployeePassword123!',
        ]));
        self::assertResponseRedirects('/account/security');

        $this->entityManager->clear();
        $afterDisable = $userRepo->findById($employee->getId());
        self::assertNotNull($afterDisable);
        self::assertFalse($afterDisable->isTotpEnabled());
    }

    public function testAdminCannotResetSuperAdminMfaWhileSuperAdminCanResetAdminAndLeitungMfa(): void
    {
        $facility = $this->createFacility('Kita West');
        $superAdmin = $this->createUser(
            email: 'super-reset@example.test',
            displayName: 'Superadmin Reset',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $admin = $this->createUser(
            email: 'admin-reset@example.test',
            displayName: 'Admin Reset',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );
        $leitung = $this->createUser(
            email: 'leitung-reset@example.test',
            displayName: 'Leitung Reset',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        $this->enrollTotpForUser($superAdmin);
        $this->enrollTotpForUser($admin);
        $this->enrollTotpForUser($leitung);

        // 1. ROLE_ADMIN gets 403 when attempting to reset ROLE_SUPER_ADMIN MFA
        $this->loginUserWithMfa($admin);
        $this->client->request('POST', sprintf('/accounts/%s/reset-mfa', $superAdmin->getIdString()), [
            '_token' => 'any-token',
        ]);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        // 2. ROLE_SUPER_ADMIN resets Admin's and Leitung's MFA via /accounts
        $this->loginUserWithMfa($superAdmin);
        $crawler = $this->client->request('GET', '/accounts');
        self::assertResponseIsSuccessful();

        $resetAdminAction = sprintf('/accounts/%s/reset-mfa', $admin->getIdString());
        $resetAdminToken = (string) $crawler->filter(sprintf(
            'button[data-row-dialog-target="reset-mfa-dialog"][data-row-action="%s"]',
            $resetAdminAction,
        ))->attr('data-row-csrf');
        self::assertNotSame('', $resetAdminToken);
        $this->client->request('POST', $resetAdminAction, [
            '_token' => $resetAdminToken,
        ]);
        self::assertResponseRedirects('/accounts');

        $crawler = $this->client->request('GET', '/accounts');
        $resetLeitungAction = sprintf('/accounts/%s/reset-mfa', $leitung->getIdString());
        $resetLeitungToken = (string) $crawler->filter(sprintf(
            'button[data-row-dialog-target="reset-mfa-dialog"][data-row-action="%s"]',
            $resetLeitungAction,
        ))->attr('data-row-csrf');
        self::assertNotSame('', $resetLeitungToken);
        $this->client->request('POST', $resetLeitungAction, [
            '_token' => $resetLeitungToken,
        ]);
        self::assertResponseRedirects(sprintf('/accounts?facility=%s', $facility->getIdString()));

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedAdmin = $userRepo->findById($admin->getId());
        $reloadedLeitung = $userRepo->findById($leitung->getId());
        self::assertNotNull($reloadedAdmin);
        self::assertNotNull($reloadedLeitung);
        self::assertFalse($reloadedAdmin->isTotpEnabled());
        self::assertFalse($reloadedLeitung->isTotpEnabled());

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $resetEntries = $auditRepo->findLatest(10, SecurityAuditAction::MfaAdminReset->value);
        self::assertCount(2, $resetEntries);

        // 3. Reset Admin is now forced back to /account/security to re-enroll MFA on next login
        $crawler = $this->client->request('GET', '/accounts');
        $this->client->submit($crawler->selectButton('Abmelden')->form());

        $this->submitLoginForm($admin->getEmail(), 'AdminPassword123!');
        $this->client->followRedirect();
        self::assertResponseRedirects('/account/security');
    }
}
