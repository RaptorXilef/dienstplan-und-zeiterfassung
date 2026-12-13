<?php

declare(strict_types=1);

namespace App\Tests\Functional\Identity;

use App\Contracts\Security\UserRole;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\RecoveryCodeGenerator;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserPasskeyEntity;
use App\Identity\Infrastructure\Security\OpenSslSecretCipher;
use App\Tests\Functional\DatabaseWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class EncryptionKeyRotationCommandTest extends DatabaseWebTestCase
{
    public function testRotateEncryptionKeyCommandReEncryptsSecretsWithoutBreakingTotpVerification(): void
    {
        $oldEncryptionKey = 'old-rotation-key-2025-abcdef';
        $oldCipher = new OpenSslSecretCipher('old-app-secret', $oldEncryptionKey);

        /** @var SecretCipherInterface $activeCipher */
        $activeCipher = static::getContainer()->get(SecretCipherInterface::class);
        /** @var TotpService $totpService */
        $totpService = static::getContainer()->get(TotpService::class);
        /** @var RecoveryCodeGenerator $recoveryGenerator */
        $recoveryGenerator = static::getContainer()->get(RecoveryCodeGenerator::class);
        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);

        $user = $this->createUser(
            email: 'rotate-user@example.test',
            displayName: 'Rotate User',
            plainPassword: 'RotatePassword123!',
            role: UserRole::SuperAdmin,
        );

        $plainSecret = $totpService->generateSecret();
        $oldCiphertext = $oldCipher->encrypt($plainSecret);
        $user->enableTotp(
            $oldCiphertext,
            $recoveryGenerator->hashCodes($recoveryGenerator->generateSet()),
        );
        $userRepo->save($user);

        self::assertNotNull(static::$kernel);
        $application = new Application(static::$kernel);
        $command = $application->find('app:security:rotate-encryption-key');
        $tester = new CommandTester($command);

        // 1. Dry-run inspects without modifying the DB
        $dryExit = $tester->execute([
            '--old-key' => $oldEncryptionKey,
            '--dry-run' => true,
        ]);
        self::assertSame(Command::SUCCESS, $dryExit);
        self::assertStringContainsString('Dry-Run abgeschlossen', $tester->getDisplay());

        $this->entityManager->clear();
        $afterDryRun = $userRepo->findById($user->getId());
        self::assertNotNull($afterDryRun);
        self::assertSame($oldCiphertext, $afterDryRun->getTotpSecretEncrypted());

        // 2. Actual rotation re-encrypts with the active key
        $exitCode = $tester->execute([
            '--old-key' => $oldEncryptionKey,
        ]);
        self::assertSame(Command::SUCCESS, $exitCode);
        self::assertStringContainsString('1 Secret(s) neu verschluesselt', $tester->getDisplay());

        $this->entityManager->clear();
        $reloaded = $userRepo->findById($user->getId());
        self::assertNotNull($reloaded);
        $rotatedCiphertext = $reloaded->getTotpSecretEncrypted();
        self::assertNotNull($rotatedCiphertext);
        self::assertNotSame($oldCiphertext, $rotatedCiphertext);
        self::assertStringStartsWith('v2:', $rotatedCiphertext);

        // Active cipher decrypts cleanly without needing re-encryption, and TOTP still verifies
        $decryptedStatus = $activeCipher->decryptWithKeyStatus($rotatedCiphertext);
        self::assertSame($plainSecret, $decryptedStatus->plaintext);
        self::assertFalse($decryptedStatus->needsReEncryption);

        $code = $totpService->computeCode($decryptedStatus->plaintext);
        self::assertNotNull($totpService->verifyCode($decryptedStatus->plaintext, $code));

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $entries = $auditRepo->findLatest(10, SecurityAuditAction::EncryptionKeyRotated->value);
        self::assertCount(1, $entries);
        self::assertSame(1, $entries[0]->getMetadata()['rotated_count'] ?? null);
        self::assertStringNotContainsString($plainSecret, json_encode($entries[0]->getMetadata(), JSON_THROW_ON_ERROR));
    }

    public function testEmergencyBreachResetCommandRequiresConfirmationPreservesPasskeysByDefaultAndOptionallyClearsThem(): void
    {
        $facility = $this->createFacility('Kita BreachTest');
        $admin = $this->createUser(
            email: 'breach-admin@example.test',
            displayName: 'Breach Admin',
            plainPassword: 'BreachAdminPassword1!',
            role: UserRole::Admin,
        );
        $employee = $this->createUser(
            email: 'breach-employee@example.test',
            displayName: 'Breach Employee',
            plainPassword: 'BreachEmployeePassword1!',
            role: UserRole::Mitarbeiter,
            facilityId: $facility->getId(),
        );

        $this->enrollTotpForUser($admin);
        $this->enrollTotpForUser($employee);

        /** @var UserPasskeyRepositoryInterface $passkeyRepo */
        $passkeyRepo = static::getContainer()->get(UserPasskeyRepositoryInterface::class);
        $passkeyRepo->save(new UserPasskeyEntity(
            id: '0194a3b2-c4d5-7e8f-9a0b-00000000aa01',
            userId: $admin->getId(),
            credentialId: 'cred-admin-1',
            publicKeyCredentialSourceJson: '{"publicKeyCredentialId":"cred-admin-1"}',
            label: 'Admin YubiKey',
            signCount: 0,
        ));
        $passkeyRepo->save(new UserPasskeyEntity(
            id: '0194a3b2-c4d5-7e8f-9a0b-00000000aa02',
            userId: $employee->getId(),
            credentialId: 'cred-emp-1',
            publicKeyCredentialSourceJson: '{"publicKeyCredentialId":"cred-emp-1"}',
            label: 'Employee TouchID',
            signCount: 0,
        ));

        self::assertNotNull(static::$kernel);
        $application = new Application(static::$kernel);
        $command = $application->find('app:security:emergency-breach-reset');
        $tester = new CommandTester($command);

        // 1. Missing --confirm-breach-reset must fail without altering anything
        $failedExit = $tester->execute([]);
        self::assertSame(Command::FAILURE, $failedExit);

        /** @var UserRepositoryInterface $userRepo */
        $userRepo = static::getContainer()->get(UserRepositoryInterface::class);
        self::assertTrue($userRepo->findById($admin->getId())?->isTotpEnabled());
        self::assertSame(1, $passkeyRepo->countByUserId($admin->getId()));

        // 2. --confirm-breach-reset (default: all users, preserves passkeys)
        $exitCode = $tester->execute([
            '--confirm-breach-reset' => true,
        ]);
        self::assertSame(Command::SUCCESS, $exitCode);

        $this->entityManager->clear();
        /** @var UserRepositoryInterface $userRepoAfterReset */
        $userRepoAfterReset = static::getContainer()->get(UserRepositoryInterface::class);
        $reloadedAdmin = $userRepoAfterReset->findById($admin->getId());
        $reloadedEmployee = $userRepoAfterReset->findById($employee->getId());
        self::assertNotNull($reloadedAdmin);
        self::assertNotNull($reloadedEmployee);

        self::assertFalse($reloadedAdmin->isTotpEnabled());
        self::assertNull($reloadedAdmin->getTotpSecretEncrypted());
        self::assertSame(0, $reloadedAdmin->remainingRecoveryCodeCount());
        self::assertFalse($reloadedEmployee->isTotpEnabled());
        self::assertNull($reloadedEmployee->getTotpSecretEncrypted());
        self::assertSame(0, $reloadedEmployee->remainingRecoveryCodeCount());

        // Passkeys preserved by default
        self::assertSame(1, $passkeyRepo->countByUserId($admin->getId()));
        self::assertSame(1, $passkeyRepo->countByUserId($employee->getId()));

        // 3. With --include-passkeys --only-admins: only admin passkey is removed, employee passkey stays
        $includePasskeysExit = $tester->execute([
            '--confirm-breach-reset' => true,
            '--only-admins' => true,
            '--include-passkeys' => true,
        ]);
        self::assertSame(Command::SUCCESS, $includePasskeysExit);

        self::assertSame(0, $passkeyRepo->countByUserId($admin->getId()));
        self::assertSame(1, $passkeyRepo->countByUserId($employee->getId()));

        /** @var SecurityAuditLogRepositoryInterface $auditRepo */
        $auditRepo = static::getContainer()->get(SecurityAuditLogRepositoryInterface::class);
        $entries = $auditRepo->findLatest(10, SecurityAuditAction::EmergencyBreachMfaReset->value);
        self::assertCount(2, $entries);
    }
}
