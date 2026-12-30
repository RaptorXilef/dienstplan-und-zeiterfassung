<?php

declare(strict_types=1);

namespace App\Identity\Application\SystemOperations;

use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\Security\SecretCipherException;
use App\Identity\Domain\Security\StepUpAuthenticationException;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class StepUpAuthenticator
{
    public function __construct(
        private UserPasswordHasherInterface $passwordHasher,
        private TotpService $totpService,
        private SecretCipherInterface $secretCipher,
        private UserRepositoryInterface $userRepository,
        private StepUpProofStoreInterface $proofStore,
        private SecurityAuditLogger $auditLogger,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function verify(
        UserEntity $actor,
        MaintenanceAction $action,
        string $currentPassword,
        ?string $totpCode = null,
        ?string $passkeyProofToken = null,
    ): StepUpMethod {
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if (!$actor->isEffectivelyActive($now) || !$actor->isSuperAdmin()) {
            $this->recordFailure($actor, $action, 'not_active_super_admin');

            throw new StepUpAuthenticationException('Nur aktive Superadmins duerfen Systemwartungsaktionen ausfuehren.');
        }

        if ($currentPassword === '' || !$this->passwordHasher->isPasswordValid($actor, $currentPassword)) {
            $this->recordFailure($actor, $action, 'invalid_password');

            throw new StepUpAuthenticationException('Das aktuelle Passwort ist ungueltig.');
        }

        $trimmedPasskeyProof = trim((string) $passkeyProofToken);
        $trimmedTotpCode = trim((string) $totpCode);

        if ($trimmedPasskeyProof !== '') {
            if ($this->proofStore->consumeValidProof($actor->getId(), $action, $trimmedPasskeyProof)) {
                return StepUpMethod::Passkey;
            }

            $this->recordFailure($actor, $action, 'invalid_passkey_proof');

            throw new StepUpAuthenticationException('Die Passkey-Bestaetigung ist ungueltig, abgelaufen oder gehoert zu einer anderen Aktion.');
        }

        if ($trimmedTotpCode !== '') {
            $encryptedSecret = $actor->getTotpSecretEncrypted();
            if (!$actor->isTotpEnabled() || $encryptedSecret === null) {
                $this->recordFailure($actor, $action, 'totp_not_enabled');

                throw new StepUpAuthenticationException('Fuer Ihr Konto ist keine Authenticator-App (TOTP) aktiv. Bitte bestaetigen Sie per Passkey.');
            }

            try {
                $secret = $this->secretCipher->decrypt($encryptedSecret);
            } catch (SecretCipherException $e) {
                $this->recordFailure($actor, $action, 'totp_decrypt_failed');

                throw new StepUpAuthenticationException('Das gespeicherte TOTP-Secret konnte nicht entschlusselt werden.', previous: $e);
            }

            $matchedSlice = $this->totpService->verifyCode(
                base32Secret: $secret,
                code: $trimmedTotpCode,
                lastUsedTimeSlice: $actor->getLastTotpTimeSlice(),
                config: $actor->getTotpConfig(),
            );

            if ($matchedSlice === null) {
                $this->recordFailure($actor, $action, 'invalid_totp_code');

                throw new StepUpAuthenticationException('Der eingegebene TOTP-Code ist ungueltig oder wurde bereits verwendet.');
            }

            $actor->recordTotpTimeSlice($matchedSlice);
            $this->userRepository->save($actor);

            return StepUpMethod::Totp;
        }

        $this->recordFailure($actor, $action, 'missing_second_factor');

        throw new StepUpAuthenticationException('Bitte bestaetigen Sie die Aktion zusaetzlich mit einem frischen TOTP-Code oder Ihrem Passkey.');
    }

    private function recordFailure(UserEntity $actor, MaintenanceAction $action, string $reason): void
    {
        $this->auditLogger->record(
            actor: $actor,
            action: SecurityAuditAction::SystemMaintenanceStepUpFailed,
            targetType: 'system',
            targetId: null,
            metadata: [
                'maintenance_action' => $action->value,
                'reason' => $reason,
            ],
        );
    }
}
