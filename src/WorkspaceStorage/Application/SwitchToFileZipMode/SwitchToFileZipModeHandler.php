<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Application\SwitchToFileZipMode;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityStorageModeSwitcherInterface;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Contracts\Workspace\WorkspaceYearData;
use App\WorkspaceStorage\Infrastructure\Persistence\DatabaseWorkspaceAdapter;
use App\WorkspaceStorage\Infrastructure\Session\FileSessionWorkspaceAdapter;

final readonly class SwitchToFileZipModeHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private FacilityStorageModeSwitcherInterface $storageModeSwitcher,
        private DatabaseWorkspaceAdapter $databaseAdapter,
        private FileSessionWorkspaceAdapter $fileSessionAdapter,
        private WorkspaceArchiveCodecInterface $archiveCodec,
    ) {
    }

    public function handle(SwitchToFileZipModeCommand $command): SwitchToFileZipResult
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        $availableYears = $this->databaseAdapter->listAvailableYears($facility->id);
        $primaryYear = in_array($facility->planningYear, $availableYears, true)
            ? $facility->planningYear
            : ($availableYears !== [] ? $availableYears[count($availableYears) - 1] : $facility->planningYear);

        $snapshot = $this->databaseAdapter->load($facility->id, $primaryYear)
            ?? WorkspaceSnapshot::emptyForFacility($facility, $areas, $primaryYear);

        /** @var array<int, WorkspaceYearData> $additionalYears */
        $additionalYears = [];
        /** @var list<WorkspaceSnapshot> $allYearSnapshots */
        $allYearSnapshots = [$snapshot];
        foreach ($availableYears as $otherYear) {
            if ($otherYear === $primaryYear) {
                continue;
            }
            $otherSnapshot = $this->databaseAdapter->load($facility->id, $otherYear);
            if ($otherSnapshot !== null) {
                $additionalYears[$otherYear] = WorkspaceYearData::fromSnapshot($otherSnapshot);
                $allYearSnapshots[] = $otherSnapshot;
            }
        }

        $bundle = $additionalYears === [] ? $snapshot : $snapshot->withAdditionalYears($additionalYears);
        $zipBinary = $this->archiveCodec->encode($bundle);

        $this->storageModeSwitcher->switchStorageMode($facility->id, FacilityStorageMode::FileZip);
        foreach ($allYearSnapshots as $yearSnapshot) {
            $this->fileSessionAdapter->storeSnapshotClean($yearSnapshot);
        }

        if ($command->purgeDatabaseData) {
            foreach (array_values(array_unique([$primaryYear, ...$availableYears])) as $yearToDelete) {
                $this->databaseAdapter->delete($facility->id, $yearToDelete);
            }
        }

        return new SwitchToFileZipResult(
            zipBinary: $zipBinary,
            filename: self::buildFilename($facility->name, $primaryYear),
            databasePurged: $command->purgeDatabaseData,
        );
    }

    public static function buildFilename(string $facilityName, int $planningYear): string
    {
        $slug = preg_replace('/[^a-z0-9]+/i', '-', strtolower(trim($facilityName)));
        $normalized = trim((string) $slug, '-');
        if ($normalized === '') {
            $normalized = 'arbeitsbereich';
        }

        return sprintf('dienstplan-%s-%d.zip', $normalized, $planningYear);
    }
}
