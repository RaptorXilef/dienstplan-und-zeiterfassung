<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Application\ManageQuotaRules;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsDatabaseRequiredException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\Port\AbsenceQuotaRuleRepositoryInterface;
use App\AbsenceRequests\Application\Security\AbsenceRequestsAccessPolicy;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\AbsenceRequests\Infrastructure\Persistence\Entity\AbsenceQuotaRuleEntity;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class ManageAbsenceQuotaRuleHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private AbsenceQuotaRuleRepositoryInterface $quotaRuleRepository,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private AbsenceRequestsAccessPolicy $accessPolicy = new AbsenceRequestsAccessPolicy(),
    ) {
    }

    public function save(SaveQuotaRuleCommand $command): AbsenceQuotaRuleEntity
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canManageRequests($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Verwalten von Abwesenheits-Kontingenten.');
        }

        if ($facility->storageMode !== FacilityStorageMode::Database) {
            throw new AbsenceRequestsDatabaseRequiredException('Kontingent-Regeln erfordern den Datenbank-Modus dieser Einrichtung.');
        }

        $trimmedStart = $command->startDateIso !== null ? trim($command->startDateIso) : '';
        $trimmedEnd = $command->endDateIso !== null ? trim($command->endDateIso) : '';

        $startDate = null;
        $endDate = null;

        try {
            if ($trimmedStart !== '' || $trimmedEnd !== '') {
                if ($trimmedStart === '' || $trimmedEnd === '') {
                    throw new AbsenceRequestsValidationException('Fuer eine Zeitraum-Regel muessen Start- und Enddatum gemeinsam angegeben werden (oder beide leer lassen fuer die Standard-Regel).');
                }
                $startDate = WorkdayRangeExpander::parseIsoDate($trimmedStart, 'Regel-Startdatum');
                $endDate = WorkdayRangeExpander::parseIsoDate($trimmedEnd, 'Regel-Enddatum');
            }

            if ($command->ruleId !== null && trim($command->ruleId) !== '') {
                $rule = $this->quotaRuleRepository->findById(trim($command->ruleId));
                if ($rule === null || !$rule->getFacilityId()->equals($command->facilityId)) {
                    throw new AbsenceRequestsNotFoundException('Kontingent-Regel wurde nicht gefunden.');
                }

                $rule->update(
                    name: $command->name,
                    startDate: $startDate,
                    endDate: $endDate,
                    maxPerArea: $command->maxPerArea,
                    maxPerFacility: $command->maxPerFacility,
                    isActive: $command->isActive,
                );
            } else {
                $rule = new AbsenceQuotaRuleEntity(
                    id: $this->idGenerator->generateUuidV7(),
                    facilityId: $command->facilityId,
                    name: $command->name,
                    startDate: $startDate,
                    endDate: $endDate,
                    maxPerArea: $command->maxPerArea,
                    maxPerFacility: $command->maxPerFacility,
                    isActive: $command->isActive,
                    createdAt: $this->clock->now(),
                );
            }
        } catch (\InvalidArgumentException $exception) {
            throw new AbsenceRequestsValidationException($exception->getMessage(), previous: $exception);
        }

        $this->quotaRuleRepository->save($rule);

        return $rule;
    }

    public function delete(DeleteQuotaRuleCommand $command): void
    {
        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw new AbsenceRequestsNotFoundException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canManageRequests($command->actor, $facility)) {
            throw new AbsenceRequestsAccessDeniedException('Keine Berechtigung zum Loeschen von Abwesenheits-Kontingenten.');
        }

        if ($facility->storageMode !== FacilityStorageMode::Database) {
            throw new AbsenceRequestsDatabaseRequiredException('Kontingent-Regeln erfordern den Datenbank-Modus dieser Einrichtung.');
        }

        $rule = $this->quotaRuleRepository->findById($command->ruleId);
        if ($rule === null || !$rule->getFacilityId()->equals($command->facilityId)) {
            throw new AbsenceRequestsNotFoundException('Kontingent-Regel wurde nicht gefunden.');
        }

        $this->quotaRuleRepository->delete($rule);
    }
}
