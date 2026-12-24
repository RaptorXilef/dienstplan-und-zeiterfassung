<?php

declare(strict_types=1);

namespace App\Identity\Application\AccountSelfService;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class ChangeOwnPasswordHandler
{
    public const int MIN_PASSWORD_LENGTH = 12;

    public function __construct(
        private UserRepositoryInterface $userRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private SecurityAuditLogger $auditLogger,
    ) {
    }

    public function handle(ChangeOwnPasswordCommand $command): void
    {
        if (!$this->passwordHasher->isPasswordValid($command->user, $command->currentPassword)) {
            throw new \InvalidArgumentException('Das eingegebene aktuelle Passwort ist nicht korrekt.');
        }

        if (mb_strlen($command->newPassword) < self::MIN_PASSWORD_LENGTH) {
            throw new \InvalidArgumentException(sprintf('Das neue Passwort muss mindestens %d Zeichen lang sein.', self::MIN_PASSWORD_LENGTH));
        }

        if ($command->newPassword !== $command->confirmNewPassword) {
            throw new \InvalidArgumentException('Die Passwortbestaetigung stimmt nicht mit dem neuen Passwort ueberein.');
        }

        if ($this->passwordHasher->isPasswordValid($command->user, $command->newPassword)) {
            throw new \InvalidArgumentException('Das neue Passwort muss sich vom aktuellen Passwort unterscheiden.');
        }

        $newHash = $this->passwordHasher->hashPassword($command->user, $command->newPassword);
        $command->user->setPasswordHash($newHash);
        $command->user->setMustChangePassword(false);
        $this->userRepository->save($command->user);

        $this->auditLogger->record(
            actor: $command->user,
            action: SecurityAuditAction::PasswordChanged,
            targetType: 'user',
            targetId: $command->user->getIdString(),
            metadata: [
                'email' => $command->user->getEmail(),
                'self_service' => true,
            ],
        );
    }
}
