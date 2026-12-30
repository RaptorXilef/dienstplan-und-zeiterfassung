<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Security\UserRole;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class CarrierEesSettingsController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly CarrierRepositoryInterface $carrierRepository,
        private readonly ClockInterface $clock,
        private readonly ?SecurityAuditRecorderInterface $auditRecorder = null,
    ) {
    }

    #[Route('/carriers/{id}/ees-settings', name: 'app_carrier_ees_settings_index', methods: ['GET'])]
    public function index(string $id): Response
    {
        $carrierId = $this->parseCarrierId($id);
        $this->assertCanManageCarrierEesSettings($carrierId);

        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.');
        }

        return $this->render('facility/carrier_ees_settings.html.twig', [
            'carrier' => $carrier,
            'canManageCarriers' => $this->isGranted(Permission::CarrierManage->value),
        ]);
    }

    #[Route('/carriers/{id}/ees-settings', name: 'app_carrier_ees_settings_update', methods: ['POST'])]
    public function update(string $id, Request $request): Response
    {
        $carrierId = $this->parseCarrierId($id);
        $this->assertCanManageCarrierEesSettings($carrierId);
        $this->assertValidCsrfToken('carrier_ees_settings_'.$carrierId->toString(), $request->request->getString('_token'));

        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.');
        }

        $previous = [
            'ees_visible_to_carrier' => $carrier->isEesVisibleToCarrier(),
            'ees_visible_to_regional_lead' => $carrier->isEesVisibleToRegionalLead(),
            'ees_visible_to_facility_lead' => $carrier->isEesVisibleToFacilityLead(),
        ];

        $visibleToCarrier = $request->request->getBoolean('ees_visible_to_carrier', false);
        $visibleToRegionalLead = $request->request->getBoolean('ees_visible_to_regional_lead', false);
        $visibleToFacilityLead = $request->request->getBoolean('ees_visible_to_facility_lead', false);

        $carrier->updateEesVisibilityPolicy(
            visibleToCarrier: $visibleToCarrier,
            visibleToRegionalLead: $visibleToRegionalLead,
            visibleToFacilityLead: $visibleToFacilityLead,
            now: $this->clock->now(),
        );
        $this->carrierRepository->save($carrier);

        $this->auditRecorder?->recordAuditEvent(
            actor: $this->actorProvider->requireCurrentActor(),
            action: 'carrier.ees_visibility_updated',
            targetType: 'carrier',
            targetId: $carrierId->toString(),
            metadata: [
                'previous' => $previous,
                'updated' => [
                    'ees_visible_to_carrier' => $visibleToCarrier,
                    'ees_visible_to_regional_lead' => $visibleToRegionalLead,
                    'ees_visible_to_facility_lead' => $visibleToFacilityLead,
                ],
            ],
        );

        $this->addFlash('success', 'Die Sichtbarkeitsrichtlinie fuer digitale Unterschriften (EES) wurde gespeichert.');

        return $this->redirectToRoute('app_carrier_ees_settings_index', ['id' => $carrierId->toString()]);
    }

    private function assertCanManageCarrierEesSettings(CarrierId $carrierId): void
    {
        if ($this->isGranted(Permission::CarrierManage->value)) {
            return;
        }

        $actor = $this->actorProvider->requireCurrentActor();
        if ($actor->highestRole() === UserRole::Carrier && $actor->carrierId()?->equals($carrierId) === true) {
            return;
        }

        throw new AccessDeniedHttpException('Keine Berechtigung zum Verwalten der EES-Sichtbarkeitsrichtlinie.');
    }

    private function parseCarrierId(string $id): CarrierId
    {
        try {
            return CarrierId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Traeger-ID.', previous: $e);
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
