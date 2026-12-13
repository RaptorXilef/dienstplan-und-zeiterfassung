export interface KeywordColorGroup {
  key: string;
  label: string;
  color: string;
  keywords: string[];
}

interface ShiftBlockDto {
  start: string | null;
  end: string | null;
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
  dayNote: string | null;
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
}

export interface EmployeeWeekDto {
  staffId: string;
  displayName: string;
  areaId: string | null;
  areaName: string | null;
  isMinor: boolean | null;
  isActive: boolean;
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
  overtimeBalanceMinutes: number | null;
  overtimeBalanceFormatted: string | null;
  remainingLeaveDays: number | null;
  remainingAzvDays: number | null;
  remainingRegenerationDays: number | null;
  annualCounters: AnnualCountersDto | null;
  validationErrors: ValidationErrorDto[];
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

export interface ApiErrorResponse {
  error: string;
}

export interface DayDraftPayload {
  dayOfWeek: number;
  block1Start: string | null;
  block1End: string | null;
  block2Start: string | null;
  block2End: string | null;
  dayNote: string | null;
  manualBreakCorrectionMinutes: number;
  manualOvertimeCorrectionDecimal: number;
  manualOvertimeCorrectionMinutes: number;
  weeklyHoursOverride: number | null;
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
}

export interface DayDetailState {
  block2Start: string;
  block2End: string;
  manualBreakCorrectionMinutes: number;
  manualOvertimeCorrectionDecimal: number;
  manualOvertimeCorrectionMinutes: number;
  weeklyHoursOverride: number | null;
}
