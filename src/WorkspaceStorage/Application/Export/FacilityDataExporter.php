<?php

declare(strict_types=1);

namespace App\WorkspaceStorage\Application\Export;

use App\Contracts\AbsenceRequests\AbsenceRequestsExportProviderInterface;
use App\Contracts\Facility\CustomKitaRoleDefinition;
use App\Contracts\Facility\CustomQualificationDefinition;
use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Facility\FacilityDirectoryInterface;
use App\Contracts\Facility\FacilityExportPasswordProviderInterface;
use App\Contracts\Facility\FacilitySummary;
use App\Contracts\Reporting\AnnualSummaryExportProviderInterface;
use App\Contracts\Security\AuthenticatedActorInterface;
use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecurityAuditRecorderInterface;
use App\Contracts\ShiftPlanning\ShiftChangeExportProviderInterface;
use App\Contracts\TimeTracking\TimeTrackingExportProviderInterface;
use App\Contracts\Workspace\MultiYearWorkspaceCatalogInterface;
use App\Contracts\Workspace\OvertimeCreditRecord;
use App\Contracts\Workspace\OvertimeCreditRepositoryInterface;
use App\Contracts\Workspace\PlanningWorkspaceRepositoryInterface;
use App\Contracts\Workspace\RuleTemplateRecord;
use App\Contracts\Workspace\ShiftTimeTemplateRecord;
use App\Contracts\Workspace\WorkspaceSnapshot;
use App\SharedKernel\Domain\ClockInterface;
use App\SharedKernel\Domain\FacilityId;
use App\SharedKernel\Domain\ScheduleCodeDefinition;
use App\SharedKernel\Domain\Security\ExportPasswordPolicy;
use App\SharedKernel\Domain\Security\FacilityExportMode;
use App\WorkspaceStorage\Infrastructure\Archive\WorkspaceSnapshotSerializer;
use App\WorkspaceStorage\Infrastructure\Export\EncryptedZipArchiveBuilder;

final readonly class FacilityDataExporter
{
    public function __construct(
        private FacilityDirectoryInterface $facilityDirectory,
        private FacilityExportPasswordProviderInterface $passwordProvider,
        private SecretEncryptorInterface $secretEncryptor,
        private PlanningWorkspaceRepositoryInterface $workspaceRepository,
        private MultiYearWorkspaceCatalogInterface $workspaceCatalog,
        private OvertimeCreditRepositoryInterface $overtimeCreditRepository,
        private TimeTrackingExportProviderInterface $timeTrackingExportProvider,
        private AbsenceRequestsExportProviderInterface $absenceRequestsExportProvider,
        private ShiftChangeExportProviderInterface $shiftChangeExportProvider,
        private AnnualSummaryExportProviderInterface $annualSummaryExportProvider,
        private WorkspaceSnapshotSerializer $snapshotSerializer,
        private EncryptedZipArchiveBuilder $zipBuilder,
        private SecurityAuditRecorderInterface $auditRecorder,
        private ClockInterface $clock,
    ) {
    }

    public function export(
        FacilityExportRequest $request,
        AuthenticatedActorInterface $actor,
    ): FacilityExportResult {
        $facility = $this->facilityDirectory->findSummaryById($request->facilityId);
        if ($facility === null) {
            throw new \InvalidArgumentException('Einrichtung wurde nicht gefunden.');
        }

        $encryptedPasswords = $this->passwordProvider->getEncryptedPasswords($request->facilityId);
        $facilityPlainPassword = ($encryptedPasswords->facilityEncrypted !== null && $encryptedPasswords->facilityEncrypted !== '')
            ? $this->secretEncryptor->decrypt($encryptedPasswords->facilityEncrypted)
            : null;
        $carrierPlainPassword = ($encryptedPasswords->carrierEncrypted !== null && $encryptedPasswords->carrierEncrypted !== '')
            ? $this->secretEncryptor->decrypt($encryptedPasswords->carrierEncrypted)
            : null;

        $passwordResolution = ExportPasswordPolicy::resolveForExport(
            mode: $request->mode,
            oneTimePassword: $request->oneTimePassword,
            oneTimePasswordConfirmation: $request->oneTimePasswordConfirmation,
            facilityPassword: $facilityPlainPassword,
            carrierPassword: $carrierPlainPassword,
        );

        $exportedAt = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));

        $payloadBundle = match ($request->mode) {
            FacilityExportMode::FullFacility => $this->buildFullFacilityPayload($facility, $request, $exportedAt),
            FacilityExportMode::SingleEmployee => $this->buildSingleEmployeePayload($facility, $request, $exportedAt),
            FacilityExportMode::AnnualSummaries => $this->buildAnnualSummariesPayload($facility, $request, $exportedAt),
        };

        $zipBinary = $this->zipBuilder->build(
            jsonPayloadsByPath: $payloadBundle['files'],
            manifestMetadata: $payloadBundle['manifest'],
            password: $passwordResolution->password,
        );

        $filename = $this->buildFilename($facility, $request->mode, $exportedAt);

        $this->auditRecorder->recordAuditEvent(
            actor: $actor,
            action: 'facility.data_exported',
            targetType: 'facility',
            targetId: $facility->id->toString(),
            metadata: array_merge(
                [
                    'facility_name' => $facility->name,
                    'export_mode' => $request->mode->value,
                    'password_source' => $passwordResolution->source->value,
                    'exported_at' => $exportedAt->format(\DateTimeInterface::ATOM),
                    'filename' => $filename,
                ],
                $payloadBundle['auditScope'],
            ),
        );

        return new FacilityExportResult(
            zipBinary: $zipBinary,
            filename: $filename,
        );
    }

    /**
     * Collects all unique staff members across available years of a facility for UI dropdowns.
     *
     * @return list<array{id: string, displayName: string, personnelNumber: ?string}>
     */
    public function listFacilityStaffOptions(FacilityId $facilityId): array
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return [];
        }

        $years = $this->resolveAllAvailableYears($facility);
        /** @var array<string, array{id: string, displayName: string, personnelNumber: ?string}> $staffById */
        $staffById = [];

        foreach ($years as $year) {
            $snapshot = $this->workspaceRepository->load($facilityId, $year);
            if ($snapshot === null) {
                continue;
            }

            foreach ($snapshot->staffMembers as $member) {
                $idString = $member->id->toString();
                $staffById[$idString] = [
                    'id' => $idString,
                    'displayName' => $member->displayName,
                    'personnelNumber' => $member->personnelNumber,
                ];
            }
        }

        $list = array_values($staffById);
        usort(
            $list,
            static fn (array $left, array $right): int => strcasecmp($left['displayName'], $right['displayName']),
        );

        return $list;
    }

    /**
     * @return list<int>
     */
    public function listAvailableYears(FacilityId $facilityId): array
    {
        $facility = $this->facilityDirectory->findSummaryById($facilityId);
        if ($facility === null) {
            return [];
        }

        return $this->resolveAllAvailableYears($facility);
    }

    /**
     * @return array{
     *     files: array<string, mixed>,
     *     manifest: array<string, mixed>,
     *     auditScope: array<string, mixed>,
     * }
     */
    private function buildFullFacilityPayload(
        FacilitySummary $facility,
        FacilityExportRequest $request,
        \DateTimeImmutable $exportedAt,
    ): array {
        $availableYears = $this->resolveAllAvailableYears($facility);
        $includedYears = $this->resolveSelectedYears($availableYears, $request->selectedYears, $request->allYears);

        $areas = $this->facilityDirectory->findAreasByFacilityId($facility->id);
        /** @var array<string, mixed> $files */
        $files = [];
        /** @var array<string, array<string, mixed>> $staffById */
        $staffById = [];
        /** @var array<int, array<string, mixed>> $automationByYear */
        $automationByYear = [];

        foreach ($includedYears as $year) {
            $snapshot = $this->workspaceRepository->load($facility->id, $year);
            if ($snapshot === null) {
                continue;
            }

            $serialized = $this->snapshotSerializer->toArray($snapshot);

            $files[sprintf('schedules/%04d.json', $year)] = [
                'facility_id' => $facility->id->toString(),
                'planning_year' => $year,
                'weeks' => $serialized['weeks'] ?? [],
            ];

            if (($serialized['automation'] ?? null) !== null) {
                $automationByYear[$year] = $serialized['automation'];
            }

            /** @var list<array<string, mixed>> $serializedStaff */
            $serializedStaff = is_array($serialized['staff_members'] ?? null) ? $serialized['staff_members'] : [];
            foreach ($serializedStaff as $staffItem) {
                $id = is_string($staffItem['id'] ?? null) ? $staffItem['id'] : '';
                if ($id === '') {
                    continue;
                }
                if (!isset($staffById[$id])) {
                    $staffById[$id] = $staffItem;
                    $staffById[$id]['years'] = [$year];
                } else {
                    /** @var list<int> $existingYears */
                    $existingYears = is_array($staffById[$id]['years'] ?? null) ? $staffById[$id]['years'] : [];
                    $existingYears[] = $year;
                    $staffById[$id] = array_merge($staffItem, ['years' => array_values(array_unique($existingYears))]);
                }
            }
        }

        $files['facility.json'] = [
            'facility_id' => $facility->id->toString(),
            'name' => $facility->name,
            'type' => $facility->type,
            'type_label' => $facility->typeLabel,
            'carrier_id' => $facility->carrierId?->toString(),
            'planning_year' => $facility->planningYear,
            'break_calculation_setting' => $facility->breakCalculationSetting->value,
            'default_view_detail_level' => $facility->defaultViewDetailLevel,
            'time_tracking_enabled' => $facility->timeTrackingEnabled,
            'overtime_calculation_source' => $facility->overtimeCalculationSource->value,
            'auto_approve_hourly_overtime_reduction' => $facility->autoApproveHourlyOvertimeReduction,
            'punch_deviation_prompt_threshold_minutes' => $facility->punchDeviationPromptThresholdMinutes,
            'break_grace_period_minutes' => $facility->breakGracePeriodMinutes,
            'alert_window_days' => $facility->alertWindowDays,
            'break_warning_alert_threshold_count' => $facility->breakWarningAlertThresholdCount,
            'spontaneous_overtime_alert_threshold_minutes' => $facility->spontaneousOvertimeAlertThresholdMinutes,
            'default_team_presence_filter' => $facility->defaultTeamPresenceFilter,
            'employees_can_view_team_schedule' => $facility->employeesCanViewTeamSchedule,
            'employees_can_view_live_presence' => $facility->employeesCanViewLivePresence,
            'kiosk_card_sort_order' => $facility->kioskCardSortOrder,
            'kiosk_pin_retention_days' => $facility->kioskPinRetentionDays,
            'kiosk_code' => $facility->kioskCode,
            'annual_summary_cutoff_date' => [
                'month' => $facility->annualSummaryCutoffDate->month,
                'day' => $facility->annualSummaryCutoffDate->day,
                'is_overridden' => $facility->annualSummaryCutoffIsOverridden,
                'label' => $facility->annualSummaryCutoffDate->formatShortDescription(),
            ],
            'schedule_publish_email_scope' => [
                'effective' => $facility->effectiveSchedulePublishEmailScope->value,
                'carrier_default' => $facility->carrierSchedulePublishEmailScope?->value,
                'allow_facility_override' => $facility->allowFacilityScheduleEmailScopeOverride,
                'is_overridden' => $facility->isSchedulePublishEmailScopeOverridden,
            ],
            'areas' => array_map(
                static fn (FacilityAreaSummary $area): array => [
                    'id' => $area->id->toString(),
                    'name' => $area->name,
                    'sort_order' => $area->sortOrder,
                ],
                $areas,
            ),
            'keyword_color_groups' => $facility->keywordColorGroups,
            'custom_qualifications' => array_map(
                static fn (CustomQualificationDefinition $item): array => [
                    'code' => $item->code,
                    'name' => $item->name,
                    'default_counts_as_qualified_specialist' => $item->defaultCountsAsQualifiedSpecialist,
                ],
                $facility->customQualifications,
            ),
            'custom_kita_roles' => array_map(
                static fn (CustomKitaRoleDefinition $item): array => [
                    'code' => $item->code,
                    'name' => $item->name,
                ],
                $facility->customKitaRoles,
            ),
            'schedule_code_templates' => [
                'carrier' => array_map($this->serializeScheduleCode(...), $facility->carrierScheduleCodes),
                'facility' => array_map($this->serializeScheduleCode(...), $facility->facilityScheduleCodes),
            ],
            'shift_time_templates' => array_map(
                static fn (ShiftTimeTemplateRecord $template): array => $template->toArray(),
                $facility->shiftTimeTemplates,
            ),
            'rule_templates' => array_map(
                static fn (RuleTemplateRecord $template): array => $template->toArray(),
                $facility->ruleTemplates,
            ),
            'automation_by_year' => $automationByYear,
        ];

        $files['staff.json'] = [
            'facility_id' => $facility->id->toString(),
            'included_years' => $includedYears,
            'staff_members' => array_values($staffById),
        ];

        $minYear = min($includedYears);
        $maxYear = max($includedYears);
        $fromIso = $request->allYears ? null : sprintf('%04d-01-01', $minYear);
        $toIso = $request->allYears ? null : sprintf('%04d-12-31', $maxYear);

        $credits = $this->overtimeCreditRepository->findByFacility($facility->id, $fromIso, $toIso);
        $files['overtime_credits.json'] = [
            'facility_id' => $facility->id->toString(),
            'credits' => array_map($this->serializeOvertimeCredit(...), $credits),
        ];

        $files['time_tracking.json'] = array_merge(
            ['facility_id' => $facility->id->toString()],
            $this->timeTrackingExportProvider->exportForFacility($facility->id, null, $fromIso, $toIso),
        );

        $absencePayload = $this->absenceRequestsExportProvider->exportForFacility($facility->id, null, $fromIso, $toIso);
        $absencePayload['shift_swaps'] = $this->shiftChangeExportProvider->exportForFacility($facility->id, null, $fromIso, $toIso);
        $files['absence_requests.json'] = array_merge(
            ['facility_id' => $facility->id->toString()],
            $absencePayload,
        );

        return [
            'files' => $files,
            'manifest' => [
                'exported_at' => $exportedAt->format(\DateTimeInterface::ATOM),
                'export_mode' => FacilityExportMode::FullFacility->value,
                'facility_id' => $facility->id->toString(),
                'facility_name' => $facility->name,
                'included_years' => $includedYears,
            ],
            'auditScope' => [
                'included_years' => $includedYears,
                'all_years' => $request->allYears,
            ],
        ];
    }

    /**
     * @return array{
     *     files: array<string, mixed>,
     *     manifest: array<string, mixed>,
     *     auditScope: array<string, mixed>,
     * }
     */
    private function buildSingleEmployeePayload(
        FacilitySummary $facility,
        FacilityExportRequest $request,
        \DateTimeImmutable $exportedAt,
    ): array {
        if ($request->staffId === null) {
            throw new \InvalidArgumentException('Bitte einen Mitarbeitenden fuer den DSGVO-Einzeldatenexport auswaehlen.');
        }

        $fromDateIso = $this->validateIsoDate($request->fromDateIso, 'Startdatum (von)');
        $toDateIso = $this->validateIsoDate($request->toDateIso, 'Enddatum (bis)');
        if ($fromDateIso > $toDateIso) {
            throw new \InvalidArgumentException('Das Startdatum (von) darf nicht nach dem Enddatum (bis) liegen.');
        }

        $targetStaffIdString = $request->staffId->toString();
        $availableYears = $this->resolveAllAvailableYears($facility);

        $fromYear = (int) substr($fromDateIso, 0, 4);
        $toYear = (int) substr($toDateIso, 0, 4);

        /** @var ?array<string, mixed> $employeeMasterData */
        $employeeMasterData = null;
        /** @var array<int, array<string, mixed>> $employeeYearSnapshots */
        $employeeYearSnapshots = [];
        /** @var array<string, array<string, mixed>> $scheduleDaysByDate */
        $scheduleDaysByDate = [];

        foreach ($availableYears as $year) {
            $snapshot = $this->workspaceRepository->load($facility->id, $year);
            if ($snapshot === null) {
                continue;
            }

            $serialized = $this->snapshotSerializer->toArray($snapshot);

            /** @var list<array<string, mixed>> $serializedStaff */
            $serializedStaff = is_array($serialized['staff_members'] ?? null) ? $serialized['staff_members'] : [];
            foreach ($serializedStaff as $staffItem) {
                if (($staffItem['id'] ?? null) === $targetStaffIdString) {
                    $employeeMasterData = $staffItem;
                    $employeeYearSnapshots[$year] = $staffItem;
                    break;
                }
            }

            if ($year < $fromYear - 1 || $year > $toYear + 1) {
                continue;
            }

            /** @var list<array<string, mixed>> $weeks */
            $weeks = is_array($serialized['weeks'] ?? null) ? $serialized['weeks'] : [];
            foreach ($weeks as $week) {
                $weekNumber = is_int($week['week_number'] ?? null) ? $week['week_number'] : 0;
                if ($weekNumber < 1 || $weekNumber > 53) {
                    continue;
                }

                /** @var list<array<string, mixed>> $rows */
                $rows = is_array($week['employee_rows'] ?? null) ? $week['employee_rows'] : [];
                foreach ($rows as $row) {
                    if (($row['staff_id'] ?? null) !== $targetStaffIdString) {
                        continue;
                    }

                    /** @var array<int|string, array<string, mixed>> $days */
                    $days = is_array($row['days'] ?? null) ? $row['days'] : [];
                    foreach ($days as $dayOfWeekKey => $dayData) {
                        $dayOfWeek = (int) $dayOfWeekKey;
                        if ($dayOfWeek < 1 || $dayOfWeek > 7) {
                            continue;
                        }

                        $dateIso = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
                            ->setISODate($year, $weekNumber, $dayOfWeek)
                            ->format('Y-m-d');

                        if ($dateIso < $fromDateIso || $dateIso > $toDateIso) {
                            continue;
                        }

                        $scheduleDaysByDate[$dateIso] = [
                            'date' => $dateIso,
                            'iso_year' => $year,
                            'iso_week' => $weekNumber,
                            'day_of_week' => $dayOfWeek,
                            'published_at' => $week['published_at'] ?? null,
                            'entry' => $dayData,
                        ];
                    }
                }
            }
        }

        if ($employeeMasterData === null) {
            throw new \InvalidArgumentException('Ausgewaehlter Mitarbeitender wurde in dieser Einrichtung nicht gefunden.');
        }

        ksort($scheduleDaysByDate);

        $credits = $this->overtimeCreditRepository->findByFacility(
            $facility->id,
            $fromDateIso,
            $toDateIso,
            $request->staffId,
        );

        $timeTracking = $this->timeTrackingExportProvider->exportForFacility(
            $facility->id,
            $request->staffId,
            $fromDateIso,
            $toDateIso,
        );

        $absenceData = $this->absenceRequestsExportProvider->exportForFacility(
            $facility->id,
            $request->staffId,
            $fromDateIso,
            $toDateIso,
        );
        $absenceData['shift_swaps'] = $this->shiftChangeExportProvider->exportForFacility(
            $facility->id,
            $request->staffId,
            $fromDateIso,
            $toDateIso,
        );

        $files = [
            'employee.json' => [
                'facility_id' => $facility->id->toString(),
                'facility_name' => $facility->name,
                'staff_id' => $targetStaffIdString,
                'from_date' => $fromDateIso,
                'to_date' => $toDateIso,
                'profile' => $employeeMasterData,
                'yearly_snapshots' => $employeeYearSnapshots,
            ],
            'schedule.json' => [
                'facility_id' => $facility->id->toString(),
                'staff_id' => $targetStaffIdString,
                'from_date' => $fromDateIso,
                'to_date' => $toDateIso,
                'days' => array_values($scheduleDaysByDate),
            ],
            'time_tracking.json' => array_merge(
                [
                    'facility_id' => $facility->id->toString(),
                    'staff_id' => $targetStaffIdString,
                    'from_date' => $fromDateIso,
                    'to_date' => $toDateIso,
                ],
                $timeTracking,
            ),
            'overtime_credits.json' => [
                'facility_id' => $facility->id->toString(),
                'staff_id' => $targetStaffIdString,
                'from_date' => $fromDateIso,
                'to_date' => $toDateIso,
                'credits' => array_map($this->serializeOvertimeCredit(...), $credits),
            ],
            'absence_requests.json' => array_merge(
                [
                    'facility_id' => $facility->id->toString(),
                    'staff_id' => $targetStaffIdString,
                    'from_date' => $fromDateIso,
                    'to_date' => $toDateIso,
                ],
                $absenceData,
            ),
        ];

        return [
            'files' => $files,
            'manifest' => [
                'exported_at' => $exportedAt->format(\DateTimeInterface::ATOM),
                'export_mode' => FacilityExportMode::SingleEmployee->value,
                'facility_id' => $facility->id->toString(),
                'facility_name' => $facility->name,
                'staff_id' => $targetStaffIdString,
                'from_date' => $fromDateIso,
                'to_date' => $toDateIso,
            ],
            'auditScope' => [
                'staff_id' => $targetStaffIdString,
                'from_date' => $fromDateIso,
                'to_date' => $toDateIso,
            ],
        ];
    }

    /**
     * @return array{
     *     files: array<string, mixed>,
     *     manifest: array<string, mixed>,
     *     auditScope: array<string, mixed>,
     * }
     */
    private function buildAnnualSummariesPayload(
        FacilitySummary $facility,
        FacilityExportRequest $request,
        \DateTimeImmutable $exportedAt,
    ): array {
        $availableYears = $this->resolveAllAvailableYears($facility);
        $selectedEndYears = $this->resolveSelectedYears($availableYears, $request->selectedYears, $request->allYears);

        $summariesByPeriodKey = $this->annualSummaryExportProvider->buildAnnualSummaries($facility->id, $selectedEndYears);
        if ($summariesByPeriodKey === []) {
            throw new \InvalidArgumentException('Fuer die ausgewaehlten Jahre/Perioden konnten keine Jahreszusammenfassungen erzeugt werden.');
        }

        $files = [];
        $includedPeriods = [];
        foreach ($summariesByPeriodKey as $safePeriodKey => $summaryPayload) {
            $files[sprintf('annual_summaries/%s.json', $safePeriodKey)] = $summaryPayload;
            $includedPeriods[] = $safePeriodKey;
        }

        return [
            'files' => $files,
            'manifest' => [
                'exported_at' => $exportedAt->format(\DateTimeInterface::ATOM),
                'export_mode' => FacilityExportMode::AnnualSummaries->value,
                'facility_id' => $facility->id->toString(),
                'facility_name' => $facility->name,
                'annual_summary_cutoff_date' => [
                    'month' => $facility->annualSummaryCutoffDate->month,
                    'day' => $facility->annualSummaryCutoffDate->day,
                    'label' => $facility->annualSummaryCutoffDate->formatShortDescription(),
                ],
                'included_periods' => $includedPeriods,
            ],
            'auditScope' => [
                'included_years' => $selectedEndYears,
                'included_periods' => $includedPeriods,
            ],
        ];
    }

    /**
     * @return non-empty-list<int>
     */
    private function resolveAllAvailableYears(FacilitySummary $facility): array
    {
        $years = $this->workspaceCatalog->listAvailableYears($facility->id);
        $years[] = $facility->planningYear;
        $years = array_values(array_unique($years));
        sort($years);

        return $years;
    }

    /**
     * @param non-empty-list<int> $availableYears
     * @param list<int>           $requestedYears
     *
     * @return non-empty-list<int>
     */
    private function resolveSelectedYears(array $availableYears, array $requestedYears, bool $allYears): array
    {
        if ($allYears || $requestedYears === []) {
            return $availableYears;
        }

        $filtered = [];
        foreach ($requestedYears as $year) {
            if ($year >= WorkspaceSnapshot::MIN_PLANNING_YEAR && $year <= WorkspaceSnapshot::MAX_PLANNING_YEAR) {
                $filtered[$year] = $year;
            }
        }

        if ($filtered === []) {
            throw new \InvalidArgumentException('Bitte mindestens ein gueltiges Jahr fuer den Export auswaehlen.');
        }

        ksort($filtered);

        return array_values($filtered);
    }

    private function validateIsoDate(?string $raw, string $fieldLabel): string
    {
        $trimmed = $raw !== null ? trim($raw) : '';
        if ($trimmed === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            throw new \InvalidArgumentException(sprintf('Bitte ein gueltiges %s im Format JJJJ-MM-TT angeben.', $fieldLabel));
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed, new \DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed) {
            throw new \InvalidArgumentException(sprintf('Ungueltiges Datum fuer %s.', $fieldLabel));
        }

        return $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeScheduleCode(ScheduleCodeDefinition $template): array
    {
        return [
            'id' => $template->id,
            'code' => $template->code,
            'aliases' => $template->aliases,
            'full_name' => $template->fullName,
            'effect' => $template->effect->value,
            'counter' => $template->counter->value,
            'counter_delta' => $template->counterDelta,
            'absence_fraction' => $template->absenceFraction,
            'is_sensitive' => $template->isSensitive,
            'text_color_hex' => $template->textColorHex,
            'badge_background_hex' => $template->badgeBackgroundHex,
            'sort_order' => $template->sortOrder,
            'is_active' => $template->isActive,
            'requestable_on_absence_hub' => $template->requestableOnAbsenceHub,
            'show_in_annual_summary' => $template->showInAnnualSummary,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeOvertimeCredit(OvertimeCreditRecord $credit): array
    {
        return [
            'id' => $credit->id,
            'staff_id' => $credit->staffId,
            'credit_date' => $credit->creditDate,
            'minutes' => $credit->minutes,
            'reason_preset' => $credit->reasonPreset,
            'reason' => $credit->reason,
            'granted_by_name' => $credit->grantedByName,
            'granted_at' => $credit->grantedAt->format(\DateTimeInterface::ATOM),
            'revoked_at' => $credit->revokedAt?->format(\DateTimeInterface::ATOM),
            'revoked_by_name' => $credit->revokedByName,
            'revocation_reason' => $credit->revocationReason,
            'is_active' => $credit->revokedAt === null,
        ];
    }

    private function buildFilename(
        FacilitySummary $facility,
        FacilityExportMode $mode,
        \DateTimeImmutable $exportedAt,
    ): string {
        $slug = strtolower(trim($facility->name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? 'einrichtung';
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'einrichtung';
        }
        $slug = substr($slug, 0, 48);

        return sprintf(
            'export-%s-%s-%s.zip',
            $slug,
            $mode->filenameSuffix(),
            $exportedAt->format('Ymd-His'),
        );
    }
}
