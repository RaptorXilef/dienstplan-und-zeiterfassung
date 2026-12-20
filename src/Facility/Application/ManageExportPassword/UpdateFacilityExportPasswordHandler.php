<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageExportPassword;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\Security\ExportPasswordPolicy;

final readonly class UpdateFacilityExportPasswordHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private SecretEncryptorInterface $secretEncryptor,
        private SecurityAuditRecorderInterface $auditRecorder,
        private ClockInterface $clock,
    ) {
    }

    public function setPassword(
        FacilityId $facilityId,
        string $rawPassword,
        string $rawConfirmation,
        ?AuthenticatedActorInterface $actor,
    ): void {
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($facilityId);
        }

        $validated = ExportPasswordPolicy::validatePassword($rawPassword, $rawConfirmation);
        $encrypted = $this->secretEncryptor->encrypt($validated);

        $facility->setExportZipPasswordEncrypted($encrypted, $this->clock->now());
        $this->facilityRepository->save($facility);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'facility.export_password_updated',
            targetType: 'facility',
            targetId: $facility->getIdString(),
            metadata: [
                'scope' => 'facility',
                'action' => 'set',
                'facility_name' => $facility->getName(),
            ],
        );
    }

    public function clearPassword(
        FacilityId $facilityId,
        ?AuthenticatedActorInterface $actor,
    ): void {
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($facilityId);
        }

        $facility->setExportZipPasswordEncrypted(null, $this->clock->now());
        $this->facilityRepository->save($facility);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'facility.export_password_updated',
            targetType: 'facility',
            targetId: $facility->getIdString(),
            metadata: [
                'scope' => 'facility',
                'action' => 'cleared',
                'facility_name' => $facility->getName(),
            ],
        );
    }
}
