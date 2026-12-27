<?php

declare(strict_types=1);

namespace App\Tests\Unit\Facility;

use App\Contracts\Facility\FacilityTypeDirectoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Application\Port\FacilityTypeRepositoryInterface;
use App\Facility\Infrastructure\Persistence\DoctrineCarrierRepository;
use App\Facility\Infrastructure\Persistence\DoctrineFacilityDirectory;
use App\Facility\Infrastructure\Persistence\DoctrineFacilityTypeRepository;
use App\Facility\Infrastructure\Persistence\DoctrineScheduleCodeTemplateRepository;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityTypeEntity;
use App\Facility\Infrastructure\Persistence\Entity\ScheduleCodeTemplateEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

final class DoctrineRepositoryMemoizationTest extends TestCase
{
    public function testFacilityTypeRepositoryMemoizesReadsInvalidatesOnWritesAndResets(): void
    {
        $now = new \DateTimeImmutable('2026-06-15 08:00:00', new \DateTimeZone('UTC'));
        $kita = new FacilityTypeEntity('019b1000-0000-7000-8000-000000000001', 'kita', 'Kindertagesstaette', 1, true, $now);
        $kitaNotDefault = new FacilityTypeEntity('019b1000-0000-7000-8000-000000000001', 'kita', 'Kindertagesstaette', 1, false, $now);
        $hort = new FacilityTypeEntity('019b1000-0000-7000-8000-000000000002', 'hort', 'Hort', 2, false, $now);
        $hortUpdated = new FacilityTypeEntity('019b1000-0000-7000-8000-000000000002', 'hort', 'Hort Neu', 2, true, $now);

        $counter = new \ArrayObject(['calls' => 0]);
        $responses = [
            [$kita, $hort],
            [$kitaNotDefault, $hortUpdated],
            [$kitaNotDefault, $hortUpdated],
            [$kitaNotDefault, $hortUpdated],
        ];

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::exactly(4))
            ->method('createQueryBuilder')
            ->willReturnCallback(function () use ($counter, $responses): QueryBuilder {
                $index = (int) $counter['calls'];
                $counter['calls'] = $index + 1;

                return $this->createQueryBuilderStub($responses[$index] ?? []);
            });
        $entityManager->expects(self::once())->method('persist')->with($hortUpdated);
        $entityManager->expects(self::once())->method('flush');

        $repository = new DoctrineFacilityTypeRepository($entityManager);

        // Multiple read paths in the same request hit the database only once.
        self::assertSame([$kita, $hort], $repository->findAllOrdered());
        self::assertSame($kita, $repository->findByCode('kita'));
        self::assertSame($hort, $repository->findByCode('HORT'));
        self::assertNull($repository->findByCode('unbekannt'));
        self::assertSame($kita, $repository->findDefault());
        $repository->ensureDefaultsSeeded();
        self::assertSame(1, $counter['calls']);

        // Saving invalidates cache immediately (read-after-write sees fresh data).
        $repository->save($hortUpdated);
        self::assertSame('Hort Neu', $repository->findByCode('hort')?->getName());
        self::assertSame($hortUpdated, $repository->findDefault());
        self::assertSame(2, $counter['calls']);

        // ResetInterface::reset() clears all memoized state.
        $this->invokeResetInterface($repository);
        self::assertSame([$kitaNotDefault, $hortUpdated], $repository->findAllOrdered());
        self::assertSame(3, $counter['calls']);

        // Doctrine onClear / postFlush also clear memoized state.
        $repository->onClear();
        self::assertSame([$kitaNotDefault, $hortUpdated], $repository->findAllOrdered());
        self::assertSame(4, $counter['calls']);
    }

    public function testFacilityTypeRepositorySeedsEmptyTableAndWarmsCache(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::once())
            ->method('createQueryBuilder')
            ->willReturn($this->createQueryBuilderStub([]));
        $entityManager->expects(self::exactly(3))->method('persist');
        $entityManager->expects(self::once())->method('flush');

        $repository = new DoctrineFacilityTypeRepository($entityManager);

        $seeded = $repository->findAllOrdered();
        self::assertCount(3, $seeded);
        // Subsequent lookups are served from the warmed cache with zero extra queries.
        self::assertSame('kita', $repository->findDefault()?->getCode());
        self::assertSame('Hort', $repository->findByCode('hort')?->getName());
        $repository->ensureDefaultsSeeded();
    }

    public function testScheduleCodeTemplateRepositoryMemoizesSharesBatchAndInvalidatesOnWriteAndReset(): void
    {
        $carrierA = CarrierId::fromString('019b1000-0000-7000-8000-000000000101');
        $carrierB = CarrierId::fromString('019b1000-0000-7000-8000-000000000102');
        $facilityA = FacilityId::fromString('019b1000-0000-7000-8000-000000000201');
        $facilityB = FacilityId::fromString('019b1000-0000-7000-8000-000000000202');

        $tplCarrierA = new ScheduleCodeTemplateEntity(
            id: '019b1000-0000-7000-8000-000000000301',
            carrierId: $carrierA,
            facilityId: null,
            code: 'FOBI',
            fullName: 'Fortbildung',
            effect: ScheduleCodeEffect::PaidNeutralDay,
        );
        $tplCarrierB = new ScheduleCodeTemplateEntity(
            id: '019b1000-0000-7000-8000-000000000302',
            carrierId: $carrierB,
            facilityId: null,
            code: 'TEAM',
            fullName: 'Teamtag',
            effect: ScheduleCodeEffect::HintOnly,
        );
        $tplFacilityA = new ScheduleCodeTemplateEntity(
            id: '019b1000-0000-7000-8000-000000000303',
            carrierId: null,
            facilityId: $facilityA,
            code: 'ELTERN',
            fullName: 'Elterngespraech',
            effect: ScheduleCodeEffect::HintOnly,
        );

        /** @var list<list<string>> $capturedInParameters */
        $capturedInParameters = [];

        $ormRepo = $this->createMock(EntityRepository::class);
        $ormRepo->expects(self::exactly(3))
            ->method('findBy')
            ->willReturnOnConsecutiveCalls([$tplCarrierA], [$tplCarrierA], [$tplFacilityA]);

        $batchCalls = 0;
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')
            ->with(ScheduleCodeTemplateEntity::class)
            ->willReturn($ormRepo);
        $entityManager->expects(self::exactly(2))
            ->method('createQueryBuilder')
            ->willReturnCallback(function () use (&$batchCalls, &$capturedInParameters, $tplCarrierB, $tplFacilityA): QueryBuilder {
                ++$batchCalls;
                $result = $batchCalls === 1 ? [$tplCarrierB] : [$tplFacilityA];

                return $this->createQueryBuilderStub($result, $capturedInParameters);
            });
        $entityManager->expects(self::once())->method('persist')->with($tplCarrierA);
        $entityManager->expects(self::once())->method('remove')->with($tplFacilityA);
        $entityManager->expects(self::exactly(2))->method('flush');

        $repository = new DoctrineScheduleCodeTemplateRepository($entityManager);

        // Repeated single-ID carrier lookup hits DB only once.
        self::assertSame([$tplCarrierA], $repository->findByCarrierId($carrierA));
        self::assertSame([$tplCarrierA], $repository->findByCarrierId($carrierA));

        // Batch lookup reuses cached carrierA and queries ONLY missing carrierB!
        $carrierBatch = $repository->findByCarrierIds([$carrierA, $carrierB]);
        self::assertSame([$tplCarrierA], $carrierBatch[$carrierA->toString()]);
        self::assertSame([$tplCarrierB], $carrierBatch[$carrierB->toString()]);
        self::assertSame([[$carrierB->toString()]], $capturedInParameters);

        // Single-ID lookup for carrierB is now warmed by the batch query (0 DB calls).
        self::assertSame([$tplCarrierB], $repository->findByCarrierId($carrierB));

        // Save invalidates cache -> next findByCarrierId hits DB again.
        $repository->save($tplCarrierA);
        self::assertSame([$tplCarrierA], $repository->findByCarrierId($carrierA));

        // Facility batch populates single-ID cache for both present and empty facility IDs.
        $facilityBatch = $repository->findByFacilityIds([$facilityA, $facilityB]);
        self::assertSame([$tplFacilityA], $facilityBatch[$facilityA->toString()]);
        self::assertSame([], $facilityBatch[$facilityB->toString()]);
        self::assertSame([$tplFacilityA], $repository->findByFacilityId($facilityA));
        self::assertSame([], $repository->findByFacilityId($facilityB));

        // Remove invalidates cache; reset() / postFlush() also clear state.
        $repository->remove($tplFacilityA);
        self::assertSame([$tplFacilityA], $repository->findByFacilityId($facilityA));
        $repository->postFlush();
        $this->invokeResetInterface($repository);
    }

    public function testCarrierRepositoryMemoizesFindAllOrderedAndInvalidatesOnSaveAndReset(): void
    {
        $carrier = new CarrierEntity(
            id: CarrierId::fromString('019b1000-0000-7000-8000-000000000401'),
            name: 'Traeger Memo',
            shortCode: 'tmemo',
            loginDomainSuffix: 'de',
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::exactly(3))
            ->method('createQueryBuilder')
            ->willReturnCallback(fn (): QueryBuilder => $this->createQueryBuilderStub([$carrier]));
        $entityManager->expects(self::once())->method('persist')->with($carrier);
        $entityManager->expects(self::once())->method('flush');

        $repository = new DoctrineCarrierRepository($entityManager);

        self::assertSame([$carrier], $repository->findAllOrdered());
        self::assertSame([$carrier], $repository->findAllOrdered());

        $repository->save($carrier);
        self::assertSame([$carrier], $repository->findAllOrdered());

        $this->invokeResetInterface($repository);
        self::assertSame([$carrier], $repository->findAllOrdered());
    }

    public function testFacilityDirectoryToSummariesUsesFacilityTypeRepositoryWithoutCountQuery(): void
    {
        $now = new \DateTimeImmutable('2026-06-15 08:00:00', new \DateTimeZone('UTC'));
        $facility = new FacilityEntity(
            id: FacilityId::fromString('019b1000-0000-7000-8000-000000000501'),
            name: 'Kita Direkt',
            type: 'kita',
            planningYear: 2026,
        );
        $kitaType = new FacilityTypeEntity(
            id: '019b1000-0000-7000-8000-000000000001',
            code: 'kita',
            name: 'Kindertagesstaette',
            sortOrder: 1,
            isDefault: true,
            now: $now,
        );

        $facilityRepo = $this->createStub(FacilityRepositoryInterface::class);
        $facilityRepo->method('findAllOrdered')->willReturn([$facility]);

        $typeDirectory = $this->createMock(FacilityTypeDirectoryInterface::class);
        $typeDirectory->expects(self::never())->method('listAll');
        $typeDirectory->expects(self::never())->method('resolveLabel');

        $typeRepository = $this->createMock(FacilityTypeRepositoryInterface::class);
        $typeRepository->expects(self::once())->method('findAllOrdered')->willReturn([$kitaType]);

        $directory = new DoctrineFacilityDirectory(
            facilityRepository: $facilityRepo,
            facilityTypeDirectory: $typeDirectory,
            facilityTypeRepository: $typeRepository,
        );

        $summaries = $directory->findAllSummaries();
        self::assertCount(1, $summaries);
        self::assertSame('Kindertagesstaette', $summaries[0]->typeLabel);
    }

    public function testRequestStackGatingBypassesCacheOutsideRequestsAndResetsAcrossRequests(): void
    {
        $now = new \DateTimeImmutable('2026-06-15 08:00:00', new \DateTimeZone('UTC'));
        $kita = new FacilityTypeEntity('019b1000-0000-7000-8000-000000000001', 'kita', 'Kindertagesstaette', 1, true, $now);
        $hort = new FacilityTypeEntity('019b1000-0000-7000-8000-000000000002', 'hort', 'Hort', 2, false, $now);

        $counter = new \ArrayObject(['calls' => 0]);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::exactly(4))
            ->method('createQueryBuilder')
            ->willReturnCallback(function () use ($counter, $kita, $hort): QueryBuilder {
                $counter['calls'] = (int) $counter['calls'] + 1;

                return $this->createQueryBuilderStub([$kita, $hort]);
            });

        $requestStack = new RequestStack([]);
        $repository = new DoctrineFacilityTypeRepository($entityManager, $requestStack);

        // Outside an HTTP request (e.g. CLI or multi-kernel test assertions): bypasses cache cleanly.
        self::assertSame([$kita, $hort], $repository->findAllOrdered());
        self::assertSame([$kita, $hort], $repository->findAllOrdered());
        self::assertSame(2, $counter['calls']);

        // Inside HTTP request #1: memoized across all read calls (1 query total).
        $request1 = Request::create('/facilities');
        $requestStack->push($request1);
        self::assertSame($kita, $repository->findByCode('kita'));
        self::assertSame($hort, $repository->findByCode('hort'));
        self::assertSame($kita, $repository->findDefault());
        self::assertSame([$kita, $hort], $repository->findAllOrdered());
        self::assertSame(3, $counter['calls']);

        // Switching to HTTP request #2 automatically invalidates request #1 cache.
        $requestStack->pop();
        $request2 = Request::create('/facilities');
        $requestStack->push($request2);
        self::assertSame($kita, $repository->findByCode('kita'));
        self::assertSame(4, $counter['calls']);
    }

    private function invokeResetInterface(ResetInterface $service): void
    {
        $service->reset();
    }

    /**
     * @param list<object>            $result
     * @param list<list<string>>|null $capturedInParameters
     */
    private function createQueryBuilderStub(array $result, ?array &$capturedInParameters = null): QueryBuilder
    {
        $query = $this->createStub(Query::class);
        $query->method('getResult')->willReturn($result);

        $qb = $this->createStub(QueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('from')->willReturnSelf();
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnCallback(
            static function (string $key, mixed $value) use ($qb, &$capturedInParameters): QueryBuilder {
                if ($capturedInParameters !== null && is_array($value)) {
                    /** @var list<string> $stringValues */
                    $stringValues = array_values(array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : '', $value));
                    $capturedInParameters[] = $stringValues;
                }

                return $qb;
            },
        );
        $qb->method('orderBy')->willReturnSelf();
        $qb->method('addOrderBy')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);

        return $qb;
    }
}
