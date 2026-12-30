<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Infrastructure\Controller;

use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityShiftTimeTemplatesUpdaterInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\ScopedWorkspaceWriterInterface;
use App\Contracts\Workspace\ShiftTimeTemplateMode;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\IdGeneratorInterface;
use App\SharedKernel\Domain\StaffId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class ShiftTimeTemplateController extends AbstractController
{
    public function __construct(
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly FacilityShiftTimeTemplatesUpdaterInterface $facilityTemplatesUpdater,
        private readonly PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private readonly IdGeneratorInterface $idGenerator,
        private readonly ?ScopedWorkspaceWriterInterface $scopedWorkspaceWriter = null,
    ) {
    }

    public static function csrfTokenId(FacilityId $facilityId): string
    {
        return ShiftTimeTemplateRecord::csrfTokenId($facilityId);
    }

    #[Route(
        '/facilities/{facilityId}/schedule/time-templates/facility',
        name: 'app_schedule_time_templates_facility_save',
        methods: ['POST'],
    )]
    public function saveFacilityTemplate(string $facilityId, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyUnlessCanManageFacilityTemplates($parsedFacilityId, $facility);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->hasValidCsrf($parsedFacilityId, $request)) {
            return new JsonResponse(['error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_FORBIDDEN);
        }

        $payload = $this->decodeJsonBody($request);
        if ($payload === null) {
            return new JsonResponse(['error' => 'Ungueltige JSON-Nutzdaten.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $updatedTemplates = $this->upsertTemplate($facility->shiftTimeTemplates, $payload);
            $this->facilityTemplatesUpdater->replaceTemplates($parsedFacilityId, $updatedTemplates);
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse([
            'ok' => true,
            'scope' => 'facility',
            'staffId' => null,
            'templates' => $this->serializeTemplates($updatedTemplates),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/schedule/time-templates/facility/delete',
        name: 'app_schedule_time_templates_facility_delete',
        methods: ['POST'],
    )]
    public function deleteFacilityTemplate(string $facilityId, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $this->denyUnlessCanManageFacilityTemplates($parsedFacilityId, $facility);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        if (!$this->hasValidCsrf($parsedFacilityId, $request)) {
            return new JsonResponse(['error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_FORBIDDEN);
        }

        $payload = $this->decodeJsonBody($request);
        if ($payload === null) {
            return new JsonResponse(['error' => 'Ungueltige JSON-Nutzdaten.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $templateId = $this->extractTrimmedString($payload, 'id');
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($templateId === null) {
            return new JsonResponse(['error' => 'Vorlagen-ID fehlt.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $remaining = [];
        $removed = false;
        foreach ($facility->shiftTimeTemplates as $existing) {
            if ($existing->id === $templateId) {
                $removed = true;
                continue;
            }
            $remaining[] = $existing;
        }

        if (!$removed) {
            return new JsonResponse(['error' => 'Zeitvorlage wurde nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $normalized = ShiftTimeTemplateRecord::normalizeList($remaining);
        $this->facilityTemplatesUpdater->replaceTemplates($parsedFacilityId, $normalized);

        return new JsonResponse([
            'ok' => true,
            'scope' => 'facility',
            'staffId' => null,
            'templates' => $this->serializeTemplates($normalized),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/schedule/time-templates/staff/{staffId}',
        name: 'app_schedule_time_templates_staff_save',
        methods: ['POST'],
    )]
    public function saveStaffTemplate(string $facilityId, string $staffId, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $facilitySubject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);

        $this->denyAccessUnlessGranted(Permission::ScheduleViewPublic->value, $facilitySubject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $payload = $this->decodeJsonBody($request);
        $year = $this->resolveYear($payload, $facility);
        $snapshot = $this->workspaceRepository->load($parsedFacilityId, $year);
        if ($snapshot === null) {
            $this->denyUnlessCanEditAnyStaffTemplate($parsedFacilityId, $facility);

            return new JsonResponse(['error' => sprintf('Arbeitsbereich fuer %d ist nicht geladen.', $year)], Response::HTTP_CONFLICT);
        }

        $targetStaff = $this->findStaffMember($snapshot, $parsedStaffId);
        if ($targetStaff === null) {
            $this->denyUnlessCanEditAnyStaffTemplate($parsedFacilityId, $facility);

            return new JsonResponse(['error' => 'Mitarbeitende Person wurde nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyUnlessCanEditStaffTemplates($parsedFacilityId, $facility, $targetStaff);

        if (!$this->hasValidCsrf($parsedFacilityId, $request)) {
            return new JsonResponse(['error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_FORBIDDEN);
        }

        if ($payload === null) {
            return new JsonResponse(['error' => 'Ungueltige JSON-Nutzdaten.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $updatedTemplates = $this->upsertTemplate($targetStaff->shiftTimeTemplates, $payload);
            $updatedStaffList = $this->replaceStaffTemplatesInSnapshot($snapshot, $parsedStaffId, $updatedTemplates);
            $scopedWriter = $this->scopedWorkspaceWriter
                ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
            if ($scopedWriter !== null) {
                $scopedWriter->saveStaffMembers($parsedFacilityId, $year, $updatedStaffList);
            } else {
                $this->workspaceRepository->save($snapshot->withStaffMembers($updatedStaffList));
            }
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return new JsonResponse([
            'ok' => true,
            'scope' => 'staff',
            'staffId' => $parsedStaffId->toString(),
            'templates' => $this->serializeTemplates($updatedTemplates),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/schedule/time-templates/staff/{staffId}/delete',
        name: 'app_schedule_time_templates_staff_delete',
        methods: ['POST'],
    )]
    public function deleteStaffTemplate(string $facilityId, string $staffId, Request $request): JsonResponse
    {
        $parsedFacilityId = $this->parseFacilityId($facilityId);
        $parsedStaffId = $this->parseStaffId($staffId);
        $facility = $this->facilityDirectory->findSummaryById($parsedFacilityId);
        $facilitySubject = FacilityAccessSubject::forFacility($parsedFacilityId, $facility?->carrierId);

        $this->denyAccessUnlessGranted(Permission::ScheduleViewPublic->value, $facilitySubject);

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        $payload = $this->decodeJsonBody($request);
        $year = $this->resolveYear($payload, $facility);
        $snapshot = $this->workspaceRepository->load($parsedFacilityId, $year);
        if ($snapshot === null) {
            $this->denyUnlessCanEditAnyStaffTemplate($parsedFacilityId, $facility);

            return new JsonResponse(['error' => sprintf('Arbeitsbereich fuer %d ist nicht geladen.', $year)], Response::HTTP_CONFLICT);
        }

        $targetStaff = $this->findStaffMember($snapshot, $parsedStaffId);
        if ($targetStaff === null) {
            $this->denyUnlessCanEditAnyStaffTemplate($parsedFacilityId, $facility);

            return new JsonResponse(['error' => 'Mitarbeitende Person wurde nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $this->denyUnlessCanEditStaffTemplates($parsedFacilityId, $facility, $targetStaff);

        if (!$this->hasValidCsrf($parsedFacilityId, $request)) {
            return new JsonResponse(['error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_FORBIDDEN);
        }

        if ($payload === null) {
            return new JsonResponse(['error' => 'Ungueltige JSON-Nutzdaten.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $templateId = $this->extractTrimmedString($payload, 'id');
        } catch (\InvalidArgumentException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        if ($templateId === null) {
            return new JsonResponse(['error' => 'Vorlagen-ID fehlt.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $remaining = [];
        $removed = false;
        foreach ($targetStaff->shiftTimeTemplates as $existing) {
            if ($existing->id === $templateId) {
                $removed = true;
                continue;
            }
            $remaining[] = $existing;
        }

        if (!$removed) {
            return new JsonResponse(['error' => 'Zeitvorlage wurde nicht gefunden.'], Response::HTTP_NOT_FOUND);
        }

        $normalized = ShiftTimeTemplateRecord::normalizeList($remaining);
        $updatedStaffList = $this->replaceStaffTemplatesInSnapshot($snapshot, $parsedStaffId, $normalized);
        $scopedWriter = $this->scopedWorkspaceWriter
            ?? ($this->workspaceRepository instanceof ScopedWorkspaceWriterInterface ? $this->workspaceRepository : null);
        if ($scopedWriter !== null) {
            $scopedWriter->saveStaffMembers($parsedFacilityId, $year, $updatedStaffList);
        } else {
            $this->workspaceRepository->save($snapshot->withStaffMembers($updatedStaffList));
        }

        return new JsonResponse([
            'ok' => true,
            'scope' => 'staff',
            'staffId' => $parsedStaffId->toString(),
            'templates' => $this->serializeTemplates($normalized),
        ]);
    }

    private function denyUnlessCanManageFacilityTemplates(FacilityId $facilityId, ?FacilitySummary $facility): void
    {
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId);
        if (
            !$this->isGranted(Permission::ScheduleEdit->value, $subject)
            && !$this->isGranted(Permission::FacilityManageSettings->value, $subject)
        ) {
            throw $this->createAccessDeniedException('Keine Berechtigung zum Verwalten von Einrichtungs-Zeitvorlagen.');
        }
    }

    private function denyUnlessCanEditAnyStaffTemplate(FacilityId $facilityId, FacilitySummary $facility): void
    {
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility->carrierId);
        if ($this->isGranted(Permission::ScheduleEdit->value, $subject)) {
            return;
        }

        foreach ($this->facilityDirectory->findAreasByFacilityId($facilityId) as $area) {
            if ($this->isGranted(Permission::ScheduleEdit->value, FacilityAccessSubject::forArea($facilityId, $area->id, $facility->carrierId))) {
                return;
            }
        }

        throw $this->createAccessDeniedException('Keine Berechtigung zum Bearbeiten persoenlicher Zeitvorlagen.');
    }

    private function denyUnlessCanEditStaffTemplates(
        FacilityId $facilityId,
        FacilitySummary $facility,
        StaffMemberRecord $staff,
    ): void {
        $subject = $staff->areaId !== null
            ? FacilityAccessSubject::forArea($facilityId, $staff->areaId, $facility->carrierId)
            : FacilityAccessSubject::forFacility($facilityId, $facility->carrierId);

        $this->denyAccessUnlessGranted(Permission::ScheduleEdit->value, $subject);
    }

    private function hasValidCsrf(FacilityId $facilityId, Request $request): bool
    {
        return $this->isCsrfTokenValid(
            self::csrfTokenId($facilityId),
            (string) $request->headers->get('X-CSRF-Token', ''),
        );
    }

    /**
     * @return ?array<string, mixed>
     */
    private function decodeJsonBody(Request $request): ?array
    {
        $content = trim($request->getContent());
        if ($content === '') {
            return null;
        }

        try {
            $decoded = json_decode($content, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $result */
        $result = [];
        foreach ($decoded as $key => $value) {
            if (is_string($key)) {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param list<ShiftTimeTemplateRecord> $existing
     * @param array<string, mixed>          $payload
     *
     * @return list<ShiftTimeTemplateRecord>
     */
    private function upsertTemplate(array $existing, array $payload): array
    {
        $rawId = $this->extractTrimmedString($payload, 'id');
        $rawLabel = $this->extractTrimmedString($payload, 'label') ?? '';
        $rawMode = $this->extractTrimmedString($payload, 'mode') ?? '';
        $mode = ShiftTimeTemplateMode::tryFrom($rawMode);
        if ($mode === null) {
            throw new \InvalidArgumentException('Bitte einen gueltigen Vorlagen-Modus (Nur Startzeit, Nur Endzeit oder Fester Zeitraum) auswaehlen.');
        }

        $rawStart = $this->extractTrimmedString($payload, 'startTime');
        $rawEnd = $this->extractTrimmedString($payload, 'endTime');

        $matchedIndex = null;
        $maxSortOrder = -1;
        foreach ($existing as $idx => $item) {
            if ($item->sortOrder > $maxSortOrder) {
                $maxSortOrder = $item->sortOrder;
            }
            if ($rawId !== null && $item->id === $rawId) {
                $matchedIndex = $idx;
            }
        }

        $sortOrder = array_key_exists('sortOrder', $payload) && is_int($payload['sortOrder'])
            ? $payload['sortOrder']
            : ($matchedIndex !== null ? $existing[$matchedIndex]->sortOrder : $maxSortOrder + 1);

        $templateId = $rawId ?? $this->idGenerator->generateUuidV7();
        $record = new ShiftTimeTemplateRecord(
            id: $templateId,
            label: $rawLabel,
            mode: $mode,
            startTime: $rawStart,
            endTime: $rawEnd,
            sortOrder: $sortOrder,
        );

        $nextList = $existing;
        if ($matchedIndex !== null) {
            $nextList[$matchedIndex] = $record;
        } else {
            $nextList[] = $record;
        }

        return ShiftTimeTemplateRecord::normalizeList(array_values($nextList));
    }

    /**
     * @param list<ShiftTimeTemplateRecord> $templates
     *
     * @return list<array{id: string, label: string, mode: string, startTime: ?string, endTime: ?string, sortOrder: int}>
     */
    private function serializeTemplates(array $templates): array
    {
        return array_map(
            static fn (ShiftTimeTemplateRecord $template): array => $template->toArray(),
            $templates,
        );
    }

    /**
     * @param ?array<string, mixed> $payload
     */
    private function resolveYear(?array $payload, FacilitySummary $facility): int
    {
        if ($payload !== null && array_key_exists('year', $payload) && is_int($payload['year'])) {
            $year = $payload['year'];
            if ($year >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $year <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
                return $year;
            }
        }

        return $facility->planningYear;
    }

    private function findStaffMember(WorkspaceSnapshot $snapshot, StaffId $staffId): ?StaffMemberRecord
    {
        foreach ($snapshot->staffMembers as $member) {
            if ($member->id->equals($staffId)) {
                return $member;
            }
        }

        return null;
    }

    /**
     * @param list<ShiftTimeTemplateRecord> $templates
     *
     * @return list<StaffMemberRecord>
     */
    private function replaceStaffTemplatesInSnapshot(
        WorkspaceSnapshot $snapshot,
        StaffId $staffId,
        array $templates,
    ): array {
        $updated = [];
        foreach ($snapshot->staffMembers as $member) {
            $updated[] = $member->id->equals($staffId)
                ? $member->withShiftTimeTemplates($templates)
                : $member;
        }

        return $updated;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function extractTrimmedString(array $payload, string $key): ?string
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            return null;
        }

        if (!is_string($payload[$key])) {
            throw new \InvalidArgumentException(sprintf('Feld "%s" muss Text sein.', $key));
        }

        $trimmed = trim($payload[$key]);

        return $trimmed === '' ? null : $trimmed;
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
}
