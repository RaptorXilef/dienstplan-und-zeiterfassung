<?php

declare(strict_types=1);

namespace App\Facility\Application\Port;

use App\Facility\Infrastructure\Persistence\Entity\TerminologyPresetEntity;

interface TerminologyPresetRepositoryInterface
{
    public function findById(string $id): ?TerminologyPresetEntity;

    public function findByCode(string $code): ?TerminologyPresetEntity;

    /**
     * @return list<TerminologyPresetEntity>
     */
    public function findAllOrdered(): array;

    public function save(TerminologyPresetEntity $preset): void;

    public function delete(TerminologyPresetEntity $preset): void;

    public function ensureDefaultsSeeded(): void;
}
