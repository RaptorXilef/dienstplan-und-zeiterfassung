<?php

declare(strict_types=1);

namespace App\Support\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\UserId;
use App\Support\Domain\SupportTicketMessageAuthorSide;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'support_ticket_messages')]
#[ORM\Index(name: 'idx_support_ticket_messages_ticket_created', columns: ['ticket_id', 'created_at'])]
#[ORM\Index(name: 'idx_support_ticket_messages_author', columns: ['author_user_id'])]
class SupportTicketMessageEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'ticket_id', type: Types::STRING, length: 36)]
    private string $ticketId;

    #[ORM\Column(name: 'author_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $authorUserId;

    #[ORM\Column(name: 'author_name_snapshot', type: Types::STRING, length: 160, nullable: true)]
    private ?string $authorNameSnapshot;

    #[ORM\Column(name: 'author_side', type: Types::STRING, length: 16, enumType: SupportTicketMessageAuthorSide::class)]
    private SupportTicketMessageAuthorSide $authorSide;

    #[ORM\Column(name: 'body', type: Types::TEXT)]
    private string $body;

    #[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(
        string $id,
        string $ticketId,
        UserId $authorUserId,
        string $authorNameSnapshot,
        SupportTicketMessageAuthorSide $authorSide,
        string $body,
        \DateTimeImmutable $createdAt,
    ) {
        $trimmedBody = trim($body);
        if ($trimmedBody === '') {
            throw new \InvalidArgumentException('Nachrichtentext darf nicht leer sein.');
        }

        $trimmedAuthorName = trim($authorNameSnapshot);

        $this->id = $id;
        $this->ticketId = $ticketId;
        $this->authorUserId = $authorUserId->toString();
        $this->authorNameSnapshot = $trimmedAuthorName === '' ? null : mb_substr($trimmedAuthorName, 0, 160);
        $this->authorSide = $authorSide;
        $this->body = $trimmedBody;
        $this->createdAt = $createdAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getTicketId(): string
    {
        return $this->ticketId;
    }

    public function getAuthorUserId(): ?UserId
    {
        return $this->authorUserId !== null ? UserId::fromString($this->authorUserId) : null;
    }

    public function getAuthorUserIdString(): ?string
    {
        return $this->authorUserId;
    }

    public function getAuthorNameSnapshot(): ?string
    {
        return $this->authorNameSnapshot;
    }

    public function getAuthorSide(): SupportTicketMessageAuthorSide
    {
        return $this->authorSide;
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
