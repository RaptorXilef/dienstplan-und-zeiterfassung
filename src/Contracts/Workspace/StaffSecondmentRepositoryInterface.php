<?php

declare(strict_types=1);

namespace App\Contracts\Workspace;

use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;

interface StaffSecondmentRepositoryInterface extends StaffSecondmentLookupInterface
{
    public function save(StaffSecondmentRecord $record): void;

    public function findById(string $id): ?StaffSecondmentRecord;

    public function hasOverlappingActiveSecondment(StaffId $staffId, string $startIso, string $endIso, ?string $excludeId = null): bool;

    public function cancel(string $id, UserId $cancelledByUserId, \DateTimeImmutable $cancelledAt): void;

    public function shortenEndDate(string $id, string $newEndDateIso): void;
}
