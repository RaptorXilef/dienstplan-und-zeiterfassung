<?php

declare(strict_types=1);

namespace App\TimeTracking\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\TimeTracking\Application\OvertimeCredits\GrantOvertimeCreditCommand;
use App\TimeTracking\Application\OvertimeCredits\GrantOvertimeCreditHandler;
use App\TimeTracking\Application\OvertimeCredits\LoadOvertimeCreditManagementHandler;
use App\TimeTracking\Application\OvertimeCredits\LoadOvertimeCreditManagementQuery;
use App\TimeTracking\Application\OvertimeCredits\RevokeOvertimeCreditCommand;
use App\TimeTracking\Application\OvertimeCredits\RevokeOvertimeCreditHandler;
use App\TimeTracking\Application\Security\TimeTrackingAccessPolicy;
use App\TimeTracking\Application\TimeTrackingAccessDeniedException;
use App\TimeTracking\Application\TimeTrackingNotFoundException;
use App\TimeTracking\Domain\OvertimeCreditValidationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class OvertimeCreditController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly LoadOvertimeCreditManagementHandler $loadHandler,
        private readonly GrantOvertimeCreditHandler $grantHandler,
        private readonly RevokeOvertimeCreditHandler $revokeHandler,
        private readonly TimeTrackingAccessPolicy $accessPolicy = new TimeTrackingAccessPolicy(),
    ) {
    }

    #[Route('/facilities/{facilityId}/overtime-credits', name: 'app_overtime_credits_index', methods: ['GET'])]
    public function index(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();

        $requestedYear = $request->query->has('year') ? $request->query->getInt('year') : null;
        $rawStaff = trim($request->query->getString('staff'));
        $selectedStaffId = $rawStaff !== '' ? $this->parseStaffId($rawStaff) : null;

        try {
            $view = $this->loadHandler->handle(new LoadOvertimeCreditManagementQuery(
                facilityId: $parsedFacilityId,
                actor: $actor,
                requestedEndYear: $requestedYear,
                selectedStaffId: $selectedStaffId,
            ));
        } catch (TimeTrackingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (TimeTrackingNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $subject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);

        return $this->render('time_tracking/overtime_credits.html.twig', [
            'view' => $view,
            'grantCsrfTokenId' => 'overtime_credit_grant_'.$view->facilityId,
            'revokeCsrfTokenId' => 'overtime_credit_revoke_'.$view->facilityId,
            'isFileZipMode' => $view->storageMode === FacilityStorageMode::FileZip,
            'canAccessWorkspace' => $this->isGranted(Permission::FacilitySwitchStorageMode->value, $subject)
                || $this->isGranted(Permission::ScheduleEdit->value, $subject),
        ]);
    }

    #[Route('/facilities/{facilityId}/overtime-credits/grant', name: 'app_overtime_credits_grant', methods: ['POST'])]
    public function grant(string $facilityId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canManageOvertimeCredits($actor, $facility)) {
            throw $this->createAccessDeniedException('Keine Berechtigung zum Gutschreiben manueller Mehrzeit.');
        }

        $this->assertValidCsrfToken('overtime_credit_grant_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $redirectParams = $this->buildRedirectParams($parsedFacilityId, $request);
        $rawStaffId = trim($request->request->getString('staff_id'));
        if ($rawStaffId === '') {
            $this->addFlash('error', 'Bitte waehlen Sie einen Mitarbeiter aus.');

            return $this->redirectToRoute('app_overtime_credits_index', $redirectParams);
        }

        $staffId = $this->parseStaffId($rawStaffId);
        $creditDate = trim($request->request->getString('credit_date'));
        $hours = $request->request->getInt('hours', 0);
        $minutes = $request->request->getInt('minutes', 0);
        $reasonPreset = trim($request->request->getString('reason_preset'));
        $reasonNote = trim($request->request->getString('reason_note'));

        try {
            $record = $this->grantHandler->handle(new GrantOvertimeCreditCommand(
                facilityId: $parsedFacilityId,
                staffId: $staffId,
                creditDateIso: $creditDate,
                hours: $hours,
                minutes: $minutes,
                reasonPreset: $reasonPreset !== '' ? $reasonPreset : null,
                reasonNote: $reasonNote !== '' ? $reasonNote : null,
                actor: $actor,
            ));

            $creditPeriod = $facility->annualSummaryCutoffDate->resolvePeriodForDate(
                new \DateTimeImmutable($record->creditDate.' 00:00:00', new \DateTimeZone('UTC')),
            );
            $redirectParams['year'] = (string) $creditPeriod->endYear;

            $this->addFlash(
                'success',
                sprintf(
                    'Mehrzeit-Gutschrift (%s h) fuer den %s wurde revisionssicher gespeichert.',
                    $record->formattedSignedDuration(),
                    $record->creditDateGerman(),
                ),
            );
        } catch (TimeTrackingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (TimeTrackingNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (OvertimeCreditValidationException|WorkspaceNotLoadedException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_overtime_credits_index', $redirectParams);
    }

    #[Route('/facilities/{facilityId}/overtime-credits/{creditId}/revoke', name: 'app_overtime_credits_revoke', methods: ['POST'])]
    public function revoke(string $facilityId, string $creditId, Request $request): Response
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $actor = $this->actorProvider->requireCurrentActor();
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->accessPolicy->canManageOvertimeCredits($actor, $facility)) {
            throw $this->createAccessDeniedException('Keine Berechtigung zum Stornieren manueller Mehrzeit-Gutschriften.');
        }

        $this->assertValidCsrfToken('overtime_credit_revoke_'.$parsedFacilityId->toString(), $request->request->getString('_token'));

        $redirectParams = $this->buildRedirectParams($parsedFacilityId, $request);
        $revocationReason = $request->request->getString('revocation_reason');

        try {
            $revoked = $this->revokeHandler->handle(new RevokeOvertimeCreditCommand(
                facilityId: $parsedFacilityId,
                creditId: $creditId,
                revocationReason: $revocationReason,
                actor: $actor,
            ));

            $this->addFlash(
                'success',
                sprintf(
                    'Mehrzeit-Gutschrift vom %s (%s h) wurde revisionssicher storniert.',
                    $revoked->creditDateGerman(),
                    $revoked->formattedSignedDuration(),
                ),
            );
        } catch (TimeTrackingAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage(), $exception);
        } catch (TimeTrackingNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (OvertimeCreditValidationException|WorkspaceNotLoadedException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_overtime_credits_index', $redirectParams);
    }

    /**
     * @return array<string, string>
     */
    private function buildRedirectParams(FacilityId $facilityId, Request $request): array
    {
        $params = ['facilityId' => $facilityId->toString()];

        $returnYear = trim($request->request->getString('return_year'));
        if ($returnYear !== '' && ctype_digit($returnYear)) {
            $params['year'] = $returnYear;
        }

        $returnStaff = trim($request->request->getString('return_staff'));
        if ($returnStaff !== '') {
            $params['staff'] = $returnStaff;
        }

        return $params;
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.');
        }
    }

    private function parseStaffId(string $id): StaffId
    {
        try {
            return StaffId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Mitarbeiter-ID.');
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
