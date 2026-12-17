<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Session;

use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Contracts\Workspace\WorkspaceYearData;
use App\SharedKernel\Domain\FacilityId;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class FileSessionWorkspaceAdapter implements PlanningWorkspaceRepositoryInterface, MultiYearWorkspaceCatalogInterface
{
    private const string SESSION_KEY_PREFIX = 'dpz_workspace.';

    public function __construct(
        private RequestStack $requestStack,
        private WorkspaceArchiveCodecInterface $archiveCodec,
        private WorkspaceSnapshotSerializer $serializer,
    ) {
    }

    public function load(FacilityId $facilityId, int $planningYear): ?WorkspaceSnapshot
    {
        $session = $this->getSessionOrNull();
        if ($session === null) {
            return null;
        }

        $entry = $session->get($this->sessionKey($facilityId, $planningYear));
        if (!is_array($entry) || !isset($entry['snapshot']) || !is_array($entry['snapshot'])) {
            return null;
        }

        return $this->serializer->fromArray($entry['snapshot']);
    }

    public function save(WorkspaceSnapshot $snapshot): void
    {
        $session = $this->requireSession();
        $cleanPrimary = $snapshot->additionalYears === [] ? $snapshot : $snapshot->withAdditionalYears([]);
        $session->set($this->sessionKey($snapshot->facilityId, $snapshot->planningYear), [
            'snapshot' => $this->serializer->toArray($cleanPrimary),
            'dirty' => true,
        ]);
    }

    public function delete(FacilityId $facilityId, int $planningYear): void
    {
        $session = $this->getSessionOrNull();
        if ($session === null) {
            return;
        }

        $session->remove($this->sessionKey($facilityId, $planningYear));
    }

    public function hasWorkspace(FacilityId $facilityId, int $planningYear): bool
    {
        $session = $this->getSessionOrNull();
        if ($session === null) {
            return false;
        }

        return $session->has($this->sessionKey($facilityId, $planningYear));
    }

    public function isDirty(FacilityId $facilityId, int $planningYear): bool
    {
        $session = $this->getSessionOrNull();
        if ($session === null) {
            return false;
        }

        $entry = $session->get($this->sessionKey($facilityId, $planningYear));
        if (!is_array($entry) || !isset($entry['dirty'])) {
            return false;
        }

        return (bool) $entry['dirty'];
    }

    public function listAvailableYears(FacilityId $facilityId): array
    {
        $session = $this->getSessionOrNull();
        if ($session === null) {
            return [];
        }

        $prefix = self::SESSION_KEY_PREFIX.$facilityId->toString().'.';
        $prefixLength = strlen($prefix);
        $years = [];

        foreach ($session->all() as $key => $entry) {
            if (!is_string($key) || !str_starts_with($key, $prefix)) {
                continue;
            }
            if (!is_array($entry) || !isset($entry['snapshot']) || !is_array($entry['snapshot'])) {
                continue;
            }

            $suffix = substr($key, $prefixLength);
            if ($suffix !== '' && ctype_digit($suffix)) {
                $year = (int) $suffix;
                if ($year >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $year <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
                    $years[$year] = $year;
                }
            }
        }

        ksort($years);

        return array_values($years);
    }

    public function hasPersistedData(FacilityId $facilityId, int $planningYear): bool
    {
        return $this->hasWorkspace($facilityId, $planningYear);
    }

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    public function initializeEmpty(FacilitySummary $facility, array $areas = [], ?int $planningYear = null): WorkspaceSnapshot
    {
        $snapshot = WorkspaceSnapshot::emptyForFacility($facility, $areas, $planningYear);
        $this->storeSnapshotClean($snapshot);

        return $snapshot;
    }

    public function importArchive(
        string $zipBinary,
        FacilityId $targetFacilityId,
        bool $allowFacilityRebind = false,
    ): WorkspaceSnapshot {
        $snapshot = $this->archiveCodec->decode(
            zipBinary: $zipBinary,
            expectedFacilityId: $allowFacilityRebind ? null : $targetFacilityId,
            rebindFacilityId: $allowFacilityRebind ? $targetFacilityId : null,
        );

        foreach ($snapshot->includedYears() as $year) {
            $yearSnapshot = $snapshot->extractYearSnapshot($year);
            if ($yearSnapshot !== null) {
                $this->storeSnapshotClean($yearSnapshot);
            }
        }

        return $snapshot;
    }

    public function exportArchive(FacilityId $facilityId, int $planningYear): string
    {
        $snapshot = $this->load($facilityId, $planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facilityId, $planningYear);
        }

        $loadedYears = $this->listAvailableYears($facilityId);
        /** @var array<int, WorkspaceYearData> $additionalYears */
        $additionalYears = [];
        foreach ($loadedYears as $otherYear) {
            if ($otherYear === $planningYear) {
                continue;
            }
            $otherSnapshot = $this->load($facilityId, $otherYear);
            if ($otherSnapshot !== null) {
                $additionalYears[$otherYear] = WorkspaceYearData::fromSnapshot($otherSnapshot);
            }
        }

        $bundle = $additionalYears === [] ? $snapshot : $snapshot->withAdditionalYears($additionalYears);
        $zipBinary = $this->archiveCodec->encode($bundle);

        foreach ($loadedYears as $loadedYear) {
            $this->markExported($facilityId, $loadedYear);
        }
        $this->markExported($facilityId, $planningYear);

        return $zipBinary;
    }

    public function markExported(FacilityId $facilityId, int $planningYear): void
    {
        $session = $this->getSessionOrNull();
        if ($session === null) {
            return;
        }

        $key = $this->sessionKey($facilityId, $planningYear);
        $entry = $session->get($key);
        if (!is_array($entry) || !isset($entry['snapshot']) || !is_array($entry['snapshot'])) {
            return;
        }

        $entry['dirty'] = false;
        $session->set($key, $entry);
    }

    public function clearSession(FacilityId $facilityId, int $planningYear): void
    {
        $this->delete($facilityId, $planningYear);
    }

    public function storeSnapshotClean(WorkspaceSnapshot $snapshot): void
    {
        $session = $this->requireSession();
        $cleanPrimary = $snapshot->additionalYears === [] ? $snapshot : $snapshot->withAdditionalYears([]);
        $session->set($this->sessionKey($snapshot->facilityId, $snapshot->planningYear), [
            'snapshot' => $this->serializer->toArray($cleanPrimary),
            'dirty' => false,
        ]);
    }

    private function sessionKey(FacilityId $facilityId, int $planningYear): string
    {
        return self::SESSION_KEY_PREFIX.$facilityId->toString().'.'.$planningYear;
    }

    private function getSessionOrNull(): ?SessionInterface
    {
        try {
            return $this->requestStack->getSession();
        } catch (SessionNotFoundException) {
            return null;
        }
    }

    private function requireSession(): SessionInterface
    {
        try {
            return $this->requestStack->getSession();
        } catch (SessionNotFoundException $exception) {
            throw new \RuntimeException('Keine aktive Sitzung fuer den Datei-Modus verfuegbar.', 0, $exception);
        }
    }
}
