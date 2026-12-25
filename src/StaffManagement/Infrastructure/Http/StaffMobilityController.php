<?php

declare(strict_types=1);

namespace App\StaffManagement\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Identity\StaffUserTransferPortInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\StaffSecondmentRepositoryInterface;
use App\Contracts\Workspace\StaffTransferRepositoryInterface;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\StaffManagement\Application\Mobility\CancelStaffSecondmentCommand;
use App\StaffManagement\Application\Mobility\CancelStaffSecondmentHandler;
use App\StaffManagement\Application\Mobility\CreateStaffSecondmentCommand;
use App\StaffManagement\Application\Mobility\CreateStaffSecondmentHandler;
use App\StaffManagement\Application\Mobility\StaffMobilityAccessDeniedException;
use App\StaffManagement\Application\Mobility\StaffMobilityPolicy;
use App\StaffManagement\Application\Mobility\TransferStaffMemberCommand;
use App\StaffManagement\Application\Mobility\TransferStaffMemberHandler;
use App\StaffManagement\Application\StaffMemberNotFoundException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class StaffMobilityController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private readonly StaffTransferRepositoryInterface $transferRepository,
        private readonly StaffSecondmentRepositoryInterface $secondmentRepository,
        private readonly StaffUserTransferPortInterface $userTransferPort,
        private readonly StaffMobilityPolicy $mobilityPolicy,
        private readonly TransferStaffMemberHandler $transferHandler,
        private readonly CreateStaffSecondmentHandler $createSecondmentHandler,
        private readonly CancelStaffSecondmentHandler $cancelSecondmentHandler,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route('/facilities/{id}/staff/{staffId}/mobility', name: 'app_staff_mobility_index', methods: ['GET'])]
    public function index(string $id, string $staffId): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $parsedStaffId = $this->parseStaffId($staffId);
        $actor = $this->actorProvider->requireCurrentActor();

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        try {
            $this->mobilityPolicy->assertCanManageFacility($actor, $facility);
        } catch (StaffMobilityAccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        }

        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        if ($snapshot === null) {
            throw new NotFoundHttpException('Planungsstand fuer dieses Planungsjahr wurde nicht gefunden.');
        }

        $staff = $this->findStaffInList($snapshot->staffMembers, $parsedStaffId);
        if ($staff === null) {
            throw new NotFoundHttpException('Mitarbeiter wurde nicht gefunden.');
        }

        $carrierId = $facility->carrierId;
        $carrierFacilities = $carrierId !== null
            ? $this->facilityDirectory->findSummariesByCarrierId($carrierId)
            : [];
        $eligibleTargets = $this->mobilityPolicy->eligibleTargetFacilitiesFor($actor, $facility, $carrierFacilities);

        /** @var array<string, string> $facilityNamesById */
        $facilityNamesById = [];
        foreach ($carrierFacilities as $carrierFacility) {
            $facilityNamesById[$carrierFacility->id->toString()] = $carrierFacility->name;
        }

        /** @var array<string, list<array{id: string, name: string}>> $areasByTargetFacilityId */
        $areasByTargetFacilityId = [];
        /** @var array<string, string> $areaNamesById */
        $areaNamesById = [];
        foreach ($eligibleTargets as $target) {
            $areasByTargetFacilityId[$target->id->toString()] = [];
            foreach ($this->facilityDirectory->findAreasByFacilityId($target->id) as $area) {
                $areasByTargetFacilityId[$target->id->toString()][] = [
                    'id' => $area->id->toString(),
                    'name' => $area->name,
                ];
                $areaNamesById[$area->id->toString()] = $area->name;
            }
        }

        $linkedUser = $this->userTransferPort->findLinkedUserSummaryByStaff($facility->id, $staff->id);
        $existingTransfer = $this->transferRepository->findByStaffId($staff->id);
        $allFacilitySecondments = $this->secondmentRepository->listForFacility($facility->id);
        $staffSecondments = [];
        $todayIso = $this->clock->today()->format('Y-m-d');

        foreach ($allFacilitySecondments as $sec) {
            if ($sec->staffId !== $staff->id->toString() || $sec->sourceFacilityId !== $facility->id->toString()) {
                continue;
            }

            $status = 'ended';
            $statusLabel = 'Beendet';
            if (!$sec->isActive()) {
                $status = 'cancelled';
                $statusLabel = 'Storniert';
            } elseif ($sec->endDate >= $todayIso && $sec->startDate <= $todayIso) {
                $status = 'active';
                $statusLabel = 'Aktiv';
            } elseif ($sec->startDate > $todayIso) {
                $status = 'upcoming';
                $statusLabel = 'Geplant';
            }

            $staffSecondments[] = [
                'record' => $sec,
                'targetFacilityName' => $facilityNamesById[$sec->targetFacilityId] ?? $sec->targetFacilityId,
                'targetAreaName' => $sec->targetAreaId !== null ? ($areaNamesById[$sec->targetAreaId] ?? null) : null,
                'status' => $status,
                'statusLabel' => $statusLabel,
                'canShorten' => $sec->isActive() && $sec->startDate < $sec->endDate && $sec->endDate > $todayIso,
            ];
        }

        return $this->render('staff/mobility.html.twig', [
            'facility' => $facility,
            'staff' => $staff,
            'linkedUser' => $linkedUser,
            'eligibleTargets' => $eligibleTargets,
            'areasByTargetFacilityId' => $areasByTargetFacilityId,
            'existingTransfer' => $existingTransfer,
            'facilityNamesById' => $facilityNamesById,
            'staffSecondments' => $staffSecondments,
            'todayIso' => $todayIso,
        ]);
    }

    #[Route('/facilities/{id}/staff/{staffId}/transfer', name: 'app_staff_transfer', methods: ['POST'])]
    public function transfer(string $id, string $staffId, Request $request): Response
    {
        $sourceFacilityId = $this->parseFacilityId($id);
        $parsedStaffId = $this->parseStaffId($staffId);
        $actor = $this->actorProvider->requireCurrentActor();

        $sourceFacility = $this->facilityDirectory->findSummaryById($sourceFacilityId);
        if ($sourceFacility === null) {
            throw new NotFoundHttpException('Quell-Einrichtung wurde nicht gefunden.');
        }

        try {
            $this->mobilityPolicy->assertCanManageFacility($actor, $sourceFacility);
        } catch (StaffMobilityAccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        }

        $this->assertValidCsrfToken('staff_transfer_'.$parsedStaffId->toString(), $request->request->getString('_token'));

        $rawTargetFacilityId = trim($request->request->getString('target_facility_id'));
        if ($rawTargetFacilityId === '') {
            $this->addFlash('error', 'Bitte waehlen Sie eine Ziel-Einrichtung aus.');

            return $this->redirectToRoute('app_staff_mobility_index', [
                'id' => $sourceFacilityId->toString(),
                'staffId' => $parsedStaffId->toString(),
            ]);
        }

        $targetFacilityId = $this->parseFacilityId($rawTargetFacilityId);
        $rawTargetAreaId = trim($request->request->getString('target_area_id'));
        $targetAreaId = $rawTargetAreaId !== '' ? $this->parseAreaId($rawTargetAreaId) : null;
        $effectiveDate = trim($request->request->getString('effective_date'));
        $carryoverLeaveDays = $this->parseFloatField($request->request->getString('carryover_leave_days', '0'), 0.0);
        $overtimeCarryoverMinutes = $this->parseIntField($request->request->getString('overtime_carryover_minutes', '0'), 0);
        $azvDays = $this->parseFloatField($request->request->getString('azv_days', '0'), 0.0);
        $regenerationDays = $this->parseFloatField($request->request->getString('regeneration_days', '0'), 0.0);
        $note = trim($request->request->getString('note'));

        try {
            $result = $this->transferHandler->handle(new TransferStaffMemberCommand(
                actor: $actor,
                sourceFacilityId: $sourceFacilityId,
                sourceStaffId: $parsedStaffId,
                targetFacilityId: $targetFacilityId,
                targetAreaId: $targetAreaId,
                effectiveDateIso: $effectiveDate,
                carryoverLeaveDays: $carryoverLeaveDays,
                overtimeCarryoverMinutes: $overtimeCarryoverMinutes,
                azvDays: $azvDays,
                regenerationDays: $regenerationDays,
                note: $note !== '' ? $note : null,
            ));

            $accountHint = '';
            if ($result->userRelinkedImmediately) {
                $accountHint = ' Das verknuepfte Benutzerkonto wurde nahtlos umgestellt.';
            } elseif ($result->userRelinkDeferred) {
                $accountHint = ' Das verknuepfte Benutzerkonto wechselt automatisch am Stichtag.';
            }

            $this->addFlash(
                'success',
                sprintf(
                    'Dauerhafte Versetzung von "%s" zum %s wurde durchgefuehrt.%s',
                    $result->successorStaff->displayName,
                    $result->transfer->effectiveDateGerman(),
                    $accountHint,
                ),
            );

            return $this->redirectToRoute('app_staff_index', ['id' => $targetFacilityId->toString()]);
        } catch (StaffMobilityAccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (StaffMemberNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (WorkspaceNotLoadedException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_staff_mobility_index', [
                'id' => $sourceFacilityId->toString(),
                'staffId' => $parsedStaffId->toString(),
            ]);
        }
    }

    #[Route('/facilities/{id}/staff/{staffId}/secondments', name: 'app_staff_secondment_create', methods: ['POST'])]
    public function createSecondment(string $id, string $staffId, Request $request): Response
    {
        $sourceFacilityId = $this->parseFacilityId($id);
        $parsedStaffId = $this->parseStaffId($staffId);
        $actor = $this->actorProvider->requireCurrentActor();

        $sourceFacility = $this->facilityDirectory->findSummaryById($sourceFacilityId);
        if ($sourceFacility === null) {
            throw new NotFoundHttpException('Quell-Einrichtung wurde nicht gefunden.');
        }

        try {
            $this->mobilityPolicy->assertCanManageFacility($actor, $sourceFacility);
        } catch (StaffMobilityAccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        }

        $this->assertValidCsrfToken('staff_secondment_create_'.$parsedStaffId->toString(), $request->request->getString('_token'));

        $rawTargetFacilityId = trim($request->request->getString('target_facility_id'));
        if ($rawTargetFacilityId === '') {
            $this->addFlash('error', 'Bitte waehlen Sie eine Ziel-Einrichtung aus.');

            return $this->redirectToRoute('app_staff_mobility_index', [
                'id' => $sourceFacilityId->toString(),
                'staffId' => $parsedStaffId->toString(),
            ]);
        }

        $targetFacilityId = $this->parseFacilityId($rawTargetFacilityId);
        $rawTargetAreaId = trim($request->request->getString('target_area_id'));
        $targetAreaId = $rawTargetAreaId !== '' ? $this->parseAreaId($rawTargetAreaId) : null;
        $startDate = trim($request->request->getString('start_date'));
        $endDate = trim($request->request->getString('end_date'));
        $note = trim($request->request->getString('note'));

        try {
            $record = $this->createSecondmentHandler->handle(new CreateStaffSecondmentCommand(
                actor: $actor,
                sourceFacilityId: $sourceFacilityId,
                staffId: $parsedStaffId,
                targetFacilityId: $targetFacilityId,
                targetAreaId: $targetAreaId,
                startDateIso: $startDate,
                endDateIso: $endDate,
                note: $note !== '' ? $note : null,
            ));

            $this->addFlash(
                'success',
                sprintf(
                    'Befristete Abordnung (%s - %s) wurde angelegt. Doppelbuchungen im Wochenplan sind automatisch gesperrt.',
                    $record->startDateGerman(),
                    $record->endDateGerman(),
                ),
            );
        } catch (StaffMobilityAccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (StaffMemberNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (WorkspaceNotLoadedException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_staff_mobility_index', [
            'id' => $sourceFacilityId->toString(),
            'staffId' => $parsedStaffId->toString(),
        ]);
    }

    #[Route('/facilities/{id}/staff/secondments/{secondmentId}/cancel', name: 'app_staff_secondment_cancel', methods: ['POST'])]
    public function cancelSecondment(string $id, string $secondmentId, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $actor = $this->actorProvider->requireCurrentActor();

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        try {
            $this->mobilityPolicy->assertCanManageFacility($actor, $facility);
        } catch (StaffMobilityAccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        }

        $this->assertValidCsrfToken('staff_secondment_cancel_'.$secondmentId, $request->request->getString('_token'));

        $shortenTo = trim($request->request->getString('shorten_to_date'));
        $redirectStaffId = trim($request->request->getString('redirect_staff_id'));

        try {
            $updated = $this->cancelSecondmentHandler->handle(new CancelStaffSecondmentCommand(
                actor: $actor,
                secondmentId: $secondmentId,
                shortenToDateIso: $shortenTo !== '' ? $shortenTo : null,
            ));

            if ($shortenTo !== '') {
                $this->addFlash(
                    'success',
                    sprintf('Abordnung wurde vorzeitig zum %s beendet.', $updated->endDateGerman()),
                );
            } else {
                $this->addFlash('success', 'Abordnung wurde storniert. Der Mitarbeiter ist wieder vollstaendig in der Stamm-Einrichtung planbar.');
            }
        } catch (StaffMobilityAccessDeniedException $exception) {
            throw new AccessDeniedHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        if ($redirectStaffId !== '') {
            try {
                $validStaffId = StaffId::fromString($redirectStaffId);

                return $this->redirectToRoute('app_staff_mobility_index', [
                    'id' => $facilityId->toString(),
                    'staffId' => $validStaffId->toString(),
                ]);
            } catch (\InvalidArgumentException) {
                // Fall through to facility staff index
            }
        }

        return $this->redirectToRoute('app_staff_index', ['id' => $facilityId->toString()]);
    }

    /**
     * @param list<StaffMemberRecord> $members
     */
    private function findStaffInList(array $members, StaffId $staffId): ?StaffMemberRecord
    {
        foreach ($members as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }

    private function parseFacilityId(string $rawId): FacilityId
    {
        try {
            return FacilityId::fromString($rawId);
        } catch (\InvalidArgumentException $exception) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.', $exception);
        }
    }

    private function parseStaffId(string $rawId): StaffId
    {
        try {
            return StaffId::fromString($rawId);
        } catch (\InvalidArgumentException $exception) {
            throw new NotFoundHttpException('Ungueltige Mitarbeiter-ID.', $exception);
        }
    }

    private function parseAreaId(string $rawId): AreaId
    {
        try {
            return AreaId::fromString($rawId);
        } catch (\InvalidArgumentException $exception) {
            throw new BadRequestHttpException('Ungueltige Bereichs-ID.', $exception);
        }
    }

    private function parseFloatField(string $raw, float $default): float
    {
        $normalized = str_replace(',', '.', trim($raw));
        if ($normalized === '' || !is_numeric($normalized)) {
            return $default;
        }

        return (float) $normalized;
    }

    private function parseIntField(string $raw, int $default): int
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || !preg_match('/^-?\d+$/', $trimmed)) {
            return $default;
        }

        return (int) $trimmed;
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
