<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecretRotationParticipantInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Domain\SecurityAuditAction;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class EncryptLegacyDatabaseFieldsHandler
{
    /**
     * @param iterable<SecretRotationParticipantInterface> $rotationParticipants
     */
    public function __construct(
        private SecretCipherInterface $secretCipher,
        private EntityManagerInterface $entityManager,
        private SecurityAuditLogger $auditLogger,
        #[AutowireIterator('app.secret_rotation_participant')]
        private iterable $rotationParticipants = [],
    ) {
    }

    public function handle(EncryptLegacyDatabaseFieldsCommand $command): EncryptLegacyDatabaseFieldsResult
    {
        $usesDedicatedKey = $this->secretCipher->usesDedicatedEncryptionKey();
        if (!$this->secretCipher instanceof SecretEncryptorInterface) {
            return new EncryptLegacyDatabaseFieldsResult(
                totalInspected: 0,
                encryptedCount: 0,
                alreadyEncryptedCount: 0,
                legacyPlaintextCount: 0,
                dryRun: $command->dryRun,
                usesDedicatedEncryptionKey: $usesDedicatedKey,
            );
        }

        $encryptor = $this->secretCipher;

        /** @var list<SecretRotationParticipantInterface> $participants */
        $participants = [];
        foreach ($this->rotationParticipants as $participant) {
            $participants[] = $participant;
        }

        $totalInspected = 0;
        $pendingEncryptedCount = 0;
        $alreadyEncryptedCount = 0;
        $legacyPlaintextCount = 0;

        // Always inspect all participants in dry-run mode first so any decryption error aborts cleanly.
        foreach ($participants as $participant) {
            $summary = $participant->rotateSecrets($encryptor, true);
            $totalInspected += $summary->totalInspected;
            $pendingEncryptedCount += $summary->rotatedCount;
            $alreadyEncryptedCount += $summary->alreadyCurrentCount;
            $legacyPlaintextCount += $summary->legacyPlaintextCount;
        }

        if ($command->dryRun || $pendingEncryptedCount === 0) {
            return new EncryptLegacyDatabaseFieldsResult(
                totalInspected: $totalInspected,
                encryptedCount: $pendingEncryptedCount,
                alreadyEncryptedCount: $alreadyEncryptedCount,
                legacyPlaintextCount: $legacyPlaintextCount,
                dryRun: $command->dryRun,
                usesDedicatedEncryptionKey: $usesDedicatedKey,
            );
        }

        $this->entityManager->wrapInTransaction(function () use (
            $participants,
            $encryptor,
            $pendingEncryptedCount,
            $legacyPlaintextCount,
            $alreadyEncryptedCount,
            $totalInspected,
            $command,
        ): void {
            foreach ($participants as $participant) {
                $participant->rotateSecrets($encryptor, false);
            }

            $this->entityManager->flush();

            $this->auditLogger->record(
                actor: $command->actor,
                action: SecurityAuditAction::LegacyFieldsEncrypted,
                targetType: 'system',
                targetId: null,
                metadata: [
                    'encrypted_count' => $pendingEncryptedCount,
                    'legacy_plaintext_count' => $legacyPlaintextCount,
                    'already_encrypted_count' => $alreadyEncryptedCount,
                    'total_inspected' => $totalInspected,
                    'source' => $command->source,
                ],
            );
        });

        return new EncryptLegacyDatabaseFieldsResult(
            totalInspected: $totalInspected,
            encryptedCount: $pendingEncryptedCount,
            alreadyEncryptedCount: $alreadyEncryptedCount,
            legacyPlaintextCount: $legacyPlaintextCount,
            dryRun: false,
            usesDedicatedEncryptionKey: $usesDedicatedKey,
        );
    }
}
