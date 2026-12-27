<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Facility\Application\Port\TerminologyPresetRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\TerminologyPresetEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTerminologyPresetRepository implements TerminologyPresetRepositoryInterface
{
    private const array DEFAULT_PRESETS = [
        [
            'id' => '019b2000-0000-7000-8000-000000000001',
            'code' => 'kita_soziales',
            'label' => 'Kita / Soziales',
            'orgSingular' => 'Traeger',
            'orgPlural' => 'Traeger',
            'regionSingular' => 'Regionalbuero',
            'regionPlural' => 'Regionalbueros',
            'unitSingular' => 'Einrichtung',
            'unitPlural' => 'Einrichtungen',
            'sortOrder' => 10,
            'isSystemDefault' => true,
        ],
        [
            'id' => '019b2000-0000-7000-8000-000000000002',
            'code' => 'unternehmen',
            'label' => 'Unternehmen',
            'orgSingular' => 'Unternehmen',
            'orgPlural' => 'Unternehmen',
            'regionSingular' => 'Region',
            'regionPlural' => 'Regionen',
            'unitSingular' => 'Standort',
            'unitPlural' => 'Standorte',
            'sortOrder' => 20,
            'isSystemDefault' => false,
        ],
        [
            'id' => '019b2000-0000-7000-8000-000000000003',
            'code' => 'handel_handwerk',
            'label' => 'Handel / Handwerk',
            'orgSingular' => 'Firma',
            'orgPlural' => 'Firmen',
            'regionSingular' => 'Bezirk',
            'regionPlural' => 'Bezirke',
            'unitSingular' => 'Filiale',
            'unitPlural' => 'Filialen',
            'sortOrder' => 30,
            'isSystemDefault' => false,
        ],
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?TerminologyPresetEntity
    {
        $this->ensureDefaultsSeeded();

        return $this->entityManager->find(TerminologyPresetEntity::class, $id);
    }

    public function findByCode(string $code): ?TerminologyPresetEntity
    {
        $this->ensureDefaultsSeeded();

        $normalized = strtolower(trim($code));
        if ($normalized === '') {
            return null;
        }

        /** @var TerminologyPresetEntity|null $preset */
        $preset = $this->entityManager
            ->createQueryBuilder()
            ->select('tp')
            ->from(TerminologyPresetEntity::class, 'tp')
            ->where('tp.code = :code')
            ->setParameter('code', $normalized)
            ->getQuery()
            ->getOneOrNullResult();

        return $preset;
    }

    public function findAllOrdered(): array
    {
        $this->ensureDefaultsSeeded();

        /** @var list<TerminologyPresetEntity> $presets */
        $presets = $this->entityManager
            ->createQueryBuilder()
            ->select('tp')
            ->from(TerminologyPresetEntity::class, 'tp')
            ->orderBy('tp.sortOrder', \SortDirection::Ascending)
            ->addOrderBy('tp.label', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $presets;
    }

    public function save(TerminologyPresetEntity $preset): void
    {
        $this->entityManager->persist($preset);
        $this->entityManager->flush();
    }

    public function delete(TerminologyPresetEntity $preset): void
    {
        $this->entityManager->remove($preset);
        $this->entityManager->flush();
    }

    private function ensureDefaultsSeeded(): void
    {
        $count = (int) $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(tp.id)')
            ->from(TerminologyPresetEntity::class, 'tp')
            ->getQuery()
            ->getSingleScalarResult();

        if ($count > 0) {
            return;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach (self::DEFAULT_PRESETS as $seed) {
            $entity = new TerminologyPresetEntity(
                id: $seed['id'],
                code: $seed['code'],
                label: $seed['label'],
                orgSingular: $seed['orgSingular'],
                orgPlural: $seed['orgPlural'],
                regionSingular: $seed['regionSingular'],
                regionPlural: $seed['regionPlural'],
                unitSingular: $seed['unitSingular'],
                unitPlural: $seed['unitPlural'],
                sortOrder: $seed['sortOrder'],
                isSystemDefault: $seed['isSystemDefault'],
                now: $now,
            );
            $this->entityManager->persist($entity);
        }

        $this->entityManager->flush();
    }
}
