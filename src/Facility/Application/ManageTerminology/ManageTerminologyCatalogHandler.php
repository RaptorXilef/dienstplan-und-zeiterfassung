<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageTerminology;

use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Facility\Application\Port\TerminologyPresetRepositoryInterface;
use App\Facility\Application\Port\TerminologyTermRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\TerminologyPresetEntity;
use App\Facility\Infrastructure\Persistence\Entity\TerminologyTermEntity;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class ManageTerminologyCatalogHandler
{
    public function __construct(
        private TerminologyPresetRepositoryInterface $presetRepository,
        private TerminologyTermRepositoryInterface $termRepository,
        private IdGeneratorInterface $idGenerator,
        private SecurityAuditRecorderInterface $auditRecorder,
    ) {
    }

    public function createPreset(
        string $label,
        ?string $rawCode,
        string $orgSingular,
        string $orgPlural,
        string $regionSingular,
        string $regionPlural,
        string $unitSingular,
        string $unitPlural,
        int $sortOrder,
        AuthenticatedActorInterface $actor,
    ): TerminologyPresetEntity {
        $normalizedLabel = TerminologyPresetEntity::normalizeLabel($label);
        $code = $rawCode !== null && trim($rawCode) !== ''
            ? TerminologyPresetEntity::normalizeCode($rawCode)
            : TerminologyPresetEntity::generateCodeFromLabel($normalizedLabel);

        if ($this->presetRepository->findByCode($code) !== null) {
            throw new \InvalidArgumentException(sprintf('Eine Vorlage mit dem Code "%s" existiert bereits.', $code));
        }

        $preset = new TerminologyPresetEntity(
            id: $this->idGenerator->generateUuidV7(),
            code: $code,
            label: $normalizedLabel,
            orgSingular: $orgSingular,
            orgPlural: $orgPlural,
            regionSingular: $regionSingular,
            regionPlural: $regionPlural,
            unitSingular: $unitSingular,
            unitPlural: $unitPlural,
            sortOrder: $sortOrder,
            isSystemDefault: false,
        );

        $this->presetRepository->save($preset);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'terminology.preset_created',
            targetType: 'terminology_preset',
            targetId: $preset->getId(),
            metadata: [
                'code' => $preset->getCode(),
                'label' => $preset->getLabel(),
                'org' => $preset->getOrgSingular().'/'.$preset->getOrgPlural(),
                'region' => $preset->getRegionSingular().'/'.$preset->getRegionPlural(),
                'unit' => $preset->getUnitSingular().'/'.$preset->getUnitPlural(),
            ],
        );

        return $preset;
    }

    public function updatePreset(
        string $id,
        string $label,
        string $orgSingular,
        string $orgPlural,
        string $regionSingular,
        string $regionPlural,
        string $unitSingular,
        string $unitPlural,
        int $sortOrder,
        AuthenticatedActorInterface $actor,
    ): TerminologyPresetEntity {
        $preset = $this->presetRepository->findById($id);
        if ($preset === null) {
            throw TerminologyItemNotFoundException::preset($id);
        }

        $preset->updateDetails(
            label: $label,
            orgSingular: $orgSingular,
            orgPlural: $orgPlural,
            regionSingular: $regionSingular,
            regionPlural: $regionPlural,
            unitSingular: $unitSingular,
            unitPlural: $unitPlural,
            sortOrder: $sortOrder,
        );

        $this->presetRepository->save($preset);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'terminology.preset_updated',
            targetType: 'terminology_preset',
            targetId: $preset->getId(),
            metadata: [
                'code' => $preset->getCode(),
                'label' => $preset->getLabel(),
                'org' => $preset->getOrgSingular().'/'.$preset->getOrgPlural(),
                'region' => $preset->getRegionSingular().'/'.$preset->getRegionPlural(),
                'unit' => $preset->getUnitSingular().'/'.$preset->getUnitPlural(),
            ],
        );

        return $preset;
    }

    public function deletePreset(string $id, AuthenticatedActorInterface $actor): TerminologyPresetEntity
    {
        $preset = $this->presetRepository->findById($id);
        if ($preset === null) {
            throw TerminologyItemNotFoundException::preset($id);
        }

        if ($preset->isSystemDefault()) {
            throw new \DomainException('Die System-Standardvorlage ist geschuetzt und kann nicht geloescht werden.');
        }

        $this->presetRepository->delete($preset);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'terminology.preset_deleted',
            targetType: 'terminology_preset',
            targetId: $preset->getId(),
            metadata: [
                'code' => $preset->getCode(),
                'label' => $preset->getLabel(),
            ],
        );

        return $preset;
    }

    public function createTerm(
        int $level,
        string $singular,
        string $plural,
        int $sortOrder,
        AuthenticatedActorInterface $actor,
    ): TerminologyTermEntity {
        $validatedLevel = TerminologyTermEntity::validateLevel($level);
        $term = new TerminologyTermEntity(
            id: $this->idGenerator->generateUuidV7(),
            level: $validatedLevel,
            singular: $singular,
            plural: $plural,
            sortOrder: $sortOrder,
            isProtected: false,
        );

        if ($this->termRepository->findByLevelAndSingular($validatedLevel, $term->getSingular()) !== null) {
            throw new \InvalidArgumentException(sprintf('Der Begriff "%s" existiert in Ebene %d bereits.', $term->getSingular(), $validatedLevel));
        }

        $this->termRepository->save($term);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'terminology.term_created',
            targetType: 'terminology_term',
            targetId: $term->getId(),
            metadata: [
                'level' => $term->getLevel(),
                'singular' => $term->getSingular(),
                'plural' => $term->getPlural(),
            ],
        );

        return $term;
    }

    public function updateTerm(
        string $id,
        string $singular,
        string $plural,
        int $sortOrder,
        AuthenticatedActorInterface $actor,
    ): TerminologyTermEntity {
        $term = $this->termRepository->findById($id);
        if ($term === null) {
            throw TerminologyItemNotFoundException::term($id);
        }

        $existing = $this->termRepository->findByLevelAndSingular($term->getLevel(), trim($singular));
        if ($existing !== null && $existing->getId() !== $term->getId()) {
            throw new \InvalidArgumentException(sprintf('Der Begriff "%s" existiert in Ebene %d bereits.', trim($singular), $term->getLevel()));
        }

        $term->updateDetails(
            singular: $singular,
            plural: $plural,
            sortOrder: $sortOrder,
        );

        $this->termRepository->save($term);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'terminology.term_updated',
            targetType: 'terminology_term',
            targetId: $term->getId(),
            metadata: [
                'level' => $term->getLevel(),
                'singular' => $term->getSingular(),
                'plural' => $term->getPlural(),
            ],
        );

        return $term;
    }

    public function deleteTerm(string $id, AuthenticatedActorInterface $actor): TerminologyTermEntity
    {
        $term = $this->termRepository->findById($id);
        if ($term === null) {
            throw TerminologyItemNotFoundException::term($id);
        }

        if ($term->isProtected()) {
            throw new \DomainException('Dieser geschuetzte Standard-Begriff kann nicht geloescht werden.');
        }

        $this->termRepository->delete($term);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'terminology.term_deleted',
            targetType: 'terminology_term',
            targetId: $term->getId(),
            metadata: [
                'level' => $term->getLevel(),
                'singular' => $term->getSingular(),
                'plural' => $term->getPlural(),
            ],
        );

        return $term;
    }
}
