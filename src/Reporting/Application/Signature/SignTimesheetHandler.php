<?php

declare(strict_types=1);

namespace App\Reporting\Application\Signature;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetHandler;
use App\Reporting\Application\EmployeeTimesheet\BuildEmployeeTimesheetQuery;
use App\Reporting\Application\Port\DuplicateTimesheetSignatureRevisionException;
use App\Reporting\Application\Port\TimesheetSignatureRepositoryInterface;
use App\Reporting\Application\ReportingAccessDeniedException;
use App\Reporting\Application\ReportingFacilityNotFoundException;
use App\Reporting\Application\Security\TimesheetSignatureVisibilityPolicy;
use App\Reporting\Domain\TimesheetSignatureMode;
use App\Reporting\Domain\TimesheetSignatureStatus;
use App\Reporting\Infrastructure\Persistence\Entity\TimesheetSignatureEntity;
use App\Reporting\Infrastructure\Storage\SignatureStorageService;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\IdGeneratorInterface;

final readonly class SignTimesheetHandler
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private BuildEmployeeTimesheetHandler $timesheetHandler,
        private TimesheetSignatureRepositoryInterface $signatureRepository,
        private SignatureStorageService $signatureStorage,
        private ClockInterface $clock,
        private IdGeneratorInterface $idGenerator,
        private TimesheetSnapshotHasher $snapshotHasher = new TimesheetSnapshotHasher(),
        private TimesheetSignatureVisibilityPolicy $visibilityPolicy = new TimesheetSignatureVisibilityPolicy(),
        private ?SecurityAuditRecorderInterface $auditRecorder = null,
    ) {
    }

    public function handle(SignTimesheetCommand $command): SignTimesheetResult
    {
        if ($command->year < WorkspaceSnapshot::MIN_PLANNING_YEAR || $command->year > WorkspaceSnapshot::MAX_PLANNING_YEAR) {
            throw new SignTimesheetValidationException(sprintf('Ungueltiges Planungsjahr %d.', $command->year));
        }

        if ($command->month < 1 || $command->month > 12) {
            throw new SignTimesheetValidationException(sprintf('Ungueltiger Monat %d.', $command->month));
        }

        $facility = $this->facilityDirectory->findSummaryById($command->facilityId);
        if ($facility === null) {
            throw ReportingFacilityNotFoundException::forId($command->facilityId);
        }

        // Strict RBAC & self-only check BEFORE month-completion check so foreign/non-owner/Kiosk actors always receive 403.
        if (!$this->visibilityPolicy->isAuthorizedSigner($command->actor, $facility, $command->staffId, $command->isKioskSession)) {
            throw new ReportingAccessDeniedException('Nur die betroffene Mitarbeiterin bzw. der betroffene Mitarbeiter darf die eigene Monats-Zeiterfassung unterschreiben.');
        }

        $today = $this->clock->today()->setTime(0, 0, 0);
        $firstDayOfMonth = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $command->year, $command->month), $today->getTimezone());
        $firstDayOfNextMonth = $firstDayOfMonth->modify('+1 month');
        $isCompletedMonth = $today >= $firstDayOfNextMonth;

        if (!$this->visibilityPolicy->canSign($command->actor, $facility, $command->staffId, $isCompletedMonth, $command->isKioskSession)) {
            throw new SignTimesheetValidationException('Laufende oder zukuenftige Monate koennen noch nicht unterschrieben werden. Eine elektronische Unterschrift ist erst fuer abgeschlossene Monate moeglich.');
        }

        if (!$command->confirmAccuracy) {
            throw new SignTimesheetValidationException('Bitte bestaetigen Sie ueber das Kontrollkaestchen, dass Sie alle Zeiten auf Richtigkeit geprueft haben.');
        }

        $trimmedTypedName = $command->typedName !== null ? trim($command->typedName) : '';
        if ($command->signatureMode === TimesheetSignatureMode::TypedName && $trimmedTypedName === '') {
            throw new SignTimesheetValidationException('Bitte geben Sie Ihren vollstaendigen Namen als Namenszug ein.');
        }

        if (mb_strlen($trimmedTypedName) > 160) {
            throw new SignTimesheetValidationException('Der eingegebene Namenszug darf maximal 160 Zeichen lang sein.');
        }

        // Recompute fresh server-side monthly timesheet view & canonical SHA-256 hash (never trust client input).
        $view = $this->timesheetHandler->handle(new BuildEmployeeTimesheetQuery(
            facilityId: $command->facilityId,
            staffId: $command->staffId,
            year: $command->year,
            month: $command->month,
            actor: $command->actor,
        ));

        if (!$view->workspaceLoaded) {
            throw new SignTimesheetValidationException('Fuer das gewaehlte Jahr liegt kein Arbeitsbereich vor.');
        }

        $snapshot = $this->snapshotHasher->hash($view);
        $existingActive = $this->signatureRepository->findActiveForMonth(
            $command->facilityId,
            $command->staffId,
            $command->year,
            $command->month,
        );

        $currentStatus = $this->snapshotHasher->evaluateStatus(
            $existingActive?->getSnapshotHashSha256(),
            $snapshot->sha256Hash,
        );

        if ($existingActive !== null && $currentStatus === TimesheetSignatureStatus::Valid) {
            return new SignTimesheetResult(
                signature: $existingActive,
                alreadySigned: true,
                wasResignAfterChange: false,
            );
        }

        $storedImageFilename = null;
        if ($command->signatureMode === TimesheetSignatureMode::DrawnCanvas) {
            $rawDataUri = $command->signatureImageDataUri ?? '';
            try {
                $storedImageFilename = $this->signatureStorage->storeFromDataUri($rawDataUri);
            } catch (\InvalidArgumentException $exception) {
                throw new SignTimesheetValidationException($exception->getMessage(), previous: $exception);
            }
        }

        $nowUtc = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $signerNameSnapshot = trim($view->staffDisplayName) !== ''
            ? $view->staffDisplayName
            : $command->actor->getDisplayName();

        try {
            $result = $this->signatureRepository->runInTransaction(function () use (
                $command,
                $snapshot,
                $nowUtc,
                $signerNameSnapshot,
                $trimmedTypedName,
                $storedImageFilename,
            ): SignTimesheetResult {
                $lockedActive = $this->signatureRepository->findActiveForMonthForUpdate(
                    $command->facilityId,
                    $command->staffId,
                    $command->year,
                    $command->month,
                );

                $lockedStatus = $this->snapshotHasher->evaluateStatus(
                    $lockedActive?->getSnapshotHashSha256(),
                    $snapshot->sha256Hash,
                );

                if ($lockedActive !== null && $lockedStatus === TimesheetSignatureStatus::Valid) {
                    $this->signatureStorage->deleteOrphanFile($storedImageFilename);

                    return new SignTimesheetResult(
                        signature: $lockedActive,
                        alreadySigned: true,
                        wasResignAfterChange: false,
                    );
                }

                $wasResignAfterChange = false;
                $nextRevision = 1;

                if ($lockedActive !== null) {
                    $lockedActive->markSuperseded($nowUtc);
                    $this->signatureRepository->save($lockedActive);
                    $nextRevision = $lockedActive->getRevision() + 1;
                    $wasResignAfterChange = true;
                }

                $newSignature = new TimesheetSignatureEntity(
                    id: $this->idGenerator->generateUuidV7(),
                    facilityId: $command->facilityId,
                    staffId: $command->staffId,
                    year: $command->year,
                    month: $command->month,
                    signerUserId: $command->actor->getActorUserId(),
                    signerNameSnapshot: $signerNameSnapshot,
                    signedAtUtc: $nowUtc,
                    signedTimezone: TimesheetSignatureEntity::DEFAULT_TIMEZONE,
                    snapshotVersion: $snapshot->version,
                    snapshotHashSha256: $snapshot->sha256Hash,
                    snapshotPayloadJson: $snapshot->canonicalJson,
                    confirmationText: BuildEmployeeTimesheetHandler::VERIFICATION_STATEMENT,
                    signatureMode: $command->signatureMode,
                    signatureTypedName: $trimmedTypedName !== '' ? $trimmedTypedName : null,
                    signatureImageFilename: $storedImageFilename,
                    revision: $nextRevision,
                );

                $this->signatureRepository->save($newSignature);

                return new SignTimesheetResult(
                    signature: $newSignature,
                    alreadySigned: false,
                    wasResignAfterChange: $wasResignAfterChange,
                );
            });
        } catch (DuplicateTimesheetSignatureRevisionException $exception) {
            $this->signatureStorage->deleteOrphanFile($storedImageFilename);
            $winning = $this->signatureRepository->findActiveForMonth(
                $command->facilityId,
                $command->staffId,
                $command->year,
                $command->month,
            );
            if ($winning !== null) {
                return new SignTimesheetResult(
                    signature: $winning,
                    alreadySigned: true,
                    wasResignAfterChange: false,
                );
            }

            throw $exception;
        }

        if (!$result->alreadySigned) {
            $this->auditRecorder?->recordAuditEvent(
                actor: $command->actor,
                action: $result->wasResignAfterChange ? 'timesheet.resigned_after_change' : 'timesheet.signed',
                targetType: 'timesheet_signature',
                targetId: $result->signature->getId(),
                metadata: [
                    'facility_id' => $command->facilityId->toString(),
                    'staff_id' => $command->staffId->toString(),
                    'year' => $command->year,
                    'month' => $command->month,
                    'snapshot_version' => $snapshot->version,
                    'snapshot_hash_sha256' => $snapshot->sha256Hash,
                    'signature_mode' => $command->signatureMode->value,
                    'revision' => $result->signature->getRevision(),
                    'was_resign_after_change' => $result->wasResignAfterChange,
                ],
            );
        }

        return $result;
    }
}
