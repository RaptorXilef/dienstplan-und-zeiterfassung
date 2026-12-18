export interface KeywordColorGroup {
  key: string;
  label: string;
  color: string;
  keywords: string[];
}

export interface ScheduleCodeBadgeDto {
  code: string;
  fullName: string;
  cssSlug: string;
  effectSummary: string;
  origin: string;
  isSensitive: boolean;
}

export interface ScheduleCodeOptionDto {
  code: string;
  fullName: string;
  label: string;
  effectSummary: string;
  cssSlug: string;
  origin: string;
}

export interface FacilityAreaOption {
  id: string;
  name: string;
}

export interface DayEventTemplateDto {
  id: string;
  code: string;
  name: string;
  countsInGroupCoverage: boolean;
  requiresTargetArea: boolean;
  allowEmployeeSelfEntry: boolean;
  supportsPrivateNote: boolean;
  sortOrder: number;
  isActive: boolean;
}

export interface DayEventDto {
  id: string;
  templateId: string | null;
  code: string;
  title: string;
  start: string | null;
  end: string | null;
  timeRangeFormatted: string | null;
  countsInGroupCoverage: boolean;
  targetAreaId: string | null;
  targetAreaName: string | null;
  note: string | null;
  privateNote: string | null;
  enteredByEmployee: boolean;
  createdByDisplayName: string | null;
  pillLabel: string;
}

export interface DayEventPayload {
  id: string | null;
  templateId: string | null;
  code: string;
  title: string;
  start: string | null;
  end: string | null;
  countsInGroupCoverage: boolean;
  targetAreaId: string | null;
  note: string | null;
  privateNote: string | null;
  enteredByEmployee: boolean;
  createdByDisplayName: string | null;
}

interface ShiftBlockDto {
  start: string | null;
  end: string | null;
}

export interface ShiftBlockPair {
  start: string;
  end: string;
}

interface ValidationErrorDto {
  code: string;
  message: string;
  dayOfWeek: number | null;
  blockNumber: number | null;
}

interface AnnualCountersDto {
  bildungsurlaub: number;
  krank: number;
  kindkrank: number;
  krankMitAttest: number;
  karenztag: number;
}

export interface DayScheduleDto {
  dayOfWeek: number;
  dateIso: string;
  block1: ShiftBlockDto | null;
  block2: ShiftBlockDto | null;
  additionalBlocks: ShiftBlockDto[];
  actualBlock1: ShiftBlockDto | null;
  actualBlock2: ShiftBlockDto | null;
  actualAdditionalBlocks: ShiftBlockDto[];
  actualBreakCorrectionMinutes: number | null;
  actualCorrectionReason: string | null;
  actualRecordedByDisplayName: string | null;
  hasActualCorrection: boolean;
  actualSummaryLabel?: string | null;
  dayNote: string | null;
  timesheetRemarkOverride: string | null;
  colorKey: string | null;
  colorHex: string | null;
  automaticBreakMinutes: number | null;
  manualBreakCorrectionMinutes: number | null;
  totalBreakMinutes: number | null;
  workedMinutes: number | null;
  grossMinutes: number | null;
  netMinutes: number | null;
  netFormatted: string | null;
  manualOvertimeCorrectionDecimal: number | null;
  manualOvertimeCorrectionMinutes: number | null;
  manualOvertimeCorrectionTimeFormatted: string | null;
  weeklyHoursOverride: number | null;
  hasOverrides: boolean;
  isInactiveDay: boolean;
  inactiveReason: string | null;
  isExternalWorkDay: boolean;
  dayEvents: DayEventDto[];
  unpublishedDiffKind?: 'draft' | 'changed' | null;
  unpublishedDiffTooltip?: string | null;
  codeBadges?: ScheduleCodeBadgeDto[];
}

export interface EmployeeWeekDto {
  staffId: string;
  displayName: string;
  shortName: string | null;
  areaId: string | null;
  areaName: string | null;
  isMinor: boolean | null;
  isActive: boolean;
  isWholeWeekInactive: boolean;
  isOwnRow: boolean;
  canEdit: boolean;
  contractWeeklyWorkDays: number | null;
  contractWeeklyHours: number | null;
  weeklyWorkDaysOverride: number | null;
  extraRowVisible: boolean;
  days: Record<string, DayScheduleDto>;
  effectiveWorkdays: number | null;
  weeklyBreakMinutes: number | null;
  weeklyTargetMinutes: number | null;
  weeklyTargetFormatted: string | null;
  weeklyActualMinutes: number | null;
  weeklyActualFormatted: string | null;
  weeklyDeltaMinutes: number | null;
  weeklyDeltaFormatted: string | null;
  weeklyOvertimeCreditMinutes?: number | null;
  weeklyOvertimeCreditFormatted?: string | null;
  remainingPlannableMinutes: number | null;
  remainingPlannableLabel: string | null;
  remainingPlannableStatus: 'under' | 'exact' | 'over' | 'inactive' | null;
  overtimeBalanceMinutes: number | null;
  overtimeBalanceFormatted: string | null;
  remainingLeaveDays: number | null;
  additionalLeaveDays: number | null;
  remainingAzvDays: number | null;
  remainingRegenerationDays: number | null;
  annualCounters: AnnualCountersDto | null;
  validationErrors: ValidationErrorDto[];
}

interface CoverageWindowIssueDto {
  startFormatted: string;
  endFormatted: string;
  observedStaff: number;
  observedQualifiedAdults: number;
  keyHolderCovered: boolean;
  reason: string;
  isHardViolation: boolean;
  summary: string;
}

export interface DayRuleCoverageFindingDto {
  ruleId: string;
  ruleName: string;
  areaId: string | null;
  areaName: string | null;
  scopeLabel: string;
  dayOfWeek: number;
  windowStartFormatted: string;
  windowEndFormatted: string;
  timeRangeLabel: string;
  minStaff: number;
  idealStaff: number | null;
  maxStaff: number | null;
  minQualifiedAdults: number;
  requireKeyHolder: boolean;
  minObservedStaff: number;
  maxObservedStaff: number;
  minObservedQualifiedAdults: number;
  keyHolderCovered: boolean;
  status: 'optimal' | 'below_ideal' | 'violation' | 'holiday_skipped';
  statusLabel: string;
  issues: CoverageWindowIssueDto[];
}

export interface WeekCoverageReportDto {
  weekNumber: number;
  hasActiveRules: boolean;
  overallStatus: 'optimal' | 'below_ideal' | 'violation' | 'holiday_skipped';
  overallStatusLabel: string;
  violationCount: number;
  belowIdealCount: number;
  optimalCount: number;
  holidaySkippedCount: number;
  dayStatuses: Record<string, { status: 'optimal' | 'below_ideal' | 'violation' | 'holiday_skipped'; label: string }>;
  findings: DayRuleCoverageFindingDto[];
}

export interface WeekScheduleDto {
  facilityId: string;
  facilityName: string;
  storageMode: string;
  planningYear: number;
  year: number;
  weekNumber: number;
  weeksInYear: number;
  weekRangeLabel: string;
  workspaceLoaded: boolean;
  isDirty: boolean;
  detailLevel: number;
  maxDetailLevel: number;
  selectedAreaId: string | null;
  canEditAny: boolean;
  canEditFacilityNotices: boolean;
  canEditOvertimeCorrections: boolean;
  hasSensitiveAccess: boolean;
  facilityDayNotices: Record<string, string>;
  keywordColorGroups: KeywordColorGroup[];
  rows: EmployeeWeekDto[];
  coverageReport: WeekCoverageReportDto | null;
  hasWeekendEntries?: boolean;
  showWeekend?: boolean;
  publicationStatus?: 'empty' | 'draft' | 'modified_after_publish' | 'published';
  publicationStatusLabel?: string;
  publicationStatusShortLabel?: string;
  publishedAtFormatted?: string | null;
  changedNoticeDays?: number[];
  unpublishedCellCount?: number;
  usedCodeBadges?: ScheduleCodeBadgeDto[];
  suggestedCodeOptions?: ScheduleCodeOptionDto[];
  codeStyleVersion?: string;
}

export interface PreviewApiResponse {
  ok: true;
  schedule: WeekScheduleDto;
}

export interface SaveApiResponse {
  ok: true;
  saved: true;
  isDirty: boolean;
  schedule: WeekScheduleDto;
}

export interface FillRemainingApiResponse {
  ok: true;
  schedule: WeekScheduleDto;
  assignedShiftsCount: number;
  preservedManualShiftsCount: number;
  preservedAbsencesCount: number;
  diagnosticMessages: string[];
  summaryMessage: string;
}

export interface ApiErrorResponse {
  error: string;
}

export interface DayDraftPayload {
  dayOfWeek: number;
  block1Start: string | null;
  block1End: string | null;
  block2Start: string | null;
  block2End: string | null;
  additionalBlocks: ShiftBlockDto[];
  dayNote: string | null;
  timesheetRemarkOverride: string | null;
  manualBreakCorrectionMinutes: number;
  manualOvertimeCorrectionDecimal: number;
  manualOvertimeCorrectionMinutes: number;
  weeklyHoursOverride: number | null;
  actualBlock1Start: string | null;
  actualBlock1End: string | null;
  actualBlock2Start: string | null;
  actualBlock2End: string | null;
  actualAdditionalBlocks: ShiftBlockDto[];
  actualBreakCorrectionMinutes: number | null;
  actualCorrectionReason: string | null;
  dayEvents: DayEventPayload[];
}

export interface EmployeeRowPayload {
  staffId: string;
  weeklyWorkDaysOverride: number | null;
  extraRowVisible: boolean;
  days: Record<string, DayDraftPayload>;
}

export interface ScheduleRequestPayload {
  facilityDayNotices?: Record<string, string>;
  selectedAreaId: string | null;
  detailLevel: number;
  rows: EmployeeRowPayload[];
  showWeekend?: boolean;
  includeWeekend?: boolean;
}

export interface DayDetailState {
  block1Start: string;
  block1End: string;
  block2Start: string;
  block2End: string;
  additionalBlocks: ShiftBlockPair[];
  dayNote: string;
  timesheetRemarkOverride: string;
  manualBreakCorrectionMinutes: number;
  manualOvertimeCorrectionDecimal: number;
  manualOvertimeCorrectionMinutes: number;
  weeklyHoursOverride: number | null;
  actualBlock1Start: string;
  actualBlock1End: string;
  actualBlock2Start: string;
  actualBlock2End: string;
  actualAdditionalBlocks: ShiftBlockPair[];
  actualBreakCorrectionMinutes: number | null;
  actualCorrectionReason: string;
  dayEvents: DayEventDto[];
}
