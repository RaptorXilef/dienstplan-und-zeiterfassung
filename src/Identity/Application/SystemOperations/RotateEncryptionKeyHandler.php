<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\SecretCipherException;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class RotateEncryptionKeyHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private SecretCipherInterface $secretCipher,
        private EntityManagerInterface $entityManager,
        private SecurityAuditLogger $auditLogger,
    ) {
    }

    public function handle(RotateEncryptionKeyCommand $command): RotateEncryptionKeyResult
    {
        $usesDedicatedKey = $this->secretCipher->usesDedicatedEncryptionKey();
        $trimmedOldKey = $command->oldKey !== null ? trim($command->oldKey) : '';
        $cipher = $trimmedOldKey !== ''
            ? $this->secretCipher->withPreviousKey($trimmedOldKey)
            : $this->secretCipher;

        $users = $this->userRepository->findAllWithEncryptedTotpSecret();
        $totalInspected = count($users);

        if ($totalInspected === 0) {
            return new RotateEncryptionKeyResult(
                totalInspected: 0,
                rotatedCount: 0,
                alreadyCurrentCount: 0,
                dryRun: $command->dryRun,
                usesDedicatedEncryptionKey: $usesDedicatedKey,
            );
        }

        /** @var list<array{user: UserEntity, newCiphertext: string}> $pendingUpdates */
        $pendingUpdates = [];
        $alreadyCurrentCount = 0;

        foreach ($users as $user) {
            $encryptedSecret = $user->getTotpSecretEncrypted();
            if ($encryptedSecret === null) {
                continue;
            }

            try {
                $decrypted = $cipher->decryptWithKeyStatus($encryptedSecret);
            } catch (SecretCipherException $exception) {
                throw new SecretCipherException(sprintf('Entschluesselung fuer Benutzer-ID %s fehlgeschlagen: %s. Abbruch ohne Datenbankaenderung.', $user->getIdString(), $exception->getMessage()), 0, $exception);
            }

            if (!$decrypted->needsReEncryption) {
                ++$alreadyCurrentCount;
                continue;
            }

            $pendingUpdates[] = [
                'user' => $user,
                'newCiphertext' => $cipher->encrypt($decrypted->plaintext),
            ];
        }

        $rotatedCount = count($pendingUpdates);

        if ($command->dryRun) {
            return new RotateEncryptionKeyResult(
                totalInspected: $totalInspected,
                rotatedCount: $rotatedCount,
                alreadyCurrentCount: $alreadyCurrentCount,
                dryRun: true,
                usesDedicatedEncryptionKey: $usesDedicatedKey,
            );
        }

        $this->entityManager->wrapInTransaction(function () use (
            $pendingUpdates,
            $rotatedCount,
            $alreadyCurrentCount,
            $totalInspected,
            $command,
        ): void {
            foreach ($pendingUpdates as $update) {
                $update['user']->replaceTotpSecretEncrypted($update['newCiphertext']);
            }

            $this->entityManager->flush();

            $this->auditLogger->record(
                actor: $command->actor,
                action: SecurityAuditAction::EncryptionKeyRotated,
                targetType: 'system',
                targetId: null,
                metadata: [
                    'rotated_count' => $rotatedCount,
                    'already_current_count' => $alreadyCurrentCount,
                    'total_inspected' => $totalInspected,
                    'source' => $command->source,
                ],
            );
        });

        return new RotateEncryptionKeyResult(
            totalInspected: $totalInspected,
            rotatedCount: $rotatedCount,
            alreadyCurrentCount: $alreadyCurrentCount,
            dryRun: false,
            usesDedicatedEncryptionKey: $usesDedicatedKey,
        );
    }
}
