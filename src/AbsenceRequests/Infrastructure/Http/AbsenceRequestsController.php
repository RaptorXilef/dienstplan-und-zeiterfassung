<?php

declare(strict_types=1);

namespace App\AbsenceRequests\Infrastructure\Http;

use App\AbsenceRequests\Application\AbsenceRequestsAccessDeniedException;
use App\AbsenceRequests\Application\AbsenceRequestsNotFoundException;
use App\AbsenceRequests\Application\AbsenceRequestsValidationException;
use App\AbsenceRequests\Application\AnnualCalendar\BuildAnnualAbsenceCalendarHandler;
use App\AbsenceRequests\Application\Cancellation\DecideAbsenceCancellationCommand;
use App\AbsenceRequests\Application\Cancellation\DecideAbsenceCancellationHandler;
use App\AbsenceRequests\Application\Cancellation\RequestAbsenceCancellationCommand;
use App\AbsenceRequests\Application\Cancellation\RequestAbsenceCancellationHandler;
use App\AbsenceRequests\Application\CancelOwnAbsenceRequest\CancelOwnAbsenceRequestCommand;
use App\AbsenceRequests\Application\CancelOwnAbsenceRequest\CancelOwnAbsenceRequestHandler;
use App\AbsenceRequests\Application\DecideAbsenceRequest\DecideAbsenceRequestCommand;
use App\AbsenceRequests\Application\DecideAbsenceRequest\DecideAbsenceRequestHandler;
use App\AbsenceRequests\Application\EmployeeResponse\RespondToAbsenceEntryCommand;
use App\AbsenceRequests\Application\EmployeeResponse\RespondToAbsenceEntryHandler;
use App\AbsenceRequests\Application\Hub\LoadAbsenceRequestsHubHandler;
use App\AbsenceRequests\Application\Hub\LoadAbsenceRequestsHubQuery;
use App\AbsenceRequests\Application\ManageQuotaRules\DeleteQuotaRuleCommand;
use App\AbsenceRequests\Application\ManageQuotaRules\ManageAbsenceQuotaRuleHandler;
use App\AbsenceRequests\Application\ManageQuotaRules\SaveQuotaRuleCommand;
use App\AbsenceRequests\Application\RecordDirectAbsence\RecordDirectAbsenceCommand;
use App\AbsenceRequests\Application\RecordDirectAbsence\RecordDirectAbsenceHandler;
use App\AbsenceRequests\Application\RecordSickLeave\RecordSickLeaveRangeCommand;
use App\AbsenceRequests\Application\RecordSickLeave\RecordSickLeaveRangeHandler;
use App\AbsenceRequests\Application\RemoteWork\DecideRemoteWorkRequestCommand;
use App\AbsenceRequests\Application\RemoteWork\DecideRemoteWorkRequestHandler;
use App\AbsenceRequests\Application\RemoteWork\SubmitRemoteWorkRequestCommand;
use App\AbsenceRequests\Application\RemoteWork\SubmitRemoteWorkRequestHandler;
use App\AbsenceRequests\Application\SelfSickReport\RequestSickCertificateCommand;
use App\AbsenceRequests\Application\SelfSickReport\RequestSickCertificateHandler;
use App\AbsenceRequests\Application\SelfSickReport\SubmitSelfSickReportCommand;
use App\AbsenceRequests\Application\SelfSickReport\SubmitSelfSickReportHandler;
use App\AbsenceRequests\Application\SubmitAbsenceRequest\SubmitAbsenceRequestCommand;
use App\AbsenceRequests\Application\SubmitAbsenceRequest\SubmitAbsenceRequestHandler;
use App\AbsenceRequests\Application\TimeCorrection\DecideTimeCorrectionRequestCommand;
use App\AbsenceRequests\Application\TimeCorrection\DecideTimeCorrectionRequestHandler;
use App\AbsenceRequests\Application\TimeCorrection\SubmitTimeCorrectionRequestCommand;
use App\AbsenceRequests\Application\TimeCorrection\SubmitTimeCorrectionRequestHandler;
use App\AbsenceRequests\Domain\AbsenceEmployeeConfirmationStatus;
use App\AbsenceRequests\Domain\AbsenceRequestStatus;
use App\AbsenceRequests\Domain\AbsenceRequestType;
use App\AbsenceRequests\Domain\QuotaRuleDefinition;
use App\AbsenceRequests\Domain\SickLeaveType;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\LeadApprovalPolicyInterface;
use App\Contracts\Security\Permission;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\CarrierId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class AbsenceRequestsController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly LoadAbsenceRequestsHubHandler $hubHandler,
        private readonly SubmitAbsenceRequestHandler $submitAbsenceHandler,
        private readonly DecideAbsenceRequestHandler $decideAbsenceHandler,
        private readonly CancelOwnAbsenceRequestHandler $cancelOwnHandler,
        private readonly ManageAbsenceQuotaRuleHandler $quotaRuleHandler,
        private readonly RecordSickLeaveRangeHandler $sickLeaveHandler,
        private readonly SubmitTimeCorrectionRequestHandler $submitTimeCorrectionHandler,
        private readonly DecideTimeCorrectionRequestHandler $decideTimeCorrectionHandler,
        private readonly SubmitRemoteWorkRequestHandler $submitRemoteWorkHandler,
        private readonly DecideRemoteWorkRequestHandler $decideRemoteWorkHandler,
        private readonly SubmitSelfSickReportHandler $submitSelfSickReportHandler,
        private readonly RequestSickCertificateHandler $requestSickCertificateHandler,
        private readonly RequestAbsenceCancellationHandler $requestCancellationHandler,
        private readonly DecideAbsenceCancellationHandler $decideCancellationHandler,
        private readonly RecordDirectAbsenceHandler $recordDirectAbsenceHandler,
        private readonly RespondToAbsenceEntryHandler $respondToAbsenceEntryHandler,
        private readonly BuildAnnualAbsenceCalendarHandler $annualCalendarHandler,
        private readonly CsrfTokenManagerInterface $csrfTokenManager,
        private readonly ?LeadApprovalPolicyInterface $leadApprovalPolicy = null,
    ) {
    }

    #[Route('/facilities/{facilityId}/requests', name: 'app_absence_requests_hub', methods: ['GET'])]
    public function index(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();

        $requestedTab = trim($request->query->getString('tab'));
        $capacityMonth = trim($request->query->getString('month'));
        $rawYear = trim($request->query->getString('year'));
        $capacityYear = ctype_digit($rawYear) ? (int) $rawYear : null;
        $calendarAreaId = trim($request->query->getString('areaId'));
        $prefillDate = trim($request->query->getString('date'));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $prefillDate) !== 1) {
            $prefillDate = null;
        }

        try {
            $hub = $this->hubHandler->handle(new LoadAbsenceRequestsHubQuery(
                facilityId: $parsedFacilityId,
                actor: $actor,
                requestedTab: $requestedTab !== '' ? $requestedTab : null,
                capacityMonth: $capacityMonth !== '' ? $capacityMonth : null,
                capacityYear: $capacityYear,
                calendarAreaId: $calendarAreaId !== '' ? $calendarAreaId : null,
            ));
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }

        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);

        $enabledRequestTypes = [AbsenceRequestType::Urlaub];
        if ($hub->azvEnabled) {
            $enabledRequestTypes[] = AbsenceRequestType::Azv;
        }
        if ($hub->rtEnabled) {
            $enabledRequestTypes[] = AbsenceRequestType::Regenerationstag;
        }
        if ($hub->buEnabled) {
            $enabledRequestTypes[] = AbsenceRequestType::Bildungsurlaub;
        }
        $enabledRequestTypes[] = AbsenceRequestType::OvertimeReductionDay;
        $enabledRequestTypes[] = AbsenceRequestType::OvertimeReductionHourly;

        return $this->render('absence_requests/index.html.twig', [
            'hub' => $hub,
            'prefillDate' => $prefillDate,
            'requestTypes' => $enabledRequestTypes,
            'sickLeaveTypes' => SickLeaveType::cases(),
            'canViewSchedule' => $this->isGranted(Permission::ScheduleViewPublic->value, $subject),
            'canViewTimeTracking' => $hub->timeTrackingEnabled && (
                $this->isGranted(Permission::TimeTrackingClockOwn->value, $subject)
                || $this->isGranted(Permission::TimeTrackingViewAll->value, $subject)
            ),
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/submit', name: 'app_absence_requests_submit', methods: ['POST'])]
    public function submitAbsenceRequest(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestSubmitOwn->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('absence_request_submit_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $rawType = trim($request->request->getString('type'));
        $customCode = null;
        if (str_starts_with($rawType, 'custom:')) {
            $type = AbsenceRequestType::CustomCode;
            $parsedCustom = trim(substr($rawType, 7));
            $customCode = $parsedCustom !== '' ? $parsedCustom : null;
        } else {
            $type = AbsenceRequestType::tryFrom($rawType);
            if ($type === AbsenceRequestType::CustomCode) {
                $parsedCustom = trim($request->request->getString('custom_code'));
                $customCode = $parsedCustom !== '' ? $parsedCustom : null;
            }
        }
        if ($type === null) {
            $this->addFlash('error', 'Ungueltige Antragsart.');

            return $this->redirectToRoute('app_absence_requests_hub', [
                'facilityId' => $parsedFacilityId->toString(),
                'tab' => LoadAbsenceRequestsHubQuery::TAB_REQUESTS,
            ]);
        }

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $created = $this->submitAbsenceHandler->handle(new SubmitAbsenceRequestCommand(
                facilityId: $parsedFacilityId,
                type: $type,
                startDateIso: $request->request->getString('start_date'),
                endDateIso: $request->request->getString('end_date'),
                startTime: $request->request->getString('start_time') !== '' ? $request->request->getString('start_time') : null,
                endTime: $request->request->getString('end_time') !== '' ? $request->request->getString('end_time') : null,
                employeeNote: $request->request->getString('employee_note') !== '' ? $request->request->getString('employee_note') : null,
                actor: $actor,
                customCode: $customCode,
            ));

            if ($created->getStatus() === AbsenceRequestStatus::Approved) {
                $this->addFlash('success', 'Ihr stundenweiser Mehrzeitabbau wurde automatisch genehmigt und direkt im Dienstplan eingetragen.');
            } elseif ($created->isQuotaExceededAtSubmission()) {
                $this->addFlash('success', 'Ihr Antrag wurde eingereicht (Hinweis: Das Kontingent ist in diesem Zeitraum bereits ausgeschoepft - die Leitung prueft den Antrag manuell).');
            } else {
                $this->addFlash('success', 'Ihr Abwesenheitsantrag wurde erfolgreich eingereicht.');
            }
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_REQUESTS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/{requestId}/cancel', name: 'app_absence_requests_cancel', methods: ['POST'])]
    public function cancelOwnRequest(string $facilityId, string $requestId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestSubmitOwn->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('absence_request_cancel_'.$requestId, $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $this->cancelOwnHandler->handle(new CancelOwnAbsenceRequestCommand(
                facilityId: $parsedFacilityId,
                requestId: $requestId,
                actor: $actor,
            ));
            $this->addFlash('success', 'Ihr offener Antrag wurde zurueckgezogen.');
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_REQUESTS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/{requestId}/decide', name: 'app_absence_requests_decide', methods: ['POST'])]
    public function decideAbsenceRequest(string $facilityId, string $requestId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $this->assertCanAccessDecisionEndpoint($actor, $parsedFacilityId, $facility?->carrierId);

        $this->assertValidCsrfToken('absence_request_decide_'.$requestId, $request->request->getString('_token'));

        $decision = trim($request->request->getString('decision'));
        $reason = $request->request->getString('decision_reason');
        $confirmQuotaOverride = $request->request->getBoolean('confirm_quota_override', false);

        try {
            $this->decideAbsenceHandler->handle(new DecideAbsenceRequestCommand(
                facilityId: $parsedFacilityId,
                requestId: $requestId,
                decision: $decision,
                decisionReason: $reason !== '' ? $reason : null,
                actor: $actor,
                confirmQuotaOverride: $confirmQuotaOverride,
            ));

            if ($decision === DecideAbsenceRequestCommand::DECISION_APPROVE) {
                $this->addFlash('success', 'Antrag wurde genehmigt und automatisch im Dienstplan eingetragen.');
            } else {
                $this->addFlash('success', 'Antrag wurde abgelehnt.');
            }
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        $returnTab = trim($request->request->getString('return_tab', LoadAbsenceRequestsHubQuery::TAB_APPROVALS));
        if ($returnTab === LoadAbsenceRequestsHubQuery::TAB_CALENDAR) {
            $routeParams = [
                'facilityId' => $parsedFacilityId->toString(),
                'tab' => LoadAbsenceRequestsHubQuery::TAB_CALENDAR,
            ];

            $rawReturnYear = trim($request->request->getString('return_year'));
            if (ctype_digit($rawReturnYear)) {
                $parsedYear = (int) $rawReturnYear;
                if ($parsedYear >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $parsedYear <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
                    $routeParams['year'] = $parsedYear;
                }
            } elseif ($facility !== null) {
                $routeParams['year'] = $facility->planningYear;
            }

            $rawReturnAreaId = trim($request->request->getString('return_area_id'));
            if ($rawReturnAreaId !== '') {
                try {
                    $routeParams['areaId'] = AreaId::fromString($rawReturnAreaId)->toString();
                } catch (\InvalidArgumentException) {
                    // Ignore invalid area IDs on redirect (strict allowlist).
                }
            }

            return $this->redirectToRoute('app_absence_requests_hub', $routeParams);
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_APPROVALS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/sick/submit', name: 'app_absence_requests_sick_submit', methods: ['POST'])]
    public function submitSelfSickReport(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestSubmitOwn->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('absence_sick_self_submit_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $rawType = trim($request->request->getString('sick_type'));
        $sickType = match ($rawType) {
            'sick_certificate', SickLeaveType::KrankMitAttest->value => SickLeaveType::KrankMitAttest,
            'sick_child', SickLeaveType::Kindkrank->value => SickLeaveType::Kindkrank,
            'sick_karenz', SickLeaveType::Karenztag->value => SickLeaveType::Karenztag,
            default => null,
        };

        if ($sickType === null) {
            $this->addFlash('error', 'Bitte waehlen Sie "Krank (Attest)", "Krank (Kind)" oder "Krank (Karenz)".');

            return $this->redirectToRoute('app_absence_requests_hub', [
                'facilityId' => $parsedFacilityId->toString(),
                'tab' => LoadAbsenceRequestsHubQuery::TAB_REQUESTS,
            ]);
        }

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            // Strict DSGVO: NEVER pass any reason/note field for self-service sick reporting!
            $result = $this->submitSelfSickReportHandler->handle(new SubmitSelfSickReportCommand(
                facilityId: $parsedFacilityId,
                sickLeaveType: $sickType,
                startDateIso: $request->request->getString('start_date'),
                endDateIso: $request->request->getString('end_date'),
                actor: $actor,
            ));

            $flashMessage = sprintf(
                'Ihre Krankmeldung (%s) fuer %d Werktag(e) wurde sofort im Dienstplan eingetragen und an die Leitung gemeldet.',
                $sickType->label(),
                $result->affectedWorkdaysCount,
            );
            if ($result->adjustmentSummaries !== []) {
                $flashMessage .= ' '.implode(' ', $result->adjustmentSummaries);
            }

            $this->addFlash('success', $flashMessage);
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_REQUESTS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/sick/{requestId}/require-certificate', name: 'app_absence_requests_sick_require_certificate', methods: ['POST'])]
    public function requireSickCertificate(string $facilityId, string $requestId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $this->assertCanAccessDecisionEndpoint($actor, $parsedFacilityId, $facility?->carrierId);

        $this->assertValidCsrfToken('absence_sick_require_cert_'.$requestId, $request->request->getString('_token'));

        $rawNote = trim($request->request->getString('certificate_note'));

        try {
            $this->requestSickCertificateHandler->handle(new RequestSickCertificateCommand(
                facilityId: $parsedFacilityId,
                sickRecordId: $requestId,
                note: $rawNote !== '' ? $rawNote : null,
                actor: $actor,
            ));

            $this->addFlash('success', 'Aerztliches Attest wurde angefordert. Die Krankmeldung wurde im Dienstplan von KO auf KA umgestellt und das Karenztag-Kontingent wieder freigegeben.');
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        $returnTab = trim($request->request->getString('return_tab', LoadAbsenceRequestsHubQuery::TAB_APPROVALS));
        if (!in_array($returnTab, [LoadAbsenceRequestsHubQuery::TAB_APPROVALS, LoadAbsenceRequestsHubQuery::TAB_SICK_LEAVE], true)) {
            $returnTab = LoadAbsenceRequestsHubQuery::TAB_APPROVALS;
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => $returnTab,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/{requestId}/cancel-request', name: 'app_absence_requests_cancel_request', methods: ['POST'])]
    public function requestAbsenceCancellation(string $facilityId, string $requestId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestSubmitOwn->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('absence_request_cancel_req_'.$requestId, $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();
        $rawReason = trim($request->request->getString('cancellation_reason'));

        try {
            $this->requestCancellationHandler->handle(new RequestAbsenceCancellationCommand(
                facilityId: $parsedFacilityId,
                requestId: $requestId,
                reason: $rawReason !== '' ? $rawReason : null,
                actor: $actor,
            ));

            $this->addFlash('success', 'Ihr Ruecknahme-Antrag fuer die genehmigte Abwesenheit wurde an die Leitung gesendet.');
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_REQUESTS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/{requestId}/cancel-decide', name: 'app_absence_requests_cancel_decide', methods: ['POST'])]
    public function decideAbsenceCancellation(string $facilityId, string $requestId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $this->assertCanAccessDecisionEndpoint($actor, $parsedFacilityId, $facility?->carrierId);

        $this->assertValidCsrfToken('absence_request_cancel_decide_'.$requestId, $request->request->getString('_token'));

        $decision = trim($request->request->getString('decision'));
        $rawReason = trim($request->request->getString('decision_reason'));

        try {
            $this->decideCancellationHandler->handle(new DecideAbsenceCancellationCommand(
                facilityId: $parsedFacilityId,
                requestId: $requestId,
                decision: $decision,
                decisionReason: $rawReason !== '' ? $rawReason : null,
                actor: $actor,
            ));

            if ($decision === DecideAbsenceCancellationCommand::DECISION_APPROVE) {
                $this->addFlash('success', 'Ruecknahme wurde genehmigt, der Eintrag aus dem Dienstplan entfernt und das Kontingent wieder gutgeschrieben.');
            } else {
                $this->addFlash('success', 'Ruecknahme-Antrag wurde abgelehnt. Die genehmigte Abwesenheit bleibt bestehen.');
            }
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_APPROVALS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/quotas/save', name: 'app_absence_requests_quota_save', methods: ['POST'])]
    public function saveQuotaRule(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestManage->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('absence_quota_save_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();
        $ruleId = trim($request->request->getString('rule_id'));
        $ruleScope = trim($request->request->getString('rule_scope'));
        if ($ruleScope === '') {
            $ruleScope = QuotaRuleDefinition::SCOPE_LEGACY_COMBINED;
        }
        $targetAreaId = trim($request->request->getString('target_area_id'));
        $rawMaxArea = trim($request->request->getString('max_per_area'));
        $rawMaxFacility = trim($request->request->getString('max_per_facility'));
        $maxPerArea = $ruleScope === QuotaRuleDefinition::SCOPE_GLOBAL_FACILITY
            ? null
            : ($rawMaxArea !== '' ? (int) $rawMaxArea : null);
        $maxPerFacility = in_array($ruleScope, [
            QuotaRuleDefinition::SCOPE_GENERAL_AREA,
            QuotaRuleDefinition::SCOPE_AREA_SPECIFIC,
        ], true)
            ? null
            : ($rawMaxFacility !== '' ? (int) $rawMaxFacility : null);

        try {
            $this->quotaRuleHandler->save(new SaveQuotaRuleCommand(
                facilityId: $parsedFacilityId,
                ruleId: $ruleId !== '' ? $ruleId : null,
                name: $request->request->getString('name'),
                startDateIso: $request->request->getString('start_date') !== '' ? $request->request->getString('start_date') : null,
                endDateIso: $request->request->getString('end_date') !== '' ? $request->request->getString('end_date') : null,
                maxPerArea: $maxPerArea,
                maxPerFacility: $maxPerFacility,
                isActive: $request->request->getBoolean('is_active', true),
                actor: $actor,
                scope: $ruleScope,
                targetAreaId: $targetAreaId !== '' ? $targetAreaId : null,
            ));

            $this->addFlash('success', 'Kontingent-Regel wurde gespeichert.');
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_QUOTAS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/quotas/{ruleId}/delete', name: 'app_absence_requests_quota_delete', methods: ['POST'])]
    public function deleteQuotaRule(string $facilityId, string $ruleId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestManage->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('absence_quota_delete_'.$ruleId, $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $this->quotaRuleHandler->delete(new DeleteQuotaRuleCommand(
                facilityId: $parsedFacilityId,
                ruleId: $ruleId,
                actor: $actor,
            ));
            $this->addFlash('success', 'Kontingent-Regel wurde geloescht.');
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_QUOTAS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/sick-leave', name: 'app_absence_requests_sick_leave', methods: ['POST'])]
    public function recordSickLeave(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestManage->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('absence_sick_leave_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $rawStaffId = trim($request->request->getString('staff_id'));
        $sickType = SickLeaveType::tryFrom($request->request->getString('sick_leave_type'));
        if ($rawStaffId === '' || $sickType === null) {
            $this->addFlash('error', 'Bitte Mitarbeiter und Krankmeldungs-Art auswaehlen.');

            return $this->redirectToRoute('app_absence_requests_hub', [
                'facilityId' => $parsedFacilityId->toString(),
                'tab' => LoadAbsenceRequestsHubQuery::TAB_SICK_LEAVE,
            ]);
        }

        $staffId = $this->parseStaffId($rawStaffId);
        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $result = $this->sickLeaveHandler->handle(new RecordSickLeaveRangeCommand(
                facilityId: $parsedFacilityId,
                staffId: $staffId,
                sickLeaveType: $sickType,
                startDateIso: $request->request->getString('start_date'),
                endDateIso: $request->request->getString('end_date'),
                note: $request->request->getString('note') !== '' ? $request->request->getString('note') : null,
                actor: $actor,
            ));

            $flashMessage = sprintf(
                'Krankmeldung (%s) wurde fuer %d Werktag(e) direkt in den Dienstplan eingetragen.',
                $sickType->label(),
                $result->affectedWorkdaysCount,
            );
            if ($result->adjustmentSummaries !== []) {
                $flashMessage .= ' '.implode(' ', $result->adjustmentSummaries);
            }

            $this->addFlash('success', $flashMessage);
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_SICK_LEAVE,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/time-correction/submit', name: 'app_absence_requests_time_correction_submit', methods: ['POST'])]
    public function submitTimeCorrection(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestSubmitOwn->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('time_correction_submit_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $this->submitTimeCorrectionHandler->handle(new SubmitTimeCorrectionRequestCommand(
                facilityId: $parsedFacilityId,
                workDateIso: $request->request->getString('work_date'),
                proposedStartTime: $request->request->getString('proposed_start_time'),
                proposedEndTime: $request->request->getString('proposed_end_time'),
                proposedBreakMinutes: $request->request->getInt('proposed_break_minutes', 0),
                reason: $request->request->getString('reason'),
                actor: $actor,
                proposedEndsNextDay: $request->request->getBoolean('proposed_ends_next_day', false),
            ));

            $this->addFlash('success', 'Ihr Arbeitszeitkorrektur-Antrag wurde zur Pruefung eingereicht.');
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        if (trim($request->request->getString('return_to')) === 'schedule_changes') {
            $workDate = trim($request->request->getString('work_date'));
            $params = [
                'facilityId' => $parsedFacilityId->toString(),
                '_fragment' => 'time-correction-form',
            ];
            if ($workDate !== '') {
                $params['date'] = $workDate;
            }

            return $this->redirectToRoute('app_schedule_changes', $params);
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_REQUESTS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/time-correction/{requestId}/decide', name: 'app_absence_requests_time_correction_decide', methods: ['POST'])]
    public function decideTimeCorrection(string $facilityId, string $requestId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();

        $this->assertValidCsrfToken('time_correction_decide_'.$requestId, $request->request->getString('_token'));

        $decision = trim($request->request->getString('decision'));
        $reason = $request->request->getString('decision_reason');

        try {
            $this->decideTimeCorrectionHandler->handle(new DecideTimeCorrectionRequestCommand(
                facilityId: $parsedFacilityId,
                requestId: $requestId,
                decision: $decision,
                decisionReason: $reason !== '' ? $reason : null,
                actor: $actor,
            ));

            if ($decision === DecideTimeCorrectionRequestCommand::DECISION_APPROVE) {
                $this->addFlash('success', 'Arbeitszeitkorrektur wurde genehmigt, in die Stempeluhr uebernommen und mit Revisionshistorie dokumentiert.');
            } else {
                $this->addFlash('success', 'Arbeitszeitkorrektur-Antrag wurde abgelehnt.');
            }
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        if (trim($request->request->getString('return_to')) === 'schedule_changes') {
            return $this->redirectToRoute('app_schedule_changes', [
                'facilityId' => $parsedFacilityId->toString(),
                '_fragment' => 'management-time-corrections',
            ]);
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_APPROVALS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/remote-work/submit', name: 'app_absence_requests_remote_work_submit', methods: ['POST'])]
    public function submitRemoteWorkRequest(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestSubmitOwn->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('remote_work_submit_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $actor = $this->actorProvider->requireCurrentActor();
        $rawReason = trim($request->request->getString('reason'));

        try {
            $this->submitRemoteWorkHandler->handle(new SubmitRemoteWorkRequestCommand(
                facilityId: $parsedFacilityId,
                reason: $rawReason !== '' ? $rawReason : null,
                actor: $actor,
            ));

            $this->addFlash('success', 'Ihr Antrag auf Freischaltung fuer Homeoffice / Telearbeit wurde an die Leitung gesendet.');
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        if (trim($request->request->getString('return_to')) === 'time_tracking') {
            return $this->redirectToRoute('app_time_tracking_dashboard', [
                'facilityId' => $parsedFacilityId->toString(),
            ]);
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_REQUESTS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/remote-work/{requestId}/decide', name: 'app_absence_requests_remote_work_decide', methods: ['POST'])]
    public function decideRemoteWorkRequest(string $facilityId, string $requestId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $this->assertCanAccessDecisionEndpoint($actor, $parsedFacilityId, $facility?->carrierId);

        $this->assertValidCsrfToken('remote_work_decide_'.$requestId, $request->request->getString('_token'));

        $decision = trim($request->request->getString('decision'));
        $reason = $request->request->getString('decision_reason');

        try {
            $this->decideRemoteWorkHandler->handle(new DecideRemoteWorkRequestCommand(
                facilityId: $parsedFacilityId,
                requestId: $requestId,
                decision: $decision,
                decisionReason: $reason !== '' ? $reason : null,
                actor: $actor,
            ));

            if ($decision === DecideRemoteWorkRequestCommand::DECISION_APPROVE) {
                $this->addFlash('success', 'Homeoffice / Telearbeit wurde fuer den Mitarbeitenden per 1-Klick freigeschaltet.');
            } else {
                $this->addFlash('success', 'Homeoffice-Antrag wurde abgelehnt.');
            }
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_APPROVALS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/direct-record', name: 'app_absence_requests_direct_record', methods: ['POST'])]
    public function recordDirectAbsence(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestManage->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('absence_direct_record_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $rawStaffId = trim($request->request->getString('staff_id'));
        $rawType = trim($request->request->getString('type'));
        $customCode = null;
        if (str_starts_with($rawType, 'custom:')) {
            $type = AbsenceRequestType::CustomCode;
            $parsedCustom = trim(substr($rawType, 7));
            $customCode = $parsedCustom !== '' ? $parsedCustom : null;
        } else {
            $type = AbsenceRequestType::tryFrom($rawType);
            if ($type === AbsenceRequestType::CustomCode) {
                $parsedCustom = trim($request->request->getString('custom_code'));
                $customCode = $parsedCustom !== '' ? $parsedCustom : null;
            }
        }

        if ($rawStaffId === '' || $type === null) {
            $this->addFlash('error', 'Bitte Mitarbeiter/in und Abwesenheitsart auswaehlen.');

            return $this->redirectToRoute('app_absence_requests_hub', [
                'facilityId' => $parsedFacilityId->toString(),
                'tab' => LoadAbsenceRequestsHubQuery::TAB_APPROVALS,
            ]);
        }

        $staffId = $this->parseStaffId($rawStaffId);
        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $created = $this->recordDirectAbsenceHandler->handle(new RecordDirectAbsenceCommand(
                facilityId: $parsedFacilityId,
                staffId: $staffId,
                type: $type,
                startDateIso: $request->request->getString('start_date'),
                endDateIso: $request->request->getString('end_date'),
                startTime: $request->request->getString('start_time') !== '' ? $request->request->getString('start_time') : null,
                endTime: $request->request->getString('end_time') !== '' ? $request->request->getString('end_time') : null,
                note: $request->request->getString('note') !== '' ? $request->request->getString('note') : null,
                confirmQuotaOverride: $request->request->getBoolean('confirm_quota_override', false),
                actor: $actor,
                customCode: $customCode,
            ));

            if ($created->getEmployeeConfirmationStatus() === AbsenceEmployeeConfirmationStatus::Pending) {
                $this->addFlash('success', sprintf(
                    'Abwesenheit (%s) wurde direkt im Dienstplan eingetragen. Die betroffene Person wurde zur Vier-Augen-Bestaetigung benachrichtigt.',
                    $created->getEffectiveLabel(),
                ));
            } else {
                $this->addFlash('success', sprintf(
                    'Abwesenheit (%s) wurde direkt und verbindlich im Dienstplan eingetragen.',
                    $created->getEffectiveLabel(),
                ));
            }
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_APPROVALS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/{requestId}/confirm-response', name: 'app_absence_requests_confirm_response', methods: ['POST'])]
    public function respondToDirectAbsence(string $facilityId, string $requestId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyAccessUnlessGranted(
            Permission::AbsenceRequestSubmitOwn->value,
            FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId),
        );

        $this->assertValidCsrfToken('absence_confirm_response_'.$requestId, $request->request->getString('_token'));

        $decision = trim($request->request->getString('decision'));
        $rawNote = trim($request->request->getString('note'));
        $actor = $this->actorProvider->requireCurrentActor();

        try {
            $this->respondToAbsenceEntryHandler->handle(new RespondToAbsenceEntryCommand(
                facilityId: $parsedFacilityId,
                requestId: $requestId,
                decision: $decision,
                note: $rawNote !== '' ? $rawNote : null,
                actor: $actor,
            ));

            if ($decision === RespondToAbsenceEntryCommand::DECISION_CONFIRM) {
                $this->addFlash('success', 'Die direkt eingetragene Abwesenheit wurde bestaetigt.');
            } else {
                $this->addFlash('success', 'Ihre Rueckfrage wurde gespeichert und an die Leitung uebermittelt.');
            }
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_absence_requests_hub', [
            'facilityId' => $parsedFacilityId->toString(),
            'tab' => LoadAbsenceRequestsHubQuery::TAB_REQUESTS,
        ]);
    }

    #[Route('/facilities/{facilityId}/requests/calendar/day', name: 'app_absence_requests_calendar_day', methods: ['GET'])]
    public function annualCalendarDay(string $facilityId, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();

        $dateIso = trim($request->query->getString('date'));
        $areaId = trim($request->query->getString('areaId'));

        try {
            $payload = $this->annualCalendarHandler->loadDayPayload(
                facilityId: $parsedFacilityId,
                actor: $actor,
                dateIso: $dateIso,
                requestedAreaId: $areaId !== '' ? $areaId : null,
            );
        } catch (AbsenceRequestsAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (AbsenceRequestsValidationException $exception) {
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }

        if (isset($payload['entries']) && is_array($payload['entries'])) {
            foreach ($payload['entries'] as &$entry) {
                if (
                    is_array($entry)
                    && ($entry['isPending'] ?? false) === true
                    && ($entry['canDecide'] ?? false) === true
                    && is_string($entry['requestId'] ?? null)
                    && $entry['requestId'] !== ''
                ) {
                    $entry['csrfToken'] = $this->csrfTokenManager
                        ->getToken('absence_request_decide_'.$entry['requestId'])
                        ->getValue();
                } elseif (is_array($entry)) {
                    $entry['csrfToken'] = null;
                }
            }
            unset($entry);
        }

        $response = new JsonResponse($payload);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    private function assertCanAccessDecisionEndpoint(
        AuthenticatedActorInterface $actor,
        FacilityId $facilityId,
        ?CarrierId $carrierId,
    ): void {
        if ($this->isGranted(Permission::AbsenceRequestManage->value, FacilityAccessSubject::forFacility($facilityId, $carrierId))) {
            return;
        }

        if ($this->leadApprovalPolicy?->canActorApproveFacilityLeadRequest($actor, $facilityId) === true) {
            return;
        }

        throw $this->createAccessDeniedException('Keine Berechtigung zum Entscheiden ueber Antraege.');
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

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
