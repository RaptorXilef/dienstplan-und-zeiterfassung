<?php

declare(strict_types=1);

namespace App\TimeTracking\Domain;

use App\Contracts\TimeTracking\PlannedShiftForDay;
use App\SharedKernel\Domain\WorkLocation;

final readonly class BillingTimeChoiceEvaluator
{
    public const int ADULT_STATUTORY_BREAK_THRESHOLD_MINUTES = 360;
    public const int MINOR_STATUTORY_BREAK_THRESHOLD_MINUTES = 270;

    public function evaluateCheckIn(
        ?PlannedShiftForDay $plannedShift,
        \DateTimeImmutable $physicalCheckIn,
        int $thresholdMinutes,
        bool $isFlextimeDay = false,
    ): ?CheckInBillingPrompt {
        if ($isFlextimeDay || $plannedShift === null) {
            return null;
        }

        $plannedStartMinutes = $plannedShift->block1StartHour * 60 + $plannedShift->block1StartMinute;
        $physicalStartMinutes = $this->minutesOfDay($physicalCheckIn);
        $deviationMinutes = $physicalStartMinutes - $plannedStartMinutes;
        $absoluteDeviation = abs($deviationMinutes);

        $plannedStartFormatted = $plannedShift->formatBlock1Start();
        $physicalStartFormatted = $physicalCheckIn->format('H:i');

        $effectiveThreshold = max(0, $thresholdMinutes);
        $shouldPrompt = $absoluteDeviation > 0 && $absoluteDeviation >= $effectiveThreshold;
        $isEarlyCheckIn = $shouldPrompt && $deviationMinutes < 0;

        return new CheckInBillingPrompt(
            shouldPrompt: $shouldPrompt,
            plannedStartFormatted: $plannedStartFormatted,
            physicalStartFormatted: $physicalStartFormatted,
            deviationMinutes: $deviationMinutes,
            absoluteDeviationMinutes: $absoluteDeviation,
            plannedShiftSummary: $plannedShift->formatSummary(),
            promptMessage: sprintf(
                'Geplanter Beginn: %s Uhr. Aktuelle Uhrzeit: %s Uhr. Ab wann soll die Arbeitszeit gezaehlt werden?',
                $plannedStartFormatted,
                $physicalStartFormatted,
            ),
            plannedOptionLabel: sprintf('Ab %s Uhr (geplanter Beginn)', $plannedStartFormatted),
            physicalOptionLabel: sprintf('Ab %s Uhr (sofort)', $physicalStartFormatted),
            isEarlyCheckIn: $isEarlyCheckIn,
        );
    }

    public function evaluateCheckOut(
        ?PlannedShiftForDay $plannedShift,
        \DateTimeImmutable $physicalCheckIn,
        \DateTimeImmutable $physicalCheckOut,
        ?BillingTimeChoice $previousStartChoice,
        int $thresholdMinutes,
        int $stampedBreakMinutes = 0,
        bool $isMinor = false,
        bool $isFlextimeDay = false,
    ): ?CheckOutBillingPrompt {
        if ($isFlextimeDay || $plannedShift === null) {
            return null;
        }

        $tz = $physicalCheckOut->getTimezone();
        $plannedStart = $plannedShift->plannedStartDateTime($tz);
        $plannedEnd = $plannedShift->plannedEndDateTime($tz);

        $plannedStartMinutes = $this->minutesOfDay($plannedStart);
        $plannedEndMinutes = $this->minutesOfDay($plannedEnd);
        $physicalStartMinutes = $this->minutesOfDay($physicalCheckIn);
        $physicalEndMinutes = $this->minutesOfDay($physicalCheckOut);

        $startAbsDev = abs($physicalStartMinutes - $plannedStartMinutes);
        $endDeviation = $physicalEndMinutes - $plannedEndMinutes;
        $endAbsDev = abs($endDeviation);

        $effectiveThreshold = max(0, $thresholdMinutes);
        $startDeviated = $startAbsDev > 0 && $startAbsDev >= $effectiveThreshold;
        $endDeviated = $endAbsDev > 0 && $endAbsDev >= $effectiveThreshold;
        $shouldPrompt = $startDeviated || $endDeviated;

        $plannedDuration = $plannedShift->plannedDurationMinutes();
        $breakThreshold = $isMinor
            ? self::MINOR_STATUTORY_BREAK_THRESHOLD_MINUTES
            : self::ADULT_STATUTORY_BREAK_THRESHOLD_MINUTES;

        $preferredStartChoice = $previousStartChoice ?? ($startDeviated ? BillingTimeChoice::Planned : BillingTimeChoice::Physical);

        /** @var list<array{start: BillingTimeChoice, end: BillingTimeChoice, description: string}> $specs */
        $specs = [];
        if ($startDeviated && $endDeviated) {
            $specs = [
                [
                    'start' => BillingTimeChoice::Planned,
                    'end' => BillingTimeChoice::Planned,
                    'description' => 'Geplante Zeit',
                ],
                [
                    'start' => BillingTimeChoice::Physical,
                    'end' => BillingTimeChoice::Physical,
                    'description' => 'Tatsaechliche Stempelzeit',
                ],
                [
                    'start' => BillingTimeChoice::Planned,
                    'end' => BillingTimeChoice::Physical,
                    'description' => 'Geplanter Beginn, tatsaechliches Ende',
                ],
                [
                    'start' => BillingTimeChoice::Physical,
                    'end' => BillingTimeChoice::Planned,
                    'description' => 'Tatsaechlicher Beginn, geplantes Ende',
                ],
            ];
        } elseif ($endDeviated) {
            $fixedStart = $previousStartChoice ?? BillingTimeChoice::Physical;
            $specs = [
                [
                    'start' => $fixedStart,
                    'end' => BillingTimeChoice::Planned,
                    'description' => 'Geplantes Ende',
                ],
                [
                    'start' => $fixedStart,
                    'end' => BillingTimeChoice::Physical,
                    'description' => 'Tatsaechliches Ende',
                ],
            ];
        } elseif ($startDeviated) {
            $specs = [
                [
                    'start' => BillingTimeChoice::Planned,
                    'end' => BillingTimeChoice::Physical,
                    'description' => 'Geplanter Beginn',
                ],
                [
                    'start' => BillingTimeChoice::Physical,
                    'end' => BillingTimeChoice::Physical,
                    'description' => 'Tatsaechlicher Beginn',
                ],
            ];
        } else {
            $specs = [
                [
                    'start' => BillingTimeChoice::Physical,
                    'end' => BillingTimeChoice::Physical,
                    'description' => 'Tatsaechliche Stempelzeit',
                ],
            ];
        }

        $options = [];
        $hasDefault = false;
        $canUseSpontaneousWithoutBreak = false;

        foreach ($specs as $spec) {
            $startDt = $spec['start'] === BillingTimeChoice::Planned ? $plannedStart : $physicalCheckIn;
            $endDt = $spec['end'] === BillingTimeChoice::Planned ? $plannedEnd : $physicalCheckOut;

            $grossMinutes = $this->minutesOfDay($endDt) - $this->minutesOfDay($startDt);
            if ($grossMinutes <= 0) {
                continue;
            }

            $exceedsPlanned = $grossMinutes > $plannedDuration;
            $crossesBreakThreshold = $grossMinutes > $breakThreshold;
            if ($stampedBreakMinutes === 0 && $exceedsPlanned && $crossesBreakThreshold) {
                $canUseSpontaneousWithoutBreak = true;
            }

            $isDefault = !$hasDefault
                && $spec['start'] === $preferredStartChoice
                && ($endDeviated ? $spec['end'] === BillingTimeChoice::Planned : $spec['end'] === BillingTimeChoice::Physical);
            if ($isDefault) {
                $hasDefault = true;
            }

            $startFmt = $startDt->format('H:i');
            $endFmt = $endDt->format('H:i');

            $options[] = new CheckOutBillingOption(
                key: $spec['start']->value.':'.$spec['end']->value,
                startChoice: $spec['start'],
                endChoice: $spec['end'],
                startFormatted: $startFmt,
                endFormatted: $endFmt,
                rangeLabel: $startFmt.' - '.$endFmt,
                description: $spec['description'],
                grossMinutes: $grossMinutes,
                exceedsPlannedShift: $exceedsPlanned,
                crossesStatutoryBreakThreshold: $crossesBreakThreshold,
                isDefault: $isDefault,
            );
        }

        if ($options !== [] && !$hasDefault) {
            $first = $options[0];
            $options[0] = new CheckOutBillingOption(
                key: $first->key,
                startChoice: $first->startChoice,
                endChoice: $first->endChoice,
                startFormatted: $first->startFormatted,
                endFormatted: $first->endFormatted,
                rangeLabel: $first->rangeLabel,
                description: $first->description,
                grossMinutes: $first->grossMinutes,
                exceedsPlannedShift: $first->exceedsPlannedShift,
                crossesStatutoryBreakThreshold: $first->crossesStatutoryBreakThreshold,
                isDefault: true,
            );
        }

        return new CheckOutBillingPrompt(
            shouldPrompt: $shouldPrompt && count($options) > 1,
            plannedShiftSummary: $plannedShift->formatSummary(),
            plannedStartFormatted: $plannedStart->format('H:i'),
            plannedEndFormatted: $plannedEnd->format('H:i'),
            physicalStartFormatted: $physicalCheckIn->format('H:i'),
            physicalEndFormatted: $physicalCheckOut->format('H:i'),
            startDeviated: $startDeviated,
            endDeviated: $endDeviated,
            endDeviationMinutes: $endDeviation,
            canUseSpontaneousOvertimeWithoutBreak: $canUseSpontaneousWithoutBreak,
            options: $options,
        );
    }

    public function resolveBilledStart(
        \DateTimeImmutable $physicalStart,
        ?PlannedShiftForDay $plannedShift,
        ?BillingTimeChoice $startChoice,
    ): \DateTimeImmutable {
        if ($plannedShift !== null && $startChoice === BillingTimeChoice::Planned) {
            return $plannedShift->plannedStartDateTime($physicalStart->getTimezone());
        }

        return $physicalStart;
    }

    public function resolveBilledSegment(
        \DateTimeImmutable $physicalStart,
        \DateTimeImmutable $physicalEnd,
        ?PlannedShiftForDay $plannedShift,
        ?BillingTimeChoice $startChoice,
        ?BillingTimeChoice $endChoice,
        WorkLocation $workLocation = WorkLocation::OnSite,
    ): TimeInterval {
        $start = ($plannedShift !== null && $startChoice === BillingTimeChoice::Planned)
            ? $plannedShift->plannedStartDateTime($physicalStart->getTimezone())
            : $physicalStart;

        $end = ($plannedShift !== null && $endChoice === BillingTimeChoice::Planned)
            ? $plannedShift->plannedEndDateTime($physicalEnd->getTimezone())
            : $physicalEnd;

        if ($end <= $start) {
            throw new \InvalidArgumentException(sprintf('Die gewaehlte Abrechnungszeit (%s-%s) ist ungueltig, da das Ende nicht nach dem Beginn liegt.', $start->format('H:i'), $end->format('H:i')));
        }

        return new TimeInterval($start, $end, $workLocation);
    }

    private function minutesOfDay(\DateTimeImmutable $dateTime): int
    {
        return ((int) $dateTime->format('H')) * 60 + ((int) $dateTime->format('i'));
    }
}
