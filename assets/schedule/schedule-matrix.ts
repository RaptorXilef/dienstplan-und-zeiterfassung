import { bindInfoPopover } from '../ui/info-popover.ts';
import { parseJsonResponse, SessionExpiredError } from '../ui/json-response.ts';
import { type BreakMode, completeShiftPair, lookupStatutoryBreakMinutes } from './auto-duration.ts';
import {
  type CoverageCellInput,
  type CoverageRuleConfig,
  doesBlocksCoverWindow,
  evaluateCoverageRulesForDay,
  evaluateEligibleStaffForRule,
  isFacilityFreeDayNotice,
  type MinuteInterval,
  parseCoverageRuleConfigs,
  parseCoverageSlotConfigs,
  parseSchedulingProfileMeta,
  selectVisibleDayBadges,
} from './coverage-traffic-light.ts';
import { DayDetailDialogController } from './day-detail-dialog.ts';
import { computeEmployeeFairnessCounts } from './fairness-counter.ts';
import {
  formatGhostHintLabel,
  GHOST_HINTS_STORAGE_KEY,
  type GhostCopyCellCandidate,
  type GhostCopyPlan,
  type GhostShiftHint,
  planGhostCopy,
} from './ghost-hints.ts';
import {
  type AutoPlanningMode,
  type CellProtectionState,
  type ChangedCellCoord,
  createLiveRecalcScheduler,
  diffAutoCellsAgainstPayload,
  filterRecalculableChangedCells,
  hasIncompleteShiftInput,
  LIVE_AUTO_MODE_STORAGE_KEY,
  LIVE_HIGHLIGHT_DURATION_MS,
  LIVE_RECALC_DEBOUNCE_MS,
  nextRerollSeed,
  normalizeChangedCells,
  PLANNING_MODE_STORAGE_KEY,
  parsePlanningMode,
} from './live-auto-mode.ts';
import { createLiveCoverageDialog, type LiveCoverageDialogDayMeta } from './live-coverage-dialog.ts';
import { buildLiveWarningsModel } from './live-warnings.ts';
import {
  applyLocalDraftToPayload,
  buildCanonicalDraftFingerprint,
  buildLocalDraftStorageKey,
  clearLocalDraft,
  extractLocalDraftRows,
  loadRecoverableLocalDraft,
  resolveNextServerRevision,
  saveLocalDraft,
} from './local-draft-recovery.ts';
import {
  activateBasePlanningTool,
  type CellPlanningStatus,
  canEraseCell,
  countEditablePinnedCells,
  createInitialPlanningToolState,
  isInactiveLockedCell,
  nextStatusAfterPinClick,
  type PlanningToolState,
  resetPlanningToolState,
  resolveBulkPinAction,
  toggleKeyboardSwapSource,
  toggleStampTemplateTool,
} from './planning-tools.ts';
import { ReplacementDialogController } from './replacement-dialog.ts';
import {
  classifyShiftSlotKind,
  findReplacementCandidates,
  type ReplacementCandidateInput,
  type ReplacementTargetShift,
} from './replacement-finder.ts';
import {
  type ComputedShiftPlacement,
  evaluateShiftSwap,
  resolveShiftSwapPlacements,
  type ShiftSwapEvaluation,
  type ShiftSwapMode,
  type SwapCellSnapshot,
} from './shift-swap.ts';
import { SwapModeDialogController } from './swap-mode-dialog.ts';
import { attachTimeInputBehaviors, normalizeTimeInput } from './time-input.ts';
import { applyTimeTemplate, formatTemplateTimeHint, type ScopedShiftTimeTemplate } from './time-templates.ts';
import { TimeTemplatesPanelController } from './time-templates-panel.ts';
import type {
  ApiErrorResponse,
  DayDetailState,
  DayDraftPayload,
  DayEventDto,
  DayEventPayload,
  DayEventTemplateDto,
  DayRuleCoverageFindingDto,
  DayScheduleDto,
  DiscardAutoApiResponse,
  EmployeeRowPayload,
  EmployeeWeekDto,
  FacilityAreaOption,
  FillRemainingApiResponse,
  KeywordColorGroup,
  PreviewApiResponse,
  SaveApiResponse,
  ScheduleCodeBadgeDto,
  ScheduleCodeOptionDto,
  ScheduleRequestPayload,
  ShiftBlockPair,
  WeekCoverageReportDto,
  WeekScheduleDto,
} from './types.ts';
import { buildUndoStorageKey, UndoHistory } from './undo-history.ts';

function normalizeKeyword(value: string): string {
  return value
    .trim()
    .replace(/\s+/g, ' ')
    .toLowerCase()
    .replace(/ä/g, 'ae')
    .replace(/ö/g, 'oe')
    .replace(/ü/g, 'ue')
    .replace(/ß/g, 'ss');
}

const KEYWORD_CANONICAL_ALIASES: Record<string, string> = {
  u: 'urlaub',
  bu: 'bildungsurlaub',
  rt: 'regenerationstag',
  k: 'krank',
  kk: 'kindkrank',
  'krank kind': 'kindkrank',
  ka: 'krank mit attest',
  ko: 'karenztag',
  'krank ohne attest': 'karenztag',
  fobi: 'fortbildung',
  fb: 'fortbildung',
  ho: 'homeoffice',
  db: 'dienstberatung',
  s: 'schule',
};

function canonicalizeKeywordToken(normalized: string): string {
  const exact = KEYWORD_CANONICAL_ALIASES[normalized];
  if (exact) {
    return exact;
  }
  const spaceIdx = normalized.indexOf(' ');
  if (spaceIdx > 0) {
    const prefix = normalized.slice(0, spaceIdx);
    const mappedPrefix = KEYWORD_CANONICAL_ALIASES[prefix];
    if (mappedPrefix) {
      return `${mappedPrefix}${normalized.slice(spaceIdx)}`;
    }
  }
  return normalized;
}

function splitNoteTokens(note: string): Array<{ normalized: string; canonical: string }> {
  return note
    .split('|')
    .map((segment) => normalizeKeyword(segment))
    .filter((segment) => segment !== '')
    .map((normalized) => ({
      normalized,
      canonical: canonicalizeKeywordToken(normalized),
    }));
}

function matchKeywordGroup(note: string, groups: KeywordColorGroup[]): KeywordColorGroup | null {
  const tokens = splitNoteTokens(note);
  if (tokens.length === 0) {
    return null;
  }

  for (const group of groups) {
    for (const keyword of group.keywords) {
      const normalizedKeyword = normalizeKeyword(keyword);
      if (normalizedKeyword === '') {
        continue;
      }
      const canonicalKeyword = canonicalizeKeywordToken(normalizedKeyword);

      for (const token of tokens) {
        if (
          token.normalized === normalizedKeyword ||
          token.normalized.startsWith(`${normalizedKeyword} `) ||
          token.canonical === canonicalKeyword ||
          token.canonical.startsWith(`${canonicalKeyword} `)
        ) {
          return group;
        }
      }
    }
  }

  return null;
}

function applyNoteTint(element: HTMLElement, colorKey: string | null, colorHex: string | null): void {
  if (colorKey && colorKey !== '') {
    element.dataset.noteGroup = colorKey;
  } else {
    delete element.dataset.noteGroup;
  }

  if (colorHex && /^#[0-9a-f]{6}$/i.test(colorHex)) {
    element.dataset.noteColor = colorHex;
    element.style.setProperty('--note-tint', colorHex);
  } else {
    delete element.dataset.noteColor;
    element.style.removeProperty('--note-tint');
  }
}

function formatGermanDecimal(value: number): string {
  return value.toFixed(2).replace('.', ',');
}

function parseKeywordGroups(raw: string | undefined): KeywordColorGroup[] {
  if (!raw) {
    return [];
  }

  try {
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return [];
    }

    const groups: KeywordColorGroup[] = [];
    for (const item of parsed) {
      if (
        typeof item === 'object' &&
        item !== null &&
        'key' in item &&
        'label' in item &&
        'color' in item &&
        'keywords' in item &&
        typeof item.key === 'string' &&
        typeof item.label === 'string' &&
        typeof item.color === 'string' &&
        Array.isArray(item.keywords)
      ) {
        const keywords = item.keywords.filter((kw: unknown): kw is string => typeof kw === 'string');
        groups.push({
          key: item.key,
          label: item.label,
          color: item.color,
          keywords,
        });
      }
    }

    return groups;
  } catch {
    return [];
  }
}

function parseDayEventTemplates(raw: string | undefined): DayEventTemplateDto[] {
  if (!raw) {
    return [];
  }
  try {
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return [];
    }
    const templates: DayEventTemplateDto[] = [];
    for (const item of parsed) {
      if (
        typeof item === 'object' &&
        item !== null &&
        'id' in item &&
        'code' in item &&
        'name' in item &&
        typeof item.id === 'string' &&
        typeof item.code === 'string' &&
        typeof item.name === 'string'
      ) {
        const rec = item as Record<string, unknown>;
        templates.push({
          id: item.id,
          code: item.code,
          name: item.name,
          countsInGroupCoverage: rec.countsInGroupCoverage === true,
          requiresTargetArea: rec.requiresTargetArea === true,
          allowEmployeeSelfEntry: rec.allowEmployeeSelfEntry === true,
          supportsPrivateNote: rec.supportsPrivateNote === true,
          sortOrder: typeof rec.sortOrder === 'number' ? rec.sortOrder : 0,
          isActive: rec.isActive !== false,
        });
      }
    }
    return templates;
  } catch {
    return [];
  }
}

function parseFacilityAreas(raw: string | undefined): FacilityAreaOption[] {
  if (!raw) {
    return [];
  }
  try {
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return [];
    }
    const areas: FacilityAreaOption[] = [];
    for (const item of parsed) {
      if (
        typeof item === 'object' &&
        item !== null &&
        'id' in item &&
        'name' in item &&
        typeof item.id === 'string' &&
        typeof item.name === 'string'
      ) {
        areas.push({ id: item.id, name: item.name });
      }
    }
    return areas;
  } catch {
    return [];
  }
}

function parseDayEvents(raw: string | undefined): DayEventDto[] {
  if (!raw) {
    return [];
  }
  try {
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return [];
    }
    const events: DayEventDto[] = [];
    for (const item of parsed) {
      if (typeof item !== 'object' || item === null) {
        continue;
      }
      const rec = item as Record<string, unknown>;
      if (typeof rec.title !== 'string') {
        continue;
      }
      events.push({
        id: typeof rec.id === 'string' ? rec.id : '',
        templateId: typeof rec.templateId === 'string' ? rec.templateId : null,
        code: typeof rec.code === 'string' ? rec.code : 'custom',
        title: rec.title,
        start: typeof rec.start === 'string' ? rec.start : null,
        end: typeof rec.end === 'string' ? rec.end : null,
        timeRangeFormatted: typeof rec.timeRangeFormatted === 'string' ? rec.timeRangeFormatted : null,
        countsInGroupCoverage: rec.countsInGroupCoverage === true,
        targetAreaId: typeof rec.targetAreaId === 'string' ? rec.targetAreaId : null,
        targetAreaName: typeof rec.targetAreaName === 'string' ? rec.targetAreaName : null,
        note: typeof rec.note === 'string' ? rec.note : null,
        privateNote: typeof rec.privateNote === 'string' ? rec.privateNote : null,
        enteredByEmployee: rec.enteredByEmployee === true,
        createdByDisplayName: typeof rec.createdByDisplayName === 'string' ? rec.createdByDisplayName : null,
        pillLabel: typeof rec.pillLabel === 'string' ? rec.pillLabel : rec.title,
      });
    }
    return events;
  } catch {
    return [];
  }
}

function parseScheduleCodeOptions(raw: string | undefined): ScheduleCodeOptionDto[] {
  if (!raw) {
    return [];
  }
  try {
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return [];
    }
    const result: ScheduleCodeOptionDto[] = [];
    for (const item of parsed) {
      if (typeof item !== 'object' || item === null) {
        continue;
      }
      const rec = item as Record<string, unknown>;
      if (typeof rec.code !== 'string' || typeof rec.fullName !== 'string') {
        continue;
      }
      result.push({
        code: rec.code,
        fullName: rec.fullName,
        label: typeof rec.label === 'string' ? rec.label : rec.code,
        effectSummary: typeof rec.effectSummary === 'string' ? rec.effectSummary : '',
        cssSlug: typeof rec.cssSlug === 'string' ? rec.cssSlug : '',
        origin: typeof rec.origin === 'string' ? rec.origin : 'system_default',
      });
    }
    return result;
  } catch {
    return [];
  }
}

const SAFE_CSS_SLUG_RE = /^[a-z0-9_-]+$/;

function renderCellCodeBadges(cell: HTMLElement, badges: ScheduleCodeBadgeDto[]): void {
  const container = cell.querySelector<HTMLElement>('[data-code-badges-list]');
  if (!container) {
    return;
  }

  if (badges.length === 0) {
    container.hidden = true;
    container.replaceChildren();
    return;
  }

  const pills: HTMLSpanElement[] = [];
  for (const badge of badges) {
    const span = document.createElement('span');
    const safeSlug = SAFE_CSS_SLUG_RE.test(badge.cssSlug) ? badge.cssSlug : '';
    span.className = safeSlug !== '' ? `schedule-code-badge schedule-code-badge--${safeSlug}` : 'schedule-code-badge';
    span.title = badge.effectSummary !== '' ? `${badge.fullName} (${badge.effectSummary})` : badge.fullName;
    span.textContent = badge.code;
    pills.push(span);
  }

  container.hidden = false;
  container.replaceChildren(...pills);
}

function renderCellDayEventPills(cell: HTMLElement, events: DayEventDto[]): void {
  const container = cell.querySelector<HTMLElement>('[data-day-events-list]');
  if (!container) {
    return;
  }

  if (events.length === 0) {
    container.hidden = true;
    container.replaceChildren();
    return;
  }

  const pills: HTMLSpanElement[] = [];
  for (const ev of events) {
    const pill = document.createElement('span');
    const variant =
      ev.targetAreaId !== null
        ? 'schedule-event-transfer'
        : ev.countsInGroupCoverage
          ? 'schedule-event-neutral'
          : 'schedule-event-non-coverage';
    pill.className = `schedule-event-pill ${variant}`;
    pill.title = ev.note ?? ev.title;
    pill.textContent = ev.pillLabel;

    if (ev.enteredByEmployee) {
      const maTag = document.createElement('span');
      maTag.className = 'schedule-event-ma-tag';
      maTag.textContent = 'MA-Meldung';
      pill.append(' ', maTag);
    }

    if (ev.privateNote) {
      const priv = document.createElement('span');
      priv.className = 'schedule-event-private-note';
      priv.textContent = `(${ev.privateNote})`;
      pill.append(' ', priv);
    }

    pills.push(pill);
  }

  container.hidden = false;
  container.replaceChildren(...pills);
}

function parseAdditionalBlocks(raw: string | undefined): ShiftBlockPair[] {
  if (!raw) {
    return [];
  }
  try {
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return [];
    }
    const blocks: ShiftBlockPair[] = [];
    for (const item of parsed) {
      if (typeof item !== 'object' || item === null) {
        continue;
      }
      const rec = item as Record<string, unknown>;
      const start = typeof rec.start === 'string' ? rec.start : '';
      const end = typeof rec.end === 'string' ? rec.end : '';
      if (start !== '' || end !== '') {
        blocks.push({ start, end });
      }
    }
    return blocks;
  } catch {
    return [];
  }
}

function applyCellFlextimeBadge(cell: HTMLElement, isFlextimeDay: boolean, flextimeLabel: string): void {
  const trimmedLabel = isFlextimeDay ? flextimeLabel.trim() : '';
  cell.dataset.flextimeDay = isFlextimeDay ? '1' : '0';
  cell.dataset.flextimeLabel = trimmedLabel;
  cell.classList.toggle('schedule-cell-flextime', isFlextimeDay);
  const badge = cell.querySelector<HTMLElement>('[data-flextime-badge]');
  if (badge) {
    badge.hidden = !isFlextimeDay;
    badge.textContent = trimmedLabel !== '' ? `Gleitzeit: ${trimmedLabel}` : 'Gleitzeit';
  }
}

function readCellDetailState(cell: HTMLElement): DayDetailState {
  const manualBreak = Number.parseInt(cell.dataset.manualBreak ?? '0', 10);
  const overtimeDecimal = Number.parseFloat(cell.dataset.overtimeDecimal ?? '0');
  const overtimeMinutes = Number.parseInt(cell.dataset.overtimeMinutes ?? '0', 10);
  const weeklyHoursRaw = cell.dataset.weeklyHoursOverride ?? '';
  const weeklyHoursParsed = weeklyHoursRaw !== '' ? Number.parseFloat(weeklyHoursRaw) : Number.NaN;
  const actualBreakRaw = cell.dataset.actualBreak ?? '';
  const actualBreakParsed = actualBreakRaw !== '' ? Number.parseInt(actualBreakRaw, 10) : Number.NaN;
  const block1StartInput = cell.querySelector<HTMLInputElement>('[data-field="block1Start"]');
  const block1EndInput = cell.querySelector<HTMLInputElement>('[data-field="block1End"]');
  const dayNoteInput = cell.querySelector<HTMLInputElement>('[data-field="dayNote"]');

  return {
    block1Start: normalizeTimeInput(block1StartInput?.value ?? ''),
    block1End: normalizeTimeInput(block1EndInput?.value ?? ''),
    block2Start: cell.dataset.block2Start ?? '',
    block2End: cell.dataset.block2End ?? '',
    additionalBlocks: parseAdditionalBlocks(cell.dataset.additionalBlocks),
    dayNote: (dayNoteInput?.value ?? '').trim(),
    timesheetRemarkOverride: cell.dataset.timesheetRemarkOverride ?? '',
    manualBreakCorrectionMinutes: Number.isInteger(manualBreak) ? manualBreak : 0,
    manualOvertimeCorrectionDecimal: Number.isFinite(overtimeDecimal) ? overtimeDecimal : 0,
    manualOvertimeCorrectionMinutes: Number.isInteger(overtimeMinutes) ? overtimeMinutes : 0,
    weeklyHoursOverride: Number.isFinite(weeklyHoursParsed) ? weeklyHoursParsed : null,
    actualBlock1Start: cell.dataset.actualBlock1Start ?? '',
    actualBlock1End: cell.dataset.actualBlock1End ?? '',
    actualBlock2Start: cell.dataset.actualBlock2Start ?? '',
    actualBlock2End: cell.dataset.actualBlock2End ?? '',
    actualAdditionalBlocks: parseAdditionalBlocks(cell.dataset.actualAdditionalBlocks),
    actualBreakCorrectionMinutes: Number.isInteger(actualBreakParsed) ? actualBreakParsed : null,
    actualCorrectionReason: cell.dataset.actualReason ?? '',
    dayEvents: parseDayEvents(cell.dataset.dayEvents),
    isFlextimeDay: cell.dataset.flextimeDay === '1',
    flextimeLabel: cell.dataset.flextimeLabel ?? '',
  };
}

function writeCellDetailState(cell: HTMLElement, state: DayDetailState, keywordGroups: KeywordColorGroup[]): void {
  const block1StartInput = cell.querySelector<HTMLInputElement>('[data-field="block1Start"]');
  const block1EndInput = cell.querySelector<HTMLInputElement>('[data-field="block1End"]');
  const dayNoteInput = cell.querySelector<HTMLInputElement>('[data-field="dayNote"]');

  if (block1StartInput) {
    block1StartInput.value = state.block1Start;
  }
  if (block1EndInput) {
    block1EndInput.value = state.block1End;
  }
  if (dayNoteInput) {
    dayNoteInput.value = state.dayNote;
    const matched = matchKeywordGroup(state.dayNote, keywordGroups);
    applyNoteTint(dayNoteInput, matched?.key ?? null, matched?.color ?? null);
  }

  cell.dataset.block2Start = state.block2Start;
  cell.dataset.block2End = state.block2End;
  cell.dataset.additionalBlocks = JSON.stringify(state.additionalBlocks);
  cell.dataset.timesheetRemarkOverride = state.timesheetRemarkOverride;
  cell.dataset.manualBreak = String(state.manualBreakCorrectionMinutes);
  cell.dataset.overtimeDecimal = String(state.manualOvertimeCorrectionDecimal);
  cell.dataset.overtimeMinutes = String(state.manualOvertimeCorrectionMinutes);
  cell.dataset.weeklyHoursOverride = state.weeklyHoursOverride !== null ? String(state.weeklyHoursOverride) : '';
  cell.dataset.actualBlock1Start = state.actualBlock1Start;
  cell.dataset.actualBlock1End = state.actualBlock1End;
  cell.dataset.actualBlock2Start = state.actualBlock2Start;
  cell.dataset.actualBlock2End = state.actualBlock2End;
  cell.dataset.actualAdditionalBlocks = JSON.stringify(state.actualAdditionalBlocks);
  cell.dataset.actualBreak =
    state.actualBreakCorrectionMinutes !== null ? String(state.actualBreakCorrectionMinutes) : '';
  cell.dataset.actualReason = state.actualCorrectionReason;
  cell.dataset.dayEvents = JSON.stringify(state.dayEvents);
  applyCellFlextimeBadge(cell, state.isFlextimeDay, state.flextimeLabel);
  renderCellDayEventPills(cell, state.dayEvents);

  const block2Summary = cell.querySelector<HTMLElement>('[data-block2-summary]');
  if (block2Summary) {
    const hasBlock2 = state.block2Start !== '' || state.block2End !== '';
    block2Summary.hidden = !hasBlock2;
    block2Summary.textContent = hasBlock2 ? `B2: ${state.block2Start}-${state.block2End}` : '';
  }

  const additionalSummary = cell.querySelector<HTMLElement>('[data-additional-blocks-summary]');
  if (additionalSummary) {
    const count = state.additionalBlocks.length;
    additionalSummary.hidden = count === 0;
    if (count > 0) {
      const label = count === 1 ? '+1 Block' : `+${count} Bloecke`;
      const times = state.additionalBlocks.map((b) => `${b.start}-${b.end}`).join(', ');
      additionalSummary.textContent = `${label}: ${times}`;
      additionalSummary.title = times;
    } else {
      additionalSummary.textContent = '';
    }
  }

  const actualSummary = cell.querySelector<HTMLElement>('[data-actual-summary]');
  if (actualSummary) {
    const hasActual = state.actualBlock1Start !== '' && state.actualBlock1End !== '';
    actualSummary.hidden = !hasActual;
    if (hasActual) {
      const primaryParts = [`${state.actualBlock1Start}-${state.actualBlock1End}`];
      if (state.actualBlock2Start !== '' && state.actualBlock2End !== '') {
        primaryParts.push(`${state.actualBlock2Start}-${state.actualBlock2End}`);
      }
      const extraCount = state.actualAdditionalBlocks.length;
      const extraSuffix = extraCount > 0 ? ` +${extraCount}` : '';
      actualSummary.textContent = `Ist: ${primaryParts.join(', ')}${extraSuffix}`;

      const allActualRanges = [...primaryParts, ...state.actualAdditionalBlocks.map((b) => `${b.start}-${b.end}`)].join(
        ', '
      );
      actualSummary.title =
        state.actualCorrectionReason !== ''
          ? `Ist-Zeiten: ${allActualRanges} - ${state.actualCorrectionReason}`
          : `Ist-Zeiten: ${allActualRanges}`;
    } else {
      actualSummary.textContent = '';
    }
  }

  const detailButton = cell.querySelector<HTMLButtonElement>('[data-day-detail-open]');
  if (detailButton) {
    const hasOverrides =
      state.block2Start !== '' ||
      state.block2End !== '' ||
      state.additionalBlocks.length > 0 ||
      state.actualBlock1Start !== '' ||
      state.actualBlock1End !== '' ||
      state.actualAdditionalBlocks.length > 0 ||
      state.manualBreakCorrectionMinutes !== 0 ||
      state.manualOvertimeCorrectionDecimal !== 0 ||
      state.manualOvertimeCorrectionMinutes !== 0 ||
      state.weeklyHoursOverride !== null ||
      state.timesheetRemarkOverride !== '' ||
      state.dayEvents.length > 0 ||
      state.isFlextimeDay;
    detailButton.classList.toggle('has-overrides', hasOverrides);
  }
}

export function initScheduleMatrix(root: HTMLElement): void {
  const previewUrl = root.dataset.previewUrl ?? '';
  const saveUrl = root.dataset.saveUrl ?? '';
  const fillRemainingUrl = root.dataset.fillRemainingUrl ?? '';
  const liveRecalculateUrl = root.dataset.liveRecalculateUrl ?? '';
  const discardAutoUrl = root.dataset.discardAutoUrl ?? '';
  const defaultPlanningMode = parsePlanningMode(root.dataset.defaultPlanningMode, 'rules');
  const activeRollingRotations = Number.parseInt(root.dataset.activeRollingRotations ?? '0', 10) || 0;
  const csrfToken = root.dataset.csrfToken ?? '';
  const canEditAny = root.dataset.canEditAny === '1';
  const canEditNotices = root.dataset.canEditNotices === '1';
  const canEditOvertime = root.dataset.canEditOvertime === '1';
  const hasSensitiveAccess = root.dataset.hasSensitiveAccess === '1';
  const selectedAreaId = root.dataset.selectedAreaId ?? '';
  const detailLevel = Number.parseInt(root.dataset.detailLevel ?? '1', 10) || 1;
  const breakMode: BreakMode = root.dataset.breakMode === 'full_deduction' ? 'full_deduction' : 'minute_exact';
  const facilityId = root.dataset.facilityId ?? '';
  const yearStr = root.dataset.year ?? '';
  const weekStr = root.dataset.week ?? '';
  const keywordGroups = parseKeywordGroups(root.dataset.keywordGroups);
  const scheduleCodeOptions = parseScheduleCodeOptions(root.dataset.scheduleCodeOptions);
  const dayEventTemplates = parseDayEventTemplates(root.dataset.dayEventTemplates);
  const facilityAreas = parseFacilityAreas(root.dataset.areas);

  const usedCodesLegend = root.querySelector<HTMLElement>('[data-used-codes-legend]');
  const usedCodesList = root.querySelector<HTMLUListElement>('[data-used-codes-list]');

  const statusPill = root.querySelector<HTMLElement>('[data-save-status]');
  const saveButton = root.querySelector<HTMLButtonElement>('[data-schedule-save]');
  const fillRemainingButton = root.querySelector<HTMLButtonElement>('[data-schedule-fill-remaining]');
  const fillRemainingToolbarButton = root.querySelector<HTMLButtonElement>('[data-schedule-fill-remaining-toolbar]');
  const rerollAutoButton = root.querySelector<HTMLButtonElement>('[data-schedule-reroll-auto]');
  const rerollToolbarButton = root.querySelector<HTMLButtonElement>('[data-schedule-reroll-toolbar]');
  const discardAutoButton = root.querySelector<HTMLButtonElement>('[data-schedule-discard-auto]');
  const autoInfoPill = root.querySelector<HTMLElement>('[data-schedule-auto-info]');
  const planningModeSelect = root.querySelector<HTMLSelectElement>('[data-planning-mode-select]');
  const liveAutoToggleButton = root.querySelector<HTMLButtonElement>('[data-live-auto-toggle]');
  const rollingConfigLink = root.querySelector<HTMLAnchorElement>('[data-rolling-config-link]');
  const autoInfoNotesSection = root.querySelector<HTMLElement>('[data-schedule-auto-info-notes]');
  const autoInfoNotesList = root.querySelector<HTMLUListElement>('[data-schedule-auto-info-list]');
  const fillIncludeWeekendCheckbox = root.querySelector<HTMLInputElement>('[data-schedule-fill-include-weekend]');
  const weekendToggleButton = root.querySelector<HTMLButtonElement>('[data-weekend-toggle]');
  const weekendOptInWrap = root.querySelector<HTMLElement>('[data-weekend-optin-wrap]');
  const toastRegion = root.querySelector<HTMLElement>('[data-toast-region]');
  const yearSelect = root.querySelector<HTMLSelectElement>('[data-year-select]');
  const weekSelect = root.querySelector<HTMLSelectElement>('[data-week-select]');
  const filterForm = root.querySelector<HTMLFormElement>('[data-filter-form]');
  const coveragePanel = root.querySelector<HTMLDetailsElement>('[data-coverage-panel]');
  const coverageWarningBanner = root.querySelector<HTMLElement>('[data-coverage-warning-banner]');
  const planningToolButtons = Array.from(root.querySelectorAll<HTMLButtonElement>('[data-planning-tool]'));
  const planningToolHint = root.querySelector<HTMLElement>('[data-planning-tool-hint]');
  const bulkPinButton = root.querySelector<HTMLButtonElement>('[data-planning-bulk-pin]');
  const unpinAllButton = root.querySelector<HTMLButtonElement>('[data-planning-unpin-all]');
  const unpinWeekDialogEl = document.getElementById('schedule-unpin-week-dialog');
  const unpinWeekDialog = unpinWeekDialogEl instanceof HTMLDialogElement ? unpinWeekDialogEl : null;
  const confirmUnpinWeekButton = unpinWeekDialog?.querySelector<HTMLButtonElement>('[data-confirm-unpin-week]') ?? null;
  const unpinWeekSummaryEl = unpinWeekDialog?.querySelector<HTMLElement>('[data-unpin-week-summary]') ?? null;
  const autoDurationToggle = root.querySelector<HTMLButtonElement>('[data-auto-duration-toggle]');
  const undoButton = root.querySelector<HTMLButtonElement>('[data-planning-undo]');
  const redoButton = root.querySelector<HTMLButtonElement>('[data-planning-redo]');

  const detailDialogElement = document.getElementById('day-detail-dialog');
  const detailDialogController =
    detailDialogElement instanceof HTMLDialogElement ? new DayDetailDialogController(detailDialogElement) : null;

  const swapModeDialogElement = document.getElementById('schedule-swap-mode-dialog');
  const swapModeDialogController =
    swapModeDialogElement instanceof HTMLDialogElement ? new SwapModeDialogController(swapModeDialogElement) : null;

  const replacementDialogElement = document.getElementById('schedule-replacement-dialog');
  const replacementDialogController =
    replacementDialogElement instanceof HTMLDialogElement
      ? new ReplacementDialogController(replacementDialogElement)
      : null;

  const coverageSlotConfigs = parseCoverageSlotConfigs(root.dataset.coverageSlots);
  const coverageRuleConfigs: CoverageRuleConfig[] = parseCoverageRuleConfigs(
    root.dataset.coverageRules,
    coverageSlotConfigs
  );
  const fairnessWindowLabel = root.dataset.fairnessWindowLabel ?? '';
  let currentServerRevision = root.dataset.serverRevision ?? '';
  const localDraftUserKey = root.dataset.userKey ?? '';
  const localDraftKey =
    canEditAny && localDraftUserKey !== '' && facilityId !== '' && yearStr !== '' && weekStr !== ''
      ? buildLocalDraftStorageKey(localDraftUserKey, facilityId, yearStr, weekStr, selectedAreaId)
      : '';
  const localDraftStatusEl = root.querySelector<HTMLElement>('[data-local-draft-status]');
  const offlinePillEl = root.querySelector<HTMLElement>('[data-offline-pill]');
  const localDraftBannerEl = root.querySelector<HTMLElement>('[data-local-draft-banner]');
  const liveCoverageOpenBtn = root.querySelector<HTMLButtonElement>('[data-coverage-dialog-open]');
  const liveCoverageDialogEl = document.getElementById('schedule-live-coverage-dialog');
  const facilityFreeKeywords: string[] = (() => {
    const raw = root.dataset.facilityFreeKeywords;
    if (!raw) {
      return ['feiertag', 'frei'];
    }
    try {
      const parsed: unknown = JSON.parse(raw);
      if (Array.isArray(parsed)) {
        const list = parsed.filter((item): item is string => typeof item === 'string' && item.trim() !== '');
        if (list.length > 0) {
          return list;
        }
      }
    } catch {
      // fallback below
    }
    return ['feiertag', 'frei'];
  })();

  const ghostHintsToggleButton = root.querySelector<HTMLButtonElement>('[data-ghost-hints-toggle]');
  const ghostCopyWeekButton = root.querySelector<HTMLButtonElement>('[data-ghost-copy-week]');
  let activeCoverageFilter: { day: number; rule: CoverageRuleConfig } | null = null;
  let latestCoverageReport: WeekCoverageReportDto | null = null;
  let isOffline = typeof navigator !== 'undefined' && navigator.onLine === false;
  let localDraftSaveTimerId: number | null = null;
  let ghostHintsEnabled = false;
  try {
    ghostHintsEnabled = window.localStorage.getItem(GHOST_HINTS_STORAGE_KEY) === '1';
  } catch {
    ghostHintsEnabled = false;
  }

  const templateBarElement = root.querySelector<HTMLElement>('[data-time-template-bar]');
  const templatesDialogElement = document.getElementById('schedule-templates-dialog');

  const unsavedDialogElement = document.getElementById('unsaved-navigation-dialog');
  const unsavedDialog = unsavedDialogElement instanceof HTMLDialogElement ? unsavedDialogElement : null;
  const confirmLeaveButton = unsavedDialog?.querySelector<HTMLButtonElement>('[data-confirm-leave]') ?? null;

  let hasUnsavedEdits = false;
  let previewTimerId: number | null = null;
  let previewAbortController: AbortController | null = null;
  let previewRequestCounter = 0;
  let pendingNavigationAction: (() => void) | null = null;
  let isWeekendVisible = root.dataset.showWeekend === '1';
  let hasServerWeekendEntries = root.dataset.hasWeekendEntries === '1';
  let currentVariationSeed = 0;
  let currentPlanningMode: AutoPlanningMode = parsePlanningMode(
    planningModeSelect?.value ?? root.dataset.defaultPlanningMode,
    defaultPlanningMode
  );
  let liveAutoModeEnabled = false;
  try {
    liveAutoModeEnabled = window.localStorage.getItem(LIVE_AUTO_MODE_STORAGE_KEY) === '1';
  } catch {
    liveAutoModeEnabled = false;
  }
  let liveRecalcAbortController: AbortController | null = null;
  let liveRecalcRequestCounter = 0;
  const cellHighlightTimers = new Map<string, number>();
  let toolState: PlanningToolState = createInitialPlanningToolState();
  let activeDragKind: 'cell' | 'template' | null = null;
  let draggedCellElement: HTMLElement | null = null;
  let draggedTemplate: ScopedShiftTimeTemplate | null = null;
  let templatesPanelController: TimeTemplatesPanelController | null = null;
  let autoDurationEnabled = true;
  try {
    autoDurationEnabled = window.localStorage.getItem('schedule_auto_duration_enabled') !== '0';
  } catch {
    autoDurationEnabled = true;
  }

  function hasCellShiftContent(cell: HTMLElement): boolean {
    const startVal = cell.querySelector<HTMLInputElement>('[data-field="block1Start"]')?.value.trim() ?? '';
    const endVal = cell.querySelector<HTMLInputElement>('[data-field="block1End"]')?.value.trim() ?? '';
    const noteVal = cell.querySelector<HTMLInputElement>('[data-field="dayNote"]')?.value.trim() ?? '';
    if (startVal !== '' || endVal !== '' || noteVal !== '') {
      return true;
    }
    const detailState = readCellDetailState(cell);
    return (
      detailState.block2Start !== '' ||
      detailState.block2End !== '' ||
      detailState.additionalBlocks.length > 0 ||
      detailState.isFlextimeDay
    );
  }

  function readCellPlanningStatus(cell: HTMLElement): CellPlanningStatus {
    const raw = cell.dataset.planningStatus;
    if (raw === 'pinned' || raw === 'manual' || raw === 'auto') {
      return raw;
    }
    if (cell.dataset.autoGenerated === '1') {
      return 'auto';
    }
    return hasCellShiftContent(cell) ? 'manual' : 'auto';
  }

  function setCellPlanningStatus(cell: HTMLElement, status: CellPlanningStatus): void {
    const hasContent = hasCellShiftContent(cell);
    const effectiveStatus: CellPlanningStatus = hasContent ? status : 'auto';
    const isAuto = effectiveStatus === 'auto' && hasContent;
    const isPinned = effectiveStatus === 'pinned' && hasContent;
    const isManual = effectiveStatus === 'manual' && hasContent;

    cell.dataset.planningStatus = effectiveStatus;
    cell.dataset.autoGenerated = isAuto ? '1' : '0';
    cell.classList.toggle('cell-auto-generated', isAuto);
    cell.classList.toggle('cell-planning-pinned', isPinned);
    cell.classList.toggle('cell-planning-manual', isManual);

    const autoBadge = cell.querySelector<HTMLElement>('[data-auto-badge]');
    if (autoBadge) {
      autoBadge.hidden = !isAuto;
    }
    const pinnedBadge = cell.querySelector<HTMLElement>('[data-pinned-badge]');
    if (pinnedBadge) {
      pinnedBadge.hidden = !isPinned;
    }
  }

  function setCellAutoGenerated(cell: HTMLElement, isAuto: boolean): void {
    if (isAuto) {
      setCellPlanningStatus(cell, 'auto');
    } else if (readCellPlanningStatus(cell) === 'auto') {
      setCellPlanningStatus(cell, hasCellShiftContent(cell) ? 'manual' : 'auto');
    }
  }

  function countDomAutoGeneratedCells(): number {
    return root.querySelectorAll<HTMLElement>('[data-day-cell][data-auto-generated="1"]').length;
  }

  function countDomPinnedCells(): number {
    return root.querySelectorAll<HTMLElement>('[data-day-cell][data-planning-status="pinned"]').length;
  }

  function syncBulkPinButton(): void {
    const cells = Array.from(root.querySelectorAll<HTMLElement>('[data-day-cell]'));
    const candidates = cells.map((cell) => {
      const row = cell.closest<HTMLTableRowElement>('[data-employee-row]');
      const isLocked = cell.dataset.cellLocked === '1' || row?.dataset.canEdit !== '1';
      return {
        status: readCellPlanningStatus(cell),
        hasShiftContent: hasCellShiftContent(cell),
        isLocked,
      };
    });
    const plan = resolveBulkPinAction(candidates);
    const editablePinnedCount = countEditablePinnedCells(candidates);

    if (bulkPinButton) {
      bulkPinButton.disabled = plan.mode === 'none';
      if (plan.mode === 'unpin_all') {
        bulkPinButton.textContent = 'Fixierungen loesen';
        bulkPinButton.dataset.bulkPinMode = 'unpin_all';
      } else {
        bulkPinButton.textContent = 'Alle Auto-Dienste fixieren';
        bulkPinButton.dataset.bulkPinMode = plan.mode;
      }
    }

    if (unpinAllButton) {
      unpinAllButton.hidden = editablePinnedCount === 0;
      unpinAllButton.textContent = `Alle Fixierungen loesen (${editablePinnedCount})`;
    }
  }

  function syncAutomationToolbar(): void {
    const autoCount = countDomAutoGeneratedCells();
    const pinnedCount = countDomPinnedCells();
    root.dataset.autoGeneratedCount = String(autoCount);
    root.dataset.pinnedCount = String(pinnedCount);
    const hasAuto = autoCount > 0;

    if (fillRemainingButton) {
      fillRemainingButton.hidden = hasAuto;
    }
    if (fillRemainingToolbarButton) {
      fillRemainingToolbarButton.hidden = hasAuto;
    }
    if (rerollAutoButton) {
      rerollAutoButton.hidden = !hasAuto;
    }
    if (rerollToolbarButton) {
      rerollToolbarButton.hidden = !hasAuto;
    }
    if (discardAutoButton) {
      discardAutoButton.hidden = !hasAuto;
    }
    if (autoInfoPill) {
      autoInfoPill.hidden = !hasAuto;
      autoInfoPill.textContent = hasAuto
        ? `${autoCount} automatisch ergaenzte Dienste im Entwurf (Vorschlag #${currentVariationSeed + 1})`
        : '';
    }
    syncBulkPinButton();
  }

  function hasDomWeekendInputs(): boolean {
    const weekendNoticeInputs = root.querySelectorAll<HTMLInputElement>(
      '[data-facility-notice-day="6"], [data-facility-notice-day="7"]'
    );
    for (const input of weekendNoticeInputs) {
      if (input.value.trim() !== '') {
        return true;
      }
    }

    const weekendCells = root.querySelectorAll<HTMLElement>(
      '[data-day-cell][data-day="6"], [data-day-cell][data-day="7"]'
    );
    for (const cell of weekendCells) {
      const startVal = cell.querySelector<HTMLInputElement>('[data-field="block1Start"]')?.value.trim() ?? '';
      const endVal = cell.querySelector<HTMLInputElement>('[data-field="block1End"]')?.value.trim() ?? '';
      const noteVal = cell.querySelector<HTMLInputElement>('[data-field="dayNote"]')?.value.trim() ?? '';
      if (startVal !== '' || endVal !== '' || noteVal !== '') {
        return true;
      }
      const detailState = readCellDetailState(cell);
      if (
        detailState.block2Start !== '' ||
        detailState.block2End !== '' ||
        detailState.additionalBlocks.length > 0 ||
        detailState.actualBlock1Start !== '' ||
        detailState.actualBlock1End !== '' ||
        detailState.dayEvents.length > 0 ||
        detailState.manualBreakCorrectionMinutes !== 0 ||
        detailState.manualOvertimeCorrectionDecimal !== 0 ||
        detailState.manualOvertimeCorrectionMinutes !== 0
      ) {
        return true;
      }
    }

    return false;
  }

  function syncWeekendVisibility(): void {
    const hasEntries = hasServerWeekendEntries || hasDomWeekendInputs();
    if (hasEntries) {
      isWeekendVisible = true;
    }

    root.dataset.showWeekend = isWeekendVisible ? '1' : '0';
    root.dataset.hasWeekendEntries = hasEntries ? '1' : '0';

    const weekendColumns = root.querySelectorAll<HTMLElement>('[data-weekend-col]');
    for (const col of weekendColumns) {
      col.hidden = !isWeekendVisible;
    }

    if (weekendOptInWrap) {
      weekendOptInWrap.hidden = !isWeekendVisible;
    }

    if (!isWeekendVisible && fillIncludeWeekendCheckbox) {
      fillIncludeWeekendCheckbox.checked = false;
    }

    if (weekendToggleButton) {
      weekendToggleButton.setAttribute('aria-pressed', isWeekendVisible ? 'true' : 'false');
      weekendToggleButton.disabled = hasEntries;
      if (hasEntries) {
        weekendToggleButton.textContent = 'Wochenende (Sa/So) aktiv';
        weekendToggleButton.title = 'Diese Woche enthaelt Wochenend-Eintraege und zeigt Sa/So automatisch an.';
      } else if (isWeekendVisible) {
        weekendToggleButton.textContent = 'Wochenende ausblenden';
        weekendToggleButton.removeAttribute('title');
      } else {
        weekendToggleButton.textContent = 'Wochenende (Sa/So) einblenden';
        weekendToggleButton.removeAttribute('title');
      }
    }
  }

  if (weekendToggleButton) {
    weekendToggleButton.addEventListener('click', () => {
      if (hasServerWeekendEntries || hasDomWeekendInputs()) {
        isWeekendVisible = true;
        syncWeekendVisibility();
        return;
      }
      isWeekendVisible = !isWeekendVisible;
      syncWeekendVisibility();
    });
  }

  syncWeekendVisibility();
  syncAutomationToolbar();

  // Apply initial keyword colors from server-rendered data attributes (no inline style in Twig)
  const tintedElements = root.querySelectorAll<HTMLElement>('[data-note-color]');
  for (const element of tintedElements) {
    const color = element.dataset.noteColor ?? '';
    if (/^#[0-9a-f]{6}$/i.test(color)) {
      element.style.setProperty('--note-tint', color);
    }
  }

  function setStatus(state: 'idle' | 'unsaved' | 'previewing' | 'saving' | 'saved' | 'error', label: string): void {
    if (!statusPill) {
      return;
    }

    statusPill.dataset.state = state;
    statusPill.textContent = label;
  }

  function showToast(message: string, variant: 'success' | 'error' | 'info'): void {
    if (!toastRegion) {
      return;
    }

    const toast = document.createElement('div');
    toast.className = `schedule-toast schedule-toast-${variant}`;
    toast.textContent = message;
    toastRegion.replaceChildren(toast);

    window.setTimeout(() => {
      if (toast.parentElement === toastRegion) {
        toast.remove();
      }
    }, 5000);
  }

  function guardNavigation(action: () => void, resetAction?: () => void): void {
    if (!hasUnsavedEdits || !unsavedDialog || !confirmLeaveButton) {
      action();
      return;
    }

    pendingNavigationAction = action;
    if (resetAction) {
      resetAction();
    }
    if (!unsavedDialog.open) {
      unsavedDialog.showModal();
    }
  }

  if (confirmLeaveButton && unsavedDialog) {
    confirmLeaveButton.addEventListener('click', () => {
      hasUnsavedEdits = false;
      unsavedDialog.close();
      const action = pendingNavigationAction;
      pendingNavigationAction = null;
      if (action) {
        action();
      }
    });
  }

  if (yearSelect) {
    const initialYearValue = yearSelect.value;
    yearSelect.addEventListener('change', () => {
      const selectedOption = yearSelect.selectedOptions[0];
      const targetUrl = selectedOption?.dataset.yearUrl;
      if (!targetUrl) {
        return;
      }

      guardNavigation(
        () => {
          window.location.assign(targetUrl);
        },
        () => {
          yearSelect.value = initialYearValue;
        }
      );
    });
  }

  if (weekSelect) {
    const initialWeekValue = weekSelect.value;
    weekSelect.addEventListener('change', () => {
      const selectedOption = weekSelect.selectedOptions[0];
      const targetUrl = selectedOption?.dataset.weekUrl;
      if (!targetUrl) {
        return;
      }

      guardNavigation(
        () => {
          window.location.assign(targetUrl);
        },
        () => {
          weekSelect.value = initialWeekValue;
        }
      );
    });
  }

  if (filterForm) {
    const autoSubmits = filterForm.querySelectorAll<HTMLSelectElement>('[data-auto-submit]');
    for (const select of autoSubmits) {
      const initialValue = select.value;
      select.addEventListener('change', () => {
        guardNavigation(
          () => {
            filterForm.submit();
          },
          () => {
            select.value = initialValue;
          }
        );
      });
    }
  }

  const navLinks = root.querySelectorAll<HTMLAnchorElement>('[data-nav-link]');
  for (const link of navLinks) {
    link.addEventListener('click', (event: MouseEvent) => {
      if (!hasUnsavedEdits) {
        return;
      }

      event.preventDefault();
      const targetHref = link.href;
      guardNavigation(() => {
        window.location.assign(targetHref);
      });
    });
  }

  if (!canEditAny) {
    return;
  }

  window.addEventListener('beforeunload', (event: BeforeUnloadEvent) => {
    if (!hasUnsavedEdits || root.dataset.submitting === '1') {
      return;
    }

    event.preventDefault();
  });

  function collectPayload(): ScheduleRequestPayload {
    const rows: EmployeeRowPayload[] = [];
    const rowElements = root.querySelectorAll<HTMLTableRowElement>('[data-employee-row]');

    for (const rowElement of rowElements) {
      if (rowElement.dataset.canEdit !== '1') {
        continue;
      }

      const staffId = rowElement.dataset.staffId ?? '';
      if (staffId === '') {
        continue;
      }

      const rawWorkDaysOverride = rowElement.dataset.weeklyWorkdaysOverride ?? '';
      const parsedWorkDaysOverride = rawWorkDaysOverride !== '' ? Number.parseInt(rawWorkDaysOverride, 10) : Number.NaN;
      const days: Record<string, DayDraftPayload> = {};

      const dayCells = rowElement.querySelectorAll<HTMLElement>('[data-day-cell]');
      for (const cell of dayCells) {
        const dayOfWeek = Number.parseInt(cell.dataset.day ?? '0', 10);
        if (dayOfWeek < 1 || dayOfWeek > 7) {
          continue;
        }

        const block1StartInput = cell.querySelector<HTMLInputElement>('[data-field="block1Start"]');
        const block1EndInput = cell.querySelector<HTMLInputElement>('[data-field="block1End"]');
        const dayNoteInput = cell.querySelector<HTMLInputElement>('[data-field="dayNote"]');
        const detailState = readCellDetailState(cell);

        const block1Start = normalizeTimeInput(block1StartInput?.value ?? '');
        const block1End = normalizeTimeInput(block1EndInput?.value ?? '');
        const dayNote = (dayNoteInput?.value ?? '').trim();

        const dayEventPayloads: DayEventPayload[] = detailState.dayEvents.map((ev) => ({
          id: ev.id !== '' ? ev.id : null,
          templateId: ev.templateId,
          code: ev.code,
          title: ev.title,
          start: ev.start,
          end: ev.end,
          countsInGroupCoverage: ev.countsInGroupCoverage,
          targetAreaId: ev.targetAreaId,
          note: ev.note,
          privateNote: ev.privateNote,
          enteredByEmployee: ev.enteredByEmployee,
          createdByDisplayName: ev.createdByDisplayName,
        }));

        days[String(dayOfWeek)] = {
          dayOfWeek,
          block1Start: block1Start !== '' ? block1Start : null,
          block1End: block1End !== '' ? block1End : null,
          block2Start: detailState.block2Start !== '' ? detailState.block2Start : null,
          block2End: detailState.block2End !== '' ? detailState.block2End : null,
          additionalBlocks: detailState.additionalBlocks.map((b) => ({
            start: b.start !== '' ? b.start : null,
            end: b.end !== '' ? b.end : null,
          })),
          dayNote: dayNote !== '' ? dayNote : null,
          timesheetRemarkOverride:
            detailState.timesheetRemarkOverride !== '' ? detailState.timesheetRemarkOverride : null,
          manualBreakCorrectionMinutes: detailState.manualBreakCorrectionMinutes,
          manualOvertimeCorrectionDecimal: detailState.manualOvertimeCorrectionDecimal,
          manualOvertimeCorrectionMinutes: detailState.manualOvertimeCorrectionMinutes,
          weeklyHoursOverride: detailState.weeklyHoursOverride,
          actualBlock1Start: detailState.actualBlock1Start !== '' ? detailState.actualBlock1Start : null,
          actualBlock1End: detailState.actualBlock1End !== '' ? detailState.actualBlock1End : null,
          actualBlock2Start: detailState.actualBlock2Start !== '' ? detailState.actualBlock2Start : null,
          actualBlock2End: detailState.actualBlock2End !== '' ? detailState.actualBlock2End : null,
          actualAdditionalBlocks: detailState.actualAdditionalBlocks.map((b) => ({
            start: b.start !== '' ? b.start : null,
            end: b.end !== '' ? b.end : null,
          })),
          actualBreakCorrectionMinutes: detailState.actualBreakCorrectionMinutes,
          actualCorrectionReason: detailState.actualCorrectionReason !== '' ? detailState.actualCorrectionReason : null,
          dayEvents: dayEventPayloads,
          autoGenerated: cell.dataset.autoGenerated === '1',
          planningStatus: readCellPlanningStatus(cell),
          isFlextimeDay: detailState.isFlextimeDay,
          flextimeLabel: detailState.flextimeLabel,
        };
      }

      rows.push({
        staffId,
        weeklyWorkDaysOverride: Number.isInteger(parsedWorkDaysOverride) ? parsedWorkDaysOverride : null,
        extraRowVisible: rowElement.dataset.extraRowVisible === '1',
        days,
      });
    }

    const payload: ScheduleRequestPayload = {
      selectedAreaId: selectedAreaId !== '' ? selectedAreaId : null,
      detailLevel,
      rows,
      showWeekend: isWeekendVisible,
      ...(currentServerRevision !== '' ? { expectedServerRevision: currentServerRevision } : {}),
    };

    if (canEditNotices) {
      const facilityDayNotices: Record<string, string> = {};
      const noticeInputs = root.querySelectorAll<HTMLInputElement>('[data-facility-notice-day]');
      for (const input of noticeInputs) {
        const day = input.dataset.facilityNoticeDay;
        if (day) {
          facilityDayNotices[day] = input.value.trim();
        }
      }
      payload.facilityDayNotices = facilityDayNotices;
    }

    return payload;
  }

  function updateRowFromServer(rowDto: EmployeeWeekDto): void {
    const rowElement = root.querySelector<HTMLTableRowElement>(
      `[data-employee-row][data-staff-id="${CSS.escape(rowDto.staffId)}"]`
    );
    if (!rowElement) {
      return;
    }

    rowElement.dataset.weeklyWorkdaysOverride =
      rowDto.weeklyWorkDaysOverride !== null ? String(rowDto.weeklyWorkDaysOverride) : '';

    // Validation messages
    const validationBox = rowElement.querySelector<HTMLElement>('[data-validation-box]');
    const validationCount = rowElement.querySelector<HTMLElement>('[data-validation-count]');
    const validationList = rowElement.querySelector<HTMLUListElement>('[data-validation-list]');
    const hasErrors = rowDto.validationErrors.length > 0;
    rowElement.classList.toggle('schedule-row-has-errors', hasErrors);

    if (validationBox && validationCount && validationList) {
      validationBox.hidden = !hasErrors;
      validationCount.textContent = `${rowDto.validationErrors.length} Hinweis(e)`;
      validationList.replaceChildren(
        ...rowDto.validationErrors.map((err) => {
          const item = document.createElement('li');
          item.textContent = err.message;
          return item;
        })
      );
    }

    // Per-day metrics & note tint
    for (let day = 1; day <= 7; day += 1) {
      const dayDto: DayScheduleDto | undefined = rowDto.days[String(day)];
      if (!dayDto) {
        continue;
      }

      const cell = rowElement.querySelector<HTMLElement>(`[data-day-cell][data-day="${day}"]`);
      if (!cell) {
        continue;
      }

      const dayBreakEl = cell.querySelector<HTMLElement>('[data-metric="dayBreak"]');
      if (dayBreakEl && dayDto.totalBreakMinutes !== null) {
        dayBreakEl.textContent = String(dayDto.totalBreakMinutes);
      }

      const dayNetEl = cell.querySelector<HTMLElement>('[data-metric="dayNet"]');
      if (dayNetEl && dayDto.netFormatted !== null) {
        dayNetEl.textContent = dayDto.netFormatted;
      }

      const noteInput = cell.querySelector<HTMLInputElement>('[data-field="dayNote"]');
      if (noteInput) {
        applyNoteTint(noteInput, dayDto.colorKey, dayDto.colorHex);
      }

      cell.classList.toggle('schedule-cell-external', dayDto.isExternalWorkDay);
      cell.dataset.dayEvents = JSON.stringify(dayDto.dayEvents);
      renderCellDayEventPills(cell, dayDto.dayEvents);
      renderCellCodeBadges(cell, dayDto.codeBadges ?? []);
      if (dayDto.planningStatus !== undefined) {
        setCellPlanningStatus(cell, dayDto.planningStatus);
      } else if (dayDto.autoGenerated !== undefined) {
        setCellAutoGenerated(cell, dayDto.autoGenerated);
      }
      if (dayDto.isFlextimeDay !== undefined) {
        applyCellFlextimeBadge(cell, dayDto.isFlextimeDay, dayDto.flextimeLabel ?? '');
      }

      const diffKind = dayDto.unpublishedDiffKind ?? null;
      cell.classList.toggle('cell-unpublished-draft', diffKind === 'draft');
      cell.classList.toggle('cell-unpublished-change', diffKind === 'changed');
      if (diffKind) {
        cell.dataset.unpublishedDiff = diffKind;
        if (dayDto.unpublishedDiffTooltip) {
          cell.title = dayDto.unpublishedDiffTooltip;
        }
      } else {
        delete cell.dataset.unpublishedDiff;
        cell.removeAttribute('title');
      }

      const indicator = cell.querySelector<HTMLElement>('[data-unpublished-indicator]');
      const indicatorLabel = cell.querySelector<HTMLElement>('[data-unpublished-indicator-label]');
      if (indicator) {
        indicator.hidden = diffKind === null;
        indicator.dataset.kind = diffKind ?? '';
        if (dayDto.unpublishedDiffTooltip) {
          indicator.title = dayDto.unpublishedDiffTooltip;
        } else {
          indicator.removeAttribute('title');
        }
        if (indicatorLabel) {
          indicatorLabel.textContent = diffKind === 'draft' ? 'Entwurf' : diffKind === 'changed' ? 'Geaendert' : '';
        }
      }
    }

    // Live remaining / over-planned weekly hours badge
    const remainingEl = rowElement.querySelector<HTMLElement>('[data-metric="remainingPlannable"]');
    if (remainingEl && rowDto.remainingPlannableLabel !== null) {
      const nextStatus = rowDto.remainingPlannableStatus ?? 'exact';
      remainingEl.textContent = rowDto.remainingPlannableLabel;
      remainingEl.dataset.status = nextStatus;
      remainingEl.classList.remove(
        'schedule-remaining-under',
        'schedule-remaining-exact',
        'schedule-remaining-over',
        'schedule-remaining-inactive'
      );
      remainingEl.classList.add(`schedule-remaining-${nextStatus}`);
    }

    // Live staff hours <progress> bar
    const hoursMeter = rowElement.querySelector<HTMLElement>('[data-hours-meter]');
    const hoursProgress = rowElement.querySelector<HTMLProgressElement>('[data-hours-progress]');
    const hoursLabel = rowElement.querySelector<HTMLElement>('[data-hours-label]');
    if (
      hoursMeter &&
      hoursProgress &&
      hoursLabel &&
      rowDto.weeklyActualMinutes !== null &&
      rowDto.weeklyTargetMinutes !== null
    ) {
      hoursMeter.dataset.hoursState = rowDto.remainingPlannableStatus ?? 'exact';
      hoursProgress.max = Math.max(1, rowDto.weeklyTargetMinutes);
      hoursProgress.value = Math.max(0, rowDto.weeklyActualMinutes);
      hoursLabel.textContent = `${rowDto.weeklyActualFormatted ?? '00:00'} / ${rowDto.weeklyTargetFormatted ?? '00:00'} h`;
    }

    if (rowDto.dailyTargetNetMinutes !== undefined) {
      rowElement.dataset.dailyTargets = JSON.stringify(rowDto.dailyTargetNetMinutes);
    }

    // Weekly summary metrics
    const weeklyBreakEl = rowElement.querySelector<HTMLElement>('[data-metric="weeklyBreak"]');
    if (weeklyBreakEl && rowDto.weeklyBreakMinutes !== null) {
      weeklyBreakEl.textContent = String(rowDto.weeklyBreakMinutes);
    }

    const weeklyActualEl = rowElement.querySelector<HTMLElement>('[data-metric="weeklyActual"]');
    if (weeklyActualEl && rowDto.weeklyActualFormatted !== null) {
      weeklyActualEl.textContent = rowDto.weeklyActualFormatted;
    }

    const weeklyTargetEl = rowElement.querySelector<HTMLElement>('[data-metric="weeklyTarget"]');
    if (weeklyTargetEl && rowDto.weeklyTargetFormatted !== null) {
      weeklyTargetEl.textContent = rowDto.weeklyTargetFormatted;
    }

    const weeklyDeltaEl = rowElement.querySelector<HTMLElement>('[data-metric="weeklyDelta"]');
    if (weeklyDeltaEl && rowDto.weeklyDeltaFormatted !== null) {
      weeklyDeltaEl.textContent = rowDto.weeklyDeltaFormatted;
    }

    const overtimeEl = rowElement.querySelector<HTMLElement>('[data-metric="overtimeBalance"]');
    if (overtimeEl && rowDto.overtimeBalanceMinutes !== null && rowDto.overtimeBalanceFormatted !== null) {
      overtimeEl.textContent = rowDto.overtimeBalanceFormatted;
      overtimeEl.classList.remove('schedule-balance-positive', 'schedule-balance-negative', 'schedule-balance-neutral');
      if (rowDto.overtimeBalanceMinutes > 0) {
        overtimeEl.classList.add('schedule-balance-positive');
      } else if (rowDto.overtimeBalanceMinutes < 0) {
        overtimeEl.classList.add('schedule-balance-negative');
      } else {
        overtimeEl.classList.add('schedule-balance-neutral');
      }
    }

    const leaveEl = rowElement.querySelector<HTMLElement>('[data-metric="remainingLeave"]');
    if (leaveEl && rowDto.remainingLeaveDays !== null) {
      leaveEl.textContent = formatGermanDecimal(rowDto.remainingLeaveDays);
    }

    const azvEl = rowElement.querySelector<HTMLElement>('[data-metric="remainingAzv"]');
    if (azvEl && rowDto.remainingAzvDays !== null) {
      azvEl.textContent = formatGermanDecimal(rowDto.remainingAzvDays);
    }

    const rtEl = rowElement.querySelector<HTMLElement>('[data-metric="remainingRt"]');
    if (rtEl && rowDto.remainingRegenerationDays !== null) {
      rtEl.textContent = formatGermanDecimal(rowDto.remainingRegenerationDays);
    }

    if (rowDto.annualCounters) {
      const counterMap: Array<[string, number]> = [
        ['counterBu', rowDto.annualCounters.bildungsurlaub],
        ['counterK', rowDto.annualCounters.krank],
        ['counterKk', rowDto.annualCounters.kindkrank],
        ['counterKa', rowDto.annualCounters.krankMitAttest],
        ['counterKo', rowDto.annualCounters.karenztag],
      ];

      for (const [metric, count] of counterMap) {
        const el = rowElement.querySelector<HTMLElement>(`[data-metric="${metric}"]`);
        if (el) {
          el.textContent = String(count);
        }
      }
    }
  }

  function renderCoverageReport(report: WeekCoverageReportDto | null): void {
    latestCoverageReport = report;
    if (!coveragePanel || !report) {
      return;
    }

    const overallPill = coveragePanel.querySelector<HTMLElement>('[data-coverage-overall-pill]');
    const countsContainer = coveragePanel.querySelector<HTMLElement>('[data-coverage-counts]');
    const bodyContainer = coveragePanel.querySelector<HTMLElement>('[data-coverage-body]');

    if (overallPill) {
      const pillStatus = report.hasActiveRules ? report.overallStatus : 'holiday_skipped';
      overallPill.className = `coverage-pill coverage-pill-${pillStatus}`;
      overallPill.textContent = report.hasActiveRules ? report.overallStatusLabel : 'Keine Regeln aktiv';
    }

    if (countsContainer) {
      if (!report.hasActiveRules) {
        const emptyLabel = document.createElement('span');
        emptyLabel.className = 'text-muted';
        emptyLabel.textContent = 'Keine aktiven Besetzungsregeln';
        countsContainer.replaceChildren(emptyLabel);
      } else {
        const violationBadge = document.createElement('span');
        violationBadge.className = 'badge badge-danger-soft';
        violationBadge.textContent = `Verstoesse: ${report.violationCount}`;

        const belowBadge = document.createElement('span');
        belowBadge.className = 'badge badge-warning';
        belowBadge.textContent = `Unter Ideal: ${report.belowIdealCount}`;

        const optimalBadge = document.createElement('span');
        optimalBadge.className = 'badge badge-success-soft';
        optimalBadge.textContent = `Optimal: ${report.optimalCount}`;

        countsContainer.replaceChildren(violationBadge, belowBadge, optimalBadge);
      }
    }

    if (!bodyContainer || !report.hasActiveRules) {
      return;
    }

    const weekdayLabels: Record<number, string> = {
      1: 'Mo',
      2: 'Di',
      3: 'Mi',
      4: 'Do',
      5: 'Fr',
      6: 'Sa',
      7: 'So',
    };

    const findingsByDay: Record<number, DayRuleCoverageFindingDto[]> = {
      1: [],
      2: [],
      3: [],
      4: [],
      5: [],
      6: [],
      7: [],
    };
    for (const finding of report.findings) {
      const bucket = findingsByDay[finding.dayOfWeek];
      if (bucket) {
        bucket.push(finding);
      }
    }

    const grid = document.createElement('div');
    grid.className = 'coverage-days-grid';

    for (let day = 1; day <= 7; day += 1) {
      const dayMeta = report.dayStatuses[String(day)] ?? { status: 'optimal', label: 'Optimal' };
      const dayFindings = findingsByDay[day] ?? [];
      const isWeekendDay = day >= 6;

      const card = document.createElement('div');
      card.className = `coverage-day-card coverage-day-${dayMeta.status}${isWeekendDay ? ' schedule-weekend-col' : ''}`;
      if (isWeekendDay) {
        card.dataset.weekendCol = '';
        if (!isWeekendVisible && dayFindings.length === 0) {
          card.hidden = true;
        }
      }

      const header = document.createElement('div');
      header.className = 'coverage-day-header';

      const dayTitle = document.createElement('strong');
      dayTitle.textContent = weekdayLabels[day] ?? `Tag ${day}`;

      const dayPill = document.createElement('span');
      dayPill.className = `coverage-pill coverage-pill-${dayMeta.status}`;
      dayPill.textContent = dayMeta.label;

      header.append(dayTitle, dayPill);
      card.append(header);

      if (dayFindings.length === 0) {
        const none = document.createElement('p');
        none.className = 'text-muted';
        none.textContent = 'Keine Regeln';
        card.append(none);
      } else {
        const list = document.createElement('ul');
        list.className = 'coverage-findings-list';

        for (const finding of dayFindings) {
          const item = document.createElement('li');
          item.className = `coverage-finding coverage-finding-${finding.status}`;

          const titleWrap = document.createElement('div');
          const ruleStrong = document.createElement('strong');
          ruleStrong.textContent = finding.ruleName;
          const scopeSpan = document.createElement('span');
          scopeSpan.className = 'text-muted';
          scopeSpan.textContent = ` (${finding.scopeLabel}, ${finding.timeRangeLabel})`;
          titleWrap.append(ruleStrong, scopeSpan);
          item.append(titleWrap);

          if (finding.status === 'holiday_skipped') {
            const holidayText = document.createElement('div');
            holidayText.className = 'text-muted';
            holidayText.textContent = 'Feiertag / Frei';
            item.append(holidayText);
          } else if (finding.issues.length > 0) {
            const issueList = document.createElement('ul');
            issueList.className = 'coverage-issue-list';
            for (const issue of finding.issues) {
              const issueLi = document.createElement('li');
              issueLi.textContent = issue.summary;
              issueList.append(issueLi);
            }
            item.append(issueList);
          } else {
            const okText = document.createElement('div');
            okText.className = 'text-muted';
            okText.textContent = `OK (min. ${finding.minObservedStaff})`;
            item.append(okText);
          }

          list.append(item);
        }

        card.append(list);
      }

      grid.append(card);
    }

    bodyContainer.replaceChildren(grid);
  }

  function renderLiveWarningPanel(schedule: WeekScheduleDto): void {
    if (!coverageWarningBanner) {
      return;
    }

    const model = buildLiveWarningsModel(schedule);
    const titleEl = coverageWarningBanner.querySelector<HTMLElement>('[data-coverage-warning-title]');
    const hintEl = coverageWarningBanner.querySelector<HTMLElement>('[data-live-warning-hint]');
    const listEl = coverageWarningBanner.querySelector<HTMLUListElement>('[data-coverage-warning-list]');
    const validationsEl = coverageWarningBanner.querySelector<HTMLUListElement>('[data-live-warning-validations]');

    coverageWarningBanner.dataset.warningState = model.totalCount === 0 ? 'ok' : 'warnings';
    coverageWarningBanner.dataset.warningCount = String(model.totalCount);
    coverageWarningBanner.hidden = false;

    if (titleEl) {
      titleEl.textContent =
        model.totalCount === 0
          ? `Alle Pruefungen OK - keine offenen Hinweise in KW ${schedule.weekNumber}`
          : `Live-Hinweise (nicht blockierend): ${model.totalCount} Hinweis(e) in KW ${schedule.weekNumber}`;
    }

    if (hintEl) {
      hintEl.textContent =
        model.totalCount === 0
          ? 'Speichern und Weiterarbeiten bleiben jederzeit moeglich.'
          : 'Klick oder Mauszeiger auf einen Hinweis zeigt Details - Speichern bleibt jederzeit moeglich.';
    }

    if (listEl) {
      if (model.dayGroups.length === 0) {
        listEl.replaceChildren();
        listEl.hidden = true;
      } else {
        const dayRows: HTMLLIElement[] = [];
        for (const dayGroup of model.dayGroups) {
          const rowLi = document.createElement('li');
          rowLi.className = 'schedule-live-warning-day-row';
          rowLi.dataset.liveWarningDay = String(dayGroup.dayOfWeek);

          const dayLabelEl = document.createElement('span');
          dayLabelEl.className = 'schedule-live-warning-day-label';
          dayLabelEl.textContent = `${dayGroup.dayLabel}:`;

          const chipsWrap = document.createElement('span');
          chipsWrap.className = 'schedule-live-warning-chips';

          for (const item of dayGroup.items) {
            const panelId = `info-tip-${item.id}`;
            const tipWrap = document.createElement('span');
            tipWrap.className = 'info-tip schedule-live-warning-chip-wrap';
            tipWrap.dataset.infoTip = '';

            const chipBtn = document.createElement('button');
            chipBtn.type = 'button';
            chipBtn.className = 'schedule-live-warning-chip tabular-nums';
            chipBtn.setAttribute('aria-expanded', 'false');
            chipBtn.setAttribute('aria-controls', panelId);
            chipBtn.setAttribute('aria-describedby', panelId);
            chipBtn.dataset.infoTipTrigger = '';
            chipBtn.dataset.liveWarningChip = '';
            chipBtn.dataset.liveWarningSummary = item.plainSummary;
            chipBtn.textContent = item.shortLabel;

            const panel = document.createElement('span');
            panel.id = panelId;
            panel.className = 'info-tip-panel schedule-live-warning-popover';
            panel.setAttribute('role', 'tooltip');
            panel.hidden = true;
            panel.dataset.infoTipPanel = '';

            const panelTitle = document.createElement('strong');
            panelTitle.className = 'schedule-live-warning-popover-title';
            panelTitle.textContent = item.detailTitle;

            const panelBody = document.createElement('span');
            panelBody.className = 'schedule-live-warning-popover-body';
            panelBody.textContent = item.detailText;

            panel.append(panelTitle, panelBody);
            tipWrap.append(chipBtn, panel);
            chipsWrap.append(tipWrap);
            bindInfoPopover(tipWrap);
          }

          rowLi.append(dayLabelEl, chipsWrap);
          dayRows.push(rowLi);
        }

        listEl.replaceChildren(...dayRows);
        listEl.hidden = false;
      }
    }

    if (validationsEl) {
      if (model.employeeWarnings.length === 0) {
        validationsEl.replaceChildren();
        validationsEl.hidden = true;
      } else {
        validationsEl.replaceChildren(
          ...model.employeeWarnings.map((warn) => {
            const li = document.createElement('li');
            li.className = 'schedule-live-warning-validation-item';
            li.dataset.liveWarningSummary = warn.plainSummary;
            li.textContent = warn.plainSummary;
            return li;
          })
        );
        validationsEl.hidden = false;
      }
    }
  }

  function populateFilledInputs(schedule: WeekScheduleDto, replaceAutoGenerated: boolean): void {
    for (const rowDto of schedule.rows) {
      const rowElement = root.querySelector<HTMLTableRowElement>(
        `[data-employee-row][data-staff-id="${CSS.escape(rowDto.staffId)}"]`
      );
      if (rowElement?.dataset.canEdit !== '1') {
        continue;
      }

      for (let day = 1; day <= 7; day += 1) {
        const dayDto: DayScheduleDto | undefined = rowDto.days[String(day)];
        if (!dayDto) {
          continue;
        }

        const cell = rowElement.querySelector<HTMLElement>(`[data-day-cell][data-day="${day}"]`);
        if (!cell) {
          continue;
        }

        const startInput = cell.querySelector<HTMLInputElement>('[data-field="block1Start"]');
        const endInput = cell.querySelector<HTMLInputElement>('[data-field="block1End"]');
        const noteInput = cell.querySelector<HTMLInputElement>('[data-field="dayNote"]');
        const isLocked = cell.dataset.cellLocked === '1';
        const currentStatus = readCellPlanningStatus(cell);
        if (isLocked || currentStatus === 'manual' || currentStatus === 'pinned') {
          continue;
        }
        const wasAuto = cell.dataset.autoGenerated === '1';
        const isNowAuto = dayDto.autoGenerated === true;

        if (replaceAutoGenerated && wasAuto) {
          if (startInput) {
            startInput.value = dayDto.block1?.start ?? '';
          }
          if (endInput) {
            endInput.value = dayDto.block1?.end ?? '';
          }
          if (noteInput) {
            noteInput.value = dayDto.dayNote ?? '';
          }
          setCellAutoGenerated(cell, isNowAuto);
          continue;
        }

        // Only populate previously empty cells so manually typed entries remain untouched
        if (dayDto.block1 && startInput && endInput && startInput.value.trim() === '' && endInput.value.trim() === '') {
          startInput.value = dayDto.block1.start ?? '';
          endInput.value = dayDto.block1.end ?? '';
          if (dayDto.dayNote !== null && dayDto.dayNote !== '' && noteInput && noteInput.value.trim() === '') {
            noteInput.value = dayDto.dayNote;
          }
          if (isNowAuto) {
            setCellAutoGenerated(cell, true);
          }
        }

        if (
          dayDto.dayNote !== null &&
          dayDto.dayNote !== '' &&
          noteInput &&
          noteInput.value.trim() === '' &&
          (startInput?.value.trim() ?? '') === '' &&
          (endInput?.value.trim() ?? '') === ''
        ) {
          noteInput.value = dayDto.dayNote;
          if (isNowAuto) {
            setCellAutoGenerated(cell, true);
          }
        }
      }
    }
  }

  function syncPublicationUi(schedule: WeekScheduleDto): void {
    const status = schedule.publicationStatus;
    if (!status) {
      return;
    }

    const badge = root.querySelector<HTMLElement>('[data-week-publication-badge]');
    if (badge) {
      badge.dataset.status = status;
      const baseLabel = schedule.publicationStatusLabel ?? status;
      badge.textContent =
        status === 'published' && schedule.publishedAtFormatted
          ? `${baseLabel} (${schedule.publishedAtFormatted})`
          : baseLabel;
    }

    const countEl = root.querySelector<HTMLElement>('[data-unpublished-cell-count]');
    if (countEl) {
      const count = schedule.unpublishedCellCount ?? 0;
      countEl.hidden = count <= 0;
      countEl.textContent = count > 0 ? `${count} unveroeffentlichte Zelle(n) markiert` : '';
    }

    const changedNoticeSet = new Set(schedule.changedNoticeDays ?? []);
    const noticeCells = root.querySelectorAll<HTMLElement>('[data-notice-cell-day]');
    for (const noticeCell of noticeCells) {
      const dayNum = Number.parseInt(noticeCell.dataset.noticeCellDay ?? '0', 10);
      const isChanged = changedNoticeSet.has(dayNum);
      noticeCell.classList.toggle('cell-unpublished-draft', isChanged && status === 'draft');
      noticeCell.classList.toggle('cell-unpublished-change', isChanged && status !== 'draft');
    }

    const alreadyReleasedNotice = document.querySelector<HTMLElement>('[data-publish-already-released-notice]');
    if (alreadyReleasedNotice) {
      alreadyReleasedNotice.hidden = status !== 'published';
    }
    const forceResendWrap = document.querySelector<HTMLElement>('[data-publish-force-resend-wrap]');
    if (forceResendWrap) {
      forceResendWrap.hidden = status !== 'published';
    }
    const forceResendInput = document.querySelector<HTMLInputElement>('[data-publish-force-resend]');
    if (forceResendInput && status !== 'published') {
      forceResendInput.checked = false;
    }
  }

  function renderUsedCodeBadgesLegend(badges: ScheduleCodeBadgeDto[]): void {
    if (!usedCodesLegend || !usedCodesList) {
      return;
    }

    if (badges.length === 0) {
      usedCodesLegend.hidden = true;
      usedCodesList.replaceChildren();
      return;
    }

    const showEffectTag = canEditAny || hasSensitiveAccess;
    const items: HTMLLIElement[] = [];

    for (const badge of badges) {
      const li = document.createElement('li');
      li.className = 'schedule-used-code-item';

      const pill = document.createElement('span');
      const safeSlug = SAFE_CSS_SLUG_RE.test(badge.cssSlug) ? badge.cssSlug : '';
      pill.className = safeSlug !== '' ? `schedule-code-badge schedule-code-badge--${safeSlug}` : 'schedule-code-badge';
      pill.textContent = badge.code;

      const meaning = document.createElement('span');
      meaning.className = 'schedule-used-code-meaning';
      meaning.textContent = `= ${badge.fullName}`;

      li.append(pill, meaning);

      const explanationText = (badge.effectExplanation ?? '').trim() || badge.effectSummary.trim();
      if (showEffectTag && explanationText !== '') {
        const tipId = `used-code-${safeSlug !== '' ? safeSlug : badge.code.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
        const tipWrap = document.createElement('span');
        tipWrap.className = 'info-tip';
        tipWrap.dataset.infoTip = '';

        const tipBtn = document.createElement('button');
        tipBtn.type = 'button';
        tipBtn.className = 'info-tip-trigger';
        tipBtn.setAttribute('aria-label', `Info: ${badge.code} - ${badge.fullName}`);
        tipBtn.setAttribute('aria-expanded', 'false');
        tipBtn.setAttribute('aria-controls', `info-tip-${tipId}`);
        tipBtn.dataset.infoTipTrigger = '';
        tipBtn.textContent = 'i';

        const tipPanel = document.createElement('span');
        tipPanel.id = `info-tip-${tipId}`;
        tipPanel.className = 'info-tip-panel';
        tipPanel.setAttribute('role', 'tooltip');
        tipPanel.hidden = true;
        tipPanel.dataset.infoTipPanel = '';
        tipPanel.textContent = explanationText;

        tipWrap.append(tipBtn, tipPanel);
        li.append(tipWrap);
        bindInfoPopover(tipWrap);
      }

      items.push(li);
    }

    usedCodesList.replaceChildren(...items);
    usedCodesLegend.hidden = false;
  }

  function applyScheduleResponse(schedule: WeekScheduleDto): void {
    if (schedule.hasWeekendEntries !== undefined) {
      hasServerWeekendEntries = schedule.hasWeekendEntries;
    }
    if (schedule.showWeekend) {
      isWeekendVisible = true;
    }
    for (const rowDto of schedule.rows) {
      updateRowFromServer(rowDto);
    }
    if (schedule.usedCodeBadges !== undefined) {
      renderUsedCodeBadgesLegend(schedule.usedCodeBadges);
    }
    syncPublicationUi(schedule);
    renderCoverageReport(schedule.coverageReport);
    renderLiveWarningPanel(schedule);
    syncWeekendVisibility();
    syncAutomationToolbar();
    refreshLivePlanningIntelligence();
  }

  function cancelPendingPreview(): void {
    if (previewTimerId !== null) {
      window.clearTimeout(previewTimerId);
      previewTimerId = null;
    }
    if (previewAbortController !== null) {
      previewAbortController.abort();
      previewAbortController = null;
    }
    previewRequestCounter += 1;
  }

  async function runPreview(): Promise<void> {
    if (previewUrl === '') {
      return;
    }

    if (previewAbortController !== null) {
      previewAbortController.abort();
    }
    const controller = new AbortController();
    previewAbortController = controller;
    const requestId = ++previewRequestCounter;
    setStatus('previewing', 'Berechne...');

    try {
      const response = await fetch(previewUrl, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify(collectPayload()),
        signal: controller.signal,
      });

      if (requestId !== previewRequestCounter || controller.signal.aborted) {
        return;
      }

      const data: unknown = await parseJsonResponse<unknown>(response);
      if (requestId !== previewRequestCounter || controller.signal.aborted) {
        return;
      }
      if (!response.ok) {
        const errorMessage =
          typeof data === 'object' &&
          data !== null &&
          'error' in data &&
          typeof (data as ApiErrorResponse).error === 'string'
            ? (data as ApiErrorResponse).error
            : 'Vorschau konnte nicht berechnet werden.';
        setStatus('error', 'Eingabe pruefen');
        showToast(errorMessage, 'error');
        return;
      }

      const typed = data as PreviewApiResponse;
      applyScheduleResponse(typed.schedule);
      setStatus(hasUnsavedEdits ? 'unsaved' : 'idle', hasUnsavedEdits ? 'Ungespeichert' : 'Bereit');
    } catch (error) {
      if (error instanceof DOMException && error.name === 'AbortError') {
        return;
      }
      if (requestId === previewRequestCounter) {
        if (error instanceof SessionExpiredError) {
          setStatus('error', 'Sitzung abgelaufen');
          showToast(error.message, 'error');
          return;
        }
        setStatus('error', 'Verbindungsfehler');
      }
    } finally {
      if (previewAbortController === controller) {
        previewAbortController = null;
      }
    }
  }

  function collectCellProtectionSnapshot(): {
    states: Map<string, CellProtectionState>;
    protectedKeys: Set<string>;
  } {
    const states = new Map<string, CellProtectionState>();
    const protectedKeys = new Set<string>();
    const rows = root.querySelectorAll<HTMLTableRowElement>('[data-employee-row]');
    for (const row of rows) {
      const staffId = row.dataset.staffId ?? '';
      if (staffId === '') {
        continue;
      }
      const rowCanEdit = row.dataset.canEdit === '1';
      const cells = row.querySelectorAll<HTMLElement>('[data-day-cell]');
      for (const cell of cells) {
        const day = Number.parseInt(cell.dataset.day ?? '0', 10);
        if (day < 1 || day > 7) {
          continue;
        }
        const locked = !rowCanEdit || cell.dataset.cellLocked === '1';
        const planningStatus = readCellPlanningStatus(cell);
        const key = `${staffId}|${day}`;
        states.set(key, { locked, planningStatus });
        if (locked || planningStatus === 'manual' || planningStatus === 'pinned') {
          protectedKeys.add(key);
        }
      }
    }
    return { states, protectedKeys };
  }

  function highlightLiveUpdatedCells(
    coords: readonly ChangedCellCoord[],
    states: ReadonlyMap<string, CellProtectionState>
  ): number {
    const safeCoords = filterRecalculableChangedCells(coords, states);
    let highlightedCount = 0;

    for (const coord of safeCoords) {
      const cell = findDayCellElement(coord.staffId, coord.dayOfWeek);
      if (!cell) {
        continue;
      }
      const key = `${coord.staffId}|${coord.dayOfWeek}`;
      const prevTimer = cellHighlightTimers.get(key);
      if (prevTimer !== undefined) {
        window.clearTimeout(prevTimer);
      }

      cell.classList.remove('cell-live-updated');
      window.requestAnimationFrame(() => {
        cell.classList.add('cell-live-updated');
      });

      const timerId = window.setTimeout(() => {
        cell.classList.remove('cell-live-updated');
        cellHighlightTimers.delete(key);
      }, LIVE_HIGHLIGHT_DURATION_MS);
      cellHighlightTimers.set(key, timerId);
      highlightedCount += 1;
    }

    return highlightedCount;
  }

  function renderAutoInfoNotes(notes: readonly string[] | undefined): void {
    if (!autoInfoNotesSection || !autoInfoNotesList) {
      return;
    }
    const cleanNotes = (notes ?? []).map((n) => n.trim()).filter((n) => n !== '');
    if (cleanNotes.length === 0) {
      autoInfoNotesList.replaceChildren();
      autoInfoNotesSection.hidden = true;
      return;
    }

    autoInfoNotesList.replaceChildren(
      ...cleanNotes.map((text) => {
        const li = document.createElement('li');
        li.textContent = text;
        return li;
      })
    );
    autoInfoNotesSection.hidden = false;
  }

  function syncLiveAutoModeUi(): void {
    if (liveAutoToggleButton) {
      liveAutoToggleButton.setAttribute('aria-pressed', liveAutoModeEnabled ? 'true' : 'false');
      liveAutoToggleButton.classList.toggle('is-active', liveAutoModeEnabled);
      liveAutoToggleButton.textContent = liveAutoModeEnabled ? 'Live-Anpassung: An' : 'Live-Anpassung: Aus';
    }
    if (planningModeSelect && planningModeSelect.value !== currentPlanningMode) {
      planningModeSelect.value = currentPlanningMode;
    }
    if (rollingConfigLink) {
      rollingConfigLink.hidden = !(currentPlanningMode === 'rolling' && activeRollingRotations === 0);
    }
    root.dataset.liveAutoMode = liveAutoModeEnabled ? '1' : '0';
  }

  const liveRecalcScheduler = createLiveRecalcScheduler(LIVE_RECALC_DEBOUNCE_MS, () => {
    void runLiveRecalculate();
  });

  function cancelPendingLiveRecalc(): void {
    liveRecalcScheduler.cancel();
    if (liveRecalcAbortController !== null) {
      liveRecalcAbortController.abort();
      liveRecalcAbortController = null;
    }
    liveRecalcRequestCounter += 1;
  }

  async function runLiveRecalculate(): Promise<void> {
    if (!liveAutoModeEnabled || !canEditAny || liveRecalculateUrl === '') {
      return;
    }

    const payload = collectPayload();
    if (hasIncompleteShiftInput(payload)) {
      return;
    }

    cancelPendingPreview();

    if (liveRecalcAbortController !== null) {
      liveRecalcAbortController.abort();
    }
    const controller = new AbortController();
    liveRecalcAbortController = controller;
    const requestId = ++liveRecalcRequestCounter;

    const protection = collectCellProtectionSnapshot();
    payload.includeWeekend = fillIncludeWeekendCheckbox?.checked ?? false;
    payload.variationSeed = currentVariationSeed;
    payload.planningMode = currentPlanningMode;

    setStatus('previewing', 'Live-Anpassung berechnet...');

    try {
      const response = await fetch(liveRecalculateUrl, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify(payload),
        signal: controller.signal,
      });

      if (requestId !== liveRecalcRequestCounter || controller.signal.aborted) {
        return;
      }

      const data: unknown = await parseJsonResponse<unknown>(response);
      if (!response.ok) {
        const errorMessage =
          typeof data === 'object' &&
          data !== null &&
          'error' in data &&
          typeof (data as ApiErrorResponse).error === 'string'
            ? (data as ApiErrorResponse).error
            : 'Live-Anpassung konnte nicht berechnet werden.';
        setStatus('error', 'Live-Anpassung pruefen');
        showToast(errorMessage, 'error');
        return;
      }

      const typed = data as FillRemainingApiResponse;
      const rawChanged =
        typed.changedCells !== undefined
          ? normalizeChangedCells(typed.changedCells)
          : diffAutoCellsAgainstPayload(payload, typed.schedule, protection.protectedKeys);
      const safeChanged = filterRecalculableChangedCells(rawChanged, protection.states);

      populateFilledInputs(typed.schedule, true);
      applyScheduleResponse(typed.schedule);
      renderAutoInfoNotes(typed.infoNotes);

      if (safeChanged.length > 0) {
        highlightLiveUpdatedCells(safeChanged, protection.states);
        pushUndoSnapshot();
        hasUnsavedEdits = true;
        setStatus(
          'unsaved',
          safeChanged.length === 1
            ? '1 Dienst automatisch angepasst'
            : `${safeChanged.length} Dienste automatisch angepasst`
        );
      } else {
        setStatus(hasUnsavedEdits ? 'unsaved' : 'idle', hasUnsavedEdits ? 'Ungespeichert' : 'Bereit');
      }
    } catch (error) {
      if (error instanceof DOMException && error.name === 'AbortError') {
        return;
      }
      if (requestId === liveRecalcRequestCounter) {
        if (error instanceof SessionExpiredError) {
          setStatus('error', 'Sitzung abgelaufen');
          showToast(error.message, 'error');
          return;
        }
        setStatus('error', 'Verbindungsfehler');
        showToast('Verbindungsfehler bei der Live-Anpassung.', 'error');
      }
    } finally {
      if (liveRecalcAbortController === controller) {
        liveRecalcAbortController = null;
      }
    }
  }

  function markEditedAndSchedulePreview(allowLiveRecalc = true): void {
    hasUnsavedEdits = true;
    setStatus('unsaved', 'Ungespeichert');
    scheduleLocalDraftAutoSave();

    if (isOffline) {
      return;
    }

    if (liveAutoModeEnabled && allowLiveRecalc && liveRecalculateUrl !== '') {
      cancelPendingPreview();
      liveRecalcScheduler.schedule();
      return;
    }

    if (previewTimerId !== null) {
      window.clearTimeout(previewTimerId);
    }

    previewTimerId = window.setTimeout(() => {
      previewTimerId = null;
      void runPreview();
    }, 250);
  }

  async function saveWeek(): Promise<void> {
    if (saveUrl === '' || !saveButton) {
      return;
    }

    cancelPendingLiveRecalc();
    cancelPendingPreview();

    saveButton.disabled = true;
    setStatus('saving', 'Speichere...');

    try {
      const response = await fetch(saveUrl, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify(collectPayload()),
      });

      const data: unknown = await parseJsonResponse<unknown>(response);
      if (!response.ok) {
        const errorMessage =
          typeof data === 'object' &&
          data !== null &&
          'error' in data &&
          typeof (data as ApiErrorResponse).error === 'string'
            ? (data as ApiErrorResponse).error
            : 'Speichern fehlgeschlagen.';
        if (response.status === 409) {
          // Preserve local draft recovery on optimistic concurrency conflict!
          setStatus('error', 'Konflikt - bitte neu laden');
          showToast(errorMessage, 'error');
          return;
        }
        setStatus('error', 'Fehler beim Speichern');
        showToast(errorMessage, 'error');
        return;
      }

      const typed = data as SaveApiResponse;
      applyScheduleResponse(typed.schedule);
      hasUnsavedEdits = false;
      currentServerRevision = resolveNextServerRevision(currentServerRevision, typed.schedule.serverRevision);
      if (currentServerRevision !== '') {
        root.dataset.serverRevision = currentServerRevision;
      }
      undoHistory.setRevision(currentServerRevision);
      resetLocalDraftBaselineAndClear();
      setStatus('saved', 'Gespeichert');

      const pubStatus = typed.schedule.publicationStatus;
      let saveMessage = 'Entwurf gespeichert (noch nicht fuer Mitarbeitende freigegeben).';
      if (pubStatus === 'modified_after_publish') {
        saveMessage = 'Aenderungen als Entwurf gespeichert (noch nicht freigegeben).';
      } else if (pubStatus === 'published') {
        saveMessage = 'Wochenplan gespeichert (aktueller Stand entspricht der Freigabe).';
      }

      showToast(saveMessage, 'success');
    } catch (error) {
      if (error instanceof SessionExpiredError) {
        setStatus('error', 'Sitzung abgelaufen');
        showToast(error.message, 'error');
        return;
      }
      setStatus('error', 'Verbindungsfehler');
      showToast('Verbindungsfehler beim Speichern des Wochenplans.', 'error');
    } finally {
      saveButton.disabled = false;
    }
  }

  function setAutomationButtonsDisabled(disabled: boolean): void {
    if (fillRemainingButton) {
      fillRemainingButton.disabled = disabled;
    }
    if (fillRemainingToolbarButton) {
      fillRemainingToolbarButton.disabled = disabled;
    }
    if (rerollAutoButton) {
      rerollAutoButton.disabled = disabled;
    }
    if (rerollToolbarButton) {
      rerollToolbarButton.disabled = disabled;
    }
    if (discardAutoButton) {
      discardAutoButton.disabled = disabled;
    }
  }

  async function fillRemaining(replaceAutoGenerated: boolean): Promise<void> {
    if (fillRemainingUrl === '') {
      return;
    }

    cancelPendingLiveRecalc();
    cancelPendingPreview();

    const nextSeed = nextRerollSeed(currentVariationSeed, replaceAutoGenerated);
    const protection = collectCellProtectionSnapshot();
    setAutomationButtonsDisabled(true);
    setStatus('previewing', replaceAutoGenerated ? 'Berechne neuen Vorschlag...' : 'Ergaenze offene Dienste...');

    try {
      const fillPayload = collectPayload();
      fillPayload.includeWeekend = fillIncludeWeekendCheckbox?.checked ?? false;
      fillPayload.variationSeed = nextSeed;
      fillPayload.replaceAutoGenerated = replaceAutoGenerated;
      fillPayload.planningMode = currentPlanningMode;

      const response = await fetch(fillRemainingUrl, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify(fillPayload),
      });

      const data: unknown = await parseJsonResponse<unknown>(response);
      if (!response.ok) {
        const errorMessage =
          typeof data === 'object' &&
          data !== null &&
          'error' in data &&
          typeof (data as ApiErrorResponse).error === 'string'
            ? (data as ApiErrorResponse).error
            : 'Automatische Ergaenzung fehlgeschlagen.';
        setStatus('error', 'Eingabe pruefen');
        showToast(errorMessage, 'error');
        return;
      }

      const typed = data as FillRemainingApiResponse;
      renderAutoInfoNotes(typed.infoNotes);

      if (typed.noAlternativeFound === true) {
        currentVariationSeed = typed.variationSeed ?? nextSeed;
        syncAutomationToolbar();
        setStatus(hasUnsavedEdits ? 'unsaved' : 'idle', hasUnsavedEdits ? 'Ungespeichert' : 'Bereit');
        showToast(typed.summaryMessage, 'info');
        return;
      }

      const rawChanged =
        typed.changedCells !== undefined
          ? normalizeChangedCells(typed.changedCells)
          : diffAutoCellsAgainstPayload(fillPayload, typed.schedule, protection.protectedKeys);

      currentVariationSeed = typed.variationSeed ?? nextSeed;
      populateFilledInputs(typed.schedule, replaceAutoGenerated);
      applyScheduleResponse(typed.schedule);
      highlightLiveUpdatedCells(rawChanged, protection.states);
      pushUndoSnapshot();

      if (typed.assignedShiftsCount > 0) {
        hasUnsavedEdits = true;
        scheduleLocalDraftAutoSave();
        setStatus('unsaved', 'Entwurf pruefen & speichern');
      } else {
        setStatus(hasUnsavedEdits ? 'unsaved' : 'idle', hasUnsavedEdits ? 'Ungespeichert' : 'Bereit');
      }

      showToast(typed.summaryMessage, 'success');
    } catch (error) {
      if (error instanceof SessionExpiredError) {
        setStatus('error', 'Sitzung abgelaufen');
        showToast(error.message, 'error');
        return;
      }
      setStatus('error', 'Verbindungsfehler');
      showToast('Verbindungsfehler bei der automatischen Ergaenzung.', 'error');
    } finally {
      setAutomationButtonsDisabled(false);
    }
  }

  async function discardAutoGenerated(): Promise<void> {
    if (discardAutoUrl === '') {
      return;
    }

    cancelPendingLiveRecalc();
    cancelPendingPreview();

    setAutomationButtonsDisabled(true);
    setStatus('saving', 'Verwerfe Auto-Dienste...');

    try {
      const response = await fetch(discardAutoUrl, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify({
          selectedAreaId: selectedAreaId !== '' ? selectedAreaId : null,
          detailLevel,
          showWeekend: isWeekendVisible,
        }),
      });

      const data: unknown = await parseJsonResponse<unknown>(response);
      if (!response.ok) {
        const errorMessage =
          typeof data === 'object' &&
          data !== null &&
          'error' in data &&
          typeof (data as ApiErrorResponse).error === 'string'
            ? (data as ApiErrorResponse).error
            : 'Auto-Dienste konnten nicht verworfen werden.';
        setStatus('error', 'Fehler');
        showToast(errorMessage, 'error');
        return;
      }

      const typed = data as DiscardAutoApiResponse;
      let clearedDomCount = 0;

      // Clear ONLY auto-generated cells in DOM; manually entered/edited cells stay 100% intact
      const autoCells = root.querySelectorAll<HTMLElement>('[data-day-cell][data-auto-generated="1"]');
      for (const cell of autoCells) {
        const row = cell.closest<HTMLTableRowElement>('[data-employee-row]');
        if (row?.dataset.canEdit !== '1') {
          continue;
        }
        writeCellDetailState(
          cell,
          {
            ...readCellDetailState(cell),
            block1Start: '',
            block1End: '',
            block2Start: '',
            block2End: '',
            additionalBlocks: [],
            dayNote: '',
            isFlextimeDay: false,
            flextimeLabel: '',
          },
          keywordGroups
        );
        setCellAutoGenerated(cell, false);
        clearedDomCount += 1;
      }

      currentVariationSeed = 0;
      pushUndoSnapshot();

      currentServerRevision = resolveNextServerRevision(currentServerRevision, typed.schedule.serverRevision);
      if (currentServerRevision !== '') {
        root.dataset.serverRevision = currentServerRevision;
      }
      undoHistory.setRevision(currentServerRevision);

      if (hasUnsavedEdits) {
        syncAutomationToolbar();
        scheduleLocalDraftAutoSave();
        void runPreview();
      } else {
        applyScheduleResponse(typed.schedule);
        resetLocalDraftBaselineAndClear();
        setStatus('idle', 'Bereit');
      }

      const effectiveMessage =
        typed.discardedCount > 0
          ? typed.summaryMessage
          : clearedDomCount > 0
            ? `${clearedDomCount} ungespeicherte Auto-Dienste aus der Ansicht entfernt (manuelle Dienste blieben erhalten).`
            : typed.summaryMessage;

      showToast(effectiveMessage, 'success');
    } catch (error) {
      if (error instanceof SessionExpiredError) {
        setStatus('error', 'Sitzung abgelaufen');
        showToast(error.message, 'error');
        return;
      }
      setStatus('error', 'Verbindungsfehler');
      showToast('Verbindungsfehler beim Verwerfen der Auto-Dienste.', 'error');
    } finally {
      setAutomationButtonsDisabled(false);
    }
  }

  function clearCellAutoFlagOnManualEdit(element: Element): void {
    const cell = element.closest<HTMLElement>('[data-day-cell]');
    if (!cell) {
      return;
    }
    const currentStatus = readCellPlanningStatus(cell);
    if (hasCellShiftContent(cell)) {
      if (currentStatus !== 'manual') {
        setCellPlanningStatus(cell, 'manual');
        syncAutomationToolbar();
      }
    } else if (currentStatus !== 'auto') {
      setCellPlanningStatus(cell, 'auto');
      syncAutomationToolbar();
    }
  }

  function parseRowDailyTargets(row: HTMLTableRowElement): Record<string, number> {
    const raw = row.dataset.dailyTargets;
    if (!raw) {
      return {};
    }
    try {
      const parsed: unknown = JSON.parse(raw);
      if (typeof parsed !== 'object' || parsed === null) {
        return {};
      }
      const result: Record<string, number> = {};
      for (const [key, val] of Object.entries(parsed)) {
        if (typeof val === 'number' && Number.isFinite(val)) {
          result[key] = val;
        }
      }
      return result;
    } catch {
      return {};
    }
  }

  function parseHhMmMinutes(raw: string): number | null {
    const normalized = normalizeTimeInput(raw);
    const match = /^(\d{2}):(\d{2})$/.exec(normalized);
    if (!match) {
      return null;
    }
    return Number.parseInt(match[1] ?? '0', 10) * 60 + Number.parseInt(match[2] ?? '0', 10);
  }

  function formatMinutesHhMm(totalMinutes: number): string {
    const safe = Math.max(0, Math.round(totalMinutes));
    const h = Math.floor(safe / 60);
    const m = safe % 60;
    return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
  }

  function updateLiveRowProgressFromDom(row: HTMLTableRowElement): void {
    const hoursMeter = row.querySelector<HTMLElement>('[data-hours-meter]');
    const hoursProgress = row.querySelector<HTMLProgressElement>('[data-hours-progress]');
    const hoursLabel = row.querySelector<HTMLElement>('[data-hours-label]');
    if (!hoursMeter || !hoursProgress || !hoursLabel) {
      return;
    }

    const isMinor = row.dataset.isMinor === '1';
    let actualMinutes = 0;
    const cells = row.querySelectorAll<HTMLElement>('[data-day-cell]');
    for (const cell of cells) {
      const s1 = parseHhMmMinutes(cell.querySelector<HTMLInputElement>('[data-field="block1Start"]')?.value ?? '');
      const e1 = parseHhMmMinutes(cell.querySelector<HTMLInputElement>('[data-field="block1End"]')?.value ?? '');
      let gross = s1 !== null && e1 !== null && e1 > s1 ? e1 - s1 : 0;
      const detail = readCellDetailState(cell);
      const s2 = parseHhMmMinutes(detail.block2Start);
      const e2 = parseHhMmMinutes(detail.block2End);
      if (s2 !== null && e2 !== null && e2 > s2) {
        gross += e2 - s2;
      }
      for (const extra of detail.additionalBlocks) {
        const se = parseHhMmMinutes(extra.start);
        const ee = parseHhMmMinutes(extra.end);
        if (se !== null && ee !== null && ee > se) {
          gross += ee - se;
        }
      }
      if (gross > 0) {
        const brk = Math.max(
          0,
          lookupStatutoryBreakMinutes(gross, isMinor, breakMode) + detail.manualBreakCorrectionMinutes
        );
        actualMinutes += Math.max(0, gross - brk);
      }
    }

    const targetMinutes = Math.max(1, hoursProgress.max);
    hoursProgress.value = Math.max(0, actualMinutes);
    hoursLabel.textContent = `${formatMinutesHhMm(actualMinutes)} / ${formatMinutesHhMm(targetMinutes)} h`;
    if (hoursMeter.dataset.hoursState !== 'inactive') {
      hoursMeter.dataset.hoursState =
        actualMinutes < targetMinutes ? 'under' : actualMinutes > targetMinutes ? 'over' : 'exact';
    }
  }

  function tryApplyAutoDuration(input: HTMLInputElement): void {
    if (!autoDurationEnabled) {
      return;
    }
    const field = input.dataset.field;
    if (field !== 'block1Start' && field !== 'block1End') {
      return;
    }
    const normalized = normalizeTimeInput(input.value);
    if (normalized === '') {
      return;
    }
    const cell = input.closest<HTMLElement>('[data-day-cell]');
    const row = input.closest<HTMLTableRowElement>('[data-employee-row]');
    if (!cell || !row) {
      return;
    }
    const dayKey = cell.dataset.day ?? '';
    const dailyTargets = parseRowDailyTargets(row);
    const targetNetMinutes = dailyTargets[dayKey] ?? 0;
    if (targetNetMinutes <= 0) {
      return;
    }
    const detailState = readCellDetailState(cell);
    const hasAdditionalBlocks =
      detailState.block2Start !== '' || detailState.block2End !== '' || detailState.additionalBlocks.length > 0;
    const isMinor = row.dataset.isMinor === '1';

    const completion = completeShiftPair({
      editedField: field === 'block1Start' ? 'start' : 'end',
      value: normalized,
      targetNetMinutes,
      isMinor,
      breakMode,
      hasAdditionalBlocks,
    });
    if (!completion) {
      return;
    }
    if (completion.outOfBounds) {
      showToast('Auto-Dauer ueberschreitet Tagesgrenze (00:00-23:59) - bitte manuell anpassen.', 'error');
      return;
    }

    const pairedSelector = field === 'block1Start' ? '[data-field="block1End"]' : '[data-field="block1Start"]';
    const pairedInput = cell.querySelector<HTMLInputElement>(pairedSelector);
    if (pairedInput) {
      const nextVal = field === 'block1Start' ? completion.end : completion.start;
      if (pairedInput.value !== nextVal) {
        pairedInput.value = nextVal;
      }
    }
  }

  // 100-step Undo/Redo history (area- & revision-scoped; cleared cleanly on publish in schedule-actions.ts)
  const undoStorageKey =
    facilityId !== '' && yearStr !== '' && weekStr !== ''
      ? buildUndoStorageKey(localDraftUserKey, facilityId, yearStr, weekStr, selectedAreaId)
      : '';
  const initialServerPayload = collectPayload();
  let localDraftBaselineFingerprint = buildCanonicalDraftFingerprint(extractLocalDraftRows(initialServerPayload));
  const undoHistory = new UndoHistory<ScheduleRequestPayload>(initialServerPayload, {
    maxSteps: 100,
    storageKey: undoStorageKey !== '' ? undoStorageKey : undefined,
    storage: window.sessionStorage,
    expectedRevision: currentServerRevision,
  });

  function updateLocalDraftStatusBadge(savedAtLabel: string | null): void {
    if (!localDraftStatusEl) {
      return;
    }
    if (savedAtLabel === null) {
      localDraftStatusEl.textContent = '';
      localDraftStatusEl.hidden = true;
      return;
    }
    localDraftStatusEl.textContent = `Lokal gesichert · ${savedAtLabel}`;
    localDraftStatusEl.hidden = false;
  }

  function clearLocalDraftAndUi(): void {
    if (localDraftSaveTimerId !== null) {
      window.clearTimeout(localDraftSaveTimerId);
      localDraftSaveTimerId = null;
    }
    if (localDraftKey !== '') {
      clearLocalDraft(window.localStorage, localDraftKey);
    }
    updateLocalDraftStatusBadge(null);
    if (localDraftBannerEl) {
      localDraftBannerEl.hidden = true;
    }
  }

  function resetLocalDraftBaselineAndClear(): void {
    localDraftBaselineFingerprint = buildCanonicalDraftFingerprint(extractLocalDraftRows(collectPayload()));
    clearLocalDraftAndUi();
  }

  function persistLocalDraftNow(): void {
    if (localDraftKey === '') {
      return;
    }
    const payload = collectPayload();
    const result = saveLocalDraft(
      window.localStorage,
      localDraftKey,
      extractLocalDraftRows(payload),
      localDraftBaselineFingerprint,
      currentServerRevision,
      new Date(),
      payload.rows.map((row) => row.staffId)
    );
    if (result.saved) {
      updateLocalDraftStatusBadge(result.savedAtLabel);
    } else if (result.cleared) {
      updateLocalDraftStatusBadge(null);
    }
  }

  function scheduleLocalDraftAutoSave(): void {
    if (localDraftKey === '') {
      return;
    }
    if (localDraftSaveTimerId !== null) {
      window.clearTimeout(localDraftSaveTimerId);
    }
    localDraftSaveTimerId = window.setTimeout(() => {
      localDraftSaveTimerId = null;
      persistLocalDraftNow();
    }, 1200);
  }

  function syncOfflineUi(): void {
    if (offlinePillEl) {
      offlinePillEl.hidden = !isOffline;
    }
  }

  syncOfflineUi();
  window.addEventListener('offline', () => {
    isOffline = true;
    syncOfflineUi();
    if (hasUnsavedEdits) {
      persistLocalDraftNow();
    }
  });
  window.addEventListener('online', () => {
    isOffline = false;
    syncOfflineUi();
    if (hasUnsavedEdits) {
      showToast('Wieder online - lokal gesicherter Entwurf kann gespeichert werden.', 'info');
    }
  });

  function syncUndoRedoButtons(): void {
    const counts = undoHistory.counts();
    if (undoButton) {
      undoButton.disabled = !undoHistory.canUndo();
      undoButton.title = counts.undo > 0 ? `Rueckgaengig (${counts.undo} Schritte, Strg+Z)` : 'Rueckgaengig (Strg+Z)';
    }
    if (redoButton) {
      redoButton.disabled = !undoHistory.canRedo();
      redoButton.title =
        counts.redo > 0 ? `Wiederholen (${counts.redo} Schritte, Strg+Y)` : 'Wiederholen (Strg+Y / Strg+Umschalt+Z)';
    }
  }

  function pushUndoSnapshot(): void {
    undoHistory.push(collectPayload());
    syncUndoRedoButtons();
  }

  function applySnapshotToDom(snapshot: ScheduleRequestPayload): void {
    if (snapshot.facilityDayNotices) {
      for (const [dayKey, value] of Object.entries(snapshot.facilityDayNotices)) {
        const noticeInput = root.querySelector<HTMLInputElement>(`[data-facility-notice-day="${CSS.escape(dayKey)}"]`);
        if (noticeInput) {
          noticeInput.value = value;
        }
      }
    }

    for (const rowPayload of snapshot.rows) {
      const rowElement = root.querySelector<HTMLTableRowElement>(
        `[data-employee-row][data-staff-id="${CSS.escape(rowPayload.staffId)}"]`
      );
      if (rowElement?.dataset.canEdit !== '1') {
        continue;
      }
      rowElement.dataset.weeklyWorkdaysOverride =
        rowPayload.weeklyWorkDaysOverride !== null ? String(rowPayload.weeklyWorkDaysOverride) : '';
      rowElement.dataset.extraRowVisible = rowPayload.extraRowVisible ? '1' : '0';

      for (const [dayKey, dayPayload] of Object.entries(rowPayload.days)) {
        const cell = rowElement.querySelector<HTMLElement>(`[data-day-cell][data-day="${CSS.escape(dayKey)}"]`);
        if (!cell || cell.dataset.cellLocked === '1') {
          continue;
        }
        const detailState: DayDetailState = {
          block1Start: dayPayload.block1Start ?? '',
          block1End: dayPayload.block1End ?? '',
          block2Start: dayPayload.block2Start ?? '',
          block2End: dayPayload.block2End ?? '',
          additionalBlocks: dayPayload.additionalBlocks.map((b) => ({
            start: b.start ?? '',
            end: b.end ?? '',
          })),
          dayNote: dayPayload.dayNote ?? '',
          timesheetRemarkOverride: dayPayload.timesheetRemarkOverride ?? '',
          manualBreakCorrectionMinutes: dayPayload.manualBreakCorrectionMinutes,
          manualOvertimeCorrectionDecimal: dayPayload.manualOvertimeCorrectionDecimal,
          manualOvertimeCorrectionMinutes: dayPayload.manualOvertimeCorrectionMinutes,
          weeklyHoursOverride: dayPayload.weeklyHoursOverride,
          actualBlock1Start: dayPayload.actualBlock1Start ?? '',
          actualBlock1End: dayPayload.actualBlock1End ?? '',
          actualBlock2Start: dayPayload.actualBlock2Start ?? '',
          actualBlock2End: dayPayload.actualBlock2End ?? '',
          actualAdditionalBlocks: dayPayload.actualAdditionalBlocks.map((b) => ({
            start: b.start ?? '',
            end: b.end ?? '',
          })),
          actualBreakCorrectionMinutes: dayPayload.actualBreakCorrectionMinutes,
          actualCorrectionReason: dayPayload.actualCorrectionReason ?? '',
          dayEvents: dayPayload.dayEvents.map((ev) => ({
            id: ev.id ?? '',
            templateId: ev.templateId,
            code: ev.code,
            title: ev.title,
            start: ev.start,
            end: ev.end,
            timeRangeFormatted: ev.start && ev.end ? `${ev.start}-${ev.end}` : null,
            countsInGroupCoverage: ev.countsInGroupCoverage,
            targetAreaId: ev.targetAreaId,
            targetAreaName: null,
            note: ev.note,
            privateNote: ev.privateNote,
            enteredByEmployee: ev.enteredByEmployee,
            createdByDisplayName: ev.createdByDisplayName,
            pillLabel: ev.title,
          })),
          isFlextimeDay: dayPayload.isFlextimeDay === true,
          flextimeLabel: dayPayload.flextimeLabel ?? '',
        };
        writeCellDetailState(cell, detailState, keywordGroups);
        const restoredStatus: CellPlanningStatus =
          dayPayload.planningStatus ??
          (dayPayload.autoGenerated ? 'auto' : hasCellShiftContent(cell) ? 'manual' : 'auto');
        setCellPlanningStatus(cell, restoredStatus);
      }
      updateLiveRowProgressFromDom(rowElement);
    }

    syncAutomationToolbar();
    syncWeekendVisibility();
    syncUndoRedoButtons();
    refreshLivePlanningIntelligence();
    cancelPendingLiveRecalc();
    cancelPendingPreview();
    markEditedAndSchedulePreview(false);
  }

  function performUndo(): void {
    const previous = undoHistory.undo();
    if (!previous) {
      return;
    }
    applySnapshotToDom(previous);
  }

  function performRedo(): void {
    const next = undoHistory.redo();
    if (!next) {
      return;
    }
    applySnapshotToDom(next);
  }

  function syncSwapSelectionHighlights(): void {
    const allCells = root.querySelectorAll<HTMLElement>('[data-day-cell]');
    const sourceRef = toolState.swapSource;
    for (const cell of allCells) {
      const row = cell.closest<HTMLTableRowElement>('[data-employee-row]');
      const isEditableUnlocked = cell.dataset.cellLocked !== '1' && row?.dataset.canEdit === '1';
      const isSource =
        sourceRef !== null && cell.dataset.staffId === sourceRef.staffId && Number(cell.dataset.day) === sourceRef.day;
      const isCandidate = sourceRef !== null && isEditableUnlocked && !isSource;

      cell.classList.toggle('is-swap-source', isSource);
      cell.classList.toggle('is-swap-target-candidate', isCandidate);

      const swapBtn = cell.querySelector<HTMLButtonElement>('[data-cell-swap-btn]');
      if (swapBtn) {
        swapBtn.setAttribute('aria-pressed', isSource ? 'true' : 'false');
        swapBtn.classList.toggle('is-active', isSource);
      }
    }
  }

  function findDayCellElement(staffId: string, day: number): HTMLElement | null {
    return root.querySelector<HTMLElement>(
      `[data-day-cell][data-staff-id="${CSS.escape(staffId)}"][data-day="${CSS.escape(String(day))}"]`
    );
  }

  function applyToolState(nextState: PlanningToolState): void {
    toolState = nextState;
    root.dataset.activeTool = toolState.activeTool;

    for (const btn of planningToolButtons) {
      const isSelected = btn.dataset.planningTool === toolState.activeTool;
      btn.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
      btn.classList.toggle('is-active', isSelected);
    }

    templatesPanelController?.setActiveStampTemplateId(
      toolState.activeTool === 'stamp' ? toolState.activeTemplateId : null
    );
    syncSwapSelectionHighlights();

    if (planningToolHint) {
      if (toolState.swapSource !== null) {
        const srcCell = findDayCellElement(toolState.swapSource.staffId, toolState.swapSource.day);
        const srcRow = srcCell?.closest<HTMLTableRowElement>('[data-employee-row]');
        const srcName = srcRow?.dataset.employeeName ?? '';
        const srcDayLabel = srcCell?.dataset.weekdayLabel ?? '';
        const s1 = srcCell?.querySelector<HTMLInputElement>('[data-field="block1Start"]')?.value.trim() ?? '';
        const e1 = srcCell?.querySelector<HTMLInputElement>('[data-field="block1End"]')?.value.trim() ?? '';
        const timeRange = s1 !== '' && e1 !== '' ? ` (${s1}-${e1})` : '';
        planningToolHint.textContent = `Tausch-Ziel waehlen fuer ${srcName} ${srcDayLabel}${timeRange} - Zielzelle antippen, Esc zum Abbrechen.`;
        planningToolHint.hidden = false;
      } else if (toolState.activeTool === 'stamp' && toolState.activeTemplateId !== null) {
        const activeTpl = templatesPanelController?.findTemplateById(toolState.activeTemplateId) ?? null;
        const tplSummary = activeTpl ? `${activeTpl.label} (${formatTemplateTimeHint(activeTpl)})` : 'Vorlage';
        planningToolHint.textContent = `Stempel aktiv: ${tplSummary} - Tage antippen, Esc zum Beenden.`;
        planningToolHint.hidden = false;
      } else if (toolState.activeTool === 'pin') {
        planningToolHint.textContent =
          'Pin-Pinsel aktiv: Klick fixiert einen Auto-Dienst oder gibt einen fixierten/manuellen Dienst fuer die Auto-Planung frei (Esc = Beenden).';
        planningToolHint.hidden = false;
      } else if (toolState.activeTool === 'eraser') {
        planningToolHint.textContent =
          'Radierer aktiv: Klick leert Dienstzeiten einer bearbeitbaren Zelle (Esc = Beenden).';
        planningToolHint.hidden = false;
      } else if (activeCoverageFilter !== null) {
        const dayShortLabels: Record<number, string> = {
          1: 'Mo',
          2: 'Di',
          3: 'Mi',
          4: 'Do',
          5: 'Fr',
          6: 'Sa',
          7: 'So',
        };
        const rule = activeCoverageFilter.rule;
        const eligibleCount = root.querySelectorAll('[data-employee-row].is-coverage-eligible').length;
        planningToolHint.textContent = `Filter aktiv: ${dayShortLabels[activeCoverageFilter.day] ?? `Tag ${activeCoverageFilter.day}`} ${rule.name} (${rule.scopeLabel}) - ${eligibleCount} geeignete Mitarbeitende hervorgehoben (Esc zum Beenden).`;
        planningToolHint.hidden = false;
      } else {
        planningToolHint.textContent = '';
        planningToolHint.hidden = true;
      }
    }
  }

  const COVERAGE_EXCLUDING_NOTE_TOKENS = new Set([
    'ae',
    'azv',
    'bildungsurlaub',
    'bu',
    'feiertag',
    'frei',
    'ka',
    'karenztag',
    'kindkrank',
    'kk',
    'ko',
    'krank',
    'k',
    'krank kind',
    'krank mit attest',
    'krank ohne attest',
    'regenerationstag',
    'rt',
    's',
    'schule',
    'u',
    'urlaub',
  ]);

  function parseStringArrayJson(raw: string | undefined): string[] {
    if (!raw) {
      return [];
    }
    try {
      const parsed: unknown = JSON.parse(raw);
      if (Array.isArray(parsed)) {
        return parsed.filter((item): item is string => typeof item === 'string' && item !== '');
      }
    } catch {
      // ignore invalid JSON
    }
    return [];
  }

  function extractCellMinuteIntervals(cell: HTMLElement): MinuteInterval[] {
    const intervals: MinuteInterval[] = [];
    const s1 = parseHhMmMinutes(cell.querySelector<HTMLInputElement>('[data-field="block1Start"]')?.value ?? '');
    const e1 = parseHhMmMinutes(cell.querySelector<HTMLInputElement>('[data-field="block1End"]')?.value ?? '');
    if (s1 !== null && e1 !== null && e1 > s1) {
      intervals.push({ start: s1, end: e1 });
    }
    const detail = readCellDetailState(cell);
    const s2 = parseHhMmMinutes(detail.block2Start);
    const e2 = parseHhMmMinutes(detail.block2End);
    if (s2 !== null && e2 !== null && e2 > s2) {
      intervals.push({ start: s2, end: e2 });
    }
    for (const extra of detail.additionalBlocks) {
      const se = parseHhMmMinutes(extra.start);
      const ee = parseHhMmMinutes(extra.end);
      if (se !== null && ee !== null && ee > se) {
        intervals.push({ start: se, end: ee });
      }
    }
    return intervals;
  }

  function hasCoverageBlockingAbsence(cell: HTMLElement): boolean {
    if (cell.querySelector('[data-absence-badge]') !== null) {
      return true;
    }
    if (cell.dataset.flextimeDay === '1') {
      return true;
    }
    const detail = readCellDetailState(cell);
    for (const ev of detail.dayEvents) {
      if (ev.start === null && ev.end === null && !ev.countsInGroupCoverage) {
        return true;
      }
    }
    if (detail.dayNote !== '') {
      for (const token of splitNoteTokens(detail.dayNote)) {
        if (
          COVERAGE_EXCLUDING_NOTE_TOKENS.has(token.normalized) ||
          COVERAGE_EXCLUDING_NOTE_TOKENS.has(token.canonical)
        ) {
          return true;
        }
      }
    }
    return false;
  }

  function readRowRemainingMinutes(row: HTMLTableRowElement): number {
    const progress = row.querySelector<HTMLProgressElement>('[data-hours-progress]');
    if (!progress) {
      return 0;
    }
    return Math.round(progress.max - progress.value);
  }

  function readCellGhostHint(cell: HTMLElement): GhostShiftHint | null {
    const block1Start = normalizeTimeInput(cell.dataset.prevBlock1Start ?? '');
    const block1End = normalizeTimeInput(cell.dataset.prevBlock1End ?? '');
    if (block1Start === '' || block1End === '') {
      return null;
    }
    return {
      block1Start,
      block1End,
      block2Start: normalizeTimeInput(cell.dataset.prevBlock2Start ?? ''),
      block2End: normalizeTimeInput(cell.dataset.prevBlock2End ?? ''),
      additionalBlocks: parseAdditionalBlocks(cell.dataset.prevAdditionalBlocks),
    };
  }

  function countRowWeekEarlyLate(row: HTMLTableRowElement): { early: number; late: number } {
    if (!coverageSlotConfigs) {
      return { early: 0, late: 0 };
    }
    let early = 0;
    let late = 0;
    for (let d = 1; d <= 7; d += 1) {
      const cell = row.querySelector<HTMLElement>(`[data-day-cell][data-day="${d}"]`);
      if (!cell || hasCoverageBlockingAbsence(cell)) {
        continue;
      }
      const blocks = extractCellMinuteIntervals(cell);
      if (blocks.length === 0) {
        continue;
      }
      if (doesBlocksCoverWindow(blocks, coverageSlotConfigs.early.startMinutes, coverageSlotConfigs.early.endMinutes)) {
        early += 1;
      }
      if (doesBlocksCoverWindow(blocks, coverageSlotConfigs.late.startMinutes, coverageSlotConfigs.late.endMinutes)) {
        late += 1;
      }
    }
    return { early, late };
  }

  function buildCoverageCellInputsForDay(day: number): CoverageCellInput[] {
    const rowElements = Array.from(root.querySelectorAll<HTMLTableRowElement>('[data-employee-row]'));
    const inputs: CoverageCellInput[] = [];

    for (const row of rowElements) {
      const staffId = row.dataset.staffId ?? '';
      if (staffId === '') {
        continue;
      }
      const cell = row.querySelector<HTMLElement>(`[data-day-cell][data-day="${day}"]`);
      if (!cell) {
        continue;
      }

      const prevCell = day > 1 ? row.querySelector<HTMLElement>(`[data-day-cell][data-day="${day - 1}"]`) : null;
      const nextCell = day < 7 ? row.querySelector<HTMLElement>(`[data-day-cell][data-day="${day + 1}"]`) : null;
      const prevBlocks = prevCell ? extractCellMinuteIntervals(prevCell) : [];
      const nextBlocks = nextCell ? extractCellMinuteIntervals(nextCell) : [];

      let adjacentPrevEndMinutes: number | null = null;
      for (const b of prevBlocks) {
        if (adjacentPrevEndMinutes === null || b.end > adjacentPrevEndMinutes) {
          adjacentPrevEndMinutes = b.end;
        }
      }
      let adjacentNextStartMinutes: number | null = null;
      for (const b of nextBlocks) {
        if (adjacentNextStartMinutes === null || b.start < adjacentNextStartMinutes) {
          adjacentNextStartMinutes = b.start;
        }
      }

      const prevLastEndRaw = row.dataset.prevLastEndMinutes ?? '';
      const prevLastDayRaw = row.dataset.prevLastDay ?? '';
      const parsedPrevEnd = prevLastEndRaw !== '' ? Number.parseInt(prevLastEndRaw, 10) : Number.NaN;
      const parsedPrevDay = prevLastDayRaw !== '' ? Number.parseInt(prevLastDayRaw, 10) : Number.NaN;
      const weekEarlyLate = countRowWeekEarlyLate(row);
      const secondaryAreaIds: string[] = (() => {
        const rawSec = row.dataset.secondaryAreaIds;
        if (!rawSec) {
          return [];
        }
        try {
          const parsed: unknown = JSON.parse(rawSec);
          return Array.isArray(parsed) ? parsed.filter((s): s is string => typeof s === 'string' && s !== '') : [];
        } catch {
          return [];
        }
      })();

      inputs.push({
        staffId,
        day,
        areaId: row.dataset.areaId && row.dataset.areaId.trim() !== '' ? row.dataset.areaId.trim() : null,
        secondaryAreaIds,
        isLocked: cell.dataset.cellLocked === '1' || row.dataset.canEdit !== '1',
        canEdit: row.dataset.canEdit === '1',
        isMinor: row.dataset.isMinor === '1',
        isWholeWeekInactive: row.dataset.isWholeWeekInactive === '1',
        isFlextimeDay: cell.dataset.flextimeDay === '1',
        hasAbsenceNote: hasCoverageBlockingAbsence(cell),
        isQualifiedAdult: row.dataset.isQualifiedAdult === '1',
        isKeyHolder: row.dataset.isKeyHolder === '1',
        blocks: extractCellMinuteIntervals(cell),
        schedulingProfile: parseSchedulingProfileMeta(row.dataset.schedulingProfile),
        remainingMinutes: readRowRemainingMinutes(row),
        prevWeekLastEndMinutes: Number.isInteger(parsedPrevEnd) ? parsedPrevEnd : null,
        prevWeekLastDayOfWeek: Number.isInteger(parsedPrevDay) ? parsedPrevDay : null,
        adjacentPrevEndMinutes,
        adjacentNextStartMinutes,
        currentEarlyCountInWeek: weekEarlyLate.early,
        currentLateCountInWeek: weekEarlyLate.late,
      });
    }

    return inputs;
  }

  const dialogWeekdays: LiveCoverageDialogDayMeta[] = (() => {
    const shortLabels: Record<number, string> = {
      1: 'Mo',
      2: 'Di',
      3: 'Mi',
      4: 'Do',
      5: 'Fr',
      6: 'Sa',
      7: 'So',
    };
    const metas: LiveCoverageDialogDayMeta[] = [];
    for (let d = 1; d <= 7; d += 1) {
      const bar = root.querySelector<HTMLElement>(`[data-coverage-slots-bar][data-day="${d}"]`);
      metas.push({
        day: d,
        shortLabel: bar?.dataset.dayShort ?? shortLabels[d] ?? `T${d}`,
        dateLabel: bar?.dataset.dayDate ?? '',
        isWeekend: d >= 6,
      });
    }
    return metas;
  })();

  const liveCoverageDialog =
    liveCoverageDialogEl instanceof HTMLDialogElement
      ? createLiveCoverageDialog({
          dialog: liveCoverageDialogEl,
          weekNumber: Number.parseInt(weekStr, 10) || 1,
          year: Number.parseInt(yearStr, 10) || 2026,
          weekdays: dialogWeekdays,
          getRules: () => coverageRuleConfigs,
          getDayRows: (day) => buildCoverageCellInputsForDay(day),
          isDayHoliday: (day) => {
            const noticeInput = root.querySelector<HTMLInputElement>(`[data-facility-notice-day="${day}"]`);
            return isFacilityFreeDayNotice(noticeInput?.value ?? '', facilityFreeKeywords);
          },
          isWeekendVisible: () => isWeekendVisible,
          isDraftLive: () => hasUnsavedEdits || isOffline,
          getServerReport: () => latestCoverageReport,
          onHighlightRule: (day, rule) => {
            activeCoverageFilter = { day, rule };
            applyCoverageFilterHighlights();
            const firstEligible = root.querySelector<HTMLTableRowElement>('[data-employee-row].is-coverage-eligible');
            firstEligible?.scrollIntoView({ behavior: 'smooth', block: 'center' });
          },
        })
      : null;

  if (liveCoverageOpenBtn && liveCoverageDialog) {
    liveCoverageOpenBtn.addEventListener('click', () => {
      liveCoverageDialog.openForDay();
    });
  }

  function applyCoverageFilterHighlights(): void {
    const allRows = Array.from(root.querySelectorAll<HTMLTableRowElement>('[data-employee-row]'));
    const allCells = Array.from(root.querySelectorAll<HTMLElement>('[data-day-cell]'));
    for (const row of allRows) {
      row.classList.remove('is-coverage-eligible', 'is-coverage-dimmed');
    }
    for (const cell of allCells) {
      cell.classList.remove('is-coverage-eligible-cell');
    }

    const allRuleButtons = root.querySelectorAll<HTMLButtonElement>('[data-coverage-slot-btn]');
    for (const btn of allRuleButtons) {
      const btnDay = Number.parseInt(btn.dataset.day ?? '0', 10);
      const btnRuleId = btn.dataset.ruleId ?? '';
      const isPressed =
        activeCoverageFilter !== null &&
        activeCoverageFilter.day === btnDay &&
        activeCoverageFilter.rule.id === btnRuleId;
      btn.setAttribute('aria-pressed', isPressed ? 'true' : 'false');
    }

    if (activeCoverageFilter === null) {
      delete root.dataset.coverageFilterDay;
      delete root.dataset.coverageFilterRule;
      applyToolState(toolState);
      return;
    }

    const { day, rule } = activeCoverageFilter;
    root.dataset.coverageFilterDay = String(day);
    root.dataset.coverageFilterRule = rule.id;

    const dayInputs = buildCoverageCellInputsForDay(day);
    const eligibility = evaluateEligibleStaffForRule(day, rule, dayInputs);
    const eligibleSet = new Set(eligibility.filter((item) => item.eligible).map((item) => item.staffId));

    for (const row of allRows) {
      const staffId = row.dataset.staffId ?? '';
      if (eligibleSet.has(staffId)) {
        row.classList.add('is-coverage-eligible');
        const targetCell = row.querySelector<HTMLElement>(`[data-day-cell][data-day="${day}"]`);
        if (targetCell) {
          targetCell.classList.add('is-coverage-eligible-cell');
        }
      } else {
        row.classList.add('is-coverage-dimmed');
      }
    }

    applyToolState(toolState);
  }

  function createAllOkCheckIcon(): SVGSVGElement {
    const svgNs = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(svgNs, 'svg');
    svg.setAttribute('width', '12');
    svg.setAttribute('height', '12');
    svg.setAttribute('viewBox', '0 0 12 12');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('aria-hidden', 'true');
    const path = document.createElementNS(svgNs, 'path');
    path.setAttribute('d', 'M2.25 6.25L4.75 8.75L9.75 3.5');
    path.setAttribute('stroke', 'currentColor');
    path.setAttribute('stroke-width', '1.8');
    path.setAttribute('stroke-linecap', 'round');
    path.setAttribute('stroke-linejoin', 'round');
    svg.append(path);
    return svg;
  }

  function updateCoverageTrafficLights(): void {
    if (coverageRuleConfigs.length === 0) {
      return;
    }

    const dayShortLabels: Record<number, string> = {
      1: 'Mo',
      2: 'Di',
      3: 'Mi',
      4: 'Do',
      5: 'Fr',
      6: 'Sa',
      7: 'So',
    };

    for (let day = 1; day <= 7; day += 1) {
      const bar = root.querySelector<HTMLElement>(`[data-coverage-slots-bar][data-day="${day}"]`);
      if (!bar) {
        continue;
      }

      const noticeInput = root.querySelector<HTMLInputElement>(`[data-facility-notice-day="${day}"]`);
      const isHoliday = isFacilityFreeDayNotice(noticeInput?.value ?? '', facilityFreeKeywords);
      const dayInputs = buildCoverageCellInputsForDay(day);
      const evaluations = evaluateCoverageRulesForDay(day, coverageRuleConfigs, dayInputs, isHoliday);
      const dayLabel = bar.dataset.dayShort ?? dayShortLabels[day] ?? `Tag ${day}`;
      const projection = selectVisibleDayBadges(evaluations, dayLabel);

      const children: HTMLElement[] = [];

      if (projection.mode === 'holiday') {
        const holBtn = document.createElement('button');
        holBtn.type = 'button';
        holBtn.className = 'schedule-slot-pill schedule-slot-pill--holiday';
        holBtn.dataset.coverageHolidayBtn = '';
        holBtn.dataset.day = String(day);
        holBtn.dataset.state = 'holiday';
        holBtn.setAttribute(
          'aria-label',
          `Frei - Feiertag / Einrichtungsfrei am ${dayLabel}. Klicken fuer Live-Details`
        );
        holBtn.title = `Feiertag / Einrichtungsfrei am ${dayLabel}`;
        holBtn.textContent = 'Frei';
        holBtn.addEventListener('click', () => {
          liveCoverageDialog?.openForDay(day);
        });
        children.push(holBtn);
      } else if (projection.mode === 'all_ok') {
        const okBtn = document.createElement('button');
        okBtn.type = 'button';
        okBtn.className = 'schedule-slot-pill schedule-slot-pill--all-ok';
        okBtn.dataset.coverageAllOkBtn = '';
        okBtn.dataset.day = String(day);
        okBtn.dataset.state = 'ok';
        okBtn.setAttribute('aria-label', projection.allOkAriaLabel);
        okBtn.title = projection.allOkAriaLabel;

        const labelSpan = document.createElement('span');
        labelSpan.className = 'schedule-slot-count';
        labelSpan.textContent = projection.allOkLabel;

        okBtn.append(createAllOkCheckIcon(), labelSpan);
        okBtn.addEventListener('click', () => {
          liveCoverageDialog?.openForDay(day);
        });
        children.push(okBtn);
      } else if (projection.mode === 'open') {
        for (const evaluation of projection.visible) {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'schedule-slot-pill';
          btn.dataset.coverageSlotBtn = '';
          btn.dataset.day = String(day);
          btn.dataset.ruleId = evaluation.rule.id;
          btn.dataset.state = evaluation.state;
          const isPressed =
            activeCoverageFilter !== null &&
            activeCoverageFilter.day === day &&
            activeCoverageFilter.rule.id === evaluation.rule.id;
          btn.setAttribute('aria-pressed', isPressed ? 'true' : 'false');
          btn.setAttribute('aria-label', evaluation.ariaLabel);
          btn.title = evaluation.tooltip;

          const dot = document.createElement('span');
          dot.className = 'schedule-slot-dot';
          dot.setAttribute('aria-hidden', 'true');

          const countEl = document.createElement('span');
          countEl.className = 'schedule-slot-count tabular-nums';
          countEl.dataset.slotCount = '';
          countEl.textContent = evaluation.badgeText;

          btn.append(dot, countEl);
          btn.addEventListener('click', () => {
            if (
              activeCoverageFilter !== null &&
              activeCoverageFilter.day === day &&
              activeCoverageFilter.rule.id === evaluation.rule.id
            ) {
              activeCoverageFilter = null;
            } else {
              activeCoverageFilter = { day, rule: evaluation.rule };
            }
            applyCoverageFilterHighlights();
          });
          children.push(btn);
        }

        if (projection.overflowCount > 0) {
          const overflowBtn = document.createElement('button');
          overflowBtn.type = 'button';
          overflowBtn.className = 'schedule-slot-pill schedule-slot-pill--overflow';
          overflowBtn.dataset.coverageOverflowBtn = '';
          overflowBtn.dataset.day = String(day);
          overflowBtn.dataset.state = 'under';
          overflowBtn.setAttribute('aria-label', projection.overflowAriaLabel);
          overflowBtn.title = projection.overflowAriaLabel;
          overflowBtn.textContent = projection.overflowLabel;
          overflowBtn.addEventListener('click', () => {
            liveCoverageDialog?.openForDay(day);
          });
          children.push(overflowBtn);
        }
      }

      bar.replaceChildren(...children);
    }

    if (activeCoverageFilter !== null) {
      applyCoverageFilterHighlights();
    }
    liveCoverageDialog?.refreshIfOpen();
  }

  function updateFairnessCounters(): void {
    const earlyWin = coverageSlotConfigs
      ? { start: coverageSlotConfigs.early.startMinutes, end: coverageSlotConfigs.early.endMinutes }
      : null;
    const lateWin = coverageSlotConfigs
      ? { start: coverageSlotConfigs.late.startMinutes, end: coverageSlotConfigs.late.endMinutes }
      : null;

    const rowElements = root.querySelectorAll<HTMLTableRowElement>('[data-employee-row]');
    for (const row of rowElements) {
      const baseEarly = Number.parseInt(row.dataset.fairnessBaseEarly ?? '0', 10) || 0;
      const baseLate = Number.parseInt(row.dataset.fairnessBaseLate ?? '0', 10) || 0;

      const weekDayBlocks: MinuteInterval[][] = [];
      for (let d = 1; d <= 7; d += 1) {
        const cell = row.querySelector<HTMLElement>(`[data-day-cell][data-day="${d}"]`);
        if (!cell || hasCoverageBlockingAbsence(cell)) {
          weekDayBlocks.push([]);
        } else {
          weekDayBlocks.push(extractCellMinuteIntervals(cell));
        }
      }

      const counts = computeEmployeeFairnessCounts({
        baseEarly,
        baseLate,
        weekDayBlocks,
        earlyWindow: earlyWin,
        lateWindow: lateWin,
        windowLabel: fairnessWindowLabel,
      });

      row.dataset.liveFairnessEarly = String(counts.totalEarly);
      row.dataset.liveFairnessLate = String(counts.totalLate);

      const badge = row.querySelector<HTMLElement>('[data-fairness-badge]');
      if (badge) {
        badge.textContent = counts.label;
        badge.setAttribute('aria-label', counts.ariaLabel);
      }
    }
  }

  function collectGhostCopyCandidates(filterStaffId?: string): GhostCopyCellCandidate[] {
    const candidates: GhostCopyCellCandidate[] = [];
    const rowElements = root.querySelectorAll<HTMLTableRowElement>('[data-employee-row]');
    for (const row of rowElements) {
      const staffId = row.dataset.staffId ?? '';
      if (staffId === '' || (filterStaffId !== undefined && staffId !== filterStaffId)) {
        continue;
      }
      const canEditRow = row.dataset.canEdit === '1';
      const cells = row.querySelectorAll<HTMLElement>('[data-day-cell]');
      for (const cell of cells) {
        const day = Number.parseInt(cell.dataset.day ?? '0', 10);
        if (day < 1 || day > 7) {
          continue;
        }
        if (day >= 6 && !isWeekendVisible) {
          continue;
        }
        candidates.push({
          staffId,
          day,
          isLocked: cell.dataset.cellLocked === '1' || !canEditRow,
          canEdit: canEditRow,
          hasCurrentShiftContent: hasCellShiftContent(cell),
          ghost: readCellGhostHint(cell),
        });
      }
    }
    return candidates;
  }

  function syncGhostHintsUi(): void {
    root.dataset.ghostHints = ghostHintsEnabled ? '1' : '0';

    if (ghostHintsToggleButton) {
      ghostHintsToggleButton.setAttribute('aria-pressed', ghostHintsEnabled ? 'true' : 'false');
      ghostHintsToggleButton.classList.toggle('is-active', ghostHintsEnabled);
      ghostHintsToggleButton.textContent = ghostHintsEnabled ? 'Vorwoche ausblenden' : 'Vorwoche einblenden';
    }

    const weekPlan = planGhostCopy(collectGhostCopyCandidates());
    if (ghostCopyWeekButton) {
      ghostCopyWeekButton.hidden = !ghostHintsEnabled;
      ghostCopyWeekButton.disabled = weekPlan.toCopy.length === 0;
      ghostCopyWeekButton.textContent =
        weekPlan.toCopy.length > 0 ? `Vorwoche uebernehmen (${weekPlan.toCopy.length})` : 'Vorwoche uebernehmen';
    }

    const rowElements = root.querySelectorAll<HTMLTableRowElement>('[data-employee-row]');
    for (const row of rowElements) {
      const staffId = row.dataset.staffId ?? '';
      const rowCopyBtn = row.querySelector<HTMLButtonElement>('[data-ghost-copy-row]');
      if (rowCopyBtn) {
        const rowPlan = planGhostCopy(collectGhostCopyCandidates(staffId));
        rowCopyBtn.hidden = !ghostHintsEnabled || rowPlan.toCopy.length === 0;
      }

      const cells = row.querySelectorAll<HTMLElement>('[data-day-cell]');
      for (const cell of cells) {
        const ghostHintEl = cell.querySelector<HTMLElement>('[data-ghost-hint]');
        if (!ghostHintEl) {
          continue;
        }
        const ghost = readCellGhostHint(cell);
        const isLocked = cell.dataset.cellLocked === '1' || row.dataset.canEdit !== '1';
        const showGhost = ghostHintsEnabled && !isLocked && !hasCellShiftContent(cell) && ghost !== null;
        ghostHintEl.hidden = !showGhost;
        if (ghost !== null) {
          ghostHintEl.textContent = formatGhostHintLabel(ghost);
        }
      }
    }
  }

  function syncReplacementButtonsVisibility(): void {
    const cells = root.querySelectorAll<HTMLElement>('[data-day-cell]');
    for (const cell of cells) {
      const btn = cell.querySelector<HTMLButtonElement>('[data-cell-replacement-btn]');
      if (!btn) {
        continue;
      }
      const isLocked = cell.dataset.cellLocked === '1';
      if (isLocked) {
        const hasOwnOrPrev = extractCellMinuteIntervals(cell).length > 0 || readCellGhostHint(cell) !== null;
        btn.hidden = !hasOwnOrPrev;
      } else {
        const s1 = parseHhMmMinutes(cell.querySelector<HTMLInputElement>('[data-field="block1Start"]')?.value ?? '');
        const e1 = parseHhMmMinutes(cell.querySelector<HTMLInputElement>('[data-field="block1End"]')?.value ?? '');
        btn.hidden = !(s1 !== null && e1 !== null && e1 > s1);
      }
    }
  }

  function refreshLivePlanningIntelligence(): void {
    updateCoverageTrafficLights();
    updateFairnessCounters();
    syncGhostHintsUi();
    syncReplacementButtonsVisibility();
  }

  function applyGhostCopyPlan(plan: GhostCopyPlan): void {
    if (plan.toCopy.length === 0) {
      showToast('Keine leeren, entsperrten Zellen mit Vorwochen-Dienst gefunden.', 'error');
      return;
    }

    const touchedRows = new Set<HTMLTableRowElement>();
    for (const item of plan.toCopy) {
      const cell = findDayCellElement(item.staffId, item.day);
      if (!cell) {
        continue;
      }
      const row = cell.closest<HTMLTableRowElement>('[data-employee-row]');
      const currentDetail = readCellDetailState(cell);
      const nextDetail: DayDetailState = {
        ...currentDetail,
        block1Start: item.ghost.block1Start,
        block1End: item.ghost.block1End,
        block2Start: item.ghost.block2Start,
        block2End: item.ghost.block2End,
        additionalBlocks: item.ghost.additionalBlocks.map((b) => ({ start: b.start, end: b.end })),
      };
      writeCellDetailState(cell, nextDetail, keywordGroups);
      setCellPlanningStatus(cell, 'manual');
      if (row) {
        touchedRows.add(row);
      }
    }

    for (const row of touchedRows) {
      updateLiveRowProgressFromDom(row);
    }

    syncAutomationToolbar();
    refreshLivePlanningIntelligence();
    pushUndoSnapshot();
    markEditedAndSchedulePreview();

    const skippedParts: string[] = [];
    if (plan.skippedLocked > 0) {
      skippedParts.push(`${plan.skippedLocked} gesperrt`);
    }
    if (plan.skippedFilled > 0) {
      skippedParts.push(`${plan.skippedFilled} bereits belegt`);
    }
    const suffix = skippedParts.length > 0 ? ` (${skippedParts.join(', ')} uebersprungen)` : '';
    showToast(`${plan.toCopy.length} Dienst(e) aus der Vorwoche uebernommen${suffix}.`, 'success');
  }

  function openReplacementFinderForCell(cell: HTMLElement): void {
    if (!replacementDialogController || !coverageSlotConfigs) {
      return;
    }
    const sourceRow = cell.closest<HTMLTableRowElement>('[data-employee-row]');
    if (!sourceRow) {
      return;
    }

    const staffId = cell.dataset.staffId ?? sourceRow.dataset.staffId ?? '';
    const day = Number.parseInt(cell.dataset.day ?? '0', 10);
    if (staffId === '' || day < 1 || day > 7) {
      return;
    }

    const isSourceLocked = cell.dataset.cellLocked === '1' || sourceRow.dataset.canEdit !== '1';
    const detail = readCellDetailState(cell);
    let block1Start = normalizeTimeInput(detail.block1Start);
    let block1End = normalizeTimeInput(detail.block1End);
    let block2Start = normalizeTimeInput(detail.block2Start);
    let block2End = normalizeTimeInput(detail.block2End);
    let additionalBlocks = detail.additionalBlocks.map((b) => ({
      start: normalizeTimeInput(b.start),
      end: normalizeTimeInput(b.end),
    }));

    if (block1Start === '' || block1End === '') {
      const prevGhost = readCellGhostHint(cell);
      if (prevGhost !== null) {
        block1Start = prevGhost.block1Start;
        block1End = prevGhost.block1End;
        block2Start = prevGhost.block2Start;
        block2End = prevGhost.block2End;
        additionalBlocks = prevGhost.additionalBlocks.map((b) => ({ start: b.start, end: b.end }));
      }
    }

    const s1 = parseHhMmMinutes(block1Start);
    const e1 = parseHhMmMinutes(block1End);
    if (s1 === null || e1 === null || e1 <= s1) {
      showToast('Bitte zuerst eine gueltige Dienstzeit fuer die Ersatzsuche eingeben.', 'error');
      return;
    }

    let minStart = s1;
    let maxEnd = e1;
    let grossMinutes = e1 - s1;
    const s2 = parseHhMmMinutes(block2Start);
    const e2 = parseHhMmMinutes(block2End);
    if (s2 !== null && e2 !== null && e2 > s2) {
      minStart = Math.min(minStart, s2);
      maxEnd = Math.max(maxEnd, e2);
      grossMinutes += e2 - s2;
    }
    for (const extra of additionalBlocks) {
      const se = parseHhMmMinutes(extra.start);
      const ee = parseHhMmMinutes(extra.end);
      if (se !== null && ee !== null && ee > se) {
        minStart = Math.min(minStart, se);
        maxEnd = Math.max(maxEnd, ee);
        grossMinutes += ee - se;
      }
    }

    const shiftNetMinutes = Math.max(
      0,
      grossMinutes - lookupStatutoryBreakMinutes(grossMinutes, sourceRow.dataset.isMinor === '1', breakMode)
    );
    const slotKind = classifyShiftSlotKind(minStart, maxEnd, coverageSlotConfigs);

    const target: ReplacementTargetShift = {
      staffId,
      staffName: sourceRow.dataset.employeeName ?? '',
      areaId:
        sourceRow.dataset.areaId !== undefined && sourceRow.dataset.areaId !== '' ? sourceRow.dataset.areaId : null,
      day,
      dayLabel: cell.dataset.weekdayLabel ?? `Tag ${day}`,
      isSourceLocked,
      block1Start,
      block1End,
      block2Start,
      block2End,
      additionalBlocks,
      startMinutes: minStart,
      endMinutes: maxEnd,
      shiftNetMinutes,
      slotKind,
    };

    const rowElements = Array.from(root.querySelectorAll<HTMLTableRowElement>('[data-employee-row]'));
    const candidateInputs: ReplacementCandidateInput[] = [];

    for (const row of rowElements) {
      const candStaffId = row.dataset.staffId ?? '';
      if (candStaffId === '') {
        continue;
      }
      const candCell = row.querySelector<HTMLElement>(`[data-day-cell][data-day="${day}"]`);
      if (!candCell) {
        continue;
      }

      const prevCell = day > 1 ? row.querySelector<HTMLElement>(`[data-day-cell][data-day="${day - 1}"]`) : null;
      const nextCell = day < 7 ? row.querySelector<HTMLElement>(`[data-day-cell][data-day="${day + 1}"]`) : null;
      const prevBlocks = prevCell ? extractCellMinuteIntervals(prevCell) : [];
      const nextBlocks = nextCell ? extractCellMinuteIntervals(nextCell) : [];

      let prevEndMinutes: number | null = null;
      let prevDayGap = 1;
      for (const b of prevBlocks) {
        if (prevEndMinutes === null || b.end > prevEndMinutes) {
          prevEndMinutes = b.end;
        }
      }
      if (day === 1) {
        const prevLastEndRaw = row.dataset.prevLastEndMinutes ?? '';
        const prevLastDayRaw = row.dataset.prevLastDay ?? '';
        const parsedPrevEnd = prevLastEndRaw !== '' ? Number.parseInt(prevLastEndRaw, 10) : Number.NaN;
        const parsedPrevDay = prevLastDayRaw !== '' ? Number.parseInt(prevLastDayRaw, 10) : Number.NaN;
        if (Number.isInteger(parsedPrevEnd) && Number.isInteger(parsedPrevDay)) {
          prevEndMinutes = parsedPrevEnd;
          prevDayGap = 8 - parsedPrevDay;
        }
      }

      let nextStartMinutes: number | null = null;
      for (const b of nextBlocks) {
        if (nextStartMinutes === null || b.start < nextStartMinutes) {
          nextStartMinutes = b.start;
        }
      }

      const weekEarlyLate = countRowWeekEarlyLate(row);
      const liveEarly = Number.parseInt(row.dataset.liveFairnessEarly ?? row.dataset.fairnessBaseEarly ?? '0', 10) || 0;
      const liveLate = Number.parseInt(row.dataset.liveFairnessLate ?? row.dataset.fairnessBaseLate ?? '0', 10) || 0;

      candidateInputs.push({
        staffId: candStaffId,
        displayName: row.dataset.employeeName ?? '',
        areaId: row.dataset.areaId !== undefined && row.dataset.areaId !== '' ? row.dataset.areaId : null,
        areaName: row.dataset.areaName !== undefined && row.dataset.areaName !== '' ? row.dataset.areaName : null,
        secondaryAreaIds: parseStringArrayJson(row.dataset.secondaryAreaIds),
        canEdit: row.dataset.canEdit === '1',
        isLockedOnDay: candCell.dataset.cellLocked === '1' || hasCoverageBlockingAbsence(candCell),
        isWholeWeekInactive: row.dataset.isWholeWeekInactive === '1',
        isMinor: row.dataset.isMinor === '1',
        isQualifiedAdult: row.dataset.isQualifiedAdult === '1',
        isKeyHolder: row.dataset.isKeyHolder === '1',
        hasShiftOnDay: extractCellMinuteIntervals(candCell).length > 0,
        remainingMinutes: readRowRemainingMinutes(row),
        fairnessEarly: liveEarly,
        fairnessLate: liveLate,
        schedulingProfile: parseSchedulingProfileMeta(row.dataset.schedulingProfile),
        prevEndMinutes,
        prevDayGap,
        nextStartMinutes,
        currentEarlyCountInWeek: weekEarlyLate.early,
        currentLateCountInWeek: weekEarlyLate.late,
      });
    }

    const searchResult = findReplacementCandidates(target, candidateInputs, 5);
    replacementDialogController.open({
      result: searchResult,
      onAssign: (chosenCandidate, clearSourceCell) => {
        const targetCell = findDayCellElement(chosenCandidate.staffId, target.day);
        if (!targetCell) {
          return;
        }
        const targetRow = targetCell.closest<HTMLTableRowElement>('[data-employee-row]');
        const targetDetail = readCellDetailState(targetCell);
        const updatedTargetDetail: DayDetailState = {
          ...targetDetail,
          block1Start: target.block1Start,
          block1End: target.block1End,
          block2Start: target.block2Start,
          block2End: target.block2End,
          additionalBlocks: target.additionalBlocks.map((b) => ({ start: b.start, end: b.end })),
        };
        writeCellDetailState(targetCell, updatedTargetDetail, keywordGroups);
        setCellPlanningStatus(targetCell, 'manual');

        if (!target.isSourceLocked && clearSourceCell) {
          const currentSourceDetail = readCellDetailState(cell);
          const clearedSourceDetail: DayDetailState = {
            ...currentSourceDetail,
            block1Start: '',
            block1End: '',
            block2Start: '',
            block2End: '',
            additionalBlocks: [],
          };
          writeCellDetailState(cell, clearedSourceDetail, keywordGroups);
          setCellPlanningStatus(cell, hasCellShiftContent(cell) ? 'manual' : 'auto');
        }

        if (targetRow) {
          updateLiveRowProgressFromDom(targetRow);
        }
        if (sourceRow && sourceRow !== targetRow) {
          updateLiveRowProgressFromDom(sourceRow);
        }

        syncAutomationToolbar();
        refreshLivePlanningIntelligence();
        pushUndoSnapshot();
        markEditedAndSchedulePreview();
        showToast(
          `Ersatz uebernommen: ${chosenCandidate.displayName} am ${target.dayLabel} (${target.block1Start}-${target.block1End}).`,
          'success'
        );
      },
    });
  }

  function buildSwapCellSnapshot(cell: HTMLElement): SwapCellSnapshot | null {
    const row = cell.closest<HTMLTableRowElement>('[data-employee-row]');
    if (!row) {
      return null;
    }
    const staffId = cell.dataset.staffId ?? row.dataset.staffId ?? '';
    const day = Number.parseInt(cell.dataset.day ?? '0', 10);
    if (staffId === '' || !Number.isInteger(day) || day < 1 || day > 7) {
      return null;
    }
    const detail = readCellDetailState(cell);
    const dailyTargets = parseRowDailyTargets(row);
    const targetNetMinutes = dailyTargets[String(day)] ?? 0;
    const avgDailyNetMinutes = Number.parseInt(row.dataset.avgDailyNetMinutes ?? '0', 10);

    return {
      staffId,
      staffName: row.dataset.employeeName ?? '',
      day,
      dayLabel: cell.dataset.weekdayLabel ?? `Tag ${day}`,
      isLocked: cell.dataset.cellLocked === '1' || row.dataset.canEdit !== '1',
      isMinor: row.dataset.isMinor === '1',
      targetNetMinutes: Number.isFinite(targetNetMinutes) ? targetNetMinutes : 0,
      avgDailyNetMinutes: Number.isFinite(avgDailyNetMinutes) ? avgDailyNetMinutes : 0,
      block1Start: normalizeTimeInput(detail.block1Start),
      block1End: normalizeTimeInput(detail.block1End),
      block2Start: normalizeTimeInput(detail.block2Start),
      block2End: normalizeTimeInput(detail.block2End),
      additionalBlocks: detail.additionalBlocks.map((pair) => ({
        start: normalizeTimeInput(pair.start),
        end: normalizeTimeInput(pair.end),
      })),
    };
  }

  function applyPlacementToCell(
    cell: HTMLElement,
    placement: ComputedShiftPlacement,
    clearFlextimeWhenEmpty: boolean
  ): void {
    const currentDetail = readCellDetailState(cell);
    const isNowEmpty =
      placement.block1Start === '' &&
      placement.block1End === '' &&
      placement.block2Start === '' &&
      placement.block2End === '' &&
      placement.additionalBlocks.length === 0;

    const nextDetail: DayDetailState = {
      ...currentDetail,
      block1Start: placement.block1Start,
      block1End: placement.block1End,
      block2Start: placement.block2Start,
      block2End: placement.block2End,
      additionalBlocks: placement.additionalBlocks.map((b) => ({ start: b.start, end: b.end })),
      isFlextimeDay: isNowEmpty && clearFlextimeWhenEmpty ? false : currentDetail.isFlextimeDay,
      flextimeLabel: isNowEmpty && clearFlextimeWhenEmpty ? '' : currentDetail.flextimeLabel,
    };

    writeCellDetailState(cell, nextDetail, keywordGroups);
    setCellPlanningStatus(cell, isNowEmpty ? 'auto' : 'manual');
  }

  function executeResolvedSwap(evaluation: ShiftSwapEvaluation, mode: ShiftSwapMode): void {
    const sourceCell = findDayCellElement(evaluation.effectiveSource.staffId, evaluation.effectiveSource.day);
    const targetCell = findDayCellElement(evaluation.effectiveTarget.staffId, evaluation.effectiveTarget.day);
    if (!sourceCell || !targetCell) {
      return;
    }

    const { sourceAfter, targetAfter } = resolveShiftSwapPlacements(evaluation, mode, breakMode);
    if (
      sourceAfter.outOfBounds ||
      targetAfter.outOfBounds ||
      sourceAfter.noTargetAvailable ||
      targetAfter.noTargetAvailable
    ) {
      showToast('Tausch konnte mit dieser Option nicht innerhalb 00:00-23:59 berechnet werden.', 'error');
      return;
    }

    applyPlacementToCell(sourceCell, sourceAfter, evaluation.isMoveToEmpty);
    applyPlacementToCell(targetCell, targetAfter, false);

    const sourceRow = sourceCell.closest<HTMLTableRowElement>('[data-employee-row]');
    const targetRow = targetCell.closest<HTMLTableRowElement>('[data-employee-row]');
    if (sourceRow) {
      updateLiveRowProgressFromDom(sourceRow);
    }
    if (targetRow && targetRow !== sourceRow) {
      updateLiveRowProgressFromDom(targetRow);
    }

    syncAutomationToolbar();
    refreshLivePlanningIntelligence();
    pushUndoSnapshot();
    markEditedAndSchedulePreview();

    showToast(
      evaluation.isMoveToEmpty
        ? `Dienst verschoben nach ${evaluation.effectiveTarget.staffName} (${evaluation.effectiveTarget.dayLabel}).`
        : `Dienste getauscht: ${evaluation.effectiveSource.staffName} (${evaluation.effectiveSource.dayLabel}) <-> ${evaluation.effectiveTarget.staffName} (${evaluation.effectiveTarget.dayLabel}).`,
      'success'
    );
  }

  function initiateCellSwap(sourceCell: HTMLElement, targetCell: HTMLElement): void {
    const sourceSnap = buildSwapCellSnapshot(sourceCell);
    const targetSnap = buildSwapCellSnapshot(targetCell);
    if (!sourceSnap || !targetSnap) {
      return;
    }

    const evaluation = evaluateShiftSwap(sourceSnap, targetSnap);
    if (!evaluation.canExecute) {
      if (evaluation.reason === 'locked') {
        showToast('Gesperrte Zelle (Abwesenheit/Abordnung) kann nicht getauscht werden.', 'error');
      } else if (evaluation.reason === 'incomplete_time') {
        showToast('Bitte vollstaendige Dienstzeiten (von und bis) fuer den Tausch angeben.', 'error');
      }
      return;
    }

    if (!evaluation.requiresModeDialog || !swapModeDialogController) {
      executeResolvedSwap(evaluation, 'exact_1to1');
      return;
    }

    swapModeDialogController.open({
      evaluation,
      breakMode,
      onSelect: (chosenMode) => {
        executeResolvedSwap(evaluation, chosenMode);
      },
    });
  }

  function applyTemplateToCell(cell: HTMLElement, template: ScopedShiftTimeTemplate): void {
    const row = cell.closest<HTMLTableRowElement>('[data-employee-row]');
    const isLocked = cell.dataset.cellLocked === '1' || row?.dataset.canEdit !== '1';
    if (isLocked || !row) {
      showToast('Gesperrte Zelle (Abwesenheit/Abordnung) kann nicht bestempelt werden.', 'error');
      return;
    }

    const dayKey = cell.dataset.day ?? '';
    const dailyTargets = parseRowDailyTargets(row);
    const weekdayTargetNetMinutes = dailyTargets[dayKey] ?? 0;
    const avgDailyNetMinutes = Number.parseInt(row.dataset.avgDailyNetMinutes ?? '0', 10);
    const isMinor = row.dataset.isMinor === '1';

    const resolved = applyTimeTemplate({
      template,
      weekdayTargetNetMinutes,
      avgDailyNetMinutes: Number.isFinite(avgDailyNetMinutes) ? avgDailyNetMinutes : 0,
      isMinor,
      breakMode,
    });

    if (!resolved.ok) {
      showToast(resolved.warningMessage ?? 'Zeitvorlage konnte nicht angewendet werden.', 'error');
      return;
    }

    const currentDetail = readCellDetailState(cell);
    const nextDetail: DayDetailState = {
      ...currentDetail,
      block1Start: resolved.block1Start,
      block1End: resolved.block1End,
      block2Start: '',
      block2End: '',
      additionalBlocks: [],
    };
    writeCellDetailState(cell, nextDetail, keywordGroups);
    setCellPlanningStatus(cell, 'manual');
    updateLiveRowProgressFromDom(row);
    syncAutomationToolbar();
    refreshLivePlanningIntelligence();
    pushUndoSnapshot();
    markEditedAndSchedulePreview();
  }

  function clearDropTargetHighlights(): void {
    const highlighted = root.querySelectorAll<HTMLElement>('[data-day-cell].is-drop-target');
    for (const el of highlighted) {
      el.classList.remove('is-drop-target');
    }
    const dragging = root.querySelectorAll<HTMLElement>('[data-day-cell].is-dragging');
    for (const el of dragging) {
      el.classList.remove('is-dragging');
    }
  }

  if (canEditAny && templateBarElement) {
    const parsedYear = Number.parseInt(yearStr, 10);
    templatesPanelController = new TimeTemplatesPanelController({
      root,
      barElement: templateBarElement,
      dialogElement: templatesDialogElement instanceof HTMLDialogElement ? templatesDialogElement : null,
      year: Number.isFinite(parsedYear) ? parsedYear : new Date().getFullYear(),
      onToggleStamp: (template) => {
        applyToolState(toggleStampTemplateTool(toolState, template.id));
      },
      onTemplateDragStart: (template) => {
        activeDragKind = 'template';
        draggedTemplate = template;
        draggedCellElement = null;
      },
      onTemplateDragEnd: () => {
        activeDragKind = null;
        draggedTemplate = null;
        clearDropTargetHighlights();
      },
      onTemplateRemoved: (templateId) => {
        if (toolState.activeTool === 'stamp' && toolState.activeTemplateId === templateId) {
          applyToolState(resetPlanningToolState());
        }
      },
      onToast: showToast,
    });
  }

  function syncAutoDurationToggleUi(): void {
    if (!autoDurationToggle) {
      return;
    }
    autoDurationToggle.setAttribute('aria-pressed', autoDurationEnabled ? 'true' : 'false');
    autoDurationToggle.classList.toggle('is-active', autoDurationEnabled);
    autoDurationToggle.textContent = autoDurationEnabled ? 'Auto-Dauer: An' : 'Auto-Dauer: Aus';
  }

  for (const btn of planningToolButtons) {
    btn.addEventListener('click', () => {
      const toolVal = btn.dataset.planningTool;
      if (toolVal === 'select' || toolVal === 'pin' || toolVal === 'eraser') {
        applyToolState(activateBasePlanningTool(toolVal));
      }
    });
  }

  if (autoDurationToggle) {
    autoDurationToggle.addEventListener('click', () => {
      autoDurationEnabled = !autoDurationEnabled;
      try {
        window.localStorage.setItem('schedule_auto_duration_enabled', autoDurationEnabled ? '1' : '0');
      } catch {
        // Ignore private browsing storage limits
      }
      syncAutoDurationToggleUi();
    });
    syncAutoDurationToggleUi();
  }

  function getEditableDayCells(): HTMLElement[] {
    return Array.from(root.querySelectorAll<HTMLElement>('[data-day-cell]')).filter((cell) => {
      const row = cell.closest<HTMLTableRowElement>('[data-employee-row]');
      return cell.dataset.cellLocked !== '1' && row?.dataset.canEdit === '1';
    });
  }

  function executeUnpinAllInWeek(): void {
    const editableCells = getEditableDayCells();
    let changedCount = 0;
    for (const cell of editableCells) {
      if (!hasCellShiftContent(cell)) {
        continue;
      }
      if (readCellPlanningStatus(cell) === 'pinned') {
        setCellPlanningStatus(cell, 'auto');
        changedCount += 1;
      }
    }

    if (changedCount > 0) {
      syncAutomationToolbar();
      pushUndoSnapshot();
      markEditedAndSchedulePreview();
      showToast(
        `${changedCount} Fixierung(en) in KW ${weekStr}/${yearStr} geloest - bitte speichern oder direkt neu vervollstaendigen.`,
        'success'
      );
    }
  }

  function openUnpinWeekDialog(): void {
    const editableCells = getEditableDayCells();
    const pinnedCount = countEditablePinnedCells(
      editableCells.map((cell) => ({
        status: readCellPlanningStatus(cell),
        hasShiftContent: hasCellShiftContent(cell),
        isLocked: false,
      }))
    );
    if (pinnedCount === 0) {
      showToast('In dieser Woche sind keine fixierten Dienste vorhanden.', 'info');
      return;
    }

    if (unpinWeekDialog) {
      if (unpinWeekSummaryEl) {
        unpinWeekSummaryEl.textContent =
          pinnedCount === 1
            ? `1 fixierter Dienst in KW ${weekStr}/${yearStr} wird wieder fuer die Auto-Planung freigegeben.`
            : `${pinnedCount} fixierte Dienste in KW ${weekStr}/${yearStr} werden wieder fuer die Auto-Planung freigegeben.`;
      }
      if (!unpinWeekDialog.open) {
        unpinWeekDialog.showModal();
      }
      return;
    }

    executeUnpinAllInWeek();
  }

  if (confirmUnpinWeekButton && unpinWeekDialog) {
    confirmUnpinWeekButton.addEventListener('click', () => {
      unpinWeekDialog.close();
      executeUnpinAllInWeek();
    });
  }

  if (unpinAllButton) {
    unpinAllButton.addEventListener('click', () => {
      openUnpinWeekDialog();
    });
  }

  if (bulkPinButton) {
    bulkPinButton.addEventListener('click', () => {
      const editableCells = getEditableDayCells();
      const plan = resolveBulkPinAction(
        editableCells.map((cell) => ({
          status: readCellPlanningStatus(cell),
          hasShiftContent: hasCellShiftContent(cell),
          isLocked: false,
        }))
      );
      if (plan.mode === 'none') {
        return;
      }

      if (plan.mode === 'unpin_all') {
        openUnpinWeekDialog();
        return;
      }

      let changedCount = 0;
      for (const cell of editableCells) {
        if (!hasCellShiftContent(cell)) {
          continue;
        }
        const status = readCellPlanningStatus(cell);
        if (status === 'auto') {
          setCellPlanningStatus(cell, 'pinned');
          changedCount += 1;
        }
      }

      if (changedCount > 0) {
        syncAutomationToolbar();
        pushUndoSnapshot();
        markEditedAndSchedulePreview();
        showToast(`${changedCount} Auto-Dienst(e) fixiert.`, 'success');
      }
    });
  }

  if (undoButton) {
    undoButton.addEventListener('click', performUndo);
  }
  if (redoButton) {
    redoButton.addEventListener('click', performRedo);
  }

  // Local auto-draft recovery banner check on initial boot
  if (localDraftKey !== '' && localDraftBannerEl) {
    const recoverable = loadRecoverableLocalDraft(
      window.localStorage,
      localDraftKey,
      localDraftBaselineFingerprint,
      currentServerRevision
    );
    if (recoverable !== null) {
      const messageEl = localDraftBannerEl.querySelector<HTMLElement>('[data-local-draft-message]');
      const conflictEl = localDraftBannerEl.querySelector<HTMLElement>('[data-local-draft-conflict]');
      const restoreBtn = localDraftBannerEl.querySelector<HTMLButtonElement>('[data-local-draft-restore]');
      const discardBtn = localDraftBannerEl.querySelector<HTMLButtonElement>('[data-local-draft-discard]');

      if (messageEl) {
        messageEl.textContent = `Nicht gespeicherten Entwurf von ${recoverable.savedAtLabel} Uhr gefunden.`;
      }
      if (conflictEl) {
        conflictEl.hidden = !recoverable.hasServerConflict;
      }
      localDraftBannerEl.hidden = false;

      if (restoreBtn) {
        restoreBtn.addEventListener('click', () => {
          const merged = applyLocalDraftToPayload(
            collectPayload(),
            recoverable.draft.rows,
            recoverable.draft.coveredStaffIds
          );
          applySnapshotToDom(merged);
          pushUndoSnapshot();
          localDraftBannerEl.hidden = true;
          updateLocalDraftStatusBadge(recoverable.savedAtLabel);
          showToast(`Lokaler Entwurf von ${recoverable.savedAtLabel} Uhr wiederhergestellt.`, 'success');
        });
      }

      if (discardBtn) {
        discardBtn.addEventListener('click', () => {
          clearLocalDraftAndUi();
          showToast('Lokaler Entwurf verworfen.', 'info');
        });
      }
    }
  }

  // Previous-week ghost hints toggle + week/row 1-click copy triggers
  if (ghostHintsToggleButton) {
    ghostHintsToggleButton.addEventListener('click', () => {
      ghostHintsEnabled = !ghostHintsEnabled;
      try {
        window.localStorage.setItem(GHOST_HINTS_STORAGE_KEY, ghostHintsEnabled ? '1' : '0');
      } catch {
        // Ignore private browsing storage restrictions
      }
      syncGhostHintsUi();
    });
  }

  if (ghostCopyWeekButton) {
    ghostCopyWeekButton.addEventListener('click', () => {
      const plan = planGhostCopy(collectGhostCopyCandidates());
      applyGhostCopyPlan(plan);
    });
  }

  const rowGhostCopyButtons = root.querySelectorAll<HTMLButtonElement>('[data-ghost-copy-row]');
  for (const rowCopyBtn of rowGhostCopyButtons) {
    rowCopyBtn.addEventListener('click', (event: MouseEvent) => {
      event.stopPropagation();
      const row = rowCopyBtn.closest<HTMLTableRowElement>('[data-employee-row]');
      const staffId = row?.dataset.staffId ?? '';
      if (staffId === '') {
        return;
      }
      const plan = planGhostCopy(collectGhostCopyCandidates(staffId));
      applyGhostCopyPlan(plan);
    });
  }

  // 1-click replacement finder triggers on shift & locked absence cells
  const replacementButtons = root.querySelectorAll<HTMLButtonElement>('[data-cell-replacement-btn]');
  for (const repBtn of replacementButtons) {
    repBtn.addEventListener('click', (event: MouseEvent) => {
      if (toolState.activeTool !== 'select' || toolState.swapSource !== null) {
        return;
      }
      event.stopPropagation();
      const cell = repBtn.closest<HTMLElement>('[data-day-cell]');
      if (cell) {
        openReplacementFinderForCell(cell);
      }
    });
  }

  // Row selection for Contextual Time Template Bar (click or keyboard focus on any editable employee row)
  if (templatesPanelController) {
    const editableRows = root.querySelectorAll<HTMLTableRowElement>('[data-employee-row][data-can-edit="1"]');
    for (const row of editableRows) {
      row.addEventListener('click', () => {
        templatesPanelController?.selectRow(row);
      });
      row.addEventListener('focusin', () => {
        templatesPanelController?.selectRow(row);
      });
    }
  }

  // Drag & Drop (unlocked shift cells + time template chips) & Keyboard/Click Swap buttons
  if (canEditAny) {
    const editableDayCells = root.querySelectorAll<HTMLElement>('[data-day-cell]');
    for (const cell of editableDayCells) {
      const row = cell.closest<HTMLTableRowElement>('[data-employee-row]');
      const isEditableUnlocked = cell.dataset.cellLocked !== '1' && row?.dataset.canEdit === '1';

      if (isEditableUnlocked) {
        cell.draggable = true;
      }

      const swapBtn = cell.querySelector<HTMLButtonElement>('[data-cell-swap-btn]');
      if (swapBtn && isEditableUnlocked) {
        swapBtn.addEventListener('click', (event: MouseEvent) => {
          if (toolState.activeTool !== 'select') {
            return;
          }
          event.stopPropagation();

          const staffId = cell.dataset.staffId ?? '';
          const day = Number.parseInt(cell.dataset.day ?? '0', 10);
          if (staffId === '' || !Number.isInteger(day)) {
            return;
          }

          if (toolState.swapSource !== null) {
            const existingSrc = findDayCellElement(toolState.swapSource.staffId, toolState.swapSource.day);
            if (toolState.swapSource.staffId === staffId && toolState.swapSource.day === day) {
              applyToolState(resetPlanningToolState());
              return;
            }
            applyToolState(resetPlanningToolState());
            if (existingSrc) {
              initiateCellSwap(existingSrc, cell);
            }
            return;
          }

          if (!hasCellShiftContent(cell)) {
            showToast('Bitte zuerst eine belegte Schicht als Tausch-Quelle waehlen.', 'error');
            return;
          }

          applyToolState(toggleKeyboardSwapSource(toolState, { staffId, day }));
        });
      }

      cell.addEventListener('dragstart', (event: DragEvent) => {
        if (toolState.activeTool !== 'select' || !isEditableUnlocked) {
          event.preventDefault();
          return;
        }
        const originTarget = event.target;
        if (originTarget instanceof HTMLInputElement || originTarget instanceof HTMLTextAreaElement) {
          event.preventDefault();
          return;
        }
        if (!hasCellShiftContent(cell)) {
          event.preventDefault();
          return;
        }
        activeDragKind = 'cell';
        draggedCellElement = cell;
        draggedTemplate = null;
        cell.classList.add('is-dragging');
        if (event.dataTransfer) {
          event.dataTransfer.effectAllowed = 'move';
          event.dataTransfer.setData(
            'application/x-schedule-cell',
            JSON.stringify({ staffId: cell.dataset.staffId ?? '', day: Number(cell.dataset.day ?? '0') })
          );
          event.dataTransfer.setData('text/plain', `${cell.dataset.staffId ?? ''}:${cell.dataset.day ?? ''}`);
        }
      });

      cell.addEventListener('dragend', () => {
        activeDragKind = null;
        draggedCellElement = null;
        clearDropTargetHighlights();
      });

      cell.addEventListener('dragover', (event: DragEvent) => {
        const dtTypes = event.dataTransfer ? Array.from(event.dataTransfer.types) : [];
        const isCellDrag = activeDragKind === 'cell' || dtTypes.includes('application/x-schedule-cell');
        const isTemplateDrag = activeDragKind === 'template' || dtTypes.includes('application/x-schedule-template');
        if (!isCellDrag && !isTemplateDrag) {
          return;
        }
        if (!isEditableUnlocked) {
          return;
        }
        if (isCellDrag && draggedCellElement === cell) {
          return;
        }
        event.preventDefault();
        if (event.dataTransfer) {
          event.dataTransfer.dropEffect = isTemplateDrag ? 'copy' : 'move';
        }
        cell.classList.add('is-drop-target');
      });

      cell.addEventListener('dragleave', (event: DragEvent) => {
        const related = event.relatedTarget;
        if (related instanceof Node && cell.contains(related)) {
          return;
        }
        cell.classList.remove('is-drop-target');
      });

      cell.addEventListener('drop', (event: DragEvent) => {
        event.preventDefault();
        cell.classList.remove('is-drop-target');

        const templateIdFromTransfer = event.dataTransfer?.getData('application/x-schedule-template') ?? '';
        const resolvedTemplate =
          draggedTemplate ??
          (templateIdFromTransfer !== ''
            ? (templatesPanelController?.findTemplateById(templateIdFromTransfer) ?? null)
            : null);

        if (activeDragKind === 'template' || resolvedTemplate !== null) {
          activeDragKind = null;
          draggedTemplate = null;
          clearDropTargetHighlights();
          if (resolvedTemplate !== null) {
            applyTemplateToCell(cell, resolvedTemplate);
          }
          return;
        }

        let sourceCell = draggedCellElement;
        if (!sourceCell && event.dataTransfer) {
          const rawCellPayload = event.dataTransfer.getData('application/x-schedule-cell');
          if (rawCellPayload !== '') {
            try {
              const parsed: unknown = JSON.parse(rawCellPayload);
              if (
                typeof parsed === 'object' &&
                parsed !== null &&
                'staffId' in parsed &&
                'day' in parsed &&
                typeof parsed.staffId === 'string' &&
                typeof parsed.day === 'number'
              ) {
                sourceCell = findDayCellElement(parsed.staffId, parsed.day);
              }
            } catch {
              sourceCell = null;
            }
          }
        }

        activeDragKind = null;
        draggedCellElement = null;
        clearDropTargetHighlights();

        if (!sourceCell) {
          return;
        }

        if (!isEditableUnlocked) {
          showToast('Gesperrte Zelle (Abwesenheit/Abordnung) kann nicht getauscht werden.', 'error');
          return;
        }

        initiateCellSwap(sourceCell, cell);
      });
    }
  }

  // Capture clicks on schedule cells when Pin-Brush, Eraser, Stamp-Brush, or Keyboard Swap target selection is active
  root.addEventListener(
    'click',
    (event: MouseEvent) => {
      const target = event.target;
      if (!(target instanceof Element)) {
        return;
      }

      if (toolState.swapSource !== null) {
        if (target.closest('[data-cell-swap-btn]')) {
          return;
        }
        const targetCell = target.closest<HTMLElement>('[data-day-cell]');
        if (!targetCell) {
          return;
        }
        event.preventDefault();
        event.stopPropagation();

        const sourceCell = findDayCellElement(toolState.swapSource.staffId, toolState.swapSource.day);
        applyToolState(resetPlanningToolState());
        if (sourceCell && sourceCell !== targetCell) {
          initiateCellSwap(sourceCell, targetCell);
        }
        return;
      }

      if (toolState.activeTool === 'select') {
        return;
      }
      const cell = target.closest<HTMLElement>('[data-day-cell]');
      if (!cell) {
        return;
      }
      event.preventDefault();
      event.stopPropagation();

      const row = cell.closest<HTMLTableRowElement>('[data-employee-row]');
      const isLocked = cell.dataset.cellLocked === '1' || row?.dataset.canEdit !== '1';

      if (toolState.activeTool === 'stamp') {
        const activeTemplate =
          toolState.activeTemplateId !== null
            ? (templatesPanelController?.findTemplateById(toolState.activeTemplateId) ?? null)
            : null;
        if (activeTemplate !== null) {
          applyTemplateToCell(cell, activeTemplate);
        }
        return;
      }

      if (toolState.activeTool === 'pin') {
        const currentStatus = readCellPlanningStatus(cell);
        const result = nextStatusAfterPinClick(currentStatus, hasCellShiftContent(cell), isLocked);
        if (result.reason === 'locked') {
          showToast('Gesperrte Zelle (Abwesenheit/Abordnung) kann nicht fixiert werden.', 'error');
          return;
        }
        if (result.reason === 'empty') {
          showToast('Leere Zelle ist bereits fuer die Auto-Planung frei.', 'info');
          return;
        }
        if (result.changed) {
          setCellPlanningStatus(cell, result.nextStatus);
          syncAutomationToolbar();
          pushUndoSnapshot();
          markEditedAndSchedulePreview();
          if (result.reason === 'released_manual') {
            showToast('Manueller Dienst fuer die Auto-Planung freigegeben (Auto).', 'success');
          } else if (result.nextStatus === 'pinned') {
            showToast('Dienst fixiert (vor Auto-Planung geschuetzt).', 'success');
          } else {
            showToast('Fixierung geloest - wieder fuer Auto-Planung freigegeben.', 'success');
          }
        }
        return;
      }

      if (toolState.activeTool === 'eraser') {
        if (!canEraseCell(isLocked)) {
          showToast('Gesperrte Zelle (Abwesenheit/Abordnung) kann nicht radiert werden.', 'error');
          return;
        }
        if (!hasCellShiftContent(cell)) {
          return;
        }
        writeCellDetailState(
          cell,
          {
            ...readCellDetailState(cell),
            block1Start: '',
            block1End: '',
            block2Start: '',
            block2End: '',
            additionalBlocks: [],
            dayNote: '',
            isFlextimeDay: false,
            flextimeLabel: '',
          },
          keywordGroups
        );
        setCellPlanningStatus(cell, 'auto');
        if (row) {
          updateLiveRowProgressFromDom(row);
        }
        syncAutomationToolbar();
        refreshLivePlanningIntelligence();
        pushUndoSnapshot();
        markEditedAndSchedulePreview();
      }
    },
    true
  );

  // Keyboard shortcuts: Esc resets tool/swap/coverage-filter mode; Ctrl/Cmd+Z undo; Ctrl/Cmd+Y & Ctrl/Cmd+Shift+Z redo
  document.addEventListener('keydown', (event: KeyboardEvent) => {
    const hasOpenDialog = document.querySelector('dialog[open]') !== null;
    if (hasOpenDialog) {
      return;
    }

    if (
      event.key === 'Escape' &&
      (toolState.activeTool !== 'select' || toolState.swapSource !== null || activeCoverageFilter !== null)
    ) {
      const actionsMenu = root.querySelector<HTMLDetailsElement>('[data-schedule-actions-menu]');
      if (actionsMenu?.open) {
        return;
      }
      event.preventDefault();
      activeCoverageFilter = null;
      applyCoverageFilterHighlights();
      applyToolState(resetPlanningToolState());
      return;
    }

    const isMod = event.ctrlKey || event.metaKey;
    if (!isMod || event.altKey) {
      return;
    }

    const activeEl = document.activeElement;
    if (activeEl instanceof HTMLTextAreaElement) {
      return;
    }

    const lowerKey = event.key.toLowerCase();
    if (lowerKey === 'z' && !event.shiftKey) {
      if (undoHistory.canUndo()) {
        event.preventDefault();
        performUndo();
      }
    } else if (lowerKey === 'y' || (lowerKey === 'z' && event.shiftKey)) {
      if (undoHistory.canRedo()) {
        event.preventDefault();
        performRedo();
      }
    }
  });

  applyToolState(createInitialPlanningToolState());
  syncUndoRedoButtons();
  refreshLivePlanningIntelligence();

  if (weekendToggleButton) {
    weekendToggleButton.addEventListener('click', () => {
      refreshLivePlanningIntelligence();
    });
  }

  // Bind facility notice inputs
  const facilityNoticeInputs = root.querySelectorAll<HTMLInputElement>('[data-facility-notice-day]');
  for (const input of facilityNoticeInputs) {
    input.addEventListener('input', () => {
      refreshLivePlanningIntelligence();
      markEditedAndSchedulePreview();
    });
    input.addEventListener('change', () => {
      refreshLivePlanningIntelligence();
      pushUndoSnapshot();
    });
  }

  // Bind editable time inputs & keyboard ergonomics + Auto-Dauer completion
  const allTimeInputs = Array.from(
    root.querySelectorAll<HTMLInputElement>('[data-field="block1Start"], [data-field="block1End"]')
  );
  for (const input of allTimeInputs) {
    attachTimeInputBehaviors(input, allTimeInputs, () => {
      const cell = input.closest<HTMLElement>('[data-day-cell]');
      if (cell && isInactiveLockedCell(cell.dataset)) {
        return;
      }
      tryApplyAutoDuration(input);
      clearCellAutoFlagOnManualEdit(input);
      const row = input.closest<HTMLTableRowElement>('[data-employee-row]');
      if (row) {
        updateLiveRowProgressFromDom(row);
      }
      refreshLivePlanningIntelligence();
      pushUndoSnapshot();
      markEditedAndSchedulePreview();
    });
    input.addEventListener('change', () => {
      const cell = input.closest<HTMLElement>('[data-day-cell]');
      if (cell && isInactiveLockedCell(cell.dataset)) {
        return;
      }
      const normalized = normalizeTimeInput(input.value);
      if (normalized !== input.value) {
        input.value = normalized;
      }
      tryApplyAutoDuration(input);
      clearCellAutoFlagOnManualEdit(input);
      const row = input.closest<HTMLTableRowElement>('[data-employee-row]');
      if (row) {
        updateLiveRowProgressFromDom(row);
      }
      refreshLivePlanningIntelligence();
      pushUndoSnapshot();
      markEditedAndSchedulePreview();
    });
    input.addEventListener('input', () => {
      const cell = input.closest<HTMLElement>('[data-day-cell]');
      if (cell && isInactiveLockedCell(cell.dataset)) {
        return;
      }
      clearCellAutoFlagOnManualEdit(input);
      const row = input.closest<HTMLTableRowElement>('[data-employee-row]');
      if (row) {
        updateLiveRowProgressFromDom(row);
      }
      refreshLivePlanningIntelligence();
      markEditedAndSchedulePreview();
    });
  }

  // Bind day note inputs with instant keyword color tinting
  const noteInputs = root.querySelectorAll<HTMLInputElement>('[data-field="dayNote"]');
  for (const noteInput of noteInputs) {
    noteInput.addEventListener('input', () => {
      const cell = noteInput.closest<HTMLElement>('[data-day-cell]');
      if (cell && isInactiveLockedCell(cell.dataset)) {
        return;
      }
      const matched = matchKeywordGroup(noteInput.value, keywordGroups);
      applyNoteTint(noteInput, matched?.key ?? null, matched?.color ?? null);
      clearCellAutoFlagOnManualEdit(noteInput);
      refreshLivePlanningIntelligence();
      markEditedAndSchedulePreview();
    });
    noteInput.addEventListener('change', () => {
      const cell = noteInput.closest<HTMLElement>('[data-day-cell]');
      if (cell && isInactiveLockedCell(cell.dataset)) {
        return;
      }
      refreshLivePlanningIntelligence();
      pushUndoSnapshot();
    });
  }

  // Bind detail dialog triggers
  if (detailDialogController) {
    const suggestedNotes = Array.from(document.querySelectorAll<HTMLOptionElement>('#schedule-note-suggestions option'))
      .map((opt) => opt.value.trim())
      .filter((val) => val !== '');

    const detailTriggers = root.querySelectorAll<HTMLButtonElement>('[data-day-detail-open]');
    for (const trigger of detailTriggers) {
      trigger.addEventListener('click', () => {
        const cell = trigger.closest<HTMLElement>('[data-day-cell]');
        const row = trigger.closest<HTMLTableRowElement>('[data-employee-row]');
        if (!cell || !row) {
          return;
        }
        if (isInactiveLockedCell(cell.dataset)) {
          showToast('Gesperrter Tag (Vor Eintritt / Nach Austritt / Ruhend) kann nicht bearbeitet werden.', 'error');
          return;
        }

        const rawWorkDaysOverride = row.dataset.weeklyWorkdaysOverride ?? '';
        const parsedWorkDaysOverride =
          rawWorkDaysOverride !== '' ? Number.parseInt(rawWorkDaysOverride, 10) : Number.NaN;

        detailDialogController.open({
          employeeName: row.dataset.employeeName ?? '',
          weekdayLabel: cell.dataset.weekdayLabel ?? '',
          state: readCellDetailState(cell),
          weeklyWorkDaysOverride: Number.isInteger(parsedWorkDaysOverride) ? parsedWorkDaysOverride : null,
          canEditOvertime,
          templates: dayEventTemplates,
          areas: facilityAreas,
          keywordGroups,
          suggestedNotes,
          scheduleCodeOptions,
          onApply: (nextState, nextWeeklyWorkDaysOverride) => {
            writeCellDetailState(cell, nextState, keywordGroups);
            row.dataset.weeklyWorkdaysOverride =
              nextWeeklyWorkDaysOverride !== null ? String(nextWeeklyWorkDaysOverride) : '';
            clearCellAutoFlagOnManualEdit(cell);
            updateLiveRowProgressFromDom(row);
            refreshLivePlanningIntelligence();
            pushUndoSnapshot();
            markEditedAndSchedulePreview();
          },
        });
      });
    }
  }

  if (saveButton) {
    saveButton.addEventListener('click', () => {
      void saveWeek();
    });
  }

  if (fillRemainingButton) {
    fillRemainingButton.addEventListener('click', () => {
      void fillRemaining(false);
    });
  }

  if (fillRemainingToolbarButton) {
    fillRemainingToolbarButton.addEventListener('click', () => {
      void fillRemaining(false);
    });
  }

  if (rerollAutoButton) {
    rerollAutoButton.addEventListener('click', () => {
      void fillRemaining(true);
    });
  }

  if (rerollToolbarButton) {
    rerollToolbarButton.addEventListener('click', () => {
      void fillRemaining(true);
    });
  }

  if (planningModeSelect) {
    planningModeSelect.addEventListener('change', () => {
      currentPlanningMode = parsePlanningMode(planningModeSelect.value, defaultPlanningMode);
      try {
        window.localStorage.setItem(PLANNING_MODE_STORAGE_KEY, currentPlanningMode);
      } catch {
        // Ignore storage restrictions
      }
      syncLiveAutoModeUi();
    });
  }

  if (liveAutoToggleButton) {
    liveAutoToggleButton.addEventListener('click', () => {
      liveAutoModeEnabled = !liveAutoModeEnabled;
      try {
        window.localStorage.setItem(LIVE_AUTO_MODE_STORAGE_KEY, liveAutoModeEnabled ? '1' : '0');
      } catch {
        // Ignore storage restrictions
      }
      if (!liveAutoModeEnabled) {
        cancelPendingLiveRecalc();
      }
      syncLiveAutoModeUi();
      showToast(
        liveAutoModeEnabled
          ? 'Live-Anpassung aktiviert: Offene und Auto-Dienste passen sich bei Aenderungen automatisch an.'
          : 'Live-Anpassung deaktiviert: Automatik laeuft wieder auf Knopfdruck.',
        'info'
      );
    });
  }

  syncLiveAutoModeUi();

  if (discardAutoButton) {
    discardAutoButton.addEventListener('click', () => {
      renderAutoInfoNotes([]);
      void discardAutoGenerated();
    });
  }
}
