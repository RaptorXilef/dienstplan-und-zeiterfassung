<?php

declare(strict_types=1);

namespace App\Contracts\Facility;

interface TerminologyCatalogInterface
{
    /**
     * @return list<TerminologyPresetSummary>
     */
    public function listPresets(): array;

    public function findPresetByCode(string $code): ?TerminologyPresetSummary;

    /**
     * @return array{1: list<TerminologyTermSummary>, 2: list<TerminologyTermSummary>, 3: list<TerminologyTermSummary>}
     */
    public function listTermsByLevel(): array;
}
