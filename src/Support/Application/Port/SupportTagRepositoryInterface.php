<?php

declare(strict_types=1);

namespace App\Support\Application\Port;

use App\Support\Infrastructure\Persistence\Entity\SupportTagEntity;

interface SupportTagRepositoryInterface
{
    public function save(SupportTagEntity $tag): void;

    public function delete(SupportTagEntity $tag): void;

    public function findById(string $id): ?SupportTagEntity;

    public function findBySlug(string $slug): ?SupportTagEntity;

    /**
     * @return list<SupportTagEntity>
     */
    public function findAllOrdered(): array;

    /**
     * @param list<string> $ids
     *
     * @return list<SupportTagEntity>
     */
    public function findByIds(array $ids): array;

    /**
     * @return array<string, int> map of tagId => ticket count
     */
    public function countTicketsPerTag(): array;
}
