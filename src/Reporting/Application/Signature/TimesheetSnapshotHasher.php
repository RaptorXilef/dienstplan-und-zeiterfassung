<?php

declare(strict_types=1);

namespace App\Reporting\Application\Signature;

use App\Reporting\Application\EmployeeTimesheet\EmployeeTimesheetView;
use App\Reporting\Application\EmployeeTimesheet\TimesheetDayView;
use App\Reporting\Application\EmployeeTimesheet\TimesheetOvertimeCreditView;
use App\Reporting\Domain\TimesheetSignatureStatus;

/**
 * Produces a strictly deterministic, versioned canonical JSON snapshot and lowercase 64-hex SHA-256 hash
 * for a monthly employee timesheet.
 *
 * Excludes volatile display-only fields (referenceDateIso, isDirty, printDensity, formatted strings, UI selects)
 * while hashing all legally relevant day entries, work blocks, breaks, absence codes/remarks, credits, and totals.
 */
final readonly class TimesheetSnapshotHasher
{
    public const string SNAPSHOT_VERSION = 'v1';

    public function hash(EmployeeTimesheetView $view): TimesheetSnapshotResult
    {
        $days = $view->days;
        usort(
            $days,
            static fn (TimesheetDayView $left, TimesheetDayView $right): int => strcmp($left->isoDate, $right->isoDate),
        );

        $serializedDays = [];
        foreach ($days as $day) {
            $workBlocks = [];
            foreach ($day->workBlocks as $block) {
                $workBlocks[] = [
                    'end' => $block['end'],
                    'is_remote' => $block['isRemote'],
                    'start' => $block['start'],
                ];
            }

            $dayCredits = [];
            foreach ($day->dayCredits as $credit) {
                $dayCredits[] = [
                    'formatted' => $credit['formatted'],
                    'reason' => $credit['reason'],
                ];
            }
            usort(
                $dayCredits,
                static fn (array $left, array $right): int => [$left['formatted'], $left['reason']] <=> [$right['formatted'], $right['reason']],
            );

            $serializedDays[] = [
                'actual_correction_used' => $day->actualCorrectionUsed,
                'break_minutes' => $day->breakMinutes,
                'break_time_ranges' => $day->breakTimeRanges,
                'continues_from_previous_day' => $day->continuesFromPreviousDay,
                'continues_next_day' => $day->continuesNextDay,
                'daily_delta_minutes' => $day->dailyDeltaMinutes,
                'day_credits' => $dayCredits,
                'employee_note' => $day->employeeNote,
                'has_open_past_punch' => $day->hasOpenPastPunch,
                'has_remote_work' => $day->hasRemoteWork,
                'inactive_reason' => $day->inactiveReason,
                'is_active_day' => $day->isActiveDay,
                'is_auto_break' => $day->isAutoBreak,
                'is_unpunched_past_workday' => $day->isUnpunchedPastWorkday,
                'iso_date' => $day->isoDate,
                'manual_correction_minutes' => $day->manualCorrectionMinutes,
                'net_minutes' => $day->netMinutes,
                'remark' => $day->remark,
                'remote_work_minutes' => $day->remoteWorkMinutes,
                'target_minutes' => $day->targetMinutes,
                'tracked_time_used' => $day->trackedTimeUsed,
                'was_retroactively_edited' => $day->wasRetroactivelyEdited,
                'weekly_hours_centi' => $day->weeklyHoursReference !== null
                    ? (int) round($day->weeklyHoursReference * 100)
                    : null,
                'work_blocks' => $workBlocks,
            ];
        }

        $credits = $view->overtimeCredits;
        usort(
            $credits,
            static fn (TimesheetOvertimeCreditView $left, TimesheetOvertimeCreditView $right): int => strcmp($left->id, $right->id),
        );

        $serializedCredits = [];
        foreach ($credits as $credit) {
            $serializedCredits[] = [
                'credit_date_iso' => $credit->creditDateIso,
                'id' => $credit->id,
                'is_active' => $credit->isActive,
                'minutes' => $credit->minutes,
                'reason' => $credit->reason,
            ];
        }

        $payload = [
            'days' => $serializedDays,
            'facility_id' => $view->facilityId,
            'month' => $view->month,
            'overtime_credits' => $serializedCredits,
            'staff_id' => $view->staffId,
            'totals' => [
                'carryover_from_previous_month_minutes' => $view->carryoverFromPreviousMonthMinutes,
                'closing_overtime_minutes' => $view->closingOvertimeMinutes,
                'total_break_minutes' => $view->totalBreakMinutes,
                'total_delta_minutes' => $view->totalDeltaMinutes,
                'total_net_minutes' => $view->totalNetMinutes,
                'total_overtime_credit_minutes' => $view->totalOvertimeCreditMinutes,
                'total_target_minutes' => $view->totalTargetMinutes,
            ],
            'uses_tracked_time' => $view->usesTrackedTime,
            'version' => self::SNAPSHOT_VERSION,
            'year' => $view->year,
        ];

        $canonicalPayload = self::sortAssociativeKeysRecursively($payload);
        $canonicalJson = json_encode(
            $canonicalPayload,
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
        );

        return new TimesheetSnapshotResult(
            version: self::SNAPSHOT_VERSION,
            canonicalJson: $canonicalJson,
            sha256Hash: hash('sha256', $canonicalJson),
        );
    }

    public function evaluateStatus(?string $activeSignatureHashSha256, string $currentHashSha256): TimesheetSignatureStatus
    {
        if ($activeSignatureHashSha256 === null || $activeSignatureHashSha256 === '') {
            return TimesheetSignatureStatus::Unsigned;
        }

        if (hash_equals($activeSignatureHashSha256, $currentHashSha256)) {
            return TimesheetSignatureStatus::Valid;
        }

        return TimesheetSignatureStatus::ChangedAfterSignature;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    private static function sortAssociativeKeysRecursively(array $data): array
    {
        $isList = array_is_list($data);
        if (!$isList) {
            ksort($data);
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = self::sortAssociativeKeysRecursively($value);
            }
        }

        return $data;
    }
}
