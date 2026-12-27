<?php

declare(strict_types=1);

namespace App\Automation\Domain\AutoSchedule;

use App\Contracts\Workspace\RollingRotationRecord;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;

final readonly class RollingRosterResolver
{
    private const int SECONDS_PER_WEEK = 604800;

    /** @var array<int, string> */
    private const array WEEKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    public function isoWeeksBetween(IsoWeek $anchor, IsoWeek $target): int
    {
        $diffSeconds = $target->monday()->getTimestamp() - $anchor->monday()->getTimestamp();

        return intdiv($diffSeconds, self::SECONDS_PER_WEEK);
    }

    public function primaryParticipantIndex(
        RollingRotationRecord $track,
        IsoWeek $targetWeek,
        int $fallbackAnchorYear,
    ): int {
        $count = count($track->participantStaffIds);
        $anchorYear = $track->anchorYear > 0 ? $track->anchorYear : $fallbackAnchorYear;
        $anchorMaxWeek = IsoWeek::weeksInYear($anchorYear);
        $anchor = new IsoWeek($anchorYear, min($track->anchorWeek, $anchorMaxWeek));

        $delta = $this->isoWeeksBetween($anchor, $targetWeek);
        $interval = $track->rotationIntervalWeeks;
        $step = $delta >= 0
            ? intdiv($delta, $interval)
            : -intdiv(-$delta + $interval - 1, $interval);

        return (($step % $count) + $count) % $count;
    }

    public function resolvePrimaryStaffId(
        RollingRotationRecord $track,
        IsoWeek $targetWeek,
        int $fallbackAnchorYear,
    ): StaffId {
        $index = $this->primaryParticipantIndex($track, $targetWeek, $fallbackAnchorYear);

        return $track->participantStaffIds[$index];
    }

    /**
     * Resolves the eligible participant for a rolling track on a specific day of $targetWeek.
     *
     * Next week's rotation always advances strictly from the anchor formula,
     * so skipping an unavailable employee never double-punishes them in the following week.
     *
     * @param callable(StaffId): array{status: 'eligible'|'satisfied'|'skip', reason?: string} $evaluateCandidate
     * @param array<string, string>                                                            $staffNamesById
     *
     * @return array{
     *     assignedStaffId: ?StaffId,
     *     satisfiedByExistingStaffId: ?StaffId,
     *     skipped: list<array{staffId: StaffId, reason: string}>,
     *     infoNotes: list<string>,
     * }
     */
    public function resolveSlot(
        RollingRotationRecord $track,
        IsoWeek $targetWeek,
        int $fallbackAnchorYear,
        int $dayOfWeek,
        callable $evaluateCandidate,
        array $staffNamesById = [],
    ): array {
        $count = count($track->participantStaffIds);
        $baseIndex = $this->primaryParticipantIndex($track, $targetWeek, $fallbackAnchorYear);
        $dayLabel = self::WEEKDAY_LABELS[$dayOfWeek] ?? sprintf('Tag %d', $dayOfWeek);

        /** @var list<array{staffId: StaffId, reason: string}> $skipped */
        $skipped = [];
        /** @var list<string> $infoNotes */
        $infoNotes = [];
        $lastReason = 'nicht verfuegbar';

        for ($offset = 0; $offset < $count; ++$offset) {
            $candidateIndex = ($baseIndex + $offset) % $count;
            $candidateId = $track->participantStaffIds[$candidateIndex];
            $decision = $evaluateCandidate($candidateId);
            $status = $decision['status'];

            if ($status === 'satisfied') {
                $winnerName = $staffNamesById[$candidateId->toString()] ?? $candidateId->toString();
                foreach ($skipped as $skippedEntry) {
                    $skippedName = $staffNamesById[$skippedEntry['staffId']->toString()] ?? $skippedEntry['staffId']->toString();
                    $infoNotes[] = sprintf(
                        '%s (KW %d %s): %s uebersprungen (%s) -> bereits durch %s abgedeckt',
                        $track->name,
                        $targetWeek->week,
                        $dayLabel,
                        $skippedName,
                        $skippedEntry['reason'],
                        $winnerName,
                    );
                }

                return [
                    'assignedStaffId' => null,
                    'satisfiedByExistingStaffId' => $candidateId,
                    'skipped' => $skipped,
                    'infoNotes' => $infoNotes,
                ];
            }

            if ($status === 'eligible') {
                $winnerName = $staffNamesById[$candidateId->toString()] ?? $candidateId->toString();
                foreach ($skipped as $skippedEntry) {
                    $skippedName = $staffNamesById[$skippedEntry['staffId']->toString()] ?? $skippedEntry['staffId']->toString();
                    $infoNotes[] = sprintf(
                        '%s (KW %d %s): %s uebersprungen (%s) -> %s zugeteilt',
                        $track->name,
                        $targetWeek->week,
                        $dayLabel,
                        $skippedName,
                        $skippedEntry['reason'],
                        $winnerName,
                    );
                }

                return [
                    'assignedStaffId' => $candidateId,
                    'satisfiedByExistingStaffId' => null,
                    'skipped' => $skipped,
                    'infoNotes' => $infoNotes,
                ];
            }

            $reason = trim($decision['reason'] ?? '');
            if ($reason === '') {
                $reason = 'nicht verfuegbar';
            }
            $lastReason = $reason;
            $skipped[] = [
                'staffId' => $candidateId,
                'reason' => $reason,
            ];
        }

        $infoNotes[] = sprintf(
            '%s (KW %d %s): Keine geeignete Person verfuegbar (%s)',
            $track->name,
            $targetWeek->week,
            $dayLabel,
            $lastReason,
        );

        return [
            'assignedStaffId' => null,
            'satisfiedByExistingStaffId' => null,
            'skipped' => $skipped,
            'infoNotes' => $infoNotes,
        ];
    }
}
