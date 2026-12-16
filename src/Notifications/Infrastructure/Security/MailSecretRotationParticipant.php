<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Security;

use App\Contracts\Security\SecretEncryptionException;
use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecretRotationParticipantInterface;
use App\Contracts\Security\SecretRotationSummary;
use App\Notifications\Application\Port\MailConfigurationRepositoryInterface;
use App\Notifications\Infrastructure\Persistence\Entity\MailConfigurationEntity;
use App\SharedKernel\Domain\ClockInterface;

final readonly class MailSecretRotationParticipant implements SecretRotationParticipantInterface
{
    public function __construct(
        private MailConfigurationRepositoryInterface $repository,
        private ClockInterface $clock,
    ) {
    }

    public function rotateSecrets(SecretEncryptorInterface $encryptor, bool $dryRun): SecretRotationSummary
    {
        $configs = $this->repository->findAllWithEncryptedSecrets();
        $totalInspected = count($configs);
        if ($totalInspected === 0) {
            return new SecretRotationSummary(0, 0, 0);
        }

        /** @var list<array{entity: MailConfigurationEntity, newCiphertext: string}> $pendingUpdates */
        $pendingUpdates = [];
        $alreadyCurrentCount = 0;

        foreach ($configs as $config) {
            $ciphertext = $config->getEncryptedSecretsJson();
            if ($ciphertext === null || $ciphertext === '') {
                continue;
            }

            try {
                $needsReEncryption = $encryptor->needsReEncryption($ciphertext);
                $plaintext = $encryptor->decrypt($ciphertext);
            } catch (\Throwable $exception) {
                throw new SecretEncryptionException(sprintf('Entschluesselung der E-Mail-Zugangsdaten (%s) fehlgeschlagen: %s. Abbruch ohne Datenbankaenderung.', $config->getScopeKey(), $exception->getMessage()), 0, $exception);
            }

            if (!$needsReEncryption) {
                ++$alreadyCurrentCount;
                continue;
            }

            $pendingUpdates[] = [
                'entity' => $config,
                'newCiphertext' => $encryptor->encrypt($plaintext),
            ];
        }

        if (!$dryRun && $pendingUpdates !== []) {
            $now = $this->clock->now();
            foreach ($pendingUpdates as $update) {
                $update['entity']->replaceEncryptedSecretsJson($update['newCiphertext'], $now);
            }
        }

        return new SecretRotationSummary(
            totalInspected: $totalInspected,
            rotatedCount: count($pendingUpdates),
            alreadyCurrentCount: $alreadyCurrentCount,
        );
    }
}
