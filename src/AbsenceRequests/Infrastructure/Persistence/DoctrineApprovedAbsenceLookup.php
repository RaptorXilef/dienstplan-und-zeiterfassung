<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Persistence;

use App\AbsenceRequests\Application\Port\AbsenceRequestRepositoryInterface;
use App\AbsenceRequests\Application\Port\SickLeaveRecordRepositoryInterface;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\WorkdayRangeExpander;
use App\Contracts\AbsenceRequests\ApprovedAbsenceBadge;
use App\Contracts\AbsenceRequests\ApprovedAbsenceLookupInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class DoctrineApprovedAbsenceLookup implements ApprovedAbsenceLookupInterface
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private AbsenceRequestRepositoryInterface $absenceRequestRepository,
        private SickLeaveRecordRepositoryInterface $sickLeaveRecordRepository,
    ) {
    }

    public function findForWeek(
        FacilityId $facilityId,
        string $mondayIso,
        string $fridayIso,
        bool $includeWeekend = false,
    ): array {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return [];
        }

        $monday = WorkdayRangeExpander::parseIsoDate($mondayIso, 'Montag');
        $friday = WorkdayRangeExpander::parseIsoDate($fridayIso, 'Freitag');
        $effectiveCatalog = $facility->effectiveScheduleCodeCatalog();

        /** @var array<string, array<string, ApprovedAbsenceBadge>> $badges */
        $badges = [];

        $approvedRequests = $this->absenceRequestRepository->findApprovedOverlappingRange($facilityId, $monday, $friday);
        foreach ($approvedRequests as $request) {
            $clampedStart = max($request->getStartDateIso(), $mondayIso);
            $clampedEnd = min($request->getEndDateIso(), $fridayIso);
            if ($clampedEnd < $clampedStart) {
                continue;
            }

            $type = $request->getType();
            $hourlyWindow = $request->getHourlyWindowFormatted();
            $rangeFrom = $request->getStartDateIso();
            $rangeTo = $request->getEndDateIso();
            $rangeFromLabel = $request->getStartDate()->format('d.m.');
            $rangeToLabel = $request->getEndDate()->format('d.m.');
            $customCode = $request->getCustomCode();
            $matchedCustom = ($type === AbsenceRequestType::CustomCode && $customCode !== null)
                ? $effectiveCatalog->matchToken($customCode)
                : null;
            $isSensitiveCustom = $matchedCustom !== null && $matchedCustom->isSensitive;

            $label = $this->formatRequestBadgeLabel($type, $rangeFrom, $rangeTo, $rangeFromLabel, $rangeToLabel, $hourlyWindow, $customCode);

            $current = WorkdayRangeExpander::parseIsoDate($clampedStart, 'Start');
            $end = WorkdayRangeExpander::parseIsoDate($clampedEnd, 'Ende');
            while ($current <= $end) {
                $dayOfWeek = (int) $current->format('N');
                if ($includeWeekend || $dayOfWeek <= 5) {
                    $dateIso = $current->format('Y-m-d');
                    $badges[$request->getStaffIdString()][$dateIso] = new ApprovedAbsenceBadge(
                        date: $dateIso,
                        staffId: $request->getStaffId(),
                        category: $type->badgeCategory(),
                        label: $label,
                        rangeFrom: $rangeFrom,
                        rangeTo: $rangeTo,
                        isHourly: $type->isHourly(),
                        hourlyWindow: $hourlyWindow,
                        source: ApprovedAbsenceBadge::SOURCE_REQUEST,
                        isSensitive: $isSensitiveCustom,
                    );
                }
                $current = $current->modify('+1 day');
            }
        }

        // Sick leave records take visual priority over pre-existing vacation/overtime badges on overlapping dates.
        $sickLeaves = $this->sickLeaveRecordRepository->findOverlappingRange($facilityId, $monday, $friday);
        foreach ($sickLeaves as $sick) {
            $clampedStart = max($sick->getStartDateIso(), $mondayIso);
            $clampedEnd = min($sick->getEndDateIso(), $fridayIso);
            if ($clampedEnd < $clampedStart) {
                continue;
            }

            $label = sprintf(
                '%s bis %s',
                $sick->getSickLeaveType()->shortBadgePrefix(),
                $sick->getEndDate()->format('d.m.'),
            );

            $current = WorkdayRangeExpander::parseIsoDate($clampedStart, 'Start');
            $end = WorkdayRangeExpander::parseIsoDate($clampedEnd, 'Ende');
            while ($current <= $end) {
                $dayOfWeek = (int) $current->format('N');
                if ($includeWeekend || $dayOfWeek <= 5) {
                    $dateIso = $current->format('Y-m-d');
                    $badges[$sick->getStaffIdString()][$dateIso] = new ApprovedAbsenceBadge(
                        date: $dateIso,
                        staffId: $sick->getStaffId(),
                        category: ApprovedAbsenceBadge::CATEGORY_SICK,
                        label: $label,
                        rangeFrom: $sick->getStartDateIso(),
                        rangeTo: $sick->getEndDateIso(),
                        isHourly: false,
                        hourlyWindow: null,
                        source: ApprovedAbsenceBadge::SOURCE_SICK_WIZARD,
                        isSensitive: true,
                    );
                }
                $current = $current->modify('+1 day');
            }
        }

        return $badges;
    }

    private function formatRequestBadgeLabel(
        AbsenceRequestType $type,
        string $rangeFrom,
        string $rangeTo,
        string $rangeFromLabel,
        string $rangeToLabel,
        ?string $hourlyWindow,
        ?string $customCode = null,
    ): string {
        if ($type === AbsenceRequestType::OvertimeReductionHourly) {
            return $hourlyWindow !== null
                ? sprintf('Mehrzeitabbau (%s)', $hourlyWindow)
                : 'Mehrzeitabbau';
        }

        if ($type === AbsenceRequestType::OvertimeReductionDay) {
            return $rangeFrom === $rangeTo
                ? sprintf('Mehrzeitabbau (%s)', $rangeFromLabel)
                : sprintf('Mehrzeitabbau (%s-%s)', $rangeFromLabel, $rangeToLabel);
        }

        $shortName = match ($type) {
            AbsenceRequestType::Urlaub => 'Urlaub',
            AbsenceRequestType::Azv => 'AZV',
            AbsenceRequestType::Regenerationstag => 'RT',
            AbsenceRequestType::Bildungsurlaub => 'BU',
            AbsenceRequestType::CustomCode => $customCode ?? 'Code',
        };

        return $rangeFrom === $rangeTo
            ? sprintf('Genehmigt: %s (%s)', $shortName, $rangeFromLabel)
            : sprintf('Genehmigt: %s (%s-%s)', $shortName, $rangeFromLabel, $rangeToLabel);
    }
}
