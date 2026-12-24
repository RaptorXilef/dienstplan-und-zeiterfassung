<?php

declare(strict_types=1);

namespace App\Identity\Application\AccountSelfService;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Notifications\FictionalEmailCheckerInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class ChangeOwnEmailHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private SecurityAuditLogger $auditLogger,
        private ?FictionalEmailCheckerInterface $fictionalEmailChecker = null,
        private ?FacilityDirectoryInterface $facilityDirectory = null,
        private ?CarrierDirectoryInterface $carrierDirectory = null,
    ) {
    }

    public function handle(ChangeOwnEmailCommand $command): void
    {
        if (!$this->passwordHasher->isPasswordValid($command->user, $command->currentPassword)) {
            throw new \InvalidArgumentException('Das eingegebene aktuelle Passwort ist nicht korrekt.');
        }

        try {
            $normalizedEmail = UserEntity::normalizeEmail($command->newEmail);
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException('Bitte geben Sie eine gueltige E-Mail-Adresse ein.');
        }

        $oldEmail = $command->user->getEmail();
        if ($normalizedEmail === $oldEmail) {
            throw new \InvalidArgumentException('Die neue E-Mail-Adresse entspricht bereits Ihrer aktuellen E-Mail-Adresse.');
        }

        $existing = $this->userRepository->findByEmail($normalizedEmail);
        if ($existing !== null && !$existing->getId()->equals($command->user->getId())) {
            throw new \InvalidArgumentException('Diese E-Mail-Adresse wird bereits von einem anderen Benutzerkonto verwendet.');
        }

        $command->user->changeEmail($normalizedEmail);
        if ($this->fictionalEmailChecker !== null) {
            $carrierId = $command->user->carrierId();
            if ($carrierId === null && $command->user->getFacilityId() !== null && $this->facilityDirectory !== null) {
                $carrierId = $this->facilityDirectory->findSummaryById($command->user->getFacilityId())?->carrierId;
            }
            $carrierSummary = $carrierId !== null && $this->carrierDirectory !== null
                ? $this->carrierDirectory->findById($carrierId)
                : null;
            $command->user->setFictionalEmail($this->fictionalEmailChecker->isFictionalOrNonRoutable(
                email: $normalizedEmail,
                carrierShortCode: $carrierSummary?->shortCode,
                carrierLoginDomainSuffix: $carrierSummary?->loginDomainSuffix,
            ));
        }
        $this->userRepository->save($command->user);

        $this->auditLogger->record(
            actor: $command->user,
            action: SecurityAuditAction::EmailChanged,
            targetType: 'user',
            targetId: $command->user->getIdString(),
            metadata: [
                'old_email' => $oldEmail,
                'new_email' => $normalizedEmail,
                'self_service' => true,
            ],
        );
    }
}
