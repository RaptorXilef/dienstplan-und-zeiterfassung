<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Controller;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\SharedKernel\Domain\FacilityId;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Application\SelfDayEvents\EmployeeDayEventsService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class EmployeeDayEventsController extends AbstractController
{
    public function __construct(
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly EmployeeDayEventsService $service,
    ) {
    }

    #[Route('/facilities/{facilityId}/schedule/my-events', name: 'app_schedule_my_events', methods: ['GET'])]
    public function index(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::DayEventSubmitOwn->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();
        $rawYear = trim($request->query->getString('year'));
        $rawWeek = trim($request->query->getString('week'));
        $requestedYear = ($rawYear !== '' && ctype_digit($rawYear)) ? (int) $rawYear : null;
        $requestedWeek = ($rawWeek !== '' && ctype_digit($rawWeek)) ? (int) $rawWeek : null;
        $requestedWeekend = $request->query->getBoolean('weekend', false);

        try {
            $view = $this->service->loadView($parsedFacilityId, $actor, $requestedYear, $requestedWeek, $requestedWeekend);
        } catch (ScheduleFacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (ScheduleAccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        }

        return $this->render('schedule/my_events.html.twig', [
            'view' => $view,
            'canManageEventTemplates' => $this->isGranted(Permission::ScheduleEdit->value, $subject),
        ]);
    }

    #[Route('/facilities/{facilityId}/schedule/my-events/add', name: 'app_schedule_my_events_add', methods: ['POST'])]
    public function add(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::DayEventSubmitOwn->value, $subject);

        $token = $request->request->getString('_token');
        if (!$this->isCsrfTokenValid('schedule_my_events_add_'.$parsedFacilityId->toString(), $token)) {
            throw new BadRequestHttpException('Ungueltiges Sicherheits-Token (CSRF).');
        }

        $actor = $this->actorProvider->requireCurrentActor();
        $defaultYear = $facility->planningYear ?? (int) date('Y');
        $fallbackYear = $request->request->getInt('return_year', $defaultYear);
        $fallbackWeek = $request->request->getInt('return_week', 1);

        $allowWeekend = $request->request->getBoolean('allow_weekend', false);

        try {
            $result = $this->service->addSelfEvent(
                facilityId: $parsedFacilityId,
                actor: $actor,
                dateIso: $request->request->getString('date'),
                templateId: $request->request->getString('template_id'),
                startTime: $request->request->getString('start_time'),
                endTime: $request->request->getString('end_time'),
                targetAreaIdRaw: $request->request->getString('target_area_id'),
                note: $request->request->getString('note'),
                privateNote: $request->request->getString('private_note'),
                allowWeekend: $allowWeekend,
            );

            $this->addFlash('success', 'Tagesereignis wurde eingetragen.');
            foreach ($result['coverageWarnings'] as $warning) {
                $this->addFlash('warning', $warning);
            }

            $redirectParams = [
                'facilityId' => $parsedFacilityId->toString(),
                'year' => $result['year'],
                'week' => $result['week'],
            ];
            if ($allowWeekend || $result['isWeekend']) {
                $redirectParams['weekend'] = '1';
            }

            return $this->redirectToRoute('app_schedule_my_events', $redirectParams);
        } catch (ScheduleFacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (ScheduleAccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (ScheduleInputValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_schedule_my_events', [
                'facilityId' => $parsedFacilityId->toString(),
                'year' => $fallbackYear,
                'week' => $fallbackWeek,
            ]);
        }
    }

    #[Route('/facilities/{facilityId}/schedule/my-events/delete', name: 'app_schedule_my_events_delete', methods: ['POST'])]
    public function delete(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::DayEventSubmitOwn->value, $subject);

        $eventId = trim($request->request->getString('event_id'));
        $token = $request->request->getString('_token');
        if ($eventId === '' || !$this->isCsrfTokenValid('schedule_my_events_delete_'.$eventId, $token)) {
            throw new BadRequestHttpException('Ungueltiges Sicherheits-Token (CSRF).');
        }

        $actor = $this->actorProvider->requireCurrentActor();
        $defaultYear = $facility->planningYear ?? (int) date('Y');
        $year = $request->request->getInt('year', $defaultYear);
        $week = $request->request->getInt('week', 1);
        $dayOfWeek = $request->request->getInt('day_of_week', 1);
        $preserveWeekend = $request->request->getBoolean('weekend', false) || $dayOfWeek >= 6;

        try {
            $result = $this->service->deleteSelfEvent(
                facilityId: $parsedFacilityId,
                actor: $actor,
                year: $year,
                weekNumber: $week,
                dayOfWeek: $dayOfWeek,
                eventId: $eventId,
            );
            $this->addFlash('success', 'Eigenes Tagesereignis wurde entfernt.');

            $redirectParams = [
                'facilityId' => $parsedFacilityId->toString(),
                'year' => $result['year'],
                'week' => $result['week'],
            ];
            if ($preserveWeekend) {
                $redirectParams['weekend'] = '1';
            }

            return $this->redirectToRoute('app_schedule_my_events', $redirectParams);
        } catch (ScheduleFacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (ScheduleAccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (ScheduleInputValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());

            $redirectParams = [
                'facilityId' => $parsedFacilityId->toString(),
                'year' => $year,
                'week' => $week,
            ];
            if ($preserveWeekend) {
                $redirectParams['weekend'] = '1';
            }

            return $this->redirectToRoute('app_schedule_my_events', $redirectParams);
        }
    }

    private function parseFacilityId(string $raw): FacilityId
    {
        try {
            return FacilityId::fromString($raw);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        }
    }
}
