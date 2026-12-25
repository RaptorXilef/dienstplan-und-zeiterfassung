<?php

declare(strict_types=1);

namespace App\StaffManagement\Application\Mobility;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Workspace\StaffSecondmentRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class CancelStaffSecondmentHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private StaffSecondmentRepositoryInterface $secondmentRepository,
        private ClockInterface $clock,
        private SecurityAuditRecorderInterface $auditRecorder,
        private StaffMobilityPolicy $mobilityPolicy = new StaffMobilityPolicy(),
    ) {
    }

    public function handle(CancelStaffSecondmentCommand $command): StaffSecondmentRecord
    {
        $record = $this->secondmentRepository->findById(trim($command->secondmentId));
        if ($record === null) {
            throw new \InvalidArgumentException('Die ausgewaehlte Abordnung wurde nicht gefunden.');
        }

        if (!$record->isActive()) {
            throw new \InvalidArgumentException('Diese Abordnung wurde bereits storniert.');
        }

        $sourceFacility = $this->facilityDirectory->findSummaryById(FacilityId::fromString($record->sourceFacilityId));
        $targetFacility = $this->facilityDirectory->findSummaryById(FacilityId::fromString($record->targetFacilityId));
        if ($sourceFacility === null || $targetFacility === null) {
            throw new \InvalidArgumentException('Quell- oder Ziel-Einrichtung dieser Abordnung existiert nicht mehr.');
        }

        $this->mobilityPolicy->assertCanManageBetween($command->actor, $sourceFacility, $targetFacility);

        $now = $this->clock->now();
        $shortenTo = $command->shortenToDateIso !== null ? trim($command->shortenToDateIso) : null;
        if ($shortenTo === '') {
            $shortenTo = null;
        }

        if ($shortenTo !== null) {
            if (!StaffSecondmentRecord::isValidIsoDate($shortenTo)) {
                throw new \InvalidArgumentException(sprintf('Ungueltiges Enddatum "%s" (erwartet JJJJ-MM-TT).', $shortenTo));
            }
            if ($shortenTo < $record->startDate || $shortenTo >= $record->endDate) {
                throw new \InvalidArgumentException(sprintf('Das vorzeitige Enddatum muss zwischen %s und vor %s liegen.', $record->startDate, $record->endDate));
            }

            $this->secondmentRepository->shortenEndDate($record->id, $shortenTo);
            $updated = $record->withEndDate($shortenTo);

            $this->auditRecorder->recordAuditEvent(
                actor: $command->actor,
                action: 'staff.secondment_cancelled',
                targetType: 'staff_secondment',
                targetId: $record->id,
                metadata: [
                    'mode' => 'shortened',
                    'staff_id' => $record->staffId,
                    'source_facility_id' => $record->sourceFacilityId,
                    'target_facility_id' => $record->targetFacilityId,
                    'previous_end_date' => $record->endDate,
                    'new_end_date' => $shortenTo,
                ],
            );

            return $updated;
        }

        $this->secondmentRepository->cancel($record->id, $command->actor->getActorUserId(), $now);
        $cancelled = $record->withCancelled($command->actor->getActorUserId()->toString(), $now);

        $this->auditRecorder->recordAuditEvent(
            actor: $command->actor,
            action: 'staff.secondment_cancelled',
            targetType: 'staff_secondment',
            targetId: $record->id,
            metadata: [
                'mode' => 'cancelled',
                'staff_id' => $record->staffId,
                'source_facility_id' => $record->sourceFacilityId,
                'target_facility_id' => $record->targetFacilityId,
                'start_date' => $record->startDate,
                'end_date' => $record->endDate,
            ],
        );

        return $cancelled;
    }
}
