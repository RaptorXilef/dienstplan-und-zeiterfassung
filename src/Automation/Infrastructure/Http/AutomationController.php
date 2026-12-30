<?php

declare(strict_types=1);

namespace App\Automation\Infrastructure\Http;

use App\Automation\Application\AutomationAccessDeniedException;
use App\Automation\Application\AutomationAccessPolicy;
use App\Automation\Application\AutomationConfigService;
use App\Automation\Application\DayEventTemplates\DeleteDayEventTemplateHandler;
use App\Automation\Application\DayEventTemplates\RestoreDefaultDayEventTemplatesHandler;
use App\Automation\Application\DayEventTemplates\SaveDayEventTemplateHandler;
use App\Automation\Application\StaffingRuleNotFoundException;
use App\Automation\Domain\ApplyConflictMode;
use App\Automation\Domain\AutomationApplySummary;
use App\Contracts\Automation\AutoPlanningMode;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\FairnessLimitTargetMode;
use App\Contracts\Workspace\RollingRulePeriodUnit;
use App\Contracts\Workspace\RulePriority;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\ShiftTimeTemplateMode;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\Contracts\Workspace\StaffingRuleScopeMode;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\AreaId;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use App\SharedKernel\Domain\TimeOfDay;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class AutomationController extends AbstractController
{
    /** @var array<int, string> */
    private const array WEEKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    /** @var array<int, string> */
    private const array WORKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
    ];

    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly AutomationConfigService $automationService,
        private readonly SaveDayEventTemplateHandler $saveDayEventTemplateHandler,
        private readonly DeleteDayEventTemplateHandler $deleteDayEventTemplateHandler,
        private readonly RestoreDefaultDayEventTemplatesHandler $restoreDefaultDayEventTemplatesHandler,
        private readonly AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
    ) {
    }

    #[Route('/facilities/{facilityId}/automation', name: 'app_automation_index', methods: ['GET'])]
    public function index(string $facilityId, Request $request): Response
    {
        [$facility, $actor, $subject] = $this->resolveFacilityAndRequireView($facilityId);

        $rawWeek = trim($request->query->getString('week'));
        $requestedWeek = ($rawWeek !== '' && ctype_digit($rawWeek)) ? (int) $rawWeek : null;
        $rawStaff = trim($request->query->getString('staff'));

        $hub = $this->automationService->loadHubData(
            facilityId: $facility->id,
            actor: $actor,
            requestedPreviewWeek: $requestedWeek,
            requestedFocusedStaffId: $rawStaff !== '' ? $rawStaff : null,
        );

        if (strtolower(trim($request->query->getString('tab'))) === 'abdeckung') {
            return $this->redirectToRoute('app_schedule_week', [
                'facilityId' => $facility->id->toString(),
                'year' => $hub->facility->planningYear,
                'week' => $hub->previewWeek,
            ]);
        }

        return $this->render('automation/index.html.twig', [
            'hub' => $hub,
            'weekdayLabels' => self::WEEKDAY_LABELS,
            'workdayLabels' => self::WORKDAY_LABELS,
            'conflictModes' => ApplyConflictMode::cases(),
            'planningModes' => AutoPlanningMode::cases(),
            'rollingPeriodUnits' => RollingRulePeriodUnit::cases(),
            'rulePriorities' => RulePriority::cases(),
            'staffingRuleScopeModes' => StaffingRuleScopeMode::cases(),
            'fairnessLimitTargetModes' => FairnessLimitTargetMode::cases(),
            'shiftTimeTemplateModes' => ShiftTimeTemplateMode::cases(),
            'ruleStudioCsrfTokenId' => RuleStudioController::csrfTokenId($facility->id),
            'shiftTimeTemplateCsrfTokenId' => ShiftTimeTemplateRecord::csrfTokenId($facility->id),
            'canViewStaff' => $this->isGranted(Permission::StaffViewPlanningData->value, $subject),
            'canManageSettings' => $this->isGranted(Permission::FacilityManageSettings->value, $subject),
        ]);
    }

    #[Route('/facilities/{facilityId}/automation/shift-types/save', name: 'app_automation_shift_type_save', methods: ['POST'])]
    public function saveShiftType(string $facilityId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_shift_type_save_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $id = trim($request->request->getString('shift_type_id'));
            $this->automationService->saveShiftType(
                facilityId: $facility->id,
                id: $id !== '' ? $id : null,
                code: $request->request->getString('code'),
                name: $request->request->getString('name'),
                startTime: $request->request->getString('start_time'),
                endTime: $request->request->getString('end_time'),
                sortOrder: max(0, $request->request->getInt('sort_order', 0)),
            );
            $this->addFlash('success', 'Schichttyp wurde gespeichert.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'shift-types']);
    }

    #[Route('/facilities/{facilityId}/automation/shift-types/{shiftTypeId}/delete', name: 'app_automation_shift_type_delete', methods: ['POST'])]
    public function deleteShiftType(string $facilityId, string $shiftTypeId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_shift_type_delete_'.$shiftTypeId, $request->request->getString('_token'));

        try {
            $this->automationService->deleteShiftType($facility->id, $shiftTypeId);
            $this->addFlash('success', 'Schichttyp wurde entfernt.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'shift-types']);
    }

    #[Route('/facilities/{facilityId}/automation/shift-types/restore-defaults', name: 'app_automation_shift_type_restore_defaults', methods: ['POST'])]
    public function restoreDefaultShiftTypes(string $facilityId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_shift_type_restore_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $this->automationService->restoreDefaultShiftTypes($facility->id);
            $this->addFlash('success', 'Kita/Hort Standard-Schichttypen wurden wiederhergestellt.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'shift-types']);
    }

    #[Route('/facilities/{facilityId}/automation/event-templates/save', name: 'app_automation_event_template_save', methods: ['POST'])]
    public function saveDayEventTemplate(string $facilityId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_event_template_save_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $id = trim($request->request->getString('template_id'));
            $this->saveDayEventTemplateHandler->handle(
                facilityId: $facility->id,
                id: $id !== '' ? $id : null,
                code: $request->request->getString('code'),
                name: $request->request->getString('name'),
                countsInGroupCoverage: $request->request->getBoolean('counts_in_group_coverage'),
                requiresTargetArea: $request->request->getBoolean('requires_target_area'),
                allowEmployeeSelfEntry: $request->request->getBoolean('allow_employee_self_entry'),
                supportsPrivateNote: $request->request->getBoolean('supports_private_note'),
                sortOrder: max(0, $request->request->getInt('sort_order', 0)),
                isActive: $request->request->getBoolean('is_active', true),
            );
            $this->addFlash('success', 'Tagesereignis-Vorlage wurde gespeichert.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'event-templates']);
    }

    #[Route('/facilities/{facilityId}/automation/event-templates/{templateId}/toggle-self-entry', name: 'app_automation_event_template_toggle_self_entry', methods: ['POST'])]
    public function toggleDayEventTemplateSelfEntry(string $facilityId, string $templateId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_event_template_self_entry_'.$templateId, $request->request->getString('_token'));

        try {
            $updated = $this->saveDayEventTemplateHandler->toggleSelfEntry($facility->id, $templateId);
            $statusText = $updated->allowEmployeeSelfEntry ? 'erlaubt' : 'gesperrt';
            $this->addFlash('success', sprintf('Mitarbeiter-Selbst-Eintragung fuer "%s" wurde auf "%s" gestellt.', $updated->name, $statusText));
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'event-templates']);
    }

    #[Route('/facilities/{facilityId}/automation/event-templates/{templateId}/toggle-active', name: 'app_automation_event_template_toggle_active', methods: ['POST'])]
    public function toggleDayEventTemplateActive(string $facilityId, string $templateId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_event_template_active_'.$templateId, $request->request->getString('_token'));

        try {
            $updated = $this->saveDayEventTemplateHandler->toggleActive($facility->id, $templateId);
            $statusText = $updated->isActive ? 'aktiviert' : 'deaktiviert';
            $this->addFlash('success', sprintf('Tagesereignis-Vorlage "%s" wurde %s.', $updated->name, $statusText));
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'event-templates']);
    }

    #[Route('/facilities/{facilityId}/automation/event-templates/{templateId}/delete', name: 'app_automation_event_template_delete', methods: ['POST'])]
    public function deleteDayEventTemplate(string $facilityId, string $templateId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_event_template_delete_'.$templateId, $request->request->getString('_token'));

        try {
            $this->deleteDayEventTemplateHandler->handle($facility->id, $templateId);
            $this->addFlash('success', 'Tagesereignis-Vorlage wurde entfernt.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'event-templates']);
    }

    #[Route('/facilities/{facilityId}/automation/event-templates/restore-defaults', name: 'app_automation_event_template_restore_defaults', methods: ['POST'])]
    public function restoreDefaultDayEventTemplates(string $facilityId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_event_template_restore_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $this->restoreDefaultDayEventTemplatesHandler->handle($facility->id);
            $this->addFlash('success', 'Standard-Tagesereignis-Vorlagen wurden wiederhergestellt.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'event-templates']);
    }

    #[Route('/facilities/{facilityId}/automation/staffing-rules/save', name: 'app_automation_staffing_rule_save', methods: ['POST'])]
    public function saveStaffingRule(string $facilityId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_rule_save_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $id = trim($request->request->getString('rule_id'));
            $rawScopeMode = trim($request->request->getString('scope_mode'));
            $scopeMode = null;
            if ($rawScopeMode !== '') {
                $scopeMode = StaffingRuleScopeMode::tryFrom($rawScopeMode);
                if ($scopeMode === null) {
                    throw new \InvalidArgumentException(sprintf('Ungueltiger Geltungsbereich "%s".', $rawScopeMode));
                }
            }
            $rawAreaId = trim($request->request->getString('area_id'));
            $areaId = ($scopeMode === null || $scopeMode === StaffingRuleScopeMode::Area) && $rawAreaId !== ''
                ? AreaId::fromString($rawAreaId)
                : null;
            $weekdays = $this->parseIntList($request->request->all('weekdays'));
            $shiftTypeId = trim($request->request->getString('shift_type_id'));
            $startTime = trim($request->request->getString('start_time'));
            $endTime = trim($request->request->getString('end_time'));

            $this->automationService->saveStaffingRule(
                facilityId: $facility->id,
                id: $id !== '' ? $id : null,
                name: $request->request->getString('name'),
                areaId: $areaId,
                weekdays: $weekdays,
                shiftTypeId: $shiftTypeId !== '' ? $shiftTypeId : null,
                startTime: $startTime !== '' ? $startTime : null,
                endTime: $endTime !== '' ? $endTime : null,
                minStaff: $this->parseRequiredNonNegativeInt($request->request->getString('min_staff'), 'Mindestbesetzung'),
                idealStaff: $this->parseOptionalNonNegativeInt($request->request->getString('ideal_staff'), 'Idealbesetzung'),
                maxStaff: $this->parseOptionalNonNegativeInt($request->request->getString('max_staff'), 'Hoechstbesetzung'),
                minQualifiedAdults: $this->parseRequiredNonNegativeInt($request->request->getString('min_qualified_adults', '0'), 'Mind. Fach-/Ergaenzungskraefte'),
                requireKeyHolder: $request->request->getBoolean('require_key_holder', false),
                isActive: $request->request->getBoolean('is_active', true),
                scopeMode: $scopeMode,
            );
            $this->addFlash('success', 'Besetzungsregel wurde gespeichert.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'staffing-rules']);
    }

    #[Route('/facilities/{facilityId}/automation/staffing-rules/{ruleId}/update', name: 'app_automation_staffing_rule_update', methods: ['POST'])]
    public function updateStaffingRule(string $facilityId, string $ruleId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_rule_update_'.$ruleId, $request->request->getString('_token'));

        try {
            $rawScopeMode = trim($request->request->getString('scope_mode'));
            $scopeMode = null;
            if ($rawScopeMode !== '') {
                $scopeMode = StaffingRuleScopeMode::tryFrom($rawScopeMode);
                if ($scopeMode === null) {
                    throw new \InvalidArgumentException(sprintf('Ungueltiger Geltungsbereich "%s".', $rawScopeMode));
                }
            }
            $rawAreaId = trim($request->request->getString('area_id'));
            $areaId = ($scopeMode === null || $scopeMode === StaffingRuleScopeMode::Area) && $rawAreaId !== ''
                ? AreaId::fromString($rawAreaId)
                : null;
            $weekdays = $this->parseIntList($request->request->all('weekdays'));
            $shiftTypeId = trim($request->request->getString('shift_type_id'));
            $startTime = trim($request->request->getString('start_time'));
            $endTime = trim($request->request->getString('end_time'));

            $this->automationService->updateStaffingRule(
                facilityId: $facility->id,
                ruleId: $ruleId,
                name: $request->request->getString('name'),
                areaId: $areaId,
                weekdays: $weekdays,
                shiftTypeId: $shiftTypeId !== '' ? $shiftTypeId : null,
                startTime: $startTime !== '' ? $startTime : null,
                endTime: $endTime !== '' ? $endTime : null,
                minStaff: $this->parseRequiredNonNegativeInt($request->request->getString('min_staff'), 'Mindestbesetzung'),
                idealStaff: $this->parseOptionalNonNegativeInt($request->request->getString('ideal_staff'), 'Idealbesetzung'),
                maxStaff: $this->parseOptionalNonNegativeInt($request->request->getString('max_staff'), 'Hoechstbesetzung'),
                minQualifiedAdults: $this->parseRequiredNonNegativeInt($request->request->getString('min_qualified_adults', '0'), 'Mind. Fach-/Ergaenzungskraefte'),
                requireKeyHolder: $request->request->getBoolean('require_key_holder', false),
                isActive: $request->request->getBoolean('is_active', false),
                scopeMode: $scopeMode,
            );
            $this->addFlash('success', 'Besetzungsregel aktualisiert.');
        } catch (StaffingRuleNotFoundException $exception) {
            throw new NotFoundHttpException($exception->getMessage(), $exception);
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'staffing-rules']);
    }

    #[Route('/facilities/{facilityId}/automation/staffing-rules/{ruleId}/toggle', name: 'app_automation_staffing_rule_toggle', methods: ['POST'])]
    public function toggleStaffingRule(string $facilityId, string $ruleId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_rule_toggle_'.$ruleId, $request->request->getString('_token'));

        try {
            $updated = $this->automationService->toggleStaffingRule($facility->id, $ruleId);
            $this->addFlash('success', sprintf('Besetzungsregel "%s" ist jetzt %s.', $updated->name, $updated->isActive ? 'aktiv' : 'inaktiv'));
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'staffing-rules']);
    }

    #[Route('/facilities/{facilityId}/automation/staffing-rules/{ruleId}/delete', name: 'app_automation_staffing_rule_delete', methods: ['POST'])]
    public function deleteStaffingRule(string $facilityId, string $ruleId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_rule_delete_'.$ruleId, $request->request->getString('_token'));

        try {
            $this->automationService->deleteStaffingRule($facility->id, $ruleId);
            $this->addFlash('success', 'Besetzungsregel wurde entfernt.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'staffing-rules']);
    }

    #[Route('/facilities/{facilityId}/automation/staffing-rules/load-defaults', name: 'app_automation_staffing_rule_load_defaults', methods: ['POST'])]
    public function loadDefaultStaffingRules(string $facilityId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_rule_defaults_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $this->automationService->loadDefaultStaffingRulePreset($facility->id);
            $this->addFlash('success', 'Kita/Hort Standard-Besetzungsregeln wurden geladen.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'staffing-rules']);
    }

    #[Route('/facilities/{facilityId}/automation/templates/save-week', name: 'app_automation_template_save_week', methods: ['POST'])]
    public function saveWeekAsTemplate(string $facilityId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_template_save_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $template = $this->automationService->saveWeekAsTemplate(
                facilityId: $facility->id,
                actor: $actor,
                sourceWeek: $request->request->getInt('source_week', 1),
                name: $request->request->getString('name'),
                description: $request->request->getString('description'),
            );
            $this->addFlash('success', sprintf('Wochenvorlage "%s" (%d Mitarbeiterzeilen) wurde gespeichert.', $template->name, count($template->rows)));
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'week-templates']);
    }

    #[Route('/facilities/{facilityId}/automation/templates/{templateId}/delete', name: 'app_automation_template_delete', methods: ['POST'])]
    public function deleteWeekTemplate(string $facilityId, string $templateId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_template_delete_'.$templateId, $request->request->getString('_token'));

        try {
            $this->automationService->deleteWeekTemplate($facility->id, $templateId);
            $this->addFlash('success', 'Wochenvorlage wurde entfernt.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'week-templates']);
    }

    #[Route('/facilities/{facilityId}/automation/templates/{templateId}/apply', name: 'app_automation_template_apply', methods: ['POST'])]
    public function applyWeekTemplate(string $facilityId, string $templateId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_template_apply_'.$templateId, $request->request->getString('_token'));

        try {
            $conflictMode = $this->parseConflictMode($request->request->getString('conflict_mode'));
            $fromWeek = $request->request->getInt('from_week', 1);
            $toWeek = $request->request->getInt('to_week', $fromWeek);

            $summary = $this->automationService->applyWeekTemplate(
                facilityId: $facility->id,
                actor: $actor,
                templateId: $templateId,
                fromWeek: $fromWeek,
                toWeek: $toWeek,
                conflictMode: $conflictMode,
            );
            $this->flashApplySummary('Wochenvorlage angewendet', $summary);
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', [
            'facilityId' => $facility->id->toString(),
            'week' => $request->request->getInt('from_week', 1),
            '_fragment' => 'week-templates',
        ]);
    }

    #[Route('/facilities/{facilityId}/automation/patterns/save', name: 'app_automation_pattern_save', methods: ['POST'])]
    public function saveRecurringPattern(string $facilityId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_pattern_save_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $id = trim($request->request->getString('pattern_id'));
            $staffId = StaffId::fromString(trim($request->request->getString('staff_id')));
            $days = $this->extractPatternDays($request);

            $this->automationService->saveRecurringPattern(
                facilityId: $facility->id,
                actor: $actor,
                id: $id !== '' ? $id : null,
                name: $request->request->getString('name'),
                staffId: $staffId,
                days: $days,
                isActive: $request->request->getBoolean('is_active', true),
            );
            $this->addFlash('success', 'Wiederkehrendes Muster wurde gespeichert.');
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'recurring-patterns']);
    }

    #[Route('/facilities/{facilityId}/automation/patterns/{patternId}/toggle', name: 'app_automation_pattern_toggle', methods: ['POST'])]
    public function toggleRecurringPattern(string $facilityId, string $patternId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_pattern_toggle_'.$patternId, $request->request->getString('_token'));

        try {
            $updated = $this->automationService->toggleRecurringPattern($facility->id, $actor, $patternId);
            $this->addFlash('success', sprintf('Muster "%s" ist jetzt %s.', $updated->name, $updated->isActive ? 'aktiv' : 'inaktiv'));
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'recurring-patterns']);
    }

    #[Route('/facilities/{facilityId}/automation/patterns/{patternId}/delete', name: 'app_automation_pattern_delete', methods: ['POST'])]
    public function deleteRecurringPattern(string $facilityId, string $patternId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_pattern_delete_'.$patternId, $request->request->getString('_token'));

        try {
            $this->automationService->deleteRecurringPattern($facility->id, $actor, $patternId);
            $this->addFlash('success', 'Wiederkehrendes Muster wurde entfernt.');
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'recurring-patterns']);
    }

    #[Route('/facilities/{facilityId}/automation/patterns/apply', name: 'app_automation_pattern_apply', methods: ['POST'])]
    public function applyRecurringPatterns(string $facilityId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_pattern_apply_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $patternId = trim($request->request->getString('pattern_id'));
            $fromWeek = $request->request->getInt('from_week', 1);
            $toWeek = $request->request->getInt('to_week', $fromWeek);
            $conflictMode = $this->parseConflictMode($request->request->getString('conflict_mode'));

            $summary = $this->automationService->applyRecurringPatterns(
                facilityId: $facility->id,
                actor: $actor,
                patternId: $patternId !== '' ? $patternId : null,
                fromWeek: $fromWeek,
                toWeek: $toWeek,
                conflictMode: $conflictMode,
            );
            $this->flashApplySummary('Wiederkehrende Muster angewendet', $summary);
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', [
            'facilityId' => $facility->id->toString(),
            'week' => $request->request->getInt('from_week', 1),
            '_fragment' => 'recurring-patterns',
        ]);
    }

    #[Route('/facilities/{facilityId}/automation/rotations/save', name: 'app_automation_rotation_save', methods: ['POST'])]
    public function saveRollingRotation(string $facilityId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_rotation_save_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $id = trim($request->request->getString('rotation_id'));
            $shiftTypeId = trim($request->request->getString('shift_type_id'));
            $startTime = trim($request->request->getString('start_time'));
            $endTime = trim($request->request->getString('end_time'));
            $weekdays = $this->parseIntList($request->request->all('weekdays'));
            $participantStaffIds = $this->parseStaffIdList($request->request->all('participant_staff_ids'));

            $this->automationService->saveRollingRotation(
                facilityId: $facility->id,
                actor: $actor,
                id: $id !== '' ? $id : null,
                name: $request->request->getString('name'),
                shiftTypeId: $shiftTypeId !== '' ? $shiftTypeId : null,
                weekdays: $weekdays,
                startTime: $startTime !== '' ? $startTime : null,
                endTime: $endTime !== '' ? $endTime : null,
                dayNote: $request->request->getString('day_note'),
                participantStaffIds: $participantStaffIds,
                anchorWeek: $request->request->getInt('anchor_week', 1),
                rotationIntervalWeeks: $request->request->getInt('rotation_interval_weeks', 1),
                isActive: $request->request->getBoolean('is_active', true),
                anchorYear: $request->request->getInt('anchor_year', $facility->planningYear),
            );
            $this->addFlash('success', 'Rollender Dienst wurde gespeichert.');
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'rolling-rotations']);
    }

    #[Route('/facilities/{facilityId}/automation/planning-mode/save', name: 'app_automation_planning_mode_save', methods: ['POST'])]
    public function saveDefaultPlanningMode(string $facilityId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_planning_mode_save_'.$facility->id->toString(), $request->request->getString('_token'));

        $rawMode = trim($request->request->getString('default_planning_mode'));
        $planningMode = AutoPlanningMode::tryFrom($rawMode);
        if ($planningMode === null) {
            $this->addFlash('error', 'Ungueltiger Standard-Planungsmodus.');

            return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'rolling-rotations']);
        }

        try {
            $saved = $this->automationService->saveDefaultPlanningMode($facility->id, $planningMode);
            $this->addFlash('success', sprintf('Standard-Planungsmodus auf "%s" gestellt.', $saved->label()));
        } catch (WorkspaceNotLoadedException|\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'rolling-rotations']);
    }

    #[Route('/facilities/{facilityId}/automation/rotations/{rotationId}/toggle', name: 'app_automation_rotation_toggle', methods: ['POST'])]
    public function toggleRollingRotation(string $facilityId, string $rotationId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_rotation_toggle_'.$rotationId, $request->request->getString('_token'));

        try {
            $updated = $this->automationService->toggleRollingRotation($facility->id, $actor, $rotationId);
            $this->addFlash('success', sprintf('Rollender Dienst "%s" ist jetzt %s.', $updated->name, $updated->isActive ? 'aktiv' : 'inaktiv'));
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'rolling-rotations']);
    }

    #[Route('/facilities/{facilityId}/automation/rotations/{rotationId}/delete', name: 'app_automation_rotation_delete', methods: ['POST'])]
    public function deleteRollingRotation(string $facilityId, string $rotationId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_rotation_delete_'.$rotationId, $request->request->getString('_token'));

        try {
            $this->automationService->deleteRollingRotation($facility->id, $actor, $rotationId);
            $this->addFlash('success', 'Rollender Dienst wurde entfernt.');
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', ['facilityId' => $facility->id->toString(), '_fragment' => 'rolling-rotations']);
    }

    #[Route('/facilities/{facilityId}/automation/rotations/{rotationId}/apply', name: 'app_automation_rotation_apply', methods: ['POST'])]
    public function applyRollingRotation(string $facilityId, string $rotationId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_rotation_apply_'.$rotationId, $request->request->getString('_token'));

        try {
            $fromWeek = $request->request->getInt('from_week', 1);
            $toWeek = $request->request->getInt('to_week', $fromWeek);
            $conflictMode = $this->parseConflictMode($request->request->getString('conflict_mode'));

            $summary = $this->automationService->applyRollingRotation(
                facilityId: $facility->id,
                actor: $actor,
                rotationId: $rotationId,
                fromWeek: $fromWeek,
                toWeek: $toWeek,
                conflictMode: $conflictMode,
            );
            $this->flashApplySummary('Rollender Dienst angewendet', $summary);
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', [
            'facilityId' => $facility->id->toString(),
            'week' => $request->request->getInt('from_week', 1),
            '_fragment' => 'rolling-rotations',
        ]);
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
            throw $this->createAccessDeniedException('Kein Zugriff auf die Automatisierung.');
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
            throw $this->createAccessDeniedException('Fuer einrichtungsweite Schichttypen und Besetzungsregeln ist einrichtungsweiter Planungszugriff erforderlich.');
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
            throw $this->createAccessDeniedException('Keine Schreibberechtigung fuer Automatisierungs-Vorlagen.');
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

    /**
     * @return array<int, DayEntryRecord>
     */
    private function extractPatternDays(Request $request): array
    {
        $days = [];
        for ($day = 1; $day <= 5; ++$day) {
            $startRaw = trim($request->request->getString(sprintf('day_%d_start', $day)));
            $endRaw = trim($request->request->getString(sprintf('day_%d_end', $day)));
            $noteRaw = trim($request->request->getString(sprintf('day_%d_note', $day)));

            if ($startRaw === '' && $endRaw === '' && $noteRaw === '') {
                continue;
            }

            $block1 = null;
            if ($startRaw !== '' || $endRaw !== '') {
                if ($startRaw === '' || $endRaw === '') {
                    throw new \InvalidArgumentException(sprintf('%s: Start- und Endzeit muessen zusammen angegeben werden.', self::WEEKDAY_LABELS[$day]));
                }
                $start = TimeOfDay::fromString($startRaw);
                $end = TimeOfDay::fromString($endRaw);
                if (!$end->isAfter($start)) {
                    throw new \InvalidArgumentException(sprintf('%s: Endzeit muss nach der Startzeit liegen.', self::WEEKDAY_LABELS[$day]));
                }
                $block1 = new ShiftBlockRecord($start->hour, $start->minute, $end->hour, $end->minute);
            }

            $days[$day] = new DayEntryRecord(
                dayOfWeek: $day,
                block1: $block1,
                dayNote: $noteRaw !== '' ? $noteRaw : null,
            );
        }

        return $days;
    }

    /**
     * @param array<array-key, mixed> $rawValues
     *
     * @return list<int>
     */
    private function parseIntList(array $rawValues): array
    {
        $ints = [];
        foreach ($rawValues as $value) {
            if (is_int($value)) {
                $ints[] = $value;
            } elseif (is_string($value) && ctype_digit(trim($value))) {
                $ints[] = (int) trim($value);
            }
        }

        return $ints;
    }

    /**
     * @param array<array-key, mixed> $rawValues
     *
     * @return list<StaffId>
     */
    private function parseStaffIdList(array $rawValues): array
    {
        $staffIds = [];
        foreach ($rawValues as $value) {
            if (is_string($value) && trim($value) !== '') {
                $staffIds[] = StaffId::fromString(trim($value));
            }
        }

        return $staffIds;
    }

    private function parseRequiredNonNegativeInt(string $raw, string $label): int
    {
        $trimmed = trim($raw);
        if (!ctype_digit($trimmed)) {
            throw new \InvalidArgumentException(sprintf('%s muss eine nicht-negative Ganzzahl sein.', $label));
        }

        return (int) $trimmed;
    }

    private function parseOptionalNonNegativeInt(string $raw, string $label): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return null;
        }

        if (!ctype_digit($trimmed)) {
            throw new \InvalidArgumentException(sprintf('%s muss eine nicht-negative Ganzzahl sein.', $label));
        }

        return (int) $trimmed;
    }

    private function parseConflictMode(string $raw): ApplyConflictMode
    {
        return ApplyConflictMode::tryFrom(trim($raw)) ?? ApplyConflictMode::PreserveAbsencesAndExisting;
    }

    private function flashApplySummary(string $prefix, AutomationApplySummary $summary): void
    {
        $message = sprintf(
            '%s: %d Tage uebernommen, %d Abwesenheiten geschuetzt, %d Feiertage uebersprungen, %d bestehende Schichten erhalten.',
            $prefix,
            $summary->appliedDays,
            $summary->skippedAbsenceDays,
            $summary->skippedHolidayDays,
            $summary->skippedExistingDays,
        );
        if ($summary->skippedOutOfScopeRows > 0) {
            $message .= sprintf(' %d Zeilen ausserhalb Ihres Bereichs uebersprungen.', $summary->skippedOutOfScopeRows);
        }
        $this->addFlash('success', $message);

        foreach ($summary->warnings as $warning) {
            $this->addFlash('error', $warning);
        }
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException $e) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.', previous: $e);
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
