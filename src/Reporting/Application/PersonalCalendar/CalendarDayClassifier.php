<?php

declare(strict_types=1);

namespace App\Reporting\Application\PersonalCalendar;

use App\Contracts\AbsenceRequests\ApprovedAbsenceBadge;
use App\Reporting\Application\Projection\ProjectedDay;
use App\SharedKernel\Domain\WorkLocation;
use App\ShiftPlanning\Domain\AbsenceCategory;
use App\ShiftPlanning\Domain\AbsenceCodeCatalog;
use App\ShiftPlanning\Domain\AnnualCounterType;
use App\ShiftPlanning\Domain\RollingAccountType;

final readonly class CalendarDayClassifier
{
    /**
     * @return array{status: CalendarDayStatus, label: string, hasRemoteWork: bool}
     */
    public function classify(
        ?ProjectedDay $projected,
        int $dayOfWeek,
        string $isoDate,
        string $todayIso,
        AbsenceCodeCatalog $catalog,
        bool $timeTrackingEnabled = false,
        ?ApprovedAbsenceBadge $approvedAbsence = null,
    ): array {
        $isActiveDay = $projected === null || $projected->isActiveDay;
        $rawNote = $projected?->rawDayNote;
        $facilityNotice = $projected?->facilityDayNotice;
        $expandedNote = $projected !== null ? trim($projected->expandedScheduleNote) : '';
        $isPast = $isoDate < $todayIso;
        $isToday = $isoDate === $todayIso;

        if (!$isActiveDay) {
            return [
                'status' => CalendarDayStatus::Inactive,
                'label' => $projected->inactiveReason ?? CalendarDayStatus::Inactive->defaultLabel(),
                'hasRemoteWork' => false,
            ];
        }

        // 1. Sick (K, KK, KA, KO or approved/recorded sick leave)
        if ($catalog->isSickLeaveNote($rawNote) || $approvedAbsence?->category === ApprovedAbsenceBadge::CATEGORY_SICK) {
            $label = $expandedNote !== '' ? $expandedNote : ($approvedAbsence->label ?? CalendarDayStatus::Sick->defaultLabel());

            return [
                'status' => CalendarDayStatus::Sick,
                'label' => $label,
                'hasRemoteWork' => false,
            ];
        }

        // 2. Vacation / Paid Leave (U, AZV, RT, BU or approved request)
        $rollingAccount = $catalog->rollingAccountType($rawNote);
        $annualCounter = $catalog->annualCounterType($rawNote);
        if (
            $rollingAccount !== null
            || $annualCounter === AnnualCounterType::Bildungsurlaub
            || in_array($approvedAbsence?->category, [
                ApprovedAbsenceBadge::CATEGORY_VACATION,
                ApprovedAbsenceBadge::CATEGORY_AZV,
                ApprovedAbsenceBadge::CATEGORY_RT,
                ApprovedAbsenceBadge::CATEGORY_BU,
            ], true)
        ) {
            $fallbackLabel = match (true) {
                $rollingAccount === RollingAccountType::Azv || $approvedAbsence?->category === ApprovedAbsenceBadge::CATEGORY_AZV => 'AZV',
                $rollingAccount === RollingAccountType::Regeneration || $approvedAbsence?->category === ApprovedAbsenceBadge::CATEGORY_RT => 'Regenerationstag',
                $annualCounter === AnnualCounterType::Bildungsurlaub || $approvedAbsence?->category === ApprovedAbsenceBadge::CATEGORY_BU => 'Bildungsurlaub',
                default => CalendarDayStatus::Vacation->defaultLabel(),
            };

            return [
                'status' => CalendarDayStatus::Vacation,
                'label' => $expandedNote !== '' ? $expandedNote : $fallbackLabel,
                'hasRemoteWork' => false,
            ];
        }

        if ($approvedAbsence?->category === ApprovedAbsenceBadge::CATEGORY_CUSTOM && $catalog->classify($rawNote) === AbsenceCategory::FullPaid) {
            return [
                'status' => CalendarDayStatus::Vacation,
                'label' => $expandedNote !== '' ? $expandedNote : $approvedAbsence->label,
                'hasRemoteWork' => false,
            ];
        }

        // 3. Overtime Reduction (Gleittag / Mehrzeit / UeS / approved overtime reduction)
        if ($this->isOvertimeReduction($rawNote, $catalog, $approvedAbsence)) {
            $label = ($approvedAbsence !== null && $approvedAbsence->isHourly)
                ? 'Mehrzeitabbau'
                : CalendarDayStatus::OvertimeReduction->defaultLabel();

            return [
                'status' => CalendarDayStatus::OvertimeReduction,
                'label' => $label,
                'hasRemoteWork' => false,
            ];
        }

        // Detect tracked/actual work and remote work flags
        $trackedBlocks = $projected->trackedBlocks ?? [];
        $trackedLocations = $projected->trackedBlockWorkLocations ?? [];
        $hasTrackedRemote = $projected !== null && $projected->hasRemoteWork;
        if (!$hasTrackedRemote) {
            foreach ($trackedLocations as $loc) {
                if (WorkLocation::fromStringOrDefault($loc)->isRemote()) {
                    $hasTrackedRemote = true;
                    break;
                }
            }
        }
        $hasRemoteNote = $this->isRemoteNote($rawNote, $catalog);
        $hasTrackedBlocks = $trackedBlocks !== [];
        $hasActualCorrection = $projected !== null && $projected->actualCorrectionUsed;
        $hasPlannedShiftBlocks = $projected !== null && $projected->plannedBlock1 !== null;
        $hasPositiveWorked = $projected !== null && $projected->workedTime->isPositive();

        // 4. Facility Holiday / Schliesszeit (unless employee actually tracked/worked)
        $isHoliday = $this->isHoliday($facilityNotice, $rawNote, $catalog);
        if ($isHoliday && !$hasTrackedBlocks && !$hasActualCorrection) {
            $holidayLabel = ($facilityNotice !== null && trim($facilityNotice) !== '')
                ? trim($facilityNotice)
                : ($expandedNote !== '' ? $expandedNote : CalendarDayStatus::Holiday->defaultLabel());

            return [
                'status' => CalendarDayStatus::Holiday,
                'label' => $holidayLabel,
                'hasRemoteWork' => false,
            ];
        }

        $treatScheduleAsWorked = $isPast || ($isToday && !$timeTrackingEnabled);
        $hasWorked = $hasTrackedBlocks
            || $hasActualCorrection
            || ($treatScheduleAsWorked && ($hasPlannedShiftBlocks || $hasPositiveWorked || $hasRemoteNote));

        // 5. Worked Remote (Homeoffice / Telearbeit)
        if ($hasWorked && ($hasTrackedRemote || $hasRemoteNote)) {
            return [
                'status' => CalendarDayStatus::WorkedRemote,
                'label' => CalendarDayStatus::WorkedRemote->defaultLabel(),
                'hasRemoteWork' => true,
            ];
        }

        // 6. Worked On-Site
        if ($hasWorked) {
            return [
                'status' => CalendarDayStatus::WorkedOnSite,
                'label' => CalendarDayStatus::WorkedOnSite->defaultLabel(),
                'hasRemoteWork' => false,
            ];
        }

        // 7. Flextime Planned (today or future without punch yet; also past unworked flextime weekday if not free)
        if ($projected !== null && $projected->isFlextimeDay && ($dayOfWeek <= 5 || $projected->flextimeLabel !== null)) {
            $flexLabel = $projected->flextimeLabel;
            $displayLabel = ($flexLabel !== null && trim($flexLabel) !== '' && strtolower(trim($flexLabel)) !== 'gleitzeit')
                ? sprintf('Gleitzeit: %s', trim($flexLabel))
                : CalendarDayStatus::FlextimePlanned->defaultLabel();

            return [
                'status' => CalendarDayStatus::FlextimePlanned,
                'label' => $displayLabel,
                'hasRemoteWork' => false,
            ];
        }

        // 8. Shift Planned (published/visible shift not yet worked)
        if ($hasPlannedShiftBlocks) {
            return [
                'status' => CalendarDayStatus::ShiftPlanned,
                'label' => CalendarDayStatus::ShiftPlanned->defaultLabel(),
                'hasRemoteWork' => false,
            ];
        }

        // 9. Planned Free (Frei / Schule / contractual free weekday)
        $noteCategory = $catalog->classify($rawNote);
        if ($noteCategory === AbsenceCategory::NonWorkingDayTargetReduction) {
            return [
                'status' => CalendarDayStatus::PlannedFree,
                'label' => $expandedNote !== '' ? $expandedNote : CalendarDayStatus::PlannedFree->defaultLabel(),
                'hasRemoteWork' => false,
            ];
        }

        if ($dayOfWeek <= 5 && $projected !== null && $projected->plannedDailyTargetNetMinutes === 0 && !$projected->hasAnyEntry) {
            return [
                'status' => CalendarDayStatus::PlannedFree,
                'label' => CalendarDayStatus::PlannedFree->defaultLabel(),
                'hasRemoteWork' => false,
            ];
        }

        // 10. Weekend
        if ($dayOfWeek >= 6) {
            return [
                'status' => CalendarDayStatus::Weekend,
                'label' => CalendarDayStatus::Weekend->defaultLabel(),
                'hasRemoteWork' => false,
            ];
        }

        // 11. Non-Working fallback
        return [
            'status' => CalendarDayStatus::NonWorking,
            'label' => CalendarDayStatus::NonWorking->defaultLabel(),
            'hasRemoteWork' => false,
        ];
    }

    private function isOvertimeReduction(
        ?string $rawNote,
        AbsenceCodeCatalog $catalog,
        ?ApprovedAbsenceBadge $approvedAbsence,
    ): bool {
        if ($approvedAbsence?->category === ApprovedAbsenceBadge::CATEGORY_OVERTIME_REDUCTION) {
            return true;
        }

        foreach ($catalog->splitTokens($rawNote) as $token) {
            $normalized = $catalog->normalize($token);
            if (in_array($normalized, ['mehrzeit', 'mehrzeitabbau', 'ueberstunden', 'ues', 'gleittag'], true)) {
                return true;
            }
        }

        return false;
    }

    private function isRemoteNote(?string $rawNote, AbsenceCodeCatalog $catalog): bool
    {
        foreach ($catalog->splitTokens($rawNote) as $token) {
            $normalized = $catalog->normalize($token);
            if ($normalized === 'ho' || $normalized === 'homeoffice') {
                return true;
            }
        }

        return false;
    }

    private function isHoliday(?string $facilityNotice, ?string $rawNote, AbsenceCodeCatalog $catalog): bool
    {
        if ($catalog->isFacilityFreeDay($facilityNotice)) {
            return true;
        }

        foreach ($catalog->splitTokens($facilityNotice) as $token) {
            $normalized = $catalog->normalize($token);
            if (str_contains($normalized, 'feiertag') || str_contains($normalized, 'schliesszeit')) {
                return true;
            }
        }

        foreach ($catalog->splitTokens($rawNote) as $token) {
            $normalized = $catalog->normalize($token);
            if ($normalized === 'feiertag') {
                return true;
            }
        }

        return false;
    }
}
