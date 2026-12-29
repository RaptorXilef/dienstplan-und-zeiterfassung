<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Mobility;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\RemoteWorkRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\RemoteWorkRequestStatus;
use App\AbsenceRequests\Domain\TimeCorrectionRequestStatus;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Workspace\StaffTransferRequestCleanupInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class AbsenceTransferRequestCleanupAdapter implements StaffTransferRequestCleanupInterface
{
    public function __construct(
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private TimeCorrectionRequestRepositoryInterface $timeCorrectionRequestRepository,
        private RemoteWorkRequestRepositoryInterface $remoteWorkRequestRepository,
        private ClockInterface $clock,
    ) {
    }

    public function handleSourceFacilityTransfer(
        FacilityId $sourceFacilityId,
        StaffId $sourceStaffId,
        string $effectiveDateIso,
        AuthenticatedActorInterface $actor,
    ): int {
        $now = $this->clock->now();
        $effectiveDateGerman = $this->formatGermanDate($effectiveDateIso);
        $reason = sprintf('Automatisch storniert wegen dauerhafter Versetzung zum %s.', $effectiveDateGerman);
        $cancelledCount = 0;

        foreach ($this->absenceRequestRepository->findByFacilityAndStaff($sourceFacilityId, $sourceStaffId) as $request) {
            $status = $request->getStatus();
            if ($status === AbsenceRequestStatus::Pending || $status === AbsenceRequestStatus::CancellationRequested) {
                if ($request->getEndDateIso() < $effectiveDateIso) {
                    continue;
                }
                $request->cancelDueToTransfer($now, $reason, $actor->getActorUserId(), $actor->getDisplayName());
                $this->absenceRequestRepository->save($request);
                ++$cancelledCount;
                continue;
            }

            if ($status === AbsenceRequestStatus::Approved && $request->getStartDateIso() >= $effectiveDateIso) {
                $request->cancelDueToTransfer($now, $reason, $actor->getActorUserId(), $actor->getDisplayName());
                $this->absenceRequestRepository->save($request);
                ++$cancelledCount;
            }
        }

        foreach ($this->timeCorrectionRequestRepository->findByFacilityAndStaff($sourceFacilityId, $sourceStaffId) as $correction) {
            if ($correction->getStatus() !== TimeCorrectionRequestStatus::Pending) {
                continue;
            }
            if ($correction->getWorkDateIso() < $effectiveDateIso) {
                continue;
            }

            $correction->reject(
                decidedByUserId: $actor->getActorUserId(),
                decidedByDisplayName: $actor->getDisplayName(),
                decidedAt: $now,
                decisionReason: $reason,
            );
            $this->timeCorrectionRequestRepository->save($correction);
            ++$cancelledCount;
        }

        foreach ($this->remoteWorkRequestRepository->findByFacilityAndStaff($sourceFacilityId, $sourceStaffId) as $remoteRequest) {
            if ($remoteRequest->getStatus() !== RemoteWorkRequestStatus::Pending) {
                continue;
            }

            $remoteRequest->reject(
                decidedByUserId: $actor->getActorUserId(),
                decidedByDisplayName: $actor->getDisplayName(),
                decidedAt: $now,
                decisionReason: $reason,
            );
            $this->remoteWorkRequestRepository->save($remoteRequest);
            ++$cancelledCount;
        }

        return $cancelledCount;
    }

    private function formatGermanDate(string $isoDate): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate, new \DateTimeZone('UTC'));

        return $parsed !== false ? $parsed->format('d.m.Y') : $isoDate;
    }
}
