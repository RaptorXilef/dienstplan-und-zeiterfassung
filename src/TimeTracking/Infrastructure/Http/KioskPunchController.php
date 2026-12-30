<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Identity\KioskSessionKeys;
use App\Contracts\Identity\UserAvatarLookupInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\WorkLocation;
use App\TimeTracking\Application\ClockAction\ClockActionCommand;
use App\TimeTracking\Application\ClockAction\ClockActionHandler;
use App\TimeTracking\Application\Dashboard\LoadEmployeeClockDashboardHandler;
use App\TimeTracking\Application\Dashboard\LoadEmployeeClockDashboardQuery;
use App\TimeTracking\Application\SameDayAdjustment\AdjustSameDayBillingCommand;
use App\TimeTracking\Application\SameDayAdjustment\AdjustSameDayBillingHandler;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingDisabledException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\BillingTimeChoice;
use App\TimeTracking\Domain\InvalidPunchTransitionException;
use App\TimeTracking\Domain\PunchAction;
use App\TimeTracking\Domain\SameDayBillingAdjustmentValidationException;
use App\TimeTracking\Domain\TrackedWorkTimeCalculator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class KioskPunchController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly UserAvatarLookupInterface $avatarLookup,
        private readonly LoadEmployeeClockDashboardHandler $dashboardHandler,
        private readonly ClockActionHandler $clockActionHandler,
        private readonly AdjustSameDayBillingHandler $sameDayAdjustmentHandler,
        private readonly TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
    ) {
    }

    #[Route('/kiosk/{facilityId}/punch', name: 'app_kiosk_punch', methods: ['GET'])]
    public function show(string $facilityId, Request $request): Response
    {
        $facility = $this->requireEnabledFacility($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();

        if (!$this->accessPolicy->canClockOwn($actor, $facility)) {
            throw $this->createAccessDeniedException('Keine Berechtigung zum eigenen Stempeln.');
        }

        try {
            $dashboard = $this->dashboardHandler->handle(new LoadEmployeeClockDashboardQuery(
                facilityId: $facility->id,
                actor: $actor,
                isKioskRequest: true,
            ));
        } catch (TimeTrackingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (TimeTrackingNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        $isPunchOnlySession = $request->hasSession()
            && $request->getSession()->get(KioskSessionKeys::PUNCH_ONLY_FACILITY_ID) === $facility->id->toString();

        return $this->render('time_tracking/kiosk_punch.html.twig', [
            'facility' => $facility,
            'dashboard' => $dashboard,
            'actor' => $actor,
            'hasAvatar' => $this->avatarLookup->hasAvatar($actor->getActorUserId()),
            'initials' => $this->buildInitials($actor->getDisplayName()),
            'isPunchOnlySession' => $isPunchOnlySession,
            'punchCsrfTokenId' => 'kiosk_punch_'.$facility->id->toString(),
            'logoutCsrfTokenId' => 'kiosk_logout_'.$facility->id->toString(),
        ]);
    }

    #[Route('/kiosk/{facilityId}/punch', name: 'app_kiosk_punch_action', methods: ['POST'])]
    public function punch(string $facilityId, Request $request): Response
    {
        $facility = $this->requireEnabledFacility($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();

        if (!$this->accessPolicy->canClockOwn($actor, $facility)) {
            throw $this->createAccessDeniedException('Keine Berechtigung zum eigenen Stempeln.');
        }

        $this->assertValidCsrfToken('kiosk_punch_'.$facility->id->toString(), $request->request->getString('_token'));

        $rawAction = trim($request->request->getString('action'));
        if ($rawAction === AdjustSameDayBillingHandler::ACTION_NAME) {
            $rawStartTime = trim($request->request->getString('new_billing_start'));
            $rawEndTime = trim($request->request->getString('new_billing_end'));
            $rawReasonPreset = trim($request->request->getString('adjustment_reason_preset'));
            $rawReasonNote = trim($request->request->getString('adjustment_reason_note'));
            $truthfulnessConfirmed = $request->request->getBoolean('truthfulness_confirmed', false);
            $segmentWorkLocations = [];
            foreach ($request->request->all('segment_work_locations') as $idx => $val) {
                if ((is_int($idx) || ctype_digit($idx)) && is_string($val)) {
                    $loc = WorkLocation::tryFrom(trim($val));
                    if ($loc !== null) {
                        $segmentWorkLocations[(int) $idx] = $loc;
                    }
                }
            }

            try {
                $record = $this->sameDayAdjustmentHandler->handle(new AdjustSameDayBillingCommand(
                    facilityId: $facility->id,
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
            } catch (TimeTrackingDisabledException|SameDayBillingAdjustmentValidationException|\InvalidArgumentException $exception) {
                $this->addFlash('error', $exception->getMessage());
            }

            return $this->redirectToRoute('app_kiosk_punch', ['facilityId' => $facility->id->toString()]);
        }

        $action = PunchAction::tryFrom($rawAction);
        if ($action === null) {
            $this->addFlash('error', 'Ungueltige Stempelaktion.');

            return $this->redirectToRoute('app_kiosk_punch', ['facilityId' => $facility->id->toString()]);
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
                facilityId: $facility->id,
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
                isKioskRequest: true,
                targetRecordId: $targetRecordId,
            ));

            $this->addFlash('success', sprintf('%s wurde erfolgreich erfasst.', $action->label()));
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
                    facilityId: $facility->id,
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

        return $this->redirectToRoute('app_kiosk_punch', ['facilityId' => $facility->id->toString()]);
    }

    private function requireEnabledFacility(string $facilityId): FacilitySummary
    {
        try {
            $parsedId = FacilityId::fromString($facilityId);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.', previous: $e);
        }

        $facility = $this->facilityDirectory->findSummaryById($parsedId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if (!$facility->timeTrackingEnabled) {
            throw $this->createAccessDeniedException('Der Kiosk-Modus ist fuer diese Einrichtung derzeit nicht aktiviert.');
        }

        return $facility;
    }

    private function buildInitials(string $displayName): string
    {
        $parts = preg_split('/\s+/u', trim($displayName)) ?: [];
        $parts = array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));

        if ($parts === []) {
            return '?';
        }

        if (count($parts) === 1) {
            return mb_strtoupper(mb_substr($parts[0], 0, 2));
        }

        return mb_strtoupper(mb_substr($parts[0], 0, 1).mb_substr($parts[count($parts) - 1], 0, 1));
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
