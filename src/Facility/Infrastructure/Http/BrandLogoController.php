<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Http;

use App\Contracts\Facility\BrandLogoPlacementOrder;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Security\UserRole;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Storage\BrandLogoStorageService;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Infrastructure\Security\PersonalHomeFacilityGuard;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class BrandLogoController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly CarrierRepositoryInterface $carrierRepository,
        private readonly FacilityRepositoryInterface $facilityRepository,
        private readonly BrandLogoStorageService $logoStorage,
        private readonly ClockInterface $clock,
        private readonly ?SecurityAuditRecorderInterface $auditRecorder = null,
        private readonly PersonalHomeFacilityGuard $personalHomeFacilityGuard = new PersonalHomeFacilityGuard(),
    ) {
    }

    #[Route('/carriers/{id}/branding', name: 'app_carrier_branding_index', methods: ['GET'])]
    public function carrierBrandingIndex(string $id): Response
    {
        $carrierId = $this->parseCarrierId($id);
        $this->assertCanManageCarrierBranding($carrierId);

        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.');
        }

        return $this->render('facility/carrier_branding.html.twig', [
            'carrier' => $carrier,
            'placementOrders' => BrandLogoPlacementOrder::cases(),
            'canManageCarriers' => $this->isGranted(Permission::CarrierManage->value),
        ]);
    }

    #[Route('/carriers/{id}/branding/placement', name: 'app_carrier_branding_placement', methods: ['POST'])]
    public function updateCarrierPlacement(string $id, Request $request): Response
    {
        $carrierId = $this->parseCarrierId($id);
        $this->assertCanManageCarrierBranding($carrierId);
        $this->assertValidCsrfToken('carrier_branding_placement_'.$carrierId->toString(), $request->request->getString('_token'));

        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.');
        }

        $rawOrder = trim($request->request->getString('logo_placement_order'));
        $order = BrandLogoPlacementOrder::tryFrom($rawOrder);
        if ($order === null) {
            $this->addFlash('error', 'Ungueltige Logo-Anordnung ausgewaehlt.');

            return $this->redirectToRoute('app_carrier_branding_index', ['id' => $carrierId->toString()]);
        }

        $carrier->setLogoPlacementOrder($order, $this->clock->now());
        $this->carrierRepository->save($carrier);

        $this->auditRecorder?->recordAuditEvent(
            actor: $this->actorProvider->requireCurrentActor(),
            action: 'carrier.logo_placement_updated',
            targetType: 'carrier',
            targetId: $carrierId->toString(),
            metadata: [
                'placement_order' => $order->value,
            ],
        );

        $this->addFlash('success', 'Die Logo-Anordnung wurde gespeichert und gilt zentral fuer alle zugeordneten Standorte.');

        return $this->redirectToRoute('app_carrier_branding_index', ['id' => $carrierId->toString()]);
    }

    #[Route('/carriers/{id}/logo', name: 'app_carrier_logo_upload', methods: ['POST'])]
    public function uploadCarrierLogo(string $id, Request $request): Response
    {
        $carrierId = $this->parseCarrierId($id);
        $this->assertCanManageCarrierBranding($carrierId);
        $this->assertValidCsrfToken('carrier_logo_upload_'.$carrierId->toString(), $request->request->getString('_token'));

        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.');
        }

        $uploadedFile = $request->files->get('logo');
        if (!$uploadedFile instanceof UploadedFile) {
            $this->addFlash('error', 'Bitte waehlen Sie eine PNG- oder WebP-Logo-Datei zum Hochladen aus.');

            return $this->redirectToRoute('app_carrier_branding_index', ['id' => $carrierId->toString()]);
        }

        try {
            $previousFilename = $carrier->getLogoFilename();
            $storedFilename = $this->logoStorage->storeForCarrier($carrierId, $uploadedFile, $previousFilename);
            $carrier->setLogo($storedFilename, $this->clock->now());
            $this->carrierRepository->save($carrier);

            $this->auditRecorder?->recordAuditEvent(
                actor: $this->actorProvider->requireCurrentActor(),
                action: 'carrier.logo_updated',
                targetType: 'carrier',
                targetId: $carrierId->toString(),
                metadata: [
                    'replaced_existing' => $previousFilename !== null,
                ],
            );

            $this->addFlash('success', 'Das Organisations-Logo wurde geprueft, optimiert und gespeichert.');
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_carrier_branding_index', ['id' => $carrierId->toString()]);
    }

    #[Route('/carriers/{id}/logo/delete', name: 'app_carrier_logo_delete', methods: ['POST'])]
    public function deleteCarrierLogo(string $id, Request $request): Response
    {
        $carrierId = $this->parseCarrierId($id);
        $this->assertCanManageCarrierBranding($carrierId);
        $this->assertValidCsrfToken('carrier_logo_delete_'.$carrierId->toString(), $request->request->getString('_token'));

        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.');
        }

        $hadLogo = $carrier->hasLogo();
        $this->logoStorage->delete($carrier->getLogoFilename());
        $this->logoStorage->deleteAllForCarrier($carrierId);
        $carrier->clearLogo($this->clock->now());
        $this->carrierRepository->save($carrier);

        if ($hadLogo) {
            $this->auditRecorder?->recordAuditEvent(
                actor: $this->actorProvider->requireCurrentActor(),
                action: 'carrier.logo_deleted',
                targetType: 'carrier',
                targetId: $carrierId->toString(),
            );
            $this->addFlash('success', 'Das Organisations-Logo wurde entfernt.');
        }

        return $this->redirectToRoute('app_carrier_branding_index', ['id' => $carrierId->toString()]);
    }

    #[Route('/carriers/{id}/logo', name: 'app_carrier_logo', methods: ['GET'])]
    public function showCarrierLogo(string $id): Response
    {
        $actor = $this->actorProvider->getCurrentActor();
        if ($actor === null || !$actor->isActive()) {
            throw new AccessDeniedHttpException('Anmeldung erforderlich.');
        }

        $carrierId = $this->parseCarrierId($id);
        $carrier = $this->carrierRepository->findById($carrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Organisations-Logo wurde nicht gefunden.');
        }

        if (!$this->canViewCarrierLogo($actor, $carrierId)) {
            throw new AccessDeniedHttpException('Keine Berechtigung fuer dieses Organisations-Logo.');
        }

        if (!$carrier->hasLogo()) {
            throw new NotFoundHttpException('Organisations-Logo wurde nicht gefunden.');
        }

        $path = $this->logoStorage->resolvePath($carrier->getLogoFilename());
        if ($path === null) {
            throw new NotFoundHttpException('Organisations-Logo wurde nicht gefunden.');
        }

        return $this->createPngResponse($path);
    }

    #[Route('/facilities/{id}/logo', name: 'app_facility_logo_upload', methods: ['POST'])]
    public function uploadFacilityLogo(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId());
        $this->denyAccessUnlessGranted(Permission::FacilityManageSettings->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $this->assertValidCsrfToken('facility_logo_upload_'.$facilityId->toString(), $request->request->getString('_token'));

        $uploadedFile = $request->files->get('logo');
        if (!$uploadedFile instanceof UploadedFile) {
            $this->addFlash('error', 'Bitte waehlen Sie eine PNG- oder WebP-Logo-Datei zum Hochladen aus.');

            return $this->redirectToFacilityLogoTab($facilityId);
        }

        try {
            $previousFilename = $facility->getLogoFilename();
            $storedFilename = $this->logoStorage->storeForFacility($facilityId, $uploadedFile, $previousFilename);
            $facility->setLogo($storedFilename, $this->clock->now());
            $this->facilityRepository->save($facility);

            $this->auditRecorder?->recordAuditEvent(
                actor: $this->actorProvider->requireCurrentActor(),
                action: 'facility.logo_updated',
                targetType: 'facility',
                targetId: $facilityId->toString(),
                metadata: [
                    'replaced_existing' => $previousFilename !== null,
                ],
            );

            $this->addFlash('success', 'Das Einrichtungs-Logo wurde geprueft, optimiert und gespeichert.');
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToFacilityLogoTab($facilityId);
    }

    #[Route('/facilities/{id}/logo/delete', name: 'app_facility_logo_delete', methods: ['POST'])]
    public function deleteFacilityLogo(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->getCarrierId());
        $this->denyAccessUnlessGranted(Permission::FacilityManageSettings->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $this->assertValidCsrfToken('facility_logo_delete_'.$facilityId->toString(), $request->request->getString('_token'));

        $hadLogo = $facility->hasLogo();
        $this->logoStorage->delete($facility->getLogoFilename());
        $this->logoStorage->deleteAllForFacility($facilityId);
        $facility->clearLogo($this->clock->now());
        $this->facilityRepository->save($facility);

        if ($hadLogo) {
            $this->auditRecorder?->recordAuditEvent(
                actor: $this->actorProvider->requireCurrentActor(),
                action: 'facility.logo_deleted',
                targetType: 'facility',
                targetId: $facilityId->toString(),
            );
            $this->addFlash('success', 'Das Einrichtungs-Logo wurde entfernt.');
        }

        return $this->redirectToFacilityLogoTab($facilityId);
    }

    #[Route('/facilities/{id}/logo', name: 'app_facility_logo', methods: ['GET'])]
    public function showFacilityLogo(string $id): Response
    {
        $actor = $this->actorProvider->getCurrentActor();
        if ($actor === null || !$actor->isActive()) {
            throw new AccessDeniedHttpException('Anmeldung erforderlich.');
        }

        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityRepository->findById($facilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtungs-Logo wurde nicht gefunden.');
        }

        $subject = FacilityAccessSubject::forFacility($facilityId, $facility->getCarrierId());
        if (
            !$actor->isSystemAdmin()
            && !$this->isGranted(Permission::FacilityView->value, $subject)
            && !$this->personalHomeFacilityGuard->isPersonalHomeFacility($actor, $facilityId, $facility->getCarrierId())
        ) {
            throw new AccessDeniedHttpException('Keine Berechtigung fuer dieses Einrichtungs-Logo.');
        }

        if (!$facility->hasLogo()) {
            throw new NotFoundHttpException('Einrichtungs-Logo wurde nicht gefunden.');
        }

        $path = $this->logoStorage->resolvePath($facility->getLogoFilename());
        if ($path === null) {
            throw new NotFoundHttpException('Einrichtungs-Logo wurde nicht gefunden.');
        }

        return $this->createPngResponse($path);
    }

    private function assertCanManageCarrierBranding(CarrierId $carrierId): void
    {
        if ($this->isGranted(Permission::CarrierManage->value)) {
            return;
        }

        $actor = $this->actorProvider->requireCurrentActor();
        if (
            $actor->highestRole() === UserRole::Carrier
            && $actor->carrierId()?->equals($carrierId) === true
            && $actor->hasEffectivePermission(Permission::FacilityManageSettings)
        ) {
            return;
        }

        throw new AccessDeniedHttpException('Keine Berechtigung zum Verwalten von Logo & Branding.');
    }

    private function canViewCarrierLogo(AuthenticatedActorInterface $actor, CarrierId $carrierId): bool
    {
        if ($actor->isSystemAdmin()) {
            return true;
        }

        if ($actor->carrierId()?->equals($carrierId) === true) {
            return true;
        }

        $actorFacilityId = $actor->getFacilityId();
        if ($actorFacilityId !== null) {
            $facility = $this->facilityRepository->findById($actorFacilityId);
            if ($facility?->getCarrierId()?->equals($carrierId) === true) {
                return true;
            }
        }

        return false;
    }

    private function createPngResponse(string $path): BinaryFileResponse
    {
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'image/png');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'private, max-age=3600');
        $response->headers->set('Content-Disposition', 'inline');

        return $response;
    }

    private function redirectToFacilityLogoTab(FacilityId $facilityId): Response
    {
        return $this->redirect(
            $this->generateUrl('app_facility_settings', ['id' => $facilityId->toString()]).'#tab-logo',
        );
    }

    private function parseCarrierId(string $id): CarrierId
    {
        try {
            return CarrierId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Traeger-ID.', previous: $e);
        }
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.', previous: $e);
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
