<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Contracts\Facility\TerminologyCatalogInterface;
use App\Contracts\Facility\TerminologyPresetSummary;
use App\Contracts\Facility\TerminologyTermSummary;
use App\Facility\Application\Port\TerminologyPresetRepositoryInterface;
use App\Facility\Application\Port\TerminologyTermRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\TerminologyPresetEntity;
use App\Facility\Infrastructure\Persistence\Entity\TerminologyTermEntity;

final readonly class DoctrineTerminologyCatalog implements TerminologyCatalogInterface
{
    public function __construct(
        private TerminologyPresetRepositoryInterface $presetRepository,
        private TerminologyTermRepositoryInterface $termRepository,
    ) {
    }

    public function listPresets(): array
    {
        return array_map(
            self::toPresetSummary(...),
            $this->presetRepository->findAllOrdered(),
        );
    }

    public function findPresetById(string $id): ?TerminologyPresetSummary
    {
        $preset = $this->presetRepository->findById($id);

        return $preset !== null ? self::toPresetSummary($preset) : null;
    }

    public function findPresetByCode(string $code): ?TerminologyPresetSummary
    {
        $preset = $this->presetRepository->findByCode($code);

        return $preset !== null ? self::toPresetSummary($preset) : null;
    }

    public function listTermsByLevel(): array
    {
        $grouped = [
            1 => [],
            2 => [],
            3 => [],
        ];

        foreach ($this->termRepository->findAllOrdered() as $term) {
            $level = $term->getLevel();
            if (isset($grouped[$level])) {
                $grouped[$level][] = self::toTermSummary($term);
            }
        }

        return $grouped;
    }

    public function findTermById(string $id): ?TerminologyTermSummary
    {
        $term = $this->termRepository->findById($id);

        return $term !== null ? self::toTermSummary($term) : null;
    }

    private static function toPresetSummary(TerminologyPresetEntity $preset): TerminologyPresetSummary
    {
        return new TerminologyPresetSummary(
            id: $preset->getId(),
            code: $preset->getCode(),
            label: $preset->getLabel(),
            orgSingular: $preset->getOrgSingular(),
            orgPlural: $preset->getOrgPlural(),
            regionSingular: $preset->getRegionSingular(),
            regionPlural: $preset->getRegionPlural(),
            unitSingular: $preset->getUnitSingular(),
            unitPlural: $preset->getUnitPlural(),
            sortOrder: $preset->getSortOrder(),
            isSystemDefault: $preset->isSystemDefault(),
        );
    }

    private static function toTermSummary(TerminologyTermEntity $term): TerminologyTermSummary
    {
        return new TerminologyTermSummary(
            id: $term->getId(),
            level: $term->getLevel(),
            singular: $term->getSingular(),
            plural: $term->getPlural(),
            sortOrder: $term->getSortOrder(),
            isProtected: $term->isProtected(),
        );
    }
}
