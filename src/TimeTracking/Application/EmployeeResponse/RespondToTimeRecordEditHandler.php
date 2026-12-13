<?php

declare(strict_types=1);

namespace App\TimeTracking\Application\EmployeeResponse;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\SharedKernel\Domain\ClockInterface;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeRecordRevisionRepositoryInterface;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingDisabledException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\TimeEntryConfirmationStatus;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordEntity;
use App\TimeTracking\Infrastructure\Persistence\Entity\TimeRecordRevisionEntity;

final readonly class RespondToTimeRecordEditHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private TimeRecordRepositoryInterface $timeRecordRepository,
        private TimeRecordRevisionRepositoryInterface $revisionRepository,
        private ClockInterface $clock,
        private TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
    ) {
    }

    public function handle(RespondToTimeRecordEditCommand $command): TimeRecordEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new TimeTrackingNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->isWithinTenantScope($command->actor, $facility)) {
            throw new TimeTrackingAccessDeniedException('Kein Zugriff auf diese Einrichtung.');
        }

        if (!$facility->timeTrackingEnabled || $facility->storageMode !== FacilityStorageMode::Database) {
            throw new TimeTrackingDisabledException('Die Live-Stempeluhr ist fuer diese Einrichtung derzeit nicht aktiviert.');
        }

        $record = $this->timeRecordRepository->findById($command->recordId);
        if ($record === null || !$record->getFacilityId()->equals($command->facilityId)) {
            throw new TimeTrackingNotFoundException('Zeiteintrag wurde nicht gefunden.');
        }

        // Strict Four-Eyes enforcement: ONLY the affected employee may confirm or dispute their edited time record.
        if (!$this->accessPolicy->canRespondToRecord($command->actor, $facility, $record)) {
            throw new TimeTrackingAccessDeniedException('Nur der betroffene Mitarbeiter selbst darf nachtraegliche Aenderungen bestaetigen oder rueckfragen (Vier-Augen-Prinzip).');
        }

        if (!$record->wasRetroactivelyEdited()) {
            throw new \InvalidArgumentException('Dieser Zeiteintrag wurde nicht nachtraeglich geaendert und erfordert keine Bestaetigung.');
        }

        if (
            $record->getConfirmationStatus() !== TimeEntryConfirmationStatus::PendingEmployeeConfirmation
            && $record->getConfirmationStatus() !== TimeEntryConfirmationStatus::DisputedByEmployee
        ) {
            throw new \InvalidArgumentException('Fuer diesen Zeiteintrag liegt keine offene Bestaetigungsanfrage vor.');
        }

        $now = $this->clock->now();
        $latestRevision = $this->revisionRepository->findLatestForRecord($record->getId());

        if ($command->decision === RespondToTimeRecordEditCommand::DECISION_CONFIRM) {
            $record->confirmByEmployee($now);
            if ($latestRevision !== null && $latestRevision->getEmployeeDecision() !== TimeRecordRevisionEntity::DECISION_CONFIRMED) {
                $latestRevision->recordEmployeeDecision(
                    TimeRecordRevisionEntity::DECISION_CONFIRMED,
                    null,
                    $now,
                );
                $this->revisionRepository->save($latestRevision);
            }
            $this->timeRecordRepository->save($record);

            return $record;
        }

        if ($command->decision === RespondToTimeRecordEditCommand::DECISION_DISPUTE) {
            $trimmedNote = trim((string) $command->note);
            if (mb_strlen($trimmedNote) < 3) {
                throw new \InvalidArgumentException('Bitte geben Sie bei einer Rueckfrage / einem Einspruch eine kurze Begruendung (mind. 3 Zeichen) an.');
            }

            $record->disputeByEmployee($trimmedNote, $now);
            if ($latestRevision !== null && $latestRevision->getEmployeeDecision() !== TimeRecordRevisionEntity::DECISION_CONFIRMED) {
                $latestRevision->recordEmployeeDecision(
                    TimeRecordRevisionEntity::DECISION_DISPUTED,
                    $trimmedNote,
                    $now,
                );
                $this->revisionRepository->save($latestRevision);
            }
            $this->timeRecordRepository->save($record);

            return $record;
        }

        throw new \InvalidArgumentException('Ungueltige Rueckmeldungsaktion.');
    }
}
