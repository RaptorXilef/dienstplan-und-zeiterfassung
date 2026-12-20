<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Security;

use App\Contracts\Security\SecretEncryptionException;
use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecretRotationParticipantInterface;
use App\Contracts\Security\SecretRotationSummary;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\SharedKernel\Domain\ClockInterface;

final readonly class ExportPasswordSecretRotationParticipant implements SecretRotationParticipantInterface
{
    public function __construct(
        private CarrierRepositoryInterface $carrierRepository,
        private FacilityRepositoryInterface $facilityRepository,
        private ClockInterface $clock,
    ) {
    }

    public function rotateSecrets(SecretEncryptorInterface $encryptor, bool $dryRun): SecretRotationSummary
    {
        $carriers = $this->carrierRepository->findAllOrdered();
        $facilities = $this->facilityRepository->findAllOrdered();

        $totalInspected = 0;
        $alreadyCurrentCount = 0;

        /** @var list<array{entity: CarrierEntity, newCiphertext: string}> $pendingCarrierUpdates */
        $pendingCarrierUpdates = [];
        /** @var list<array{entity: FacilityEntity, newCiphertext: string}> $pendingFacilityUpdates */
        $pendingFacilityUpdates = [];

        foreach ($carriers as $carrier) {
            $ciphertext = $carrier->getExportZipPasswordEncrypted();
            if ($ciphertext === null || $ciphertext === '') {
                continue;
            }

            ++$totalInspected;

            try {
                $needsReEncryption = $encryptor->needsReEncryption($ciphertext);
                $plaintext = $encryptor->decrypt($ciphertext);
            } catch (\Throwable $exception) {
                throw new SecretEncryptionException(sprintf('Entschluesselung des Traeger-Export-Passworts (%s) fehlgeschlagen: %s. Abbruch ohne Datenbankaenderung.', $carrier->getIdString(), $exception->getMessage()), 0, $exception);
            }

            if (!$needsReEncryption) {
                ++$alreadyCurrentCount;
                continue;
            }

            $pendingCarrierUpdates[] = [
                'entity' => $carrier,
                'newCiphertext' => $encryptor->encrypt($plaintext),
            ];
        }

        foreach ($facilities as $facility) {
            $ciphertext = $facility->getExportZipPasswordEncrypted();
            if ($ciphertext === null || $ciphertext === '') {
                continue;
            }

            ++$totalInspected;

            try {
                $needsReEncryption = $encryptor->needsReEncryption($ciphertext);
                $plaintext = $encryptor->decrypt($ciphertext);
            } catch (\Throwable $exception) {
                throw new SecretEncryptionException(sprintf('Entschluesselung des Einrichtungs-Export-Passworts (%s) fehlgeschlagen: %s. Abbruch ohne Datenbankaenderung.', $facility->getIdString(), $exception->getMessage()), 0, $exception);
            }

            if (!$needsReEncryption) {
                ++$alreadyCurrentCount;
                continue;
            }

            $pendingFacilityUpdates[] = [
                'entity' => $facility,
                'newCiphertext' => $encryptor->encrypt($plaintext),
            ];
        }

        if (!$dryRun) {
            $now = $this->clock->now();
            foreach ($pendingCarrierUpdates as $update) {
                $update['entity']->setExportZipPasswordEncrypted($update['newCiphertext'], $now);
            }
            foreach ($pendingFacilityUpdates as $update) {
                $update['entity']->setExportZipPasswordEncrypted($update['newCiphertext'], $now);
            }
        }

        return new SecretRotationSummary(
            totalInspected: $totalInspected,
            rotatedCount: count($pendingCarrierUpdates) + count($pendingFacilityUpdates),
            alreadyCurrentCount: $alreadyCurrentCount,
        );
    }
}
