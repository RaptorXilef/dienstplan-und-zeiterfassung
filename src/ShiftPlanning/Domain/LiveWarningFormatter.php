<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\Contracts\Automation\CoverageStatus;
use App\Contracts\Automation\CoverageWindowIssue;
use App\Contracts\Automation\DayRuleCoverageFinding;
use App\Contracts\Automation\WeekCoverageReport;

/**
 * Formats non-blocking schedule live warnings into a compact, day-grouped,
 * layperson-friendly structure with deduplicated scope & time ranges.
 *
 * @phpstan-type LiveWarningChip array{
 *     id: string,
 *     shortLabel: string,
 *     detailTitle: string,
 *     detailText: string,
 *     plainSummary: string,
 * }
 * @phpstan-type LiveWarningDayGroup array{
 *     dayOfWeek: int,
 *     dayLabel: string,
 *     items: list<LiveWarningChip>,
 * }
 * @phpstan-type LiveEmployeeWarning array{
 *     staffName: string,
 *     message: string,
 *     plainSummary: string,
 * }
 * @phpstan-type LiveWarningsSummary array{
 *     totalCount: int,
 *     dayGroups: list<LiveWarningDayGroup>,
 *     employeeWarnings: list<LiveEmployeeWarning>,
 * }
 */
final readonly class LiveWarningFormatter
{
    /**
     * @var array<int, string>
     */
    private const array DEFAULT_WEEKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    /**
     * @param list<array{staffName: string, message: string}> $employeeValidationWarnings
     * @param array<int, string>                              $weekdayShortLabels
     *
     * @return LiveWarningsSummary
     */
    public function format(
        ?WeekCoverageReport $coverageReport,
        array $employeeValidationWarnings = [],
        array $weekdayShortLabels = self::DEFAULT_WEEKDAY_LABELS,
    ): array {
        /** @var array<int, list<LiveWarningChip>> $itemsByDay */
        $itemsByDay = [];
        $coverageCount = 0;

        if ($coverageReport !== null && $coverageReport->hasActiveRules()) {
            foreach ($coverageReport->findings as $finding) {
                if ($finding->status !== CoverageStatus::Violation) {
                    continue;
                }

                $day = $finding->dayOfWeek;
                $dayLabel = $weekdayShortLabels[$day] ?? sprintf('Tag %d', $day);
                $indexInDay = isset($itemsByDay[$day]) ? count($itemsByDay[$day]) : 0;

                $itemsByDay[$day][] = $this->formatCoverageFinding($finding, $dayLabel, $indexInDay);
                ++$coverageCount;
            }
        }

        ksort($itemsByDay);

        $dayGroups = [];
        foreach ($itemsByDay as $dayOfWeek => $items) {
            $dayGroups[] = [
                'dayOfWeek' => $dayOfWeek,
                'dayLabel' => $weekdayShortLabels[$dayOfWeek] ?? sprintf('Tag %d', $dayOfWeek),
                'items' => $items,
            ];
        }

        $employeeWarnings = [];
        foreach ($employeeValidationWarnings as $entry) {
            $staffName = trim($entry['staffName']);
            $message = trim($entry['message']);
            if ($message === '') {
                continue;
            }
            $plainSummary = $staffName !== '' ? sprintf('%s: %s', $staffName, $message) : $message;
            $employeeWarnings[] = [
                'staffName' => $staffName,
                'message' => $message,
                'plainSummary' => $plainSummary,
            ];
        }

        return [
            'totalCount' => $coverageCount + count($employeeWarnings),
            'dayGroups' => $dayGroups,
            'employeeWarnings' => $employeeWarnings,
        ];
    }

    /**
     * @return LiveWarningChip
     */
    public function formatCoverageFinding(DayRuleCoverageFinding $finding, string $dayLabel, int $indexInDay): array
    {
        $shortRuleName = $this->shortenRuleName($finding->ruleName, $finding->areaName);
        $countSuffix = $this->formatCountSuffix($finding);
        $shortLabel = sprintf('%s %s', $shortRuleName, $countSuffix);
        $detailTitle = sprintf('%s - %s', $dayLabel, $shortRuleName);
        $detailText = $this->formatDetailText($finding);
        $plainSummary = sprintf('%s - %s: %s', $dayLabel, $shortLabel, $detailText);

        return [
            'id' => sprintf('live-warn-d%d-%d', $finding->dayOfWeek, $indexInDay),
            'shortLabel' => $shortLabel,
            'detailTitle' => $detailTitle,
            'detailText' => $detailText,
            'plainSummary' => $plainSummary,
        ];
    }

    public function shortenRuleName(string $ruleName, ?string $areaName): string
    {
        $clean = trim($ruleName);
        if ($clean === '') {
            $clean = 'Besetzung';
        }

        // Remove common technical parenthetical suffixes such as "(Mindestbesetzung)" or "(Gesamthaus)"
        $clean = preg_replace(
            '/\s*\((?:Mindestbesetzung|Sollbesetzung|Idealbesetzung|Pflichtbesetzung|Besetzung|Gesamthaus)\)\s*$/iu',
            '',
            $clean,
        ) ?? $clean;
        $clean = trim($clean);
        if ($clean === '') {
            $clean = trim($ruleName);
        }

        $trimmedArea = $areaName !== null ? trim($areaName) : '';
        if ($trimmedArea !== '' && !str_contains(mb_strtolower($clean, 'UTF-8'), mb_strtolower($trimmedArea, 'UTF-8'))) {
            return sprintf('%s - %s', $clean, $trimmedArea);
        }

        return $clean;
    }

    private function formatCountSuffix(DayRuleCoverageFinding $finding): string
    {
        if ($finding->minObservedStaff < $finding->minStaff) {
            return sprintf('(%d/%d)', $finding->minObservedStaff, $finding->minStaff);
        }

        if ($finding->maxStaff !== null && $finding->maxObservedStaff > $finding->maxStaff) {
            return sprintf('(%d/max. %d)', $finding->maxObservedStaff, $finding->maxStaff);
        }

        if ($finding->minObservedQualifiedAdults < $finding->minQualifiedAdults) {
            return sprintf('(%d/%d Fachkr.)', $finding->minObservedQualifiedAdults, $finding->minQualifiedAdults);
        }

        if ($finding->requireKeyHolder && !$finding->keyHolderCovered) {
            return '(Schluessel fehlt)';
        }

        return sprintf('(%d/%d)', $finding->minObservedStaff, $finding->minStaff);
    }

    private function formatDetailText(DayRuleCoverageFinding $finding): string
    {
        $scope = $finding->scopeLabel();

        $hardIssues = array_values(array_filter(
            $finding->issues,
            static fn (CoverageWindowIssue $issue): bool => $issue->isHardViolation,
        ));
        $relevantIssues = $hardIssues !== [] ? $hardIssues : $finding->issues;

        if ($relevantIssues === []) {
            $sentence = $this->buildPlainGermanSentence(
                minStaff: $finding->minStaff,
                maxStaff: $finding->maxStaff,
                minQualifiedAdults: $finding->minQualifiedAdults,
                requireKeyHolder: $finding->requireKeyHolder,
                observedStaff: $finding->minObservedStaff,
                observedQualifiedAdults: $finding->minObservedQualifiedAdults,
                keyHolderCovered: $finding->keyHolderCovered,
                fallbackReason: '',
            );

            return sprintf('%s, %s: %s', $scope, $finding->timeRangeLabel(), $sentence);
        }

        if (count($relevantIssues) === 1) {
            $issue = $relevantIssues[0];
            $window = sprintf('%s-%s', $issue->startFormatted, $issue->endFormatted);
            $sentence = $this->buildPlainGermanSentence(
                minStaff: $finding->minStaff,
                maxStaff: $finding->maxStaff,
                minQualifiedAdults: $finding->minQualifiedAdults,
                requireKeyHolder: $finding->requireKeyHolder,
                observedStaff: $issue->observedStaff,
                observedQualifiedAdults: $issue->observedQualifiedAdults,
                keyHolderCovered: $issue->keyHolderCovered,
                fallbackReason: $issue->reason,
            );

            return sprintf('%s, %s: %s', $scope, $window, $sentence);
        }

        $segments = [];
        foreach ($relevantIssues as $issue) {
            $window = sprintf('%s-%s', $issue->startFormatted, $issue->endFormatted);
            $sentence = $this->buildPlainGermanSentence(
                minStaff: $finding->minStaff,
                maxStaff: $finding->maxStaff,
                minQualifiedAdults: $finding->minQualifiedAdults,
                requireKeyHolder: $finding->requireKeyHolder,
                observedStaff: $issue->observedStaff,
                observedQualifiedAdults: $issue->observedQualifiedAdults,
                keyHolderCovered: $issue->keyHolderCovered,
                fallbackReason: $issue->reason,
            );
            $segments[] = sprintf('%s: %s', $window, $sentence);
        }

        return sprintf('%s - %s', $scope, implode(' ', $segments));
    }

    private function buildPlainGermanSentence(
        int $minStaff,
        ?int $maxStaff,
        int $minQualifiedAdults,
        bool $requireKeyHolder,
        int $observedStaff,
        int $observedQualifiedAdults,
        bool $keyHolderCovered,
        string $fallbackReason,
    ): string {
        $missingStaff = max(0, $minStaff - $observedStaff);
        $missingQualified = max(0, $minQualifiedAdults - $observedQualifiedAdults);
        $missingKeyHolder = $requireKeyHolder && !$keyHolderCovered;

        $missingParts = [];
        if ($missingStaff === 1) {
            $missingParts[] = '1 Person';
        } elseif ($missingStaff > 1) {
            $missingParts[] = sprintf('%d Personen', $missingStaff);
        }

        if ($missingQualified === 1) {
            $missingParts[] = '1 qual. Fach-/Ergaenzungskraft';
        } elseif ($missingQualified > 1) {
            $missingParts[] = sprintf('%d qual. Fach-/Ergaenzungskraefte', $missingQualified);
        }

        if ($missingKeyHolder) {
            $missingParts[] = '1 Schluesseltraeger';
        }

        $sentences = [];
        if ($missingParts !== []) {
            $isSingular = count($missingParts) === 1
                && (
                    $missingStaff === 1
                    || ($missingStaff === 0 && $missingQualified === 1)
                    || ($missingStaff === 0 && $missingQualified === 0 && $missingKeyHolder)
                );
            $verb = $isSingular ? 'Es fehlt' : 'Es fehlen';
            $sentences[] = sprintf('%s %s.', $verb, $this->joinGermanList($missingParts));
        }

        if ($maxStaff !== null && $observedStaff > $maxStaff) {
            $overMaxStaff = $observedStaff - $maxStaff;
            $overLabel = $overMaxStaff === 1 ? '1 Person' : sprintf('%d Personen', $overMaxStaff);
            $sentences[] = sprintf('Zu viele Personen eingeplant: %s ueber dem Maximum (max. %d).', $overLabel, $maxStaff);
        }

        if ($sentences !== []) {
            return implode(' ', $sentences);
        }

        $trimmedFallback = trim($fallbackReason);
        if ($trimmedFallback !== '') {
            return str_ends_with($trimmedFallback, '.') ? $trimmedFallback : $trimmedFallback.'.';
        }

        return 'Besetzungsregel nicht erfuellt.';
    }

    /**
     * @param non-empty-list<string> $parts
     */
    private function joinGermanList(array $parts): string
    {
        $count = count($parts);
        if ($count === 1) {
            return $parts[0];
        }
        if ($count === 2) {
            return sprintf('%s und %s', $parts[0], $parts[1]);
        }

        $last = array_pop($parts);

        return sprintf('%s und %s', implode(', ', $parts), $last);
    }
}
