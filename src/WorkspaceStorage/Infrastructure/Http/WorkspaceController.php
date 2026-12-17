<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Infrastructure\Http;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Workspace\InvalidWorkspaceArchiveException;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;
use App\WorkspaceStorage\Application\SwitchToDatabaseMode\SwitchToDatabaseModeCommand;
use App\WorkspaceStorage\Application\SwitchToDatabaseMode\SwitchToDatabaseModeHandler;
use App\WorkspaceStorage\Application\SwitchToFileZipMode\SwitchToFileZipModeCommand;
use App\WorkspaceStorage\Application\SwitchToFileZipMode\SwitchToFileZipModeHandler;
use App\WorkspaceStorage\Infrastructure\Persistence\DatabaseWorkspaceAdapter;
use App\WorkspaceStorage\Infrastructure\Session\FileSessionWorkspaceAdapter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class WorkspaceController extends AbstractController
{
    public function __construct(
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly DatabaseWorkspaceAdapter $databaseAdapter,
        private readonly FileSessionWorkspaceAdapter $fileSessionAdapter,
        private readonly SwitchToFileZipModeHandler $switchToFileZipHandler,
        private readonly SwitchToDatabaseModeHandler $switchToDatabaseHandler,
    ) {
    }

    #[Route('/facilities/{id}/workspace', name: 'app_workspace_index', methods: ['GET'])]
    public function index(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId);

        $canSwitchMode = $this->isGranted(Permission::FacilitySwitchStorageMode->value, $subject);
        $canOperateFileWorkspace = $this->isGranted(Permission::StaffCreate->value, $subject)
            || $this->isGranted(Permission::StaffEdit->value, $subject)
            || $this->isGranted(Permission::ScheduleEdit->value, $subject);

        if (!$canSwitchMode && !$canOperateFileWorkspace) {
            throw $this->createAccessDeniedException('Kein Zugriff auf die Arbeitsbereich-Verwaltung.');
        }

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $loadedSessionYears = $this->fileSessionAdapter->listAvailableYears($facility->id);
        $availableDbYears = $facility->storageMode === FacilityStorageMode::Database
            ? $this->databaseAdapter->listAvailableYears($facility->id)
            : [];
        $defaultYear = $facility->storageMode === FacilityStorageMode::FileZip && $loadedSessionYears !== []
            ? (in_array($facility->planningYear, $loadedSessionYears, true)
                ? $facility->planningYear
                : $loadedSessionYears[count($loadedSessionYears) - 1])
            : $facility->planningYear;
        $activeYear = $this->resolveActiveYear($request, $defaultYear);

        $sessionSnapshot = $this->fileSessionAdapter->load($facility->id, $activeYear);
        $sessionDirty = $this->fileSessionAdapter->isDirty($facility->id, $activeYear);
        foreach ($loadedSessionYears as $loadedYear) {
            if ($this->fileSessionAdapter->isDirty($facility->id, $loadedYear)) {
                $sessionDirty = true;
                break;
            }
        }
        $dbOperationalRowCount = $this->databaseAdapter->countOperationalRows($facility->id, $activeYear);
        $dbSnapshot = $facility->storageMode === FacilityStorageMode::Database
            ? $this->databaseAdapter->load($facility->id, $activeYear)
            : null;

        return $this->render('workspace/index.html.twig', [
            'facility' => $facility,
            'activeYear' => $activeYear,
            'loadedSessionYears' => $loadedSessionYears,
            'availableDbYears' => $availableDbYears,
            'isFileZipMode' => $facility->storageMode === FacilityStorageMode::FileZip,
            'sessionSnapshot' => $sessionSnapshot,
            'sessionDirty' => $sessionDirty,
            'dbSnapshot' => $dbSnapshot,
            'dbOperationalRowCount' => $dbOperationalRowCount,
            'canSwitchMode' => $canSwitchMode,
            'canOperateFileWorkspace' => $canOperateFileWorkspace,
            'canViewSchedule' => $this->isGranted(Permission::ScheduleViewPublic->value, $subject),
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
            'canViewStaff' => $this->isGranted(Permission::StaffViewPlanningData->value, $subject),
        ]);
    }

    #[Route('/facilities/{id}/workspace/init', name: 'app_workspace_init', methods: ['POST'])]
    public function initialize(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $this->denyUnlessCanOperateFileWorkspace($facilityId);
        $this->assertValidCsrfToken('workspace_init_'.$facilityId->toString(), $request->request->getString('_token'));

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if ($facility->storageMode !== FacilityStorageMode::FileZip) {
            $this->addFlash('error', 'Diese Aktion ist nur im Datei-/ZIP-Modus verfuegbar.');

            return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
        }

        $targetYear = $this->resolveActiveYear($request, $facility->planningYear);
        $areas = $this->facilityDirectory->findAreasByFacilityId($facilityId);
        $this->fileSessionAdapter->initializeEmpty($facility, $areas, $targetYear);
        $this->addFlash('success', sprintf('Neuer leerer Arbeitsbereich fuer %d wurde initialisiert.', $targetYear));

        $routeParams = ['id' => $facilityId->toString()];
        if ($targetYear !== $facility->planningYear) {
            $routeParams['year'] = $targetYear;
        }

        return $this->redirectToRoute('app_workspace_index', $routeParams);
    }

    #[Route('/facilities/{id}/workspace/upload', name: 'app_workspace_upload', methods: ['POST'])]
    public function upload(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $this->denyUnlessCanOperateFileWorkspace($facilityId);
        $this->assertValidCsrfToken('workspace_upload_'.$facilityId->toString(), $request->request->getString('_token'));

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if ($facility->storageMode !== FacilityStorageMode::FileZip) {
            $this->addFlash('error', 'ZIP-Upload in die Sitzung ist nur im Datei-/ZIP-Modus verfuegbar.');

            return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
        }

        $uploadedFile = $request->files->get('workspace_archive');
        if (!$uploadedFile instanceof UploadedFile || !$uploadedFile->isValid()) {
            $this->addFlash('error', 'Bitte eine gueltige .zip-Arbeitsdatei auswaehlen.');

            return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
        }

        $binary = file_get_contents($uploadedFile->getPathname());
        if ($binary === false || $binary === '') {
            $this->addFlash('error', 'Die hochgeladene Datei konnte nicht gelesen werden.');

            return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
        }

        $allowRebind = $request->request->getBoolean('allow_rebind', false);

        try {
            $snapshot = $this->fileSessionAdapter->importArchive(
                zipBinary: $binary,
                targetFacilityId: $facility->id,
                allowFacilityRebind: $allowRebind,
            );

            $includedYears = $snapshot->includedYears();
            $yearsLabel = count($includedYears) > 1
                ? sprintf('Jahre %s', implode(', ', $includedYears))
                : sprintf('Planungsjahr %d', $snapshot->planningYear);
            $this->addFlash('success', sprintf(
                'Arbeitsdatei geladen (%d Mitarbeitende, %s).',
                count($snapshot->staffMembers),
                $yearsLabel,
            ));
        } catch (InvalidWorkspaceArchiveException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/workspace/download', name: 'app_workspace_download', methods: ['GET'])]
    public function download(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $this->denyUnlessCanOperateFileWorkspace($facilityId);

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if ($facility->storageMode !== FacilityStorageMode::FileZip) {
            $this->addFlash('error', 'Direkter Sitzungs-Download ist nur im Datei-/ZIP-Modus verfuegbar.');

            return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
        }

        $activeYear = $this->resolveActiveYear($request, $facility->planningYear);

        try {
            $zipBinary = $this->fileSessionAdapter->exportArchive($facility->id, $activeYear);
        } catch (WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
        }

        return $this->createZipDownloadResponse(
            $zipBinary,
            SwitchToFileZipModeHandler::buildFilename($facility->name, $activeYear),
        );
    }

    #[Route('/facilities/{id}/workspace/clear', name: 'app_workspace_clear', methods: ['POST'])]
    public function clear(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $this->denyUnlessCanOperateFileWorkspace($facilityId);
        $this->assertValidCsrfToken('workspace_clear_'.$facilityId->toString(), $request->request->getString('_token'));

        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $activeYear = $this->resolveActiveYear($request, $facility->planningYear);
        $this->fileSessionAdapter->clearSession($facility->id, $activeYear);
        $this->addFlash('success', 'Arbeitsbereich wurde aus der aktuellen Sitzung entfernt.');

        return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
    }

    #[Route('/facilities/{id}/workspace/switch-to-file-zip', name: 'app_workspace_switch_to_file_zip', methods: ['POST'])]
    public function switchToFileZip(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::FacilitySwitchStorageMode->value, $subject);
        $this->assertValidCsrfToken('workspace_switch_to_zip_'.$facilityId->toString(), $request->request->getString('_token'));

        $purgeDatabaseData = $request->request->getBoolean('purge_database_data', false);

        try {
            $result = $this->switchToFileZipHandler->handle(new SwitchToFileZipModeCommand(
                facilityId: $facilityId,
                purgeDatabaseData: $purgeDatabaseData,
            ));
        } catch (\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->createZipDownloadResponse($result->zipBinary, $result->filename);
    }

    #[Route('/facilities/{id}/workspace/switch-to-database', name: 'app_workspace_switch_to_database', methods: ['POST'])]
    public function switchToDatabase(string $id, Request $request): Response
    {
        $facilityId = $this->parseFacilityId($id);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId);
        $this->denyAccessUnlessGranted(Permission::FacilitySwitchStorageMode->value, $subject);
        $this->assertValidCsrfToken('workspace_switch_to_db_'.$facilityId->toString(), $request->request->getString('_token'));

        $uploadedZipBinary = null;
        $uploadedFile = $request->files->get('workspace_archive');
        if ($uploadedFile instanceof UploadedFile) {
            if (!$uploadedFile->isValid()) {
                $this->addFlash('error', 'Die hochgeladene .zip-Datei ist ungueltig.');

                return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
            }

            $contents = file_get_contents($uploadedFile->getPathname());
            if ($contents === false || $contents === '') {
                $this->addFlash('error', 'Die hochgeladene .zip-Datei konnte nicht gelesen werden.');

                return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
            }

            $uploadedZipBinary = $contents;
        }

        $allowRebind = $request->request->getBoolean('allow_rebind', false);

        try {
            $snapshot = $this->switchToDatabaseHandler->handle(new SwitchToDatabaseModeCommand(
                facilityId: $facilityId,
                uploadedZipBinary: $uploadedZipBinary,
                allowFacilityRebind: $allowRebind,
            ));

            $this->addFlash('success', sprintf(
                'Speichermodus auf Datenbank-Modus umgestellt (%d Mitarbeitende importiert).',
                count($snapshot->staffMembers),
            ));
        } catch (InvalidWorkspaceArchiveException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        } catch (\InvalidArgumentException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        }

        return $this->redirectToRoute('app_workspace_index', ['id' => $facilityId->toString()]);
    }

    private function denyUnlessCanOperateFileWorkspace(FacilityId $facilityId): void
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId);
        if (
            !$this->isGranted(Permission::StaffCreate->value, $subject)
            && !$this->isGranted(Permission::StaffEdit->value, $subject)
            && !$this->isGranted(Permission::ScheduleEdit->value, $subject)
        ) {
            throw $this->createAccessDeniedException('Keine Berechtigung fuer Arbeitsbereich-Aktionen.');
        }
    }

    private function createZipDownloadResponse(string $zipBinary, string $filename): Response
    {
        $response = new Response($zipBinary, Response::HTTP_OK, [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);

        $response->headers->set(
            'Content-Disposition',
            HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
        );

        return $response;
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.');
        }
    }

    private function resolveActiveYear(Request $request, int $defaultYear): int
    {
        $rawYear = $request->query->get('year', $request->request->get('year'));
        if (!is_numeric($rawYear)) {
            return $defaultYear;
        }

        $year = (int) $rawYear;
        if ($year < WorkspaceSnapshot::MIN_PLANNING_YEAR || $year > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            return $defaultYear;
        }

        return $year;
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
