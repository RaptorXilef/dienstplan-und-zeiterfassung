<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Persistence\Entity;

use App\Contracts\Notifications\MailOutboxPriority;
use App\Contracts\Notifications\MailOutboxStatus;
use App\Contracts\Notifications\MailScopeType;
use App\Contracts\Notifications\OutboundEmailMessage;
use App\Contracts\Security\EncryptedField;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'mail_outbox')]
#[ORM\Index(name: 'idx_mail_outbox_poll', columns: ['status', 'mail_config_id', 'next_attempt_at', 'priority', 'created_at'])]
#[ORM\Index(name: 'idx_mail_outbox_rate_limit', columns: ['mail_config_id', 'status', 'sent_at'])]
#[ORM\Index(name: 'idx_mail_outbox_stale_lock', columns: ['status', 'locked_at'])]
#[ORM\Index(name: 'idx_mail_outbox_cleanup', columns: ['status', 'created_at'])]
class MailOutboxEntity
{
    public const int DEFAULT_MAX_ATTEMPTS = 5;

    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'mail_config_id', type: Types::STRING, length: 36)]
    private string $mailConfigId;

    #[ORM\Column(name: 'scope_type', type: Types::STRING, length: 32, enumType: MailScopeType::class)]
    private MailScopeType $scopeType;

    #[ORM\Column(name: 'scope_target_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $scopeTargetId;

    #[ORM\Column(name: 'recipient_email', type: Types::STRING, length: 180)]
    private string $recipientEmail;

    #[ORM\Column(name: 'recipient_name', type: Types::STRING, length: 120, nullable: true)]
    private ?string $recipientName;

    #[ORM\Column(name: 'reply_to_email', type: Types::STRING, length: 180, nullable: true)]
    private ?string $replyToEmail;

    #[ORM\Column(name: 'subject', type: Types::STRING, length: 255)]
    private string $subject;

    #[ORM\Column(name: 'body_text', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $bodyText;

    #[ORM\Column(name: 'body_html', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $bodyHtml;

    #[ORM\Column(name: 'priority', type: Types::INTEGER, options: ['default' => MailOutboxPriority::Normal->value])]
    private int $priority;

    #[ORM\Column(name: 'status', type: Types::STRING, length: 16, enumType: MailOutboxStatus::class, options: ['default' => MailOutboxStatus::Pending->value])]
    private MailOutboxStatus $status = MailOutboxStatus::Pending;

    #[ORM\Column(name: 'attempts', type: Types::INTEGER, options: ['default' => 0])]
    private int $attempts = 0;

    #[ORM\Column(name: 'max_attempts', type: Types::INTEGER, options: ['default' => self::DEFAULT_MAX_ATTEMPTS])]
    private int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS;

    #[ORM\Column(name: 'next_attempt_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $nextAttemptAt;

    #[ORM\Column(name: 'locked_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lockedAt = null;

    #[ORM\Column(name: 'sent_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    #[ORM\Column(name: 'last_error', type: Types::STRING, length: 500, nullable: true)]
    private ?string $lastError = null;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        string $mailConfigId,
        MailScopeType $scopeType,
        ?string $scopeTargetId,
        string $recipientEmail,
        ?string $recipientName,
        ?string $replyToEmail,
        string $subject,
        string $bodyText,
        ?string $bodyHtml,
        MailOutboxPriority $priority,
        \DateTimeImmutable $now,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
    ) {
        $this->id = $id;
        $this->mailConfigId = $mailConfigId;
        $this->scopeType = $scopeType;
        $this->scopeTargetId = $scopeTargetId !== null && trim($scopeTargetId) !== '' ? trim($scopeTargetId) : null;
        $this->recipientEmail = mb_substr(trim($recipientEmail), 0, 180);
        $trimmedName = $recipientName !== null ? trim($recipientName) : '';
        $this->recipientName = $trimmedName !== '' ? mb_substr($trimmedName, 0, 120) : null;
        $trimmedReplyTo = $replyToEmail !== null ? trim($replyToEmail) : '';
        $this->replyToEmail = $trimmedReplyTo !== '' ? mb_substr($trimmedReplyTo, 0, 180) : null;
        $this->subject = mb_substr(trim($subject), 0, 255);
        $this->bodyText = $bodyText;
        $this->bodyHtml = $bodyHtml !== null && $bodyHtml !== '' ? $bodyHtml : null;
        $this->priority = $priority->value;
        $this->status = MailOutboxStatus::Pending;
        $this->attempts = 0;
        $this->maxAttempts = max(1, $maxAttempts);
        $this->nextAttemptAt = $now;
        $this->createdAt = $now;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getMailConfigId(): string
    {
        return $this->mailConfigId;
    }

    public function getScopeType(): MailScopeType
    {
        return $this->scopeType;
    }

    public function getScopeTargetId(): ?string
    {
        return $this->scopeTargetId;
    }

    public function getRecipientEmail(): string
    {
        return $this->recipientEmail;
    }

    public function getRecipientName(): ?string
    {
        return $this->recipientName;
    }

    public function getReplyToEmail(): ?string
    {
        return $this->replyToEmail;
    }

    public function getSubject(): string
    {
        return $this->subject;
    }

    public function getBodyText(): ?string
    {
        return $this->bodyText;
    }

    public function getBodyHtml(): ?string
    {
        return $this->bodyHtml;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function getStatus(): MailOutboxStatus
    {
        return $this->status;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function getMaxAttempts(): int
    {
        return $this->maxAttempts;
    }

    public function getNextAttemptAt(): \DateTimeImmutable
    {
        return $this->nextAttemptAt;
    }

    public function getLockedAt(): ?\DateTimeImmutable
    {
        return $this->lockedAt;
    }

    public function getSentAt(): ?\DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function toOutboundEmailMessage(): OutboundEmailMessage
    {
        return new OutboundEmailMessage(
            toEmail: $this->recipientEmail,
            toName: $this->recipientName,
            subject: $this->subject,
            textBody: $this->bodyText ?? '',
            htmlBody: $this->bodyHtml,
            replyTo: $this->replyToEmail,
        );
    }

    public function markSent(\DateTimeImmutable $now, bool $scrubSensitiveBody): void
    {
        ++$this->attempts;
        $this->status = MailOutboxStatus::Sent;
        $this->sentAt = $now;
        $this->lockedAt = null;
        $this->lastError = null;

        if ($scrubSensitiveBody) {
            $this->bodyText = null;
            $this->bodyHtml = null;
        }
    }

    public function scheduleRetry(\DateTimeImmutable $nextAttemptAt, string $sanitizedError): void
    {
        ++$this->attempts;
        $this->status = MailOutboxStatus::Pending;
        $this->lockedAt = null;
        $this->nextAttemptAt = $nextAttemptAt;
        $this->lastError = mb_substr(trim($sanitizedError), 0, 500);
    }

    public function markFailed(string $sanitizedError): void
    {
        ++$this->attempts;
        $this->status = MailOutboxStatus::Failed;
        $this->lockedAt = null;
        $this->lastError = mb_substr(trim($sanitizedError), 0, 500);
    }
}
