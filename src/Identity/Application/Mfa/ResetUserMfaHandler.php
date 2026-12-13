<?php

declare(strict_types=1);

namespace App\Identity\Application\Mfa;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\PrivilegeEscalationException;
use App\Identity\Domain\Security\MfaEnforcementPolicy;
use App\Identity\Domain\SecurityAuditAction;

final readonly class ResetUserMfaHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private UserPasskeyRepositoryInterface $passkeyRepository,
        private SecurityAuditLogger $auditLogger,
        private MfaEnforcementPolicy $mfaEnforcementPolicy = new MfaEnforcementPolicy(),
    ) {
    }

    public function handle(ResetUserMfaCommand $command): void
    {
        $targetUser = $this->userRepository->findById($command->targetUserId);
        if ($targetUser === null) {
            throw new \InvalidArgumentException(sprintf('User "%s" was not found.', $command->targetUserId->toString()));
        }

        if ($targetUser->getId()->equals($command->actor->getActorUserId())) {
            throw new \InvalidArgumentException('Die eigene Zwei-Faktor-Authentifizierung kann nicht ueber die Benutzerverwaltung zurueckgesetzt werden.');
        }

        if (!$this->mfaEnforcementPolicy->canResetUserMfa($command->actor, $targetUser->highestRole())) {
            throw new PrivilegeEscalationException('Keine Berechtigung zum Zuruecksetzen der MFA fuer dieses Benutzerkonto.');
        }

        $hadTotp = $targetUser->isTotpEnabled();
        $targetUser->resetMfaState();
        $this->userRepository->save($targetUser);
        $deletedPasskeys = $this->passkeyRepository->deleteAllForUser($targetUser->getId());

        $this->auditLogger->record(
            actor: $command->actor,
            action: SecurityAuditAction::MfaAdminReset,
            targetType: 'user',
            targetId: $targetUser->getIdString(),
            metadata: [
                'email' => $targetUser->getEmail(),
                'role' => $targetUser->highestRole()->value,
                'had_totp' => $hadTotp,
                'deleted_passkeys' => $deletedPasskeys,
            ],
        );
    }
}
