<?php

declare(strict_types=1);

namespace App\Facility\Application\Port;

use App\Facility\Infrastructure\Persistence\Entity\TerminologyTermEntity;

interface TerminologyTermRepositoryInterface
{
    public function findById(string $id): ?TerminologyTermEntity;

    public function findByLevelAndSingular(int $level, string $singular): ?TerminologyTermEntity;

    /**
     * @return list<TerminologyTermEntity>
     */
    public function findAllOrdered(): array;

    public function save(TerminologyTermEntity $term): void;

    public function delete(TerminologyTermEntity $term): void;

    public function ensureDefaultsSeeded(): void;
}
