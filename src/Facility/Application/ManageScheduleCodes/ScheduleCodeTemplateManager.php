<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageScheduleCodes;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Facility\Application\Port\ScheduleCodeTemplateRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\ScheduleCodeTemplateEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeOrigin;

final readonly class ScheduleCodeTemplateManager
{
    public function __construct(
        private ScheduleCodeTemplateRepositoryInterface $repository,
        private IdGeneratorInterface $idGenerator,
        private ?ClockInterface $clock = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
        private ?FacilityDirectoryInterface $facilityDirectory = null,
    ) {
    }

    public function createForCarrier(CarrierId $carrierId, ScheduleCodeInput $input): ScheduleCodeTemplateEntity
    {
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $id = $this->idGenerator->generateUuidV7();
        $candidate = $this->validateCandidate($id, $input, ScheduleCodeOrigin::Carrier);

        $existingCarrierTemplates = $this->repository->findByCarrierId($carrierId);
        $this->assertNoScopeCollision(
            candidate: $candidate,
            existingTemplates: $existingCarrierTemplates,
            excludeTemplateId: null,
            message: 'Dieses Kuerzel oder einer der Aliase existiert bereits bei diesem Traeger.',
        );

        $entity = new ScheduleCodeTemplateEntity(
            id: $id,
            carrierId: $carrierId,
            facilityId: null,
            code: $candidate->code,
            fullName: $candidate->fullName,
            effect: $candidate->effect,
            counter: $candidate->counter,
            counterDelta: $candidate->counterDelta,
            absenceFraction: $candidate->absenceFraction,
            isSensitive: $candidate->isSensitive,
            textColorHex: $candidate->textColorHex,
            badgeBackgroundHex: $candidate->badgeBackgroundHex,
            aliases: $candidate->aliases,
            sortOrder: $candidate->sortOrder,
            isActive: $candidate->isActive,
            now: $now,
            requestableOnAbsenceHub: $candidate->requestableOnAbsenceHub,
            showInAnnualSummary: $candidate->showInAnnualSummary,
        );

        $this->repository->save($entity);

        return $entity;
    }

    public function updateForCarrier(
        CarrierId $carrierId,
        string $templateId,
        ScheduleCodeInput $input,
    ): ScheduleCodeTemplateEntity {
        $entity = $this->requireCarrierOwnedTemplate($carrierId, $templateId);
        $candidate = $this->validateCandidate($entity->getId(), $input, ScheduleCodeOrigin::Carrier);

        $existingCarrierTemplates = $this->repository->findByCarrierId($carrierId);
        $this->assertNoScopeCollision(
            candidate: $candidate,
            existingTemplates: $existingCarrierTemplates,
            excludeTemplateId: $entity->getId(),
            message: 'Dieses Kuerzel oder einer der Aliase existiert bereits bei diesem Traeger.',
        );

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $entity->update(
            code: $candidate->code,
            fullName: $candidate->fullName,
            effect: $candidate->effect,
            counter: $candidate->counter,
            counterDelta: $candidate->counterDelta,
            absenceFraction: $candidate->absenceFraction,
            isSensitive: $candidate->isSensitive,
            textColorHex: $candidate->textColorHex,
            badgeBackgroundHex: $candidate->badgeBackgroundHex,
            aliases: $candidate->aliases,
            sortOrder: $candidate->sortOrder,
            isActive: $candidate->isActive,
            now: $now,
            requestableOnAbsenceHub: $candidate->requestableOnAbsenceHub,
            showInAnnualSummary: $candidate->showInAnnualSummary,
        );

        $this->repository->save($entity);
        $this->notifyCarrierFacilities($carrierId, 'facility.carrier_schedule_code_updated', $entity->getCode());

        return $entity;
    }

    public function toggleActiveForCarrier(CarrierId $carrierId, string $templateId): ScheduleCodeTemplateEntity
    {
        $entity = $this->requireCarrierOwnedTemplate($carrierId, $templateId);
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $entity->setActive(!$entity->isActive(), $now);
        $this->repository->save($entity);
        $this->notifyCarrierFacilities($carrierId, 'facility.carrier_schedule_code_toggled', $entity->getCode());

        return $entity;
    }

    public function deleteForCarrier(CarrierId $carrierId, string $templateId): void
    {
        $entity = $this->requireCarrierOwnedTemplate($carrierId, $templateId);
        $code = $entity->getCode();
        $this->repository->remove($entity);
        $this->notifyCarrierFacilities($carrierId, 'facility.carrier_schedule_code_deleted', $code);
    }

    public function createForFacility(
        FacilityId $facilityId,
        ?CarrierId $carrierId,
        ScheduleCodeInput $input,
    ): ScheduleCodeTemplateEntity {
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $id = $this->idGenerator->generateUuidV7();
        $candidate = $this->validateCandidate($id, $input, ScheduleCodeOrigin::Facility);

        if ($carrierId !== null) {
            $this->assertNoScopeCollision(
                candidate: $candidate,
                existingTemplates: $this->repository->findByCarrierId($carrierId),
                excludeTemplateId: null,
                message: 'Dieses Kuerzel ist bereits durch den Traeger vorgegeben.',
            );
        }

        $this->assertNoScopeCollision(
            candidate: $candidate,
            existingTemplates: $this->repository->findByFacilityId($facilityId),
            excludeTemplateId: null,
            message: 'Dieses Kuerzel oder einer der Aliase existiert bereits in dieser Einrichtung.',
        );

        $entity = new ScheduleCodeTemplateEntity(
            id: $id,
            carrierId: null,
            facilityId: $facilityId,
            code: $candidate->code,
            fullName: $candidate->fullName,
            effect: $candidate->effect,
            counter: $candidate->counter,
            counterDelta: $candidate->counterDelta,
            absenceFraction: $candidate->absenceFraction,
            isSensitive: $candidate->isSensitive,
            textColorHex: $candidate->textColorHex,
            badgeBackgroundHex: $candidate->badgeBackgroundHex,
            aliases: $candidate->aliases,
            sortOrder: $candidate->sortOrder,
            isActive: $candidate->isActive,
            now: $now,
            requestableOnAbsenceHub: $candidate->requestableOnAbsenceHub,
            showInAnnualSummary: $candidate->showInAnnualSummary,
        );

        $this->repository->save($entity);

        return $entity;
    }

    public function updateForFacility(
        FacilityId $facilityId,
        ?CarrierId $carrierId,
        string $templateId,
        ScheduleCodeInput $input,
    ): ScheduleCodeTemplateEntity {
        $entity = $this->requireFacilityOwnedTemplate($facilityId, $templateId);
        $candidate = $this->validateCandidate($entity->getId(), $input, ScheduleCodeOrigin::Facility);

        if ($carrierId !== null) {
            $this->assertNoScopeCollision(
                candidate: $candidate,
                existingTemplates: $this->repository->findByCarrierId($carrierId),
                excludeTemplateId: null,
                message: 'Dieses Kuerzel ist bereits durch den Traeger vorgegeben.',
            );
        }

        $this->assertNoScopeCollision(
            candidate: $candidate,
            existingTemplates: $this->repository->findByFacilityId($facilityId),
            excludeTemplateId: $entity->getId(),
            message: 'Dieses Kuerzel oder einer der Aliase existiert bereits in dieser Einrichtung.',
        );

        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $entity->update(
            code: $candidate->code,
            fullName: $candidate->fullName,
            effect: $candidate->effect,
            counter: $candidate->counter,
            counterDelta: $candidate->counterDelta,
            absenceFraction: $candidate->absenceFraction,
            isSensitive: $candidate->isSensitive,
            textColorHex: $candidate->textColorHex,
            badgeBackgroundHex: $candidate->badgeBackgroundHex,
            aliases: $candidate->aliases,
            sortOrder: $candidate->sortOrder,
            isActive: $candidate->isActive,
            now: $now,
            requestableOnAbsenceHub: $candidate->requestableOnAbsenceHub,
            showInAnnualSummary: $candidate->showInAnnualSummary,
        );

        $this->repository->save($entity);
        $this->signatureChangeNotifier?->notifyFacilitySignedMonthsChanged(
            facilityId: $facilityId,
            source: 'facility.schedule_code_updated',
            metadata: ['code' => $entity->getCode()],
        );

        return $entity;
    }

    public function toggleActiveForFacility(FacilityId $facilityId, string $templateId): ScheduleCodeTemplateEntity
    {
        $entity = $this->requireFacilityOwnedTemplate($facilityId, $templateId);
        $now = $this->clock?->now() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $entity->setActive(!$entity->isActive(), $now);
        $this->repository->save($entity);
        $this->signatureChangeNotifier?->notifyFacilitySignedMonthsChanged(
            facilityId: $facilityId,
            source: 'facility.schedule_code_toggled',
            metadata: ['code' => $entity->getCode()],
        );

        return $entity;
    }

    public function deleteForFacility(FacilityId $facilityId, string $templateId): void
    {
        $entity = $this->requireFacilityOwnedTemplate($facilityId, $templateId);
        $code = $entity->getCode();
        $this->repository->remove($entity);
        $this->signatureChangeNotifier?->notifyFacilitySignedMonthsChanged(
            facilityId: $facilityId,
            source: 'facility.schedule_code_deleted',
            metadata: ['code' => $code],
        );
    }

    private function notifyCarrierFacilities(CarrierId $carrierId, string $source, string $code): void
    {
        if ($this->signatureChangeNotifier === null || $this->facilityDirectory === null) {
            return;
        }

        foreach ($this->facilityDirectory->findSummariesByCarrierId($carrierId) as $facilitySummary) {
            $this->signatureChangeNotifier->notifyFacilitySignedMonthsChanged(
                facilityId: $facilitySummary->id,
                source: $source,
                metadata: ['code' => $code],
            );
        }
    }

    private function requireCarrierOwnedTemplate(CarrierId $carrierId, string $templateId): ScheduleCodeTemplateEntity
    {
        $entity = $this->repository->findById($templateId);
        if ($entity === null || $entity->getCarrierIdString() !== $carrierId->toString()) {
            throw new ScheduleCodeTemplateForbiddenException('Diese Code-Vorlage gehoert nicht zu diesem Traeger.');
        }

        return $entity;
    }

    private function requireFacilityOwnedTemplate(FacilityId $facilityId, string $templateId): ScheduleCodeTemplateEntity
    {
        $entity = $this->repository->findById($templateId);
        if ($entity === null) {
            throw new ScheduleCodeTemplateForbiddenException('Code-Vorlage wurde nicht gefunden oder darf von dieser Einrichtung nicht geaendert werden.');
        }

        if ($entity->isCarrierOwned()) {
            throw new ScheduleCodeTemplateForbiddenException('Vom Traeger vorgegebene Codes duerfen von einer Einrichtung nicht geaendert oder geloescht werden.');
        }

        if ($entity->getFacilityIdString() !== $facilityId->toString()) {
            throw new ScheduleCodeTemplateForbiddenException('Diese Code-Vorlage gehoert nicht zu dieser Einrichtung.');
        }

        return $entity;
    }

    private function validateCandidate(
        string $id,
        ScheduleCodeInput $input,
        ScheduleCodeOrigin $origin,
    ): ScheduleCodeDefinition {
        return new ScheduleCodeDefinition(
            id: $id,
            code: $input->code,
            fullName: $input->fullName,
            effect: $input->effect,
            counter: $input->counter,
            counterDelta: $input->counterDelta,
            absenceFraction: $input->absenceFraction,
            isSensitive: $input->isSensitive,
            textColorHex: $input->textColorHex,
            badgeBackgroundHex: $input->badgeBackgroundHex,
            origin: $origin,
            sortOrder: $input->sortOrder,
            isActive: $input->isActive,
            aliases: $input->aliases,
            requestableOnAbsenceHub: $input->requestableOnAbsenceHub,
            showInAnnualSummary: $input->showInAnnualSummary,
        );
    }

    /**
     * @param list<ScheduleCodeTemplateEntity> $existingTemplates
     */
    private function assertNoScopeCollision(
        ScheduleCodeDefinition $candidate,
        array $existingTemplates,
        ?string $excludeTemplateId,
        string $message,
    ): void {
        $candidateTokens = [];
        foreach ($candidate->allNormalizedTokens() as $token) {
            $candidateTokens[$token] = true;
        }

        foreach ($existingTemplates as $existing) {
            if ($excludeTemplateId !== null && $existing->getId() === $excludeTemplateId) {
                continue;
            }

            foreach ($existing->toDefinition()->allNormalizedTokens() as $existingToken) {
                if (isset($candidateTokens[$existingToken])) {
                    throw new \InvalidArgumentException($message);
                }
            }
        }
    }
}
