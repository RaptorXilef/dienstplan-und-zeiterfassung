<?php

declare(strict_types=1);

namespace App\Facility\Infrastructure\Http;

use App\Contracts\Security\Permission;
use App\Facility\Application\FacilityNotFoundException;
use App\Facility\Application\ManageCarriers\AssignFacilityCarrierCommand;
use App\Facility\Application\ManageCarriers\AssignFacilityCarrierHandler;
use App\Facility\Application\ManageCarriers\CarrierNotFoundException;
use App\Facility\Application\ManageCarriers\CreateCarrierCommand;
use App\Facility\Application\ManageCarriers\CreateCarrierHandler;
use App\Facility\Application\ManageCarriers\RenameCarrierCommand;
use App\Facility\Application\ManageCarriers\RenameCarrierHandler;
use App\Facility\Application\Port\CarrierRepositoryInterface;
use App\Facility\Application\Port\FacilityRepositoryInterface;
use App\SharedKernel\Domain\AnnualCutoffDate;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\SchedulePublishEmailScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class CarrierController extends AbstractController
{
    public function __construct(
        private readonly CarrierRepositoryInterface $carrierRepository,
        private readonly FacilityRepositoryInterface $facilityRepository,
        private readonly CreateCarrierHandler $createCarrierHandler,
        private readonly RenameCarrierHandler $renameCarrierHandler,
        private readonly AssignFacilityCarrierHandler $assignFacilityCarrierHandler,
    ) {
    }

    #[Route('/carriers', name: 'app_carrier_index', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);

        $carriers = $this->carrierRepository->findAllOrdered();
        $facilities = $this->facilityRepository->findAllOrdered();

        $facilitiesByCarrierId = [];
        foreach ($facilities as $facility) {
            $carrierId = $facility->getCarrierIdString();
            if ($carrierId !== null) {
                $facilitiesByCarrierId[$carrierId][] = $facility;
            }
        }

        return $this->render('facility/carriers.html.twig', [
            'carriers' => $carriers,
            'facilities' => $facilities,
            'facilitiesByCarrierId' => $facilitiesByCarrierId,
            'schedulePublishEmailScopes' => SchedulePublishEmailScope::cases(),
        ]);
    }

    #[Route('/carriers/create', name: 'app_carrier_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);
        $this->assertValidCsrfToken('carrier_create', $request->request->getString('_token'));

        try {
            $rawShortCode = trim($request->request->getString('short_code'));
            $rawSuffix = trim($request->request->getString('login_domain_suffix'));
            $kioskRetentionUnlimited = $request->request->getBoolean('kiosk_pin_retention_unlimited', false);
            $kioskPinRetentionDays = $kioskRetentionUnlimited
                ? null
                : ($request->request->has('kiosk_pin_retention_days')
                    ? $request->request->getInt('kiosk_pin_retention_days', 30)
                    : 30);

            $cutoffDate = $this->parseCarrierCutoffDate($request);
            $schedulePublishEmailScope = $this->parseCarrierSchedulePublishEmailScope($request);
            $allowFacilityEmailScopeOverride = (
                $request->request->has('allow_facility_schedule_email_scope_override_present')
                || $request->request->has('allow_facility_schedule_email_scope_override')
            )
                ? $request->request->getBoolean('allow_facility_schedule_email_scope_override', false)
                : true;

            $this->createCarrierHandler->handle(new CreateCarrierCommand(
                name: $request->request->getString('name'),
                shortCode: $rawShortCode !== '' ? $rawShortCode : null,
                loginDomainSuffix: $rawSuffix !== '' ? $rawSuffix : null,
                kioskPinRetentionDays: $kioskPinRetentionDays,
                annualSummaryCutoffDate: $cutoffDate,
                schedulePublishEmailScope: $schedulePublishEmailScope,
                allowFacilityScheduleEmailScopeOverride: $allowFacilityEmailScopeOverride,
            ));

            $this->addFlash('success', 'Traeger wurde angelegt.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_carrier_index');
    }

    #[Route('/carriers/{id}/rename', name: 'app_carrier_rename', methods: ['POST'])]
    public function rename(string $id, Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);
        $carrierId = $this->parseCarrierId($id);
        $this->assertValidCsrfToken('carrier_rename_'.$carrierId->toString(), $request->request->getString('_token'));

        try {
            $updateLoginDomain = $request->request->has('short_code') || $request->request->has('login_domain_suffix');
            $rawShortCode = trim($request->request->getString('short_code'));
            $rawSuffix = trim($request->request->getString('login_domain_suffix'));
            $updateKioskPinRetention = $request->request->has('kiosk_pin_retention_present')
                || $request->request->has('kiosk_pin_retention_days')
                || $request->request->has('kiosk_pin_retention_unlimited');
            $kioskRetentionUnlimited = $request->request->getBoolean('kiosk_pin_retention_unlimited', false);
            $kioskPinRetentionDays = $kioskRetentionUnlimited
                ? null
                : $request->request->getInt('kiosk_pin_retention_days', 30);

            $updateAnnualSummaryCutoff = $request->request->has('annual_summary_cutoff_present')
                || $request->request->has('annual_summary_cutoff_month')
                || $request->request->has('annual_summary_cutoff_day');
            $cutoffDate = $updateAnnualSummaryCutoff ? $this->parseCarrierCutoffDate($request) : null;

            $updateSchedulePublishEmailPolicy = $request->request->has('schedule_publish_email_policy_present')
                || $request->request->has('schedule_publish_email_scope')
                || $request->request->has('allow_facility_schedule_email_scope_override');
            $schedulePublishEmailScope = $updateSchedulePublishEmailPolicy
                ? $this->parseCarrierSchedulePublishEmailScope($request)
                : null;
            $allowFacilityEmailScopeOverride = $request->request->getBoolean('allow_facility_schedule_email_scope_override', false);

            $this->renameCarrierHandler->handle(new RenameCarrierCommand(
                carrierId: $carrierId,
                name: $request->request->getString('name'),
                updateLoginDomain: $updateLoginDomain,
                shortCode: $rawShortCode !== '' ? $rawShortCode : null,
                loginDomainSuffix: $rawSuffix !== '' ? $rawSuffix : null,
                updateKioskPinRetention: $updateKioskPinRetention,
                kioskPinRetentionDays: $kioskPinRetentionDays,
                updateAnnualSummaryCutoff: $updateAnnualSummaryCutoff,
                annualSummaryCutoffDate: $cutoffDate,
                updateSchedulePublishEmailPolicy: $updateSchedulePublishEmailPolicy,
                schedulePublishEmailScope: $schedulePublishEmailScope,
                allowFacilityScheduleEmailScopeOverride: $allowFacilityEmailScopeOverride,
            ));

            $this->addFlash('success', 'Traeger wurde aktualisiert.');
        } catch (CarrierNotFoundException) {
            throw new NotFoundHttpException('Traeger wurde nicht gefunden.');
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_carrier_index');
    }

    #[Route('/carriers/assign-facility', name: 'app_carrier_assign_facility', methods: ['POST'])]
    public function assignFacility(Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::CarrierManage->value);
        $this->assertValidCsrfToken('carrier_assign_facility', $request->request->getString('_token'));

        $facilityId = $this->parseFacilityId($request->request->getString('facility_id'));
        $rawCarrierId = trim($request->request->getString('carrier_id'));
        $carrierId = $rawCarrierId !== '' ? $this->parseCarrierId($rawCarrierId) : null;

        try {
            $this->assignFacilityCarrierHandler->handle(new AssignFacilityCarrierCommand(
                facilityId: $facilityId,
                carrierId: $carrierId,
            ));

            $this->addFlash('success', 'Traeger-Zuordnung der Einrichtung wurde aktualisiert.');
        } catch (FacilityNotFoundException|CarrierNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->redirectToRoute('app_carrier_index');
    }

    private function parseCarrierCutoffDate(Request $request): AnnualCutoffDate
    {
        $hasMonth = $request->request->has('annual_summary_cutoff_month');
        $hasDay = $request->request->has('annual_summary_cutoff_day');
        if (!$hasMonth && !$hasDay) {
            return AnnualCutoffDate::calendarYear();
        }

        $month = $request->request->getInt('annual_summary_cutoff_month', AnnualCutoffDate::DEFAULT_MONTH);
        $day = $request->request->getInt('annual_summary_cutoff_day', AnnualCutoffDate::DEFAULT_DAY);

        return AnnualCutoffDate::fromMonthDay($month, $day);
    }

    private function parseCarrierSchedulePublishEmailScope(Request $request): SchedulePublishEmailScope
    {
        if (!$request->request->has('schedule_publish_email_scope')) {
            return SchedulePublishEmailScope::OwnOnly;
        }

        $raw = trim($request->request->getString('schedule_publish_email_scope'));
        if ($raw === '') {
            return SchedulePublishEmailScope::OwnOnly;
        }

        $parsed = SchedulePublishEmailScope::tryFrom($raw);
        if ($parsed === null) {
            throw new \InvalidArgumentException('Ungueltiger Versandumfang fuer "Freigeben & Benachrichtigen".');
        }

        return $parsed;
    }

    private function parseCarrierId(string $id): CarrierId
    {
        try {
            return CarrierId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Traeger-ID.');
        }
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.');
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
