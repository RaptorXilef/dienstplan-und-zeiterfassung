<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Application\View;

use App\Contracts\Automation\WeekCoverageReport;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilitySummary;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use App\ShiftPlanning\Domain\WeekPublicationStatus;

/**
 * @phpstan-import-type KeywordColorGroup from FacilitySummary
 */
final readonly class WeekScheduleView
{
    /**
     * @param list<array{dayOfWeek: int, shortLabel: string, dateLabel: string, dateIso: string, isWeekend: bool}>               $weekdays
     * @param array<int, string>                                                                                                 $availableDetailLevels
     * @param list<array{id: string, name: string}>                                                                              $areas
     * @param list<KeywordColorGroup>                                                                                            $keywordColorGroups
     * @param list<string>                                                                                                       $suggestedNotes
     * @param array<int, string>                                                                                                 $facilityDayNotices
     * @param list<EmployeeWeekView>                                                                                             $rows
     * @param list<array<string, mixed>>                                                                                         $dayEventTemplates
     * @param list<int>                                                                                                          $availableYears
     * @param list<int>                                                                                                          $changedNoticeDays
     * @param list<ScheduleCodeBadgeView>                                                                                        $usedCodeBadges
     * @param list<array{code: string, fullName: string, label: string, effectSummary: string, cssSlug: string, origin: string}> $suggestedCodeOptions
     */
    public function __construct(
        public string $facilityId,
        public string $facilityName,
        public FacilityStorageMode $storageMode,
        public int $planningYear,
        public int $year,
        public int $weekNumber,
        public int $weeksInYear,
        public int $previousYear,
        public int $previousWeek,
        public int $nextYear,
        public int $nextWeek,
        public string $weekRangeLabel,
        public array $weekdays,
        public bool $workspaceLoaded,
        public bool $isDirty,
        public int $detailLevel,
        public int $maxDetailLevel,
        public array $availableDetailLevels,
        public ?string $selectedAreaId,
        public array $areas,
        public array $keywordColorGroups,
        public array $suggestedNotes,
        public array $facilityDayNotices,
        public bool $canEditAny,
        public bool $canEditFacilityNotices,
        public bool $canEditOvertimeCorrections,
        public bool $hasSensitiveAccess,
        public array $rows,
        public ?WeekCoverageReport $coverageReport = null,
        public array $dayEventTemplates = [],
        public array $availableYears = [],
        public string $activePeriodLabel = '',
        public string $cutoffDateLabel = '31.12.',
        public bool $hasWeekendEntries = false,
        public bool $showWeekend = false,
        public SchedulePublishEmailScope $schedulePublishEmailScope = SchedulePublishEmailScope::OwnOnly,
        public WeekPublicationStatus $publicationStatus = WeekPublicationStatus::Empty,
        public ?string $publishedAtFormatted = null,
        public array $changedNoticeDays = [],
        public int $unpublishedCellCount = 0,
        public bool $isWeekPublishedForViewer = true,
        public array $usedCodeBadges = [],
        public array $suggestedCodeOptions = [],
        public string $codeStyleVersion = '',
    ) {
    }

    public function hasAnyOwnRow(): bool
    {
        foreach ($this->rows as $row) {
            if ($row->isOwnRow) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $notices = [];
        for ($day = 1; $day <= 7; ++$day) {
            $notices[(string) $day] = $this->facilityDayNotices[$day] ?? '';
        }

        return [
            'facilityId' => $this->facilityId,
            'facilityName' => $this->facilityName,
            'storageMode' => $this->storageMode->value,
            'planningYear' => $this->planningYear,
            'year' => $this->year,
            'weekNumber' => $this->weekNumber,
            'weeksInYear' => $this->weeksInYear,
            'weekRangeLabel' => $this->weekRangeLabel,
            'workspaceLoaded' => $this->workspaceLoaded,
            'isDirty' => $this->isDirty,
            'detailLevel' => $this->detailLevel,
            'maxDetailLevel' => $this->maxDetailLevel,
            'selectedAreaId' => $this->selectedAreaId,
            'canEditAny' => $this->canEditAny,
            'canEditFacilityNotices' => $this->canEditFacilityNotices,
            'canEditOvertimeCorrections' => $this->canEditOvertimeCorrections,
            'hasSensitiveAccess' => $this->hasSensitiveAccess,
            'facilityDayNotices' => $notices,
            'keywordColorGroups' => $this->keywordColorGroups,
            'rows' => array_map(
                static fn (EmployeeWeekView $row): array => $row->toArray(),
                $this->rows,
            ),
            'coverageReport' => $this->coverageReport?->toArray(),
            'dayEventTemplates' => $this->dayEventTemplates,
            'availableYears' => $this->availableYears,
            'activePeriodLabel' => $this->activePeriodLabel,
            'cutoffDateLabel' => $this->cutoffDateLabel,
            'hasWeekendEntries' => $this->hasWeekendEntries,
            'showWeekend' => $this->showWeekend,
            'schedulePublishEmailScope' => $this->schedulePublishEmailScope->value,
            'publicationStatus' => $this->publicationStatus->value,
            'publicationStatusLabel' => $this->publicationStatus->label(),
            'publicationStatusShortLabel' => $this->publicationStatus->shortBadgeLabel(),
            'publishedAtFormatted' => $this->publishedAtFormatted,
            'changedNoticeDays' => $this->changedNoticeDays,
            'unpublishedCellCount' => $this->unpublishedCellCount,
            'isWeekPublishedForViewer' => $this->isWeekPublishedForViewer,
            'usedCodeBadges' => array_map(
                static fn (ScheduleCodeBadgeView $badge): array => $badge->toArray(),
                $this->usedCodeBadges,
            ),
            'suggestedCodeOptions' => $this->suggestedCodeOptions,
            'codeStyleVersion' => $this->codeStyleVersion,
        ];
    }
}
