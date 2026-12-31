<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Persistence\Entity;

use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\UserId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
#[ORM\Table(name: 'time_tracking_alert_acknowledgments')]
#[ORM\UniqueConstraint(name: 'uniq_tt_alert_ack_facility_key', columns: ['facility_id', 'alert_key'])]
#[ORM\Index(name: 'idx_tt_alert_ack_facility', columns: ['facility_id'])]
class TimeTrackingAlertAcknowledgmentEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'alert_key', type: Types::STRING, length: 64)]
    private string $alertKey;

    #[ORM\Column(name: 'acknowledged_by_user_id', type: Types::STRING, length: 36)]
    private string $acknowledgedByUserId;

    #[ORM\Column(name: 'acknowledged_at_utc', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $acknowledgedAtUtc;

    public function __construct(
        FacilityId $facilityId,
        string $alertKey,
        UserId $acknowledgedByUserId,
        \DateTimeImmutable $acknowledgedAtUtc,
        ?string $id = null,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/', $alertKey) !== 1) {
            throw new \InvalidArgumentException('Invalid alert key format (expected 64 lowercase hex characters).');
        }

        $this->id = $id ?? Uuid::v7()->toRfc4122();
        $this->facilityId = $facilityId->toString();
        $this->alertKey = $alertKey;
        $this->acknowledgedByUserId = $acknowledgedByUserId->toString();
        $this->acknowledgedAtUtc = $acknowledgedAtUtc->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getAlertKey(): string
    {
        return $this->alertKey;
    }

    public function getAcknowledgedAtUtc(): \DateTimeImmutable
    {
        return $this->acknowledgedAtUtc;
    }
}
