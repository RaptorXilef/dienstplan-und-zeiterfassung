<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecretRotationParticipantInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\SecretCipherException;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class RotateEncryptionKeyHandler
{
    /**
     * @param iterable<SecretRotationParticipantInterface> $rotationParticipants
     */
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private SecretCipherInterface $secretCipher,
        private EntityManagerInterface $entityManager,
        private SecurityAuditLogger $auditLogger,
        #[AutowireIterator('app.secret_rotation_participant')]
        private iterable $rotationParticipants = [],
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

        /** @var list<SecretRotationParticipantInterface> $participants */
        $participants = [];
        foreach ($this->rotationParticipants as $participant) {
            $participants[] = $participant;
        }

        $participantInspected = 0;
        $participantRotated = 0;
        $participantAlreadyCurrent = 0;
        $participantLegacyPlaintext = 0;

        if ($cipher instanceof SecretEncryptorInterface) {
            // Always run dry-run inspection across all participants first so any decryption failure aborts cleanly.
            foreach ($participants as $participant) {
                $summary = $participant->rotateSecrets($cipher, true);
                $participantInspected += $summary->totalInspected;
                $participantRotated += $summary->rotatedCount;
                $participantAlreadyCurrent += $summary->alreadyCurrentCount;
                $participantLegacyPlaintext += $summary->legacyPlaintextCount;
            }
        }

        $combinedInspected = $totalInspected + $participantInspected;
        $combinedRotated = $rotatedCount + $participantRotated;
        $combinedAlreadyCurrent = $alreadyCurrentCount + $participantAlreadyCurrent;

        if ($combinedInspected === 0) {
            return new RotateEncryptionKeyResult(
                totalInspected: 0,
                rotatedCount: 0,
                alreadyCurrentCount: 0,
                dryRun: $command->dryRun,
                usesDedicatedEncryptionKey: $usesDedicatedKey,
                legacyPlaintextCount: 0,
            );
        }

        if ($command->dryRun) {
            return new RotateEncryptionKeyResult(
                totalInspected: $combinedInspected,
                rotatedCount: $combinedRotated,
                alreadyCurrentCount: $combinedAlreadyCurrent,
                dryRun: true,
                usesDedicatedEncryptionKey: $usesDedicatedKey,
                legacyPlaintextCount: $participantLegacyPlaintext,
            );
        }

        $this->entityManager->wrapInTransaction(function () use (
            $pendingUpdates,
            $participants,
            $cipher,
            $combinedRotated,
            $combinedAlreadyCurrent,
            $combinedInspected,
            $participantLegacyPlaintext,
            $command,
        ): void {
            foreach ($pendingUpdates as $update) {
                $update['user']->replaceTotpSecretEncrypted($update['newCiphertext']);
            }

            if ($cipher instanceof SecretEncryptorInterface) {
                foreach ($participants as $participant) {
                    $participant->rotateSecrets($cipher, false);
                }
            }

            $this->entityManager->flush();

            $this->auditLogger->record(
                actor: $command->actor,
                action: SecurityAuditAction::EncryptionKeyRotated,
                targetType: 'system',
                targetId: null,
                metadata: [
                    'rotated_count' => $combinedRotated,
                    'already_current_count' => $combinedAlreadyCurrent,
                    'total_inspected' => $combinedInspected,
                    'legacy_plaintext_count' => $participantLegacyPlaintext,
                    'source' => $command->source,
                ],
            );
        });

        return new RotateEncryptionKeyResult(
            totalInspected: $combinedInspected,
            rotatedCount: $combinedRotated,
            alreadyCurrentCount: $combinedAlreadyCurrent,
            dryRun: false,
            usesDedicatedEncryptionKey: $usesDedicatedKey,
            legacyPlaintextCount: $participantLegacyPlaintext,
        );
    }
}
