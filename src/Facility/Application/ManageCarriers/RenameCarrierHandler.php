<?php

declare(strict_types=1);

namespace App\Facility\Application\ManageCarriers;

use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\SharedKernel\Domain\SchedulePublishEmailScope;

final readonly class RenameCarrierHandler
{
    public function __construct(
        private CarrierRepositoryInterface $carrierRepository,
    ) {
    }

    public function handle(RenameCarrierCommand $command): CarrierEntity
    {
        $carrier = $this->carrierRepository->findById($command->carrierId);
        if ($carrier === null) {
            throw CarrierNotFoundException::withId($command->carrierId);
        }

        if ($command->updateLoginDomain) {
            $normalizedShortCode = CarrierEntity::normalizeShortCode($command->shortCode);
            if ($normalizedShortCode !== null) {
                $existing = $this->carrierRepository->findByShortCode($normalizedShortCode);
                if ($existing !== null && !$existing->getId()->equals($carrier->getId())) {
                    throw new \InvalidArgumentException(sprintf('Das Traegerkuerzel "%s" wird bereits von einem anderen Traeger verwendet.', $normalizedShortCode));
                }
            }

            $carrier->updateDetails(
                name: $command->name,
                shortCode: $normalizedShortCode,
                loginDomainSuffix: $command->loginDomainSuffix,
                kioskPinRetentionDays: $command->kioskPinRetentionDays,
                updateKioskPinRetention: $command->updateKioskPinRetention,
                annualSummaryCutoffDate: $command->annualSummaryCutoffDate,
                updateAnnualSummaryCutoff: $command->updateAnnualSummaryCutoff,
                schedulePublishEmailScope: $command->schedulePublishEmailScope,
                allowFacilityScheduleEmailScopeOverride: $command->allowFacilityScheduleEmailScopeOverride,
                updateSchedulePublishEmailPolicy: $command->updateSchedulePublishEmailPolicy,
                defaultMaxKarenzDaysPerYear: $command->defaultMaxKarenzDaysPerYear,
                updateDefaultMaxKarenzDays: $command->updateDefaultMaxKarenzDays,
                defaultAzvEnabled: $command->defaultAzvEnabled,
                defaultRtEnabled: $command->defaultRtEnabled,
                defaultBuEnabled: $command->defaultBuEnabled,
                updateDefaultOptionalAbsences: $command->updateDefaultOptionalAbsences,
                allowSystemMailFallback: $command->allowSystemMailFallback,
                updateAllowSystemMailFallback: $command->updateAllowSystemMailFallback,
                termOrgSingular: $command->termOrgSingular,
                termOrgPlural: $command->termOrgPlural,
                termRegionSingular: $command->termRegionSingular,
                termRegionPlural: $command->termRegionPlural,
                termUnitSingular: $command->termUnitSingular,
                termUnitPlural: $command->termUnitPlural,
                updateTerminology: $command->updateTerminology,
            );
        } else {
            $carrier->rename($command->name);
            if ($command->updateKioskPinRetention) {
                $carrier->setKioskPinRetentionDays($command->kioskPinRetentionDays);
            }
            if ($command->updateAnnualSummaryCutoff && $command->annualSummaryCutoffDate !== null) {
                $carrier->setAnnualSummaryCutoffDate($command->annualSummaryCutoffDate);
            }
            if ($command->updateSchedulePublishEmailPolicy) {
                $carrier->setSchedulePublishEmailPolicy(
                    scope: $command->schedulePublishEmailScope ?? SchedulePublishEmailScope::OwnOnly,
                    allowFacilityOverride: $command->allowFacilityScheduleEmailScopeOverride,
                );
            }
            if ($command->updateDefaultMaxKarenzDays) {
                $carrier->setDefaultMaxKarenzDaysPerYear($command->defaultMaxKarenzDaysPerYear);
            }
            if ($command->updateDefaultOptionalAbsences) {
                $carrier->setDefaultOptionalAbsencesEnabled(
                    azvEnabled: $command->defaultAzvEnabled,
                    rtEnabled: $command->defaultRtEnabled,
                    buEnabled: $command->defaultBuEnabled,
                );
            }
            if ($command->updateAllowSystemMailFallback) {
                $carrier->setSystemMailFallbackAllowed($command->allowSystemMailFallback);
            }
            if ($command->updateTerminology) {
                $carrier->setTerminologyOverrides(
                    orgSingular: $command->termOrgSingular,
                    orgPlural: $command->termOrgPlural,
                    regionSingular: $command->termRegionSingular,
                    regionPlural: $command->termRegionPlural,
                    unitSingular: $command->termUnitSingular,
                    unitPlural: $command->termUnitPlural,
                );
            }
        }

        $this->carrierRepository->save($carrier);

        return $carrier;
    }
}
