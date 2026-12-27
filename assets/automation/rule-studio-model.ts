export type RollingPeriodUnit = 'days' | 'weeks' | 'months';
export type RulePriority = 'must' | 'should';

export interface RollingPeriod {
  value: number;
  unit: RollingPeriodUnit;
}

export interface RuleTemplateItem {
  id: string;
  name: string;
  priority: RulePriority;
  priorityLabel: string;
  priorityFullLabel: string;
  description: string | null;
  blockedWeekdays: readonly number[];
  excludedShiftTypeIds: readonly string[];
  preferredShiftTypeIds: readonly string[];
  preferredWeekdays: readonly number[];
  earliestStartTime: string | null;
  latestEndTime: string | null;
  maxShiftTypeId: string | null;
  maxShiftCount: number | null;
  maxShiftPeriod: RollingPeriod | null;
  allowSecondaryAreas: boolean | null;
  sortOrder: number;
  summary: string;
}

export interface RuleTemplateDraft {
  priority: RulePriority;
  blockedWeekdays: readonly number[];
  excludedShiftTypeIds: readonly string[];
  preferredShiftTypeIds: readonly string[];
  preferredWeekdays: readonly number[];
  earliestStartTime: string | null;
  latestEndTime: string | null;
  maxShiftTypeId: string | null;
  maxShiftCount: number | null;
  maxShiftPeriod: RollingPeriod | null;
  allowSecondaryAreas: boolean | null;
}

export interface EmployeeCardMeta {
  staffId: string;
  name: string;
  areaId: string;
  areaName: string;
  hasCustomRules: boolean;
  assignedTemplateIds: readonly string[];
  assignedPriorities: readonly RulePriority[];
  summaryText: string;
}

export interface EmployeeFilterCriteria {
  query: string;
  areaId: string;
  priority: 'all' | RulePriority;
  onlyCustom: boolean;
}

export type StudioDragPayload =
  { type: 'assign'; templateId: string } | { type: 'unassign'; staffId: string; templateId: string };

const WEEKDAY_SHORT: Record<number, string> = {
  1: 'Mo',
  2: 'Di',
  3: 'Mi',
  4: 'Do',
  5: 'Fr',
  6: 'Sa',
  7: 'So',
};

const WEEKDAY_LONG: Record<number, string> = {
  1: 'Montag',
  2: 'Dienstag',
  3: 'Mittwoch',
  4: 'Donnerstag',
  5: 'Freitag',
  6: 'Samstag',
  7: 'Sonntag',
};

function rollingPeriodMaxValue(unit: RollingPeriodUnit): number {
  if (unit === 'days') {
    return 365;
  }
  if (unit === 'weeks') {
    return 52;
  }
  return 12;
}

export function formatRollingPeriodGerman(value: number, unit: RollingPeriodUnit): string {
  if (unit === 'days') {
    return `${value} ${value === 1 ? 'Tag' : 'Tage'}`;
  }
  if (unit === 'weeks') {
    return `${value} ${value === 1 ? 'Woche' : 'Wochen'}`;
  }
  return `${value} ${value === 1 ? 'Monat' : 'Monate'}`;
}

export function validateRollingPeriod(value: number, unit: RollingPeriodUnit): string | null {
  if (!Number.isInteger(value)) {
    return 'Zeitraum-Zahl muss eine Ganzzahl sein.';
  }
  const max = rollingPeriodMaxValue(unit);
  if (value < 1 || value > max) {
    const plural = unit === 'days' ? 'Tage' : unit === 'weeks' ? 'Wochen' : 'Monate';
    return `Zeitraum fuer ${plural} muss zwischen 1 und ${max} liegen.`;
  }
  return null;
}

export function summarizeRuleTemplateGerman(
  draft: RuleTemplateDraft,
  shiftTypeNamesById: Readonly<Record<string, string>>
): string {
  const parts: string[] = [];

  if (draft.excludedShiftTypeIds.length > 0) {
    const names = draft.excludedShiftTypeIds.map((id) => shiftTypeNamesById[id] ?? id);
    parts.push(`Kein ${names.join(', ')}`);
  }

  if (draft.maxShiftTypeId && draft.maxShiftCount !== null && draft.maxShiftPeriod !== null) {
    const shiftLabel = shiftTypeNamesById[draft.maxShiftTypeId] ?? draft.maxShiftTypeId;
    const periodText = formatRollingPeriodGerman(draft.maxShiftPeriod.value, draft.maxShiftPeriod.unit);
    parts.push(`Hoechstens ${draft.maxShiftCount}x ${shiftLabel} in ${periodText}`);
  }

  if (draft.blockedWeekdays.length > 0) {
    const sorted = [...draft.blockedWeekdays].sort((a, b) => a - b);
    if (sorted.length === 1 && sorted[0] !== undefined) {
      const longName = WEEKDAY_LONG[sorted[0]] ?? String(sorted[0]);
      parts.push(draft.priority === 'must' ? `${longName} frei (nicht einplanen)` : `${longName} moeglichst frei`);
    } else {
      const labels = sorted.map((d) => WEEKDAY_SHORT[d] ?? String(d));
      parts.push(
        draft.priority === 'must' ? `${labels.join(', ')} nicht einplanen` : `${labels.join(', ')} moeglichst frei`
      );
    }
  }

  if (draft.earliestStartTime && draft.latestEndTime) {
    parts.push(`Arbeitszeit ${draft.earliestStartTime}-${draft.latestEndTime} Uhr`);
  } else if (draft.earliestStartTime) {
    parts.push(`Fruehestens ab ${draft.earliestStartTime} Uhr`);
  } else if (draft.latestEndTime) {
    parts.push(`Spaetestens bis ${draft.latestEndTime} Uhr`);
  }

  if (draft.preferredShiftTypeIds.length > 0) {
    const names = draft.preferredShiftTypeIds.map((id) => shiftTypeNamesById[id] ?? id);
    parts.push(`Bevorzugt ${names.join(', ')}`);
  }

  if (draft.preferredWeekdays.length > 0) {
    const sorted = [...draft.preferredWeekdays].sort((a, b) => a - b);
    const labels = sorted.map((d) => WEEKDAY_SHORT[d] ?? String(d));
    parts.push(`Bevorzugt ${labels.join(', ')}`);
  }

  if (draft.allowSecondaryAreas === false) {
    parts.push('Keine Ausleihe in Zweitbereiche');
  } else if (draft.allowSecondaryAreas === true) {
    parts.push('Ausleihe in Zweitbereiche erlaubt');
  }

  return parts.length > 0 ? parts.join(' | ') : 'Noch keine Regelwirkung ausgewaehlt.';
}

export function canAssignTemplateToStaff(assignedTemplateIds: readonly string[], templateId: string): boolean {
  const trimmed = templateId.trim();
  if (trimmed === '') {
    return false;
  }
  return !assignedTemplateIds.includes(trimmed);
}

export function toggleStampTemplate(currentStampTemplateId: string | null, clickedTemplateId: string): string | null {
  const trimmed = clickedTemplateId.trim();
  if (trimmed === '' || currentStampTemplateId === trimmed) {
    return null;
  }
  return trimmed;
}

export function filterEmployeeCards(
  cards: readonly EmployeeCardMeta[],
  criteria: EmployeeFilterCriteria
): readonly string[] {
  const normalizedQuery = criteria.query.trim().toLowerCase();
  const normalizedArea = criteria.areaId.trim();
  const matched: string[] = [];

  for (const card of cards) {
    if (normalizedArea !== '' && card.areaId !== normalizedArea) {
      continue;
    }

    if (criteria.onlyCustom && !card.hasCustomRules) {
      continue;
    }

    if (criteria.priority !== 'all' && !card.assignedPriorities.includes(criteria.priority)) {
      continue;
    }

    if (normalizedQuery !== '') {
      const haystack = `${card.name} ${card.areaName} ${card.summaryText}`.toLowerCase();
      if (!haystack.includes(normalizedQuery)) {
        continue;
      }
    }

    matched.push(card.staffId);
  }

  return matched;
}

export function serializeDragPayload(payload: StudioDragPayload): string {
  return JSON.stringify(payload);
}

export function parseDragPayload(raw: string): StudioDragPayload | null {
  if (raw.trim() === '') {
    return null;
  }

  try {
    const parsed: unknown = JSON.parse(raw);
    if (typeof parsed !== 'object' || parsed === null) {
      return null;
    }

    const record = parsed as Record<string, unknown>;
    if (record.type === 'assign' && typeof record.templateId === 'string' && record.templateId.trim() !== '') {
      return { type: 'assign', templateId: record.templateId.trim() };
    }

    if (
      record.type === 'unassign' &&
      typeof record.staffId === 'string' &&
      record.staffId.trim() !== '' &&
      typeof record.templateId === 'string' &&
      record.templateId.trim() !== ''
    ) {
      return {
        type: 'unassign',
        staffId: record.staffId.trim(),
        templateId: record.templateId.trim(),
      };
    }

    return null;
  } catch {
    return null;
  }
}
