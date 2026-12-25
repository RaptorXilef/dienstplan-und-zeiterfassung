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
use App\Facility\Application\Port\ScheduleCodeTemplateRepositoryInterface;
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
        return array_map(
            $this->toSummary(...),
            $this->facilityRepository->findAllOrdered(),
        );
    }

    public function findSummariesByCarrierId(CarrierId $carrierId): array
    {
        return array_map(
            $this->toSummary(...),
            $this->facilityRepository->findByCarrierId($carrierId),
        );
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

    private function toSummary(FacilityEntity $facility): FacilitySummary
    {
        $carrierId = $facility->getCarrierId();
        $carrier = ($carrierId !== null && $this->carrierRepository !== null)
            ? $this->carrierRepository->findById($carrierId)
            : null;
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

        $carrierScheduleCodes = ($carrierId !== null && $this->scheduleCodeRepository !== null)
            ? array_map(
                static fn (ScheduleCodeTemplateEntity $entity): ScheduleCodeDefinition => $entity->toDefinition(),
                $this->scheduleCodeRepository->findByCarrierId($carrierId),
            )
            : [];

        $facilityScheduleCodes = $this->scheduleCodeRepository !== null
            ? array_map(
                static fn (ScheduleCodeTemplateEntity $entity): ScheduleCodeDefinition => $entity->toDefinition(),
                $this->scheduleCodeRepository->findByFacilityId($facility->getId()),
            )
            : [];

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
            typeLabel: $this->facilityTypeDirectory->resolveLabel($facility->getType()),
            customQualifications: $facility->getCustomQualifications(),
            customKitaRoles: $facility->getCustomKitaRoles(),
            employeesCanViewTeamSchedule: $facility->employeesCanViewTeamSchedule(),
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
        );
    }
}
