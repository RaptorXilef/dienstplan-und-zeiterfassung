<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\SystemOperations\MaintenanceAction;
use App\Identity\Application\SystemOperations\MigrationRunnerInterface;
use App\Identity\Domain\Security\RecoveryCodeGenerator;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserPasskeyEntity;
use App\Identity\Infrastructure\Security\OpenSslSecretCipher;
use App\Tests\Functional\DatabaseWebTestCase;
use App\Tests\Support\Doctrine\SqlQueryCounter;
use App\Tests\Support\SoftwareWebAuthnAuthenticator;
use App\Tests\Support\TestDatabaseCleaner;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class SystemMaintenanceWorkflowTest extends DatabaseWebTestCase
{
    public function testAdminAndLeitungReceive403OnAllSystemMaintenanceEndpoints(): void
    {
        $facility = $this->createFacility('Kita SystemAuth');
        $admin = $this->createUser(
            email: 'sys-admin@example.test',
            displayName: 'System Admin',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );
        $leitung = $this->createUser(
            email: 'sys-leitung@example.test',
            displayName: 'Kita Leitung',
            plainPassword: 'LeitungPassword123!',
            role: UserRole::Leitung,
            facilityId: $facility->getId(),
        );

        foreach ([$admin, $leitung] as $actor) {
            $this->loginUserWithMfa($actor);

            $this->client->request('GET', '/admin/system');
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('POST', '/admin/system/migrations/run');
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('POST', '/admin/system/cache/clear');
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('POST', '/admin/system/encryption-key/rotate');
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('POST', '/admin/system/encryption/encrypt-legacy');
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('POST', '/admin/system/breach-reset');
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('POST', '/admin/system/account-retention/run');
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('POST', '/admin/system/step-up/passkey/options', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

            $this->client->request('POST', '/admin/system/step-up/passkey/verify', [], [], ['CONTENT_TYPE' => 'application/json'], '{}');
            self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        }
    }

    public function testSuperAdminViewsSystemOverviewAndAllActionsRejectFailedStepUpWithAuditLogs(): void
    {
        $superAdmin = $this->createUser(
            email: 'maint-super@example.test',
            displayName: 'Maintenance Superadmin',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $plainSecret = $this->enrollTotpForUser($superAdmin);
        $this->loginUserWithMfa($superAdmin);

        $crawler = $this->client->request('GET', '/admin/system');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Systemwartung (Superadmin)');
        self::assertSelectorTextContains('body', PHP_VERSION);
        self::assertSelectorTextContains('body', 'Fallback: APP_SECRET');

        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        $validCode = $totpService->computeCode($plainSecret);

        // 1. Migrations run with wrong password -> fails cleanly
        $migrationsToken = (string) $crawler->filter('form[action="/admin/system/migrations/run"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/system/migrations/run', [
            '_token' => $migrationsToken,
            'current_password' => 'WrongPassword!',
            'totp_code' => $validCode,
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Passwort ist ungueltig');

        // 2. Cache clear without second factor -> fails cleanly
        $cacheToken = (string) $crawler->filter('form[action="/admin/system/cache/clear"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/system/cache/clear', [
            '_token' => $cacheToken,
            'current_password' => 'SuperPassword123!',
            'totp_code' => '',
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'TOTP-Code oder Ihrem Passkey');

        // 3. Encryption key rotate with invalid TOTP -> fails cleanly
        $rotateToken = (string) $crawler->filter('form[action="/admin/system/encryption-key/rotate"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/system/encryption-key/rotate', [
            '_token' => $rotateToken,
            'current_password' => 'SuperPassword123!',
            'totp_code' => '000000',
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'TOTP-Code ist ungueltig');

        // 4. Breach reset with invalid passkey proof -> fails cleanly and keeps TOTP enabled
        $breachToken = (string) $crawler->filter('form[action="/admin/system/breach-reset"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/system/breach-reset', [
            '_token' => $breachToken,
            'scope' => 'all_users',
            'confirm_breach_reset' => '1',
            'current_password' => 'SuperPassword123!',
            'step_up_passkey_token' => 'forged-invalid-proof-token',
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Passkey-Bestaetigung ist ungueltig');

        // 5. Account retention run without Step-Up -> fails cleanly and writes Step-Up failure audit entry
        $retentionToken = (string) $crawler->filter('form[action="/admin/system/account-retention/run"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/system/account-retention/run', [
            '_token' => $retentionToken,
            'current_password' => 'SuperPassword123!',
            'totp_code' => '',
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'TOTP-Code oder Ihrem Passkey');

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        self::assertTrue($userRepo->findById($superAdmin->getId())?->isTotpEnabled());

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $failedEntries = $auditRepo->findLatest(20, SecurityAuditAction::SystemMaintenanceStepUpFailed->value);
        self::assertCount(5, $failedEntries);
        self::assertCount(0, $auditRepo->findLatest(10, SecurityAuditAction::EmergencyBreachMfaReset->value));
        self::assertCount(0, $auditRepo->findLatest(10, SecurityAuditAction::EncryptionKeyRotated->value));
        self::assertCount(0, $auditRepo->findLatest(10, SecurityAuditAction::SystemCacheClearedViaBrowser->value));
        self::assertCount(0, $auditRepo->findLatest(10, SecurityAuditAction::RetentionRunExecuted->value));
    }

    public function testAccountRetentionRunWithPasswordAndFreshTotpSucceedsAndAudits(): void
    {
        $superAdmin = $this->createUser(
            email: 'retention-stepup-super@example.test',
            displayName: 'Retention Superadmin',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $plainSecret = $this->enrollTotpForUser($superAdmin);
        $this->loginUserWithMfa($superAdmin);

        $crawler = $this->client->request('GET', '/admin/system');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('#dialog-step-up-retention form[action="/admin/system/account-retention/run"] input[name="_token"]')->attr('value');

        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        $this->client->request('POST', '/admin/system/account-retention/run', [
            '_token' => $token,
            'current_password' => 'SuperPassword123!',
            'totp_code' => $totpService->computeCode($plainSecret),
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Aufbewahrungspruefung');

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        self::assertNotEmpty($auditRepo->findLatest(10, SecurityAuditAction::RetentionRunExecuted->value));
    }

    public function testEncryptionKeyRotationViaBrowserWithPasswordAndFreshTotpReEncryptsSecretsAndAudits(): void
    {
        $oldEncryptionKey = 'old-browser-rotation-key-2025';
        $oldCipher = new OpenSslSecretCipher('old-secret', $oldEncryptionKey);

        /** @var SecretCipherInterface $activeCipher */
        $activeCipher = static::getContainer()->get(SecretCipherInterface::class);
        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        /** @var RecoveryCodeGenerator $recoveryGenerator */
        $recoveryGenerator = static::getContainer()->get(RecoveryCodeGenerator::class);
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);

        $superAdmin = $this->createUser(
            email: 'rotate-browser-super@example.test',
            displayName: 'Rotate Browser Super',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $superSecret = $this->enrollTotpForUser($superAdmin);

        $targetAdmin = $this->createUser(
            email: 'rotate-target-admin@example.test',
            displayName: 'Rotate Target Admin',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );
        $targetPlainSecret = $totpService->generateSecret();
        $oldCiphertext = $oldCipher->encrypt($targetPlainSecret);
        $targetAdmin->enableTotp($oldCiphertext, $recoveryGenerator->hashCodes($recoveryGenerator->generateSet()));
        $userRepo->save($targetAdmin);

        $this->loginUserWithMfa($superAdmin);

        $crawler = $this->client->request('GET', '/admin/system');
        self::assertResponseIsSuccessful();
        $rotateToken = (string) $crawler->filter('form[action="/admin/system/encryption-key/rotate"] input[name="_token"]')->attr('value');

        $freshCode = $totpService->computeCode($superSecret);
        $this->client->request('POST', '/admin/system/encryption-key/rotate', [
            '_token' => $rotateToken,
            'old_key' => $oldEncryptionKey,
            'current_password' => 'SuperPassword123!',
            'totp_code' => $freshCode,
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Schluesselrotation erfolgreich: 1 Secret(s)/Feld(er) neu verschluesselt');

        $this->entityManager->clear();
        $reloadedTarget = $userRepo->findById($targetAdmin->getId());
        self::assertNotNull($reloadedTarget);
        $rotatedCiphertext = $reloadedTarget->getTotpSecretEncrypted();
        self::assertNotNull($rotatedCiphertext);
        self::assertNotSame($oldCiphertext, $rotatedCiphertext);

        $decrypted = $activeCipher->decryptWithKeyStatus($rotatedCiphertext);
        self::assertSame($targetPlainSecret, $decrypted->plaintext);
        self::assertFalse($decrypted->needsReEncryption);

        // Audit entry written without leaking secret
        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $entries = $auditRepo->findLatest(10, SecurityAuditAction::EncryptionKeyRotated->value);
        self::assertCount(1, $entries);
        self::assertSame('browser', $entries[0]->getMetadata()['source'] ?? null);
        self::assertStringNotContainsString($targetPlainSecret, json_encode($entries[0]->getMetadata(), JSON_THROW_ON_ERROR));

        // Replaying the exact same TOTP code on cache clear immediately fails
        $cacheCrawler = $this->client->request('GET', '/admin/system');
        $cacheToken = (string) $cacheCrawler->filter('form[action="/admin/system/cache/clear"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/system/cache/clear', [
            '_token' => $cacheToken,
            'current_password' => 'SuperPassword123!',
            'totp_code' => $freshCode,
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'bereits verwendet');
    }

    public function testCacheClearWithPasswordAndFreshTotpSucceedsAndAudits(): void
    {
        $superAdmin = $this->createUser(
            email: 'cache-super@example.test',
            displayName: 'Cache Super',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $superSecret = $this->enrollTotpForUser($superAdmin);
        $this->loginUserWithMfa($superAdmin);

        $crawler = $this->client->request('GET', '/admin/system');
        self::assertResponseIsSuccessful();
        $cacheToken = (string) $crawler->filter('form[action="/admin/system/cache/clear"] input[name="_token"]')->attr('value');

        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);

        $this->client->request('POST', '/admin/system/cache/clear', [
            '_token' => $cacheToken,
            'current_password' => 'SuperPassword123!',
            'totp_code' => $totpService->computeCode($superSecret),
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Anwendungs-Cache wurde erfolgreich geleert');

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $entries = $auditRepo->findLatest(10, SecurityAuditAction::SystemCacheClearedViaBrowser->value);
        self::assertCount(1, $entries);
    }

    public function testRunMigrationsWithPasswordAndFreshTotpSucceedsAndAudits(): void
    {
        // Rebuild test DB via real Doctrine migrations so metadata storage matches schema (as in production)
        TestDatabaseCleaner::dropAllTables($this->entityManager->getConnection());

        /** @var MigrationRunnerInterface $migrationRunner */
        $migrationRunner = static::getContainer()->get(MigrationRunnerInterface::class);
        $migrationRunner->migrateToLatest();

        $superAdmin = $this->createUser(
            email: 'migrate-super@example.test',
            displayName: 'Migrate Super',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $superSecret = $this->enrollTotpForUser($superAdmin);
        $this->loginUserWithMfa($superAdmin);

        $crawler = $this->client->request('GET', '/admin/system');
        self::assertResponseIsSuccessful();
        $migrationsToken = (string) $crawler->filter('form[action="/admin/system/migrations/run"] input[name="_token"]')->attr('value');

        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);

        $this->client->request('POST', '/admin/system/migrations/run', [
            '_token' => $migrationsToken,
            'current_password' => 'SuperPassword123!',
            'totp_code' => $totpService->computeCode($superSecret),
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Datenbank ist bereits aktuell');

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $entries = $auditRepo->findLatest(10, SecurityAuditAction::SystemMigrationsExecutedViaBrowser->value);
        self::assertCount(1, $entries);
        self::assertTrue($entries[0]->getMetadata()['already_up_to_date'] ?? false);
    }

    public function testBreachResetWithCryptographicPasskeyStepUpSucceedsConsumesProofAndAudits(): void
    {
        $facility = $this->createFacility('Kita BreachPasskey');
        $superAdmin = $this->createUser(
            email: 'breach-passkey-super@example.test',
            displayName: 'Breach Passkey Super',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $targetAdmin = $this->createUser(
            email: 'breach-target-admin@example.test',
            displayName: 'Breach Target Admin',
            plainPassword: 'AdminPassword123!',
            role: UserRole::Admin,
        );
        $employee = $this->createUser(
            email: 'breach-target-emp@example.test',
            displayName: 'Breach Target Employee',
            plainPassword: 'EmployeePassword123!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        $this->enrollTotpForUser($targetAdmin);
        $this->enrollTotpForUser($employee);

        $authenticator = new SoftwareWebAuthnAuthenticator();

        // 1. Log in SuperAdmin and register a real cryptographic Passkey
        $this->submitLoginForm($superAdmin->getEmail(), 'SuperPassword123!');
        $this->client->followRedirect();
        $securityCrawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $manageCsrfToken = (string) $securityCrawler->filter('[data-passkey-register-btn]')->attr('data-csrf-token');
        $this->client->request('POST', '/account/security/passkeys/options', [], [], [
            'HTTP_X_CSRF_TOKEN' => $manageCsrfToken,
            'HTTP_ACCEPT' => 'application/json',
        ]);
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $regOptions */
        $regOptions = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsString($regOptions['challenge']);

        $attestation = $authenticator->createAttestationCredential(
            challengeBase64Url: $regOptions['challenge'],
            rpId: 'localhost',
            origin: 'http://localhost',
            signCount: 1,
            userPresent: true,
            userVerified: true,
        );

        $this->client->request(
            'POST',
            '/account/security/passkeys/verify',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $manageCsrfToken,
            ],
            json_encode([
                'label' => 'SuperAdmin Step-Up Key',
                'credential' => $attestation,
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);

        // 2. Open /admin/system and request Passkey step-up assertion bound to breach_reset
        $systemCrawler = $this->client->request('GET', '/admin/system');
        self::assertResponseIsSuccessful();

        $stepUpCsrfToken = (string) $systemCrawler->filter('[data-step-up-passkey-btn]')->first()->attr('data-csrf-token');
        $breachFormCsrfToken = (string) $systemCrawler->filter('form[action="/admin/system/breach-reset"] input[name="_token"]')->attr('value');

        $this->client->request(
            'POST',
            '/admin/system/step-up/passkey/options',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $stepUpCsrfToken,
            ],
            json_encode(['action' => MaintenanceAction::EmergencyBreachReset->value], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $stepUpOptions */
        $stepUpOptions = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsString($stepUpOptions['challenge']);
        self::assertSame('required', $stepUpOptions['userVerification'] ?? null);

        $assertion = $authenticator->createAssertionCredential(
            challengeBase64Url: $stepUpOptions['challenge'],
            rpId: 'localhost',
            origin: 'http://localhost',
            userHandle: $superAdmin->getIdString(),
            signCount: 2,
            userPresent: true,
            userVerified: true,
        );

        $this->client->request(
            'POST',
            '/admin/system/step-up/passkey/verify',
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $stepUpCsrfToken,
            ],
            json_encode([
                'action' => MaintenanceAction::EmergencyBreachReset->value,
                'credential' => $assertion,
            ], JSON_THROW_ON_ERROR),
        );
        self::assertResponseIsSuccessful();

        /** @var array<string, mixed> $verifyPayload */
        $verifyPayload = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($verifyPayload['ok'] ?? false);
        self::assertIsString($verifyPayload['proofToken']);
        $proofToken = $verifyPayload['proofToken'];

        // 3. Execute breach reset (only_admins, keep passkeys) using Password + Passkey proof token
        $this->client->request('POST', '/admin/system/breach-reset', [
            '_token' => $breachFormCsrfToken,
            'scope' => 'only_admins',
            'confirm_breach_reset' => '1',
            'current_password' => 'SuperPassword123!',
            'step_up_passkey_token' => $proofToken,
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Notfall-MFA-Reset ausgefuehrt');

        // Verify targetAdmin TOTP was cleared, employee TOTP preserved, SuperAdmin passkey preserved
        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        /** @var UserPasskeyRepositoryInterface $passkeyRepo */
        $passkeyRepo = static::getContainer()->get(UserPasskeyRepositoryInterface::class);

        $reloadedAdmin = $userRepo->findById($targetAdmin->getId());
        self::assertNotNull($reloadedAdmin);
        self::assertFalse($reloadedAdmin->isTotpEnabled());
        self::assertNull($reloadedAdmin->getTotpSecretEncrypted());

        $reloadedEmployee = $userRepo->findById($employee->getId());
        self::assertNotNull($reloadedEmployee);
        self::assertTrue($reloadedEmployee->isTotpEnabled());
        self::assertSame(1, $passkeyRepo->countByUserId($superAdmin->getId()));

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $breachEntries = $auditRepo->findLatest(10, SecurityAuditAction::EmergencyBreachMfaReset->value);
        self::assertCount(1, $breachEntries);
        self::assertSame('admins_only', $breachEntries[0]->getMetadata()['scope'] ?? null);
        self::assertSame('browser', $breachEntries[0]->getMetadata()['source'] ?? null);

        // 4. Replaying the exact same Passkey proof token must fail (single-use consumption)
        $this->client->request('POST', '/admin/system/breach-reset', [
            '_token' => $breachFormCsrfToken,
            'scope' => 'all_users',
            'confirm_breach_reset' => '1',
            'current_password' => 'SuperPassword123!',
            'step_up_passkey_token' => $proofToken,
        ]);
        self::assertResponseRedirects('/admin/system');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'Passkey-Bestaetigung ist ungueltig');

        // Employee TOTP still untouched and failure audited
        $this->entityManager->clear();
        $reloadedEmployeeAfterReplay = $userRepo->findById($employee->getId());
        self::assertNotNull($reloadedEmployeeAfterReplay);
        self::assertTrue($reloadedEmployeeAfterReplay->isTotpEnabled());
        self::assertCount(1, $auditRepo->findLatest(10, SecurityAuditAction::SystemMaintenanceStepUpFailed->value));
    }

    public function testSystemMaintenanceIndexScalesInConstantQueriesAndGroupedPasskeyCountsAreExact(): void
    {
        $this->client->disableReboot();

        /** @var UserPasskeyRepositoryInterface $passkeyRepo */
        $passkeyRepo = static::getContainer()->get(UserPasskeyRepositoryInterface::class);
        self::assertSame([], $passkeyRepo->countGroupedByUserId(), 'Empty passkey table must return empty map.');

        $superAdmin = $this->createUser(
            email: 'maint-n1-super@example.test',
            displayName: 'Super N1',
            plainPassword: 'SuperPassword123!',
            role: UserRole::SuperAdmin,
        );
        $this->enrollTotpForUser($superAdmin);
        $this->loginUserWithMfa($superAdmin);

        $u1 = $this->createUser('maint-u1@example.test', 'User 1', 'UserPassword123!', UserRole::Admin);
        $u2 = $this->createUser('maint-u2@example.test', 'User 2', 'UserPassword123!', UserRole::Admin);
        $passkeyRepo->save(new UserPasskeyEntity(Uuid::v7()->toRfc4122(), $u1->getId(), 'cred-u1-a', '{"id":"u1a"}', 'Key U1 A', 1));
        $passkeyRepo->save(new UserPasskeyEntity(Uuid::v7()->toRfc4122(), $u1->getId(), 'cred-u1-b', '{"id":"u1b"}', 'Key U1 B', 1));
        $passkeyRepo->save(new UserPasskeyEntity(Uuid::v7()->toRfc4122(), $u2->getId(), 'cred-u2-a', '{"id":"u2a"}', 'Key U2 A', 1));

        self::assertSame(
            [$u1->getIdString() => 2, $u2->getIdString() => 1],
            $passkeyRepo->countGroupedByUserId(),
        );

        /** @var SqlQueryCounter $counter */
        $counter = static::getContainer()->get(SqlQueryCounter::class);

        $this->entityManager->clear();
        $counter->start();
        try {
            $this->client->request('GET', '/admin/system');
            self::assertResponseIsSuccessful();
        } finally {
            $counter->stop();
        }
        $qSmall = $counter->getCount();
        $htmlSmall = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('2 (3 Passkeys gesamt)', $htmlSmall);

        // Seed 6 more users (4 with passkeys) -> query count MUST stay O(1) (delta === 0)!
        for ($i = 3; $i <= 8; ++$i) {
            $extra = $this->createUser(sprintf('maint-u%d@example.test', $i), sprintf('User %d', $i), 'UserPassword123!', UserRole::Admin);
            if ($i <= 6) {
                $passkeyRepo->save(new UserPasskeyEntity(
                    Uuid::v7()->toRfc4122(),
                    $extra->getId(),
                    sprintf('cred-u%d-a', $i),
                    sprintf('{"id":"u%da"}', $i),
                    sprintf('Key U%d', $i),
                    1,
                ));
            }
        }

        $this->entityManager->clear();
        $counter->start();
        try {
            $this->client->request('GET', '/admin/system');
            self::assertResponseIsSuccessful();
        } finally {
            $counter->stop();
        }
        $qLarge = $counter->getCount();
        $htmlLarge = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('6 (7 Passkeys gesamt)', $htmlLarge);
        self::assertSame($qSmall, $qLarge, sprintf('SystemMaintenanceController::index() scaled with users (small=%d, large=%d).', $qSmall, $qLarge));
    }
}
