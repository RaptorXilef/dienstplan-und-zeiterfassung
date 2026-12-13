<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Session;

use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceArchiveCodecInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class FileSessionWorkspaceAdapter implements PlanningWorkspaceRepositoryInterface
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
        $session->set($this->sessionKey($snapshot->facilityId, $snapshot->planningYear), [
            'snapshot' => $this->serializer->toArray($snapshot),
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

    /**
     * @param list<FacilityAreaSummary> $areas
     */
    public function initializeEmpty(FacilitySummary $facility, array $areas = []): WorkspaceSnapshot
    {
        $snapshot = WorkspaceSnapshot::emptyForFacility($facility, $areas);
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

        $this->storeSnapshotClean($snapshot);

        return $snapshot;
    }

    public function exportArchive(FacilityId $facilityId, int $planningYear): string
    {
        $snapshot = $this->load($facilityId, $planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facilityId, $planningYear);
        }

        $zipBinary = $this->archiveCodec->encode($snapshot);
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
        $session->set($this->sessionKey($snapshot->facilityId, $snapshot->planningYear), [
            'snapshot' => $this->serializer->toArray($snapshot),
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
