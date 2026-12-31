<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Persistence;

use App\Contracts\Facility\BreakCalculationSetting;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Facility\FacilityTypeDirectoryInterface;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Application\Port\FacilityTypeRepositoryInterface;
use App\Facility\Application\Port\ScheduleCodeTemplateRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityAreaEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Facility\Infrastructure\Persistence\Entity\ScheduleCodeTemplateEntity;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\SchedulePublishEmailScope;

final readonly class DoctrineFacilityDirectory implements FacilityDirectoryInterface
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private FacilityTypeDirectoryInterface $facilityTypeDirectory,
        private ?CarrierRepositoryInterface $carrierRepository = null,
        private ?ScheduleCodeTemplateRepositoryInterface $scheduleCodeRepository = null,
        private ?FacilityTypeRepositoryInterface $facilityTypeRepository = null,
    ) {
    }

    public function findSummaryById(FacilityId $facilityId): ?FacilitySummary
    {
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            return null;
        }

        return $this->toSummary($facility);
    }

    public function findByKioskCode(string $code): ?FacilitySummary
    {
        $facility = $this->facilityRepository->findByKioskCode($code);
        if ($facility === null) {
            return null;
        }

        return $this->toSummary($facility);
    }

    public function findAllSummaries(): array
    {
        return $this->toSummaries($this->facilityRepository->findAllOrdered());
    }

    public function findSummariesByCarrierId(CarrierId $carrierId): array
    {
        return $this->toSummaries($this->facilityRepository->findByCarrierId($carrierId));
    }

    public function findAreasByFacilityId(FacilityId $facilityId): array
    {
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            return [];
        }

        return array_map(
            static fn (FacilityAreaEntity $area): FacilityAreaSummary => new FacilityAreaSummary(
                id: $area->getId(),
                facilityId: $facility->getId(),
                name: $area->getName(),
                sortOrder: $area->getSortOrder(),
            ),
            $facility->getAreas(),
        );
    }

    /**
     * Batch-hydrates FacilitySummary DTOs in O(1) queries (prevents N+1 across navigation & list views).
     *
     * @param list<FacilityEntity> $facilities
     *
     * @return list<FacilitySummary>
     */
    private function toSummaries(array $facilities): array
    {
        if ($facilities === []) {
            return [];
        }

        /** @var array<string, CarrierEntity> $carriersById */
        $carriersById = [];
        if ($this->carrierRepository !== null) {
            foreach ($this->carrierRepository->findAllOrdered() as $carrier) {
                $carriersById[$carrier->getIdString()] = $carrier;
            }
        }

        /** @var array<string, string> $typeLabelsByCode */
        $typeLabelsByCode = [];
        if ($this->facilityTypeRepository !== null) {
            foreach ($this->facilityTypeRepository->findAllOrdered() as $facilityType) {
                $typeLabelsByCode[strtolower($facilityType->getCode())] = $facilityType->getName();
            }
        } else {
            foreach ($this->facilityTypeDirectory->listAll() as $facilityType) {
                $typeLabelsByCode[strtolower($facilityType->code)] = $facilityType->name;
            }
        }

        /** @var array<string, CarrierId> $distinctCarrierIds */
        $distinctCarrierIds = [];
        /** @var list<FacilityId> $facilityIds */
        $facilityIds = [];
        foreach ($facilities as $facility) {
            $facilityIds[] = $facility->getId();
            $cid = $facility->getCarrierId();
            if ($cid !== null) {
                $distinctCarrierIds[$cid->toString()] = $cid;
            }
        }

        /** @var array<string, list<ScheduleCodeDefinition>> $carrierCodesById */
        $carrierCodesById = [];
        /** @var array<string, list<ScheduleCodeDefinition>> $facilityCodesById */
        $facilityCodesById = [];
        if ($this->scheduleCodeRepository !== null) {
            foreach ($this->scheduleCodeRepository->findByCarrierIds(array_values($distinctCarrierIds)) as $cidStr => $entities) {
                $carrierCodesById[$cidStr] = array_map(
                    static fn (ScheduleCodeTemplateEntity $entity): ScheduleCodeDefinition => $entity->toDefinition(),
                    $entities,
                );
            }
            foreach ($this->scheduleCodeRepository->findByFacilityIds($facilityIds) as $fidStr => $entities) {
                $facilityCodesById[$fidStr] = array_map(
                    static fn (ScheduleCodeTemplateEntity $entity): ScheduleCodeDefinition => $entity->toDefinition(),
                    $entities,
                );
            }
        }

        return array_map(
            fn (FacilityEntity $facility): FacilitySummary => $this->toSummary(
                facility: $facility,
                preloadedCarriersById: $carriersById,
                preloadedTypeLabelsByCode: $typeLabelsByCode,
                preloadedCarrierCodesById: $carrierCodesById,
                preloadedFacilityCodesById: $facilityCodesById,
            ),
            $facilities,
        );
    }

    /**
     * @param array<string, CarrierEntity>|null                $preloadedCarriersById
     * @param array<string, string>|null                       $preloadedTypeLabelsByCode
     * @param array<string, list<ScheduleCodeDefinition>>|null $preloadedCarrierCodesById
     * @param array<string, list<ScheduleCodeDefinition>>|null $preloadedFacilityCodesById
     */
    private function toSummary(
        FacilityEntity $facility,
        ?array $preloadedCarriersById = null,
        ?array $preloadedTypeLabelsByCode = null,
        ?array $preloadedCarrierCodesById = null,
        ?array $preloadedFacilityCodesById = null,
    ): FacilitySummary {
        $carrierId = $facility->getCarrierId();
        if ($carrierId === null) {
            $carrier = null;
        } elseif ($preloadedCarriersById !== null) {
            $carrier = $preloadedCarriersById[$carrierId->toString()] ?? null;
        } elseif ($this->carrierRepository !== null) {
            $carrier = $this->carrierRepository->findById($carrierId);
        } else {
            $carrier = null;
        }
        $carrierCutoff = $carrier?->getAnnualSummaryCutoffDate();
        $facilityCutoffOverride = $facility->getAnnualSummaryCutoffOverride();
        $effectiveCutoff = $facilityCutoffOverride ?? $carrierCutoff ?? AnnualCutoffDate::calendarYear();

        $carrierEmailScope = $carrier?->getSchedulePublishEmailScope();
        $allowFacilityEmailScopeOverride = $carrier?->allowFacilityScheduleEmailScopeOverride() ?? true;
        $facilityEmailScopeOverride = $facility->getSchedulePublishEmailScopeOverride();
        $effectiveEmailScope = SchedulePublishEmailScope::resolveEffectiveSchedulePublishEmailScope(
            carrierScope: $carrierEmailScope,
            allowFacilityOverride: $allowFacilityEmailScopeOverride,
            facilityOverride: $facilityEmailScopeOverride,
        );
        $isEmailScopeOverridden = SchedulePublishEmailScope::isFacilityOverrideActive(
            carrierScope: $carrierEmailScope,
            allowFacilityOverride: $allowFacilityEmailScopeOverride,
            facilityOverride: $facilityEmailScopeOverride,
        );

        if ($carrierId === null) {
            $carrierScheduleCodes = [];
        } elseif ($preloadedCarrierCodesById !== null) {
            $carrierScheduleCodes = $preloadedCarrierCodesById[$carrierId->toString()] ?? [];
        } elseif ($this->scheduleCodeRepository !== null) {
            $carrierScheduleCodes = array_map(
                static fn (ScheduleCodeTemplateEntity $entity): ScheduleCodeDefinition => $entity->toDefinition(),
                $this->scheduleCodeRepository->findByCarrierId($carrierId),
            );
        } else {
            $carrierScheduleCodes = [];
        }

        if ($preloadedFacilityCodesById !== null) {
            $facilityScheduleCodes = $preloadedFacilityCodesById[$facility->getIdString()] ?? [];
        } elseif ($this->scheduleCodeRepository !== null) {
            $facilityScheduleCodes = array_map(
                static fn (ScheduleCodeTemplateEntity $entity): ScheduleCodeDefinition => $entity->toDefinition(),
                $this->scheduleCodeRepository->findByFacilityId($facility->getId()),
            );
        } else {
            $facilityScheduleCodes = [];
        }

        $normalizedType = strtolower($facility->getType());
        $typeLabel = ($preloadedTypeLabelsByCode !== null && isset($preloadedTypeLabelsByCode[$normalizedType]))
            ? $preloadedTypeLabelsByCode[$normalizedType]
            : $this->facilityTypeDirectory->resolveLabel($facility->getType());

        $carrierMaxKarenz = $carrier?->getDefaultMaxKarenzDaysPerYear();
        $facilityMaxKarenzOverride = $facility->getMaxKarenzDaysPerYearOverride();
        $effectiveMaxKarenz = $facilityMaxKarenzOverride ?? $carrierMaxKarenz ?? FacilityEntity::DEFAULT_MAX_KARENZ_DAYS_PER_YEAR;

        $carrierAzv = $carrier?->isDefaultAzvEnabled();
        $carrierRt = $carrier?->isDefaultRtEnabled();
        $carrierBu = $carrier?->isDefaultBuEnabled();
        $facilityAzvOverride = $facility->getAzvEnabledOverride();
        $facilityRtOverride = $facility->getRtEnabledOverride();
        $facilityBuOverride = $facility->getBuEnabledOverride();
        $effectiveAzv = $facilityAzvOverride ?? $carrierAzv ?? true;
        $effectiveRt = $facilityRtOverride ?? $carrierRt ?? true;
        $effectiveBu = $facilityBuOverride ?? $carrierBu ?? true;

        return new FacilitySummary(
            id: $facility->getId(),
            name: $facility->getName(),
            type: $facility->getType(),
            planningYear: $facility->getPlanningYear(),
            breakCalculationSetting: BreakCalculationSetting::tryFrom($facility->getBreakCalculationMode())
                ?? BreakCalculationSetting::MinuteExact,
            defaultViewDetailLevel: $facility->getDefaultViewDetailLevel(),
            keywordColorGroups: $facility->getKeywordColorGroups(),
            carrierId: $carrierId,
            timeTrackingEnabled: $facility->isTimeTrackingEnabled(),
            overtimeCalculationSource: $facility->getOvertimeCalculationSource(),
            autoApproveHourlyOvertimeReduction: $facility->isAutoApproveHourlyOvertimeReduction(),
            punchDeviationPromptThresholdMinutes: $facility->getPunchDeviationPromptThresholdMinutes(),
            breakGracePeriodMinutes: $facility->getBreakGracePeriodMinutes(),
            alertWindowDays: $facility->getAlertWindowDays(),
            breakWarningAlertThresholdCount: $facility->getBreakWarningAlertThresholdCount(),
            spontaneousOvertimeAlertThresholdMinutes: $facility->getSpontaneousOvertimeAlertThresholdMinutes(),
            typeLabel: $typeLabel,
            customQualifications: $facility->getCustomQualifications(),
            customKitaRoles: $facility->getCustomKitaRoles(),
            employeesCanViewTeamSchedule: $facility->employeesCanViewTeamSchedule(),
            employeesCanViewLivePresence: $facility->employeesCanViewLivePresence(),
            kioskCardSortOrder: $facility->getKioskCardSortOrder(),
            kioskPinRetentionDays: $facility->getKioskPinRetentionDays(),
            kioskCode: $facility->getKioskCode(),
            kioskIdleTimeoutSecondsOverride: $facility->getKioskIdleTimeoutSecondsOverride(),
            annualSummaryCutoffDate: $effectiveCutoff,
            annualSummaryCutoffIsOverridden: $facilityCutoffOverride !== null,
            carrierAnnualSummaryCutoffDate: $carrierCutoff,
            effectiveSchedulePublishEmailScope: $effectiveEmailScope,
            carrierSchedulePublishEmailScope: $carrierEmailScope,
            allowFacilityScheduleEmailScopeOverride: $allowFacilityEmailScopeOverride,
            isSchedulePublishEmailScopeOverridden: $isEmailScopeOverridden,
            carrierScheduleCodes: $carrierScheduleCodes,
            facilityScheduleCodes: $facilityScheduleCodes,
            hasFacilityExportPassword: $facility->hasExportZipPassword(),
            hasCarrierExportPassword: $carrier?->hasExportZipPassword() ?? false,
            timeTrackingEnabledFrom: $facility->getTimeTrackingEnabledFrom(),
            effectiveMaxKarenzDaysPerYear: $effectiveMaxKarenz,
            carrierDefaultMaxKarenzDaysPerYear: $carrierMaxKarenz,
            isMaxKarenzDaysOverridden: $facilityMaxKarenzOverride !== null,
            effectiveAzvEnabled: $effectiveAzv,
            effectiveRtEnabled: $effectiveRt,
            effectiveBuEnabled: $effectiveBu,
            carrierDefaultAzvEnabled: $carrierAzv,
            carrierDefaultRtEnabled: $carrierRt,
            carrierDefaultBuEnabled: $carrierBu,
            isAzvEnabledOverridden: $facilityAzvOverride !== null,
            isRtEnabledOverridden: $facilityRtOverride !== null,
            isBuEnabledOverridden: $facilityBuOverride !== null,
            allowSystemMailFallback: $facility->isSystemMailFallbackAllowed(),
            leadApprovalRequired: $carrierId !== null && $facility->isLeadApprovalRequired(),
            hasLogo: $facility->hasLogo(),
            logoUpdatedAt: $facility->getLogoUpdatedAt(),
            eesVisibleToFacilityLead: $facility->isEesVisibleToFacilityLead(),
            shiftTimeTemplates: $facility->getShiftTimeTemplates(),
            ruleTemplates: $facility->getRuleTemplates(),
            defaultTeamPresenceFilter: $facility->getDefaultTeamPresenceFilter(),
        );
    }
}
