<?php

declare(strict_types=1);

namespace App\Facility\Application\Port;

use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\SharedKernel\Domain\CarrierId;

interface CarrierRepositoryInterface
{
    public function findById(CarrierId $id): ?CarrierEntity;

    public function findByShortCode(string $shortCode): ?CarrierEntity;

    /**
     * @return list<CarrierEntity>
     */
    public function findAllOrdered(): array;

    public function save(CarrierEntity $carrier): void;
}
