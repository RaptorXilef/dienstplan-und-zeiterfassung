<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Facility\Application\Port\TerminologyTermRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\TerminologyTermEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineTerminologyTermRepository implements TerminologyTermRepositoryInterface
{
    private const array DEFAULT_TERMS = [
        // Level 1: Organization
        ['id' => '019b2000-0000-7000-8000-000000000101', 'level' => 1, 'singular' => 'Traeger', 'plural' => 'Traeger', 'sortOrder' => 10, 'isProtected' => true],
        ['id' => '019b2000-0000-7000-8000-000000000102', 'level' => 1, 'singular' => 'Unternehmen', 'plural' => 'Unternehmen', 'sortOrder' => 20, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000103', 'level' => 1, 'singular' => 'Firma', 'plural' => 'Firmen', 'sortOrder' => 30, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000104', 'level' => 1, 'singular' => 'Organisation', 'plural' => 'Organisationen', 'sortOrder' => 40, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000105', 'level' => 1, 'singular' => 'Verbund', 'plural' => 'Verbuende', 'sortOrder' => 50, 'isProtected' => false],
        // Level 2: Region
        ['id' => '019b2000-0000-7000-8000-000000000201', 'level' => 2, 'singular' => 'Regionalbuero', 'plural' => 'Regionalbueros', 'sortOrder' => 10, 'isProtected' => true],
        ['id' => '019b2000-0000-7000-8000-000000000202', 'level' => 2, 'singular' => 'Region', 'plural' => 'Regionen', 'sortOrder' => 20, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000203', 'level' => 2, 'singular' => 'Bezirk', 'plural' => 'Bezirke', 'sortOrder' => 30, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000204', 'level' => 2, 'singular' => 'Niederlassung', 'plural' => 'Niederlassungen', 'sortOrder' => 40, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000205', 'level' => 2, 'singular' => 'Bereich', 'plural' => 'Bereiche', 'sortOrder' => 50, 'isProtected' => false],
        // Level 3: Unit
        ['id' => '019b2000-0000-7000-8000-000000000301', 'level' => 3, 'singular' => 'Einrichtung', 'plural' => 'Einrichtungen', 'sortOrder' => 10, 'isProtected' => true],
        ['id' => '019b2000-0000-7000-8000-000000000302', 'level' => 3, 'singular' => 'Kita', 'plural' => 'Kitas', 'sortOrder' => 20, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000303', 'level' => 3, 'singular' => 'Hort', 'plural' => 'Horte', 'sortOrder' => 30, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000304', 'level' => 3, 'singular' => 'Schule', 'plural' => 'Schulen', 'sortOrder' => 40, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000305', 'level' => 3, 'singular' => 'Standort', 'plural' => 'Standorte', 'sortOrder' => 50, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000306', 'level' => 3, 'singular' => 'Filiale', 'plural' => 'Filialen', 'sortOrder' => 60, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000307', 'level' => 3, 'singular' => 'Buero', 'plural' => 'Bueros', 'sortOrder' => 70, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000308', 'level' => 3, 'singular' => 'Baustelle', 'plural' => 'Baustellen', 'sortOrder' => 80, 'isProtected' => false],
        ['id' => '019b2000-0000-7000-8000-000000000309', 'level' => 3, 'singular' => 'Heizwerk', 'plural' => 'Heizwerke', 'sortOrder' => 90, 'isProtected' => false],
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findById(string $id): ?TerminologyTermEntity
    {
        $this->ensureDefaultsSeeded();

        return $this->entityManager->find(TerminologyTermEntity::class, $id);
    }

    public function findByLevelAndSingular(int $level, string $singular): ?TerminologyTermEntity
    {
        $this->ensureDefaultsSeeded();

        $trimmed = trim($singular);
        if ($trimmed === '') {
            return null;
        }

        /** @var TerminologyTermEntity|null $term */
        $term = $this->entityManager
            ->createQueryBuilder()
            ->select('tt')
            ->from(TerminologyTermEntity::class, 'tt')
            ->where('tt.level = :level')
            ->andWhere('LOWER(tt.singular) = :singularLower')
            ->setParameter('level', $level)
            ->setParameter('singularLower', mb_strtolower($trimmed))
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $term;
    }

    public function findAllOrdered(): array
    {
        $this->ensureDefaultsSeeded();

        /** @var list<TerminologyTermEntity> $terms */
        $terms = $this->entityManager
            ->createQueryBuilder()
            ->select('tt')
            ->from(TerminologyTermEntity::class, 'tt')
            ->orderBy('tt.level', \SortDirection::Ascending)
            ->addOrderBy('tt.sortOrder', \SortDirection::Ascending)
            ->addOrderBy('tt.singular', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return $terms;
    }

    public function save(TerminologyTermEntity $term): void
    {
        $this->entityManager->persist($term);
        $this->entityManager->flush();
    }

    public function delete(TerminologyTermEntity $term): void
    {
        $this->entityManager->remove($term);
        $this->entityManager->flush();
    }

    private function ensureDefaultsSeeded(): void
    {
        $count = (int) $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(tt.id)')
            ->from(TerminologyTermEntity::class, 'tt')
            ->getQuery()
            ->getSingleScalarResult();

        if ($count > 0) {
            return;
        }

        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach (self::DEFAULT_TERMS as $seed) {
            $entity = new TerminologyTermEntity(
                id: $seed['id'],
                level: $seed['level'],
                singular: $seed['singular'],
                plural: $seed['plural'],
                sortOrder: $seed['sortOrder'],
                isProtected: $seed['isProtected'],
                now: $now,
            );
            $this->entityManager->persist($entity);
        }

        $this->entityManager->flush();
    }
}
