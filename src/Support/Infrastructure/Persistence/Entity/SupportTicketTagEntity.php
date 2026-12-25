<?php

declare(strict_types=1);

namespace App\Support\Infrastructure\Persistence\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'support_ticket_tags')]
#[ORM\Index(name: 'idx_support_ticket_tags_tag', columns: ['tag_id'])]
class SupportTicketTagEntity
{
    #[ORM\Id]
    #[ORM\Column(name: 'ticket_id', type: Types::STRING, length: 36)]
    private string $ticketId;

    #[ORM\Id]
    #[ORM\Column(name: 'tag_id', type: Types::STRING, length: 36)]
    private string $tagId;

    public function __construct(string $ticketId, string $tagId)
    {
        $this->ticketId = $ticketId;
        $this->tagId = $tagId;
    }

    public function getTicketId(): string
    {
        return $this->ticketId;
    }

    public function getTagId(): string
    {
        return $this->tagId;
    }
}
