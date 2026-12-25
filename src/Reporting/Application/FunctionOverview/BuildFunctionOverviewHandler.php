<?php

declare(strict_types=1);

namespace App\Reporting\Application\FunctionOverview;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\StaffAvatarEntry;
use App\Contracts\Identity\StaffAvatarLookupInterface;
use App\Contracts\Security\RegionalLeadScopeLookupInterface;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\KitaAdditionalRole;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffEmploymentResolver;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;

final readonly class BuildFunctionOverviewHandler
{
    public const string CODE_FLAG_HOMEOFFICE = 'sys_homeoffice';
    public const string CODE_FLAG_KEY_HOLDER = 'sys_key_holder';
    private const string LABEL_FLAG_HOMEOFFICE = 'Homeoffice / Telearbeit';
    private const string LABEL_FLAG_KEY_HOLDER = 'Schluesselberechtigung';

    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private CarrierDirectoryInterface $carrierDirectory,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private ClockInterface $clock,
        private ReportingAccessPolicy $accessPolicy,
        private RegionalLeadScopeLookupInterface $regionalLeadScopeLookup,
        private StaffAvatarLookupInterface $staffAvatarLookup,
        private ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private StaffEmploymentResolver $employmentResolver = new StaffEmploymentResolver(),
    ) {
    }

    public function handle(BuildFunctionOverviewQuery $query): FunctionOverviewView
    {
        $resolvedScope = $this->resolveScope($query);
        $scopedFacilities = $resolvedScope['facilities'];
        $today = $this->clock->today();
        $currentYear = (int) $today->format('Y');

        /** @var array<string, FacilitySummary> $allowedById */
        $allowedById = [];
        foreach ($scopedFacilities as $facility) {
            $allowedById[$facility->id->toString()] = $facility;
        }

        $selectedFacilityIds = [];
        if ($query->scope !== FunctionOverviewScope::Facility) {
            foreach ($query->requestedFacilityIds as $rawFacilityId) {
                $trimmed = trim($rawFacilityId);
                if ($trimmed !== '' && isset($allowedById[$trimmed])) {
                    $selectedFacilityIds[$trimmed] = $trimmed;
                }
            }
        }
        $selectedFacilityIdList = array_values($selectedFacilityIds);

        $activeFacilities = $selectedFacilityIdList !== []
            ? array_values(array_filter(
                $scopedFacilities,
                static fn (FacilitySummary $f): bool => isset($selectedFacilityIds[$f->id->toString()]),
            ))
            : $scopedFacilities;

        $availableFacilityOptions = array_map(
            static fn (FacilitySummary $f): FacilityFilterOptionView => new FacilityFilterOptionView(
                id: $f->id->toString(),
                name: $f->name,
                selected: isset($selectedFacilityIds[$f->id->toString()]),
            ),
            $scopedFacilities,
        );

        // 1. Discover available functions from built-in roles, built-in flags, and scoped facility custom catalogs
        /** @var array<string, string> $functionLabels */
        $functionLabels = [];
        foreach (KitaAdditionalRole::cases() as $builtInRole) {
            $functionLabels[$builtInRole->value] = $builtInRole->label();
        }
        $functionLabels[self::CODE_FLAG_HOMEOFFICE] = self::LABEL_FLAG_HOMEOFFICE;
        $functionLabels[self::CODE_FLAG_KEY_HOLDER] = self::LABEL_FLAG_KEY_HOLDER;

        foreach ($scopedFacilities as $facility) {
            foreach ($facility->customKitaRoles as $customRole) {
                $functionLabels[$customRole->code] ??= $customRole->name;
            }
        }

        // 2. Collect active staff assignments across active facilities
        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);

        /**
         * @var array<string, array<string, array{
         *     staffId: string,
         *     displayName: string,
         *     facilityId: string,
         *     facilityName: string,
         *     validUntilIso: ?string,
         *     isExpired: bool,
         *     isExpiringSoon: bool,
         * }>> $membersByFunction
         */
        $membersByFunction = [];

        foreach ($activeFacilities as $facility) {
            $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
            $snapshot = $resolver->resolveForYear($facility, $areas, $currentYear);
            if ($snapshot === null) {
                continue;
            }

            foreach ($snapshot->customKitaRoles as $customRole) {
                $functionLabels[$customRole->code] ??= $customRole->name;
            }

            $facilityIdString = $facility->id->toString();

            foreach ($snapshot->staffMembers as $staff) {
                if (!$this->employmentResolver->isEmployedAndActiveOnDate($staff, $today)) {
                    continue;
                }

                if (!$this->accessPolicy->canIncludeStaffInFunctionOverview($query->actor, $staff)) {
                    continue;
                }

                $staffIdString = $staff->id->toString();

                foreach ($staff->kitaRoles as $assignment) {
                    $code = $assignment->roleCode;
                    $functionLabels[$code] ??= $assignment->roleLabel;

                    $membersByFunction[$code][$staffIdString] = [
                        'staffId' => $staffIdString,
                        'displayName' => $staff->displayName,
                        'facilityId' => $facilityIdString,
                        'facilityName' => $facility->name,
                        'validUntilIso' => $assignment->validUntil,
                        'isExpired' => $assignment->isExpiredOn($today),
                        'isExpiringSoon' => $assignment->isExpiringSoonOn($today),
                    ];
                }

                if ($staff->remoteWorkAllowed) {
                    $membersByFunction[self::CODE_FLAG_HOMEOFFICE][$staffIdString] = [
                        'staffId' => $staffIdString,
                        'displayName' => $staff->displayName,
                        'facilityId' => $facilityIdString,
                        'facilityName' => $facility->name,
                        'validUntilIso' => null,
                        'isExpired' => false,
                        'isExpiringSoon' => false,
                    ];
                }

                if ($staff->isKeyHolder) {
                    $membersByFunction[self::CODE_FLAG_KEY_HOLDER][$staffIdString] = [
                        'staffId' => $staffIdString,
                        'displayName' => $staff->displayName,
                        'facilityId' => $facilityIdString,
                        'facilityName' => $facility->name,
                        'validUntilIso' => null,
                        'isExpired' => false,
                        'isExpiringSoon' => false,
                    ];
                }
            }
        }

        // 3. Sort function catalog predictably (German umlaut-safe, case-insensitive)
        $sortedCodes = array_keys($functionLabels);
        usort(
            $sortedCodes,
            static fn (string $a, string $b): int => self::compareLabels($functionLabels[$a], $functionLabels[$b]),
        );

        // 4. Resolve selected functions
        if (!$query->filterSubmitted && $query->requestedFunctionCodes === []) {
            $selectedFunctionCodeSet = array_fill_keys($sortedCodes, true);
        } else {
            $selectedFunctionCodeSet = [];
            foreach ($query->requestedFunctionCodes as $rawCode) {
                $trimmed = trim($rawCode);
                if ($trimmed !== '' && isset($functionLabels[$trimmed])) {
                    $selectedFunctionCodeSet[$trimmed] = true;
                }
            }
        }

        $selectedFunctionCodes = array_values(array_filter(
            $sortedCodes,
            static fn (string $code): bool => isset($selectedFunctionCodeSet[$code]),
        ));

        // 5. Batch-resolve avatars ONLY when showPhotos=true
        /** @var array<string, StaffAvatarEntry> $avatarsByStaffId */
        $avatarsByStaffId = [];
        if ($query->showPhotos && $activeFacilities !== [] && $selectedFunctionCodes !== []) {
            $activeFacilityIds = array_map(
                static fn (FacilitySummary $f): FacilityId => $f->id,
                $activeFacilities,
            );
            $avatarsByStaffId = $this->staffAvatarLookup->findByFacilityIds(
                $activeFacilityIds,
                $query->includeAvatarDataUris,
            );
        }

        // 6. Build options & sorted groups
        $availableFunctionOptions = [];
        foreach ($sortedCodes as $code) {
            $availableFunctionOptions[] = new FunctionOptionView(
                code: $code,
                label: $functionLabels[$code],
                selected: isset($selectedFunctionCodeSet[$code]),
                memberCount: isset($membersByFunction[$code]) ? count($membersByFunction[$code]) : 0,
                isBuiltInFlag: $code === self::CODE_FLAG_HOMEOFFICE || $code === self::CODE_FLAG_KEY_HOLDER,
            );
        }

        $groups = [];
        $totalMatchedAssignments = 0;

        foreach ($selectedFunctionCodes as $code) {
            $rawMembers = array_values($membersByFunction[$code] ?? []);
            usort(
                $rawMembers,
                static function (array $a, array $b): int {
                    $byName = self::compareLabels($a['displayName'], $b['displayName']);
                    if ($byName !== 0) {
                        return $byName;
                    }

                    $byFacility = self::compareLabels($a['facilityName'], $b['facilityName']);
                    if ($byFacility !== 0) {
                        return $byFacility;
                    }

                    return strcmp($a['staffId'], $b['staffId']);
                },
            );

            $memberViews = [];
            foreach ($rawMembers as $item) {
                $avatar = $query->showPhotos ? ($avatarsByStaffId[$item['staffId']] ?? null) : null;
                $memberViews[] = new FunctionOverviewMemberView(
                    staffId: $item['staffId'],
                    displayName: $item['displayName'],
                    initials: self::computeInitials($item['displayName']),
                    facilityId: $item['facilityId'],
                    facilityName: $item['facilityName'],
                    validUntilIso: $item['validUntilIso'],
                    validUntilGerman: self::formatIsoToGerman($item['validUntilIso']),
                    isExpired: $item['isExpired'],
                    isExpiringSoon: $item['isExpiringSoon'],
                    avatarUrl: $avatar?->avatarUrl,
                    avatarDataUri: $avatar?->dataUri,
                );
            }

            $totalMatchedAssignments += count($memberViews);
            $groups[] = new FunctionOverviewGroupView(
                code: $code,
                label: $functionLabels[$code],
                members: $memberViews,
            );
        }

        $isPlanerAreaScoped = $query->scope === FunctionOverviewScope::Facility
            && $query->actor->highestRole() === UserRole::Planer
            && $query->actor->getAllowedAreaIds() !== [];

        return new FunctionOverviewView(
            scope: $query->scope,
            title: $resolvedScope['title'],
            subtitle: $resolvedScope['subtitle'],
            facilityId: $resolvedScope['facilityId'],
            facilityName: $resolvedScope['facilityName'],
            carrierId: $resolvedScope['carrierId'],
            carrierName: $resolvedScope['carrierName'],
            asOfDateGerman: $today->format('d.m.Y'),
            planningYear: $currentYear,
            showsFacilityColumn: $query->scope !== FunctionOverviewScope::Facility,
            showsFacilityFilter: $query->scope !== FunctionOverviewScope::Facility && count($scopedFacilities) > 1,
            showPhotos: $query->showPhotos,
            filterSubmitted: $query->filterSubmitted,
            availableFacilities: $availableFacilityOptions,
            selectedFacilityIds: $selectedFacilityIdList,
            availableFunctions: $availableFunctionOptions,
            selectedFunctionCodes: $selectedFunctionCodes,
            groups: $groups,
            totalMatchedAssignments: $totalMatchedAssignments,
            scopedFacilityCount: count($scopedFacilities),
            activeFacilityCount: count($activeFacilities),
            isPlanerAreaScoped: $isPlanerAreaScoped,
        );
    }

    /**
     * @return array{
     *     facilities: list<FacilitySummary>,
     *     title: string,
     *     subtitle: string,
     *     facilityId: ?string,
     *     facilityName: ?string,
     *     carrierId: ?string,
     *     carrierName: ?string,
     * }
     */
    private function resolveScope(BuildFunctionOverviewQuery $query): array
    {
        if ($query->scope === FunctionOverviewScope::Facility) {
            if ($query->facilityId === null) {
                throw new ReportingFacilityNotFoundException('Einrichtung wurde nicht gefunden.');
            }

            $facility = $this->facilityDirectory->findSummaryById($query->facilityId);
            if (!$this->accessPolicy->canViewFacilityFunctions($query->actor, $query->facilityId, $facility?->carrierId)) {
                throw new ReportingAccessDeniedException('Keine Berechtigung fuer die Funktionsuebersicht dieser Einrichtung.');
            }

            if ($facility === null) {
                throw new ReportingFacilityNotFoundException('Einrichtung wurde nicht gefunden.');
            }

            $carrier = $facility->carrierId !== null
                ? $this->carrierDirectory->findById($facility->carrierId)
                : null;

            return [
                'facilities' => [$facility],
                'title' => 'Funktionsuebersicht: '.$facility->name,
                'subtitle' => $facility->name,
                'facilityId' => $facility->id->toString(),
                'facilityName' => $facility->name,
                'carrierId' => $facility->carrierId?->toString(),
                'carrierName' => $carrier?->name,
            ];
        }

        if ($query->scope === FunctionOverviewScope::Regional) {
            if (!$this->accessPolicy->canViewRegionalFunctions($query->actor)) {
                throw new ReportingAccessDeniedException('Keine Berechtigung fuer die regionale Funktionsuebersicht.');
            }

            $actorCarrierId = $query->actor->carrierId();
            if ($actorCarrierId === null) {
                throw new ReportingAccessDeniedException('Keine Organisation fuer die Regionalleitung zugeordnet.');
            }

            $assignedIds = $this->regionalLeadScopeLookup->findAssignedFacilityIds($query->actor->getActorUserId());
            $assignedLookup = [];
            foreach ($assignedIds as $assignedId) {
                $assignedLookup[$assignedId->toString()] = true;
            }

            $carrierFacilities = $this->facilityDirectory->findSummariesByCarrierId($actorCarrierId);
            $regionalFacilities = array_values(array_filter(
                $carrierFacilities,
                static fn (FacilitySummary $f): bool => isset($assignedLookup[$f->id->toString()]),
            ));
            usort(
                $regionalFacilities,
                static fn (FacilitySummary $a, FacilitySummary $b): int => self::compareLabels($a->name, $b->name),
            );

            $carrier = $this->carrierDirectory->findById($actorCarrierId);

            return [
                'facilities' => $regionalFacilities,
                'title' => 'Funktionsuebersicht (Region)',
                'subtitle' => $carrier !== null ? 'Region - '.$carrier->name : 'Region',
                'facilityId' => null,
                'facilityName' => null,
                'carrierId' => $actorCarrierId->toString(),
                'carrierName' => $carrier?->name,
            ];
        }

        if ($query->carrierId === null) {
            throw new ReportingFacilityNotFoundException('Organisation wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canViewCarrierFunctions($query->actor, $query->carrierId)) {
            throw new ReportingAccessDeniedException('Keine Berechtigung fuer die organisationsweite Funktionsuebersicht.');
        }

        $carrier = $this->carrierDirectory->findById($query->carrierId);
        if ($carrier === null) {
            throw new ReportingFacilityNotFoundException('Organisation wurde nicht gefunden.');
        }

        $carrierFacilities = $this->facilityDirectory->findSummariesByCarrierId($query->carrierId);
        usort(
            $carrierFacilities,
            static fn (FacilitySummary $a, FacilitySummary $b): int => self::compareLabels($a->name, $b->name),
        );

        return [
            'facilities' => $carrierFacilities,
            'title' => 'Funktionsuebersicht: '.$carrier->name,
            'subtitle' => $carrier->name,
            'facilityId' => null,
            'facilityName' => null,
            'carrierId' => $carrier->id->toString(),
            'carrierName' => $carrier->name,
        ];
    }

    public static function computeInitials(string $displayName): string
    {
        $trimmed = trim($displayName);
        if ($trimmed === '') {
            return '?';
        }

        $parts = preg_split('/\s+/u', $trimmed);
        if (is_array($parts) && count($parts) >= 2) {
            $first = mb_substr($parts[0], 0, 1);
            $last = mb_substr($parts[count($parts) - 1], 0, 1);

            return mb_strtoupper($first.$last);
        }

        return mb_strtoupper(mb_substr($trimmed, 0, 2));
    }

    private static function formatIsoToGerman(?string $isoDate): ?string
    {
        if ($isoDate === null || $isoDate === '') {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate);
        if ($parsed === false) {
            return $isoDate;
        }

        return $parsed->format('d.m.Y');
    }

    private static function compareLabels(string $a, string $b): int
    {
        return strnatcasecmp(self::normalizeForSort($a), self::normalizeForSort($b));
    }

    private static function normalizeForSort(string $value): string
    {
        $lower = mb_strtolower($value);

        return strtr($lower, [
            'ä' => 'ae',
            'ö' => 'oe',
            'ü' => 'ue',
            'ß' => 'ss',
        ]);
    }
}
