<?php

declare(strict_types=1);

namespace App\SharedKernel\Domain;

interface IdGeneratorInterface
{
    public function generateUuidV7(): string;

    public function generateFacilityId(): FacilityId;

    public function generateCarrierId(): CarrierId;

    public function generateUserId(): UserId;

    public function generateAreaId(): AreaId;

    public function generateStaffId(): StaffId;
}
