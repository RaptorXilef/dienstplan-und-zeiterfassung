<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Persistence;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;

final readonly class DoctrineTimesheetSignatureChangeNotifier implements TimesheetSignatureChangeNotifierInterface
{
    public function __construct(
        private TimesheetSignatureRepositoryInterface $signatureRepository,
        private ?SecurityAuditRecorderInterface $auditRecorder = null,
        private ?FacilityDirectoryInterface $facilityDirectory = null,
    ) {
    }

    public function notifyMonthDataChanged(
        FacilityId $facilityId,
        StaffId $staffId,
        int $year,
        int $month,
        string $source,
        ?AuthenticatedActorInterface $actor = null,
        array $metadata = [],
    ): void {
        if ($month < 1 || $month > 12) {
            return;
        }

        $facilitySummary = $this->facilityDirectory?->findSummaryById($facilityId);
        $cutoff = $facilitySummary->annualSummaryCutoffDate ?? AnnualCutoffDate::calendarYear();
        $firstDayOfMonth = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month), new \DateTimeZone('UTC'));
        $period = $cutoff->resolvePeriodForDate($firstDayOfMonth);

        /** @var list<array{year: int, month: int}> $yearMonths */
        $yearMonths = [];
        $cursor = $firstDayOfMonth;
        $periodEndMonthStart = $period->endDate->modify('first day of this month')->setTime(0, 0, 0);
        while ($cursor <= $periodEndMonthStart && count($yearMonths) < 12) {
            $yearMonths[] = [
                'year' => (int) $cursor->format('Y'),
                'month' => (int) $cursor->format('n'),
            ];
            $cursor = $cursor->modify('+1 month');
        }

        if ($yearMonths === []) {
            $yearMonths[] = ['year' => $year, 'month' => $month];
        }

        $activeSignatures = $this->signatureRepository->findActiveForStaffMonths($facilityId, $staffId, $yearMonths);
        if ($activeSignatures === []) {
            return;
        }

        ksort($activeSignatures);
        foreach ($activeSignatures as $activeSignature) {
            $isCascaded = $activeSignature->getYear() !== $year || $activeSignature->getMonth() !== $month;
            $this->recordAuditEvent(
                facilityId: $facilityId,
                signature: $activeSignature,
                source: $source,
                actor: $actor,
                metadata: array_merge($metadata, [
                    'cascaded' => $isCascaded,
                    'origin_year' => $year,
                    'origin_month' => $month,
                ]),
            );
        }
    }

    public function notifyStaffSignedMonthsChanged(
        FacilityId $facilityId,
        StaffId $staffId,
        string $source,
        ?AuthenticatedActorInterface $actor = null,
        array $metadata = [],
    ): void {
        $activeSignatures = $this->signatureRepository->findAllActiveForStaff($facilityId, $staffId);
        foreach ($activeSignatures as $activeSignature) {
            $this->recordAuditEvent(
                facilityId: $facilityId,
                signature: $activeSignature,
                source: $source,
                actor: $actor,
                metadata: array_merge($metadata, ['cascaded' => false]),
            );
        }
    }

    public function notifyFacilitySignedMonthsChanged(
        FacilityId $facilityId,
        string $source,
        ?AuthenticatedActorInterface $actor = null,
        array $metadata = [],
    ): void {
        $activeSignatures = $this->signatureRepository->findAllActiveForFacility($facilityId);
        foreach ($activeSignatures as $activeSignature) {
            $this->recordAuditEvent(
                facilityId: $facilityId,
                signature: $activeSignature,
                source: $source,
                actor: $actor,
                metadata: array_merge($metadata, ['cascaded' => false]),
            );
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function recordAuditEvent(
        FacilityId $facilityId,
        TimesheetSignatureEntity $signature,
        string $source,
        ?AuthenticatedActorInterface $actor,
        array $metadata,
    ): void {
        $this->auditRecorder?->recordAuditEvent(
            actor: $actor,
            action: 'timesheet.modified_after_signature',
            targetType: 'timesheet_signature',
            targetId: $signature->getId(),
            metadata: array_merge($metadata, [
                'facility_id' => $facilityId->toString(),
                'staff_id' => $signature->getStaffIdString(),
                'year' => $signature->getYear(),
                'month' => $signature->getMonth(),
                'source' => $source,
                'previous_snapshot_hash' => $signature->getSnapshotHashSha256(),
                'revision' => $signature->getRevision(),
            ]),
        );
    }
}
