<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\Permission;
use App\Reporting\Application\Dashboard\BuildCarrierDashboardHandler;
use App\Reporting\Application\Dashboard\BuildCarrierDashboardQuery;
use App\Reporting\Application\Dashboard\BuildRegionalDashboardHandler;
use App\Reporting\Application\Dashboard\BuildRegionalDashboardQuery;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\SharedKernel\Domain\CarrierId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class RoleCockpitsController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly BuildRegionalDashboardHandler $regionalHandler,
        private readonly BuildCarrierDashboardHandler $carrierHandler,
    ) {
    }

    #[Route('/region/dashboard', name: 'app_regional_dashboard', methods: ['GET'])]
    public function regional(): Response
    {
        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $view = $this->regionalHandler->handle(new BuildRegionalDashboardQuery($actor));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        }

        return $this->render('reporting/regional_dashboard.html.twig', [
            'dashboard' => $view,
            'canViewFunctions' => $actor->hasEffectivePermission(Permission::StaffViewPlanningData),
            'canManageSettings' => $actor->hasEffectivePermission(Permission::FacilityManageSettings),
        ]);
    }

    #[Route('/carriers/{carrierId}/dashboard', name: 'app_carrier_dashboard', methods: ['GET'])]
    public function carrier(string $carrierId): Response
    {
        $parsedCarrierId = $this->parseCarrierId($carrierId);
        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $view = $this->carrierHandler->handle(new BuildCarrierDashboardQuery(
                carrierId: $parsedCarrierId,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->render('reporting/carrier_dashboard.html.twig', [
            'dashboard' => $view,
            'canViewFunctions' => $actor->hasEffectivePermission(Permission::StaffViewPlanningData),
            'canManageSettings' => $actor->hasEffectivePermission(Permission::FacilityManageSettings),
        ]);
    }

    private function parseCarrierId(string $id): CarrierId
    {
        try {
            return CarrierId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Organisations-ID.', previous: $e);
        }
    }
}
