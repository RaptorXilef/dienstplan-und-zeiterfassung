<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Application\SwitchToDatabaseMode;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilityStorageModeSwitcherInterface;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\WorkspaceStorage\Infrastructure\Persistence\DatabaseWorkspaceAdapter;
use App\WorkspaceStorage\Infrastructure\Session\FileSessionWorkspaceAdapter;

final readonly class SwitchToDatabaseModeHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private FacilityStorageModeSwitcherInterface $storageModeSwitcher,
        private DatabaseWorkspaceAdapter $databaseAdapter,
        private FileSessionWorkspaceAdapter $fileSessionAdapter,
        private WorkspaceArchiveCodecInterface $archiveCodec,
    ) {
    }

    public function handle(SwitchToDatabaseModeCommand $command): WorkspaceSnapshot
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $command->facilityId->toString()));
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);

        if ($command->uploadedZipBinary !== null) {
            $snapshot = $this->archiveCodec->decode(
                zipBinary: $command->uploadedZipBinary,
                expectedFacilityId: $command->allowFacilityRebind ? null : $facility->id,
                rebindFacilityId: $command->allowFacilityRebind ? $facility->id : null,
            );
        } else {
            $snapshot = $this->fileSessionAdapter->load($facility->id, $facility->planningYear);
            if ($snapshot === null) {
                throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
            }
        }

        $normalizedSnapshot = $snapshot->withFacilityMetadata($facility, $areas);

        $this->databaseAdapter->save($normalizedSnapshot);
        $this->storageModeSwitcher->switchStorageMode($facility->id, FacilityStorageMode::Database);
        $this->fileSessionAdapter->clearSession($facility->id, $normalizedSnapshot->planningYear);
        $this->fileSessionAdapter->clearSession($facility->id, $facility->planningYear);

        return $normalizedSnapshot;
    }
}
