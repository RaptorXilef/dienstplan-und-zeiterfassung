<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

final readonly class WeekScheduleRecord
{
    /**
     * @var array<int, string>
     */
    public array $facilityDayNotices;

    /**
     * @var list<EmployeeWeekRecord>
     */
    public array $employeeRows;

    /**
     * @param array<int, string>       $facilityDayNotices
     * @param list<EmployeeWeekRecord> $employeeRows
     */
    public function __construct(
        public int $weekNumber,
        array $facilityDayNotices = [],
        array $employeeRows = [],
        public ?\DateTimeImmutable $publishedAt = null,
        public ?string $publishedByUserId = null,
        public ?PublishedWeekSnapshot $publishedSnapshot = null,
    ) {
        if ($weekNumber < 1 || $weekNumber > 53) {
            throw new \InvalidArgumentException(sprintf('Week number must be between 1 and 53, got %d.', $weekNumber));
        }

        $normalizedNotices = [];
        foreach ($facilityDayNotices as $day => $notice) {
            if ($day < 1 || $day > 7) {
                throw new \InvalidArgumentException(sprintf('Facility day notice key must be between 1 and 7, got %d.', $day));
            }

            $trimmedNotice = trim($notice);
            if ($trimmedNotice !== '') {
                $normalizedNotices[$day] = $trimmedNotice;
            }
        }

        ksort($normalizedNotices);
        $this->facilityDayNotices = $normalizedNotices;
        $this->employeeRows = $employeeRows;
    }

    public function isPublished(): bool
    {
        return $this->publishedAt !== null && $this->publishedSnapshot !== null;
    }

    /**
     * Returns a WeekScheduleRecord representing strictly the last published snapshot
     * (never leaking unpublished draft edits), or null when the week has never been published.
     */
    public function publishedAsWeekRecord(): ?self
    {
        if (!$this->isPublished() || $this->publishedSnapshot === null) {
            return null;
        }

        return $this->publishedSnapshot->toWeekScheduleRecord(
            weekNumber: $this->weekNumber,
            publishedAt: $this->publishedAt,
            publishedByUserId: $this->publishedByUserId,
        );
    }

    /**
     * Replaces the working draft content while strictly preserving existing publication metadata and snapshot.
     *
     * @param array<int, string>       $facilityDayNotices
     * @param list<EmployeeWeekRecord> $employeeRows
     */
    public function withDraftContent(array $facilityDayNotices, array $employeeRows): self
    {
        return new self(
            weekNumber: $this->weekNumber,
            facilityDayNotices: $facilityDayNotices,
            employeeRows: $employeeRows,
            publishedAt: $this->publishedAt,
            publishedByUserId: $this->publishedByUserId,
            publishedSnapshot: $this->publishedSnapshot,
        );
    }

    public function withPublicationMetadata(
        ?\DateTimeImmutable $publishedAt,
        ?string $publishedByUserId,
        ?PublishedWeekSnapshot $publishedSnapshot,
    ): self {
        return new self(
            weekNumber: $this->weekNumber,
            facilityDayNotices: $this->facilityDayNotices,
            employeeRows: $this->employeeRows,
            publishedAt: $publishedAt,
            publishedByUserId: $publishedByUserId,
            publishedSnapshot: $publishedSnapshot,
        );
    }

    /**
     * Freezes the current working draft into the published snapshot.
     */
    public function markPublished(\DateTimeImmutable $publishedAt, ?string $publishedByUserId = null): self
    {
        $utcPublishedAt = $publishedAt->setTimezone(new \DateTimeZone('UTC'));

        return new self(
            weekNumber: $this->weekNumber,
            facilityDayNotices: $this->facilityDayNotices,
            employeeRows: $this->employeeRows,
            publishedAt: $utcPublishedAt,
            publishedByUserId: $publishedByUserId,
            publishedSnapshot: PublishedWeekSnapshot::fromWeekScheduleRecord($this),
        );
    }

    public function hasWeekendEntries(): bool
    {
        if (isset($this->facilityDayNotices[6]) || isset($this->facilityDayNotices[7])) {
            return true;
        }

        foreach ($this->employeeRows as $row) {
            if (isset($row->days[6]) || isset($row->days[7])) {
                return true;
            }
        }

        return false;
    }
}
