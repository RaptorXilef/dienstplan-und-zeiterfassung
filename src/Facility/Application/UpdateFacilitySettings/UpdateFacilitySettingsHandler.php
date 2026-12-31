<?php

declare(strict_types=1);

namespace App\Facility\Application\UpdateFacilitySettings;

use App\Contracts\Reporting\TimesheetSignatureChangeNotifierInterface;
use App\Contracts\Security\IdleTimeoutPolicy;
use App\Contracts\Security\LeadApproverManagerInterface;
use App\Contracts\Security\SystemIdleTimeoutSettingsProviderInterface;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\ManageCarriers\CarrierNotFoundException;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Application\Port\FacilityTypeRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;

final readonly class UpdateFacilitySettingsHandler
{
    public function __construct(
        private FacilityRepositoryInterface $facilityRepository,
        private CarrierRepositoryInterface $carrierRepository,
        private FacilityTypeRepositoryInterface $facilityTypeRepository,
        private ?SystemIdleTimeoutSettingsProviderInterface $idleTimeoutSettingsProvider = null,
        private ?LeadApproverManagerInterface $leadApproverManager = null,
        private ?TimesheetSignatureChangeNotifierInterface $signatureChangeNotifier = null,
    ) {
    }

    public function handle(UpdateFacilitySettingsCommand $command): FacilityEntity
    {
        $facility = $this->facilityRepository->findById($command->facilityId);
        if ($facility === null) {
            throw FacilityNotFoundException::withId($command->facilityId);
        }

        $effectiveCarrierId = $command->updateCarrier ? $command->carrierId : $facility->getCarrierId();
        $effectiveCarrier = $effectiveCarrierId !== null
            ? $this->carrierRepository->findById($effectiveCarrierId)
            : null;

        if ($command->updateCarrier && $command->carrierId !== null && $effectiveCarrier === null) {
            throw CarrierNotFoundException::withId($command->carrierId);
        }

        if (
            $command->updateSchedulePublishEmailScopeOverride
            && $command->schedulePublishEmailScopeOverride !== null
            && $effectiveCarrier !== null
            && !$effectiveCarrier->allowFacilityScheduleEmailScopeOverride()
        ) {
            throw new \InvalidArgumentException(sprintf('Der Versandumfang bei "Freigeben & Benachrichtigen" wird verbindlich durch den Traeger vorgegeben (%s) und kann fuer diese Einrichtung nicht abweichend festgelegt werden.', $effectiveCarrier->getSchedulePublishEmailScope()->label()));
        }

        $facilityType = $this->facilityTypeRepository->findByCode($command->type);
        if ($facilityType === null) {
            throw new \InvalidArgumentException(sprintf('Unbekannter Einrichtungstyp "%s".', $command->type));
        }

        if ($command->updateKioskCode) {
            $normalizedKioskCode = FacilityEntity::normalizeKioskCode($command->kioskCode);
            if ($normalizedKioskCode !== null) {
                $existingByCode = $this->facilityRepository->findByKioskCode($normalizedKioskCode);
                if ($existingByCode !== null && !$existingByCode->getId()->equals($facility->getId())) {
                    throw new \InvalidArgumentException(sprintf('Der Kiosk-Code "%s" wird bereits von einer anderen Einrichtung verwendet.', $normalizedKioskCode));
                }
            }
        }

        if ($command->updateKioskIdleTimeoutSecondsOverride && $command->kioskIdleTimeoutSecondsOverride !== null) {
            $idleSettings = $this->idleTimeoutSettingsProvider?->getSettings() ?? IdleTimeoutPolicy::defaultSettings();
            IdleTimeoutPolicy::assertValidFacilityKioskTimeoutOverride($command->kioskIdleTimeoutSecondsOverride, $idleSettings);
        }

        $beforeName = $facility->getName();
        $beforeBreakMode = $facility->getBreakCalculationMode();
        $beforeTimeTrackingEnabled = $facility->isTimeTrackingEnabled();
        $beforeTimeTrackingFromIso = $facility->getTimeTrackingEnabledFrom()?->format('Y-m-d');
        $beforeCutoff = $facility->getAnnualSummaryCutoffOverride()?->formatGerman();
        $beforeOvertimeSource = $facility->getOvertimeCalculationSource();

        $facility->updateSettings(
            name: $command->name,
            type: $facilityType->getCode(),
            planningYear: $command->planningYear,
            breakCalculationMode: $command->breakCalculationMode,
            defaultViewDetailLevel: $command->defaultViewDetailLevel,
            keywordColorGroups: $command->keywordColorGroups,
            timeTrackingEnabled: $command->timeTrackingEnabled,
            overtimeCalculationSource: $command->overtimeCalculationSource,
            autoApproveHourlyOvertimeReduction: $command->autoApproveHourlyOvertimeReduction,
            punchDeviationPromptThresholdMinutes: $command->punchDeviationPromptThresholdMinutes,
            breakGracePeriodMinutes: $command->breakGracePeriodMinutes,
            alertWindowDays: $command->alertWindowDays,
            breakWarningAlertThresholdCount: $command->breakWarningAlertThresholdCount,
            spontaneousOvertimeAlertThresholdMinutes: $command->spontaneousOvertimeAlertThresholdMinutes,
            employeesCanViewTeamSchedule: $command->employeesCanViewTeamSchedule,
            employeesCanViewLivePresence: $command->employeesCanViewLivePresence,
            kioskCardSortOrder: $command->kioskCardSortOrder,
            kioskPinRetentionDays: $command->kioskPinRetentionDays,
            kioskCode: $command->kioskCode,
            updateKioskCode: $command->updateKioskCode,
            kioskIdleTimeoutSecondsOverride: $command->kioskIdleTimeoutSecondsOverride,
            updateKioskIdleTimeoutSecondsOverride: $command->updateKioskIdleTimeoutSecondsOverride,
            annualSummaryCutoffOverride: $command->annualSummaryCutoffOverride,
            updateAnnualSummaryCutoff: $command->updateAnnualSummaryCutoff,
            schedulePublishEmailScopeOverride: $command->schedulePublishEmailScopeOverride,
            updateSchedulePublishEmailScopeOverride: $command->updateSchedulePublishEmailScopeOverride,
            timeTrackingEnabledFrom: $command->timeTrackingEnabledFrom,
            updateTimeTrackingEnabledFrom: $command->updateTimeTrackingEnabledFrom,
            maxKarenzDaysPerYearOverride: $command->maxKarenzDaysPerYearOverride,
            updateMaxKarenzDaysPerYearOverride: $command->updateMaxKarenzDaysPerYearOverride,
            azvEnabledOverride: $command->azvEnabledOverride,
            updateAzvEnabledOverride: $command->updateAzvEnabledOverride,
            rtEnabledOverride: $command->rtEnabledOverride,
            updateRtEnabledOverride: $command->updateRtEnabledOverride,
            buEnabledOverride: $command->buEnabledOverride,
            updateBuEnabledOverride: $command->updateBuEnabledOverride,
            eesVisibleToFacilityLead: $command->eesVisibleToFacilityLead,
            updateEesVisibleToFacilityLead: $command->updateEesVisibleToFacilityLead,
            defaultTeamPresenceFilter: $command->defaultTeamPresenceFilter,
        );

        $previousCarrierIdString = $facility->getCarrierIdString();
        if ($command->updateCarrier) {
            $facility->assignCarrier($command->carrierId);
        }

        $this->facilityRepository->save($facility);

        $affectsSignedTimesheets = $beforeName !== $facility->getName()
            || $beforeBreakMode !== $facility->getBreakCalculationMode()
            || $beforeTimeTrackingEnabled !== $facility->isTimeTrackingEnabled()
            || $beforeTimeTrackingFromIso !== $facility->getTimeTrackingEnabledFrom()?->format('Y-m-d')
            || $beforeCutoff !== $facility->getAnnualSummaryCutoffOverride()?->formatGerman()
            || $beforeOvertimeSource !== $facility->getOvertimeCalculationSource();

        if ($affectsSignedTimesheets) {
            $this->signatureChangeNotifier?->notifyFacilitySignedMonthsChanged(
                facilityId: $facility->getId(),
                source: 'facility.settings_updated',
            );
        }

        if ($command->updateCarrier && $previousCarrierIdString !== $facility->getCarrierIdString()) {
            $this->leadApproverManager?->clearForFacility($facility->getId());
        }

        return $facility;
    }
}
