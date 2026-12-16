<?php

declare(strict_types=1);

namespace App\Tests\Unit\WorkspaceStorage;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityType;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\WorkspaceStorage\Infrastructure\DelegatingWorkspaceRepository;
use PHPUnit\Framework\TestCase;

final class DelegatingWorkspaceRepositoryTest extends TestCase
{
    public function testRoutesPerFacilityStorageModeToMatchingAdapter(): void
    {
        $facilityA = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000001');
        $facilityB = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000002');
        $unknownFacility = FacilityId::fromString('0195b6a0-0000-7000-8000-000000000999');

        $summaryA = new FacilitySummary($facilityA, 'Kita DB', FacilityType::Kita, 2026, FacilityStorageMode::Database);
        $summaryB = new FacilitySummary($facilityB, 'Hort ZIP', FacilityType::Hort, 2026, FacilityStorageMode::FileZip);

        $directory = new readonly class([$summaryA, $summaryB]) implements FacilityDirectoryInterface {
            /**
             * @param list<FacilitySummary> $summaries
             */
            public function __construct(private array $summaries)
            {
            }

            public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
            {
                foreach ($this->summaries as $summary) {
                    if ($summary->id->equals($facilityId)) {
                        return $summary;
                    }
                }

                return null;
            }

            public function findByKioskCode(string $code): ?FacilitySummary
            {
                $normalized = strtolower(trim($code));
                foreach ($this->summaries as $summary) {
                    if ($summary->kioskCode === $normalized) {
                        return $summary;
                    }
                }

                return null;
            }

            public function findAllSummaries(): array
            {
                return $this->summaries;
            }

            public function findSummariesByCarrierId(CarrierId $carrierId): array
            {
                return array_values(array_filter(
                    $this->summaries,
                    static fn (FacilitySummary $summary): bool => $summary->carrierId !== null && $summary->carrierId->equals($carrierId),
                ));
            }

            public function findAreasByFacilityId(FacilityId $facilityId): array
            {
                return [];
            }
        };

        $dbAdapter = $this->createInMemoryAdapter(trackDirty: false);
        $fileAdapter = $this->createInMemoryAdapter(trackDirty: true);

        $delegating = new DelegatingWorkspaceRepository($directory, $dbAdapter, $fileAdapter);

        $snapshotA = new WorkspaceSnapshot(
            facilityId: $facilityA,
            planningYear: 2026,
            facilityName: 'Kita DB',
            facilityType: FacilityType::Kita,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
        );
        $snapshotB = new WorkspaceSnapshot(
            facilityId: $facilityB,
            planningYear: 2026,
            facilityName: 'Hort ZIP',
            facilityType: FacilityType::Hort,
            breakCalculationSetting: BreakCalculationSetting::MinuteExact,
        );

        $delegating->save($snapshotA);
        $delegating->save($snapshotB);

        // Facility A routed exclusively to DB adapter
        self::assertTrue($dbAdapter->hasWorkspace($facilityA, 2026));
        self::assertFalse($fileAdapter->hasWorkspace($facilityA, 2026));
        self::assertFalse($delegating->isDirty($facilityA, 2026));

        // Facility B routed exclusively to File/Session adapter
        self::assertFalse($dbAdapter->hasWorkspace($facilityB, 2026));
        self::assertTrue($fileAdapter->hasWorkspace($facilityB, 2026));
        self::assertTrue($delegating->isDirty($facilityB, 2026));

        self::assertSame('Kita DB', $delegating->load($facilityA, 2026)?->facilityName);
        self::assertSame('Hort ZIP', $delegating->load($facilityB, 2026)?->facilityName);

        // Unknown facility handled gracefully
        self::assertNull($delegating->load($unknownFacility, 2026));
        self::assertFalse($delegating->hasWorkspace($unknownFacility, 2026));
        self::assertFalse($delegating->isDirty($unknownFacility, 2026));

        // Delete delegates to the right adapter only
        $delegating->delete($facilityB, 2026);
        self::assertFalse($fileAdapter->hasWorkspace($facilityB, 2026));
        self::assertTrue($dbAdapter->hasWorkspace($facilityA, 2026));
    }

    private function createInMemoryAdapter(bool $trackDirty): PlanningWorkspaceRepositoryInterface
    {
        return new class($trackDirty) implements PlanningWorkspaceRepositoryInterface {
            /** @var array<string, WorkspaceSnapshot> */
            private array $store = [];
            /** @var array<string, bool> */
            private array $dirty = [];

            public function __construct(private readonly bool $trackDirty)
            {
            }

            public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
            {
                return $this->store[$this->key($facilityId, $planningYear)] ?? null;
            }

            public function save(WorkspaceSnapshot $snapshot): void
            {
                $key = $this->key($snapshot->facilityId, $snapshot->planningYear);
                $this->store[$key] = $snapshot;
                $this->dirty[$key] = $this->trackDirty;
            }

            public function delete(FacilityId $facilityId, int $planningYear): void
            {
                $key = $this->key($facilityId, $planningYear);
                unset($this->store[$key], $this->dirty[$key]);
            }

            public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
            {
                return isset($this->store[$this->key($facilityId, $planningYear)]);
            }

            public function isDirty(FacilityId $facilityId, int $planningYear): bool
            {
                return $this->dirty[$this->key($facilityId, $planningYear)] ?? false;
            }

            private function key(FacilityId $facilityId, int $planningYear): string
            {
                return $facilityId->toString().':'.$planningYear;
            }
        };
    }
}
