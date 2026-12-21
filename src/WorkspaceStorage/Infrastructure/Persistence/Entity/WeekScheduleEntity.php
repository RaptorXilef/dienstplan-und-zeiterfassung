<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Persistence\Entity;

use App\Contracts\Security\EncryptedField;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'week_schedules')]
#[ORM\UniqueConstraint(name: 'uniq_week_schedules_facility_year_week', columns: ['facility_id', 'planning_year', 'week_number'])]
#[ORM\Index(name: 'idx_week_schedules_facility_year', columns: ['facility_id', 'planning_year'])]
class WeekScheduleEntity
{
    #[ORM\Id]
    #[ORM\Column(type: Types::STRING, length: 36)]
    private string $id;

    #[ORM\Column(name: 'facility_id', type: Types::STRING, length: 36)]
    private string $facilityId;

    #[ORM\Column(name: 'planning_year', type: Types::SMALLINT)]
    private int $planningYear;

    #[ORM\Column(name: 'week_number', type: Types::SMALLINT)]
    private int $weekNumber;

    #[ORM\Column(name: 'facility_day_notices', type: Types::TEXT)]
    #[EncryptedField]
    private string $facilityDayNotices = '[]';

    #[ORM\Column(name: 'published_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column(name: 'published_by_user_id', type: Types::STRING, length: 36, nullable: true)]
    private ?string $publishedByUserId = null;

    #[ORM\Column(name: 'published_snapshot_json', type: Types::TEXT, nullable: true)]
    #[EncryptedField]
    private ?string $publishedSnapshotJson = null;

    /**
     * @param array<int, string>        $facilityDayNotices
     * @param array<string, mixed>|null $publishedSnapshotJson
     */
    public function __construct(
        string $id,
        FacilityId $facilityId,
        int $planningYear,
        int $weekNumber,
        array $facilityDayNotices = [],
        ?\DateTimeImmutable $publishedAt = null,
        ?string $publishedByUserId = null,
        ?array $publishedSnapshotJson = null,
    ) {
        $this->id = $id;
        $this->facilityId = $facilityId->toString();
        $this->planningYear = $planningYear;
        $this->weekNumber = $weekNumber;
        $this->setFacilityDayNotices($facilityDayNotices);
        $this->setPublicationState($publishedAt, $publishedByUserId, $publishedSnapshotJson);
    }

    public function getIdString(): string
    {
        return $this->id;
    }

    public function getFacilityIdString(): string
    {
        return $this->facilityId;
    }

    public function getPlanningYear(): int
    {
        return $this->planningYear;
    }

    public function getWeekNumber(): int
    {
        return $this->weekNumber;
    }

    /**
     * @return array<int, string>
     */
    public function getFacilityDayNotices(): array
    {
        if ($this->facilityDayNotices === '') {
            return [];
        }

        $decoded = json_decode($this->facilityDayNotices, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return [];
        }

        /** @var array<int, string> $result */
        $result = [];
        foreach ($decoded as $day => $notice) {
            if (is_string($notice)) {
                $result[(int) $day] = $notice;
            }
        }

        ksort($result);

        return $result;
    }

    /**
     * @param array<int, string> $facilityDayNotices
     */
    public function setFacilityDayNotices(array $facilityDayNotices): void
    {
        $normalized = [];
        foreach ($facilityDayNotices as $day => $notice) {
            $normalized[$day] = $notice;
        }

        ksort($normalized);
        $this->facilityDayNotices = json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function getPublishedByUserId(): ?string
    {
        return $this->publishedByUserId;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPublishedSnapshotJson(): ?array
    {
        if ($this->publishedSnapshotJson === null || $this->publishedSnapshotJson === '') {
            return null;
        }

        $decoded = json_decode($this->publishedSnapshotJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $result */
        $result = $decoded;

        return $result;
    }

    /**
     * @param array<string, mixed>|null $publishedSnapshotJson
     */
    public function setPublicationState(
        ?\DateTimeImmutable $publishedAt,
        ?string $publishedByUserId,
        ?array $publishedSnapshotJson,
    ): void {
        $this->publishedAt = $publishedAt?->setTimezone(new \DateTimeZone('UTC'));
        $trimmedUserId = $publishedByUserId !== null ? trim($publishedByUserId) : null;
        $this->publishedByUserId = ($trimmedUserId !== null && $trimmedUserId !== '') ? $trimmedUserId : null;
        $this->publishedSnapshotJson = $publishedSnapshotJson !== null
            ? json_encode($publishedSnapshotJson, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)
            : null;
    }
}
