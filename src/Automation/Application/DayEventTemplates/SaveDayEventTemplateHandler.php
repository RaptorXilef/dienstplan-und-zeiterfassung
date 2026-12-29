<?php

declare(strict_types=1);

namespace App\Automation\Application\DayEventTemplates;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class SaveDayEventTemplateHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private IdGeneratorInterface $idGenerator,
        private ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public function handle(
        FacilityId $facilityId,
        ?string $id,
        string $code,
        string $name,
        bool $countsInGroupCoverage,
        bool $requiresTargetArea,
        bool $allowEmployeeSelfEntry,
        bool $supportsPrivateNote,
        int $sortOrder = 0,
        bool $isActive = true,
    ): DayEventTemplateRecord {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes($this->idGenerator);
        $existingTemplates = $config->effectiveDayEventTemplates();

        $normalizedCode = $this->normalizeCode($code, $name);
        $trimmedId = $id !== null ? trim($id) : '';
        $recordId = $trimmedId !== '' ? $trimmedId : $this->idGenerator->generateUuidV7();

        $record = new DayEventTemplateRecord(
            id: $recordId,
            code: $normalizedCode,
            name: $name,
            countsInGroupCoverage: $countsInGroupCoverage,
            requiresTargetArea: $requiresTargetArea,
            allowEmployeeSelfEntry: $allowEmployeeSelfEntry,
            supportsPrivateNote: $supportsPrivateNote,
            sortOrder: max(0, $sortOrder),
            isActive: $isActive,
        );

        $updated = [];
        $replaced = false;
        foreach ($existingTemplates as $existing) {
            if ($existing->id === $record->id) {
                $updated[] = $record;
                $replaced = true;
            } else {
                $updated[] = $existing;
            }
        }
        if (!$replaced) {
            $updated[] = $record;
        }

        $updatedConfig = $config->withDayEventTemplates($updated);
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveAutomationConfig($facility->id, $facility->planningYear, $updatedConfig);
        } else {
            $this->workspaceRepository->save($snapshot->withAutomationConfig($updatedConfig));
        }

        return $record;
    }

    public function toggleSelfEntry(FacilityId $facilityId, string $templateId): DayEventTemplateRecord
    {
        return $this->mutateSingleTemplate(
            $facilityId,
            $templateId,
            static fn (DayEventTemplateRecord $existing): DayEventTemplateRecord => new DayEventTemplateRecord(
                id: $existing->id,
                code: $existing->code,
                name: $existing->name,
                countsInGroupCoverage: $existing->countsInGroupCoverage,
                requiresTargetArea: $existing->requiresTargetArea,
                allowEmployeeSelfEntry: !$existing->allowEmployeeSelfEntry,
                supportsPrivateNote: $existing->supportsPrivateNote,
                sortOrder: $existing->sortOrder,
                isActive: $existing->isActive,
            ),
        );
    }

    public function toggleActive(FacilityId $facilityId, string $templateId): DayEventTemplateRecord
    {
        return $this->mutateSingleTemplate(
            $facilityId,
            $templateId,
            static fn (DayEventTemplateRecord $existing): DayEventTemplateRecord => new DayEventTemplateRecord(
                id: $existing->id,
                code: $existing->code,
                name: $existing->name,
                countsInGroupCoverage: $existing->countsInGroupCoverage,
                requiresTargetArea: $existing->requiresTargetArea,
                allowEmployeeSelfEntry: $existing->allowEmployeeSelfEntry,
                supportsPrivateNote: $existing->supportsPrivateNote,
                sortOrder: $existing->sortOrder,
                isActive: !$existing->isActive,
            ),
        );
    }

    /**
     * @param callable(DayEventTemplateRecord): DayEventTemplateRecord $mutator
     */
    private function mutateSingleTemplate(
        FacilityId $facilityId,
        string $templateId,
        callable $mutator,
    ): DayEventTemplateRecord {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException(sprintf('Einrichtung "%s" wurde nicht gefunden.', $facilityId->toString()));
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw WorkspaceNotLoadedException::forFacilityYear($facility->id, $facility->planningYear);
        }

        $config = $snapshot->automationConfig ?? AutomationConfigRecord::withDefaultShiftTypes($this->idGenerator);
        $existingTemplates = $config->effectiveDayEventTemplates();

        $updated = [];
        $target = null;
        foreach ($existingTemplates as $existing) {
            if ($existing->id === $templateId) {
                $target = $mutator($existing);
                $updated[] = $target;
            } else {
                $updated[] = $existing;
            }
        }

        if ($target === null) {
            throw new \InvalidArgumentException('Die ausgewaehlte Tagesereignis-Vorlage wurde nicht gefunden.');
        }

        $updatedConfig = $config->withDayEventTemplates($updated);
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveAutomationConfig($facility->id, $facility->planningYear, $updatedConfig);
        } else {
            $this->workspaceRepository->save($snapshot->withAutomationConfig($updatedConfig));
        }

        return $target;
    }

    private function normalizeCode(string $rawCode, string $fallbackName): string
    {
        $source = trim($rawCode) !== '' ? $rawCode : $fallbackName;
        $lower = strtolower(trim($source));
        $ascii = str_replace(['ä', 'ö', 'ü', 'ß'], ['ae', 'oe', 'ue', 'ss'], $lower);
        $slug = preg_replace('/[^a-z0-9]+/', '_', $ascii) ?? '';
        $slug = trim($slug, '_');

        return $slug !== '' ? substr($slug, 0, 48) : 'custom';
    }
}
