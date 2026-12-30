<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Reporting\AnnualSummaryExportProviderInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\Security\ExportPasswordPolicy;
use App\SharedKernel\Domain\Security\FacilityExportMode;
use App\SharedKernel\Domain\StaffId;
use App\WorkspaceStorage\Application\Export\FacilityDataExporter;
use App\WorkspaceStorage\Application\Export\FacilityExportRequest;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class FacilityExportController extends AbstractController
{
    public function __construct(
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDataExporter $exporter,
        private readonly AnnualSummaryExportProviderInterface $annualSummaryExportProvider,
    ) {
    }

    #[Route('/facilities/{facilityId}/export', name: 'app_facility_export_index', methods: ['GET'])]
    public function index(string $facilityId): Response
    {
        $parsedId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $subject = FacilityAccessSubject::fromSummary($facility);
        $this->denyAccessUnlessGranted(Permission::FacilityExportData->value, $subject);

        $availableYears = $this->exporter->listAvailableYears($parsedId);
        $availablePeriods = $this->annualSummaryExportProvider->listAvailablePeriods($parsedId);
        $staffOptions = $this->exporter->listFacilityStaffOptions($parsedId);

        $defaultFromDate = sprintf('%04d-01-01', $facility->planningYear);
        $defaultToDate = sprintf('%04d-12-31', $facility->planningYear);

        return $this->render('workspace/export.html.twig', [
            'facility' => $facility,
            'exportModes' => FacilityExportMode::cases(),
            'availableYears' => $availableYears,
            'availablePeriods' => $availablePeriods,
            'staffOptions' => $staffOptions,
            'defaultFromDate' => $defaultFromDate,
            'defaultToDate' => $defaultToDate,
            'minPasswordLength' => ExportPasswordPolicy::MIN_LENGTH,
            'exportPasswordStatusLabel' => ExportPasswordPolicy::statusBadgeLabel(
                $facility->hasFacilityExportPassword,
                $facility->hasCarrierExportPassword,
            ),
            'hasStoredDefaultPassword' => $facility->hasFacilityExportPassword || $facility->hasCarrierExportPassword,
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
        ]);
    }

    #[Route('/facilities/{facilityId}/export/download', name: 'app_facility_export_download', methods: ['POST'])]
    public function download(string $facilityId, Request $request): Response
    {
        $parsedId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $subject = FacilityAccessSubject::fromSummary($facility);
        $this->denyAccessUnlessGranted(Permission::FacilityExportData->value, $subject);

        $this->assertValidCsrfToken('facility_export_download_'.$parsedId->toString(), $request->request->getString('_token'));

        $mode = FacilityExportMode::tryFrom(trim($request->request->getString('export_mode')));
        if ($mode === null) {
            $this->addFlash('error', 'Bitte einen gueltigen Export-Modus auswaehlen.');

            return $this->redirectToRoute('app_facility_export_index', ['facilityId' => $parsedId->toString()]);
        }

        $yearScope = trim($request->request->getString('year_scope', 'all'));
        $allYears = $yearScope !== 'selected';
        $rawSelectedYears = $request->request->all('selected_years');
        $selectedYears = [];
        foreach ($rawSelectedYears as $rawYear) {
            if (is_scalar($rawYear) && is_numeric((string) $rawYear)) {
                $selectedYears[] = (int) $rawYear;
            }
        }

        $staffId = null;
        $rawStaffId = trim($request->request->getString('staff_id'));
        if ($rawStaffId !== '') {
            try {
                $staffId = StaffId::fromString($rawStaffId);
            } catch (\InvalidArgumentException) {
                $this->addFlash('error', 'Ungueltige Mitarbeiter-ID fuer den Einzeldatenexport.');

                return $this->redirectToRoute('app_facility_export_index', ['facilityId' => $parsedId->toString()]);
            }
        }

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $result = $this->exporter->export(
                new FacilityExportRequest(
                    facilityId: $parsedId,
                    mode: $mode,
                    selectedYears: $selectedYears,
                    allYears: $allYears,
                    staffId: $staffId,
                    fromDateIso: $request->request->getString('from_date'),
                    toDateIso: $request->request->getString('to_date'),
                    oneTimePassword: $request->request->getString('one_time_password'),
                    oneTimePasswordConfirmation: $request->request->getString('one_time_password_confirm'),
                ),
                $actor,
            );
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_facility_export_index', ['facilityId' => $parsedId->toString()]);
        }

        $response = new Response($result->zipBinary);
        $disposition = $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $result->filename);
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('Content-Disposition', $disposition);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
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
