<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

final readonly class ManagementAlertEvaluator
{
    private const int MAX_RECENT_ENTRIES = 5;

    public function __construct(
        private RestPeriodEvaluator $restPeriodEvaluator = new RestPeriodEvaluator(),
    ) {
    }

    /**
     * Evaluates rolling-window management alerts for break warnings, spontaneous overtime volume,
     * and Sec. 5 ArbZG / Sec. 13 JArbSchG rest-period violations.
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
         *     spontaneousEntries: list<array{dateIso: string, dateLabel: string, minutes: int, reason: ?string}>,
         *     restRecords: list<ManagementAlertRecordInput>
         * }> $byStaff
         */
        $byStaff = [];

        foreach ($records as $record) {
            $byStaff[$record->staffId] ??= [
                'staffId' => $record->staffId,
                'staffDisplayName' => $record->staffDisplayName,
                'areaName' => $record->areaName,
                'breakWarningCount' => 0,
                'breakWarningEntries' => [],
                'spontaneousMinutesTotal' => 0,
                'spontaneousEntries' => [],
                'restRecords' => [],
            ];

            if ($record->firstStartAt !== null) {
                $byStaff[$record->staffId]['restRecords'][] = $record;
            }

            if ($record->workDateIso < $windowStartIso || $record->workDateIso > $windowEndIso) {
                continue;
            }

            $dateLabel = $this->formatDateLabel($record->workDateIso);

            $effectiveOvertimeMinutes = max(0, $record->spontaneousOvertimeMinutes, $record->earlyStartMinutes);
            $effectiveOvertimeReason = $this->formatOvertimeReason(
                $record->earlyStartReason,
                $record->spontaneousOvertimeReason,
            );

            if ($record->statutoryBreakWarningTriggered) {
                ++$byStaff[$record->staffId]['breakWarningCount'];
                $byStaff[$record->staffId]['breakWarningEntries'][] = [
                    'dateIso' => $record->workDateIso,
                    'dateLabel' => $dateLabel,
                    'minutes' => $effectiveOvertimeMinutes,
                    'reason' => $effectiveOvertimeReason,
                ];
            }

            if ($effectiveOvertimeMinutes > 0) {
                $byStaff[$record->staffId]['spontaneousMinutesTotal'] += $effectiveOvertimeMinutes;
                $byStaff[$record->staffId]['spontaneousEntries'][] = [
                    'dateIso' => $record->workDateIso,
                    'dateLabel' => $dateLabel,
                    'minutes' => $effectiveOvertimeMinutes,
                    'reason' => $effectiveOvertimeReason,
                ];
            }
        }

        /** @var list<ManagementTimeTrackingAlert> $alerts */
        $alerts = [];

        foreach ($byStaff as $bucket) {
            if ($bucket['restRecords'] !== []) {
                $restRecords = $bucket['restRecords'];
                usort(
                    $restRecords,
                    static fn (ManagementAlertRecordInput $a, ManagementAlertRecordInput $b): int => ($a->firstStartAt?->getTimestamp() ?? 0) <=> ($b->firstStartAt?->getTimestamp() ?? 0),
                );

                /** @var list<array{dateIso: string, dateLabel: string, minutes: int, reason: ?string}> $restEntries */
                $restEntries = [];
                $latestEndAt = null;
                $requiredHours = 11;

                foreach ($restRecords as $restRecord) {
                    if ($latestEndAt !== null && $restRecord->firstStartAt !== null) {
                        $violation = $this->restPeriodEvaluator->evaluate(
                            previousEndAt: $latestEndAt,
                            nextStartAt: $restRecord->firstStartAt,
                            isMinor: $restRecord->isMinor,
                            context: RestPeriodEvaluator::CONTEXT_CHECK_IN,
                        );
                        if (
                            $violation !== null
                            && $restRecord->workDateIso >= $windowStartIso
                            && $restRecord->workDateIso <= $windowEndIso
                        ) {
                            $requiredHours = $restRecord->isMinor ? 12 : 11;
                            $restEntries[] = [
                                'dateIso' => $restRecord->workDateIso,
                                'dateLabel' => $this->formatDateLabel($restRecord->workDateIso),
                                'minutes' => $violation->observedRestMinutes,
                                'reason' => $violation->message,
                            ];
                        }
                    }

                    if ($restRecord->lastEndAt !== null) {
                        if ($latestEndAt === null || $restRecord->lastEndAt->getTimestamp() > $latestEndAt->getTimestamp()) {
                            $latestEndAt = $restRecord->lastEndAt;
                        }
                    }
                }

                if ($restEntries !== []) {
                    usort($restEntries, static fn (array $a, array $b): int => strcmp($b['dateIso'], $a['dateIso']));
                    $observedCount = count($restEntries);
                    $latestTriggerDate = $restEntries[0]['dateIso'];

                    $alerts[] = new ManagementTimeTrackingAlert(
                        staffId: $bucket['staffId'],
                        staffDisplayName: $bucket['staffDisplayName'],
                        areaName: $bucket['areaName'],
                        type: ManagementAlertType::RestPeriodViolation,
                        observedValue: $observedCount,
                        thresholdValue: 1,
                        windowDays: $safeWindowDays,
                        recentEntries: array_slice($restEntries, 0, self::MAX_RECENT_ENTRIES),
                        summaryMessage: sprintf(
                            '%d Ruhezeit-Unterschreitung(en) in den letzten %d Tagen (gesetzlich mind. %d Std.).',
                            $observedCount,
                            $safeWindowDays,
                            $requiredHours,
                        ),
                        alertKey: ManagementTimeTrackingAlert::buildKey(
                            ManagementAlertType::RestPeriodViolation,
                            $bucket['staffId'],
                            $latestTriggerDate,
                            $observedCount,
                        ),
                    );
                }
            }

            if ($bucket['breakWarningCount'] >= $safeBreakThreshold) {
                $entries = $bucket['breakWarningEntries'];
                usort($entries, static fn (array $a, array $b): int => strcmp($b['dateIso'], $a['dateIso']));
                $latestTriggerDate = $entries[0]['dateIso'] ?? '';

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
                    alertKey: ManagementTimeTrackingAlert::buildKey(
                        ManagementAlertType::BreakWarningFrequency,
                        $bucket['staffId'],
                        $latestTriggerDate,
                        $bucket['breakWarningCount'],
                    ),
                );
            }

            if ($bucket['spontaneousMinutesTotal'] >= $safeOvertimeThreshold) {
                $entries = $bucket['spontaneousEntries'];
                usort($entries, static fn (array $a, array $b): int => strcmp($b['dateIso'], $a['dateIso']));
                $latestTriggerDate = $entries[0]['dateIso'] ?? '';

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
                    alertKey: ManagementTimeTrackingAlert::buildKey(
                        ManagementAlertType::SpontaneousOvertimeVolume,
                        $bucket['staffId'],
                        $latestTriggerDate,
                        $bucket['spontaneousMinutesTotal'],
                    ),
                );
            }
        }

        usort(
            $alerts,
            static fn (ManagementTimeTrackingAlert $left, ManagementTimeTrackingAlert $right): int => [
                match ($left->type) {
                    ManagementAlertType::RestPeriodViolation => 0,
                    ManagementAlertType::BreakWarningFrequency => 1,
                    ManagementAlertType::SpontaneousOvertimeVolume => 2,
                },
                -$left->observedValue,
                $left->staffDisplayName,
            ] <=> [
                match ($right->type) {
                    ManagementAlertType::RestPeriodViolation => 0,
                    ManagementAlertType::BreakWarningFrequency => 1,
                    ManagementAlertType::SpontaneousOvertimeVolume => 2,
                },
                -$right->observedValue,
                $right->staffDisplayName,
            ],
        );

        return $alerts;
    }

    private function formatOvertimeReason(?string $earlyStartReason, ?string $spontaneousOvertimeReason): ?string
    {
        $early = $earlyStartReason !== null ? trim($earlyStartReason) : '';
        $late = $spontaneousOvertimeReason !== null ? trim($spontaneousOvertimeReason) : '';

        if ($early !== '' && $late !== '' && $early !== $late) {
            return sprintf('Frueher Beginn: %s | Spaeteres Ende: %s', $early, $late);
        }

        if ($late !== '') {
            return $late;
        }

        if ($early !== '') {
            return sprintf('Frueher Beginn: %s', $early);
        }

        return null;
    }

    private function formatDateLabel(string $dateIso): string
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $dateIso);

        return $parsed !== false ? $parsed->format('d.m.Y') : $dateIso;
    }
}
