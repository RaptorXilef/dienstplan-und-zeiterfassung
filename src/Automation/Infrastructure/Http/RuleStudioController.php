<?php

declare(strict_types=1);

namespace App\Automation\Infrastructure\Http;

use App\Automation\Application\AutomationAccessDeniedException;
use App\Automation\Application\AutomationAccessPolicy;
use App\Automation\Application\Rules\RuleTemplateNotFoundException;
use App\Automation\Application\Rules\RuleTemplateService;
use App\Automation\Domain\Rules\ResolvedEmployeeRules;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Workspace\AutomationConfigRecord;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\RollingRulePeriod;
use App\Contracts\Workspace\RollingRulePeriodUnit;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class RuleStudioController extends AbstractController
{
    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private readonly RuleTemplateService $ruleTemplateService,
        private readonly AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
    ) {
    }

    public static function csrfTokenId(FacilityId $facilityId): string
    {
        return 'automation_rule_studio_'.$facilityId->toString();
    }

    #[Route(
        '/facilities/{facilityId}/automation/rule-templates/save',
        name: 'app_automation_rule_template_save',
        methods: ['POST'],
    )]
    public function saveRuleTemplate(string $facilityId, Request $request): JsonResponse
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);

        if (!$this->hasValidCsrf($facility->id, $request)) {
            return $this->jsonNoStore(['error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_FORBIDDEN);
        }

        $payload = $this->decodeJsonBody($request);
        if ($payload === null) {
            return $this->jsonNoStore(['error' => 'Ungueltige JSON-Nutzdaten.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $id = $this->extractOptionalString($payload, 'id');
            $name = $this->extractOptionalString($payload, 'name') ?? '';
            $rawPriority = $this->extractOptionalString($payload, 'priority') ?? RulePriority::Must->value;
            $priority = RulePriority::tryFrom($rawPriority);
            if ($priority === null) {
                throw new \InvalidArgumentException(sprintf('Ungueltige Prioritaet "%s".', $rawPriority));
            }
            $description = $this->extractOptionalString($payload, 'description');
            $blockedWeekdays = $this->extractIntList($payload, 'blockedWeekdays');
            $excludedShiftTypeIds = $this->extractStringList($payload, 'excludedShiftTypeIds');
            $preferredShiftTypeIds = $this->extractStringList($payload, 'preferredShiftTypeIds');
            $preferredWeekdays = $this->extractIntList($payload, 'preferredWeekdays');
            $earliestStartTime = $this->extractOptionalString($payload, 'earliestStartTime');
            $latestEndTime = $this->extractOptionalString($payload, 'latestEndTime');

            $maxShiftTypeId = $this->extractOptionalString($payload, 'maxShiftTypeId');
            $maxShiftCount = $this->extractOptionalInt($payload, 'maxShiftCount');
            $maxShiftPeriod = $this->extractOptionalRollingPeriod($payload, 'maxShiftPeriod');

            $allowSecondaryAreas = null;
            if (array_key_exists('allowSecondaryAreas', $payload) && $payload['allowSecondaryAreas'] !== null) {
                if (!is_bool($payload['allowSecondaryAreas'])) {
                    throw new \InvalidArgumentException('Feld "allowSecondaryAreas" muss ein Wahrheitswert oder null sein.');
                }
                $allowSecondaryAreas = $payload['allowSecondaryAreas'];
            }

            $sortOrder = $this->extractOptionalInt($payload, 'sortOrder');

            $result = $this->ruleTemplateService->saveTemplate(
                facilityId: $facility->id,
                id: $id,
                name: $name,
                priority: $priority,
                description: $description,
                blockedWeekdays: $blockedWeekdays,
                excludedShiftTypeIds: $excludedShiftTypeIds,
                preferredShiftTypeIds: $preferredShiftTypeIds,
                preferredWeekdays: $preferredWeekdays,
                earliestStartTime: $earliestStartTime,
                latestEndTime: $latestEndTime,
                maxShiftTypeId: $maxShiftTypeId,
                maxShiftCount: $maxShiftCount,
                maxShiftPeriod: $maxShiftPeriod,
                allowSecondaryAreas: $allowSecondaryAreas,
                sortOrder: $sortOrder,
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonNoStore(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $shiftTypeNames = $this->loadShiftTypeNames($facility);

        return $this->jsonNoStore([
            'ok' => true,
            'template' => $this->serializeTemplate($result['template'], $shiftTypeNames),
            'templates' => array_map(
                fn (RuleTemplateRecord $tpl): array => $this->serializeTemplate($tpl, $shiftTypeNames),
                $result['templates'],
            ),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/automation/rule-templates/delete',
        name: 'app_automation_rule_template_delete',
        methods: ['POST'],
    )]
    public function deleteRuleTemplate(string $facilityId, Request $request): JsonResponse
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);

        if (!$this->hasValidCsrf($facility->id, $request)) {
            return $this->jsonNoStore(['error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_FORBIDDEN);
        }

        $payload = $this->decodeJsonBody($request);
        if ($payload === null) {
            return $this->jsonNoStore(['error' => 'Ungueltige JSON-Nutzdaten.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $templateId = $this->extractOptionalString($payload, 'id');
            if ($templateId === null) {
                return $this->jsonNoStore(['error' => 'Regelvorlagen-ID fehlt.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $remaining = $this->ruleTemplateService->deleteTemplate($facility->id, $templateId);
        } catch (RuleTemplateNotFoundException $exception) {
            return $this->jsonNoStore(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonNoStore(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $shiftTypeNames = $this->loadShiftTypeNames($facility);

        return $this->jsonNoStore([
            'ok' => true,
            'deletedId' => $templateId,
            'templates' => array_map(
                fn (RuleTemplateRecord $tpl): array => $this->serializeTemplate($tpl, $shiftTypeNames),
                $remaining,
            ),
        ]);
    }

    #[Route(
        '/facilities/{facilityId}/automation/rule-templates/assign',
        name: 'app_automation_rule_template_assign',
        methods: ['POST'],
    )]
    public function assignRuleTemplate(string $facilityId, Request $request): JsonResponse
    {
        return $this->handleStaffTemplateAssignment($facilityId, $request, assign: true);
    }

    #[Route(
        '/facilities/{facilityId}/automation/rule-templates/unassign',
        name: 'app_automation_rule_template_unassign',
        methods: ['POST'],
    )]
    public function unassignRuleTemplate(string $facilityId, Request $request): JsonResponse
    {
        return $this->handleStaffTemplateAssignment($facilityId, $request, assign: false);
    }

    private function handleStaffTemplateAssignment(string $facilityId, Request $request, bool $assign): JsonResponse
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);

        if (!$this->hasValidCsrf($facility->id, $request)) {
            return $this->jsonNoStore(['error' => 'Ungueltiges CSRF-Token.'], Response::HTTP_FORBIDDEN);
        }

        $payload = $this->decodeJsonBody($request);
        if ($payload === null) {
            return $this->jsonNoStore(['error' => 'Ungueltige JSON-Nutzdaten.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $rawStaffId = $this->extractOptionalString($payload, 'staffId');
            $templateId = $this->extractOptionalString($payload, 'templateId');
            if ($rawStaffId === null || $templateId === null) {
                return $this->jsonNoStore(['error' => 'Mitarbeiter-ID und Regelvorlagen-ID sind erforderlich.'], Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $staffId = StaffId::fromString($rawStaffId);
            $resolved = $assign
                ? $this->ruleTemplateService->assignTemplateToStaff($facility->id, $actor, $staffId, $templateId)
                : $this->ruleTemplateService->unassignTemplateFromStaff($facility->id, $actor, $staffId, $templateId);
        } catch (AutomationAccessDeniedException $exception) {
            return $this->jsonNoStore(['error' => $exception->getMessage()], Response::HTTP_FORBIDDEN);
        } catch (RuleTemplateNotFoundException $exception) {
            return $this->jsonNoStore(['error' => $exception->getMessage()], Response::HTTP_NOT_FOUND);
        } catch (WorkspaceNotLoadedException $exception) {
            return $this->jsonNoStore(['error' => $exception->getMessage()], Response::HTTP_CONFLICT);
        } catch (\InvalidArgumentException $exception) {
            return $this->jsonNoStore(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $shiftTypeNames = $this->loadShiftTypeNames($facility);

        return $this->jsonNoStore($this->serializeResolvedStaffRules($rawStaffId, $templateId, $resolved, $shiftTypeNames));
    }

    /**
     * @param array<string, string> $shiftTypeNames
     *
     * @return array<string, mixed>
     */
    private function serializeTemplate(RuleTemplateRecord $template, array $shiftTypeNames): array
    {
        return array_merge($template->toArray(), [
            'priorityLabel' => $template->priority->shortLabel(),
            'priorityFullLabel' => $template->priority->fullLabel(),
            'summary' => $template->summarizeGerman($shiftTypeNames),
        ]);
    }

    /**
     * @param array<string, string> $shiftTypeNames
     *
     * @return array<string, mixed>
     */
    private function serializeResolvedStaffRules(
        string $staffId,
        string $templateId,
        ResolvedEmployeeRules $resolved,
        array $shiftTypeNames,
    ): array {
        return [
            'ok' => true,
            'staffId' => $staffId,
            'templateId' => $templateId,
            'assignedTemplateIds' => $resolved->effectiveProfile->assignedRuleTemplateIds,
            'appliedTemplates' => array_map(
                fn (RuleTemplateRecord $tpl): array => $this->serializeTemplate($tpl, $shiftTypeNames),
                $resolved->appliedTemplates,
            ),
            'customRuleSummaries' => $resolved->customRuleSummaries,
            'effectiveSummaryLines' => $resolved->effectiveSummaryLines,
            'conflicts' => $resolved->conflicts,
            'hasCustomRules' => $resolved->hasCustomRules,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function loadShiftTypeNames(FacilitySummary $facility): array
    {
        $snapshot = $this->workspaceRepository->load($facility->id, $facility->planningYear);
        $config = ($snapshot !== null && $snapshot->automationConfig !== null)
            ? $snapshot->automationConfig
            : AutomationConfigRecord::withDefaultShiftTypes();
        $names = [];
        foreach ($config->shiftTypes as $shiftType) {
            $names[$shiftType->id] = $shiftType->name;
        }

        return $names;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function jsonNoStore(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($data, $status);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * @return array{0: FacilitySummary, 1: AuthenticatedActorInterface, 2: FacilityAccessSubject}
     */
    private function resolveFacilityAndRequireView(string $rawFacilityId): array
    {
        $facilityId = $this->parseFacilityId($rawFacilityId);
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        $subject = FacilityAccessSubject::forFacility($facilityId, $facility?->carrierId);

        $this->denyAccessUnlessGranted(Permission::FacilityView->value, $subject);

        $actor = $this->actorProvider->requireCurrentActor();
        if (!$this->accessPolicy->canViewAutomation($actor)) {
            throw $this->createAccessDeniedException('Kein Zugriff auf das Regel-Studio.');
        }

        if ($facility === null) {
            throw new NotFoundHttpException('Einrichtung wurde nicht gefunden.');
        }

        return [$facility, $actor, $subject];
    }

    /**
     * @return array{0: FacilitySummary, 1: AuthenticatedActorInterface}
     */
    private function resolveFacilityAndRequireFacilityRuleWrite(string $rawFacilityId): array
    {
        [$facility, $actor, $subject] = $this->resolveFacilityAndRequireView($rawFacilityId);

        $this->denyAccessUnlessGranted(Permission::ScheduleEdit->value, $subject);
        if (!$this->accessPolicy->canManageFacilityRules($actor)) {
            throw $this->createAccessDeniedException('Fuer einrichtungsweite Regelvorlagen ist einrichtungsweiter Planungszugriff erforderlich.');
        }

        return [$facility, $actor];
    }

    /**
     * @return array{0: FacilitySummary, 1: AuthenticatedActorInterface}
     */
    private function resolveFacilityAndRequireApplyWrite(string $rawFacilityId): array
    {
        [$facility, $actor, $subject] = $this->resolveFacilityAndRequireView($rawFacilityId);

        if (!$this->accessPolicy->canApplyAutomation($actor)) {
            throw $this->createAccessDeniedException('Keine Schreibberechtigung fuer Mitarbeiter-Regeln.');
        }

        $hasVoterGrant = $this->isGranted(Permission::ScheduleEdit->value, $subject);
        if (!$hasVoterGrant) {
            foreach ($actor->getAllowedAreaIds() as $allowedAreaId) {
                if ($this->isGranted(Permission::ScheduleEdit->value, FacilityAccessSubject::forArea($facility->id, $allowedAreaId, $facility->carrierId))) {
                    $hasVoterGrant = true;
                    break;
                }
            }
        }

        if (!$hasVoterGrant) {
            throw $this->createAccessDeniedException('Keine Bearbeitungsberechtigung fuer diese Einrichtung.');
        }

        return [$facility, $actor];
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
     * @param array<string, mixed> $payload
     */
    private function extractOptionalString(array $payload, string $key): ?string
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

    /**
     * @param array<string, mixed> $payload
     */
    private function extractOptionalInt(array $payload, string $key): ?int
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
            return null;
        }

        if (is_int($payload[$key])) {
            return $payload[$key];
        }

        if (is_string($payload[$key]) && preg_match('/^-?\d+$/', trim($payload[$key])) === 1) {
            return (int) trim($payload[$key]);
        }

        throw new \InvalidArgumentException(sprintf('Feld "%s" muss eine Ganzzahl sein.', $key));
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<int>
     */
    private function extractIntList(array $payload, string $key): array
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            return [];
        }
        if (!is_array($payload[$key])) {
            throw new \InvalidArgumentException(sprintf('Feld "%s" muss eine Liste sein.', $key));
        }
        $result = [];
        foreach ($payload[$key] as $item) {
            if (is_int($item)) {
                $result[] = $item;
            } elseif (is_string($item) && ctype_digit(trim($item))) {
                $result[] = (int) trim($item);
            } else {
                throw new \InvalidArgumentException(sprintf('Feld "%s" darf nur Ganzzahlen enthalten.', $key));
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function extractStringList(array $payload, string $key): array
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            return [];
        }
        if (!is_array($payload[$key])) {
            throw new \InvalidArgumentException(sprintf('Feld "%s" muss eine Liste sein.', $key));
        }
        $result = [];
        foreach ($payload[$key] as $item) {
            if (!is_string($item)) {
                throw new \InvalidArgumentException(sprintf('Feld "%s" darf nur Texte enthalten.', $key));
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $result[] = $trimmed;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function extractOptionalRollingPeriod(array $payload, string $key): ?RollingRulePeriod
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            return null;
        }
        if (!is_array($payload[$key])) {
            throw new \InvalidArgumentException(sprintf('Feld "%s" muss ein Zeitraum-Objekt sein.', $key));
        }

        $rawVal = $payload[$key]['value'] ?? null;
        $rawUnit = $payload[$key]['unit'] ?? null;

        if ($rawVal === null || $rawVal === '') {
            return null;
        }

        if (is_string($rawVal) && preg_match('/^-?\d+$/', trim($rawVal)) === 1) {
            $val = (int) trim($rawVal);
        } elseif (is_int($rawVal)) {
            $val = $rawVal;
        } else {
            throw new \InvalidArgumentException('Zeitraum-Wert muss eine Ganzzahl sein.');
        }

        if (!is_string($rawUnit)) {
            throw new \InvalidArgumentException('Zeiteinheit fehlt.');
        }

        $unit = RollingRulePeriodUnit::tryFrom(trim($rawUnit));
        if ($unit === null) {
            throw new \InvalidArgumentException(sprintf('Ungueltige Zeiteinheit "%s".', $rawUnit));
        }

        return new RollingRulePeriod($val, $unit);
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.', previous: $e);
        }
    }
}
