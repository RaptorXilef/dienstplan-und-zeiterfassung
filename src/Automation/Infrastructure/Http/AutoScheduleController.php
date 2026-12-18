<?php

declare(strict_types=1);

namespace App\Automation\Infrastructure\Http;

use App\Automation\Application\AutomationAccessDeniedException;
use App\Automation\Application\AutomationAccessPolicy;
use App\Automation\Application\AutoSchedule\AdoptAutoScheduleDraftCommand;
use App\Automation\Application\AutoSchedule\AdoptAutoScheduleDraftHandler;
use App\Automation\Application\AutoSchedule\AutoScheduleDraftStoreInterface;
use App\Automation\Application\AutoSchedule\DeleteEmployeeSchedulingProfileHandler;
use App\Automation\Application\AutoSchedule\GenerateAutoScheduleDraftCommand;
use App\Automation\Application\AutoSchedule\GenerateAutoScheduleDraftHandler;
use App\Automation\Application\AutoSchedule\LoadAutoScheduleViewHandler;
use App\Automation\Application\AutoSchedule\SaveEmployeeSchedulingProfileCommand;
use App\Automation\Application\AutoSchedule\SaveEmployeeSchedulingProfileHandler;
use App\Automation\Application\AutoSchedule\SaveFairnessPolicyCommand;
use App\Automation\Application\AutoSchedule\SaveFairnessPolicyHandler;
use App\Automation\Domain\ApplyConflictMode;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityStorageMode;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\CurrentActorProviderInterface;
use App\Contracts\Security\FacilityAccessSubject;
use App\Contracts\Security\Permission;
use App\Contracts\Workspace\EmployeeShiftAllowanceRecord;
use App\Contracts\Workspace\WorkspaceNotLoadedException;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\StaffId;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final class AutoScheduleController extends AbstractController
{
    /** @var array<int, string> */
    private const array WEEKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
    ];

    /** @var array<int, string> */
    private const array ALL_WEEKDAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    public function __construct(
        private readonly CurrentActorProviderInterface $actorProvider,
        private readonly FacilityDirectoryInterface $facilityDirectory,
        private readonly SaveFairnessPolicyHandler $saveFairnessPolicyHandler,
        private readonly SaveEmployeeSchedulingProfileHandler $saveProfileHandler,
        private readonly DeleteEmployeeSchedulingProfileHandler $deleteProfileHandler,
        private readonly LoadAutoScheduleViewHandler $loadViewHandler,
        private readonly GenerateAutoScheduleDraftHandler $generateDraftHandler,
        private readonly AdoptAutoScheduleDraftHandler $adoptDraftHandler,
        private readonly AutoScheduleDraftStoreInterface $draftStore,
        private readonly AutomationAccessPolicy $accessPolicy = new AutomationAccessPolicy(),
    ) {
    }

    #[Route('/facilities/{facilityId}/automation/fairness-policy/save', name: 'app_automation_fairness_policy_save', methods: ['POST'])]
    public function saveFairnessPolicy(string $facilityId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireFacilityRuleWrite($facilityId);
        $this->assertValidCsrfToken('automation_fairness_save_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $this->saveFairnessPolicyHandler->handle(new SaveFairnessPolicyCommand(
                facilityId: $facility->id,
                defaultTargetLateShiftsPerWeek: $this->parseRequiredNonNegativeInt($request->request->getString('default_target_late_shifts_per_week', '1'), 'Standard-Ziel Spaetdienste/Woche'),
                defaultMaxLateShiftsPerWeek: $this->parseRequiredNonNegativeInt($request->request->getString('default_max_late_shifts_per_week', '2'), 'Standard-Max Spaetdienste/Woche'),
                maxFridayLateShiftsPerRollingWeeks: $this->parseRequiredNonNegativeInt($request->request->getString('max_friday_late_shifts_per_rolling_weeks', '1'), 'Max. Freitags-Spaetdienste'),
                fridayLateShiftRollingWindowWeeks: $this->parseRequiredNonNegativeInt($request->request->getString('friday_late_shift_rolling_window_weeks', '4'), 'Rollierendes Fenster (Wochen)'),
                earlyShiftTypeCode: $request->request->getString('early_shift_type_code', 'fruehdienst'),
                lateShiftTypeCode: $request->request->getString('late_shift_type_code', 'spaetdienst'),
                lateGapShiftTypeCode: $request->request->getString('late_gap_shift_type_code', 'spaetschicht'),
                enforceMinRestPeriod: $request->request->getBoolean('enforce_min_rest_period', false),
                enforceMaxDailyWorkTime: $request->request->getBoolean('enforce_max_daily_work_time', false),
                defaultMaxLateShiftsPerMonth: $this->parseOptionalNonNegativeInt($request->request->getString('default_max_late_shifts_per_month', ''), 'Standard-Max Spaetdienste/Monat'),
                defaultMaxLateShiftsPerWeekdayInMonth: $this->parseWeekdayMonthlyCapMap($request->request->all('default_max_late_shifts_per_weekday'), 'Standard-Max Spaetdienste/Wochentag im Monat'),
            ));
            $this->addFlash('success', 'Fairness- und Ruhezeit-Regeln wurden gespeichert.');
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', [
            'facilityId' => $facility->id->toString(),
            '_fragment' => 'fairness-policy',
        ]);
    }

    #[Route('/facilities/{facilityId}/automation/employee-profiles/save', name: 'app_automation_employee_profile_save', methods: ['POST'])]
    public function saveEmployeeProfile(string $facilityId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_profile_save_'.$facility->id->toString(), $request->request->getString('_token'));

        try {
            $staffId = StaffId::fromString(trim($request->request->getString('staff_id')));
            $allowedWeekdays = $this->parseIntList($request->request->all('allowed_weekdays'));
            $preferredStart = trim($request->request->getString('preferred_start'));
            $allowances = $this->extractShiftAllowances($request);

            $this->saveProfileHandler->handle(new SaveEmployeeSchedulingProfileCommand(
                facilityId: $facility->id,
                actor: $actor,
                staffId: $staffId,
                autoScheduleEnabled: $request->request->getBoolean('auto_schedule_enabled', false),
                allowedWeekdays: $allowedWeekdays,
                earliestStartTime: $request->request->getString('earliest_start', '06:15'),
                latestEndTime: $request->request->getString('latest_end', '17:30'),
                preferredStartTime: $preferredStart !== '' ? $preferredStart : null,
                allowSecondaryAreas: $request->request->getBoolean('allow_secondary_areas', false),
                shiftAllowances: $allowances,
            ));
            $this->addFlash('success', 'Mitarbeiter-Planungsprofil wurde gespeichert.');
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', [
            'facilityId' => $facility->id->toString(),
            '_fragment' => 'employee-profiles',
        ]);
    }

    #[Route('/facilities/{facilityId}/automation/employee-profiles/{staffId}/delete', name: 'app_automation_employee_profile_delete', methods: ['POST'])]
    public function deleteEmployeeProfile(string $facilityId, string $staffId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_profile_delete_'.$staffId, $request->request->getString('_token'));

        try {
            $this->deleteProfileHandler->handle($facility->id, $actor, StaffId::fromString($staffId));
            $this->addFlash('success', 'Mitarbeiter-Planungsprofil wurde auf Einrichtungs-Standard zurueckgesetzt.');
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('app_automation_index', [
            'facilityId' => $facility->id->toString(),
            '_fragment' => 'employee-profiles',
        ]);
    }

    #[Route('/facilities/{facilityId}/automation/auto-schedule', name: 'app_automation_auto_schedule', methods: ['GET'])]
    public function index(string $facilityId, Request $request): Response
    {
        [$facility, $actor, $subject] = $this->resolveFacilityAndRequireApplyWriteWithSubject($facilityId);

        $rawWeek = trim($request->query->getString('week'));
        $requestedWeek = ($rawWeek !== '' && ctype_digit($rawWeek)) ? (int) $rawWeek : null;
        $rawDraftId = trim($request->query->getString('draft'));

        $pageView = $this->loadViewHandler->handle(
            facilityId: $facility->id,
            actor: $actor,
            requestedWeek: $requestedWeek,
            requestedDraftId: $rawDraftId !== '' ? $rawDraftId : null,
        );

        $canAccessWorkspace = $this->isGranted(Permission::FacilitySwitchStorageMode->value, $subject)
            || $this->isGranted(Permission::StaffCreate->value, $subject)
            || $this->isGranted(Permission::StaffEdit->value, $subject)
            || $this->accessPolicy->canApplyAutomation($actor);

        return $this->render('automation/auto_schedule.html.twig', [
            'view' => $pageView,
            'isFileZipMode' => $facility->storageMode === FacilityStorageMode::FileZip,
            'weekdayLabels' => self::WEEKDAY_LABELS,
            'allWeekdayLabels' => self::ALL_WEEKDAY_LABELS,
            'conflictModes' => ApplyConflictMode::cases(),
            'canAccessWorkspace' => $canAccessWorkspace,
        ]);
    }

    #[Route('/facilities/{facilityId}/automation/auto-schedule/generate', name: 'app_automation_auto_schedule_generate', methods: ['POST'])]
    public function generateDraft(string $facilityId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_auto_schedule_generate_'.$facility->id->toString(), $request->request->getString('_token'));

        $fromWeek = $request->request->getInt('from_week', 1);
        $toWeek = $request->request->getInt('to_week', $fromWeek);
        $conflictMode = ApplyConflictMode::tryFrom(trim($request->request->getString('conflict_mode')))
            ?? ApplyConflictMode::PreserveAbsencesAndExisting;
        $includeWeekend = $request->request->getBoolean('include_weekend', false);
        $variationSeed = max(0, $request->request->getInt('variation_seed', 0));

        try {
            $storedDraft = $this->generateDraftHandler->handle(new GenerateAutoScheduleDraftCommand(
                facilityId: $facility->id,
                actor: $actor,
                fromWeek: $fromWeek,
                toWeek: $toWeek,
                conflictMode: $conflictMode,
                includeWeekend: $includeWeekend,
                variationSeed: $variationSeed,
                replaceAutoGenerated: true,
            ));

            $this->addFlash('success', sprintf(
                'Dienstplan-Vorschlag #%d fuer KW %d%s berechnet (%d Dienste geplant, noch nicht im Dienstplan gespeichert).',
                $storedDraft->variationSeed + 1,
                $storedDraft->fromWeek,
                $storedDraft->toWeek > $storedDraft->fromWeek ? '-'.$storedDraft->toWeek : '',
                $storedDraft->diagnostics->assignedShifts,
            ));

            return $this->redirectToRoute('app_automation_auto_schedule', [
                'facilityId' => $facility->id->toString(),
                'draft' => $storedDraft->draftId,
            ]);
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_automation_auto_schedule', [
                'facilityId' => $facility->id->toString(),
                'week' => max(1, $fromWeek),
            ]);
        }
    }

    #[Route('/facilities/{facilityId}/automation/auto-schedule/{draftId}/adopt', name: 'app_automation_auto_schedule_adopt', methods: ['POST'])]
    public function adoptDraft(string $facilityId, string $draftId, Request $request): Response
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_auto_schedule_adopt_'.$draftId, $request->request->getString('_token'));

        try {
            $adopted = $this->adoptDraftHandler->handle(new AdoptAutoScheduleDraftCommand(
                facilityId: $facility->id,
                actor: $actor,
                draftId: $draftId,
            ));

            $this->addFlash('success', sprintf(
                'Auto-Planer-Entwurf fuer KW %d%s uebernommen (%d Dienste gespeichert, %d Abwesenheiten geschuetzt, %d bestehende Schichten erhalten).',
                $adopted->fromWeek,
                $adopted->toWeek > $adopted->fromWeek ? '-'.$adopted->toWeek : '',
                $adopted->assignedShifts,
                $adopted->preservedAbsences,
                $adopted->preservedExistingShifts,
            ));

            return $this->redirectToRoute('app_schedule_week', [
                'facilityId' => $facility->id->toString(),
                'year' => $adopted->planningYear,
                'week' => $adopted->fromWeek,
            ]);
        } catch (AutomationAccessDeniedException $exception) {
            throw $this->createAccessDeniedException($exception->getMessage());
        } catch (\InvalidArgumentException|WorkspaceNotLoadedException $exception) {
            $this->addFlash('error', $exception->getMessage());

            return $this->redirectToRoute('app_automation_auto_schedule', [
                'facilityId' => $facility->id->toString(),
            ]);
        }
    }

    #[Route('/facilities/{facilityId}/automation/auto-schedule/{draftId}/discard', name: 'app_automation_auto_schedule_discard', methods: ['POST'])]
    public function discardDraft(string $facilityId, string $draftId, Request $request): Response
    {
        [$facility] = $this->resolveFacilityAndRequireApplyWrite($facilityId);
        $this->assertValidCsrfToken('automation_auto_schedule_discard_'.$draftId, $request->request->getString('_token'));

        $this->draftStore->delete($facility->id, $facility->planningYear, $draftId);
        $this->addFlash('success', 'Auto-Planer-Entwurf wurde verworfen.');

        return $this->redirectToRoute('app_automation_auto_schedule', [
            'facilityId' => $facility->id->toString(),
        ]);
    }

    /**
     * @return list<EmployeeShiftAllowanceRecord>
     */
    private function extractShiftAllowances(Request $request): array
    {
        $enabledRaw = $request->request->all('allowance_enabled');
        $allowedDaysRaw = $request->request->all('allowance_allowed_weekdays');
        $preferredDaysRaw = $request->request->all('allowance_preferred_weekdays');
        $minRaw = $request->request->all('allowance_min');
        $targetRaw = $request->request->all('allowance_target');
        $maxRaw = $request->request->all('allowance_max');
        $maxPerMonthRaw = $request->request->all('allowance_max_per_month');
        $maxPerWeekdayRaw = $request->request->all('allowance_max_per_weekday');

        $allowances = [];
        foreach ($enabledRaw as $shiftTypeId => $enabledFlag) {
            if (!is_string($shiftTypeId) || trim($shiftTypeId) === '' || !$enabledFlag) {
                continue;
            }

            $allowedList = is_array($allowedDaysRaw[$shiftTypeId] ?? null)
                ? $this->parseIntList($allowedDaysRaw[$shiftTypeId])
                : [];
            $preferredList = is_array($preferredDaysRaw[$shiftTypeId] ?? null)
                ? $this->parseIntList($preferredDaysRaw[$shiftTypeId])
                : [];

            $minVal = $this->parseRequiredNonNegativeInt(is_scalar($minRaw[$shiftTypeId] ?? null) ? (string) $minRaw[$shiftTypeId] : '0', 'Min/Woche');
            $targetVal = $this->parseRequiredNonNegativeInt(is_scalar($targetRaw[$shiftTypeId] ?? null) ? (string) $targetRaw[$shiftTypeId] : '0', 'Ziel/Woche');
            $maxVal = $this->parseRequiredNonNegativeInt(is_scalar($maxRaw[$shiftTypeId] ?? null) ? (string) $maxRaw[$shiftTypeId] : '5', 'Max/Woche');
            $maxMonthVal = $this->parseOptionalNonNegativeInt(is_scalar($maxPerMonthRaw[$shiftTypeId] ?? null) ? (string) $maxPerMonthRaw[$shiftTypeId] : '', 'Max/Monat');
            $maxWeekdayMap = is_array($maxPerWeekdayRaw[$shiftTypeId] ?? null)
                ? $this->parseWeekdayMonthlyCapMap($maxPerWeekdayRaw[$shiftTypeId], 'Max/Wochentag im Monat')
                : [];

            $allowances[] = new EmployeeShiftAllowanceRecord(
                shiftTypeId: $shiftTypeId,
                allowedWeekdays: $allowedList,
                preferredWeekdays: $preferredList,
                minPerWeek: $minVal,
                targetPerWeek: $targetVal,
                maxPerWeek: $maxVal,
                maxPerMonth: $maxMonthVal,
                maxPerWeekdayInMonth: $maxWeekdayMap,
            );
        }

        return $allowances;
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
            throw $this->createAccessDeniedException('Fuer einrichtungsweite Fairness-Regeln ist einrichtungsweiter Planungszugriff erforderlich.');
        }

        return [$facility, $actor];
    }

    /**
     * @return array{0: FacilitySummary, 1: AuthenticatedActorInterface}
     */
    private function resolveFacilityAndRequireApplyWrite(string $rawFacilityId): array
    {
        [$facility, $actor] = $this->resolveFacilityAndRequireApplyWriteWithSubject($rawFacilityId);

        return [$facility, $actor];
    }

    /**
     * @return array{0: FacilitySummary, 1: AuthenticatedActorInterface, 2: FacilityAccessSubject}
     */
    private function resolveFacilityAndRequireApplyWriteWithSubject(string $rawFacilityId): array
    {
        [$facility, $actor, $subject] = $this->resolveFacilityAndRequireView($rawFacilityId);

        if (!$this->accessPolicy->canApplyAutomation($actor)) {
            throw $this->createAccessDeniedException('Keine Schreibberechtigung fuer den Auto-Planer.');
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

        return [$facility, $actor, $subject];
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

        return $this->parseRequiredNonNegativeInt($trimmed, $label);
    }

    /**
     * @param array<array-key, mixed> $rawMap
     *
     * @return array<int, int>
     */
    private function parseWeekdayMonthlyCapMap(array $rawMap, string $label): array
    {
        $result = [];
        foreach ($rawMap as $dayKey => $rawValue) {
            if (!is_int($dayKey) && !ctype_digit($dayKey)) {
                continue;
            }
            $day = (int) $dayKey;
            if ($day < 1 || $day > 5 || !is_scalar($rawValue)) {
                continue;
            }
            $trimmed = trim((string) $rawValue);
            if ($trimmed === '') {
                continue;
            }
            $result[$day] = $this->parseRequiredNonNegativeInt($trimmed, sprintf('%s (%s)', $label, self::WEEKDAY_LABELS[$day]));
        }

        return $result;
    }

    private function parseFacilityId(string $id): FacilityId
    {
        try {
            return FacilityId::fromString($id);
        } catch (\InvalidArgumentException) {
            throw new NotFoundHttpException('Ungueltige Einrichtungs-ID.');
        }
    }

    private function assertValidCsrfToken(string $tokenId, string $token): void
    {
        if (!$this->isCsrfTokenValid($tokenId, $token)) {
            throw new BadRequestHttpException('Ungueltiges CSRF-Token.');
        }
    }
}
