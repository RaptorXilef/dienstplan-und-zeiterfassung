<?php

declare(strict_types=1);

namespace App\Identity\Application\AccountSelfService;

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
