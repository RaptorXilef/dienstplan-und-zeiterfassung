<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\TimeCorrection;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsDatabaseRequiredException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\TimeCorrectionRequestRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\TimeCorrectionRequestEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\TimeOfDay;

final readonly class SubmitTimeCorrectionRequestHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private TimeCorrectionRequestRepositoryInterface $correctionRepository,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
    ) {
    }

    public function handle(SubmitTimeCorrectionRequestCommand $command): TimeCorrectionRequestEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canSubmitOwn($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Stellen eigener Arbeitszeitkorrektur-Antraege.');
        }

        if ($facility->storageMode !== FacilityStorageMode::Database) {
            throw new AbsenceRequestsDatabaseRequiredException('Arbeitszeitkorrektur-Antraege erfordern den Datenbank-Modus.');
        }

        if (!$facility->timeTrackingEnabled) {
            throw new AbsenceRequestsValidationException('Die Live-Stempeluhr ist fuer diese Einrichtung derzeit nicht aktiviert.');
        }

        $linkedStaffId = $command->actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw new AbsenceRequestsAccessDeniedException('Ihrem Benutzerkonto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        try {
            $workDate = WorkdayRangeExpander::parseIsoDate($command->workDateIso, 'Arbeitstag');
            $start = TimeOfDay::fromString(trim($command->proposedStartTime));
            $end = TimeOfDay::fromString(trim($command->proposedEndTime));

            $entity = new TimeCorrectionRequestEntity(
                id: $this->idGenerator->generateUuidV7(),
                facilityId: $command->facilityId,
                staffId: $linkedStaffId,
                requestedByUserId: $command->actor->getActorUserId(),
                workDate: $workDate,
                proposedStartHour: $start->hour,
                proposedStartMinute: $start->minute,
                proposedEndHour: $end->hour,
                proposedEndMinute: $end->minute,
                proposedBreakMinutes: $command->proposedBreakMinutes,
                reason: $command->reason,
                createdAt: $this->clock->now(),
            );
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        $this->correctionRepository->save($entity);

        return $entity;
    }
}
