<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class EmergencyBreachResetHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private UserPasskeyRepositoryInterface $passkeyRepository,
        private EntityManagerInterface $entityManager,
        private SecurityAuditLogger $auditLogger,
    ) {
    }

    public function handle(EmergencyBreachResetCommand $command): EmergencyBreachResetResult
    {
        $allUsers = $this->userRepository->findAllOrdered();
        $targetUsers = array_values(array_filter(
            $allUsers,
            static fn (UserEntity $user): bool => !$command->onlyAdmins || $user->isSystemAdmin(),
        ));

        $scope = $command->onlyAdmins ? 'admins_only' : 'all_users';
        $totpResetCount = 0;
        $deletedPasskeysCount = 0;

        $this->entityManager->wrapInTransaction(function () use (
            $targetUsers,
            $command,
            $scope,
            &$totpResetCount,
            &$deletedPasskeysCount,
        ): void {
            foreach ($targetUsers as $user) {
                if ($user->isTotpEnabled() || $user->getTotpSecretEncrypted() !== null || $user->remainingRecoveryCodeCount() > 0) {
                    $user->resetMfaState();
                    ++$totpResetCount;
                }

                if ($command->includePasskeys) {
                    $deletedPasskeysCount += $this->passkeyRepository->deleteAllForUser($user->getId());
                }
            }

            $this->entityManager->flush();

            $this->auditLogger->record(
                actor: $command->actor,
                action: SecurityAuditAction::EmergencyBreachMfaReset,
                targetType: 'system',
                targetId: null,
                metadata: [
                    'scope' => $scope,
                    'targeted_users' => count($targetUsers),
                    'totp_reset_count' => $totpResetCount,
                    'include_passkeys' => $command->includePasskeys,
                    'deleted_passkeys_count' => $deletedPasskeysCount,
                    'source' => $command->source,
                ],
            );
        });

        return new EmergencyBreachResetResult(
            scope: $scope,
            targetedUsers: count($targetUsers),
            totpResetCount: $totpResetCount,
            includePasskeys: $command->includePasskeys,
            deletedPasskeysCount: $deletedPasskeysCount,
        );
    }
}
