<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Facility\Application\ManageScheduleCodes\ScheduleCodeInput;
use App\Facility\Application\ManageScheduleCodes\ScheduleCodeTemplateForbiddenException;
use App\Facility\Application\ManageScheduleCodes\ScheduleCodeTemplateManager;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\Facility\Application\Port\ScheduleCodeTemplateRepositoryInterface;
use App\Facility\Infrastructure\Persistence\Entity\CarrierEntity;
use App\Facility\Infrastructure\Persistence\Entity\ScheduleCodeTemplateEntity;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\ScheduleCodeCounter;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\ScheduleCodeEffect;
use App\SharedKernel\Domain\ScheduleCodeStylesheetBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class ScheduleCodeSettingsController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly CarrierRepositoryInterface $carrierRepository,
        private readonly FacilityRepositoryInterface $facilityRepository,
        private readonly ScheduleCodeTemplateRepositoryInterface $templateRepository,
        private readonly ScheduleCodeTemplateManager $manager,
        private readonly ScheduleCodeStylesheetBuilder $stylesheetBuilder = new ScheduleCodeStylesheetBuilder(),
    ) {
    }

    #[Route('/carriers/{carrierId}/schedule-codes', name: 'app_carrier_schedule_codes_index', methods: ['GET'])]
    public function carrierIndex(string $carrierId): Response
    {
        $carrier = $this->requireCarrierCodeAccess($carrierId);
        $parsedCarrierId = $carrier->getId();

        $carrierEntities = $this->templateRepository->findByCarrierId($parsedCarrierId);
        $carrierDefs = array_map(
            static fn (ScheduleCodeTemplateEntity $entity): ScheduleCodeDefinition => $entity->toDefinition(),
            $carrierEntities,
        );
        $catalog = ScheduleCodeCatalog::merge(carrierCodes: $carrierDefs);

        return $this->render('facility/schedule_codes_carrier.html.twig', [
            'carrier' => $carrier,
            'systemCodes' => $catalog->systemDefinitions(),
            'carrierCodes' => $carrierDefs,
            'effects' => ScheduleCodeEffect::cases(),
            'counters' => ScheduleCodeCounter::cases(),
            'csrfTokenId' => $this->carrierCsrfTokenId($parsedCarrierId),
            'styleVersion' => $catalog->stylesheetVersionHash(),
            'canManageCarriers' => $this->isGranted(Permission::CarrierManage->value),
        ]);
    }

    #[Route('/carriers/{carrierId}/schedule-codes/styles.css', name: 'app_carrier_schedule_codes_styles', methods: ['GET'])]
    public function carrierStyles(string $carrierId): Response
    {
        $carrier = $this->requireCarrierCodeAccess($carrierId);
        $parsedCarrierId = $carrier->getId();

        $carrierDefs = array_map(
            static fn (ScheduleCodeTemplateEntity $entity): ScheduleCodeDefinition => $entity->toDefinition(),
            $this->templateRepository->findByCarrierId($parsedCarrierId),
        );
        $catalog = ScheduleCodeCatalog::merge(carrierCodes: $carrierDefs);

        return new Response(
            $this->stylesheetBuilder->buildCss($catalog),
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/css; charset=utf-8',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    #[Route('/carriers/{carrierId}/schedule-codes', name: 'app_carrier_schedule_codes_create', methods: ['POST'])]
    public function carrierCreate(string $carrierId, Request $request): Response
    {
        $carrier = $this->requireCarrierCodeAccess($carrierId);
        $parsedCarrierId = $carrier->getId();

        $this->assertValidCsrfToken($this->carrierCsrfTokenId($parsedCarrierId), $request->request->getString('_token'));

        try {
            $input = $this->parseScheduleCodeInput($request);
            $created = $this->manager->createForCarrier($parsedCarrierId, $input);
            $this->addFlash('success', sprintf('Traeger-Code "%s" (%s) wurde angelegt.', $created->getCode(), $created->getFullName()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_carrier_schedule_codes_index', ['carrierId' => $parsedCarrierId->toString()]);
    }

    #[Route('/carriers/{carrierId}/schedule-codes/{templateId}/update', name: 'app_carrier_schedule_codes_update', methods: ['POST'])]
    public function carrierUpdate(string $carrierId, string $templateId, Request $request): Response
    {
        $carrier = $this->requireCarrierCodeAccess($carrierId);
        $parsedCarrierId = $carrier->getId();

        $this->assertValidCsrfToken($this->carrierCsrfTokenId($parsedCarrierId), $request->request->getString('_token'));

        try {
            $input = $this->parseScheduleCodeInput($request);
            $updated = $this->manager->updateForCarrier($parsedCarrierId, $templateId, $input);
            $this->addFlash('success', sprintf('Traeger-Code "%s" wurde aktualisiert.', $updated->getCode()));
        } catch (ScheduleCodeTemplateForbiddenException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_carrier_schedule_codes_index', ['carrierId' => $parsedCarrierId->toString()]);
    }

    #[Route('/carriers/{carrierId}/schedule-codes/{templateId}/toggle', name: 'app_carrier_schedule_codes_toggle', methods: ['POST'])]
    public function carrierToggle(string $carrierId, string $templateId, Request $request): Response
    {
        $carrier = $this->requireCarrierCodeAccess($carrierId);
        $parsedCarrierId = $carrier->getId();

        $this->assertValidCsrfToken($this->carrierCsrfTokenId($parsedCarrierId), $request->request->getString('_token'));

        try {
            $updated = $this->manager->toggleActiveForCarrier($parsedCarrierId, $templateId);
            $statusLabel = $updated->isActive() ? 'aktiviert' : 'deaktiviert';
            $this->addFlash('success', sprintf('Traeger-Code "%s" wurde %s.', $updated->getCode(), $statusLabel));
        } catch (ScheduleCodeTemplateForbiddenException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        }

        return $this->redirectToRoute('app_carrier_schedule_codes_index', ['carrierId' => $parsedCarrierId->toString()]);
    }

    #[Route('/carriers/{carrierId}/schedule-codes/{templateId}/delete', name: 'app_carrier_schedule_codes_delete', methods: ['POST'])]
    public function carrierDelete(string $carrierId, string $templateId, Request $request): Response
    {
        $carrier = $this->requireCarrierCodeAccess($carrierId);
        $parsedCarrierId = $carrier->getId();

        $this->assertValidCsrfToken($this->carrierCsrfTokenId($parsedCarrierId), $request->request->getString('_token'));

        try {
            $this->manager->deleteForCarrier($parsedCarrierId, $templateId);
            $this->addFlash('success', 'Traeger-Code wurde geloescht.');
        } catch (ScheduleCodeTemplateForbiddenException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        }

        return $this->redirectToRoute('app_carrier_schedule_codes_index', ['carrierId' => $parsedCarrierId->toString()]);
    }

    #[Route('/facilities/{facilityId}/settings/schedule-codes', name: 'app_facility_schedule_codes_index', methods: ['GET'])]
    public function facilityIndex(string $facilityId): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityRepository->findById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->getCarrierId());
        $this->denyAccessUnlessGranted(Permission::FacilityManageSettings->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $carrierId = $facility->getCarrierId();
        $assignedCarrier = $carrierId !== null ? $this->carrierRepository->findById($carrierId) : null;
        $carrierDefs = $carrierId !== null
            ? array_map(
                static fn (ScheduleCodeTemplateEntity $entity): ScheduleCodeDefinition => $entity->toDefinition(),
                $this->templateRepository->findByCarrierId($carrierId),
            )
            : [];
        $facilityDefs = array_map(
            static fn (ScheduleCodeTemplateEntity $entity): ScheduleCodeDefinition => $entity->toDefinition(),
            $this->templateRepository->findByFacilityId($parsedFacilityId),
        );
        $catalog = ScheduleCodeCatalog::merge(
            carrierCodes: $carrierDefs,
            facilityCodes: $facilityDefs,
        );

        $actor = $this->actorProvider->requireCurrentActor();
        $canManageThisCarrier = $this->isGranted(Permission::CarrierManage->value)
            || ($actor->highestRole() === UserRole::Carrier && $carrierId !== null && $actor->carrierId()?->equals($carrierId) === true);

        return $this->render('facility/schedule_codes_facility.html.twig', [
            'facility' => $facility,
            'assignedCarrier' => $assignedCarrier,
            'systemCodes' => $catalog->systemDefinitions(),
            'carrierCodes' => $carrierDefs,
            'facilityCodes' => $facilityDefs,
            'effects' => ScheduleCodeEffect::cases(),
            'counters' => ScheduleCodeCounter::cases(),
            'csrfTokenId' => $this->facilityCsrfTokenId($parsedFacilityId),
            'styleVersion' => $catalog->stylesheetVersionHash(),
            'canManageCarriers' => $canManageThisCarrier,
        ]);
    }

    #[Route('/facilities/{facilityId}/settings/schedule-codes', name: 'app_facility_schedule_codes_create', methods: ['POST'])]
    public function facilityCreate(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityRepository->findById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->getCarrierId());
        $this->denyAccessUnlessGranted(Permission::FacilityManageSettings->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $this->assertValidCsrfToken($this->facilityCsrfTokenId($parsedFacilityId), $request->request->getString('_token'));

        try {
            $input = $this->parseScheduleCodeInput($request);
            $created = $this->manager->createForFacility($parsedFacilityId, $facility->getCarrierId(), $input);
            $this->addFlash('success', sprintf('Einrichtungs-Code "%s" (%s) wurde angelegt.', $created->getCode(), $created->getFullName()));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_schedule_codes_index', ['facilityId' => $parsedFacilityId->toString()]);
    }

    #[Route('/facilities/{facilityId}/settings/schedule-codes/{templateId}/update', name: 'app_facility_schedule_codes_update', methods: ['POST'])]
    public function facilityUpdate(string $facilityId, string $templateId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityRepository->findById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->getCarrierId());
        $this->denyAccessUnlessGranted(Permission::FacilityManageSettings->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $this->assertValidCsrfToken($this->facilityCsrfTokenId($parsedFacilityId), $request->request->getString('_token'));

        try {
            $input = $this->parseScheduleCodeInput($request);
            $updated = $this->manager->updateForFacility($parsedFacilityId, $facility->getCarrierId(), $templateId, $input);
            $this->addFlash('success', sprintf('Einrichtungs-Code "%s" wurde aktualisiert.', $updated->getCode()));
        } catch (ScheduleCodeTemplateForbiddenException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_schedule_codes_index', ['facilityId' => $parsedFacilityId->toString()]);
    }

    #[Route('/facilities/{facilityId}/settings/schedule-codes/{templateId}/toggle', name: 'app_facility_schedule_codes_toggle', methods: ['POST'])]
    public function facilityToggle(string $facilityId, string $templateId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityRepository->findById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->getCarrierId());
        $this->denyAccessUnlessGranted(Permission::FacilityManageSettings->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $this->assertValidCsrfToken($this->facilityCsrfTokenId($parsedFacilityId), $request->request->getString('_token'));

        try {
            $updated = $this->manager->toggleActiveForFacility($parsedFacilityId, $templateId);
            $statusLabel = $updated->isActive() ? 'aktiviert' : 'deaktiviert';
            $this->addFlash('success', sprintf('Einrichtungs-Code "%s" wurde %s.', $updated->getCode(), $statusLabel));
        } catch (ScheduleCodeTemplateForbiddenException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_schedule_codes_index', ['facilityId' => $parsedFacilityId->toString()]);
    }

    #[Route('/facilities/{facilityId}/settings/schedule-codes/{templateId}/delete', name: 'app_facility_schedule_codes_delete', methods: ['POST'])]
    public function facilityDelete(string $facilityId, string $templateId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityRepository->findById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->getCarrierId());
        $this->denyAccessUnlessGranted(Permission::FacilityManageSettings->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $this->assertValidCsrfToken($this->facilityCsrfTokenId($parsedFacilityId), $request->request->getString('_token'));

        try {
            $this->manager->deleteForFacility($parsedFacilityId, $templateId);
            $this->addFlash('success', 'Einrichtungs-Code wurde geloescht.');
        } catch (ScheduleCodeTemplateForbiddenException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        }

        return $this->redirectToRoute('app_facility_schedule_codes_index', ['facilityId' => $parsedFacilityId->toString()]);
    }

    private function parseScheduleCodeInput(Request $request): ScheduleCodeInput
    {
        $effectRaw = trim($request->request->getString('effect'));
        $effect = ScheduleCodeEffect::tryFrom($effectRaw);
        if ($effect === null) {
            throw new \InvalidArgumentException('Bitte eine gueltige Rechenwirkung auswaehlen.');
        }

        $counterRaw = trim($request->request->getString('counter', ScheduleCodeCounter::None->value));
        $counter = ScheduleCodeCounter::tryFrom($counterRaw);
        if ($counter === null) {
            throw new \InvalidArgumentException('Bitte ein gueltiges Konto bzw. einen gueltigen Zaehler auswaehlen.');
        }

        $rawFactor = str_replace(',', '.', trim($request->request->getString('factor', '')));
        $factor = ($rawFactor !== '' && is_numeric($rawFactor)) ? (float) $rawFactor : null;

        $rawCounterDelta = str_replace(',', '.', trim($request->request->getString('counter_delta', '')));
        $explicitCounterDelta = ($rawCounterDelta !== '' && is_numeric($rawCounterDelta)) ? (float) $rawCounterDelta : null;

        $rawAbsenceFraction = str_replace(',', '.', trim($request->request->getString('absence_fraction', '')));
        $explicitAbsenceFraction = ($rawAbsenceFraction !== '' && is_numeric($rawAbsenceFraction)) ? (float) $rawAbsenceFraction : null;

        $absenceFraction = match ($effect) {
            ScheduleCodeEffect::PaidNeutralDay => 1.0,
            ScheduleCodeEffect::PartialPaidAbsence => $explicitAbsenceFraction ?? $factor ?? 0.5,
            default => 0.0,
        };

        $counterDelta = $counter === ScheduleCodeCounter::None
            ? 0.0
            : ($explicitCounterDelta ?? $factor ?? ($effect === ScheduleCodeEffect::PartialPaidAbsence ? $absenceFraction : 1.0));

        $useCustomTextColor = $request->request->has('use_custom_text_color_present')
            ? $request->request->getBoolean('use_custom_text_color', false)
            : trim($request->request->getString('text_color_hex')) !== '';
        $textColorHex = $useCustomTextColor
            ? trim($request->request->getString('text_color_hex'))
            : null;
        if ($textColorHex === '') {
            $textColorHex = null;
        }

        $useCustomBgColor = $request->request->has('use_custom_bg_color_present')
            ? $request->request->getBoolean('use_custom_bg_color', false)
            : trim($request->request->getString('badge_background_hex')) !== '';
        $badgeBackgroundHex = $useCustomBgColor
            ? trim($request->request->getString('badge_background_hex'))
            : null;
        if ($badgeBackgroundHex === '') {
            $badgeBackgroundHex = null;
        }

        $isActive = $request->request->has('is_active_present')
            ? $request->request->getBoolean('is_active', false)
            : true;

        return new ScheduleCodeInput(
            code: $request->request->getString('code'),
            fullName: $request->request->getString('full_name'),
            effect: $effect,
            counter: $counter,
            counterDelta: $counterDelta,
            absenceFraction: $absenceFraction,
            isSensitive: $request->request->getBoolean('is_sensitive', false),
            textColorHex: $textColorHex,
            badgeBackgroundHex: $badgeBackgroundHex,
            aliases: ScheduleCodeDefinition::parseAliasesString($request->request->getString('aliases')),
            sortOrder: $request->request->getInt('sort_order', 0),
            isActive: $isActive,
            requestableOnAbsenceHub: $request->request->getBoolean('requestable_on_absence_hub', false),
            showInAnnualSummary: $request->request->getBoolean('show_in_annual_summary', false),
        );
    }

    private function requireCarrierCodeAccess(string $carrierIdRaw): CarrierEntity
    {
        $actor = $this->actorProvider->requireCurrentActor();
        $parsedCarrierId = $this->parseCarrierId($carrierIdRaw);

        if (!$actor->isSystemAdmin()) {
            $isOwnCarrier = $actor->highestRole() === UserRole::Carrier
                && $actor->carrierId() !== null
                && $actor->carrierId()->equals($parsedCarrierId);

            if (!$isOwnCarrier) {
                throw $this->createAccessDeniedException('Kein Zugriff auf die Notiz- und Code-Vorlagen dieses Traegers.');
            }
        }

        $carrier = $this->carrierRepository->findById($parsedCarrierId);
        if ($carrier === null) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.');
        }

        return $carrier;
    }

    private function carrierCsrfTokenId(CarrierId $carrierId): string
    {
        return 'carrier_schedule_code_manage_'.$carrierId->toString();
    }

    private function facilityCsrfTokenId(FacilityId $facilityId): string
    {
        return 'facility_schedule_code_manage_'.$facilityId->toString();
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
