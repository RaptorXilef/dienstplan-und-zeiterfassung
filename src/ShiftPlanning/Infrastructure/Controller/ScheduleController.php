<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Controller;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Security\UserRole;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\Minutes;
use App\SharedKernel\Domain\ScheduleCodeStylesheetBuilder;
use App\SharedKernel\Domain\StaffId;
use App\ShiftPlanning\Application\FillRemainingWeekSchedule\FillRemainingWeekScheduleHandler;
use App\ShiftPlanning\Application\FillRemainingWeekSchedule\FillRemainingWeekScheduleQuery;
use App\ShiftPlanning\Application\LoadReleaseCalendar\LoadReleaseCalendarHandler;
use App\ShiftPlanning\Application\LoadReleaseCalendar\LoadReleaseCalendarQuery;
use App\ShiftPlanning\Application\LoadWeekSchedule\LoadWeekScheduleHandler;
use App\ShiftPlanning\Application\LoadWeekSchedule\LoadWeekScheduleQuery;
use App\ShiftPlanning\Application\PreviewWeekSchedule\PreviewWeekScheduleHandler;
use App\ShiftPlanning\Application\PreviewWeekSchedule\PreviewWeekScheduleQuery;
use App\ShiftPlanning\Application\PublishMultipleWeeks\PublishMultipleWeeksCommand;
use App\ShiftPlanning\Application\PublishMultipleWeeks\PublishMultipleWeeksHandler;
use App\ShiftPlanning\Application\PublishWeekSchedule\PublishWeekScheduleCommand;
use App\ShiftPlanning\Application\PublishWeekSchedule\PublishWeekScheduleHandler;
use App\ShiftPlanning\Application\SaveWeekSchedule\DayEventInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\DayScheduleInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\EmployeeWeekInput;
use App\ShiftPlanning\Application\SaveWeekSchedule\SaveWeekScheduleCommand;
use App\ShiftPlanning\Application\SaveWeekSchedule\SaveWeekScheduleHandler;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class ScheduleController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly LoadWeekScheduleHandler $loadHandler,
        private readonly PreviewWeekScheduleHandler $previewHandler,
        private readonly SaveWeekScheduleHandler $saveHandler,
        private readonly FillRemainingWeekScheduleHandler $fillRemainingHandler,
        private readonly PublishWeekScheduleHandler $publishHandler,
        private readonly LoadReleaseCalendarHandler $releaseCalendarHandler,
        private readonly PublishMultipleWeeksHandler $publishMultipleHandler,
        private readonly ClockInterface $clock,
        private readonly ?PlanningWorkspaceRepositoryInterface $workspaceRepository = null,
        private readonly ScheduleCodeStylesheetBuilder $codeStylesheetBuilder = new ScheduleCodeStylesheetBuilder(),
    ) {
    }

    #[Route('/facilities/{facilityId}/schedule', name: 'app_schedule_index', methods: ['GET'])]
    public function index(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::ScheduleViewPublic->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $todayWeek = IsoWeek::fromDate($this->clock->now());
        $rawYear = $request->query->get('year');
        $rawWeek = $request->query->get('week');

        $targetYear = (is_numeric($rawYear) && (int) $rawYear >= 2000 && (int) $rawYear <= 2100)
            ? (int) $rawYear
            : $todayWeek->year;

        $maxWeeks = IsoWeek::weeksInYear($targetYear);
        if (is_numeric($rawWeek) && (int) $rawWeek >= 1 && (int) $rawWeek <= $maxWeeks) {
            $targetWeek = (int) $rawWeek;
        } else {
            $targetWeek = $targetYear === $todayWeek->year ? $todayWeek->week : 1;
        }

        return $this->redirectToRoute('app_schedule_week', [
            'facilityId' => $facility->id->toString(),
            'year' => $targetYear,
            'week' => $targetWeek,
        ]);
    }

    #[Route('/facilities/{facilityId}/schedule/code-styles.css', name: 'app_schedule_code_styles', methods: ['GET'])]
    public function codeStyles(string $facilityId): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::ScheduleViewPublic->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $snapshotCodes = [];
        if ($facility->storageMode === FacilityStorageMode::FileZip && $this->workspaceRepository !== null) {
            $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
            if ($snapshot !== null) {
                $snapshotCodes = $snapshot->scheduleCodeTemplates;
            }
        }

        $catalog = $facility->effectiveScheduleCodeCatalog($snapshotCodes);

        return new Response(
            $this->codeStylesheetBuilder->buildCss($catalog),
            Response::HTTP_OK,
            [
                'Content-Type' => 'text/css; charset=utf-8',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    #[Route('/facilities/{facilityId}/schedule/releases', name: 'app_schedule_releases', methods: ['GET'])]
    public function releases(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $this->denyUnlessCanEditAnyScope($parsedFacilityId, $actor);

        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $todayWeek = IsoWeek::fromDate($this->clock->now());
        $rawYear = $request->query->get('year');
        $targetYear = (is_numeric($rawYear) && (int) $rawYear >= 2000 && (int) $rawYear <= 2100)
            ? (int) $rawYear
            : $todayWeek->year;

        $allowedFilters = ['all', 'open', 'draft', 'modified_after_publish', 'published'];
        $rawFilter = trim($request->query->getString('filter', 'all'));
        $activeFilter = in_array($rawFilter, $allowedFilters, true) ? $rawFilter : 'all';

        try {
            $overview = $this->releaseCalendarHandler->handle(new LoadReleaseCalendarQuery(
                facilityId: $parsedFacilityId,
                year: $targetYear,
                actor: $actor,
            ));
        } catch (ScheduleFacilityNotFoundException) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        } catch (ScheduleAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        }

        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility->carrierId);
        $canAccessWorkspace = $this->isGranted(Permission::FacilitySwitchStorageMode->value, $subject)
            || $this->isGranted(Permission::StaffCreate->value, $subject)
            || $this->isGranted(Permission::StaffEdit->value, $subject)
            || $this->hasAnyEditGrant($parsedFacilityId, $actor, $facility->carrierId);

        return $this->render('schedule/releases.html.twig', [
            'overview' => $overview,
            'activeFilter' => $activeFilter,
            'isFileZipMode' => $overview->storageMode === FacilityStorageMode::FileZip,
            'bulkPublishCsrfTokenId' => $this->bulkPublishCsrfTokenId($parsedFacilityId),
            'canAccessWorkspace' => $canAccessWorkspace,
        ]);
    }

    #[Route('/facilities/{facilityId}/schedule/releases/publish', name: 'app_schedule_releases_publish', methods: ['POST'])]
    public function publishMultiple(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $this->denyUnlessCanEditAnyScope($parsedFacilityId, $actor);

        $rawYear = $request->request->get('year');
        $todayWeek = IsoWeek::fromDate($this->clock->now());
        $redirectYear = (is_numeric($rawYear) && (int) $rawYear >= 2000 && (int) $rawYear <= 2100)
            ? (int) $rawYear
            : $todayWeek->year;

        if (!$this->isCsrfTokenValid($this->bulkPublishCsrfTokenId($parsedFacilityId), $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheits-Token. Bitte versuchen Sie es erneut.');

            return $this->redirectToRoute('app_schedule_releases', [
                'facilityId' => $parsedFacilityId->toString(),
                'year' => $redirectYear,
            ]);
        }

        $rawWeeks = $request->request->all('weeks');
        /** @var list<string> $weekKeys */
        $weekKeys = [];
        foreach ($rawWeeks as $rawWeekKey) {
            if (is_string($rawWeekKey) && trim($rawWeekKey) !== '') {
                $weekKeys[] = trim($rawWeekKey);
            }
        }

        $publishNote = $request->request->getString('publish_note');

        try {
            $result = $this->publishMultipleHandler->handle(new PublishMultipleWeeksCommand(
                facilityId: $parsedFacilityId,
                weekKeys: $weekKeys,
                actor: $actor,
                publishNote: $publishNote !== '' ? $publishNote : null,
            ));

            $this->addFlash(
                $result->publishedCount() > 0 ? 'success' : 'info',
                $result->summaryMessage(),
            );
        } catch (ScheduleFacilityNotFoundException) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        } catch (ScheduleAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (ScheduleInputValidationException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_schedule_releases', [
            'facilityId' => $parsedFacilityId->toString(),
            'year' => $redirectYear,
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/schedule/{year}/{week}',
        name: 'app_schedule_week',
        requirements: ['year' => '\d{4}', 'week' => '\d{1,2}'],
        methods: ['GET'],
    )]
    public function week(string $facilityId, int $year, int $week, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $this->assertValidIsoWeek($year, $week);

        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::ScheduleViewPublic->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();

        $rawArea = trim($request->query->getString('area'));
        $areaId = $rawArea !== '' ? $this->parseAreaId($rawArea) : null;

        $rawDetail = trim($request->query->getString('detail'));
        $requestedDetailLevel = ($rawDetail !== '' && ctype_digit($rawDetail)) ? (int) $rawDetail : null;
        $requestedShowWeekend = $request->query->getBoolean('weekend', false);

        try {
            $schedule = $this->loadHandler->handle(new LoadWeekScheduleQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                weekNumber: $week,
                actor: $actor,
                areaId: $areaId,
                requestedDetailLevel: $requestedDetailLevel,
                requestedShowWeekend: $requestedShowWeekend,
            ));
        } catch (ScheduleFacilityNotFoundException) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $canAccessWorkspace = $this->isGranted(Permission::FacilitySwitchStorageMode->value, $subject)
            || $this->isGranted(Permission::StaffCreate->value, $subject)
            || $this->isGranted(Permission::StaffEdit->value, $subject)
            || $this->hasAnyEditGrant($parsedFacilityId, $actor, $facility?->carrierId);

        $canViewAutomation = $this->isGranted(Permission::ScheduleViewSensitive->value, $subject)
            || $actor->hasEffectivePermission(Permission::ScheduleEdit);

        $canViewRequests = $this->isGranted(Permission::AbsenceRequestSubmitOwn->value, $subject)
            || $this->isGranted(Permission::AbsenceRequestManage->value, $subject)
            || $this->isGranted(Permission::TimeTrackingEditRetroactive->value, $subject);

        $linkedStaffId = $actor->getLinkedStaffId();
        $canUseDirectShiftActions = $schedule->storageMode === FacilityStorageMode::Database
            && $schedule->workspaceLoaded
            && $linkedStaffId !== null
            && in_array($actor->highestRole(), [UserRole::Mitarbeiter, UserRole::Planer, UserRole::Leitung], true);

        return $this->render('schedule/week.html.twig', [
            'schedule' => $schedule,
            'isFileZipMode' => $schedule->storageMode === FacilityStorageMode::FileZip,
            'csrfTokenId' => $this->csrfTokenId($parsedFacilityId, $year, $week),
            'publishCsrfTokenId' => $this->publishCsrfTokenId($parsedFacilityId, $year, $week),
            'shiftChangeCsrfTokenId' => 'shift_change_submit_'.$parsedFacilityId->toString(),
            'canUseDirectShiftActions' => $canUseDirectShiftActions,
            'linkedStaffId' => $linkedStaffId?->toString(),
            'canViewStaff' => $this->isGranted(Permission::StaffViewPlanningData->value, $subject),
            'canViewAutomation' => $canViewAutomation,
            'canViewRequests' => $canViewRequests,
            'canSubmitOwnDayEvents' => $this->isGranted(Permission::DayEventSubmitOwn->value, $subject),
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
            'canAccessWorkspace' => $canAccessWorkspace,
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/schedule/{year}/{week}/preview',
        name: 'app_schedule_preview',
        requirements: ['year' => '\d{4}', 'week' => '\d{1,2}'],
        methods: ['POST'],
    )]
    public function preview(string $facilityId, int $year, int $week, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $this->assertValidIsoWeek($year, $week);

        $actor = $this->actorProvider->requireCurrentActor();
        $this->denyUnlessCanEditAnyScope($parsedFacilityId, $actor);

        if (!$this->isCsrfTokenValid($this->csrfTokenId($parsedFacilityId, $year, $week), (string) $request->headers->get('X-CSRF-Token', ''))) {
            return new JsonResponse(['error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $payload = $this->decodePayload($request);
            $schedule = $this->previewHandler->handle(new PreviewWeekScheduleQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                weekNumber: $week,
                actor: $actor,
                facilityDayNotices: $payload['facilityDayNotices'],
                employeeRows: $payload['employeeRows'],
                filterAreaId: $payload['filterAreaId'],
                requestedDetailLevel: $payload['requestedDetailLevel'],
                requestedShowWeekend: $payload['showWeekend'],
            ));
        } catch (ScheduleFacilityNotFoundException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (ScheduleAccessDeniedException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (ScheduleInputValidationException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (WorkspaceNotLoadedException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse([
            'ok' => true,
            'schedule' => $schedule->toArray(),
        ], Response::HTTP_OK);
    }

    #[Route(
        '/facilities/{facilityId}/schedule/{year}/{week}/save',
        name: 'app_schedule_save',
        requirements: ['year' => '\d{4}', 'week' => '\d{1,2}'],
        methods: ['POST'],
    )]
    public function save(string $facilityId, int $year, int $week, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $this->assertValidIsoWeek($year, $week);

        $actor = $this->actorProvider->requireCurrentActor();
        $this->denyUnlessCanEditAnyScope($parsedFacilityId, $actor);

        if (!$this->isCsrfTokenValid($this->csrfTokenId($parsedFacilityId, $year, $week), (string) $request->headers->get('X-CSRF-Token', ''))) {
            return new JsonResponse(['error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $payload = $this->decodePayload($request);
            $result = $this->saveHandler->handle(new SaveWeekScheduleCommand(
                facilityId: $parsedFacilityId,
                year: $year,
                weekNumber: $week,
                actor: $actor,
                facilityDayNotices: $payload['facilityDayNotices'],
                employeeRows: $payload['employeeRows'],
                filterAreaId: $payload['filterAreaId'],
                requestedDetailLevel: $payload['requestedDetailLevel'],
                requestedShowWeekend: $payload['showWeekend'],
            ));
        } catch (ScheduleFacilityNotFoundException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (ScheduleAccessDeniedException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (ScheduleInputValidationException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (WorkspaceNotLoadedException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse([
            'ok' => true,
            'saved' => true,
            'isDirty' => $result->isDirty,
            'schedule' => $result->schedule->toArray(),
        ], Response::HTTP_OK);
    }

    #[Route(
        '/facilities/{facilityId}/schedule/{year}/{week}/fill-remaining',
        name: 'app_schedule_fill_remaining',
        requirements: ['year' => '\d{4}', 'week' => '\d{1,2}'],
        methods: ['POST'],
    )]
    public function fillRemaining(string $facilityId, int $year, int $week, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $this->assertValidIsoWeek($year, $week);

        $actor = $this->actorProvider->requireCurrentActor();
        $this->denyUnlessCanEditAnyScope($parsedFacilityId, $actor);

        if (!$this->isCsrfTokenValid($this->csrfTokenId($parsedFacilityId, $year, $week), (string) $request->headers->get('X-CSRF-Token', ''))) {
            return new JsonResponse(['error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_BAD_REQUEST);
        }

        try {
            $payload = $this->decodePayload($request);
            $result = $this->fillRemainingHandler->handle(new FillRemainingWeekScheduleQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                weekNumber: $week,
                actor: $actor,
                facilityDayNotices: $payload['facilityDayNotices'],
                employeeRows: $payload['employeeRows'],
                filterAreaId: $payload['filterAreaId'],
                requestedDetailLevel: $payload['requestedDetailLevel'],
                includeWeekend: $payload['includeWeekend'],
                requestedShowWeekend: $payload['showWeekend'],
            ));
        } catch (ScheduleFacilityNotFoundException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (ScheduleAccessDeniedException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (ScheduleInputValidationException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (WorkspaceNotLoadedException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        }

        return new JsonResponse([
            'ok' => true,
            'schedule' => $result->schedule->toArray(),
            'assignedShiftsCount' => $result->assignedShiftsCount,
            'preservedManualShiftsCount' => $result->preservedManualShiftsCount,
            'preservedAbsencesCount' => $result->preservedAbsencesCount,
            'diagnosticMessages' => $result->diagnosticMessages,
            'summaryMessage' => $result->summaryMessage,
        ], Response::HTTP_OK);
    }

    #[Route(
        '/facilities/{facilityId}/schedule/{year}/{week}/publish',
        name: 'app_schedule_publish',
        requirements: ['year' => '\d{4}', 'week' => '\d{1,2}'],
        methods: ['POST'],
    )]
    public function publish(string $facilityId, int $year, int $week, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $this->assertValidIsoWeek($year, $week);

        $actor = $this->actorProvider->requireCurrentActor();
        $this->denyUnlessCanEditAnyScope($parsedFacilityId, $actor);

        if (!$this->isCsrfTokenValid($this->publishCsrfTokenId($parsedFacilityId, $year, $week), $request->request->getString('_token'))) {
            $this->addFlash('error', 'Ungueltiges Sicherheits-Token. Bitte versuchen Sie es erneut.');

            return $this->redirectToWeekWithFilters($parsedFacilityId, $year, $week, $request);
        }

        $publishNote = $request->request->getString('publish_note');
        $forceResend = $request->request->getBoolean('force_resend', false);

        try {
            $result = $this->publishHandler->handle(new PublishWeekScheduleCommand(
                facilityId: $parsedFacilityId,
                year: $year,
                weekNumber: $week,
                actor: $actor,
                publishNote: $publishNote !== '' ? $publishNote : null,
                forceResend: $forceResend,
            ));

            $this->addFlash(
                $result->alreadyPublishedNoChanges ? 'info' : 'success',
                $result->summaryMessage(),
            );
        } catch (ScheduleFacilityNotFoundException) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        } catch (ScheduleAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (ScheduleInputValidationException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToWeekWithFilters($parsedFacilityId, $year, $week, $request);
    }

    private function denyUnlessCanEditAnyScope(FacilityId $facilityId, AuthenticatedActorInterface $actor): void
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $this->denyAccessUnlessGranted(
            Permission::ScheduleViewPublic->value,
            FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId),
        );

        if (!$this->hasAnyEditGrant($facilityId, $actor, $facility?->carrierId)) {
            throw $this->createAccessDeniedException('Keine Bearbeitungsberechtigung fuer den Wochenplan.');
        }
    }

    private function hasAnyEditGrant(FacilityId $facilityId, AuthenticatedActorInterface $actor, ?CarrierId $carrierId = null): bool
    {
        if ($this->isGranted(Permission::ScheduleEdit->value, FacilityAccessSubject::forFacility($facilityId, $carrierId))) {
            return true;
        }

        foreach ($actor->getAllowedAreaIds() as $allowedAreaId) {
            if ($this->isGranted(Permission::ScheduleEdit->value, FacilityAccessSubject::forArea($facilityId, $allowedAreaId, $carrierId))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{
     *     facilityDayNotices: ?array<int, string>,
     *     employeeRows: list<EmployeeWeekInput>,
     *     filterAreaId: ?AreaId,
     *     requestedDetailLevel: ?int,
     *     includeWeekend: bool,
     *     showWeekend: bool,
     * }
     */
    private function decodePayload(Request $request): array
    {
        $rawContent = $request->getContent();
        if ($rawContent === '') {
            throw new ScheduleInputValidationException('Leerer JSON-Request.');
        }

        try {
            $decoded = json_decode($rawContent, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new ScheduleInputValidationException('Ungueltiges JSON-Format.', previous: $exception);
        }

        if (!is_array($decoded)) {
            throw new ScheduleInputValidationException('JSON-Payload muss ein Objekt sein.');
        }

        $facilityDayNotices = null;
        if (array_key_exists('facilityDayNotices', $decoded) && $decoded['facilityDayNotices'] !== null) {
            if (!is_array($decoded['facilityDayNotices'])) {
                throw new ScheduleInputValidationException('Ungueltiges Format fuer facilityDayNotices.');
            }

            $facilityDayNotices = [];
            foreach ($decoded['facilityDayNotices'] as $rawDay => $rawNotice) {
                $day = (int) $rawDay;
                if ($day < 1 || $day > 7) {
                    throw new ScheduleInputValidationException(sprintf('Ungueltiger Wochentag %d.', $day));
                }

                $facilityDayNotices[$day] = is_string($rawNotice) ? $rawNotice : '';
            }
        }

        $filterAreaId = null;
        if (isset($decoded['selectedAreaId']) && is_string($decoded['selectedAreaId']) && trim($decoded['selectedAreaId']) !== '') {
            try {
                $filterAreaId = AreaId::fromString(trim($decoded['selectedAreaId']));
            } catch (\InvalidArgumentException $exception) {
                throw new ScheduleInputValidationException('Ungueltige Bereichs-ID.', previous: $exception);
            }
        }

        $requestedDetailLevel = null;
        if (isset($decoded['detailLevel']) && is_int($decoded['detailLevel'])) {
            $requestedDetailLevel = $decoded['detailLevel'];
        } elseif (isset($decoded['detailLevel']) && is_string($decoded['detailLevel']) && ctype_digit($decoded['detailLevel'])) {
            $requestedDetailLevel = (int) $decoded['detailLevel'];
        }

        /** @var list<EmployeeWeekInput> $employeeRows */
        $employeeRows = [];
        $rawRows = $decoded['rows'] ?? [];
        if (!is_array($rawRows)) {
            throw new ScheduleInputValidationException('Ungueltiges Format fuer rows.');
        }

        foreach ($rawRows as $rawRow) {
            if (!is_array($rawRow) || !isset($rawRow['staffId']) || !is_string($rawRow['staffId'])) {
                throw new ScheduleInputValidationException('Jede Mitarbeiterzeile benoetigt eine gueltige staffId.');
            }

            try {
                $staffId = StaffId::fromString($rawRow['staffId']);
            } catch (\InvalidArgumentException $exception) {
                throw new ScheduleInputValidationException('Ungueltige Mitarbeiter-ID.', previous: $exception);
            }

            $weeklyWorkDaysOverride = null;
            if (array_key_exists('weeklyWorkDaysOverride', $rawRow) && $rawRow['weeklyWorkDaysOverride'] !== null && $rawRow['weeklyWorkDaysOverride'] !== '') {
                $weeklyWorkDaysOverride = $this->parseIntValue($rawRow['weeklyWorkDaysOverride'], 'Wochenarbeitstage');
            }

            $extraRowVisible = isset($rawRow['extraRowVisible']) && (bool) $rawRow['extraRowVisible'];

            /** @var array<int, DayScheduleInput> $days */
            $days = [];
            $rawDays = $rawRow['days'] ?? [];
            if (!is_array($rawDays)) {
                throw new ScheduleInputValidationException('Ungueltiges Format fuer days.');
            }

            foreach ($rawDays as $rawDayKey => $rawDayData) {
                if (!is_array($rawDayData)) {
                    continue;
                }

                $dayOfWeek = isset($rawDayData['dayOfWeek']) ? (int) $rawDayData['dayOfWeek'] : (int) $rawDayKey;
                if ($dayOfWeek < 1 || $dayOfWeek > 7) {
                    throw new ScheduleInputValidationException(sprintf('Ungueltiger Wochentag %d.', $dayOfWeek));
                }

                $dayEvents = null;
                if (array_key_exists('dayEvents', $rawDayData)) {
                    if (!is_array($rawDayData['dayEvents'])) {
                        throw new ScheduleInputValidationException('Ungueltiges Format fuer dayEvents.');
                    }
                    $dayEvents = [];
                    foreach ($rawDayData['dayEvents'] as $rawEvent) {
                        if (!is_array($rawEvent)) {
                            continue;
                        }
                        $dayEvents[] = new DayEventInput(
                            id: $this->extractNullableString($rawEvent, 'id'),
                            templateId: $this->extractNullableString($rawEvent, 'templateId'),
                            code: $this->extractNullableString($rawEvent, 'code') ?? 'custom',
                            title: $this->extractNullableString($rawEvent, 'title') ?? '',
                            startTime: $this->extractNullableString($rawEvent, 'start'),
                            endTime: $this->extractNullableString($rawEvent, 'end'),
                            countsInGroupCoverage: isset($rawEvent['countsInGroupCoverage']) && (bool) $rawEvent['countsInGroupCoverage'],
                            targetAreaId: $this->extractNullableString($rawEvent, 'targetAreaId'),
                            note: $this->extractNullableString($rawEvent, 'note'),
                            privateNote: $this->extractNullableString($rawEvent, 'privateNote'),
                            enteredByEmployee: isset($rawEvent['enteredByEmployee']) && (bool) $rawEvent['enteredByEmployee'],
                            createdByDisplayName: $this->extractNullableString($rawEvent, 'createdByDisplayName'),
                        );
                    }
                }

                $additionalBlocks = $this->extractAdditionalBlockPairs($rawDayData, 'additionalBlocks');
                $actualAdditionalBlocks = $this->extractAdditionalBlockPairs($rawDayData, 'actualAdditionalBlocks');
                $hasTimesheetRemarkOverride = array_key_exists('timesheetRemarkOverride', $rawDayData);

                $days[$dayOfWeek] = new DayScheduleInput(
                    dayOfWeek: $dayOfWeek,
                    block1Start: $this->extractNullableString($rawDayData, 'block1Start'),
                    block1End: $this->extractNullableString($rawDayData, 'block1End'),
                    block2Start: $this->extractNullableString($rawDayData, 'block2Start'),
                    block2End: $this->extractNullableString($rawDayData, 'block2End'),
                    dayNote: $this->extractNullableString($rawDayData, 'dayNote'),
                    manualBreakCorrectionMinutes: $this->parseIntValue($rawDayData['manualBreakCorrectionMinutes'] ?? 0, 'Pausenkorrektur'),
                    manualOvertimeCorrectionDecimal: $this->parseFloatValue($rawDayData['manualOvertimeCorrectionDecimal'] ?? 0.0, 'Mehrzeit-Korrektur (Dezimal)'),
                    manualOvertimeCorrectionMinutes: $this->parseOvertimeMinutes($rawDayData),
                    weeklyHoursOverride: $this->parseNullableFloatValue($rawDayData['weeklyHoursOverride'] ?? null, 'Wochenstunden-Ueberschreibung'),
                    actualBlock1Start: $this->extractNullableString($rawDayData, 'actualBlock1Start'),
                    actualBlock1End: $this->extractNullableString($rawDayData, 'actualBlock1End'),
                    actualBlock2Start: $this->extractNullableString($rawDayData, 'actualBlock2Start'),
                    actualBlock2End: $this->extractNullableString($rawDayData, 'actualBlock2End'),
                    actualBreakCorrectionMinutes: $this->parseNullableIntValue($rawDayData['actualBreakCorrectionMinutes'] ?? null, 'Ist-Pausenkorrektur'),
                    actualCorrectionReason: $this->extractNullableString($rawDayData, 'actualCorrectionReason'),
                    dayEvents: $dayEvents,
                    additionalBlocks: $additionalBlocks,
                    actualAdditionalBlocks: $actualAdditionalBlocks,
                    timesheetRemarkOverride: $hasTimesheetRemarkOverride ? $this->extractNullableString($rawDayData, 'timesheetRemarkOverride') : null,
                    hasTimesheetRemarkOverride: $hasTimesheetRemarkOverride,
                );
            }

            $employeeRows[] = new EmployeeWeekInput(
                staffId: $staffId,
                days: $days,
                weeklyWorkDaysOverride: $weeklyWorkDaysOverride,
                extraRowVisible: $extraRowVisible,
            );
        }

        return [
            'facilityDayNotices' => $facilityDayNotices,
            'employeeRows' => $employeeRows,
            'filterAreaId' => $filterAreaId,
            'requestedDetailLevel' => $requestedDetailLevel,
            'includeWeekend' => isset($decoded['includeWeekend']) && (bool) $decoded['includeWeekend'],
            'showWeekend' => isset($decoded['showWeekend']) && (bool) $decoded['showWeekend'],
        ];
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return list<array{start: ?string, end: ?string}>
     */
    private function extractAdditionalBlockPairs(array $data, string $key): array
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return [];
        }

        if (!is_array($data[$key])) {
            throw new ScheduleInputValidationException(sprintf('Ungueltiges Format fuer %s.', $key));
        }

        $blocks = [];
        foreach ($data[$key] as $rawBlock) {
            if (!is_array($rawBlock)) {
                continue;
            }
            $start = $this->extractNullableString($rawBlock, 'start');
            $end = $this->extractNullableString($rawBlock, 'end');
            if ($start === null && $end === null) {
                continue;
            }
            $blocks[] = ['start' => $start, 'end' => $end];
        }

        return $blocks;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function extractNullableString(array $data, string $key): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }

        if (!is_string($data[$key])) {
            throw new ScheduleInputValidationException(sprintf('Feld "%s" muss ein Text sein.', $key));
        }

        $trimmed = trim($data[$key]);

        return $trimmed === '' ? null : $trimmed;
    }

    private function parseIntValue(mixed $value, string $label): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }

        throw new ScheduleInputValidationException(sprintf('%s muss eine ganze Zahl sein.', $label));
    }

    private function parseFloatValue(mixed $value, string $label): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }

        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }

        if (is_string($value)) {
            $normalized = str_replace(',', '.', trim($value));
            if (is_numeric($normalized)) {
                return (float) $normalized;
            }
        }

        throw new ScheduleInputValidationException(sprintf('%s muss eine gueltige Zahl sein.', $label));
    }

    private function parseNullableFloatValue(mixed $value, string $label): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->parseFloatValue($value, $label);
    }

    private function parseNullableIntValue(mixed $value, string $label): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $this->parseIntValue($value, $label);
    }

    /**
     * @param array<array-key, mixed> $dayData
     */
    private function parseOvertimeMinutes(array $dayData): int
    {
        if (isset($dayData['manualOvertimeCorrectionTime']) && is_string($dayData['manualOvertimeCorrectionTime'])) {
            $trimmed = trim($dayData['manualOvertimeCorrectionTime']);
            if (in_array($trimmed, ['', '00:00', '0:00'], true)) {
                return 0;
            }

            try {
                return Minutes::fromFormatted($trimmed)->toInt();
            } catch (\InvalidArgumentException $exception) {
                throw new ScheduleInputValidationException(sprintf('Mehrzeit-Korrektur (HH:MM) ist ungueltig: "%s".', $trimmed), previous: $exception);
            }
        }

        return $this->parseIntValue($dayData['manualOvertimeCorrectionMinutes'] ?? 0, 'Mehrzeit-Korrektur (Minuten)');
    }

    private function csrfTokenId(FacilityId $facilityId, int $year, int $week): string
    {
        return sprintf('schedule_week_%s_%d_%d', $facilityId->toString(), $year, $week);
    }

    private function publishCsrfTokenId(FacilityId $facilityId, int $year, int $week): string
    {
        return sprintf('schedule_publish_%s_%d_%d', $facilityId->toString(), $year, $week);
    }

    private function bulkPublishCsrfTokenId(FacilityId $facilityId): string
    {
        return sprintf('schedule_bulk_publish_%s', $facilityId->toString());
    }

    private function redirectToWeekWithFilters(FacilityId $facilityId, int $year, int $week, Request $request): Response
    {
        $params = [
            'facilityId' => $facilityId->toString(),
            'year' => $year,
            'week' => $week,
        ];

        $area = trim($request->request->getString('area'));
        if ($area !== '') {
            $params['area'] = $area;
        }

        $detail = trim($request->request->getString('detail'));
        if ($detail !== '' && ctype_digit($detail)) {
            $params['detail'] = (int) $detail;
        }

        return $this->redirectToRoute('app_schedule_week', $params);
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.');
        }
    }

    private function parseAreaId(string $id): AreaId
    {
        try {
            return AreaId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Bereichs-ID.');
        }
    }

    private function assertValidIsoWeek(int $year, int $week): void
    {
        try {
            new IsoWeek($year, $week);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Kalenderwoche.');
        }
    }
}
