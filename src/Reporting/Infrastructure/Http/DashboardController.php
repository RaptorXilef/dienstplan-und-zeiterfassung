<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Reporting\Application\Dashboard\BuildFacilityDashboardHandler;
use App\Reporting\Application\Dashboard\BuildFacilityDashboardQuery;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Infrastructure\Security\PersonalHomeFacilityGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly BuildFacilityDashboardHandler $dashboardHandler,
        private readonly PersonalHomeFacilityGuard $personalHomeFacilityGuard = new PersonalHomeFacilityGuard(),
    ) {
    }

    #[Route('/facilities/{facilityId}/dashboard', name: 'app_facility_dashboard', methods: ['GET'])]
    public function show(string $facilityId): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $actor = $this->actorProvider->requireCurrentActor();

        $hasFacilityView = $this->isGranted(Permission::FacilityView->value, $subject);
        if (!$hasFacilityView && !$this->personalHomeFacilityGuard->isPersonalHomeFacility($actor, $parsedFacilityId, $facility?->carrierId)) {
            throw $this->createAccessDeniedException('Keine Berechtigung fuer das Einrichtungs-Dashboard.');
        }

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        try {
            $view = $this->dashboardHandler->handle(new BuildFacilityDashboardQuery(
                facilityId: $parsedFacilityId,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        $canOpenKiosk = $hasFacilityView && $facility->timeTrackingEnabled && in_array(
            $actor->highestRole(),
            [
                UserRole::Planer,
                UserRole::Leitung,
                UserRole::RegionalLead,
                UserRole::Carrier,
                UserRole::Admin,
                UserRole::SuperAdmin,
            ],
            true,
        );

        return $this->render('reporting/dashboard.html.twig', [
            'dashboard' => $view,
            'canOpenKiosk' => $canOpenKiosk,
            'canViewSchedule' => $this->isGranted(Permission::ScheduleViewPublic->value, $subject),
            'canViewAutomation' => $this->isGranted(Permission::ScheduleViewSensitive->value, $subject)
                || $actor->hasEffectivePermission(Permission::ScheduleEdit),
            'canViewStaff' => $this->isGranted(Permission::StaffViewPlanningData->value, $subject),
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
            'canViewTimeTracking' => $facility->timeTrackingEnabled && (
                $this->isGranted(Permission::TimeTrackingClockOwn->value, $subject)
                || $this->isGranted(Permission::TimeTrackingViewAll->value, $subject)
            ),
            'canViewRequests' => $this->isGranted(Permission::AbsenceRequestSubmitOwn->value, $subject)
                || $this->isGranted(Permission::AbsenceRequestManage->value, $subject)
                || $this->isGranted(Permission::TimeTrackingEditRetroactive->value, $subject),
            'canManageUsers' => $this->isGranted(Permission::AccountManageFacilityUsers->value, $subject)
                || $this->isGranted(Permission::AccountManageLeitung->value, $subject),
        ]);
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.');
        }
    }
}
