<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Controller;

use App\Contracts\AbsenceRequests\TimeCorrectionOverviewProviderInterface;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\TimeTracking\TimeTrackingDayPreviewProviderInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Infrastructure\Security\PersonalHomeFacilityGuard;
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeDatabaseRequiredException;
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeNotFoundException;
use App\ShiftPlanning\Application\ChangeProposal\ShiftChangeProposalService;
use App\ShiftPlanning\Application\ChangeProposal\SubmitShiftChangeProposalCommand;
use App\ShiftPlanning\Application\ScheduleAccessDeniedException;
use App\ShiftPlanning\Application\ScheduleFacilityNotFoundException;
use App\ShiftPlanning\Application\ScheduleInputValidationException;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalStatus;
use App\ShiftPlanning\Domain\ChangeProposal\ShiftChangeProposalType;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class ShiftChangeController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly ShiftChangeProposalService $proposalService,
        private readonly TimeCorrectionOverviewProviderInterface $timeCorrectionOverviewProvider,
        private readonly TimeTrackingDayPreviewProviderInterface $dayPreviewProvider,
        private readonly PersonalHomeFacilityGuard $personalHomeFacilityGuard = new PersonalHomeFacilityGuard(),
    ) {
    }

    #[Route('/facilities/{facilityId}/schedule/changes', name: 'app_schedule_changes', methods: ['GET'])]
    public function index(string $facilityId, Request $request): Response
    {
        [$parsedFacilityId, $actor, $personalHomeOnly] = $this->resolveFacilityAndRequireAccess($facilityId, allowPersonalHomeOnly: true);
        $rawDate = trim($request->query->getString('date'));

        try {
            $hub = $this->proposalService->loadHub(
                facilityId: $parsedFacilityId,
                actor: $actor,
                selectedDateIso: $rawDate !== '' ? $rawDate : null,
                personalHomeOnly: $personalHomeOnly,
            );
        } catch (ScheduleFacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        }

        $timeCorrectionOverview = $this->timeCorrectionOverviewProvider->loadForActor($parsedFacilityId, $actor);
        $prefillDate = $this->resolveValidIsoDate($rawDate) ?? $hub->defaultDateIso;
        $initialDayPreview = null;
        $linkedStaffId = $actor->getLinkedStaffId();

        if ($timeCorrectionOverview->timeTrackingEnabled && $timeCorrectionOverview->canSubmitOwn && $linkedStaffId !== null) {
            $initialDayPreview = $this->dayPreviewProvider->getOwnDayPreview(
                facilityId: $parsedFacilityId,
                staffId: $linkedStaffId,
                dateIso: $prefillDate,
            );
        }

        return $this->render('schedule/changes.html.twig', [
            'hub' => $hub,
            'timeCorrectionOverview' => $timeCorrectionOverview,
            'prefillDate' => $prefillDate,
            'initialDayPreview' => $initialDayPreview,
        ]);
    }

    #[Route('/facilities/{facilityId}/schedule/changes/time-correction/day-preview', name: 'app_schedule_changes_time_correction_day_preview', methods: ['GET'])]
    public function timeCorrectionDayPreview(string $facilityId, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility->carrierId);
        $actor = $this->actorProvider->requireCurrentActor();
        if (
            !$this->isGranted(Permission::ScheduleViewPublic->value, $subject)
            && !$this->personalHomeFacilityGuard->isPersonalHomeFacility($actor, $parsedFacilityId, $facility->carrierId)
        ) {
            throw $this->createAccessDeniedException('Kein Zugriff auf diese Einrichtung.');
        }
        $this->denyAccessUnlessGranted(Permission::AbsenceRequestSubmitOwn->value, $subject);

        if (!$facility->timeTrackingEnabled) {
            throw $this->createAccessDeniedException('Die Live-Stempeluhr ist fuer diese Einrichtung derzeit nicht aktiviert.');
        }

        $linkedStaffId = $actor->getLinkedStaffId();
        if ($linkedStaffId === null) {
            throw $this->createAccessDeniedException('Ihrem Benutzerkonto ist kein Mitarbeiterdatensatz zugeordnet.');
        }

        $dateIso = $this->resolveValidIsoDate(trim($request->query->getString('date')));
        if ($dateIso === null) {
            return new JsonResponse(
                ['error' => 'Ungueltiges Datum (erwartet JJJJ-MM-TT).'],
                Response::HTTP_BAD_REQUEST,
                ['Cache-Control' => 'no-store, private'],
            );
        }

        $preview = $this->dayPreviewProvider->getOwnDayPreview(
            facilityId: $parsedFacilityId,
            staffId: $linkedStaffId,
            dateIso: $dateIso,
        );

        return new JsonResponse(
            $preview->toArray(),
            Response::HTTP_OK,
            ['Cache-Control' => 'no-store, private'],
        );
    }

    #[Route('/facilities/{facilityId}/schedule/changes/submit', name: 'app_schedule_changes_submit', methods: ['POST'])]
    public function submit(string $facilityId, Request $request): Response
    {
        [$parsedFacilityId, $actor, $personalHomeOnly] = $this->resolveFacilityAndRequireAccess($facilityId, allowPersonalHomeOnly: true);
        $this->assertValidCsrfToken('shift_change_submit_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $rawType = trim($request->request->getString('type'));
        $type = ShiftChangeProposalType::tryFrom($rawType);
        $workDateIso = trim($request->request->getString('work_date'));

        if ($type === null) {
            $this->addFlash('error', 'Ungueltiger Vorschlagstyp.');

            return $this->redirectToRoute('app_schedule_changes', ['facilityId' => $parsedFacilityId->toString()]);
        }

        try {
            $rawInitiatorId = trim($request->request->getString('initiator_staff_id'));
            $rawPartnerId = trim($request->request->getString('partner_staff_id'));

            $rawPartnerWorkDate = trim($request->request->getString('partner_work_date'));
            $proposal = $this->proposalService->submitProposal(new SubmitShiftChangeProposalCommand(
                facilityId: $parsedFacilityId,
                actor: $actor,
                type: $type,
                workDateIso: $workDateIso,
                initiatorStaffId: $rawInitiatorId !== '' ? $this->parseStaffId($rawInitiatorId) : null,
                partnerStaffId: $rawPartnerId !== '' ? $this->parseStaffId($rawPartnerId) : null,
                initiatorBlock1Start: $request->request->getString('initiator_block1_start'),
                initiatorBlock1End: $request->request->getString('initiator_block1_end'),
                initiatorBlock2Start: $request->request->getString('initiator_block2_start') ?: null,
                initiatorBlock2End: $request->request->getString('initiator_block2_end') ?: null,
                partnerBlock1Start: $request->request->getString('partner_block1_start') ?: null,
                partnerBlock1End: $request->request->getString('partner_block1_end') ?: null,
                partnerBlock2Start: $request->request->getString('partner_block2_start') ?: null,
                partnerBlock2End: $request->request->getString('partner_block2_end') ?: null,
                reason: $request->request->getString('reason') ?: null,
                applyImmediately: $request->request->getBoolean('apply_immediately', false),
                partnerWorkDateIso: $rawPartnerWorkDate !== '' ? $rawPartnerWorkDate : null,
                proposedInitiatorStartTime: $request->request->getString('proposed_initiator_start_time') ?: null,
                proposedInitiatorEndTime: $request->request->getString('proposed_initiator_end_time') ?: null,
                proposedPartnerStartTime: $request->request->getString('proposed_partner_start_time') ?: null,
                proposedPartnerEndTime: $request->request->getString('proposed_partner_end_time') ?: null,
                adjustTimesEnabled: $request->request->getBoolean('adjust_times_enabled', false),
                personalHomeOnly: $personalHomeOnly,
            ));

            if ($proposal->getStatus() === ShiftChangeProposalStatus::Approved) {
                $this->addFlash('success', sprintf('%s fuer %s wurde direkt bestaetigt und im Dienstplan uebernommen.', $proposal->getType()->label(), $proposal->getWorkDate()->format('d.m.Y')));
            } elseif ($proposal->getStatus() === ShiftChangeProposalStatus::PendingPartner) {
                $this->addFlash('success', sprintf('Diensttausch fuer %s wurde vorgeschlagen und wartet auf Zustimmung des Tauschpartners oder der Planung/Leitung.', $proposal->getWorkDate()->format('d.m.Y')));
            } else {
                $this->addFlash('success', sprintf('%s fuer %s wurde eingereicht und wartet auf Bestaetigung durch Dienstplaner/Leitung.', $proposal->getType()->label(), $proposal->getWorkDate()->format('d.m.Y')));
            }

            if ($proposal->getCoverageWarningSummary() !== null) {
                $this->addFlash('warning', $proposal->getCoverageWarningSummary());
            }
        } catch (ScheduleAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (ScheduleFacilityNotFoundException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        } catch (ScheduleInputValidationException|ShiftChangeDatabaseRequiredException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        $returnUrl = trim($request->request->getString('return_url'));
        $allowedPrefix = sprintf('/facilities/%s/schedule', $parsedFacilityId->toString());
        if ($returnUrl !== '' && str_starts_with($returnUrl, $allowedPrefix) && !str_contains($returnUrl, "\n") && !str_contains($returnUrl, "\r")) {
            return $this->redirect($returnUrl);
        }

        return $this->redirectToRoute('app_schedule_changes', [
            'facilityId' => $parsedFacilityId->toString(),
            'date' => $workDateIso !== '' ? $workDateIso : null,
        ]);
    }

    #[Route('/facilities/{facilityId}/schedule/changes/{proposalId}/accept-partner', name: 'app_schedule_changes_accept_partner', methods: ['POST'])]
    public function acceptPartner(string $facilityId, string $proposalId, Request $request): Response
    {
        [$parsedFacilityId, $actor] = $this->resolveFacilityAndRequireAccess($facilityId, allowPersonalHomeOnly: true);
        $this->assertValidCsrfToken('shift_change_accept_partner_'.$proposalId, $request->request->getString('_token'));

        try {
            $proposal = $this->proposalService->acceptAsPartner($parsedFacilityId, $proposalId, $actor);
            if ($proposal->getStatus() === ShiftChangeProposalStatus::PendingApproval) {
                $this->addFlash('success', sprintf(
                    'Ihre Zustimmung zum Diensttausch fuer %s wurde gespeichert. Der Vorschlag wartet nun auf Leitungs-Freigabe.',
                    $proposal->getWorkDate()->format('d.m.Y'),
                ));
            } else {
                $this->addFlash('success', sprintf(
                    'Diensttausch fuer %s wurde von beiden Mitarbeitenden bestaetigt und direkt in den Dienstplan uebernommen.',
                    $proposal->getWorkDate()->format('d.m.Y'),
                ));
            }
            if ($proposal->getCoverageWarningSummary() !== null) {
                $this->addFlash('warning', $proposal->getCoverageWarningSummary());
            }
        } catch (ScheduleAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (ScheduleFacilityNotFoundException|ShiftChangeNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (ScheduleInputValidationException|ShiftChangeDatabaseRequiredException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_schedule_changes', ['facilityId' => $parsedFacilityId->toString()]);
    }

    #[Route('/facilities/{facilityId}/schedule/changes/{proposalId}/approve', name: 'app_schedule_changes_approve', methods: ['POST'])]
    public function approve(string $facilityId, string $proposalId, Request $request): Response
    {
        [$parsedFacilityId, $actor] = $this->resolveFacilityAndRequireAccess($facilityId);
        $this->assertValidCsrfToken('shift_change_approve_'.$proposalId, $request->request->getString('_token'));

        try {
            $proposal = $this->proposalService->approveAsPlanner(
                facilityId: $parsedFacilityId,
                proposalId: $proposalId,
                actor: $actor,
                decisionReason: $request->request->getString('decision_reason') ?: null,
            );
            $this->addFlash('success', sprintf(
                '%s fuer %s wurde bestaetigt und direkt in den Dienstplan uebernommen.',
                $proposal->getType()->label(),
                $proposal->getWorkDate()->format('d.m.Y'),
            ));
            if ($proposal->getCoverageWarningSummary() !== null) {
                $this->addFlash('warning', $proposal->getCoverageWarningSummary());
            }
        } catch (ScheduleAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (ScheduleFacilityNotFoundException|ShiftChangeNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (ScheduleInputValidationException|ShiftChangeDatabaseRequiredException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_schedule_changes', ['facilityId' => $parsedFacilityId->toString()]);
    }

    #[Route('/facilities/{facilityId}/schedule/changes/{proposalId}/reject', name: 'app_schedule_changes_reject', methods: ['POST'])]
    public function reject(string $facilityId, string $proposalId, Request $request): Response
    {
        [$parsedFacilityId, $actor, $personalHomeOnly] = $this->resolveFacilityAndRequireAccess($facilityId, allowPersonalHomeOnly: true);
        $this->assertValidCsrfToken('shift_change_reject_'.$proposalId, $request->request->getString('_token'));

        try {
            $proposal = $this->proposalService->rejectProposal(
                facilityId: $parsedFacilityId,
                proposalId: $proposalId,
                actor: $actor,
                decisionReason: $request->request->getString('decision_reason') ?: null,
                personalHomeOnly: $personalHomeOnly,
            );
            $this->addFlash('success', sprintf('%s fuer %s wurde abgelehnt.', $proposal->getType()->label(), $proposal->getWorkDate()->format('d.m.Y')));
        } catch (ScheduleAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (ScheduleFacilityNotFoundException|ShiftChangeNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (ScheduleInputValidationException|ShiftChangeDatabaseRequiredException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_schedule_changes', ['facilityId' => $parsedFacilityId->toString()]);
    }

    #[Route('/facilities/{facilityId}/schedule/changes/{proposalId}/cancel', name: 'app_schedule_changes_cancel', methods: ['POST'])]
    public function cancel(string $facilityId, string $proposalId, Request $request): Response
    {
        [$parsedFacilityId, $actor] = $this->resolveFacilityAndRequireAccess($facilityId, allowPersonalHomeOnly: true);
        $this->assertValidCsrfToken('shift_change_cancel_'.$proposalId, $request->request->getString('_token'));

        try {
            $proposal = $this->proposalService->cancelProposal($parsedFacilityId, $proposalId, $actor);
            $this->addFlash('success', sprintf('%s fuer %s wurde zurueckgezogen.', $proposal->getType()->label(), $proposal->getWorkDate()->format('d.m.Y')));
        } catch (ScheduleAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (ScheduleFacilityNotFoundException|ShiftChangeNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (ScheduleInputValidationException|ShiftChangeDatabaseRequiredException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_schedule_changes', ['facilityId' => $parsedFacilityId->toString()]);
    }

    /**
     * @return array{0: FacilityId, 1: AuthenticatedActorInterface, 2: bool}
     */
    private function resolveFacilityAndRequireAccess(string $rawFacilityId, bool $allowPersonalHomeOnly = false): array
    {
        $facilityId = $this->parseFacilityId($rawFacilityId);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId);
        $actor = $this->actorProvider->requireCurrentActor();

        if ($this->isGranted(Permission::ScheduleViewPublic->value, $subject)) {
            return [$facilityId, $actor, false];
        }

        if ($allowPersonalHomeOnly && $this->personalHomeFacilityGuard->isPersonalHomeFacility($actor, $facilityId, $facility?->carrierId)) {
            return [$facilityId, $actor, true];
        }

        throw $this->createAccessDeniedException('Kein Zugriff auf diese Einrichtung.');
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
            throw new ScheduleInputValidationException('Ungueltige Mitarbeiter-ID.', previous: $e);
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }

    private function resolveValidIsoDate(string $rawDate): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) !== 1) {
            return null;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $rawDate, new \DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $rawDate) {
            return null;
        }

        return $rawDate;
    }
}
