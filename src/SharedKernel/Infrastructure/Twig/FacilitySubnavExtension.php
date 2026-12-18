<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Twig;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class FacilitySubnavExtension extends AbstractExtension
{
    public function __construct(
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('facility_subnav_context', $this->buildContext(...)),
        ];
    }

    public function buildContext(string $facilityId): FacilitySubnavContext
    {
        $trimmedId = trim($facilityId);
        if ($trimmedId === '') {
            return FacilitySubnavContext::empty('');
        }

        try {
            $parsedId = FacilityId::fromString($trimmedId);
        } catch (\InvalidArgumentException) {
            return FacilitySubnavContext::empty($trimmedId);
        }

        $actor = $this->actorProvider->getCurrentActor();
        if ($actor === null || !$actor->isActive()) {
            return FacilitySubnavContext::empty($parsedId->toString());
        }

        $facility = $this->facilityDirectory->findSummaryById($parsedId);
        if ($facility === null) {
            return FacilitySubnavContext::empty($parsedId->toString());
        }

        $subject = FacilityAccessSubject::fromSummary($facility);
        $isDatabaseMode = $facility->storageMode === FacilityStorageMode::Database;
        $isFileZipMode = $facility->storageMode === FacilityStorageMode::FileZip;

        $canViewFacility = $this->authorizationChecker->isGranted(Permission::FacilityView->value, $subject);
        $canEditSchedule = $this->authorizationChecker->isGranted(Permission::ScheduleEdit->value, $subject)
            || ($canViewFacility && $actor->hasEffectivePermission(Permission::ScheduleEdit));
        $canClockOwn = $this->authorizationChecker->isGranted(Permission::TimeTrackingClockOwn->value, $subject);
        $canViewAllTimeTracking = $this->authorizationChecker->isGranted(Permission::TimeTrackingViewAll->value, $subject);
        $showTimeTrackingOverviewOnly = !$canClockOwn
            && $canViewAllTimeTracking
            && (
                $actor->highestRole() !== UserRole::Planer
                || $this->authorizationChecker->isGranted(Permission::TimeTrackingEditRetroactive->value, $subject)
            );
        $timeTrackingAvailable = $facility->timeTrackingEnabled && $isDatabaseMode;

        return new FacilitySubnavContext(
            facilityId: $facility->id->toString(),
            dashboard: $canViewFacility,
            schedule: $canViewFacility,
            scheduleReleases: $canViewFacility && $canEditSchedule,
            changes: $canViewFacility && $isDatabaseMode,
            myEvents: $isDatabaseMode
                && $this->authorizationChecker->isGranted(Permission::DayEventSubmitOwn->value, $subject),
            timeTracking: $timeTrackingAvailable && ($canClockOwn || $showTimeTrackingOverviewOnly),
            timeTrackingOverviewOnly: $timeTrackingAvailable && $showTimeTrackingOverviewOnly,
            overtimeCredits: $this->authorizationChecker->isGranted(Permission::OvertimeCreditManage->value, $subject),
            reports: $canViewFacility,
            requests: $this->authorizationChecker->isGranted(Permission::AbsenceRequestSubmitOwn->value, $subject)
                || $this->authorizationChecker->isGranted(Permission::AbsenceRequestManage->value, $subject),
            automation: $actor->highestRole() !== UserRole::Mitarbeiter
                && (
                    $canEditSchedule
                    || $this->authorizationChecker->isGranted(Permission::ScheduleViewSensitive->value, $subject)
                ),
            staff: $this->authorizationChecker->isGranted(Permission::StaffViewPlanningData->value, $subject)
                || $this->authorizationChecker->isGranted(Permission::StaffViewSensitiveData->value, $subject),
            workspace: $isFileZipMode
                && (
                    $this->authorizationChecker->isGranted(Permission::FacilitySwitchStorageMode->value, $subject)
                    || $canEditSchedule
                ),
            accounts: $this->authorizationChecker->isGranted(Permission::AccountManageFacilityUsers->value, $subject)
                || $this->authorizationChecker->isGranted(Permission::AccountManageLeitung->value, $subject),
            settings: $this->authorizationChecker->isGranted(Permission::FacilityManageSettings->value, $subject),
        );
    }
}
