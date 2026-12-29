<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Branding;

use App\Contracts\Facility\BrandLogoContext;
use App\Contracts\Facility\BrandLogoPlacementOrder;
use App\Contracts\Facility\BrandLogoProviderInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\FacilityEntity;
use App\Facility\Infrastructure\Storage\BrandLogoStorageService;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::onClear)]
#[AsDoctrineListener(event: Events::postFlush)]
final class DoctrineBrandLogoProvider implements BrandLogoProviderInterface, ResetInterface
{
    private const array FACILITY_ID_FROM_ID_ROUTES = [
        'app_facility_settings',
        'app_facility_settings_update',
        'app_facility_lead_approval_settings',
        'app_facility_lead_approval_settings_update',
        'app_facility_export_password_update',
        'app_facility_logo_upload',
        'app_facility_logo_delete',
        'app_facility_area_create',
        'app_facility_area_rename',
        'app_facility_area_delete',
        'app_facility_area_reorder',
        'app_facility_custom_qualification_add',
        'app_facility_custom_qualification_delete',
        'app_facility_custom_kita_role_add',
        'app_facility_custom_kita_role_delete',
    ];

    private ?int $cachedRequestObjectId = null;

    private ?BrandLogoContext $resolvedCurrentWeb = null;

    private ?BrandLogoContext $resolvedCurrentPdf = null;

    /** @var array<string, BrandLogoContext> */
    private array $facilityCache = [];

    /** @var array<string, BrandLogoContext> */
    private array $carrierCache = [];

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityRepositoryInterface $facilityRepository,
        private readonly CarrierRepositoryInterface $carrierRepository,
        private readonly BrandLogoStorageService $logoStorage,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function reset(): void
    {
        $this->cachedRequestObjectId = null;
        $this->resolvedCurrentWeb = null;
        $this->resolvedCurrentPdf = null;
        $this->facilityCache = [];
        $this->carrierCache = [];
    }

    public function onClear(): void
    {
        $this->reset();
    }

    public function postFlush(): void
    {
        $this->reset();
    }

    public function forFacilityId(FacilityId $facilityId, bool $includeDataUri = false): BrandLogoContext
    {
        try {
            $request = $this->requestStack->getCurrentRequest();
            $this->syncRequestCache($request);

            $cacheKey = $facilityId->toString().'|'.($includeDataUri ? '1' : '0');
            if ($request !== null && isset($this->facilityCache[$cacheKey])) {
                return $this->facilityCache[$cacheKey];
            }

            $facility = $this->facilityRepository->findById($facilityId);
            if ($facility === null) {
                return $this->storeFacilityCache($request, $cacheKey, BrandLogoContext::empty());
            }

            $carrier = $facility->getCarrierId() !== null
                ? $this->carrierRepository->findById($facility->getCarrierId())
                : null;

            $context = $this->buildContext($carrier, $facility, $includeDataUri);

            return $this->storeFacilityCache($request, $cacheKey, $context);
        } catch (\Throwable) {
            return BrandLogoContext::empty();
        }
    }

    public function forCarrierId(CarrierId $carrierId, bool $includeDataUri = false): BrandLogoContext
    {
        try {
            $request = $this->requestStack->getCurrentRequest();
            $this->syncRequestCache($request);

            $cacheKey = $carrierId->toString().'|'.($includeDataUri ? '1' : '0');
            if ($request !== null && isset($this->carrierCache[$cacheKey])) {
                return $this->carrierCache[$cacheKey];
            }

            $carrier = $this->carrierRepository->findById($carrierId);
            if ($carrier === null) {
                return $this->storeCarrierCache($request, $cacheKey, BrandLogoContext::empty());
            }

            $context = $this->buildContext($carrier, null, $includeDataUri);

            return $this->storeCarrierCache($request, $cacheKey, $context);
        } catch (\Throwable) {
            return BrandLogoContext::empty();
        }
    }

    public function resolveCurrent(bool $includeDataUri = false): BrandLogoContext
    {
        try {
            $request = $this->requestStack->getCurrentRequest();
            $this->syncRequestCache($request);

            $cached = $includeDataUri ? $this->resolvedCurrentPdf : $this->resolvedCurrentWeb;
            if ($request !== null && $cached !== null) {
                return $cached;
            }

            $resolved = $this->doResolveCurrent($request, $includeDataUri);
            if ($request !== null) {
                if ($includeDataUri) {
                    $this->resolvedCurrentPdf = $resolved;
                } else {
                    $this->resolvedCurrentWeb = $resolved;
                }
            }

            return $resolved;
        } catch (\Throwable) {
            return BrandLogoContext::empty();
        }
    }

    private function doResolveCurrent(?Request $request, bool $includeDataUri): BrandLogoContext
    {
        $actor = $this->actorProvider->getCurrentActor();
        if ($actor === null || !$actor->isActive()) {
            return BrandLogoContext::empty();
        }

        if ($request !== null) {
            $route = $this->extractRoute($request);

            // Never expose authenticated web logo URLs inside Kiosk PIN routes
            if (str_starts_with($route, 'app_kiosk_')) {
                return BrandLogoContext::empty();
            }

            $facilityIdRaw = $this->extractRouteAttributeString($request, 'facilityId');
            if (
                $facilityIdRaw === null
                && (
                    str_starts_with($route, 'app_staff_')
                    || in_array($route, self::FACILITY_ID_FROM_ID_ROUTES, true)
                )
            ) {
                $facilityIdRaw = $this->extractRouteAttributeString($request, 'id');
            }

            if ($facilityIdRaw === null && str_starts_with($route, 'app_identity_users_')) {
                $facilityIdRaw = $this->extractNonEmptyQueryString($request, 'facility');
            }

            if ($facilityIdRaw !== null) {
                $facilityId = $this->tryParseFacilityId($facilityIdRaw);
                if ($facilityId !== null) {
                    return $this->forFacilityId($facilityId, $includeDataUri);
                }
            }

            $carrierIdRaw = $this->extractRouteAttributeString($request, 'carrierId');
            if ($carrierIdRaw === null && str_starts_with($route, 'app_carrier_')) {
                $carrierIdRaw = $this->extractRouteAttributeString($request, 'id');
            }

            if ($carrierIdRaw !== null) {
                $carrierId = $this->tryParseCarrierId($carrierIdRaw);
                if ($carrierId !== null) {
                    return $this->forCarrierId($carrierId, $includeDataUri);
                }
            }
        }

        $actorFacilityId = $actor->getFacilityId();
        if ($actorFacilityId !== null) {
            return $this->forFacilityId($actorFacilityId, $includeDataUri);
        }

        $actorCarrierId = $actor->carrierId();
        if ($actorCarrierId !== null) {
            return $this->forCarrierId($actorCarrierId, $includeDataUri);
        }

        return BrandLogoContext::empty();
    }

    private function buildContext(
        ?CarrierEntity $carrier,
        ?FacilityEntity $facility,
        bool $includeDataUri,
    ): BrandLogoContext {
        $carrierLogoUrl = null;
        $carrierLogoAlt = null;
        $carrierLogoDataUri = null;

        if ($carrier !== null && $carrier->hasLogo() && $this->logoStorage->resolvePath($carrier->getLogoFilename()) !== null) {
            $params = ['id' => $carrier->getIdString()];
            $version = $carrier->getLogoVersion();
            if ($version !== null) {
                $params['v'] = $version;
            }
            $carrierLogoUrl = $this->urlGenerator->generate('app_carrier_logo', $params);
            $carrierLogoAlt = sprintf('Logo %s', $carrier->getName());

            if ($includeDataUri) {
                $carrierLogoDataUri = $this->logoStorage->readDataUri($carrier->getLogoFilename());
            }
        }

        $facilityLogoUrl = null;
        $facilityLogoAlt = null;
        $facilityLogoDataUri = null;

        if ($facility !== null && $facility->hasLogo() && $this->logoStorage->resolvePath($facility->getLogoFilename()) !== null) {
            $params = ['id' => $facility->getIdString()];
            $version = $facility->getLogoVersion();
            if ($version !== null) {
                $params['v'] = $version;
            }
            $facilityLogoUrl = $this->urlGenerator->generate('app_facility_logo', $params);
            $facilityLogoAlt = sprintf('Logo %s', $facility->getName());

            if ($includeDataUri) {
                $facilityLogoDataUri = $this->logoStorage->readDataUri($facility->getLogoFilename());
            }
        }

        return new BrandLogoContext(
            carrierLogoUrl: $carrierLogoUrl,
            carrierLogoAlt: $carrierLogoAlt,
            carrierLogoDataUri: $carrierLogoDataUri,
            facilityLogoUrl: $facilityLogoUrl,
            facilityLogoAlt: $facilityLogoAlt,
            facilityLogoDataUri: $facilityLogoDataUri,
            placementOrder: $carrier?->getLogoPlacementOrder() ?? BrandLogoPlacementOrder::CarrierLeft,
        );
    }

    private function storeFacilityCache(?Request $request, string $cacheKey, BrandLogoContext $context): BrandLogoContext
    {
        if ($request !== null) {
            $this->facilityCache[$cacheKey] = $context;
        }

        return $context;
    }

    private function storeCarrierCache(?Request $request, string $cacheKey, BrandLogoContext $context): BrandLogoContext
    {
        if ($request !== null) {
            $this->carrierCache[$cacheKey] = $context;
        }

        return $context;
    }

    private function syncRequestCache(?Request $request): void
    {
        $requestObjectId = $request !== null ? spl_object_id($request) : null;
        if ($requestObjectId !== $this->cachedRequestObjectId) {
            $this->cachedRequestObjectId = $requestObjectId;
            $this->resolvedCurrentWeb = null;
            $this->resolvedCurrentPdf = null;
            $this->facilityCache = [];
            $this->carrierCache = [];
        }
    }

    private function extractRoute(Request $request): string
    {
        $raw = $request->attributes->get('_route');

        return is_string($raw) ? $raw : '';
    }

    private function extractRouteAttributeString(Request $request, string $name): ?string
    {
        $raw = $request->attributes->get($name);
        if (!is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function extractNonEmptyQueryString(Request $request, string $name): ?string
    {
        $raw = $request->query->get($name);
        if (!is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed !== '' ? $trimmed : null;
    }

    private function tryParseFacilityId(string $raw): ?FacilityId
    {
        try {
            return FacilityId::fromString($raw);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function tryParseCarrierId(string $raw): ?CarrierId
    {
        try {
            return CarrierId::fromString($raw);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
