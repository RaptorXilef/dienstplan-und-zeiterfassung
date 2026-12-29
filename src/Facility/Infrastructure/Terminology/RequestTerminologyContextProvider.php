<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Terminology;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\CarrierSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\OrganizationTerminology;
use App\Contracts\Facility\TerminologyContextProviderInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

#[AsDoctrineListener(event: Events::onClear)]
#[AsDoctrineListener(event: Events::postFlush)]
final class RequestTerminologyContextProvider implements TerminologyContextProviderInterface, ResetInterface
{
    private const array FACILITY_ID_FROM_ID_ROUTES = [
        'app_facility_settings',
        'app_facility_settings_update',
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

    private ?OrganizationTerminology $resolvedCurrent = null;

    /** @var array<string, OrganizationTerminology> */
    private array $carrierCache = [];

    /** @var array<string, OrganizationTerminology> */
    private array $facilityCache = [];

    /** @var array<string, ?string> */
    private array $facilityCarrierNameCache = [];

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly CarrierDirectoryInterface $carrierDirectory,
    ) {
    }

    public function reset(): void
    {
        $this->cachedRequestObjectId = null;
        $this->resolvedCurrent = null;
        $this->carrierCache = [];
        $this->facilityCache = [];
        $this->facilityCarrierNameCache = [];
    }

    public function onClear(): void
    {
        $this->reset();
    }

    public function postFlush(): void
    {
        $this->reset();
    }

    public function resolveCurrent(): OrganizationTerminology
    {
        try {
            $request = $this->requestStack->getCurrentRequest();
            $this->syncRequestCache($request);

            if ($request !== null && $this->resolvedCurrent !== null) {
                return $this->resolvedCurrent;
            }

            $resolved = $this->doResolveCurrent($request);
            if ($request !== null) {
                $this->resolvedCurrent = $resolved;
            }

            return $resolved;
        } catch (\Throwable) {
            return OrganizationTerminology::default();
        }
    }

    public function forCarrierId(CarrierId $carrierId): OrganizationTerminology
    {
        try {
            $request = $this->requestStack->getCurrentRequest();
            $this->syncRequestCache($request);

            $key = $carrierId->toString();
            if ($request !== null && isset($this->carrierCache[$key])) {
                return $this->carrierCache[$key];
            }

            $carrier = $this->carrierDirectory->findById($carrierId);
            $terms = $carrier?->effectiveTerminology() ?? OrganizationTerminology::default();

            if ($request !== null) {
                $this->carrierCache[$key] = $terms;
            }

            return $terms;
        } catch (\Throwable) {
            return OrganizationTerminology::default();
        }
    }

    public function forFacilityId(FacilityId $facilityId): OrganizationTerminology
    {
        try {
            $request = $this->requestStack->getCurrentRequest();
            $this->syncRequestCache($request);

            $key = $facilityId->toString();
            if ($request !== null && isset($this->facilityCache[$key])) {
                return $this->facilityCache[$key];
            }

            $facility = $this->facilityDirectory->findSummaryById($facilityId);
            if ($facility === null || $facility->carrierId === null) {
                $terms = OrganizationTerminology::default();
                if ($request !== null) {
                    $this->facilityCache[$key] = $terms;
                    $this->facilityCarrierNameCache[$key] = null;
                }

                return $terms;
            }

            $carrier = $this->carrierDirectory->findById($facility->carrierId);
            $terms = $carrier?->effectiveTerminology() ?? OrganizationTerminology::default();

            if ($request !== null) {
                $this->facilityCache[$key] = $terms;
                $this->facilityCarrierNameCache[$key] = $carrier?->name;
            }

            return $terms;
        } catch (\Throwable) {
            return OrganizationTerminology::default();
        }
    }

    public function forCarrierSummary(CarrierSummary $carrier): OrganizationTerminology
    {
        return $carrier->effectiveTerminology();
    }

    public function carrierNameForFacilityId(FacilityId $facilityId): ?string
    {
        try {
            $request = $this->requestStack->getCurrentRequest();
            $this->syncRequestCache($request);

            $key = $facilityId->toString();
            if ($request !== null && array_key_exists($key, $this->facilityCarrierNameCache)) {
                return $this->facilityCarrierNameCache[$key];
            }

            $facility = $this->facilityDirectory->findSummaryById($facilityId);
            if ($facility === null || $facility->carrierId === null) {
                if ($request !== null) {
                    $this->facilityCarrierNameCache[$key] = null;
                }

                return null;
            }

            $carrier = $this->carrierDirectory->findById($facility->carrierId);
            $name = $carrier?->name;

            if ($request !== null) {
                $this->facilityCarrierNameCache[$key] = $name;
                $this->facilityCache[$key] = $carrier?->effectiveTerminology() ?? OrganizationTerminology::default();
            }

            return $name;
        } catch (\Throwable) {
            return null;
        }
    }

    private function doResolveCurrent(?Request $request): OrganizationTerminology
    {
        if ($request !== null) {
            $route = $this->extractRoute($request);

            $facilityIdRaw = $this->extractRouteAttributeString($request, 'facilityId');
            if (
                $facilityIdRaw === null
                && (
                    str_starts_with($route, 'app_staff_')
                    || str_starts_with($route, 'app_kiosk_')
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
                    return $this->forFacilityId($facilityId);
                }
            }

            $carrierIdRaw = $this->extractRouteAttributeString($request, 'carrierId');
            if ($carrierIdRaw === null && str_starts_with($route, 'app_carrier_')) {
                $carrierIdRaw = $this->extractRouteAttributeString($request, 'id');
            }

            if ($carrierIdRaw !== null) {
                $carrierId = $this->tryParseCarrierId($carrierIdRaw);
                if ($carrierId !== null) {
                    return $this->forCarrierId($carrierId);
                }
            }
        }

        $actor = $this->actorProvider->getCurrentActor();
        if ($actor !== null && $actor->isActive()) {
            $actorCarrierId = $actor->carrierId();
            if ($actorCarrierId !== null) {
                return $this->forCarrierId($actorCarrierId);
            }

            $actorFacilityId = $actor->getFacilityId();
            if ($actorFacilityId !== null) {
                return $this->forFacilityId($actorFacilityId);
            }
        }

        return OrganizationTerminology::default();
    }

    private function syncRequestCache(?Request $request): void
    {
        $requestObjectId = $request !== null ? spl_object_id($request) : null;
        if ($requestObjectId !== $this->cachedRequestObjectId) {
            $this->cachedRequestObjectId = $requestObjectId;
            $this->resolvedCurrent = null;
            $this->carrierCache = [];
            $this->facilityCache = [];
            $this->facilityCarrierNameCache = [];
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
