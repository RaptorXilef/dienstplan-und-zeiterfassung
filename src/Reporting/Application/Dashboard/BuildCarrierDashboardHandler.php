<?php

declare(strict_types=1);

namespace App\Reporting\Application\Dashboard;

use App\Contracts\AbsenceRequests\FacilityAbsenceRequestsRollup;
use App\Contracts\AbsenceRequests\MultiFacilityAbsenceRequestsSummaryInterface;
use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\FacilityLeadershipLookupInterface;
use App\Contracts\ShiftPlanning\MultiFacilityShiftChangeSummaryInterface;
use App\Contracts\Workspace\FacilityRollupStats;
use App\Contracts\Workspace\FacilityRollupStatsLookupInterface;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;

final readonly class BuildCarrierDashboardHandler
{
    /** @var array<int, string> */
    private const array WEEKDAY_LONG = [
        1 => 'Montag',
        2 => 'Dienstag',
        3 => 'Mittwoch',
        4 => 'Donnerstag',
        5 => 'Freitag',
        6 => 'Samstag',
        7 => 'Sonntag',
    ];

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private FacilityRollupStatsLookupInterface $rollupStatsLookup,
        private MultiFacilityAbsenceRequestsSummaryInterface $absenceRequestsSummary,
        private MultiFacilityShiftChangeSummaryInterface $shiftChangeSummary,
        private FacilityLeadershipLookupInterface $leadershipLookup,
        private ClockInterface $clock,
        private ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
    ) {
    }

    public function handle(BuildCarrierDashboardQuery $query): CarrierDashboardView
    {
        $actor = $query->actor;
        if (!$this->accessPolicy->canViewCarrierDashboard($actor, $query->carrierId)) {
            throw new ReportingAccessDeniedException('Keine Berechtigung fuer die Organisations-Uebersicht.');
        }

        $carrier = $this->carrierDirectory->findById($query->carrierId);
        if ($carrier === null) {
            throw new ReportingFacilityNotFoundException('Organisation wurde nicht gefunden.');
        }

        $today = $this->clock->today()->setTime(0, 0, 0);
        $todayWeekday = (int) $today->format('N');
        $currentIsoWeek = IsoWeek::fromDate($today);
        $nextIsoWeek = IsoWeek::fromDate($today->modify('+7 days'));

        $facilities = $this->facilityDirectory->findSummariesByCarrierId($query->carrierId);
        usort(
            $facilities,
            static fn (FacilitySummary $a, FacilitySummary $b): int => self::compareLabels($a->name, $b->name),
        );

        /** @var array<string, string> $facilityNamesById */
        $facilityNamesById = [];
        foreach ($facilities as $facility) {
            $facilityNamesById[$facility->id->toString()] = $facility->name;
        }

        $facilityIds = array_map(
            static fn (FacilitySummary $facility): FacilityId => $facility->id,
            $facilities,
        );

        $rollupByFacility = $this->rollupStatsLookup->summarizeForFacilities(
            facilityIds: $facilityIds,
            planningYear: $currentIsoWeek->year,
            currentIsoWeek: $currentIsoWeek->week,
            nextIsoWeek: $nextIsoWeek->week,
            nextIsoWeekYear: $nextIsoWeek->year,
        );
        $absenceByFacility = $this->absenceRequestsSummary->summarizeForFacilities($facilityIds);
        $shiftChangesByFacility = $this->shiftChangeSummary->countOpenByFacilities($facilityIds);
        $leadsByFacility = $this->leadershipLookup->findFacilityLeadsByFacilityIds($facilityIds);
        $rawRegionalLeads = $this->leadershipLookup->findRegionalLeadsByCarrierId($query->carrierId);

        /** @var list<CarrierRegionalLeadRowView> $regionalLeadRows */
        $regionalLeadRows = [];
        foreach ($rawRegionalLeads as $regionalLead) {
            $assignedNames = [];
            foreach ($regionalLead->assignedFacilityIds as $assignedFacilityId) {
                if (isset($facilityNamesById[$assignedFacilityId])) {
                    $assignedNames[] = $facilityNamesById[$assignedFacilityId];
                }
            }
            usort($assignedNames, self::compareLabels(...));

            $regionalLeadRows[] = new CarrierRegionalLeadRowView(
                displayName: $regionalLead->displayName,
                isActive: $regionalLead->isActive,
                assignedFacilityNames: $assignedNames,
            );
        }

        $activeStaffTotal = 0;
        $pendingAbsenceAndRemoteTotal = 0;
        $pendingTimeCorrectionsTotal = 0;
        $openShiftChangesTotal = 0;
        $unpublishedWeeksTotal = 0;
        $openKarenzTotal = 0;

        /** @var list<CockpitFacilityRowView> $facilityRows */
        $facilityRows = [];
        foreach ($facilities as $facility) {
            $idStr = $facility->id->toString();
            $stats = $rollupByFacility[$idStr] ?? new FacilityRollupStats();
            $abs = $absenceByFacility[$idStr] ?? new FacilityAbsenceRequestsRollup();
            $openSwaps = $shiftChangesByFacility[$idStr] ?? 0;

            $absenceAndRemote = $abs->pendingAbsenceRequestsCount + $abs->pendingRemoteWorkRequestsCount;
            $pendingApprovals = $absenceAndRemote + $abs->pendingTimeCorrectionRequestsCount + $openSwaps;

            $activeStaffTotal += $stats->activeStaffCount;
            $pendingAbsenceAndRemoteTotal += $absenceAndRemote;
            $pendingTimeCorrectionsTotal += $abs->pendingTimeCorrectionRequestsCount;
            $openShiftChangesTotal += $openSwaps;
            $unpublishedWeeksTotal += $stats->unpublishedCurrentAndNextWeekCount;
            $openKarenzTotal += $abs->openKarenzSickLeavesCount;

            $facilityRows[] = new CockpitFacilityRowView(
                facilityId: $idStr,
                facilityName: $facility->name,
                facilityTypeLabel: $facility->typeLabel,
                activeStaffCount: $stats->activeStaffCount,
                pendingApprovalsCount: $pendingApprovals,
                unpublishedWeeksCount: $stats->unpublishedCurrentAndNextWeekCount,
                openKarenzSickLeavesCount: $abs->openKarenzSickLeavesCount,
                facilityLeads: $leadsByFacility[$idStr] ?? [],
            );
        }

        return new CarrierDashboardView(
            carrierId: $carrier->id->toString(),
            carrierName: $carrier->name,
            todayLabel: sprintf('%s, %s', self::WEEKDAY_LONG[$todayWeekday], $today->format('d.m.Y')),
            currentIsoYear: $currentIsoWeek->year,
            currentIsoWeek: $currentIsoWeek->week,
            nextIsoYear: $nextIsoWeek->year,
            nextIsoWeek: $nextIsoWeek->week,
            actorDisplayName: $actor->getDisplayName(),
            kpis: new CockpitAggregatedKpisView(
                facilitiesCount: count($facilityRows),
                activeStaffTotal: $activeStaffTotal,
                pendingAbsenceAndRemoteTotal: $pendingAbsenceAndRemoteTotal,
                pendingTimeCorrectionsTotal: $pendingTimeCorrectionsTotal,
                openShiftChangesTotal: $openShiftChangesTotal,
                unpublishedWeeksTotal: $unpublishedWeeksTotal,
                openKarenzSickLeavesTotal: $openKarenzTotal,
            ),
            regionalLeads: $regionalLeadRows,
            facilities: $facilityRows,
        );
    }

    private static function compareLabels(string $left, string $right): int
    {
        $normalize = static fn (string $value): string => strtr(
            mb_strtolower(trim($value), 'UTF-8'),
            ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss'],
        );

        $cmp = strcmp($normalize($left), $normalize($right));

        return $cmp !== 0 ? $cmp : strcmp($left, $right);
    }
}
