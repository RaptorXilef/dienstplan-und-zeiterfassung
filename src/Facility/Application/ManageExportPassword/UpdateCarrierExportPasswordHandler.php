<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageExportPassword;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Facility\Application\ManageCarriers\CarrierNotFoundException;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\Security\ExportPasswordPolicy;

final readonly class UpdateCarrierExportPasswordHandler
{
    public function __construct(
        private CarrierRepositoryInterface $carrierRepository,
        private SecretEncryptorInterface $secretEncryptor,
        private SecurityAuditRecorderInterface $auditRecorder,
        private ClockInterface $clock,
    ) {
    }

    public function setPassword(
        CarrierId $carrierId,
        string $rawPassword,
        string $rawConfirmation,
        ?AuthenticatedActorInterface $actor,
    ): void {
        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw CarrierNotFoundException::withId($carrierId);
        }

        $validated = ExportPasswordPolicy::validatePassword($rawPassword, $rawConfirmation);
        $encrypted = $this->secretEncryptor->encrypt($validated);

        $carrier->setExportZipPasswordEncrypted($encrypted, $this->clock->now());
        $this->carrierRepository->save($carrier);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'facility.export_password_updated',
            targetType: 'carrier',
            targetId: $carrier->getIdString(),
            metadata: [
                'scope' => 'carrier',
                'action' => 'set',
                'carrier_name' => $carrier->getName(),
            ],
        );
    }

    public function clearPassword(
        CarrierId $carrierId,
        ?AuthenticatedActorInterface $actor,
    ): void {
        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw CarrierNotFoundException::withId($carrierId);
        }

        $carrier->setExportZipPasswordEncrypted(null, $this->clock->now());
        $this->carrierRepository->save($carrier);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'facility.export_password_updated',
            targetType: 'carrier',
            targetId: $carrier->getIdString(),
            metadata: [
                'scope' => 'carrier',
                'action' => 'cleared',
                'carrier_name' => $carrier->getName(),
            ],
        );
    }
}
