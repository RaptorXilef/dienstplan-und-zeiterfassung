<?php

declare(strict_types=1);

namespace App\Identity\Application\AccountSelfService;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Notifications\FictionalEmailCheckerInterface;
use App\Contracts\Notifications\MailOutboxPriority;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Contracts\Notifications\OutboundMailerPortInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\EmailChangeTokenPolicy;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\UserEntity;
use App\Identity\Infrastructure\Security\EmailChangeRateLimiter;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class ChangeOwnEmailHandler
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private UserPasswordHasherInterface $passwordHasher,
        private SecurityAuditLogger $auditLogger,
        private OutboundMailerPortInterface $outboundMailer,
        private FictionalEmailCheckerInterface $fictionalEmailChecker,
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private EmailChangeRateLimiter $rateLimiter,
        private ClockInterface $clock,
        private EmailChangeTokenPolicy $tokenPolicy = new EmailChangeTokenPolicy(),
    ) {
    }

    public function handle(ChangeOwnEmailCommand $command): string
    {
        $user = $command->user;
        if (!$this->passwordHasher->isPasswordValid($user, $command->currentPassword)) {
            throw new \InvalidArgumentException('Das eingegebene aktuelle Passwort ist nicht korrekt.');
        }

        try {
            $normalizedEmail = UserEntity::normalizeEmail($command->newEmail);
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException('Bitte geben Sie eine gueltige E-Mail-Adresse ein.', previous: $e);
        }

        $oldEmail = $user->getEmail();
        if ($normalizedEmail === $oldEmail) {
            throw new \InvalidArgumentException('Die neue E-Mail-Adresse entspricht bereits Ihrer aktuellen E-Mail-Adresse.');
        }

        [$facilityId, $carrierId, $isSystemActor] = $this->resolveMailScope($user);
        $carrierSummary = $carrierId !== null
            ? $this->carrierDirectory->findById($carrierId)
            : null;

        if ($this->fictionalEmailChecker->isFictionalOrNonRoutable(
            email: $normalizedEmail,
            carrierShortCode: $carrierSummary?->shortCode,
            carrierLoginDomainSuffix: $carrierSummary?->loginDomainSuffix,
        )) {
            throw new \InvalidArgumentException('Fuer die E-Mail-Aenderung muss eine echte, zustellbare E-Mail-Adresse angegeben werden. Fiktive oder reservierte Login-Domains koennen nicht per Bestaetigungslink geprueft werden.');
        }

        $now = $this->clock->now();
        $this->assertEmailAvailable($normalizedEmail, $user, $now);

        $mailStatus = $this->outboundMailer->resolveEffectiveStatus($facilityId, $carrierId, $isSystemActor);
        if (!$mailStatus->enabled) {
            throw new \InvalidArgumentException('Aktuell ist kein aktiver E-Mail-Ausgang konfiguriert, daher kann keine Bestaetigungs-E-Mail gesendet werden. Bitte wenden Sie sich an Ihre Einrichtungsleitung oder Administration.');
        }

        $rateLimitError = $this->rateLimiter->consumeQuota($user->getId(), enforceResendCooldown: false);
        if ($rateLimitError !== null) {
            throw new \InvalidArgumentException($rateLimitError);
        }

        $rawToken = $this->tokenPolicy->generateRawToken();
        $tokenHash = $this->tokenPolicy->hashToken($rawToken);
        $expiresAt = $this->tokenPolicy->calculateExpiresAt($now);
        $confirmUrl = ($command->confirmUrlBuilder)($rawToken);

        $sendResult = $this->outboundMailer->sendForScope(
            facilityId: $facilityId,
            carrierId: $carrierId,
            trigger: null,
            message: $this->buildConfirmationMessage($user, $normalizedEmail, $confirmUrl),
            isSystemLevelMail: $isSystemActor,
            priority: MailOutboxPriority::High,
        );

        if (!$sendResult->success) {
            throw new \InvalidArgumentException(sprintf('Die Bestaetigungs-E-Mail konnte nicht versendet werden (%s). Ihre aktuelle E-Mail-Adresse bleibt unveraendert.', $sendResult->errorMessage ?? 'Unbekannter Versandfehler'));
        }

        $user->requestEmailChange($normalizedEmail, $tokenHash, $expiresAt);
        $this->userRepository->save($user);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::EmailChangeRequested,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'old_email' => $oldEmail,
                'pending_email' => $normalizedEmail,
                'was_fictional' => $user->isFictionalEmail(),
                'expires_at' => $expiresAt->format(\DateTimeInterface::ATOM),
                'resend' => false,
            ],
        );

        return $normalizedEmail;
    }

    /**
     * @param \Closure(string): string $confirmUrlBuilder
     */
    public function resend(UserEntity $user, \Closure $confirmUrlBuilder): string
    {
        $pendingEmail = $user->getPendingEmail();
        if ($pendingEmail === null || !$user->hasPendingEmailChange()) {
            throw new \InvalidArgumentException('Es liegt aktuell keine ausstehende E-Mail-Aenderung vor.');
        }

        [$facilityId, $carrierId, $isSystemActor] = $this->resolveMailScope($user);
        $now = $this->clock->now();
        $this->assertEmailAvailable($pendingEmail, $user, $now);

        $mailStatus = $this->outboundMailer->resolveEffectiveStatus($facilityId, $carrierId, $isSystemActor);
        if (!$mailStatus->enabled) {
            throw new \InvalidArgumentException('Aktuell ist kein aktiver E-Mail-Ausgang konfiguriert, daher kann der Bestaetigungslink derzeit nicht erneut gesendet werden.');
        }

        $rateLimitError = $this->rateLimiter->consumeQuota($user->getId(), enforceResendCooldown: true);
        if ($rateLimitError !== null) {
            throw new \InvalidArgumentException($rateLimitError);
        }

        $rawToken = $this->tokenPolicy->generateRawToken();
        $tokenHash = $this->tokenPolicy->hashToken($rawToken);
        $expiresAt = $this->tokenPolicy->calculateExpiresAt($now);
        $confirmUrl = $confirmUrlBuilder($rawToken);

        $sendResult = $this->outboundMailer->sendForScope(
            facilityId: $facilityId,
            carrierId: $carrierId,
            trigger: null,
            message: $this->buildConfirmationMessage($user, $pendingEmail, $confirmUrl),
            isSystemLevelMail: $isSystemActor,
            priority: MailOutboxPriority::High,
        );

        if (!$sendResult->success) {
            throw new \InvalidArgumentException(sprintf('Der Bestaetigungslink konnte nicht erneut versendet werden (%s).', $sendResult->errorMessage ?? 'Unbekannter Versandfehler'));
        }

        $user->requestEmailChange($pendingEmail, $tokenHash, $expiresAt);
        $this->userRepository->save($user);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::EmailChangeRequested,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'old_email' => $user->getEmail(),
                'pending_email' => $pendingEmail,
                'was_fictional' => $user->isFictionalEmail(),
                'expires_at' => $expiresAt->format(\DateTimeInterface::ATOM),
                'resend' => true,
            ],
        );

        return $pendingEmail;
    }

    public function cancel(UserEntity $user): bool
    {
        $pendingEmail = $user->getPendingEmail();
        if ($pendingEmail === null && !$user->hasPendingEmailChange()) {
            return false;
        }

        $user->clearPendingEmailChange();
        $this->userRepository->save($user);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::EmailChangeCancelled,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'cancelled_pending_email' => $pendingEmail,
            ],
        );

        return true;
    }

    public function findValidPendingUser(string $rawToken): ?UserEntity
    {
        if (!$this->tokenPolicy->isValidRawTokenFormat($rawToken)) {
            return null;
        }

        $now = $this->clock->now();
        $tokenHash = $this->tokenPolicy->hashToken($rawToken);
        $user = $this->userRepository->findByPendingEmailTokenHash($tokenHash);

        if ($user === null || !$user->hasPendingEmailChange() || !$user->isEffectivelyActive($now)) {
            return null;
        }

        $storedHash = $user->getPendingEmailTokenHash();
        $expiresAt = $user->getPendingEmailExpiresAt();
        if ($storedHash === null || $expiresAt === null) {
            return null;
        }

        if (!$this->tokenPolicy->hashesMatch($storedHash, $tokenHash)) {
            return null;
        }

        if ($this->tokenPolicy->isExpired($expiresAt, $now)) {
            return null;
        }

        return $user;
    }

    public function confirm(string $rawToken): UserEntity
    {
        $user = $this->findValidPendingUser($rawToken);
        if ($user === null) {
            throw new \InvalidArgumentException('Dieser Bestaetigungslink ist ungueltig, abgelaufen oder wurde bereits verwendet.');
        }

        $pendingEmail = $user->getPendingEmail();
        if ($pendingEmail === null) {
            throw new \InvalidArgumentException('Dieser Bestaetigungslink ist ungueltig oder wurde bereits verwendet.');
        }

        $existing = $this->userRepository->findByEmail($pendingEmail);
        if ($existing !== null && !$existing->getId()->equals($user->getId())) {
            throw new \InvalidArgumentException('Diese E-Mail-Adresse wird inzwischen bereits von einem anderen Benutzerkonto verwendet.');
        }

        $oldEmail = $user->getEmail();
        $wasFictional = $user->isFictionalEmail();
        $newEmail = $user->confirmPendingEmailChange();
        $this->userRepository->save($user);

        $this->auditLogger->record(
            actor: $user,
            action: SecurityAuditAction::EmailChanged,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'old_email' => $oldEmail,
                'new_email' => $newEmail,
                'self_service' => true,
                'double_opt_in' => true,
                'was_fictional' => $wasFictional,
            ],
        );

        return $user;
    }

    private function assertEmailAvailable(string $normalizedEmail, UserEntity $currentUser, \DateTimeImmutable $now): void
    {
        $existing = $this->userRepository->findByEmail($normalizedEmail);
        if ($existing !== null && !$existing->getId()->equals($currentUser->getId())) {
            throw new \InvalidArgumentException('Diese E-Mail-Adresse wird bereits von einem anderen Benutzerkonto verwendet.');
        }

        $pendingOwner = $this->userRepository->findActiveByPendingEmail($normalizedEmail, $now);
        if ($pendingOwner !== null && !$pendingOwner->getId()->equals($currentUser->getId())) {
            throw new \InvalidArgumentException('Fuer diese E-Mail-Adresse liegt bereits eine ausstehende Aenderung eines anderen Kontos vor.');
        }
    }

    /**
     * @return array{0: ?FacilityId, 1: ?CarrierId, 2: bool}
     */
    private function resolveMailScope(UserEntity $user): array
    {
        $facilityId = $user->getFacilityId();
        $carrierId = $user->carrierId();
        if ($carrierId === null && $facilityId !== null) {
            $carrierId = $this->facilityDirectory->findSummaryById($facilityId)?->carrierId;
        }

        $isSystemActor = $facilityId === null && $carrierId === null;

        return [$facilityId, $carrierId, $isSystemActor];
    }

    private function buildConfirmationMessage(
        UserEntity $user,
        string $pendingEmail,
        string $confirmUrl,
    ): OutboundEmailMessage {
        $displayName = $user->getDisplayName();
        $currentEmail = $user->getEmail();
        $escapedName = htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedCurrent = htmlspecialchars($currentEmail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedPending = htmlspecialchars($pendingEmail, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedUrl = htmlspecialchars($confirmUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $fictionalNoteText = $user->isFictionalEmail()
            ? "\nHinweis: Mit der Bestaetigung wird Ihr Konto von der bisherigen fiktiven Login-Adresse auf diese echte E-Mail-Adresse umgestellt. Danach stehen E-Mail-Benachrichtigungen und Passwort-Reset zur Verfuegung."
            : '';

        $textBody = implode("\n", [
            sprintf('Hallo %s,', $displayName),
            '',
            sprintf('fuer Ihr Benutzerkonto (%s) bei Dienstplan & Zeiterfassung wurde eine Aenderung der E-Mail-Adresse auf "%s" angefordert.', $currentEmail, $pendingEmail),
            '',
            'Bitte bestaetigen Sie Ihre neue E-Mail-Adresse innerhalb von 24 Stunden ueber folgenden Link:',
            $confirmUrl,
            $fictionalNoteText,
            '',
            'Bis zur Bestaetigung bleibt Ihre bisherige Anmelde-Adresse unveraendert aktiv.',
            'Falls Sie diese Aenderung nicht selbst angefordert haben, koennen Sie diese E-Mail ignorieren.',
        ]);

        $linkBlock = str_starts_with($confirmUrl, 'https://') || str_starts_with($confirmUrl, 'http://')
            ? sprintf('<p><a href="%s">Neue E-Mail-Adresse jetzt bestaetigen</a></p><p><code>%s</code></p>', $escapedUrl, $escapedUrl)
            : sprintf('<p><code>%s</code></p>', $escapedUrl);

        $fictionalNoteHtml = $user->isFictionalEmail()
            ? '<p><strong>Hinweis:</strong> Mit der Bestaetigung wird Ihr Konto von der bisherigen fiktiven Login-Adresse auf diese echte E-Mail-Adresse umgestellt. Danach stehen E-Mail-Benachrichtigungen und Passwort-Reset zur Verfuegung.</p>'
            : '';

        $htmlBody = sprintf(
            '<h2>Neue E-Mail-Adresse bestaetigen</h2><p>Hallo %s,</p><p>fuer Ihr Benutzerkonto (<code>%s</code>) bei <strong>Dienstplan &amp; Zeiterfassung</strong> wurde eine Aenderung der E-Mail-Adresse auf <strong>%s</strong> angefordert.</p><p>Bitte bestaetigen Sie die neue Adresse innerhalb von 24 Stunden ueber folgenden Link:</p>%s%s<p>Bis zur Bestaetigung bleibt Ihre bisherige Anmelde-Adresse unveraendert aktiv. Falls Sie diese Aenderung nicht angefordert haben, ignorieren Sie diese E-Mail.</p>',
            $escapedName,
            $escapedCurrent,
            $escapedPending,
            $linkBlock,
            $fictionalNoteHtml,
        );

        return new OutboundEmailMessage(
            toEmail: $pendingEmail,
            toName: $displayName,
            subject: '[Dienstplan] Neue E-Mail-Adresse bestaetigen',
            textBody: $textBody,
            htmlBody: $htmlBody,
        );
    }
}
