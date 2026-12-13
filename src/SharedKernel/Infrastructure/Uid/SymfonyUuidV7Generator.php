<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Uid;

use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use Symfony\Component\Uid\Uuid;

final readonly class SymfonyUuidV7Generator implements IdGeneratorInterface
{
    public function generateUuidV7(): string
    {
        return Uuid::v7()->toRfc4122();
    }

    public function generateFacilityId(): FacilityId
    {
        return FacilityId::fromString($this->generateUuidV7());
    }

    public function generateCarrierId(): CarrierId
    {
        return CarrierId::fromString($this->generateUuidV7());
    }

    public function generateUserId(): UserId
    {
        return UserId::fromString($this->generateUuidV7());
    }

    public function generateAreaId(): AreaId
    {
        return AreaId::fromString($this->generateUuidV7());
    }

    public function generateStaffId(): StaffId
    {
        return StaffId::fromString($this->generateUuidV7());
    }
}
