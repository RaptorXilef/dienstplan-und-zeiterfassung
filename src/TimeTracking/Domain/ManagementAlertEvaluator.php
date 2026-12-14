<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class ManagementAlertEvaluator
{
    private const int MAX_RECENT_ENTRIES = 5;

    /**
     * Evaluates rolling-window management alerts for break warnings and spontaneous overtime volume.
     *
     * @param list<ManagementAlertRecordInput> $records
     *
     * @return list<ManagementTimeTrackingAlert>
     */
    public function evaluate(
        array $records,
        \DateTimeImmutable $referenceDate,
        int $alertWindowDays,
        int $breakWarningAlertThresholdCount,
        int $spontaneousOvertimeAlertThresholdMinutes,
    ): array {
        $safeWindowDays = max(1, $alertWindowDays);
        $safeBreakThreshold = max(1, $breakWarningAlertThresholdCount);
        $safeOvertimeThreshold = max(1, $spontaneousOvertimeAlertThresholdMinutes);

        $windowEnd = $referenceDate->setTime(0, 0, 0);
        $windowStart = $windowEnd->modify(sprintf('-%d days', $safeWindowDays));
        $windowStartIso = $windowStart->format('Y-m-d');
        $windowEndIso = $windowEnd->format('Y-m-d');

        /**
         * @var array<string, array{
         *     staffId: string,
         *     staffDisplayName: string,
         *     areaName: ?string,
         *     breakWarningCount: int,
         *     breakWarningEntries: list<array{dateIso: string, dateLabel: string, minutes: int, reason: ?string}>,
         *     spontaneousMinutesTotal: int,
         *     spontaneousEntries: list<array{dateIso: string, dateLabel: string, minutes: int, reason: ?string}>
         * }> $byStaff
         */
        $byStaff = [];

        foreach ($records as $record) {
            if ($record->workDateIso < $windowStartIso || $record->workDateIso > $windowEndIso) {
                continue;
            }

            if (!isset($byStaff[$record->staffId])) {
                $byStaff[$record->staffId] = [
                    'staffId' => $record->staffId,
                    'staffDisplayName' => $record->staffDisplayName,
                    'areaName' => $record->areaName,
                    'breakWarningCount' => 0,
                    'breakWarningEntries' => [],
                    'spontaneousMinutesTotal' => 0,
                    'spontaneousEntries' => [],
                ];
            }

            $dateLabel = $this->formatDateLabel($record->workDateIso);

            if ($record->statutoryBreakWarningTriggered) {
                ++$byStaff[$record->staffId]['breakWarningCount'];
                $byStaff[$record->staffId]['breakWarningEntries'][] = [
                    'dateIso' => $record->workDateIso,
                    'dateLabel' => $dateLabel,
                    'minutes' => max(0, $record->spontaneousOvertimeMinutes),
                    'reason' => $record->spontaneousOvertimeReason,
                ];
            }

            if ($record->spontaneousOvertimeMinutes > 0) {
                $byStaff[$record->staffId]['spontaneousMinutesTotal'] += $record->spontaneousOvertimeMinutes;
                $byStaff[$record->staffId]['spontaneousEntries'][] = [
                    'dateIso' => $record->workDateIso,
                    'dateLabel' => $dateLabel,
                    'minutes' => $record->spontaneousOvertimeMinutes,
                    'reason' => $record->spontaneousOvertimeReason,
                ];
            }
        }

        /** @var list<ManagementTimeTrackingAlert> $alerts */
        $alerts = [];

        foreach ($byStaff as $bucket) {
            if ($bucket['breakWarningCount'] >= $safeBreakThreshold) {
                $entries = $bucket['breakWarningEntries'];
                usort($entries, static fn (array $a, array $b): int => strcmp($b['dateIso'], $a['dateIso']));

                $alerts[] = new ManagementTimeTrackingAlert(
                    staffId: $bucket['staffId'],
                    staffDisplayName: $bucket['staffDisplayName'],
                    areaName: $bucket['areaName'],
                    type: ManagementAlertType::BreakWarningFrequency,
                    observedValue: $bucket['breakWarningCount'],
                    thresholdValue: $safeBreakThreshold,
                    windowDays: $safeWindowDays,
                    recentEntries: array_slice($entries, 0, self::MAX_RECENT_ENTRIES),
                    summaryMessage: sprintf(
                        '%d Pausen-Hinweise in den letzten %d Tagen (Schwelle: ab %d).',
                        $bucket['breakWarningCount'],
                        $safeWindowDays,
                        $safeBreakThreshold,
                    ),
                );
            }

            if ($bucket['spontaneousMinutesTotal'] >= $safeOvertimeThreshold) {
                $entries = $bucket['spontaneousEntries'];
                usort($entries, static fn (array $a, array $b): int => strcmp($b['dateIso'], $a['dateIso']));

                $alerts[] = new ManagementTimeTrackingAlert(
                    staffId: $bucket['staffId'],
                    staffDisplayName: $bucket['staffDisplayName'],
                    areaName: $bucket['areaName'],
                    type: ManagementAlertType::SpontaneousOvertimeVolume,
                    observedValue: $bucket['spontaneousMinutesTotal'],
                    thresholdValue: $safeOvertimeThreshold,
                    windowDays: $safeWindowDays,
                    recentEntries: array_slice($entries, 0, self::MAX_RECENT_ENTRIES),
                    summaryMessage: sprintf(
                        '%d Minuten spontane Mehrzeit in den letzten %d Tagen (Schwelle: ab %d Min.).',
                        $bucket['spontaneousMinutesTotal'],
                        $safeWindowDays,
                        $safeOvertimeThreshold,
                    ),
                );
            }
        }

        usort(
            $alerts,
            static fn (ManagementTimeTrackingAlert $left, ManagementTimeTrackingAlert $right): int => [
                $left->type === ManagementAlertType::BreakWarningFrequency ? 0 : 1,
                -$left->observedValue,
                $left->staffDisplayName,
            ] <=> [
                $right->type === ManagementAlertType::BreakWarningFrequency ? 0 : 1,
                -$right->observedValue,
                $right->staffDisplayName,
            ],
        );

        return $alerts;
    }

    private function formatDateLabel(string $dateIso): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateIso);

        return $parsed !== false ? $parsed->format('d.m.Y') : $dateIso;
    }
}
