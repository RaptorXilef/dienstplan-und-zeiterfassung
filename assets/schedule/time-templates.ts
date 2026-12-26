import { type BreakMode, completeShiftPair } from './auto-duration.ts';

export type ShiftTimeTemplateMode = 'start_only' | 'end_only' | 'fixed_range';

export type ShiftTimeTemplateScope = 'facility' | 'staff';

export interface ShiftTimeTemplateDto {
  id: string;
  label: string;
  mode: ShiftTimeTemplateMode;
  startTime: string | null;
  endTime: string | null;
  sortOrder: number;
}

export interface ScopedShiftTimeTemplate extends ShiftTimeTemplateDto {
  scope: ShiftTimeTemplateScope;
}

export interface ApplyTimeTemplateParams {
  template: ShiftTimeTemplateDto;
  weekdayTargetNetMinutes: number;
  avgDailyNetMinutes: number;
  isMinor: boolean;
  breakMode: BreakMode;
}

export interface ApplyTimeTemplateResult {
  ok: boolean;
  block1Start: string;
  block1End: string;
  usedFallbackAvgTarget: boolean;
  reason: 'ok' | 'missing_target' | 'out_of_bounds' | 'invalid_template';
  warningMessage: string | null;
}

const TIME_PATTERN = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
export const MAX_TIME_TEMPLATES_PER_SCOPE = 12;
const MAX_TIME_TEMPLATE_LABEL_LENGTH = 32;

function isValidTemplateTime(value: string | null | undefined): value is string {
  return typeof value === 'string' && TIME_PATTERN.test(value.trim());
}

export function formatTemplateModeLabel(mode: ShiftTimeTemplateMode): string {
  switch (mode) {
    case 'start_only':
      return 'Nur Startzeit';
    case 'end_only':
      return 'Nur Endzeit';
    case 'fixed_range':
      return 'Fester Zeitraum';
  }
}

export function formatTemplateTimeHint(template: ShiftTimeTemplateDto): string {
  switch (template.mode) {
    case 'start_only':
      return `ab ${template.startTime ?? ''}`;
    case 'end_only':
      return `bis ${template.endTime ?? ''}`;
    case 'fixed_range':
      return `${template.startTime ?? ''}-${template.endTime ?? ''}`;
  }
}

export function validateTimeTemplateDraft(draft: {
  label: string;
  mode: ShiftTimeTemplateMode;
  startTime: string;
  endTime: string;
}): string | null {
  const label = draft.label.trim();
  if (label === '' || label.length > MAX_TIME_TEMPLATE_LABEL_LENGTH) {
    return `Bitte eine Bezeichnung zwischen 1 und ${MAX_TIME_TEMPLATE_LABEL_LENGTH} Zeichen angeben.`;
  }

  const start = draft.startTime.trim();
  const end = draft.endTime.trim();

  if (draft.mode === 'start_only') {
    if (!isValidTemplateTime(start)) {
      return 'Bitte eine gueltige Startzeit im Format HH:MM (z. B. 06:30) angeben.';
    }
    return null;
  }

  if (draft.mode === 'end_only') {
    if (!isValidTemplateTime(end)) {
      return 'Bitte eine gueltige Endzeit im Format HH:MM (z. B. 17:30) angeben.';
    }
    return null;
  }

  if (!isValidTemplateTime(start) || !isValidTemplateTime(end)) {
    return 'Fuer einen festen Zeitraum muessen Startzeit und Endzeit im Format HH:MM angegeben werden.';
  }

  if (end <= start) {
    return 'Die Endzeit muss nach der Startzeit liegen.';
  }

  return null;
}

/**
 * Resolves a time template against an employee's weekday target minutes (or average-daily
 * fallback when the weekday target is 0), applying statutory ArbZG / JArbSchG break rules
 * for start_only and end_only templates, or returning verbatim times for fixed_range.
 */
export function applyTimeTemplate(params: ApplyTimeTemplateParams): ApplyTimeTemplateResult {
  const { template, weekdayTargetNetMinutes, avgDailyNetMinutes, isMinor, breakMode } = params;

  if (template.mode === 'fixed_range') {
    if (!isValidTemplateTime(template.startTime) || !isValidTemplateTime(template.endTime)) {
      return {
        ok: false,
        block1Start: '',
        block1End: '',
        usedFallbackAvgTarget: false,
        reason: 'invalid_template',
        warningMessage: 'Die ausgewaehlte Zeitvorlage enthaelt ungueltige Zeitangaben.',
      };
    }

    const start = template.startTime.trim();
    const end = template.endTime.trim();
    if (end <= start) {
      return {
        ok: false,
        block1Start: '',
        block1End: '',
        usedFallbackAvgTarget: false,
        reason: 'invalid_template',
        warningMessage: 'Die Endzeit der festen Zeitvorlage muss nach der Startzeit liegen.',
      };
    }

    return {
      ok: true,
      block1Start: start,
      block1End: end,
      usedFallbackAvgTarget: false,
      reason: 'ok',
      warningMessage: null,
    };
  }

  const effectiveTarget =
    weekdayTargetNetMinutes > 0 ? Math.round(weekdayTargetNetMinutes) : Math.round(avgDailyNetMinutes);
  const usedFallbackAvgTarget = weekdayTargetNetMinutes <= 0 && effectiveTarget > 0;

  if (effectiveTarget <= 0) {
    return {
      ok: false,
      block1Start: '',
      block1End: '',
      usedFallbackAvgTarget: false,
      reason: 'missing_target',
      warningMessage: 'Kein Tagessoll hinterlegt - bitte feste Von-Bis-Vorlage verwenden oder Zeit manuell eintragen.',
    };
  }

  if (template.mode === 'start_only') {
    if (!isValidTemplateTime(template.startTime)) {
      return {
        ok: false,
        block1Start: '',
        block1End: '',
        usedFallbackAvgTarget,
        reason: 'invalid_template',
        warningMessage: 'Startzeit der Vorlage ist ungueltig.',
      };
    }

    const completed = completeShiftPair({
      editedField: 'start',
      value: template.startTime.trim(),
      targetNetMinutes: effectiveTarget,
      isMinor,
      breakMode,
      hasAdditionalBlocks: false,
    });

    if (completed === null) {
      return {
        ok: false,
        block1Start: '',
        block1End: '',
        usedFallbackAvgTarget,
        reason: 'invalid_template',
        warningMessage: 'Zeitvorlage konnte nicht berechnet werden.',
      };
    }

    if (completed.outOfBounds) {
      return {
        ok: false,
        block1Start: '',
        block1End: '',
        usedFallbackAvgTarget,
        reason: 'out_of_bounds',
        warningMessage: `Vorlage "${template.label}" (${formatTemplateTimeHint(template)}) wuerde 23:59 Uhr ueberschreiten.`,
      };
    }

    return {
      ok: true,
      block1Start: completed.start,
      block1End: completed.end,
      usedFallbackAvgTarget,
      reason: 'ok',
      warningMessage: null,
    };
  }

  // end_only
  if (!isValidTemplateTime(template.endTime)) {
    return {
      ok: false,
      block1Start: '',
      block1End: '',
      usedFallbackAvgTarget,
      reason: 'invalid_template',
      warningMessage: 'Endzeit der Vorlage ist ungueltig.',
    };
  }

  const completed = completeShiftPair({
    editedField: 'end',
    value: template.endTime.trim(),
    targetNetMinutes: effectiveTarget,
    isMinor,
    breakMode,
    hasAdditionalBlocks: false,
  });

  if (completed === null) {
    return {
      ok: false,
      block1Start: '',
      block1End: '',
      usedFallbackAvgTarget,
      reason: 'invalid_template',
      warningMessage: 'Zeitvorlage konnte nicht berechnet werden.',
    };
  }

  if (completed.outOfBounds) {
    return {
      ok: false,
      block1Start: '',
      block1End: '',
      usedFallbackAvgTarget,
      reason: 'out_of_bounds',
      warningMessage: `Vorlage "${template.label}" (${formatTemplateTimeHint(template)}) wuerde 00:00 Uhr unterschreiten.`,
    };
  }

  return {
    ok: true,
    block1Start: completed.start,
    block1End: completed.end,
    usedFallbackAvgTarget,
    reason: 'ok',
    warningMessage: null,
  };
}

export function parseShiftTimeTemplatesJson(raw: string | undefined): ShiftTimeTemplateDto[] {
  if (!raw || raw.trim() === '') {
    return [];
  }
  try {
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return [];
    }
    const items: ShiftTimeTemplateDto[] = [];
    for (const entry of parsed) {
      if (typeof entry !== 'object' || entry === null) {
        continue;
      }
      const record = entry as Record<string, unknown>;
      const id = typeof record.id === 'string' ? record.id.trim() : '';
      const label = typeof record.label === 'string' ? record.label.trim() : '';
      const mode = record.mode;
      if (id === '' || label === '' || (mode !== 'start_only' && mode !== 'end_only' && mode !== 'fixed_range')) {
        continue;
      }
      const startTime =
        typeof record.startTime === 'string' && record.startTime.trim() !== '' ? record.startTime.trim() : null;
      const endTime = typeof record.endTime === 'string' && record.endTime.trim() !== '' ? record.endTime.trim() : null;
      const sortOrder =
        typeof record.sortOrder === 'number' && Number.isFinite(record.sortOrder) ? record.sortOrder : 0;
      items.push({ id, label, mode, startTime, endTime, sortOrder });
    }
    return items;
  } catch {
    return [];
  }
}
