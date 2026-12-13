<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Application\SwitchToFileZipMode;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityStorageModeSwitcherInterface;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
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
        $snapshot = $this->databaseAdapter->load($facility->id, $facility->planningYear)
            ?? WorkspaceSnapshot::emptyForFacility($facility, $areas);

        $zipBinary = $this->archiveCodec->encode($snapshot);

        $this->storageModeSwitcher->switchStorageMode($facility->id, FacilityStorageMode::FileZip);
        $this->fileSessionAdapter->storeSnapshotClean($snapshot);

        if ($command->purgeDatabaseData) {
            $this->databaseAdapter->delete($facility->id, $facility->planningYear);
        }

        return new SwitchToFileZipResult(
            zipBinary: $zipBinary,
            filename: self::buildFilename($facility->name, $facility->planningYear),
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
