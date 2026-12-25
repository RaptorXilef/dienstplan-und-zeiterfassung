<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\StepUpActorContext;
use App\Contracts\Security\StepUpVerificationInterface;
use App\Contracts\Security\StepUpVerificationOutcome;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\SecretCipherInterface;
use App\Identity\Application\Port\UserPasskeyRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Application\SystemOperations\StepUpProofStoreInterface;
use App\Identity\Domain\Security\SecretCipherException;
use App\Identity\Domain\Security\TotpService;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\SharedKernel\Domain\ClockInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class TenantStepUpVerifier implements StepUpVerificationInterface
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private UserPasskeyRepositoryInterface $passkeyRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private TotpService $totpService,
        private SecretCipherInterface $secretCipher,
        private StepUpProofStoreInterface $proofStore,
        private SecurityAuditLogger $auditLogger,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function getActorContext(AuthenticatedActorInterface $actor): StepUpActorContext
    {
        $user = $this->userRepository->findById($actor->getActorUserId());
        if ($user === null) {
            return new StepUpActorContext(hasTotp: false, totpDigits: 6, hasPasskeys: false);
        }

        return new StepUpActorContext(
            hasTotp: $user->isTotpEnabled() && $user->getTotpSecretEncrypted() !== null,
            totpDigits: $user->getTotpDigits(),
            hasPasskeys: $this->passkeyRepository->countByUserId($user->getId()) > 0,
        );
    }

    public function verify(
        AuthenticatedActorInterface $actor,
        string $actionKey,
        string $currentPassword,
        ?string $totpCode = null,
        ?string $passkeyProofToken = null,
    ): StepUpVerificationOutcome {
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $user = $this->userRepository->findById($actor->getActorUserId());

        if ($user === null || !$user->isEffectivelyActive($now)) {
            $this->recordFailure($user, $actionKey, 'inactive_actor');

            return StepUpVerificationOutcome::failed('Ihr Benutzerkonto ist nicht aktiv.');
        }

        if ($currentPassword === '' || !$this->passwordHasher->isPasswordValid($user, $currentPassword)) {
            $this->recordFailure($user, $actionKey, 'invalid_password');

            return StepUpVerificationOutcome::failed('Das aktuelle Passwort ist ungueltig.');
        }

        $hasTotp = $user->isTotpEnabled() && $user->getTotpSecretEncrypted() !== null;
        $hasPasskeys = $this->passkeyRepository->countByUserId($user->getId()) > 0;

        if (!$hasTotp && !$hasPasskeys) {
            return StepUpVerificationOutcome::ok('password');
        }

        $trimmedPasskeyProof = trim((string) $passkeyProofToken);
        if ($trimmedPasskeyProof !== '') {
            if ($this->proofStore->consumeValidActionProof($user->getId(), $actionKey, $trimmedPasskeyProof)) {
                return StepUpVerificationOutcome::ok('passkey');
            }

            $this->recordFailure($user, $actionKey, 'invalid_passkey_proof');

            return StepUpVerificationOutcome::failed('Die Passkey-Bestaetigung ist ungueltig, abgelaufen oder gehoert zu einer anderen Aktion.');
        }

        $trimmedTotpCode = trim((string) $totpCode);
        if ($trimmedTotpCode !== '') {
            $encryptedSecret = $user->getTotpSecretEncrypted();
            if (!$hasTotp || $encryptedSecret === null) {
                $this->recordFailure($user, $actionKey, 'totp_not_enabled');

                return StepUpVerificationOutcome::failed('Fuer Ihr Konto ist keine Authenticator-App (TOTP) aktiv. Bitte bestaetigen Sie per Passkey.');
            }

            try {
                $secret = $this->secretCipher->decrypt($encryptedSecret);
            } catch (SecretCipherException) {
                $this->recordFailure($user, $actionKey, 'totp_decrypt_failed');

                return StepUpVerificationOutcome::failed('Das gespeicherte TOTP-Secret konnte nicht entschluesselt werden.');
            }

            $matchedSlice = $this->totpService->verifyCode(
                base32Secret: $secret,
                code: $trimmedTotpCode,
                lastUsedTimeSlice: $user->getLastTotpTimeSlice(),
                config: $user->getTotpConfig(),
            );

            if ($matchedSlice === null) {
                $this->recordFailure($user, $actionKey, 'invalid_totp_code');

                return StepUpVerificationOutcome::failed('Der eingegebene TOTP-Code ist ungueltig oder wurde bereits verwendet.');
            }

            $user->recordTotpTimeSlice($matchedSlice);
            $this->userRepository->save($user);

            return StepUpVerificationOutcome::ok('totp');
        }

        $this->recordFailure($user, $actionKey, 'missing_second_factor');

        return StepUpVerificationOutcome::failed('Bitte bestaetigen Sie die Aktion zusaetzlich mit einem frischen TOTP-Code oder Ihrem Passkey.');
    }

    private function recordFailure(?UserEntity $actor, string $actionKey, string $reason): void
    {
        $this->auditLogger->record(
            actor: $actor,
            action: SecurityAuditAction::MailStepUpFailed,
            targetType: 'mail_configuration',
            targetId: null,
            metadata: [
                'action_key' => $actionKey,
                'reason' => $reason,
            ],
        );
    }
}
