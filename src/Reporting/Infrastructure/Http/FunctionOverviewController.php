<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Http;

use App\Contracts\Security\CurrentActorProviderInterface;
use App\Reporting\Application\FunctionOverview\BuildFunctionOverviewHandler;
use App\Reporting\Application\FunctionOverview\BuildFunctionOverviewQuery;
use App\Reporting\Application\FunctionOverview\FunctionOverviewScope;
use App\Reporting\Application\FunctionOverview\FunctionOverviewView;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Infrastructure\Pdf\PdfDocumentRendererInterface;
use App\Reporting\Infrastructure\Pdf\PdfPaperOrientation;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class FunctionOverviewController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly BuildFunctionOverviewHandler $handler,
        private readonly PdfDocumentRendererInterface $pdfRenderer,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/facilities/{facilityId}/functions', name: 'app_reporting_functions_facility', methods: ['GET'])]
    public function facility(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $report = $this->executeQuery($request, FunctionOverviewScope::Facility, facilityId: $parsedFacilityId);

        return $this->render('reporting/functions.html.twig', [
            'report' => $report,
            'formActionUrl' => $this->generateUrl('app_reporting_functions_facility', ['facilityId' => $parsedFacilityId->toString()]),
            'pdfUrl' => $this->generateUrl(
                'app_reporting_functions_facility_pdf',
                ['facilityId' => $parsedFacilityId->toString()] + $this->buildCarryoverQueryParams($request, $report),
            ),
            'backUrl' => $this->generateUrl('app_reporting_index', ['facilityId' => $parsedFacilityId->toString(), 'year' => $report->planningYear]),
            'backLabel' => 'Alle Berichte',
        ]);
    }

    #[Route('/facilities/{facilityId}/reports/functions/pdf', name: 'app_reporting_functions_facility_pdf', methods: ['GET'])]
    public function facilityPdf(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $report = $this->executeQuery($request, FunctionOverviewScope::Facility, facilityId: $parsedFacilityId, includeAvatarDataUris: true);

        return $this->renderPdf($report);
    }

    #[Route('/region/functions', name: 'app_reporting_functions_regional', methods: ['GET'])]
    public function regional(Request $request): Response
    {
        $report = $this->executeQuery($request, FunctionOverviewScope::Regional);

        return $this->render('reporting/functions.html.twig', [
            'report' => $report,
            'formActionUrl' => $this->generateUrl('app_reporting_functions_regional'),
            'pdfUrl' => $this->generateUrl(
                'app_reporting_functions_regional_pdf',
                $this->buildCarryoverQueryParams($request, $report),
            ),
            'backUrl' => $this->generateUrl('app_facility_index'),
            'backLabel' => 'Zu meinen Einrichtungen',
        ]);
    }

    #[Route('/region/reports/functions/pdf', name: 'app_reporting_functions_regional_pdf', methods: ['GET'])]
    public function regionalPdf(Request $request): Response
    {
        $report = $this->executeQuery($request, FunctionOverviewScope::Regional, includeAvatarDataUris: true);

        return $this->renderPdf($report);
    }

    #[Route('/carriers/{carrierId}/functions', name: 'app_reporting_functions_carrier', methods: ['GET'])]
    public function carrier(string $carrierId, Request $request): Response
    {
        $parsedCarrierId = $this->parseCarrierId($carrierId);
        $report = $this->executeQuery($request, FunctionOverviewScope::Carrier, carrierId: $parsedCarrierId);

        return $this->render('reporting/functions.html.twig', [
            'report' => $report,
            'formActionUrl' => $this->generateUrl('app_reporting_functions_carrier', ['carrierId' => $parsedCarrierId->toString()]),
            'pdfUrl' => $this->generateUrl(
                'app_reporting_functions_carrier_pdf',
                ['carrierId' => $parsedCarrierId->toString()] + $this->buildCarryoverQueryParams($request, $report),
            ),
            'backUrl' => $this->generateUrl('app_facility_index'),
            'backLabel' => 'Zur Uebersicht',
        ]);
    }

    #[Route('/carriers/{carrierId}/reports/functions/pdf', name: 'app_reporting_functions_carrier_pdf', methods: ['GET'])]
    public function carrierPdf(string $carrierId, Request $request): Response
    {
        $parsedCarrierId = $this->parseCarrierId($carrierId);
        $report = $this->executeQuery($request, FunctionOverviewScope::Carrier, carrierId: $parsedCarrierId, includeAvatarDataUris: true);

        return $this->renderPdf($report);
    }

    private function executeQuery(
        Request $request,
        FunctionOverviewScope $scope,
        ?FacilityId $facilityId = null,
        ?CarrierId $carrierId = null,
        bool $includeAvatarDataUris = false,
    ): FunctionOverviewView {
        $actor = $this->actorProvider->requireCurrentActor();

        $rawFunctions = $request->query->all('functions');
        $requestedFunctionCodes = $this->extractStringList($rawFunctions);

        $rawFacilities = $request->query->all('facilities');
        $requestedFacilityIds = $this->extractStringList($rawFacilities);
        if ($requestedFacilityIds === []) {
            $singleFacility = trim($request->query->getString('facility'));
            if ($singleFacility !== '') {
                $requestedFacilityIds = [$singleFacility];
            }
        }

        $filterSubmitted = $request->query->getString('filter_submitted') === '1';
        $showPhotos = $request->query->getString('show_photos') === '1';

        try {
            return $this->handler->handle(new BuildFunctionOverviewQuery(
                scope: $scope,
                actor: $actor,
                facilityId: $facilityId,
                carrierId: $carrierId,
                requestedFunctionCodes: $requestedFunctionCodes,
                filterSubmitted: $filterSubmitted,
                requestedFacilityIds: $requestedFacilityIds,
                showPhotos: $showPhotos,
                includeAvatarDataUris: $includeAvatarDataUris,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }
    }

    private function renderPdf(FunctionOverviewView $report): Response
    {
        $generatedAt = $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i');
        $todayIso = $this->clock->today()->format('Y-m-d');

        $pdfBinary = $this->pdfRenderer->renderTemplate(
            template: 'reporting/pdf/function_overview.html.twig',
            context: [
                'report' => $report,
                'generatedAt' => $generatedAt,
            ],
            documentTitle: $report->title,
            orientation: PdfPaperOrientation::Portrait,
        );

        $baseFilename = match ($report->scope) {
            FunctionOverviewScope::Facility => sprintf('funktionsuebersicht-%s-%s', $report->facilityName ?? 'einrichtung', $todayIso),
            FunctionOverviewScope::Regional => sprintf('funktionsuebersicht-region-%s', $todayIso),
            FunctionOverviewScope::Carrier => sprintf('funktionsuebersicht-%s-%s', $report->carrierName ?? 'organisation', $todayIso),
        };

        $filename = $this->pdfRenderer->sanitizeFilename($baseFilename);
        $response = new Response($pdfBinary);
        $disposition = $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $filename);
        $response->headers->set('Content-Type', 'application/pdf');
        $response->headers->set('Content-Disposition', $disposition);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCarryoverQueryParams(Request $request, FunctionOverviewView $report): array
    {
        $params = [];

        if ($report->filterSubmitted) {
            $params['filter_submitted'] = '1';
            $params['functions'] = $report->selectedFunctionCodes;
        } elseif ($this->extractStringList($request->query->all('functions')) !== []) {
            $params['functions'] = $report->selectedFunctionCodes;
        }

        if ($report->selectedFacilityIds !== []) {
            $params['facilities'] = $report->selectedFacilityIds;
        }

        if ($report->showPhotos) {
            $params['show_photos'] = '1';
        }

        return $params;
    }

    /**
     * @param array<mixed> $values
     *
     * @return list<string>
     */
    private function extractStringList(array $values): array
    {
        $result = [];
        foreach ($values as $value) {
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed !== '') {
                    $result[] = $trimmed;
                }
            }
        }

        return array_values(array_unique($result));
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.', previous: $e);
        }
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
