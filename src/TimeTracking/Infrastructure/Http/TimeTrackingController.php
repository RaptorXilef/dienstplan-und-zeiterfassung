<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\WorkLocation;
use App\TimeTracking\Application\ClockAction\ClockActionCommand;
use App\TimeTracking\Application\ClockAction\ClockActionHandler;
use App\TimeTracking\Application\Dashboard\LoadEmployeeClockDashboardHandler;
use App\TimeTracking\Application\Dashboard\LoadEmployeeClockDashboardQuery;
use App\TimeTracking\Application\EmployeeResponse\RespondToTimeRecordEditCommand;
use App\TimeTracking\Application\EmployeeResponse\RespondToTimeRecordEditHandler;
use App\TimeTracking\Application\Overview\BuildTeamPresenceChartHandler;
use App\TimeTracking\Application\Overview\BuildTeamPresenceChartQuery;
use App\TimeTracking\Application\Overview\LoadFacilityTimeTrackingOverviewHandler;
use App\TimeTracking\Application\Overview\LoadFacilityTimeTrackingOverviewQuery;
use App\TimeTracking\Application\Port\TimeRecordRepositoryInterface;
use App\TimeTracking\Application\Port\TimeTrackingAlertAcknowledgmentRepositoryInterface;
use App\TimeTracking\Application\RetroactiveEdit\RetroactivelyEditTimeRecordCommand;
use App\TimeTracking\Application\RetroactiveEdit\RetroactivelyEditTimeRecordHandler;
use App\TimeTracking\Application\SameDayAdjustment\AdjustSameDayBillingCommand;
use App\TimeTracking\Application\SameDayAdjustment\AdjustSameDayBillingHandler;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingDisabledException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\BillingTimeChoice;
use App\TimeTracking\Domain\InvalidPunchTransitionException;
use App\TimeTracking\Domain\PunchAction;
use App\TimeTracking\Domain\RetroactiveEditValidationException;
use App\TimeTracking\Domain\SameDayBillingAdjustmentValidationException;
use App\TimeTracking\Domain\TeamPresenceQualificationFilter;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class TimeTrackingController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly ClockInterface $clock,
        private readonly LoadEmployeeClockDashboardHandler $dashboardHandler,
        private readonly ClockActionHandler $clockActionHandler,
        private readonly RespondToTimeRecordEditHandler $respondHandler,
        private readonly LoadFacilityTimeTrackingOverviewHandler $overviewHandler,
        private readonly RetroactivelyEditTimeRecordHandler $retroactiveEditHandler,
        private readonly AdjustSameDayBillingHandler $sameDayAdjustmentHandler,
        private readonly TimeRecordRepositoryInterface $timeRecordRepository,
        private readonly TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
        private readonly ?TimeTrackingAlertAcknowledgmentRepositoryInterface $alertAcknowledgmentRepository = null,
        private readonly ?BuildTeamPresenceChartHandler $presenceChartHandler = null,
        private readonly ?PlanningWorkspaceRepositoryInterface $workspaceRepository = null,
    ) {
    }

    #[Route('/facilities/{facilityId}/time-tracking', name: 'app_time_tracking_dashboard', methods: ['GET'])]
    public function dashboard(string $facilityId): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $view = $this->dashboardHandler->handle(new LoadEmployeeClockDashboardQuery(
                facilityId: $parsedFacilityId,
                actor: $actor,
            ));
        } catch (TimeTrackingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (TimeTrackingNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);

        return $this->render('time_tracking/dashboard.html.twig', [
            'dashboard' => $view,
            'punchCsrfTokenId' => 'time_tracking_punch_'.$view->facilityId,
            'canViewSchedule' => $this->isGranted(Permission::ScheduleViewPublic->value, $subject),
            'canViewRequests' => $this->isGranted(Permission::AbsenceRequestSubmitOwn->value, $subject)
                || $this->isGranted(Permission::AbsenceRequestManage->value, $subject)
                || $this->isGranted(Permission::TimeTrackingEditRetroactive->value, $subject),
            'canSubmitTimeCorrection' => $this->isGranted(Permission::AbsenceRequestSubmitOwn->value, $subject),
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
            'canManageOvertimeCredits' => $this->isGranted(Permission::OvertimeCreditManage->value, $subject),
        ]);
    }

    #[Route('/facilities/{facilityId}/time-tracking/punch', name: 'app_time_tracking_punch', methods: ['POST'])]
    public function punch(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canClockOwn($actor, $facility)) {
            throw $this->createAccessDeniedException('Keine Berechtigung zum eigenen Stempeln.');
        }

        $this->assertValidCsrfToken('time_tracking_punch_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $rawAction = trim($request->request->getString('action'));
        if ($rawAction === AdjustSameDayBillingHandler::ACTION_NAME) {
            $rawStartTime = trim($request->request->getString('new_billing_start'));
            $rawEndTime = trim($request->request->getString('new_billing_end'));
            $rawReasonPreset = trim($request->request->getString('adjustment_reason_preset'));
            $rawReasonNote = trim($request->request->getString('adjustment_reason_note'));
            $truthfulnessConfirmed = $request->request->getBoolean('truthfulness_confirmed', false);
            $segmentWorkLocations = $this->parseSegmentWorkLocations($request->request->all('segment_work_locations'));

            try {
                $record = $this->sameDayAdjustmentHandler->handle(new AdjustSameDayBillingCommand(
                    facilityId: $parsedFacilityId,
                    actor: $actor,
                    newBillingStartTime: $rawStartTime !== '' ? $rawStartTime : null,
                    newBillingEndTime: $rawEndTime !== '' ? $rawEndTime : null,
                    reasonPreset: $rawReasonPreset !== '' ? $rawReasonPreset : null,
                    reasonNote: $rawReasonNote !== '' ? $rawReasonNote : null,
                    truthfulnessConfirmed: $truthfulnessConfirmed,
                    segmentWorkLocations: $segmentWorkLocations,
                ));

                $this->addFlash('success', 'Abrechnungszeit fuer heute wurde innerhalb Ihrer physischen Anwesenheit angepasst und revisionssicher protokolliert.');
                if ($record->isStatutoryBreakWarningTriggered()) {
                    $this->addFlash('warning', TrackedWorkTimeCalculator::STATUTORY_BREAK_WARNING_MESSAGE);
                }
            } catch (TimeTrackingAccessDeniedException $exception) {
                throw $this->createAccessDeniedException($exception->getMessage(), $exception);
            } catch (TimeTrackingNotFoundException $exception) {
                throw new NotFoundHttpException($exception->getMessage(), $exception);
            } catch (TimeTrackingDisabledException|SameDayBillingAdjustmentValidationException|\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }

            return $this->redirectToRoute('app_time_tracking_dashboard', ['facilityId' => $parsedFacilityId->toString()]);
        }

        $action = PunchAction::tryFrom($rawAction);
        if ($action === null) {
            $this->addFlash('error', 'Ungueltige Stempelaktion.');

            return $this->redirectToRoute('app_time_tracking_dashboard', ['facilityId' => $parsedFacilityId->toString()]);
        }

        $billingStartChoice = null;
        $billingEndChoice = null;

        $rawCombination = trim($request->request->getString('billing_combination'));
        if ($rawCombination !== '' && str_contains($rawCombination, ':')) {
            [$rawComboStart, $rawComboEnd] = explode(':', $rawCombination, 2);
            $billingStartChoice = BillingTimeChoice::tryFrom(trim($rawComboStart));
            $billingEndChoice = BillingTimeChoice::tryFrom(trim($rawComboEnd));
        }

        $rawStartChoice = trim($request->request->getString('billing_start_choice'));
        if ($rawStartChoice !== '') {
            $billingStartChoice = BillingTimeChoice::tryFrom($rawStartChoice);
        }

        $rawEndChoice = trim($request->request->getString('billing_end_choice'));
        if ($rawEndChoice !== '') {
            $billingEndChoice = BillingTimeChoice::tryFrom($rawEndChoice);
        }

        $spontaneousOvertimeWithoutBreak = $request->request->getBoolean('spontaneous_overtime_without_break', false);
        $rawSpontaneousPreset = trim($request->request->getString('spontaneous_overtime_reason_preset'));
        $rawSpontaneousReason = trim($request->request->getString('spontaneous_overtime_reason'));
        $spontaneousOvertimeReason = $rawSpontaneousReason !== '' ? $rawSpontaneousReason : null;
        $rawEarlyPreset = trim($request->request->getString('early_start_reason_preset'));
        $rawEarlyReason = trim($request->request->getString('early_start_reason'));
        $rawWorkLocation = trim($request->request->getString('work_location'));
        $workLocation = $rawWorkLocation !== '' ? WorkLocation::tryFrom($rawWorkLocation) : null;
        $rawTargetRecordId = trim($request->request->getString('target_record_id'));
        $targetRecordId = $rawTargetRecordId !== '' ? $rawTargetRecordId : null;

        try {
            $record = $this->clockActionHandler->handle(new ClockActionCommand(
                facilityId: $parsedFacilityId,
                action: $action,
                actor: $actor,
                billingStartChoice: $billingStartChoice,
                billingEndChoice: $billingEndChoice,
                spontaneousOvertimeWithoutBreak: $spontaneousOvertimeWithoutBreak,
                spontaneousOvertimeReason: $spontaneousOvertimeReason,
                earlyStartReasonPreset: $rawEarlyPreset !== '' ? $rawEarlyPreset : null,
                earlyStartReason: $rawEarlyReason !== '' ? $rawEarlyReason : null,
                spontaneousOvertimeReasonPreset: $rawSpontaneousPreset !== '' ? $rawSpontaneousPreset : null,
                workLocation: $workLocation,
                isKioskRequest: false,
                targetRecordId: $targetRecordId,
            ));

            $this->addFlash('success', sprintf('Aktion "%s" wurde erfolgreich gespeichert.', $action->label()));
            if ($action === PunchAction::CheckOut && $record->isStatutoryBreakWarningTriggered()) {
                $this->addFlash(
                    'warning',
                    $record->isSpontaneousOvertimeWithoutBreak()
                        ? TrackedWorkTimeCalculator::STATUTORY_BREAK_WARNING_MESSAGE
                        : TrackedWorkTimeCalculator::STATUTORY_BREAK_MISSING_WARNING_MESSAGE,
                );
            }
            $linkedStaffId = $actor->getLinkedStaffId();
            if ($linkedStaffId !== null) {
                $restViolation = $this->clockActionHandler->evaluateRestPeriodViolationForAction(
                    facilityId: $parsedFacilityId,
                    staffId: $linkedStaffId,
                    action: $action,
                    record: $record,
                );
                if ($restViolation !== null) {
                    $this->addFlash('warning', $restViolation->message);
                }
            }
        } catch (TimeTrackingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (TimeTrackingNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (TimeTrackingDisabledException|InvalidPunchTransitionException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_time_tracking_dashboard', ['facilityId' => $parsedFacilityId->toString()]);
    }

    #[Route('/facilities/{facilityId}/time-tracking/records/{recordId}/respond', name: 'app_time_tracking_respond', methods: ['POST'])]
    public function respond(string $facilityId, string $recordId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $record = $this->timeRecordRepository->findById($recordId);
        if ($record === null || !$record->getFacilityId()->equals($parsedFacilityId)) {
            throw new NotFoundHttpException('Zeiteintrag wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canRespondToRecord($actor, $facility, $record)) {
            throw $this->createAccessDeniedException('Nur der betroffene Mitarbeiter selbst darf nachtraegliche Aenderungen bestaetigen oder rueckfragen (Vier-Augen-Prinzip).');
        }

        $this->assertValidCsrfToken('time_tracking_respond_'.$recordId, $request->request->getString('_token'));

        $decision = trim($request->request->getString('decision'));
        $note = $request->request->getString('note');

        try {
            $this->respondHandler->handle(new RespondToTimeRecordEditCommand(
                facilityId: $parsedFacilityId,
                recordId: $recordId,
                decision: $decision,
                note: $note !== '' ? $note : null,
                actor: $actor,
            ));

            if ($decision === RespondToTimeRecordEditCommand::DECISION_CONFIRM) {
                $this->addFlash('success', 'Die korrigierte Arbeitszeit wurde von Ihnen bestaetigt.');
            } else {
                $this->addFlash('success', 'Ihre Rueckfrage wurde gespeichert und fuer die Leitung hervorgehoben.');
            }
        } catch (TimeTrackingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (TimeTrackingNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (TimeTrackingDisabledException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_time_tracking_dashboard', ['facilityId' => $parsedFacilityId->toString()]);
    }

    #[Route('/facilities/{facilityId}/time-tracking/overview', name: 'app_time_tracking_overview', methods: ['GET'])]
    public function overview(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();

        $today = $this->clock->today();
        $year = (int) $today->format('Y');
        $month = (int) $today->format('n');

        $rawMonth = trim($request->query->getString('month'));
        if (preg_match('/^(\d{4})-(\d{2})$/', $rawMonth, $matches) === 1) {
            $year = (int) $matches[1];
            $month = (int) $matches[2];
        } else {
            if ($request->query->has('year')) {
                $year = $request->query->getInt('year', $year);
            }
            if ($request->query->has('m')) {
                $month = $request->query->getInt('m', $month);
            }
        }

        $rawArea = trim($request->query->getString('area'));
        $selectedAreaId = $rawArea !== '' ? $this->parseAreaId($rawArea) : null;
        $statusFilter = $request->query->has('status')
            ? trim($request->query->getString('status'))
            : null;
        if ($statusFilter === '') {
            $statusFilter = null;
        }
        $showAcknowledgedAlerts = $request->query->getBoolean('show_ack', false);

        try {
            $view = $this->overviewHandler->handle(new LoadFacilityTimeTrackingOverviewQuery(
                facilityId: $parsedFacilityId,
                year: $year,
                month: $month,
                selectedAreaId: $selectedAreaId,
                statusFilter: $statusFilter,
                actor: $actor,
                showAcknowledgedAlerts: $showAcknowledgedAlerts,
            ));
        } catch (TimeTrackingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (TimeTrackingNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);

        return $this->render('time_tracking/overview.html.twig', [
            'overview' => $view,
            'editCsrfTokenId' => 'time_tracking_edit_'.$view->facilityId,
            'alertCsrfTokenId' => 'time_tracking_alerts_'.$view->facilityId,
            'canClockOwn' => $facility !== null && $this->accessPolicy->canClockOwn($actor, $facility),
            'canViewSchedule' => $this->isGranted(Permission::ScheduleViewPublic->value, $subject),
            'canViewRequests' => $this->isGranted(Permission::AbsenceRequestSubmitOwn->value, $subject)
                || $this->isGranted(Permission::AbsenceRequestManage->value, $subject)
                || $this->isGranted(Permission::TimeTrackingEditRetroactive->value, $subject),
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
            'canManageOvertimeCredits' => $this->isGranted(Permission::OvertimeCreditManage->value, $subject),
        ]);
    }

    #[Route('/facilities/{facilityId}/time-tracking/records/edit', name: 'app_time_tracking_edit_record', methods: ['POST'])]
    public function editRecord(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canEditAnyRetroactive($actor, $facility)) {
            throw $this->createAccessDeniedException('Keine Berechtigung fuer nachtraegliche Korrekturen von Stempelzeiten.');
        }

        $this->assertValidCsrfToken('time_tracking_edit_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $redirectParams = $this->buildOverviewRedirectParams($parsedFacilityId, $request);

        $rawStaffId = trim($request->request->getString('staff_id'));
        if ($rawStaffId === '') {
            $this->addFlash('error', 'Bitte waehlen Sie einen Mitarbeiter aus.');

            return $this->redirectToRoute('app_time_tracking_overview', $redirectParams);
        }

        $staffId = $this->parseStaffId($rawStaffId);
        $workDateIso = trim($request->request->getString('work_date'));
        $block1Start = trim($request->request->getString('block1_start'));
        $block1End = trim($request->request->getString('block1_end'));
        $block2Start = trim($request->request->getString('block2_start'));
        $block2End = trim($request->request->getString('block2_end'));
        $block1Location = WorkLocation::tryFrom(trim($request->request->getString('block1_work_location')));
        $block2Location = WorkLocation::tryFrom(trim($request->request->getString('block2_work_location')));
        $block1EndsNextDay = $request->request->getBoolean('block1_ends_next_day', false);
        $block2EndsNextDay = $request->request->getBoolean('block2_ends_next_day', false);
        $additionalBlocks = $this->parseAdditionalRetroBlocks(
            $request->request->all('additional_blocks_start'),
            $request->request->all('additional_blocks_end'),
            $request->request->all('additional_blocks_location'),
            $request->request->all('additional_blocks_ends_next_day'),
        );
        $stampedBreakMinutes = $request->request->getInt('stamped_break_minutes', 0);
        $reason = $request->request->getString('reason');

        try {
            $this->retroactiveEditHandler->handle(new RetroactivelyEditTimeRecordCommand(
                facilityId: $parsedFacilityId,
                staffId: $staffId,
                workDateIso: $workDateIso,
                block1Start: $block1Start,
                block1End: $block1End,
                block2Start: $block2Start !== '' ? $block2Start : null,
                block2End: $block2End !== '' ? $block2End : null,
                stampedBreakMinutes: $stampedBreakMinutes,
                reason: $reason,
                actor: $actor,
                block1WorkLocation: $block1Location,
                block2WorkLocation: $block2Location,
                additionalBlocks: $additionalBlocks,
                block1EndsNextDay: $block1EndsNextDay,
                block2EndsNextDay: $block2EndsNextDay,
            ));

            $this->addFlash(
                'success',
                'Zeiteintrag wurde korrigiert und eine unveraenderliche Revision angelegt. Die Bestaetigung durch den Mitarbeiter steht nun aus.',
            );
        } catch (TimeTrackingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (TimeTrackingNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (TimeTrackingDisabledException|RetroactiveEditValidationException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_time_tracking_overview', $redirectParams);
    }

    #[Route('/facilities/{facilityId}/time-tracking/alerts/acknowledge', name: 'app_time_tracking_alert_acknowledge', methods: ['POST'])]
    public function acknowledgeAlert(string $facilityId, Request $request): Response
    {
        return $this->handleAlertAcknowledgmentAction($facilityId, $request, acknowledge: true);
    }

    #[Route('/facilities/{facilityId}/time-tracking/alerts/reopen', name: 'app_time_tracking_alert_reopen', methods: ['POST'])]
    public function reopenAlert(string $facilityId, Request $request): Response
    {
        return $this->handleAlertAcknowledgmentAction($facilityId, $request, acknowledge: false);
    }

    #[Route('/facilities/{facilityId}/time-tracking/team/presence-chart', name: 'app_time_tracking_presence_chart', methods: ['GET'])]
    public function presenceChart(string $facilityId, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();

        $rawDate = trim($request->query->getString('date'));
        $dateIso = $rawDate !== '' ? $rawDate : null;
        $qualification = TeamPresenceQualificationFilter::tryParse($request->query->getString('qualification'));

        if ($this->presenceChartHandler === null) {
            throw new \LogicException('Presence chart handler is not configured.');
        }

        try {
            $payload = $this->presenceChartHandler->handle(new BuildTeamPresenceChartQuery(
                facilityId: $parsedFacilityId,
                dateIso: $dateIso,
                qualification: $qualification,
                actor: $actor,
            ));
        } catch (TimeTrackingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (TimeTrackingNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (TimeTrackingDisabledException $exception) {
            $response = new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        } catch (\InvalidArgumentException $exception) {
            $response = new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_BAD_REQUEST);
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        }

        $response = new JsonResponse($payload, Response::HTTP_OK);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function handleAlertAcknowledgmentAction(string $facilityId, Request $request, bool $acknowledge): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canViewAll($actor, $facility)) {
            throw $this->createAccessDeniedException('Keine Berechtigung fuer Leitungs-Meldungen dieser Einrichtung.');
        }

        $this->assertValidCsrfToken('time_tracking_alerts_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $redirectParams = $this->buildOverviewRedirectParams($parsedFacilityId, $request);
        $alertKey = trim($request->request->getString('alert_key'));
        $rawStaffId = trim($request->request->getString('staff_id'));

        if (preg_match('/^[a-f0-9]{64}$/', $alertKey) !== 1) {
            $this->addFlash('error', 'Ungueltiger Meldungs-Schluessel.');

            return $this->redirectToRoute('app_time_tracking_overview', $redirectParams);
        }

        try {
            $staffId = StaffId::fromString($rawStaffId);
        } catch (\InvalidArgumentException) {
            $this->addFlash('error', 'Ungueltige Mitarbeiter-ID fuer die Leitungs-Meldung.');

            return $this->redirectToRoute('app_time_tracking_overview', $redirectParams);
        }

        $year = (int) $this->clock->today()->format('Y');
        $returnMonth = trim($request->request->getString('return_month'));
        if (preg_match('/^(\d{4})-(\d{2})$/', $returnMonth, $matches) === 1) {
            $year = (int) $matches[1];
        }

        $staffAreaId = null;
        $staffFound = false;
        if ($this->workspaceRepository !== null) {
            $snapshot = $this->workspaceRepository->load($parsedFacilityId, $year);
            if ($snapshot === null && $facility->planningYear !== $year) {
                $snapshot = $this->workspaceRepository->load($parsedFacilityId, $facility->planningYear);
            }
            if ($snapshot !== null) {
                foreach ($snapshot->staffMembers as $member) {
                    if ($member->id->equals($staffId)) {
                        $staffAreaId = $member->areaId;
                        $staffFound = true;
                        break;
                    }
                }
            }
        }

        if (!$staffFound || !$this->accessPolicy->canViewStaffInOverview($actor, $facility, $staffAreaId)) {
            throw $this->createAccessDeniedException('Keine Berechtigung fuer Leitungs-Meldungen dieses Bereichs.');
        }

        if ($this->alertAcknowledgmentRepository === null) {
            throw new \LogicException('Alert acknowledgment repository is not configured.');
        }

        if ($acknowledge) {
            $this->alertAcknowledgmentRepository->acknowledge(
                facilityId: $parsedFacilityId,
                alertKey: $alertKey,
                actorUserId: $actor->getActorUserId(),
                nowUtc: $this->clock->now()->setTimezone(new \DateTimeZone('UTC')),
            );
            $this->addFlash('success', 'Leitungs-Meldung wurde als erledigt markiert.');
        } else {
            $this->alertAcknowledgmentRepository->reopen($parsedFacilityId, $alertKey);
            $this->addFlash('success', 'Leitungs-Meldung wurde wieder geoeffnet.');
        }

        return $this->redirectToRoute('app_time_tracking_overview', $redirectParams);
    }

    /**
     * @return array<string, string>
     */
    private function buildOverviewRedirectParams(FacilityId $facilityId, Request $request): array
    {
        $params = ['facilityId' => $facilityId->toString()];

        $returnMonth = trim($request->request->getString('return_month'));
        if ($returnMonth !== '') {
            $params['month'] = $returnMonth;
        }

        $returnArea = trim($request->request->getString('return_area'));
        if ($returnArea !== '') {
            $params['area'] = $returnArea;
        }

        $returnStatus = trim($request->request->getString('return_status'));
        if ($returnStatus !== '') {
            $params['status'] = $returnStatus;
        }

        $returnShowAck = trim($request->request->getString('return_show_ack'));
        if ($returnShowAck === '1') {
            $params['show_ack'] = '1';
        }

        return $params;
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

    /**
     * @param array<mixed, mixed> $starts
     * @param array<mixed, mixed> $ends
     * @param array<mixed, mixed> $locations
     * @param array<mixed, mixed> $endsNextDayFlags
     *
     * @return list<array{start: string, end: string, workLocation: ?WorkLocation, endsNextDay: bool}>
     */
    private function parseAdditionalRetroBlocks(
        array $starts,
        array $ends,
        array $locations,
        array $endsNextDayFlags = [],
    ): array {
        $maxCount = max(count($starts), count($ends));
        $result = [];
        for ($i = 0; $i < $maxCount; ++$i) {
            $rawStart = $starts[$i] ?? '';
            $rawEnd = $ends[$i] ?? '';
            $rawLoc = $locations[$i] ?? '';
            $rawNextDay = $endsNextDayFlags[$i] ?? null;
            $start = is_string($rawStart) ? trim($rawStart) : '';
            $end = is_string($rawEnd) ? trim($rawEnd) : '';
            if ($start === '' && $end === '') {
                continue;
            }
            $location = is_string($rawLoc) ? WorkLocation::tryFrom(trim($rawLoc)) : null;
            $endsNextDay = in_array($rawNextDay, ['1', 1, true, 'true', 'on'], true);
            $result[] = [
                'start' => $start,
                'end' => $end,
                'workLocation' => $location,
                'endsNextDay' => $endsNextDay,
            ];
        }

        return $result;
    }

    /**
     * @param array<mixed, mixed> $raw
     *
     * @return array<int, WorkLocation>
     */
    private function parseSegmentWorkLocations(array $raw): array
    {
        $parsed = [];
        foreach ($raw as $idx => $value) {
            if ((!is_int($idx) && !ctype_digit($idx)) || !is_string($value)) {
                continue;
            }
            $location = WorkLocation::tryFrom(trim($value));
            if ($location !== null) {
                $parsed[(int) $idx] = $location;
            }
        }

        return $parsed;
    }
}
