<?php

declare(strict_types=1);

namespace App\Reporting\Infrastructure\Http;

use App\Contracts\Facility\CarrierDirectoryInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\AnnualSummary\BuildAnnualSummaryHandler;
use App\Reporting\Application\AnnualSummary\BuildAnnualSummaryQuery;
use App\Reporting\Application\AreaSchedule\BuildAreaScheduleHandler;
use App\Reporting\Application\AreaSchedule\BuildAreaScheduleQuery;
use App\Reporting\Application\EmployeePeriodSchedule\BuildEmployeePeriodScheduleHandler;
use App\Reporting\Application\EmployeePeriodSchedule\BuildEmployeePeriodScheduleQuery;
use App\Reporting\Application\EmployeeTimesheet\BuildBulkMonthlyTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildBulkMonthlyTimesheetQuery;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetQuery;
use App\Reporting\Application\EmployeeTimesheet\UpdateEmployeeTimesheetRemarksCommand;
use App\Reporting\Application\EmployeeTimesheet\UpdateEmployeeTimesheetRemarksHandler;
use App\Reporting\Application\EmployeeTimesheet\UpdateTimesheetRemarksCommand;
use App\Reporting\Application\EmployeeTimesheet\UpdateTimesheetRemarksHandler;
use App\Reporting\Application\PersonalCalendar\BuildPersonalCalendarMonthHandler;
use App\Reporting\Application\PersonalCalendar\BuildPersonalCalendarMonthQuery;
use App\Reporting\Application\PersonalCalendar\BuildPersonalCalendarYearHandler;
use App\Reporting\Application\PersonalCalendar\BuildPersonalCalendarYearQuery;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Application\Projection\MultiYearReportingWorkspaceResolver;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\ReportingStaffNotFoundException;
use App\Reporting\Application\Security\ReportingAccessPolicy;
use App\Reporting\Application\Security\TimesheetSignatureVisibilityPolicy;
use App\Reporting\Application\Signature\SignTimesheetCommand;
use App\Reporting\Application\Signature\SignTimesheetHandler;
use App\Reporting\Application\Signature\SignTimesheetValidationException;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfHandler;
use App\Reporting\Application\WeeklySchedulePdf\BuildWeeklySchedulePdfQuery;
use App\Reporting\Application\YearRollover\ExecuteYearRolloverCommand;
use App\Reporting\Application\YearRollover\ExecuteYearRolloverHandler;
use App\Reporting\Application\YearRollover\PreviewYearRolloverHandler;
use App\Reporting\Application\YearRollover\PreviewYearRolloverQuery;
use App\Reporting\Application\YearRollover\YearRolloverOptions;
use App\Reporting\Application\YearRolloverConflictException;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Infrastructure\Pdf\PdfDocumentRendererInterface;
use App\Reporting\Infrastructure\Pdf\PdfPaperOrientation;
use App\Reporting\Infrastructure\Storage\SignatureStorageService;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\StaffId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class ReportingController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private readonly ClockInterface $clock,
        private readonly BuildEmployeeTimesheetHandler $timesheetHandler,
        private readonly BuildBulkMonthlyTimesheetHandler $bulkTimesheetHandler,
        private readonly UpdateTimesheetRemarksHandler $updateRemarksHandler,
        private readonly UpdateEmployeeTimesheetRemarksHandler $updateEmployeeRemarksHandler,
        private readonly BuildAreaScheduleHandler $areaScheduleHandler,
        private readonly BuildEmployeePeriodScheduleHandler $periodScheduleHandler,
        private readonly BuildAnnualSummaryHandler $annualSummaryHandler,
        private readonly PreviewYearRolloverHandler $previewRolloverHandler,
        private readonly ExecuteYearRolloverHandler $executeRolloverHandler,
        private readonly BuildPersonalCalendarYearHandler $calendarYearHandler,
        private readonly BuildPersonalCalendarMonthHandler $calendarMonthHandler,
        private readonly BuildWeeklySchedulePdfHandler $weeklySchedulePdfHandler,
        private readonly PdfDocumentRendererInterface $pdfRenderer,
        private readonly ReportingAccessPolicy $accessPolicy = new ReportingAccessPolicy(),
        private readonly ?MultiYearWorkspaceCatalogInterface $workspaceCatalog = null,
        private readonly ?CarrierDirectoryInterface $carrierDirectory = null,
        private readonly ?SignTimesheetHandler $signTimesheetHandler = null,
        private readonly ?TimesheetSignatureRepositoryInterface $signatureRepository = null,
        private readonly ?SignatureStorageService $signatureStorage = null,
        private readonly ?TimesheetSignatureVisibilityPolicy $signatureVisibilityPolicy = null,
    ) {
    }

    #[Route('/facilities/{facilityId}/reports', name: 'app_reporting_index', methods: ['GET'])]
    public function index(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ScheduleViewPublic->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $actor = $this->actorProvider->requireCurrentActor();
        $today = $this->clock->today();
        $currentYear = (int) $today->format('Y');
        $year = $this->resolveYearParam($request, $currentYear);
        $defaultMonth = (int) $today->format('Y') === $year ? (int) $today->format('n') : 1;
        $defaultWeek = (int) $today->format('o') === $year ? (int) $today->format('W') : 1;

        $areas = $this->facilityDirectory->findAreasByFacilityId($parsedFacilityId);
        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $availableYears = $resolver->buildAvailableYears($facility, $year, $currentYear);
        $cutoff = $facility->annualSummaryCutoffDate;
        $annualPeriod = $cutoff->resolvePeriodByEndYear($year);
        $nextAnnualPeriod = $year < WorkspaceSnapshot::MAX_PLANNING_YEAR
            ? $cutoff->resolvePeriodByEndYear($year + 1)
            : null;
        $resolvedPeriod = $resolver->resolveForPeriod($facility, $areas, $annualPeriod);
        $snapshot = $resolvedPeriod['primarySnapshot'] ?? null;
        $isDirty = $resolvedPeriod['isDirty'] ?? $this->workspaceRepository->isDirty($parsedFacilityId, $year);

        $canViewSensitive = $this->isGranted(Permission::ScheduleViewSensitive->value, $subject);
        $canViewAnnual = $this->isGranted(Permission::ReportViewAnnual->value, $subject);
        $canRunYearRollover = $this->isGranted(Permission::ReportRunYearRollover->value, $subject);
        $canViewTimesheet = $canViewSensitive
            || ($actor->hasEffectivePermission(Permission::EmployeeViewOwnRecords) && $actor->getLinkedStaffId() !== null);
        $canViewBulkMonthlyTimesheet = $this->accessPolicy->canViewBulkMonthlyTimesheet($actor, $parsedFacilityId, $facility->carrierId);
        $canViewFunctions = $this->accessPolicy->canViewFacilityFunctions($actor, $parsedFacilityId, $facility->carrierId);

        $timesheetStaff = [];
        $periodStaff = [];
        $calendarStaff = [];
        if ($snapshot !== null) {
            foreach ($snapshot->staffMembers as $member) {
                if ($this->accessPolicy->canViewTimesheet($actor, $parsedFacilityId, $member->id, $facility->carrierId)) {
                    $timesheetStaff[] = [
                        'id' => $member->id->toString(),
                        'displayName' => $member->displayName,
                    ];
                }
                if ($this->accessPolicy->canViewEmployeePeriodSchedule($actor, $parsedFacilityId, $member, $facility->carrierId)) {
                    $periodStaff[] = [
                        'id' => $member->id->toString(),
                        'displayName' => $member->displayName,
                    ];
                }
                if ($this->accessPolicy->canViewPersonalCalendar($actor, $parsedFacilityId, $member, $facility->carrierId)) {
                    $calendarStaff[] = [
                        'id' => $member->id->toString(),
                        'displayName' => $member->displayName,
                    ];
                }
            }
        }

        $sortByDisplayName = static fn (array $a, array $b): int => strnatcasecmp($a['displayName'], $b['displayName']);
        usort($timesheetStaff, $sortByDisplayName);
        usort($periodStaff, $sortByDisplayName);
        usort($calendarStaff, $sortByDisplayName);

        return $this->render('reporting/index.html.twig', [
            'facility' => $facility,
            'year' => $year,
            'availableYears' => $availableYears,
            'annualPeriod' => $annualPeriod,
            'nextAnnualPeriod' => $nextAnnualPeriod,
            'cutoffDate' => $cutoff,
            'defaultMonth' => $defaultMonth,
            'defaultWeek' => $defaultWeek,
            'workspaceLoaded' => $snapshot !== null,
            'isDirty' => $isDirty,
            'canViewSensitive' => $canViewSensitive,
            'canViewAnnual' => $canViewAnnual,
            'canRunYearRollover' => $canRunYearRollover,
            'canViewTimesheet' => $canViewTimesheet,
            'canViewBulkMonthlyTimesheet' => $canViewBulkMonthlyTimesheet,
            'canViewFunctions' => $canViewFunctions,
            'timesheetStaff' => $timesheetStaff,
            'periodStaff' => $periodStaff,
            'calendarStaff' => $calendarStaff,
            'linkedStaffId' => $actor->getLinkedStaffId()?->toString(),
            ...$this->buildNavigationPermissions($parsedFacilityId, $facility->carrierId, $facility->timeTrackingEnabled),
        ]);
    }

    #[Route('/facilities/{facilityId}/calendar', name: 'app_calendar_default', methods: ['GET'])]
    public function calendarDefault(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $actor = $this->actorProvider->requireCurrentActor();
        if (
            !$this->isGranted(Permission::ScheduleViewPublic->value, $subject)
            && !$this->accessPolicy->canAccessPersonalHomeFacility($actor, $parsedFacilityId, $facility?->carrierId)
        ) {
            throw $this->createAccessDeniedException('Kein Zugriff auf diesen Kalender.');
        }

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $today = $this->clock->today();
        $year = $this->resolveYearParam($request, (int) $today->format('Y'));
        $month = $request->query->getInt('month', (int) $today->format('Y') === $year ? (int) $today->format('n') : 1);
        $month = max(1, min(12, $month));
        $viewMode = strtolower(trim($request->query->getString('view')));

        $targetStaffId = $this->resolveCalendarStaffId($parsedFacilityId, $facility, $actor, $year, null, $request);
        if ($targetStaffId === null) {
            $this->addFlash('error', 'Fuer den Kalender steht aktuell kein freigegebener Mitarbeiterdatensatz zur Verfuegung.');

            return $this->redirectToRoute('app_reporting_index', ['facilityId' => $parsedFacilityId->toString()]);
        }

        if ($viewMode === 'year') {
            return $this->redirectToRoute('app_calendar_year', [
                'facilityId' => $parsedFacilityId->toString(),
                'year' => $year,
                'staffId' => $targetStaffId->toString(),
            ]);
        }

        return $this->redirectToRoute('app_calendar_month', [
            'facilityId' => $parsedFacilityId->toString(),
            'year' => $year,
            'month' => $month,
            'staffId' => $targetStaffId->toString(),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/calendar/year/{year}/{staffId}',
        name: 'app_calendar_year',
        requirements: ['year' => '\d{4}'],
        defaults: ['staffId' => null],
        methods: ['GET'],
    )]
    public function calendarYear(string $facilityId, int $year, ?string $staffId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $actor = $this->actorProvider->requireCurrentActor();
        $hasSchedulePublicAccess = $this->isGranted(Permission::ScheduleViewPublic->value, $subject);
        if (
            !$hasSchedulePublicAccess
            && !$this->accessPolicy->canAccessPersonalHomeFacility($actor, $parsedFacilityId, $facility?->carrierId)
        ) {
            throw $this->createAccessDeniedException('Kein Zugriff auf diesen Jahreskalender.');
        }

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $targetStaffId = $this->resolveCalendarStaffId($parsedFacilityId, $facility, $actor, $year, $staffId, $request);
        if ($targetStaffId === null) {
            $this->addFlash('error', 'Fuer den Jahreskalender steht aktuell kein Mitarbeiterdatensatz zur Verfuegung.');

            return $this->redirectToRoute('app_reporting_index', ['facilityId' => $parsedFacilityId->toString()]);
        }

        try {
            $view = $this->calendarYearHandler->handle(new BuildPersonalCalendarYearQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                staffId: $targetStaffId,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|ReportingStaffNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        $canPlanTeamSchedule = $hasSchedulePublicAccess && (
            $this->isGranted(Permission::ScheduleEdit->value, $subject)
            || $this->isGranted(Permission::ScheduleViewSensitive->value, $subject)
        );

        $requestedMonth = $request->query->getInt('month', 0);
        $hasExplicitMonth = $requestedMonth >= 1 && $requestedMonth <= 12;
        $selectedMonth = $hasExplicitMonth
            ? $requestedMonth
            : ($year === (int) $this->clock->today()->format('Y')
                ? (int) $this->clock->today()->format('n')
                : 1);

        return $this->render('reporting/calendar_year.html.twig', [
            'calendar' => $view,
            'selectedMonth' => $selectedMonth,
            'hasExplicitMonth' => $hasExplicitMonth,
            'canPlanTeamSchedule' => $canPlanTeamSchedule,
            ...$this->buildNavigationPermissions($parsedFacilityId, $facility->carrierId, $facility->timeTrackingEnabled),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/calendar/month/{year}/{month}/{staffId}',
        name: 'app_calendar_month',
        requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'],
        defaults: ['staffId' => null],
        methods: ['GET'],
    )]
    public function calendarMonth(string $facilityId, int $year, int $month, ?string $staffId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $actor = $this->actorProvider->requireCurrentActor();
        $hasSchedulePublicAccess = $this->isGranted(Permission::ScheduleViewPublic->value, $subject);
        if (
            !$hasSchedulePublicAccess
            && !$this->accessPolicy->canAccessPersonalHomeFacility($actor, $parsedFacilityId, $facility?->carrierId)
        ) {
            throw $this->createAccessDeniedException('Kein Zugriff auf diesen Monatskalender.');
        }

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $targetStaffId = $this->resolveCalendarStaffId($parsedFacilityId, $facility, $actor, $year, $staffId, $request);
        if ($targetStaffId === null) {
            $this->addFlash('error', 'Fuer den Monatskalender steht aktuell kein Mitarbeiterdatensatz zur Verfuegung.');

            return $this->redirectToRoute('app_reporting_index', ['facilityId' => $parsedFacilityId->toString()]);
        }

        try {
            $view = $this->calendarMonthHandler->handle(new BuildPersonalCalendarMonthQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                month: $month,
                staffId: $targetStaffId,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|ReportingStaffNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        $rawFocus = trim($request->query->getString('focus'));
        $focusDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawFocus) === 1 ? $rawFocus : null;

        $canPlanTeamSchedule = $hasSchedulePublicAccess && (
            $this->isGranted(Permission::ScheduleEdit->value, $subject)
            || $this->isGranted(Permission::ScheduleViewSensitive->value, $subject)
        );

        return $this->render('reporting/calendar_month.html.twig', [
            'calendar' => $view,
            'focusDate' => $focusDate,
            'canPlanTeamSchedule' => $canPlanTeamSchedule,
            ...$this->buildNavigationPermissions($parsedFacilityId, $facility->carrierId, $facility->timeTrackingEnabled),
        ]);
    }

    #[Route('/facilities/{facilityId}/reports/timesheet', name: 'app_reporting_timesheet_default', methods: ['GET'])]
    public function timesheetDefault(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $actor = $this->actorProvider->requireCurrentActor();
        if (
            !$this->isGranted(Permission::ScheduleViewPublic->value, $subject)
            && !$this->accessPolicy->canAccessPersonalHomeFacility($actor, $parsedFacilityId, $facility?->carrierId)
        ) {
            throw $this->createAccessDeniedException('Kein Zugriff auf die Mitarbeiter-Zeiterfassung.');
        }

        $canViewSensitive = $this->isGranted(Permission::ScheduleViewSensitive->value, $subject);

        if (!$canViewSensitive) {
            $linkedStaffId = $actor->getLinkedStaffId();
            if (
                $linkedStaffId === null
                || !$this->accessPolicy->canViewTimesheet($actor, $parsedFacilityId, $linkedStaffId, $facility?->carrierId)
            ) {
                throw $this->createAccessDeniedException('Kein Zugriff auf die Mitarbeiter-Zeiterfassung.');
            }
        }

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $today = $this->clock->today();
        $year = $this->resolveYearParam($request, (int) $today->format('Y'));
        $month = $request->query->getInt('month', (int) $today->format('Y') === $year ? (int) $today->format('n') : 1);
        $month = max(1, min(12, $month));

        $requestedStaff = trim($request->query->getString('staff'));
        if ($requestedStaff !== '') {
            $targetStaffId = $this->parseStaffId($requestedStaff);

            return $this->redirectToRoute('app_reporting_timesheet', [
                'facilityId' => $parsedFacilityId->toString(),
                'staffId' => $targetStaffId->toString(),
                'year' => $year,
                'month' => $month,
            ]);
        }

        if (!$canViewSensitive) {
            $linkedStaffId = $actor->getLinkedStaffId();
            if ($linkedStaffId === null) {
                throw $this->createAccessDeniedException('Ihrem Konto ist kein Mitarbeiterdatensatz zugeordnet.');
            }

            return $this->redirectToRoute('app_reporting_timesheet', [
                'facilityId' => $parsedFacilityId->toString(),
                'staffId' => $linkedStaffId->toString(),
                'year' => $year,
                'month' => $month,
            ]);
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($parsedFacilityId);
        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $snapshot = $resolver->resolveForYear($facility, $areas, $year);
        if ($snapshot === null || $snapshot->staffMembers === []) {
            $this->addFlash('error', 'Fuer die Zeiterfassung ist noch kein Mitarbeiter im Arbeitsbereich vorhanden.');

            return $this->redirectToRoute('app_reporting_index', ['facilityId' => $parsedFacilityId->toString()]);
        }

        $firstStaff = $snapshot->staffMembers[0];

        return $this->redirectToRoute('app_reporting_timesheet', [
            'facilityId' => $parsedFacilityId->toString(),
            'staffId' => $firstStaff->id->toString(),
            'year' => $year,
            'month' => $month,
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/reports/timesheet/bulk/{year}/{month}',
        name: 'app_reporting_timesheet_bulk',
        requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'],
        methods: ['GET'],
    )]
    public function timesheetBulk(string $facilityId, int $year, int $month, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ScheduleViewSensitive->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();
        if (!$this->accessPolicy->canViewBulkMonthlyTimesheet($actor, $parsedFacilityId, $facility?->carrierId)) {
            throw $this->createAccessDeniedException('Die Sammel-Zeiterfassung ist nur fuer Leitung, Traeger und Administration verfuegbar.');
        }

        $rawArea = trim($request->query->getString('area'));
        $selectedAreaId = $rawArea !== '' ? $this->parseAreaId($rawArea) : null;

        try {
            $view = $this->bulkTimesheetHandler->handle(new BuildBulkMonthlyTimesheetQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                month: $month,
                actor: $actor,
                selectedAreaId: $selectedAreaId,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->render('reporting/timesheet_bulk.html.twig', [
            'bulk' => $view,
            ...$this->buildNavigationPermissions($parsedFacilityId, $facility?->carrierId, $facility !== null && $facility->timeTrackingEnabled),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/reports/timesheet/bulk/{year}/{month}/pdf',
        name: 'app_reporting_timesheet_bulk_pdf',
        requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'],
        methods: ['GET'],
    )]
    public function timesheetBulkPdf(string $facilityId, int $year, int $month, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ScheduleViewSensitive->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();
        if (!$this->accessPolicy->canViewBulkMonthlyTimesheet($actor, $parsedFacilityId, $facility?->carrierId)) {
            throw $this->createAccessDeniedException('Der Sammel-PDF-Export ist nur fuer Leitung, Traeger und Administration verfuegbar.');
        }

        $rawArea = trim($request->query->getString('area'));
        $selectedAreaId = $rawArea !== '' ? $this->parseAreaId($rawArea) : null;

        try {
            $view = $this->bulkTimesheetHandler->handle(new BuildBulkMonthlyTimesheetQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                month: $month,
                actor: $actor,
                selectedAreaId: $selectedAreaId,
                includeSignatureImageDataUri: true,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        if (!$view->workspaceLoaded) {
            throw new NotFoundHttpException('Fuer das gewaehlte Jahr liegt kein Arbeitsbereich vor.');
        }

        $areaSuffix = $view->selectedAreaName !== null ? ' - '.$view->selectedAreaName : '';
        $documentTitle = sprintf('Sammel-Zeiterfassung %s %d - %s%s', $view->monthName, $view->year, $view->facilityName, $areaSuffix);
        $pdfBinary = $this->pdfRenderer->renderTemplate(
            template: 'reporting/pdf/timesheet_bulk.html.twig',
            context: [
                'bulk' => $view,
                'generatedAt' => $this->formatGeneratedAt(),
            ],
            documentTitle: $documentTitle,
            orientation: PdfPaperOrientation::Portrait,
        );

        $filenameSuffix = $view->selectedAreaName !== null ? '-'.$view->selectedAreaName : '';

        return $this->createPdfDownloadResponse(
            $pdfBinary,
            sprintf('sammel-zeiterfassung-%04d-%02d-%s%s', $view->year, $view->month, $view->facilityName, $filenameSuffix),
        );
    }

    #[Route(
        '/facilities/{facilityId}/reports/timesheet/{staffId}/{year}/{month}',
        name: 'app_reporting_timesheet',
        requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'],
        methods: ['GET'],
    )]
    public function timesheet(string $facilityId, string $staffId, int $year, int $month): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);

        $subject = FacilityAccessSubject::forEmployee($parsedFacilityId, $parsedStaffId, null, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::EmployeeViewOwnRecords->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $view = $this->timesheetHandler->handle(new BuildEmployeeTimesheetQuery(
                facilityId: $parsedFacilityId,
                staffId: $parsedStaffId,
                year: $year,
                month: $month,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|ReportingStaffNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->render('reporting/timesheet.html.twig', [
            'timesheet' => $view,
            'canViewBulkMonthlyTimesheet' => $this->accessPolicy->canViewBulkMonthlyTimesheet($actor, $parsedFacilityId, $facility?->carrierId),
            'remarksCsrfTokenId' => sprintf('timesheet_remarks_%s_%s_%d_%d', $view->facilityId, $view->staffId, $view->year, $view->month),
            'employeeRemarksCsrfTokenId' => sprintf('timesheet_employee_remarks_%s_%s_%d_%d', $view->facilityId, $view->staffId, $view->year, $view->month),
            'signCsrfTokenId' => sprintf('timesheet_sign_%s_%s_%d_%d', $view->facilityId, $view->staffId, $view->year, $view->month),
            ...$this->buildNavigationPermissions($parsedFacilityId, $facility?->carrierId, $facility !== null && $facility->timeTrackingEnabled),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/reports/timesheet/{staffId}/{year}/{month}/sign',
        name: 'app_reporting_timesheet_sign',
        requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'],
        methods: ['POST'],
    )]
    public function signTimesheet(string $facilityId, string $staffId, int $year, int $month, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $actor = $this->actorProvider->requireCurrentActor();
        $isKioskSession = $this->isKioskSession($request);
        $visibilityPolicy = $this->signatureVisibilityPolicy ?? new TimesheetSignatureVisibilityPolicy($this->accessPolicy);

        if (!$visibilityPolicy->isAuthorizedSigner($actor, $facility, $parsedStaffId, $isKioskSession)) {
            throw $this->createAccessDeniedException('Nur die betroffene Mitarbeiterin bzw. der betroffene Mitarbeiter darf die eigene Monats-Zeiterfassung elektronisch unterschreiben.');
        }

        $tokenId = sprintf('timesheet_sign_%s_%s_%d_%d', $parsedFacilityId->toString(), $parsedStaffId->toString(), $year, $month);
        $this->assertValidCsrfToken($tokenId, $request->request->getString('_token'));

        $rawMode = trim($request->request->getString('signature_mode', TimesheetSignatureMode::TypedName->value));
        $mode = TimesheetSignatureMode::tryFrom($rawMode);
        if ($mode === null) {
            $this->addFlash('error', 'Ungueltiger Unterschriftsmodus ausgewaehlt.');

            return $this->redirectToRoute('app_reporting_timesheet', [
                'facilityId' => $parsedFacilityId->toString(),
                'staffId' => $parsedStaffId->toString(),
                'year' => $year,
                'month' => $month,
            ]);
        }

        if ($this->signTimesheetHandler === null) {
            throw new \LogicException('SignTimesheetHandler is not configured.');
        }

        try {
            $result = $this->signTimesheetHandler->handle(new SignTimesheetCommand(
                facilityId: $parsedFacilityId,
                staffId: $parsedStaffId,
                year: $year,
                month: $month,
                actor: $actor,
                confirmAccuracy: $request->request->getBoolean('confirm_accuracy', false),
                signatureMode: $mode,
                typedName: $request->request->getString('signature_typed_name'),
                signatureImageDataUri: $request->request->getString('signature_image_data'),
                isKioskSession: $isKioskSession,
            ));

            if ($result->alreadySigned) {
                $this->addFlash('info', 'Diese Monats-Zeiterfassung ist bereits gueltig elektronisch unterschrieben.');
            } elseif ($result->wasResignAfterChange) {
                $this->addFlash('success', sprintf(
                    'Die Monats-Zeiterfassung wurde nach Aenderung erneut elektronisch unterschrieben (Revision %d, Pruefsumme %s).',
                    $result->signature->getRevision(),
                    $result->signature->getShortHash(),
                ));
            } else {
                $this->addFlash('success', sprintf(
                    'Die Monats-Zeiterfassung wurde elektronisch unterschrieben (EES, Pruefsumme %s).',
                    $result->signature->getShortHash(),
                ));
            }
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (SignTimesheetValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        } catch (ReportingFacilityNotFoundException|ReportingStaffNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->redirectToRoute('app_reporting_timesheet', [
            'facilityId' => $parsedFacilityId->toString(),
            'staffId' => $parsedStaffId->toString(),
            'year' => $year,
            'month' => $month,
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/reports/timesheet/{staffId}/{year}/{month}/signature-image',
        name: 'app_reporting_timesheet_signature_image',
        requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'],
        methods: ['GET'],
    )]
    public function timesheetSignatureImage(string $facilityId, string $staffId, int $year, int $month, Request $request): Response
    {
        $actor = $this->actorProvider->getCurrentActor();
        if ($actor === null || !$actor->isActive() || $this->isKioskSession($request)) {
            throw $this->createAccessDeniedException('Keine Berechtigung fuer diese Unterschriftsgrafik.');
        }

        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $carrier = $facility->carrierId !== null
            ? $this->carrierDirectory?->findById($facility->carrierId)
            : null;
        $visibilityPolicy = $this->signatureVisibilityPolicy ?? new TimesheetSignatureVisibilityPolicy($this->accessPolicy);

        if (!$visibilityPolicy->canViewSignature($actor, $facility, $carrier, $parsedStaffId, false)) {
            throw $this->createAccessDeniedException('Keine Berechtigung zum Einsehen dieser elektronischen Unterschrift.');
        }

        if ($this->signatureRepository === null || $this->signatureStorage === null) {
            throw new NotFoundHttpException('Unterschriftsgrafik wurde nicht gefunden.');
        }

        $requestedRevision = $request->query->getInt('revision', 0);
        $signature = $requestedRevision > 0
            ? $this->signatureRepository->findByRevisionForMonth($parsedFacilityId, $parsedStaffId, $year, $month, $requestedRevision)
            : $this->signatureRepository->findActiveForMonth($parsedFacilityId, $parsedStaffId, $year, $month);

        if ($signature === null || !$signature->hasSignatureImage()) {
            throw new NotFoundHttpException('Fuer diesen Monat liegt keine gezeichnete Unterschriftsgrafik vor.');
        }

        $path = $this->signatureStorage->resolvePath($signature->getSignatureImageFilename());
        if ($path === null) {
            throw new NotFoundHttpException('Unterschriftsgrafik wurde nicht gefunden.');
        }

        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'image/png');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Content-Disposition', 'inline');

        return $response;
    }

    private function isKioskSession(Request $request): bool
    {
        if (!$request->hasSession()) {
            return false;
        }

        $session = $request->getSession();
        if (!$request->hasPreviousSession() && !$session->isStarted()) {
            return false;
        }

        $kioskFacilityId = $session->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID);

        return is_string($kioskFacilityId) && $kioskFacilityId !== '';
    }

    #[Route(
        '/facilities/{facilityId}/reports/timesheet/{staffId}/{year}/{month}/pdf',
        name: 'app_reporting_timesheet_pdf',
        requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'],
        methods: ['GET'],
    )]
    public function timesheetPdf(string $facilityId, string $staffId, int $year, int $month): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);

        $subject = FacilityAccessSubject::forEmployee($parsedFacilityId, $parsedStaffId, null, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::EmployeeViewOwnRecords->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $view = $this->timesheetHandler->handle(new BuildEmployeeTimesheetQuery(
                facilityId: $parsedFacilityId,
                staffId: $parsedStaffId,
                year: $year,
                month: $month,
                actor: $actor,
                includeSignatureImageDataUri: true,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|ReportingStaffNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        if (!$view->workspaceLoaded) {
            throw new NotFoundHttpException('Fuer das gewaehlte Jahr liegt kein Arbeitsbereich vor.');
        }

        $documentTitle = sprintf('%s %s %d - %s', $view->documentTitle, $view->monthName, $view->year, $view->staffDisplayName);
        $pdfBinary = $this->pdfRenderer->renderTemplate(
            template: 'reporting/pdf/timesheet.html.twig',
            context: [
                'timesheet' => $view,
                'generatedAt' => $this->formatGeneratedAt(),
            ],
            documentTitle: $documentTitle,
            orientation: PdfPaperOrientation::Portrait,
        );

        return $this->createPdfDownloadResponse(
            $pdfBinary,
            sprintf('zeiterfassung-%04d-%02d-%s', $view->year, $view->month, $view->staffDisplayName),
        );
    }

    #[Route(
        '/facilities/{facilityId}/reports/timesheet/{staffId}/{year}/{month}/remarks',
        name: 'app_reporting_timesheet_remarks',
        requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'],
        methods: ['POST'],
    )]
    public function updateTimesheetRemarks(string $facilityId, string $staffId, int $year, int $month, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);

        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ScheduleViewSensitive->value, $subject);
        $this->denyAccessUnlessGranted(Permission::ScheduleEdit->value, $subject);

        $tokenId = sprintf('timesheet_remarks_%s_%s_%d_%d', $parsedFacilityId->toString(), $parsedStaffId->toString(), $year, $month);
        $this->assertValidCsrfToken($tokenId, $request->request->getString('_token'));

        $rawRemarks = $request->request->all('remarks');
        /** @var array<string, string> $remarksByDate */
        $remarksByDate = [];
        foreach ($rawRemarks as $isoDate => $remark) {
            if (is_string($isoDate) && is_string($remark)) {
                $remarksByDate[$isoDate] = $remark;
            }
        }

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $this->updateRemarksHandler->handle(new UpdateTimesheetRemarksCommand(
                facilityId: $parsedFacilityId,
                staffId: $parsedStaffId,
                year: $year,
                month: $month,
                remarksByIsoDate: $remarksByDate,
                actor: $actor,
            ));

            $this->addFlash('success', 'Bemerkungen fuer die Zeiterfassung wurden gespeichert.');
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        } catch (ReportingFacilityNotFoundException|ReportingStaffNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->resolveSafeRedirectResponse($request, 'app_reporting_timesheet', [
            'facilityId' => $parsedFacilityId->toString(),
            'staffId' => $parsedStaffId->toString(),
            'year' => $year,
            'month' => $month,
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/reports/timesheet/{staffId}/{year}/{month}/employee-remarks',
        name: 'app_reporting_timesheet_employee_remarks',
        requirements: ['year' => '\d{4}', 'month' => '\d{1,2}'],
        methods: ['POST'],
    )]
    public function updateEmployeeTimesheetRemarks(string $facilityId, string $staffId, int $year, int $month, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);

        $subject = FacilityAccessSubject::forEmployee($parsedFacilityId, $parsedStaffId, null, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::EmployeeViewOwnRecords->value, $subject);

        $tokenId = sprintf('timesheet_employee_remarks_%s_%s_%d_%d', $parsedFacilityId->toString(), $parsedStaffId->toString(), $year, $month);
        $this->assertValidCsrfToken($tokenId, $request->request->getString('_token'));

        $rawNotes = $request->request->all('employee_remarks');
        /** @var array<string, string> $notesByDate */
        $notesByDate = [];
        foreach ($rawNotes as $isoDate => $note) {
            if (is_string($isoDate) && is_string($note)) {
                $notesByDate[$isoDate] = $note;
            }
        }

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $this->updateEmployeeRemarksHandler->handle(new UpdateEmployeeTimesheetRemarksCommand(
                facilityId: $parsedFacilityId,
                staffId: $parsedStaffId,
                year: $year,
                month: $month,
                employeeNotesByIsoDate: $notesByDate,
                actor: $actor,
            ));

            $this->addFlash('success', 'Eigene Bemerkungen wurden gespeichert.');
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        } catch (ReportingFacilityNotFoundException|ReportingStaffNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->resolveSafeRedirectResponse($request, 'app_reporting_timesheet', [
            'facilityId' => $parsedFacilityId->toString(),
            'staffId' => $parsedStaffId->toString(),
            'year' => $year,
            'month' => $month,
        ]);
    }

    #[Route('/facilities/{facilityId}/reports/areas', name: 'app_reporting_areas_default', methods: ['GET'])]
    public function areasDefault(string $facilityId): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ScheduleViewPublic->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $todayWeek = IsoWeek::fromDate($this->clock->today());

        return $this->redirectToRoute('app_reporting_areas', [
            'facilityId' => $parsedFacilityId->toString(),
            'year' => $todayWeek->year,
            'week' => $todayWeek->week,
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/reports/areas/{year}/{week}',
        name: 'app_reporting_areas',
        requirements: ['year' => '\d{4}', 'week' => '\d{1,2}'],
        methods: ['GET'],
    )]
    public function areaSchedule(string $facilityId, int $year, int $week, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ScheduleViewPublic->value, $subject);

        $rawArea = trim($request->query->getString('area'));
        $selectedAreaId = $rawArea !== '' ? $this->parseAreaId($rawArea) : null;
        $useShortNames = $request->query->getBoolean('compact', false);
        $showWeekend = $request->query->getBoolean('weekend', false);
        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $view = $this->areaScheduleHandler->handle(new BuildAreaScheduleQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                weekNumber: $week,
                selectedAreaId: $selectedAreaId,
                actor: $actor,
                useShortNames: $useShortNames,
                showWeekend: $showWeekend,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->render('reporting/area_schedule.html.twig', [
            'report' => $view,
            'canDownloadPdf' => !($actor->highestRole() === UserRole::Mitarbeiter && $facility !== null && !$facility->employeesCanViewTeamSchedule),
            ...$this->buildNavigationPermissions($parsedFacilityId, $facility?->carrierId, $facility !== null && $facility->timeTrackingEnabled),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/reports/areas/{year}/{week}/pdf',
        name: 'app_reporting_areas_pdf',
        requirements: ['year' => '\d{4}', 'week' => '\d{1,2}'],
        methods: ['GET'],
    )]
    public function areaSchedulePdf(string $facilityId, int $year, int $week, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ScheduleViewPublic->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();
        if ($actor->highestRole() === UserRole::Mitarbeiter && $facility !== null && !$facility->employeesCanViewTeamSchedule) {
            throw $this->createAccessDeniedException('Der Bereichsplan-PDF-Export ist fuer Mitarbeitende nur bei freigegebener Gesamtplan-Einsicht verfuegbar.');
        }

        $rawArea = trim($request->query->getString('area'));
        $selectedAreaId = $rawArea !== '' ? $this->parseAreaId($rawArea) : null;
        $useShortNames = $request->query->getBoolean('compact', false);
        $showWeekend = $request->query->getBoolean('weekend', false);

        try {
            $view = $this->areaScheduleHandler->handle(new BuildAreaScheduleQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                weekNumber: $week,
                selectedAreaId: $selectedAreaId,
                actor: $actor,
                useShortNames: $useShortNames,
                showWeekend: $showWeekend,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        if (!$view->workspaceLoaded) {
            throw new NotFoundHttpException('Fuer das gewaehlte Jahr liegt kein Arbeitsbereich vor.');
        }

        $documentTitle = sprintf('Bereichsplan KW %d/%d - %s', $view->weekNumber, $view->year, $view->facilityName);
        $pdfBinary = $this->pdfRenderer->renderTemplate(
            template: 'reporting/pdf/area_schedule.html.twig',
            context: [
                'report' => $view,
                'generatedAt' => $this->formatGeneratedAt(),
            ],
            documentTitle: $documentTitle,
            orientation: PdfPaperOrientation::Landscape,
        );

        return $this->createPdfDownloadResponse(
            $pdfBinary,
            sprintf('bereichsplan-%04d-kw%02d', $view->year, $view->weekNumber),
        );
    }

    #[Route(
        '/facilities/{facilityId}/reports/weekly-schedule/{year}/{week}/pdf',
        name: 'app_reporting_weekly_schedule_pdf',
        requirements: ['year' => '\d{4}', 'week' => '\d{1,2}'],
        methods: ['GET'],
    )]
    public function weeklySchedulePdf(string $facilityId, int $year, int $week, Request $request): Response
    {
        if ($this->isKioskSession($request)) {
            throw $this->createAccessDeniedException('Im Kiosk-PIN-Modus ist der PDF-Export nicht verfuegbar.');
        }

        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $actor = $this->actorProvider->requireCurrentActor();

        $rawView = strtolower(trim($request->query->getString('view')));
        $rawStaff = trim($request->query->getString('staff'));
        if ($rawStaff === '') {
            $rawStaff = trim($request->query->getString('staffId'));
        }
        $personalOnly = $rawView === 'personal' || $rawStaff !== '';
        $targetStaffId = $rawStaff !== '' ? $this->parseStaffId($rawStaff) : null;

        $hasSchedulePublicAccess = $this->isGranted(Permission::ScheduleViewPublic->value, $subject);

        if ($personalOnly) {
            $effectiveStaffId = $targetStaffId ?? $actor->getLinkedStaffId();
            if (
                $effectiveStaffId === null
                || (
                    !$hasSchedulePublicAccess
                    && !$this->accessPolicy->canAccessPersonalHomeFacility($actor, $parsedFacilityId, $facility?->carrierId)
                )
                || !$this->accessPolicy->canExportPersonalWeeklySchedulePdfForTarget(
                    $actor,
                    $parsedFacilityId,
                    $effectiveStaffId,
                    $facility?->carrierId,
                )
            ) {
                throw $this->createAccessDeniedException('Kein Zugriff auf diesen persoenlichen Wochenplan-PDF-Export.');
            }
            $targetStaffId = $effectiveStaffId;
        } else {
            $this->denyAccessUnlessGranted(Permission::ScheduleViewPublic->value, $subject);

            $canExportTeam = $this->accessPolicy->canExportWeeklySchedulePdf($actor, $parsedFacilityId, $facility?->carrierId)
                || $this->accessPolicy->canExportEmployeeTeamWeeklySchedulePdf(
                    $actor,
                    $parsedFacilityId,
                    $facility !== null && $facility->employeesCanViewTeamSchedule,
                    $facility?->carrierId,
                );
            if (!$canExportTeam) {
                throw $this->createAccessDeniedException('Der Team-Wochenplan-PDF-Export ist fuer diese Ansicht nicht freigegeben.');
            }
        }

        $rawMode = strtolower(trim($request->query->getString('mode', BuildWeeklySchedulePdfQuery::MODE_NORMAL)));
        $mode = $rawMode === BuildWeeklySchedulePdfQuery::MODE_SIMPLE
            ? BuildWeeklySchedulePdfQuery::MODE_SIMPLE
            : BuildWeeklySchedulePdfQuery::MODE_NORMAL;

        $canViewDraft = $this->accessPolicy->canViewDraftWeeklySchedulePdf($actor, $parsedFacilityId, $facility?->carrierId);
        $rawSource = strtolower(trim($request->query->getString('source', BuildWeeklySchedulePdfQuery::SOURCE_DRAFT)));
        $source = (!$canViewDraft || $rawSource === BuildWeeklySchedulePdfQuery::SOURCE_PUBLISHED)
            ? BuildWeeklySchedulePdfQuery::SOURCE_PUBLISHED
            : BuildWeeklySchedulePdfQuery::SOURCE_DRAFT;

        $rawArea = trim($request->query->getString('area'));
        $selectedAreaId = (!$personalOnly && $rawArea !== '') ? $this->parseAreaId($rawArea) : null;

        $rawDetail = trim($request->query->getString('detail'));
        $requestedDetailLevel = ($rawDetail !== '' && ctype_digit($rawDetail)) ? (int) $rawDetail : null;

        $showWeekend = $request->query->getBoolean('weekend', false);
        $useShortNames = $request->query->getBoolean('compact', false);

        try {
            $view = $this->weeklySchedulePdfHandler->handle(new BuildWeeklySchedulePdfQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                weekNumber: $week,
                actor: $actor,
                mode: $mode,
                source: $source,
                selectedAreaId: $selectedAreaId,
                requestedDetailLevel: $requestedDetailLevel,
                showWeekend: $showWeekend,
                useShortNames: $useShortNames,
                personalOnly: $personalOnly,
                targetStaffId: $targetStaffId,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        if (!$view->workspaceLoaded) {
            throw new NotFoundHttpException('Fuer das gewaehlte Jahr liegt kein Arbeitsbereich vor.');
        }

        $isSimple = $view->isSimpleMode();
        $template = $isSimple
            ? 'reporting/pdf/weekly_schedule_simple.html.twig'
            : 'reporting/pdf/weekly_schedule_normal.html.twig';

        if ($view->personalOnly) {
            $documentTitle = sprintf(
                'Persoenlicher Wochenplan KW %02d/%04d - %s',
                $view->weekNumber,
                $view->year,
                $view->personalStaffDisplayName ?? $view->facilityName,
            );
            $filenameSuffix = 'persoenlich-'.($view->personalStaffDisplayName ?? 'mitarbeiter');
        } else {
            $documentTitle = $isSimple
                ? sprintf('Dienstplan (Aushang) KW %02d/%04d - %s', $view->weekNumber, $view->year, $view->facilityName)
                : sprintf('Wochenplan KW %02d/%04d - %s', $view->weekNumber, $view->year, $view->facilityName);
            $filenameSuffix = $isSimple ? 'aushang' : 'normal';
        }

        $pdfBinary = $this->pdfRenderer->renderTemplate(
            template: $template,
            context: [
                'report' => $view,
                'generatedAt' => $this->formatGeneratedAt(),
            ],
            documentTitle: $documentTitle,
            orientation: PdfPaperOrientation::Landscape,
        );

        return $this->createPdfDownloadResponse(
            $pdfBinary,
            sprintf('dienstplan-kw%02d-%04d-%s', $view->weekNumber, $view->year, $filenameSuffix),
        );
    }

    #[Route(
        '/facilities/{facilityId}/reports/employee-schedule/{staffId}',
        name: 'app_reporting_employee_schedule',
        methods: ['GET'],
    )]
    public function employeePeriodSchedule(string $facilityId, string $staffId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);

        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $actor = $this->actorProvider->requireCurrentActor();
        if (
            !$this->isGranted(Permission::ScheduleViewPublic->value, $subject)
            && !$this->accessPolicy->canAccessPersonalHomeFacility($actor, $parsedFacilityId, $facility?->carrierId)
        ) {
            throw $this->createAccessDeniedException('Kein Zugriff auf diesen Zeitraumplan.');
        }

        $rawFrom = trim($request->query->getString('from'));
        $rawTo = trim($request->query->getString('to'));
        $rawPreset = trim($request->query->getString('preset'));
        $rawRef = trim($request->query->getString('ref'));
        $rawYear = $request->query->get('year');
        $year = is_numeric($rawYear) ? (int) $rawYear : null;

        try {
            $view = $this->periodScheduleHandler->handle(new BuildEmployeePeriodScheduleQuery(
                facilityId: $parsedFacilityId,
                staffId: $parsedStaffId,
                fromDate: $rawFrom !== '' ? $rawFrom : null,
                toDate: $rawTo !== '' ? $rawTo : null,
                preset: $rawPreset !== '' ? $rawPreset : null,
                year: $year,
                referenceDate: $rawRef !== '' ? $rawRef : null,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|ReportingStaffNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->render('reporting/employee_schedule.html.twig', [
            'report' => $view,
            ...$this->buildNavigationPermissions($parsedFacilityId, $facility?->carrierId, $facility !== null && $facility->timeTrackingEnabled),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/reports/employee-schedule/{staffId}/pdf',
        name: 'app_reporting_employee_schedule_pdf',
        methods: ['GET'],
    )]
    public function employeePeriodSchedulePdf(string $facilityId, string $staffId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);

        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $actor = $this->actorProvider->requireCurrentActor();
        if (
            !$this->isGranted(Permission::ScheduleViewPublic->value, $subject)
            && !$this->accessPolicy->canAccessPersonalHomeFacility($actor, $parsedFacilityId, $facility?->carrierId)
        ) {
            throw $this->createAccessDeniedException('Kein Zugriff auf diesen Zeitraumplan.');
        }

        $rawFrom = trim($request->query->getString('from'));
        $rawTo = trim($request->query->getString('to'));
        $rawPreset = trim($request->query->getString('preset'));
        $rawRef = trim($request->query->getString('ref'));
        $rawYear = $request->query->get('year');
        $year = is_numeric($rawYear) ? (int) $rawYear : null;

        try {
            $view = $this->periodScheduleHandler->handle(new BuildEmployeePeriodScheduleQuery(
                facilityId: $parsedFacilityId,
                staffId: $parsedStaffId,
                fromDate: $rawFrom !== '' ? $rawFrom : null,
                toDate: $rawTo !== '' ? $rawTo : null,
                preset: $rawPreset !== '' ? $rawPreset : null,
                year: $year,
                referenceDate: $rawRef !== '' ? $rawRef : null,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|ReportingStaffNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        if (!$view->workspaceLoaded) {
            throw new NotFoundHttpException('Fuer das gewaehlte Jahr liegt kein Arbeitsbereich vor.');
        }

        $documentTitle = sprintf('Einzel-Dienstplan %s - %s', $view->staffDisplayName, $view->periodRangeLabel);
        $pdfBinary = $this->pdfRenderer->renderTemplate(
            template: 'reporting/pdf/employee_schedule.html.twig',
            context: [
                'report' => $view,
                'generatedAt' => $this->formatGeneratedAt(),
            ],
            documentTitle: $documentTitle,
            orientation: PdfPaperOrientation::Portrait,
        );

        return $this->createPdfDownloadResponse(
            $pdfBinary,
            sprintf('einzelplan-%s-bis-%s-%s', $view->fromIso, $view->toIso, $view->staffDisplayName),
        );
    }

    #[Route(
        '/facilities/{facilityId}/reports/annual-summary',
        name: 'app_reporting_annual_default',
        methods: ['GET'],
    )]
    public function annualSummaryDefault(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ReportViewAnnual->value, $subject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $currentPeriod = $facility->annualSummaryCutoffDate->resolvePeriodForDate($this->clock->today());
        $year = $this->resolveYearParam($request, $currentPeriod->endYear);

        return $this->annualSummary($facilityId, $year);
    }

    #[Route(
        '/facilities/{facilityId}/reports/annual/{year}',
        name: 'app_reporting_annual',
        requirements: ['year' => '\d{4}'],
        methods: ['GET'],
    )]
    public function annualSummary(string $facilityId, int $year): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ReportViewAnnual->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $view = $this->annualSummaryHandler->handle(new BuildAnnualSummaryQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->render('reporting/annual_summary.html.twig', [
            'summary' => $view,
            ...$this->buildNavigationPermissions($parsedFacilityId, $facility?->carrierId, $facility !== null && $facility->timeTrackingEnabled),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/reports/annual/{year}/pdf',
        name: 'app_reporting_annual_pdf',
        requirements: ['year' => '\d{4}'],
        methods: ['GET'],
    )]
    public function annualSummaryPdf(string $facilityId, int $year): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ReportViewAnnual->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $view = $this->annualSummaryHandler->handle(new BuildAnnualSummaryQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        if (!$view->workspaceLoaded) {
            throw new NotFoundHttpException('Fuer das gewaehlte Jahr liegt kein Arbeitsbereich vor.');
        }

        $periodLabel = $view->periodKey !== '' ? $view->periodKey : (string) $view->year;
        $documentTitle = sprintf('Jahreszusammenfassung %s - %s', $periodLabel, $view->facilityName);
        $pdfBinary = $this->pdfRenderer->renderTemplate(
            template: 'reporting/pdf/annual_summary.html.twig',
            context: [
                'summary' => $view,
                'generatedAt' => $this->formatGeneratedAt(),
            ],
            documentTitle: $documentTitle,
            orientation: PdfPaperOrientation::Landscape,
        );

        return $this->createPdfDownloadResponse(
            $pdfBinary,
            sprintf('jahreszusammenfassung-%s', $periodLabel),
        );
    }

    #[Route(
        '/facilities/{facilityId}/reports/year-rollover/{sourceYear}',
        name: 'app_reporting_year_rollover_preview',
        requirements: ['sourceYear' => '\d{4}'],
        methods: ['GET'],
    )]
    public function yearRolloverPreview(string $facilityId, int $sourceYear, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ReportRunYearRollover->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();
        $options = $this->extractRolloverOptionsFromQuery($request);

        try {
            $view = $this->previewRolloverHandler->handle(new PreviewYearRolloverQuery(
                facilityId: $parsedFacilityId,
                sourceYear: $sourceYear,
                options: $options,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (ReportingFacilityNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->render('reporting/year_rollover.html.twig', [
            'preview' => $view,
            'rolloverCsrfTokenId' => sprintf('year_rollover_%s_%d', $view->facilityId, $view->sourceYear),
            ...$this->buildNavigationPermissions($parsedFacilityId, $facility?->carrierId, $facility !== null && $facility->timeTrackingEnabled),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/reports/year-rollover/{sourceYear}',
        name: 'app_reporting_year_rollover_execute',
        requirements: ['sourceYear' => '\d{4}'],
        methods: ['POST'],
    )]
    public function yearRolloverExecute(string $facilityId, int $sourceYear, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ReportRunYearRollover->value, $subject);

        $tokenId = sprintf('year_rollover_%s_%d', $parsedFacilityId->toString(), $sourceYear);
        $this->assertValidCsrfToken($tokenId, $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();
        $options = new YearRolloverOptions(
            includeInactiveStaff: $request->request->getBoolean('include_inactive_staff', false),
            carryOverLeave: $request->request->getBoolean('carry_over_leave', false),
            carryOverOvertime: $request->request->getBoolean('carry_over_overtime', false),
            carryOverAzv: $request->request->getBoolean('carry_over_azv', false),
            carryOverRegeneration: $request->request->getBoolean('carry_over_regeneration', false),
            updateFacilityPlanningYear: $request->request->getBoolean('update_facility_planning_year', false),
            confirmOverwrite: $request->request->getBoolean('confirm_overwrite', false),
        );

        try {
            $result = $this->executeRolloverHandler->handle(new ExecuteYearRolloverCommand(
                facilityId: $parsedFacilityId,
                sourceYear: $sourceYear,
                options: $options,
                actor: $actor,
            ));
        } catch (ReportingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (YearRolloverConflictException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_reporting_year_rollover_preview', [
                'facilityId' => $parsedFacilityId->toString(),
                'sourceYear' => $sourceYear,
            ]);
        } catch (ReportingFacilityNotFoundException|\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        $sourceLabel = $result->sourcePeriodKey !== '' ? $result->sourcePeriodKey : (string) $result->sourceYear;
        $targetLabel = $result->targetPeriodKey !== '' ? $result->targetPeriodKey : (string) $result->targetYear;

        $this->addFlash('success', sprintf(
            'Jahreswechsel %s -> %s erfolgreich in der Datenbank gespeichert (%d Mitarbeitende uebernommen). Das bisherige Jahr bleibt dauerhaft einsehbar.',
            $sourceLabel,
            $targetLabel,
            $result->transferredStaffCount,
        ));

        return $this->redirectToRoute('app_reporting_annual', [
            'facilityId' => $parsedFacilityId->toString(),
            'year' => $result->targetYear,
        ]);
    }

    /**
     * @return array<string, bool>
     */
    private function buildNavigationPermissions(
        FacilityId $facilityId,
        ?CarrierId $carrierId = null,
        bool $timeTrackingEnabled = false,
    ): array {
        $subject = FacilityAccessSubject::forFacility($facilityId, $carrierId);

        return [
            'canViewSchedule' => $this->isGranted(Permission::ScheduleViewPublic->value, $subject),
            'canViewStaff' => $this->isGranted(Permission::StaffViewPlanningData->value, $subject),
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
            'canViewSensitive' => $this->isGranted(Permission::ScheduleViewSensitive->value, $subject),
            'canViewAnnual' => $this->isGranted(Permission::ReportViewAnnual->value, $subject),
            'canRunYearRollover' => $this->isGranted(Permission::ReportRunYearRollover->value, $subject),
            'canViewTimeTracking' => $timeTrackingEnabled && (
                $this->isGranted(Permission::TimeTrackingClockOwn->value, $subject)
                || $this->isGranted(Permission::TimeTrackingViewAll->value, $subject)
            ),
        ];
    }

    private function extractRolloverOptionsFromQuery(Request $request): YearRolloverOptions
    {
        if (!$request->query->has('preview_options')) {
            return new YearRolloverOptions();
        }

        return new YearRolloverOptions(
            includeInactiveStaff: $request->query->getBoolean('include_inactive_staff', false),
            carryOverLeave: $request->query->getBoolean('carry_over_leave', false),
            carryOverOvertime: $request->query->getBoolean('carry_over_overtime', false),
            carryOverAzv: $request->query->getBoolean('carry_over_azv', false),
            carryOverRegeneration: $request->query->getBoolean('carry_over_regeneration', false),
            updateFacilityPlanningYear: $request->query->getBoolean('update_facility_planning_year', false),
        );
    }

    private function resolveCalendarStaffId(
        FacilityId $facilityId,
        FacilitySummary $facility,
        AuthenticatedActorInterface $actor,
        int $year,
        ?string $pathStaffId,
        Request $request,
    ): ?StaffId {
        $candidate = $pathStaffId !== null && trim($pathStaffId) !== ''
            ? trim($pathStaffId)
            : trim($request->query->getString('staffId'));
        if ($candidate === '') {
            $candidate = trim($request->query->getString('staff'));
        }
        if ($candidate !== '') {
            return $this->parseStaffId($candidate);
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId !== null) {
            return $linkedStaffId;
        }

        if ($actor->highestRole() === UserRole::Mitarbeiter) {
            return null;
        }

        $areas = $this->facilityDirectory->findAreasByFacilityId($facilityId);
        $resolver = new MultiYearReportingWorkspaceResolver($this->workspaceRepository, $this->workspaceCatalog);
        $snapshot = $resolver->resolveForYear($facility, $areas, $year);
        if ($snapshot === null) {
            return null;
        }

        foreach ($snapshot->staffMembers as $member) {
            if ($this->accessPolicy->canViewPersonalCalendar($actor, $facilityId, $member, $facility->carrierId)) {
                return $member->id;
            }
        }

        return null;
    }

    private function resolveYearParam(Request $request, int $defaultYear): int
    {
        $rawYear = $request->query->get('year');
        if (!is_numeric($rawYear)) {
            return $defaultYear;
        }

        $year = (int) $rawYear;
        if ($year < WorkspaceSnapshot::MIN_PLANNING_YEAR || $year > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            return $defaultYear;
        }

        return $year;
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.', previous: $e);
        }
    }

    private function parseStaffId(string $id): StaffId
    {
        try {
            return StaffId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Mitarbeiter-ID.', previous: $e);
        }
    }

    private function parseAreaId(string $id): AreaId
    {
        try {
            return AreaId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Bereichs-ID.', previous: $e);
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }

    private function createPdfDownloadResponse(string $pdfBinary, string $baseFilename): Response
    {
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
     * @param array<string, mixed> $fallbackParams
     */
    private function resolveSafeRedirectResponse(
        Request $request,
        string $fallbackRoute,
        array $fallbackParams,
    ): Response {
        $candidate = trim($request->request->getString('redirect_to'));
        if ($this->isSafeInternalRedirectPath($candidate)) {
            return $this->redirect($candidate);
        }

        return $this->redirectToRoute($fallbackRoute, $fallbackParams);
    }

    private function isSafeInternalRedirectPath(string $candidate): bool
    {
        if ($candidate === '' || !str_starts_with($candidate, '/')) {
            return false;
        }

        if (str_starts_with($candidate, '//') || str_starts_with($candidate, '/\\')) {
            return false;
        }

        if (preg_match('/[\r\n\0]/', $candidate) === 1) {
            return false;
        }

        $parsed = parse_url($candidate);
        if (!is_array($parsed)) {
            return false;
        }

        return !isset($parsed['scheme'], $parsed['host'])
            && !array_key_exists('scheme', $parsed)
            && !array_key_exists('host', $parsed)
            && !array_key_exists('user', $parsed)
            && !array_key_exists('pass', $parsed)
            && !array_key_exists('port', $parsed);
    }

    private function formatGeneratedAt(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('Europe/Berlin'))->format('d.m.Y H:i');
    }
}
