<?php

declare(strict_types=1);

namespace App\Identity\Application\PasswordReset;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Notifications\FictionalEmailCheckerInterface;
use App\Contracts\Notifications\MailOutboxPriority;
use App\Contracts\Notifications\MailTriggerType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Contracts\Notifications\OutboundMailerPortInterface;
use App\Identity\Application\Audit\SecurityAuditLogger;
use App\Identity\Application\Port\PasswordResetTokenRepositoryInterface;
use App\Identity\Application\Port\UserRepositoryInterface;
use App\Identity\Domain\PasswordResetTokenPolicy;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\PasswordResetTokenEntity;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final readonly class PasswordResetService
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
        private PasswordResetTokenRepositoryInterface $tokenRepository,
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private OutboundMailerPortInterface $outboundMailer,
        private FictionalEmailCheckerInterface $fictionalEmailChecker,
        private UserPasswordHasherInterface $passwordHasher,
        private SecurityAuditLogger $auditLogger,
        private IdGeneratorInterface $idGenerator,
        private ClockInterface $clock,
        private PasswordResetTokenPolicy $tokenPolicy = new PasswordResetTokenPolicy(),
    ) {
    }

    /**
     * @param callable(string): string $resetUrlBuilder
     */
    public function requestReset(string $rawEmail, ?string $clientIp, callable $resetUrlBuilder): void
    {
        $normalizedEmail = strtolower(trim($rawEmail));
        if ($normalizedEmail === '' || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        $user = $this->userRepository->findByEmail($normalizedEmail);
        if ($user === null || !$user->isEffectivelyActive($this->clock->now())) {
            return;
        }

        $facilityId = $user->getFacilityId();
        $carrierId = $user->carrierId();
        if ($carrierId === null && $facilityId !== null) {
            $carrierId = $this->facilityDirectory->findSummaryById($facilityId)?->carrierId;
        }

        $carrierSummary = $carrierId !== null
            ? $this->carrierDirectory->findById($carrierId)
            : null;

        if ($user->isFictionalEmail() || $this->fictionalEmailChecker->isFictionalOrNonRoutable(
            email: $user->getEmail(),
            carrierShortCode: $carrierSummary?->shortCode,
            carrierLoginDomainSuffix: $carrierSummary?->loginDomainSuffix,
        )) {
            return;
        }

        if (!$this->outboundMailer->isTriggerEnabledForScope($facilityId, $carrierId, MailTriggerType::PasswordReset)) {
            return;
        }

        $now = $this->clock->now();
        $rawToken = $this->tokenPolicy->generateRawToken();
        $tokenHash = $this->tokenPolicy->hashToken($rawToken);
        $expiresAt = $this->tokenPolicy->calculateExpiresAt($now);

        $this->tokenRepository->invalidateOpenTokensForUser($user->getId(), $now);

        $tokenEntity = new PasswordResetTokenEntity(
            id: $this->idGenerator->generateUuidV7(),
            userId: $user->getId(),
            tokenHash: $tokenHash,
            expiresAt: $expiresAt,
            createdAt: $now,
            requestedFromIp: $clientIp,
        );
        $this->tokenRepository->save($tokenEntity);

        $resetUrl = $resetUrlBuilder($rawToken);
        $textBody = $this->buildResetTextBody($user->getDisplayName(), $resetUrl);
        $htmlBody = $this->buildResetHtmlBody($user->getDisplayName(), $resetUrl);

        $sendResult = $this->outboundMailer->sendForScope(
            facilityId: $facilityId,
            carrierId: $carrierId,
            trigger: MailTriggerType::PasswordReset,
            message: new OutboundEmailMessage(
                toEmail: $user->getEmail(),
                toName: $user->getDisplayName(),
                subject: '[Dienstplan] Passwort zuruecksetzen',
                textBody: $textBody,
                htmlBody: $htmlBody,
            ),
            priority: MailOutboxPriority::High,
        );

        $this->auditLogger->record(
            actor: null,
            action: SecurityAuditAction::PasswordResetRequested,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'mail_sent' => $sendResult->success,
            ],
        );
    }

    public function isTokenValid(string $rawToken): bool
    {
        $resolved = $this->resolveValidToken($rawToken);

        return $resolved !== null;
    }

    public function completeReset(string $rawToken, string $newPassword, string $confirmPassword): void
    {
        $now = $this->clock->now();
        $tokenEntity = $this->resolveValidToken($rawToken, $now);
        if ($tokenEntity === null) {
            throw new PasswordResetTokenInvalidException('Dieser Link zum Zuruecksetzen des Passworts ist ungueltig, abgelaufen oder wurde bereits verwendet.');
        }

        if ($newPassword !== $confirmPassword) {
            throw new PasswordResetValidationException('Die beiden Passwort-Eingaben stimmen nicht ueberein.');
        }

        if (mb_strlen($newPassword) < PasswordResetTokenPolicy::MIN_PASSWORD_LENGTH) {
            throw new PasswordResetValidationException(sprintf('Das neue Passwort muss mindestens %d Zeichen lang sein.', PasswordResetTokenPolicy::MIN_PASSWORD_LENGTH));
        }

        $user = $this->userRepository->findById($tokenEntity->getUserId());
        if ($user === null || !$user->isEffectivelyActive($now)) {
            throw new PasswordResetTokenInvalidException('Dieser Link zum Zuruecksetzen des Passworts ist ungueltig oder abgelaufen.');
        }

        $user->setPasswordHash($this->passwordHasher->hashPassword($user, $newPassword));
        $user->setMustChangePassword(false);
        $this->userRepository->save($user);

        $tokenEntity->markUsed($now);
        $this->tokenRepository->save($tokenEntity);
        $this->tokenRepository->invalidateOpenTokensForUser($user->getId(), $now);

        $this->auditLogger->record(
            actor: null,
            action: SecurityAuditAction::PasswordResetCompleted,
            targetType: 'user',
            targetId: $user->getIdString(),
            metadata: [
                'mfa_preserved' => true,
            ],
        );
    }

    private function resolveValidToken(string $rawToken, ?\DateTimeImmutable $now = null): ?PasswordResetTokenEntity
    {
        if (!$this->tokenPolicy->isValidRawTokenFormat($rawToken)) {
            return null;
        }

        $effectiveNow = $now ?? $this->clock->now();
        $tokenHash = $this->tokenPolicy->hashToken($rawToken);
        $tokenEntity = $this->tokenRepository->findValidByTokenHash($tokenHash, $effectiveNow);

        if ($tokenEntity === null) {
            return null;
        }

        if ($tokenEntity->isUsed() || $this->tokenPolicy->isExpired($tokenEntity->getExpiresAt(), $effectiveNow)) {
            return null;
        }

        if (!$this->tokenPolicy->hashesMatch($tokenEntity->getTokenHash(), $tokenHash)) {
            return null;
        }

        $user = $this->userRepository->findById($tokenEntity->getUserId());
        if ($user === null || !$user->isEffectivelyActive($effectiveNow)) {
            return null;
        }

        return $tokenEntity;
    }

    private function buildResetTextBody(string $displayName, string $resetUrl): string
    {
        return implode("\n", [
            sprintf('Hallo %s,', $displayName),
            '',
            'fuer Ihr Konto bei Dienstplan & Zeiterfassung wurde ein neues Passwort angefordert.',
            '',
            'Ueber folgenden Einmal-Link koennen Sie innerhalb von 60 Minuten ein neues Passwort vergeben:',
            $resetUrl,
            '',
            'Hinweis: Ihre bestehende Zwei-Faktor-Authentifizierung (Authenticator-App / Passkeys) bleibt dabei unveraendert aktiv.',
            'Falls Sie diese Anfrage nicht selbst ausgeloest haben, koennen Sie diese E-Mail ignorieren.',
        ]);
    }

    private function buildResetHtmlBody(string $displayName, string $resetUrl): string
    {
        $escapedName = htmlspecialchars($displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $escapedUrl = htmlspecialchars($resetUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $linkBlock = str_starts_with($resetUrl, 'https://')
            ? sprintf('<p><a href="%s">Neues Passwort jetzt festlegen</a></p><p><code>%s</code></p>', $escapedUrl, $escapedUrl)
            : sprintf('<p><code>%s</code></p>', $escapedUrl);

        return sprintf(
            '<h2>Passwort zuruecksetzen</h2><p>Hallo %s,</p><p>fuer Ihr Konto bei Dienstplan &amp; Zeiterfassung wurde ein neues Passwort angefordert. Der folgende Einmal-Link ist 60 Minuten gueltig:</p>%s<p><strong>Sicherheitshinweis:</strong> Ihre bestehende Zwei-Faktor-Authentifizierung (Authenticator-App / Passkeys) bleibt unveraendert aktiv. Falls Sie diese Anfrage nicht ausgeloest haben, ignorieren Sie diese E-Mail.</p>',
            $escapedName,
            $linkBlock,
        );
    }
}
