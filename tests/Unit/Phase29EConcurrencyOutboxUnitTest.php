<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Support\SickLeaveAbsenceOverrideService;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceRequestEntity;
use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Notifications\MailSendResult;
use App\Contracts\Notifications\NotificationDispatchItem;
use App\Contracts\Notifications\NotificationType;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Facility\Infrastructure\Terminology\RequestTerminologyContextProvider;
use App\Notifications\Application\Port\NotificationRepositoryInterface;
use App\Notifications\Infrastructure\Persistence\DoctrineNotificationDispatcher;
use App\Notifications\Infrastructure\Persistence\Entity\NotificationEntity;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\UserId;
use App\SharedKernel\Infrastructure\Concurrency\AdvisoryFileLockService;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class Phase29EConcurrencyOutboxUnitTest extends TestCase
{
    public function testS310PartialSickOverlapPreservesCancellationRequestedOnSplitSegments(): void
    {
        $facilityId = FacilityId::fromString('019e29e0-0000-7000-8000-000000000001');
        $staffId = StaffId::fromString('019e29e0-0000-7000-8000-000000000002');
        $userId = UserId::fromString('019e29e0-0000-7000-8000-000000000003');
        $approverId = UserId::fromString('019e29e0-0000-7000-8000-000000000004');
        $now = new \DateTimeImmutable('2026-07-08 09:00:00', new \DateTimeZone('UTC'));
        $cancelReqAt = new \DateTimeImmutable('2026-07-01 11:30:00', new \DateTimeZone('UTC'));

        // Approved Mon-Fri Urlaub (2026-07-06..2026-07-10) with active CancellationRequested
        $existing = new AbsenceRequestEntity(
            id: '019e29e0-0000-7000-8000-000000000010',
            facilityId: $facilityId,
            staffId: $staffId,
            requestedByUserId: $userId,
            type: AbsenceRequestType::Urlaub,
            startDate: new \DateTimeImmutable('2026-07-06', new \DateTimeZone('UTC')),
            endDate: new \DateTimeImmutable('2026-07-10', new \DateTimeZone('UTC')),
            employeeNote: 'Sommerurlaub',
            createdAt: new \DateTimeImmutable('2026-06-01 08:00:00', new \DateTimeZone('UTC')),
        );
        $existing->approve($approverId, 'Leitung Alpha', new \DateTimeImmutable('2026-06-02 08:00:00', new \DateTimeZone('UTC')));
        $existing->requestCancellation($cancelReqAt, 'Projekt verschoben');

        $repo = new class([$existing]) implements AbsenceRequestRepositoryInterface {
            /** @var array<string, AbsenceRequestEntity> */
            private array $items = [];

            /** @param list<AbsenceRequestEntity> $initial */
            public function __construct(array $initial)
            {
                foreach ($initial as $item) {
                    $this->items[$item->getId()] = $item;
                }
            }

            public function findById(string $id): ?AbsenceRequestEntity
            {
                return $this->items[$id] ?? null;
            }

            public function findByIdForUpdate(string $id): ?AbsenceRequestEntity
            {
                return $this->findById($id);
            }

            public function findByFacility(FacilityId $facilityId): array
            {
                return array_values($this->items);
            }

            public function findByFacilityAndStaff(FacilityId $facilityId, StaffId $staffId): array
            {
                return array_values($this->items);
            }

            public function findApprovedOverlappingRange(FacilityId $facilityId, \DateTimeImmutable $fromDate, \DateTimeImmutable $toDate): array
            {
                return [];
            }

            public function findOverlappingRangeByStatuses(FacilityId $facilityId, \DateTimeImmutable $fromDate, \DateTimeImmutable $toDate, array $statuses): array
            {
                return [];
            }

            public function findActiveOverlappingForStaff(FacilityId $facilityId, StaffId $staffId, \DateTimeImmutable $fromDate, \DateTimeImmutable $toDate): array
            {
                return array_values(array_filter(
                    $this->items,
                    static fn (AbsenceRequestEntity $r): bool => in_array(
                        $r->getStatus(),
                        [AbsenceRequestStatus::Pending, AbsenceRequestStatus::Approved, AbsenceRequestStatus::CancellationRequested],
                        true,
                    ),
                ));
            }

            public function save(AbsenceRequestEntity $request): void
            {
                $this->items[$request->getId()] = $request;
            }
        };

        $idGen = $this->createSequentialIdGenerator();
        $expander = new WorkdayRangeExpander();
        $service = new SickLeaveAbsenceOverrideService($repo, $idGen, $expander);

        // Sick ONLY on Wednesday 2026-07-08 -> splits into Mon-Tue and Thu-Fri!
        $summaries = $service->resolveOverlappingRequests(
            facilityId: $facilityId,
            staffId: $staffId,
            sickLeaveType: SickLeaveType::KrankMitAttest,
            sickStartDate: new \DateTimeImmutable('2026-07-08', new \DateTimeZone('UTC')),
            sickEndDate: new \DateTimeImmutable('2026-07-08', new \DateTimeZone('UTC')),
            sickWorkdays: $expander->expand('2026-07-08', '2026-07-08'),
            noticesByYearWeek: [],
            now: $now,
        );

        self::assertCount(1, $summaries);
        self::assertStringContainsString('bleibt fuer die verbleibenden Tage bestehen', $summaries[0]);
        self::assertSame(AbsenceRequestStatus::Cancelled, $existing->getStatus());

        $remaining = $repo->findActiveOverlappingForStaff(
            $facilityId,
            $staffId,
            new \DateTimeImmutable('2026-07-06', new \DateTimeZone('UTC')),
            new \DateTimeImmutable('2026-07-10', new \DateTimeZone('UTC')),
        );
        self::assertCount(2, $remaining);
        foreach ($remaining as $segment) {
            self::assertSame(AbsenceRequestStatus::CancellationRequested, $segment->getStatus());
            self::assertSame('Projekt verschoben', $segment->getCancellationReason());
            self::assertEquals($cancelReqAt, $segment->getCancellationRequestedAt());
        }
    }

    public function testS316AdvisoryFileLockPreventsOverlapAndReleasesCleanly(): void
    {
        $lockDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dienstplan_lock_test_'.bin2hex(random_bytes(6));
        $service = new AdvisoryFileLockService($lockDir);

        try {
            $first = $service->tryAcquire('phase29e-retention');
            self::assertNotNull($first);

            // Second concurrent attempt must fail closed (non-blocking)
            $second = $service->tryAcquire('phase29e-retention');
            self::assertNull($second);

            // After release, re-acquiring succeeds immediately
            $first->release();
            $third = $service->tryAcquire('phase29e-retention');
            self::assertNotNull($third);
            $third->release();
        } finally {
            @unlink($lockDir.DIRECTORY_SEPARATOR.'phase29e-retention.lock');
            @rmdir($lockDir);
        }
    }

    public function testS316NotificationDispatcherLogsAndSurvivesPersistenceError(): void
    {
        $failingRepo = new class implements NotificationRepositoryInterface {
            public function save(NotificationEntity $entity): void
            {
                throw new \RuntimeException('Simulated DB timeout');
            }

            public function saveAll(array $entities): void
            {
                throw new \RuntimeException('Simulated DB timeout on saveAll');
            }

            public function findById(string $id): ?NotificationEntity
            {
                return null;
            }

            public function findForUser(UserId $recipientUserId, bool $onlyUnread = false, int $limit = 100): array
            {
                return [];
            }

            public function countUnreadForUser(UserId $recipientUserId): int
            {
                return 0;
            }

            public function countReadForUser(UserId $recipientUserId): int
            {
                return 0;
            }

            public function markAllReadForUser(UserId $recipientUserId, \DateTimeImmutable $now): int
            {
                return 0;
            }

            public function markUnreadReadByReference(string $referenceType, string $referenceId, \DateTimeImmutable $now): int
            {
                return 0;
            }

            public function deleteOneForUser(string $id, UserId $recipientUserId): bool
            {
                return false;
            }

            public function deleteManyForUser(array $ids, UserId $recipientUserId): int
            {
                return 0;
            }

            public function deleteAllReadForUser(UserId $recipientUserId): int
            {
                return 0;
            }
        };

        $clock = new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-07-08 10:00:00', new \DateTimeZone('UTC'));
            }

            public function today(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-07-08 00:00:00', new \DateTimeZone('UTC'));
            }
        };

        $logger = new class extends AbstractLogger {
            /** @var list<array{level: string, message: string}> */
            public array $records = [];

            /** @param array<mixed, mixed> $context */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message];
            }
        };

        $dispatcher = new DoctrineNotificationDispatcher(
            notificationRepository: $failingRepo,
            idGenerator: $this->createSequentialIdGenerator(),
            clock: $clock,
            emailBridge: null,
            logger: $logger,
        );

        $report = $dispatcher->dispatchWithReport(new NotificationDispatchItem(
            recipientUserId: UserId::fromString('019e29e0-0000-7000-8000-000000000099'),
            facilityId: FacilityId::fromString('019e29e0-0000-7000-8000-000000000098'),
            type: NotificationType::AbsenceRequestApproved,
            title: 'Genehmigt',
            body: 'Urlaub genehmigt',
            actionUrl: '/facilities/x/requests',
        ));

        self::assertSame(0, $report->notificationsCreated);
        self::assertSame(0, $report->emailsDelivered);
        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
    }

    public function testS308MailSendResultDistinguishesDisabledFromTransientFailure(): void
    {
        $disabled = MailSendResult::disabled('Fictional address');
        $failed = MailSendResult::failed(null, 'SMTP 421 temporary failure');

        self::assertFalse($disabled->success);
        self::assertTrue($disabled->disabled);
        self::assertFalse($failed->success);
        self::assertFalse($failed->disabled);
    }

    public function testS317TerminologyAndBrandLogoProvidersResetOnClearAndPostFlush(): void
    {
        $carrierId = CarrierId::fromString('019e29e0-0000-7000-8000-000000000050');
        $facilityId = FacilityId::fromString('019e29e0-0000-7000-8000-000000000051');

        $requestStack = new RequestStack([Request::create('/')]);

        $actorProvider = new class implements CurrentActorProviderInterface {
            public function getCurrentActor(): ?AuthenticatedActorInterface
            {
                return null;
            }

            public function requireCurrentActor(): AuthenticatedActorInterface
            {
                throw new \RuntimeException('No actor in test');
            }
        };

        $facilityDirectory = new class($facilityId, $carrierId) implements FacilityDirectoryInterface {
            public int $calls = 0;

            public function __construct(
                private readonly FacilityId $facilityId,
                private readonly CarrierId $carrierId,
            ) {
            }

            public function findSummaryById(FacilityId $facilityId): FacilitySummary
            {
                ++$this->calls;

                return new FacilitySummary(
                    id: $this->facilityId,
                    name: 'Kita Cache',
                    type: FacilityType::Kita,
                    planningYear: 2026,
                    carrierId: $this->carrierId,
                );
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                return null;
            }

            public function findAllSummaries(): array
            {
                return [];
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return [];
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return [];
            }
        };

        $carrierDirectory = new class($carrierId) implements CarrierDirectoryInterface {
            public int $calls = 0;
            public string $name = 'Traeger Alt';

            public function __construct(private readonly CarrierId $carrierId)
            {
            }

            public function findById(CarrierId $carrierId): CarrierSummary
            {
                ++$this->calls;

                return new CarrierSummary(
                    id: $this->carrierId,
                    name: $this->name,
                );
            }

            public function findAllSummaries(): array
            {
                return [];
            }
        };

        $provider = new RequestTerminologyContextProvider(
            requestStack: $requestStack,
            actorProvider: $actorProvider,
            facilityDirectory: $facilityDirectory,
            carrierDirectory: $carrierDirectory,
        );

        // First call populates request cache
        self::assertSame('Traeger Alt', $provider->carrierNameForFacilityId($facilityId));
        self::assertSame(1, $carrierDirectory->calls);

        // Cached within same request
        $carrierDirectory->name = 'Traeger Neu';
        self::assertSame('Traeger Alt', $provider->carrierNameForFacilityId($facilityId));
        self::assertSame(1, $carrierDirectory->calls);

        // postFlush invalidates cache cleanly
        $provider->postFlush();
        self::assertSame('Traeger Neu', $provider->carrierNameForFacilityId($facilityId));
        self::assertSame(2, $carrierDirectory->calls);

        // onClear invalidates cache cleanly as well
        $carrierDirectory->name = 'Traeger OnClear';
        $provider->onClear();
        self::assertSame('Traeger OnClear', $provider->carrierNameForFacilityId($facilityId));
        self::assertSame(3, $carrierDirectory->calls);

        // reset() invalidates cache cleanly as well
        $carrierDirectory->name = 'Traeger Reset';
        $provider->reset();
        self::assertSame('Traeger Reset', $provider->carrierNameForFacilityId($facilityId));
        self::assertSame(4, $carrierDirectory->calls);
    }

    private function createSequentialIdGenerator(): IdGeneratorInterface
    {
        return new class implements IdGeneratorInterface {
            private int $seq = 100;

            public function generateUuidV7(): string
            {
                return sprintf('019e29e0-0000-7000-8000-%012d', $this->seq++);
            }

            public function generateFacilityId(): FacilityId
            {
                return FacilityId::fromString($this->generateUuidV7());
            }

            public function generateCarrierId(): CarrierId
            {
                return CarrierId::fromString($this->generateUuidV7());
            }

            public function generateAreaId(): AreaId
            {
                return AreaId::fromString($this->generateUuidV7());
            }

            public function generateStaffId(): StaffId
            {
                return StaffId::fromString($this->generateUuidV7());
            }

            public function generateUserId(): UserId
            {
                return UserId::fromString($this->generateUuidV7());
            }
        };
    }
}
