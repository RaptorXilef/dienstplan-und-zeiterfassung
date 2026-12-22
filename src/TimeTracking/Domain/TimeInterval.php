<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\SharedKernel\Domain\TimeOfDay;
use App\SharedKernel\Domain\TimeRange;
use App\SharedKernel\Domain\WorkLocation;

/**
 * @phpstan-type SerializedTimeInterval array{startAt: string, endAt: ?string, work_location?: string}
 */
final readonly class TimeInterval
{
    public function __construct(
        public \DateTimeImmutable $startAt,
        public ?\DateTimeImmutable $endAt = null,
        public WorkLocation $workLocation = WorkLocation::OnSite,
    ) {
        if ($this->endAt !== null && $this->endAt < $this->startAt) {
            throw new \InvalidArgumentException('End time must not be before start time.');
        }
    }

    public function isOpen(): bool
    {
        return $this->endAt === null;
    }

    public function close(\DateTimeImmutable $endAt): self
    {
        if ($endAt < $this->startAt) {
            throw new \InvalidArgumentException('End time must not be before start time.');
        }

        return new self($this->startAt, $endAt, $this->workLocation);
    }

    public function withWorkLocation(WorkLocation $workLocation): self
    {
        return new self($this->startAt, $this->endAt, $workLocation);
    }

    public function durationSeconds(): int
    {
        if ($this->endAt === null) {
            return 0;
        }

        $seconds = $this->endAt->getTimestamp() - $this->startAt->getTimestamp();

        return max(0, $seconds);
    }

    public function durationMinutes(): int
    {
        return intdiv($this->durationSeconds(), 60);
    }

    public function toTimeRange(): ?TimeRange
    {
        if ($this->endAt === null) {
            return null;
        }

        $start = new TimeOfDay((int) $this->startAt->format('H'), (int) $this->startAt->format('i'));
        $end = new TimeOfDay((int) $this->endAt->format('H'), (int) $this->endAt->format('i'));

        if (!$end->isAfter($start)) {
            return null;
        }

        return new TimeRange($start, $end);
    }

    public function equals(self $other): bool
    {
        if ($this->workLocation !== $other->workLocation) {
            return false;
        }

        if ($this->startAt->getTimestamp() !== $other->startAt->getTimestamp()) {
            return false;
        }

        if ($this->endAt === null && $other->endAt === null) {
            return true;
        }

        if ($this->endAt === null || $other->endAt === null) {
            return false;
        }

        return $this->endAt->getTimestamp() === $other->endAt->getTimestamp();
    }

    /**
     * @return SerializedTimeInterval
     */
    public function toArray(): array
    {
        return [
            'startAt' => $this->startAt->format(\DateTimeInterface::ATOM),
            'endAt' => $this->endAt?->format(\DateTimeInterface::ATOM),
            'work_location' => $this->workLocation->value,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawStart = $data['startAt'] ?? null;
        if (!is_string($rawStart) || $rawStart === '') {
            throw new \InvalidArgumentException('Serialized time interval requires a non-empty startAt string.');
        }

        $startAt = new \DateTimeImmutable($rawStart);
        $rawEnd = $data['endAt'] ?? null;
        $endAt = is_string($rawEnd) && $rawEnd !== '' ? new \DateTimeImmutable($rawEnd) : null;

        $rawLocation = $data['work_location'] ?? $data['workLocation'] ?? null;
        $workLocation = is_string($rawLocation)
            ? WorkLocation::fromStringOrDefault($rawLocation, WorkLocation::OnSite)
            : WorkLocation::OnSite;

        return new self($startAt, $endAt, $workLocation);
    }
}
