export type CoverageSlotKey = 'early' | 'core' | 'late';

export type TrafficLightState = 'ok' | 'tight' | 'under' | 'holiday' | 'inactive';

interface CoverageSlotDayRule {
  minStaff: number;
  idealStaff: number;
  minQualifiedAdults: number;
  requireKeyHolder: boolean;
  hasRule: boolean;
}

export interface CoverageSlotConfig {
  key: CoverageSlotKey;
  shortLabel: 'F' | 'K' | 'S';
  label: string;
  startMinutes: number;
  endMinutes: number;
  byDay: Record<string, CoverageSlotDayRule>;
}

export type CoverageSlotConfigMap = Record<CoverageSlotKey, CoverageSlotConfig>;

export interface CoverageRuleConfig {
  id: string;
  name: string;
  shortLabel: string;
  areaId: string | null;
  areaName: string | null;
  scopeLabel: string;
  weekdays: number[];
  startMinutes: number;
  endMinutes: number;
  minStaff: number;
  idealStaff: number | null;
  maxStaff: number | null;
  minQualifiedAdults: number;
  requireKeyHolder: boolean;
  slotKey: CoverageSlotKey | null;
}

export interface SchedulingProfileMeta {
  allowedWeekdays: number[];
  earliestStartMinutes: number;
  latestEndMinutes: number;
  allowSecondaryAreas: boolean;
  blockedEarlyWeekdays: number[];
  blockedLateWeekdays: number[];
  earlyMaxPerWeek: number;
  lateMaxPerWeek: number;
}

export interface MinuteInterval {
  start: number;
  end: number;
}

export interface CoverageCellInput {
  staffId: string;
  day: number;
  areaId?: string | null;
  secondaryAreaIds?: ReadonlyArray<string>;
  isLocked: boolean;
  canEdit: boolean;
  isMinor: boolean;
  isWholeWeekInactive: boolean;
  isFlextimeDay: boolean;
  hasAbsenceNote: boolean;
  isQualifiedAdult: boolean;
  isKeyHolder: boolean;
  blocks: ReadonlyArray<MinuteInterval>;
  schedulingProfile: SchedulingProfileMeta;
  remainingMinutes: number;
  prevWeekLastEndMinutes: number | null;
  prevWeekLastDayOfWeek: number | null;
  adjacentPrevEndMinutes: number | null;
  adjacentNextStartMinutes: number | null;
  currentEarlyCountInWeek: number;
  currentLateCountInWeek: number;
}

export interface CoverageSlotEvaluation {
  day: number;
  slot: CoverageSlotKey;
  shortLabel: 'F' | 'K' | 'S';
  label: string;
  state: TrafficLightState;
  observed: number;
  minStaff: number;
  idealStaff: number;
  delta: number;
  missingQualified: number;
  missingKeyHolder: boolean;
  badgeText: string;
  ariaLabel: string;
  tooltip: string;
}

interface CoverageRuleSliceIssue {
  startMinutes: number;
  endMinutes: number;
  startFormatted: string;
  endFormatted: string;
  observedStaff: number;
  observedQualified: number;
  keyHolderCovered: boolean;
  isHardViolation: boolean;
  summary: string;
}

export interface CoverageRuleEvaluation {
  day: number;
  rule: CoverageRuleConfig;
  state: TrafficLightState;
  minObservedStaff: number;
  maxObservedStaff: number;
  minObservedQualified: number;
  keyHolderCovered: boolean;
  missingStaff: number;
  overMaxStaff: number;
  missingQualified: number;
  missingKeyHolder: boolean;
  windowLabel: string;
  badgeText: string;
  ariaLabel: string;
  tooltip: string;
  issues: CoverageRuleSliceIssue[];
}

export interface DayTrafficLightProjection {
  mode: 'none' | 'holiday' | 'all_ok' | 'open';
  visible: CoverageRuleEvaluation[];
  overflowCount: number;
  overflowLabel: string;
  overflowAriaLabel: string;
  allOkLabel: string;
  allOkAriaLabel: string;
}

export interface CoverageEligibilityResult {
  staffId: string;
  eligible: boolean;
  hasRemainingHours: boolean;
  remainingMinutes: number;
  reasons: string[];
}

const COVERAGE_SLOT_KEYS: ReadonlyArray<CoverageSlotKey> = ['early', 'core', 'late'];

export const DEFAULT_SCHEDULING_PROFILE_META: SchedulingProfileMeta = {
  allowedWeekdays: [1, 2, 3, 4, 5],
  earliestStartMinutes: 0,
  latestEndMinutes: 1439,
  allowSecondaryAreas: false,
  blockedEarlyWeekdays: [],
  blockedLateWeekdays: [],
  earlyMaxPerWeek: 5,
  lateMaxPerWeek: 5,
};

function parseSlotDayRule(raw: unknown): CoverageSlotDayRule | null {
  if (typeof raw !== 'object' || raw === null) {
    return null;
  }
  const rec = raw as Record<string, unknown>;
  const minStaff = typeof rec.minStaff === 'number' && Number.isFinite(rec.minStaff) ? rec.minStaff : 0;
  const idealStaff = typeof rec.idealStaff === 'number' && Number.isFinite(rec.idealStaff) ? rec.idealStaff : minStaff;
  const minQualifiedAdults =
    typeof rec.minQualifiedAdults === 'number' && Number.isFinite(rec.minQualifiedAdults) ? rec.minQualifiedAdults : 0;
  return {
    minStaff,
    idealStaff: Math.max(minStaff, idealStaff),
    minQualifiedAdults,
    requireKeyHolder: rec.requireKeyHolder === true,
    hasRule: rec.hasRule === true,
  };
}

function parseSlotConfig(raw: unknown, expectedKey: CoverageSlotKey): CoverageSlotConfig | null {
  if (typeof raw !== 'object' || raw === null) {
    return null;
  }
  const rec = raw as Record<string, unknown>;
  const startMinutes = typeof rec.startMinutes === 'number' && Number.isFinite(rec.startMinutes) ? rec.startMinutes : 0;
  const endMinutes = typeof rec.endMinutes === 'number' && Number.isFinite(rec.endMinutes) ? rec.endMinutes : 0;
  if (endMinutes <= startMinutes) {
    return null;
  }
  const shortLabel: 'F' | 'K' | 'S' = expectedKey === 'early' ? 'F' : expectedKey === 'core' ? 'K' : 'S';
  const label =
    typeof rec.label === 'string' && rec.label.trim() !== ''
      ? rec.label.trim()
      : expectedKey === 'early'
        ? 'Frueh'
        : expectedKey === 'core'
          ? 'Kern'
          : 'Spaet';

  const byDay: Record<string, CoverageSlotDayRule> = {};
  if (typeof rec.byDay === 'object' && rec.byDay !== null) {
    for (const [dayKey, ruleVal] of Object.entries(rec.byDay as Record<string, unknown>)) {
      const parsed = parseSlotDayRule(ruleVal);
      if (parsed !== null) {
        byDay[dayKey] = parsed;
      }
    }
  }

  return {
    key: expectedKey,
    shortLabel,
    label,
    startMinutes,
    endMinutes,
    byDay,
  };
}

export function parseCoverageSlotConfigs(rawJson: string | undefined): CoverageSlotConfigMap | null {
  if (!rawJson) {
    return null;
  }
  try {
    const parsed: unknown = JSON.parse(rawJson);
    if (typeof parsed !== 'object' || parsed === null) {
      return null;
    }
    const rec = parsed as Record<string, unknown>;
    const early = parseSlotConfig(rec.early, 'early');
    const core = parseSlotConfig(rec.core, 'core');
    const late = parseSlotConfig(rec.late, 'late');
    if (!early || !core || !late) {
      return null;
    }
    return { early, core, late };
  } catch {
    return null;
  }
}

function parseSlotKey(raw: unknown): CoverageSlotKey | null {
  if (raw === 'early' || raw === 'core' || raw === 'late') {
    return raw;
  }
  return null;
}

function synthesizeFallbackRulesFromSlots(slots: CoverageSlotConfigMap): CoverageRuleConfig[] {
  const result: CoverageRuleConfig[] = [];
  for (const key of COVERAGE_SLOT_KEYS) {
    const slot = slots[key];
    const weekdays: number[] = [];
    let minStaff = 0;
    let idealStaff = 0;
    let minQualifiedAdults = 0;
    let requireKeyHolder = false;

    for (let day = 1; day <= 7; day += 1) {
      const dayRule = slot.byDay[String(day)];
      if (!dayRule || (!dayRule.hasRule && dayRule.minStaff <= 0)) {
        continue;
      }
      weekdays.push(day);
      minStaff = Math.max(minStaff, dayRule.minStaff);
      idealStaff = Math.max(idealStaff, dayRule.idealStaff);
      minQualifiedAdults = Math.max(minQualifiedAdults, dayRule.minQualifiedAdults);
      requireKeyHolder = requireKeyHolder || dayRule.requireKeyHolder;
    }

    if (weekdays.length === 0) {
      continue;
    }

    result.push({
      id: `default-${key}`,
      name: `${slot.label} (Standard)`,
      shortLabel: slot.shortLabel,
      areaId: null,
      areaName: null,
      scopeLabel: 'Gesamthaus',
      weekdays,
      startMinutes: slot.startMinutes,
      endMinutes: slot.endMinutes,
      minStaff,
      idealStaff: idealStaff > minStaff ? idealStaff : null,
      maxStaff: null,
      minQualifiedAdults,
      requireKeyHolder,
      slotKey: key,
    });
  }
  return result;
}

export function parseCoverageRuleConfigs(
  rawJson: string | undefined,
  fallbackSlots: CoverageSlotConfigMap | null = null
): CoverageRuleConfig[] {
  if (rawJson && rawJson.trim() !== '' && rawJson.trim() !== 'null') {
    try {
      const parsed: unknown = JSON.parse(rawJson);
      if (Array.isArray(parsed)) {
        const rules: CoverageRuleConfig[] = [];
        for (const item of parsed) {
          if (typeof item !== 'object' || item === null) {
            continue;
          }
          const rec = item as Record<string, unknown>;
          const id = typeof rec.id === 'string' && rec.id.trim() !== '' ? rec.id.trim() : '';
          const name = typeof rec.name === 'string' && rec.name.trim() !== '' ? rec.name.trim() : '';
          const shortLabel =
            typeof rec.shortLabel === 'string' && rec.shortLabel.trim() !== '' ? rec.shortLabel.trim() : '';
          const startMinutes =
            typeof rec.startMinutes === 'number' && Number.isFinite(rec.startMinutes) ? rec.startMinutes : -1;
          const endMinutes =
            typeof rec.endMinutes === 'number' && Number.isFinite(rec.endMinutes) ? rec.endMinutes : -1;
          if (id === '' || name === '' || shortLabel === '' || startMinutes < 0 || endMinutes <= startMinutes) {
            continue;
          }

          const weekdays = Array.isArray(rec.weekdays)
            ? rec.weekdays.filter((d): d is number => typeof d === 'number' && Number.isInteger(d) && d >= 1 && d <= 7)
            : [];
          if (weekdays.length === 0) {
            continue;
          }

          const areaId = typeof rec.areaId === 'string' && rec.areaId.trim() !== '' ? rec.areaId.trim() : null;
          const areaName = typeof rec.areaName === 'string' && rec.areaName.trim() !== '' ? rec.areaName.trim() : null;
          const scopeLabel =
            typeof rec.scopeLabel === 'string' && rec.scopeLabel.trim() !== ''
              ? rec.scopeLabel.trim()
              : (areaName ?? 'Gesamthaus');

          const minStaff =
            typeof rec.minStaff === 'number' && Number.isFinite(rec.minStaff)
              ? Math.max(0, Math.round(rec.minStaff))
              : 0;
          const idealStaff =
            typeof rec.idealStaff === 'number' && Number.isFinite(rec.idealStaff)
              ? Math.max(0, Math.round(rec.idealStaff))
              : null;
          const maxStaff =
            typeof rec.maxStaff === 'number' && Number.isFinite(rec.maxStaff)
              ? Math.max(0, Math.round(rec.maxStaff))
              : null;
          const minQualifiedAdults =
            typeof rec.minQualifiedAdults === 'number' && Number.isFinite(rec.minQualifiedAdults)
              ? Math.max(0, Math.round(rec.minQualifiedAdults))
              : 0;

          rules.push({
            id,
            name,
            shortLabel,
            areaId,
            areaName,
            scopeLabel,
            weekdays,
            startMinutes,
            endMinutes,
            minStaff,
            idealStaff,
            maxStaff,
            minQualifiedAdults,
            requireKeyHolder: rec.requireKeyHolder === true,
            slotKey: parseSlotKey(rec.slotKey),
          });
        }

        if (rules.length > 0) {
          return rules;
        }
      }
    } catch {
      // Fall through to fallback slot synthesis
    }
  }

  return fallbackSlots ? synthesizeFallbackRulesFromSlots(fallbackSlots) : [];
}

export function parseSchedulingProfileMeta(rawJson: string | undefined): SchedulingProfileMeta {
  if (!rawJson) {
    return {
      ...DEFAULT_SCHEDULING_PROFILE_META,
      allowedWeekdays: [...DEFAULT_SCHEDULING_PROFILE_META.allowedWeekdays],
      blockedEarlyWeekdays: [],
      blockedLateWeekdays: [],
    };
  }
  try {
    const parsed: unknown = JSON.parse(rawJson);
    if (typeof parsed !== 'object' || parsed === null) {
      return {
        ...DEFAULT_SCHEDULING_PROFILE_META,
        allowedWeekdays: [...DEFAULT_SCHEDULING_PROFILE_META.allowedWeekdays],
        blockedEarlyWeekdays: [],
        blockedLateWeekdays: [],
      };
    }
    const rec = parsed as Record<string, unknown>;
    const toNumList = (val: unknown, fallback: number[]): number[] => {
      if (!Array.isArray(val)) {
        return [...fallback];
      }
      return val.filter((item): item is number => typeof item === 'number' && Number.isInteger(item));
    };

    return {
      allowedWeekdays: toNumList(rec.allowedWeekdays, [1, 2, 3, 4, 5]),
      earliestStartMinutes:
        typeof rec.earliestStartMinutes === 'number' && Number.isFinite(rec.earliestStartMinutes)
          ? rec.earliestStartMinutes
          : 0,
      latestEndMinutes:
        typeof rec.latestEndMinutes === 'number' && Number.isFinite(rec.latestEndMinutes) ? rec.latestEndMinutes : 1439,
      allowSecondaryAreas: rec.allowSecondaryAreas === true,
      blockedEarlyWeekdays: toNumList(rec.blockedEarlyWeekdays, []),
      blockedLateWeekdays: toNumList(rec.blockedLateWeekdays, []),
      earlyMaxPerWeek:
        typeof rec.earlyMaxPerWeek === 'number' && Number.isInteger(rec.earlyMaxPerWeek) ? rec.earlyMaxPerWeek : 5,
      lateMaxPerWeek:
        typeof rec.lateMaxPerWeek === 'number' && Number.isInteger(rec.lateMaxPerWeek) ? rec.lateMaxPerWeek : 5,
    };
  } catch {
    return {
      ...DEFAULT_SCHEDULING_PROFILE_META,
      allowedWeekdays: [...DEFAULT_SCHEDULING_PROFILE_META.allowedWeekdays],
      blockedEarlyWeekdays: [],
      blockedLateWeekdays: [],
    };
  }
}

function normalizeToken(raw: string): string {
  return raw
    .trim()
    .replace(/\s+/g, ' ')
    .toLowerCase()
    .replace(/ä/g, 'ae')
    .replace(/ö/g, 'oe')
    .replace(/ü/g, 'ue')
    .replace(/ß/g, 'ss');
}

export function isFacilityFreeDayNotice(notice: string, freeKeywords: ReadonlyArray<string>): boolean {
  if (notice.trim() === '') {
    return false;
  }
  const normalizedKeywords = new Set(freeKeywords.map((kw) => normalizeToken(kw)).filter((kw) => kw !== ''));
  for (const segment of notice.split('|')) {
    const token = normalizeToken(segment);
    if (token !== '' && normalizedKeywords.has(token)) {
      return true;
    }
  }
  return false;
}

function mergeMinuteIntervals(blocks: ReadonlyArray<MinuteInterval>): MinuteInterval[] {
  const valid = blocks
    .filter((b) => Number.isFinite(b.start) && Number.isFinite(b.end) && b.end > b.start)
    .map((b) => ({ start: b.start, end: b.end }));

  if (valid.length === 0) {
    return [];
  }

  valid.sort((a, b) => a.start - b.start || a.end - b.end);

  const merged: MinuteInterval[] = [valid[0] as MinuteInterval];
  for (let i = 1; i < valid.length; i += 1) {
    const curr = valid[i] as MinuteInterval;
    const prev = merged[merged.length - 1] as MinuteInterval;
    if (curr.start <= prev.end) {
      prev.end = Math.max(prev.end, curr.end);
    } else {
      merged.push(curr);
    }
  }

  return merged;
}

export function doesBlocksCoverWindow(
  blocks: ReadonlyArray<MinuteInterval>,
  winStart: number,
  winEnd: number
): boolean {
  if (blocks.length === 0 || winEnd <= winStart) {
    return false;
  }
  const merged = mergeMinuteIntervals(blocks);
  for (const interval of merged) {
    if (interval.start <= winStart && interval.end >= winEnd) {
      return true;
    }
  }
  return false;
}

function doesBlocksOverlapWindow(blocks: ReadonlyArray<MinuteInterval>, winStart: number, winEnd: number): boolean {
  for (const interval of blocks) {
    if (interval.end > interval.start && interval.start < winEnd && interval.end > winStart) {
      return true;
    }
  }
  return false;
}

export function checkRestPeriodSafe(
  prevEndMinutes: number | null,
  dayGap: number,
  nextStartMinutes: number | null,
  isMinor: boolean
): boolean {
  if (prevEndMinutes === null || nextStartMinutes === null) {
    return true;
  }
  if (dayGap <= 0) {
    return false;
  }
  const minRestMinutes = isMinor ? 720 : 660;
  const restMinutes = dayGap * 1440 - prevEndMinutes + nextStartMinutes;
  return restMinutes >= minRestMinutes;
}

function formatWindowMinutes(minutes: number): string {
  const safe = Math.max(0, Math.min(1439, Math.round(minutes)));
  const h = Math.floor(safe / 60);
  const m = safe % 60;
  return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')}`;
}

function rowMatchesRuleArea(row: CoverageCellInput, areaId: string | null): boolean {
  if (areaId === null) {
    return true;
  }
  if (row.areaId === areaId) {
    return true;
  }
  return row.schedulingProfile.allowSecondaryAreas && (row.secondaryAreaIds ?? []).includes(areaId);
}

export function evaluateCoverageRulesForDay(
  day: number,
  rules: ReadonlyArray<CoverageRuleConfig>,
  dayRows: ReadonlyArray<CoverageCellInput>,
  isHoliday: boolean
): CoverageRuleEvaluation[] {
  const results: CoverageRuleEvaluation[] = [];

  for (const rule of rules) {
    if (!rule.weekdays.includes(day) || rule.endMinutes <= rule.startMinutes) {
      continue;
    }

    const windowLabel = `${formatWindowMinutes(rule.startMinutes)}-${formatWindowMinutes(rule.endMinutes)}`;

    if (isHoliday) {
      const badgeText = `${rule.shortLabel} -`;
      results.push({
        day,
        rule,
        state: 'holiday',
        minObservedStaff: 0,
        maxObservedStaff: 0,
        minObservedQualified: 0,
        keyHolderCovered: !rule.requireKeyHolder,
        missingStaff: 0,
        overMaxStaff: 0,
        missingQualified: 0,
        missingKeyHolder: false,
        windowLabel,
        badgeText,
        ariaLabel: `${badgeText} - ${rule.name} (${rule.scopeLabel}, ${windowLabel}): Feiertag / Frei`,
        tooltip: `${rule.name} (${rule.scopeLabel}, ${windowLabel}): Feiertag / Einrichtungsfrei`,
        issues: [],
      });
      continue;
    }

    // Prepare merged intervals for rows eligible for this rule's scope
    const activeRows: Array<{
      merged: MinuteInterval[];
      isQualifiedAdult: boolean;
      isKeyHolder: boolean;
    }> = [];
    const boundarySet = new Set<number>([rule.startMinutes, rule.endMinutes]);

    for (const row of dayRows) {
      if (row.isWholeWeekInactive || row.isFlextimeDay || row.hasAbsenceNote) {
        continue;
      }
      if (!rowMatchesRuleArea(row, rule.areaId)) {
        continue;
      }
      const merged = mergeMinuteIntervals(row.blocks);
      if (merged.length === 0) {
        continue;
      }
      activeRows.push({
        merged,
        isQualifiedAdult: row.isQualifiedAdult,
        isKeyHolder: row.isKeyHolder,
      });
      for (const interval of merged) {
        if (interval.start > rule.startMinutes && interval.start < rule.endMinutes) {
          boundarySet.add(interval.start);
        }
        if (interval.end > rule.startMinutes && interval.end < rule.endMinutes) {
          boundarySet.add(interval.end);
        }
      }
    }

    const boundaries = Array.from(boundarySet).sort((a, b) => a - b);
    let minObservedStaff = Number.POSITIVE_INFINITY;
    let maxObservedStaff = 0;
    let minObservedQualified = Number.POSITIVE_INFINITY;
    let allSlicesHaveKeyHolder = true;
    const rawIssues: CoverageRuleSliceIssue[] = [];

    for (let i = 0; i < boundaries.length - 1; i += 1) {
      const sliceStart = boundaries[i] as number;
      const sliceEnd = boundaries[i + 1] as number;
      if (sliceEnd <= sliceStart) {
        continue;
      }

      let sliceStaff = 0;
      let sliceQualified = 0;
      let sliceKeyHolder = false;

      for (const row of activeRows) {
        let coversSlice = false;
        for (const interval of row.merged) {
          if (interval.start <= sliceStart && interval.end >= sliceEnd) {
            coversSlice = true;
            break;
          }
        }
        if (!coversSlice) {
          continue;
        }
        sliceStaff += 1;
        if (row.isQualifiedAdult) {
          sliceQualified += 1;
        }
        if (row.isKeyHolder) {
          sliceKeyHolder = true;
        }
      }

      if (sliceStaff < minObservedStaff) {
        minObservedStaff = sliceStaff;
      }
      if (sliceStaff > maxObservedStaff) {
        maxObservedStaff = sliceStaff;
      }
      if (sliceQualified < minObservedQualified) {
        minObservedQualified = sliceQualified;
      }
      if (rule.requireKeyHolder && !sliceKeyHolder) {
        allSlicesHaveKeyHolder = false;
      }

      const reasons: string[] = [];
      let isHardViolation = false;
      if (sliceStaff < rule.minStaff) {
        reasons.push(`Unterdeckt (${sliceStaff}/${rule.minStaff})`);
        isHardViolation = true;
      }
      if (rule.maxStaff !== null && sliceStaff > rule.maxStaff) {
        reasons.push(`Ueberbesetzt (${sliceStaff}/Max ${rule.maxStaff})`);
        isHardViolation = true;
      }
      if (sliceQualified < rule.minQualifiedAdults) {
        reasons.push(`Fachkraft fehlt (${sliceQualified}/${rule.minQualifiedAdults})`);
        isHardViolation = true;
      }
      if (rule.requireKeyHolder && !sliceKeyHolder) {
        reasons.push('Schluesseltraeger fehlt');
        isHardViolation = true;
      }
      if (!isHardViolation && rule.idealStaff !== null && sliceStaff < rule.idealStaff) {
        reasons.push(`Unter Ideal (${sliceStaff}/${rule.idealStaff})`);
      }

      if (reasons.length > 0) {
        const startFormatted = formatWindowMinutes(sliceStart);
        const endFormatted = formatWindowMinutes(sliceEnd);
        const reasonText = reasons.join(', ');
        const prevIssue = rawIssues[rawIssues.length - 1];
        if (
          prevIssue &&
          prevIssue.endMinutes === sliceStart &&
          prevIssue.observedStaff === sliceStaff &&
          prevIssue.observedQualified === sliceQualified &&
          prevIssue.keyHolderCovered === sliceKeyHolder &&
          prevIssue.isHardViolation === isHardViolation &&
          prevIssue.summary.endsWith(`: ${reasonText}`)
        ) {
          prevIssue.endMinutes = sliceEnd;
          prevIssue.endFormatted = endFormatted;
          prevIssue.summary = `${prevIssue.startFormatted}-${endFormatted}: ${reasonText}`;
        } else {
          rawIssues.push({
            startMinutes: sliceStart,
            endMinutes: sliceEnd,
            startFormatted,
            endFormatted,
            observedStaff: sliceStaff,
            observedQualified: sliceQualified,
            keyHolderCovered: sliceKeyHolder,
            isHardViolation,
            summary: `${startFormatted}-${endFormatted}: ${reasonText}`,
          });
        }
      }
    }

    if (!Number.isFinite(minObservedStaff)) {
      minObservedStaff = 0;
    }
    if (!Number.isFinite(minObservedQualified)) {
      minObservedQualified = 0;
    }

    const missingStaff = Math.max(0, rule.minStaff - minObservedStaff);
    const overMaxStaff = rule.maxStaff !== null ? Math.max(0, maxObservedStaff - rule.maxStaff) : 0;
    const missingQualified = Math.max(0, rule.minQualifiedAdults - minObservedQualified);
    const missingKeyHolder = rule.requireKeyHolder && !allSlicesHaveKeyHolder;

    let state: TrafficLightState;
    let statusDetail: string;
    if (missingStaff > 0 || overMaxStaff > 0 || missingQualified > 0 || missingKeyHolder) {
      state = 'under';
      const issueParts: string[] = [];
      if (missingStaff > 0) {
        issueParts.push(`Unterdeckt (${minObservedStaff}/${rule.minStaff})`);
      }
      if (overMaxStaff > 0 && rule.maxStaff !== null) {
        issueParts.push(`Ueber Max (${maxObservedStaff}/${rule.maxStaff})`);
      }
      if (missingQualified > 0) {
        issueParts.push(`Fachkraft fehlt (${minObservedQualified}/${rule.minQualifiedAdults})`);
      }
      if (missingKeyHolder) {
        issueParts.push('Schluesseltraeger fehlt');
      }
      statusDetail = issueParts.join(', ');
    } else if (
      (rule.idealStaff !== null && minObservedStaff < rule.idealStaff) ||
      (rule.idealStaff === null && minObservedStaff === rule.minStaff && rule.minStaff > 0)
    ) {
      state = 'tight';
      statusDetail =
        rule.idealStaff !== null && minObservedStaff < rule.idealStaff
          ? `Unter Ideal (${minObservedStaff}/${rule.idealStaff})`
          : 'Exakt an Mindestbesetzung (kein Puffer)';
    } else {
      state = 'ok';
      statusDetail = 'Gut besetzt';
    }

    const badgeText = `${rule.shortLabel} ${minObservedStaff}/${rule.minStaff}`;
    const ariaLabel = `${badgeText} - ${rule.name} (${rule.scopeLabel}, ${windowLabel}): ${minObservedStaff} von ${rule.minStaff} besetzt - ${statusDetail}. Klicken zum Hervorheben passender Mitarbeitender`;
    const idealHint = rule.idealStaff !== null ? `, Ideal ${rule.idealStaff}` : '';
    const tooltip = `${rule.name} (${rule.scopeLabel}, ${windowLabel}): ${minObservedStaff}/${rule.minStaff}${idealHint} - ${statusDetail}. Klick hebt geeignete Mitarbeitende hervor.`;

    results.push({
      day,
      rule,
      state,
      minObservedStaff,
      maxObservedStaff,
      minObservedQualified,
      keyHolderCovered: !missingKeyHolder,
      missingStaff,
      overMaxStaff,
      missingQualified,
      missingKeyHolder,
      windowLabel,
      badgeText,
      ariaLabel,
      tooltip,
      issues: rawIssues,
    });
  }

  return results;
}

export function selectVisibleDayBadges(
  evaluations: ReadonlyArray<CoverageRuleEvaluation>,
  dayLabel: string
): DayTrafficLightProjection {
  const activeNonHoliday = evaluations.filter((ev) => ev.state !== 'inactive' && ev.state !== 'holiday');
  const hasHolidayRules = evaluations.some((ev) => ev.state === 'holiday');

  if (activeNonHoliday.length === 0) {
    return {
      mode: hasHolidayRules ? 'holiday' : 'none',
      visible: [],
      overflowCount: 0,
      overflowLabel: '',
      overflowAriaLabel: '',
      allOkLabel: '',
      allOkAriaLabel: '',
    };
  }

  const openRules = activeNonHoliday.filter((ev) => ev.state === 'under' || ev.state === 'tight');

  if (openRules.length === 0) {
    return {
      mode: 'all_ok',
      visible: [],
      overflowCount: 0,
      overflowLabel: '',
      overflowAriaLabel: '',
      allOkLabel: 'OK',
      allOkAriaLabel: `OK - Alle Besetzungsregeln am ${dayLabel} erfuellt. Klicken fuer Live-Details`,
    };
  }

  openRules.sort((a, b) => {
    const aSeverity = a.state === 'under' ? 0 : 1;
    const bSeverity = b.state === 'under' ? 0 : 1;
    if (aSeverity !== bSeverity) {
      return aSeverity - bSeverity;
    }

    if (a.state === 'under' && b.state === 'under') {
      if (a.missingStaff !== b.missingStaff) {
        return b.missingStaff - a.missingStaff;
      }
      if (a.missingQualified !== b.missingQualified) {
        return b.missingQualified - a.missingQualified;
      }
      if (a.missingKeyHolder !== b.missingKeyHolder) {
        return a.missingKeyHolder ? -1 : 1;
      }
      if (a.overMaxStaff !== b.overMaxStaff) {
        return b.overMaxStaff - a.overMaxStaff;
      }
    }

    if (a.rule.startMinutes !== b.rule.startMinutes) {
      return a.rule.startMinutes - b.rule.startMinutes;
    }

    return a.rule.name.localeCompare(b.rule.name);
  });

  if (openRules.length <= 4) {
    return {
      mode: 'open',
      visible: openRules,
      overflowCount: 0,
      overflowLabel: '',
      overflowAriaLabel: '',
      allOkLabel: '',
      allOkAriaLabel: '',
    };
  }

  const overflowCount = openRules.length - 3;
  const overflowLabel = `+${overflowCount}`;
  return {
    mode: 'open',
    visible: openRules.slice(0, 3),
    overflowCount,
    overflowLabel,
    overflowAriaLabel: `${overflowLabel} weitere offene Besetzungsregeln am ${dayLabel} anzeigen`,
    allOkLabel: '',
    allOkAriaLabel: '',
  };
}

export function evaluateCoverageSlotsForDay(
  day: number,
  configs: CoverageSlotConfigMap,
  dayRows: ReadonlyArray<CoverageCellInput>,
  isHoliday: boolean
): CoverageSlotEvaluation[] {
  const results: CoverageSlotEvaluation[] = [];

  for (const slotKey of COVERAGE_SLOT_KEYS) {
    const config = configs[slotKey];
    const rule = config.byDay[String(day)];
    const windowText = `${formatWindowMinutes(config.startMinutes)}-${formatWindowMinutes(config.endMinutes)}`;

    if (!rule || (!rule.hasRule && rule.minStaff <= 0)) {
      const badgeText = `${config.shortLabel} -`;
      results.push({
        day,
        slot: slotKey,
        shortLabel: config.shortLabel,
        label: config.label,
        state: 'inactive',
        observed: 0,
        minStaff: 0,
        idealStaff: 0,
        delta: 0,
        missingQualified: 0,
        missingKeyHolder: false,
        badgeText,
        ariaLabel: `${badgeText} ${config.label} (${windowText}): Keine Besetzungsregel aktiv`,
        tooltip: `${config.label} (${windowText}): Keine Regel fuer diesen Tag`,
      });
      continue;
    }

    if (isHoliday) {
      const badgeText = `${config.shortLabel} -`;
      results.push({
        day,
        slot: slotKey,
        shortLabel: config.shortLabel,
        label: config.label,
        state: 'holiday',
        observed: 0,
        minStaff: rule.minStaff,
        idealStaff: rule.idealStaff,
        delta: 0,
        missingQualified: 0,
        missingKeyHolder: false,
        badgeText,
        ariaLabel: `${badgeText} ${config.label} (${windowText}): Feiertag / Frei`,
        tooltip: `${config.label} (${windowText}): Feiertag / Einrichtungsfrei`,
      });
      continue;
    }

    let observed = 0;
    let observedQualified = 0;
    let hasKeyHolder = false;

    for (const row of dayRows) {
      if (row.isWholeWeekInactive || row.isFlextimeDay || row.hasAbsenceNote) {
        continue;
      }
      if (!doesBlocksCoverWindow(row.blocks, config.startMinutes, config.endMinutes)) {
        continue;
      }
      observed += 1;
      if (row.isQualifiedAdult) {
        observedQualified += 1;
      }
      if (row.isKeyHolder) {
        hasKeyHolder = true;
      }
    }

    const missingQualified = Math.max(0, rule.minQualifiedAdults - observedQualified);
    const missingKeyHolder = rule.requireKeyHolder && !hasKeyHolder;
    const delta = observed - rule.minStaff;

    let state: TrafficLightState;
    let statusDetail: string;
    if (observed < rule.minStaff || missingQualified > 0 || missingKeyHolder) {
      state = 'under';
      const issueParts: string[] = [];
      if (observed < rule.minStaff) {
        issueParts.push(`Unterdeckt (${observed}/${rule.minStaff})`);
      }
      if (missingQualified > 0) {
        issueParts.push(`Fachkraft fehlt (-${missingQualified})`);
      }
      if (missingKeyHolder) {
        issueParts.push('Schluesseltraeger fehlt');
      }
      statusDetail = issueParts.join(', ');
    } else if (observed === rule.minStaff || observed < rule.idealStaff) {
      state = 'tight';
      statusDetail =
        rule.idealStaff > rule.minStaff && observed < rule.idealStaff
          ? `Unter Ideal (${observed}/${rule.idealStaff})`
          : 'Exakt an Mindestbesetzung (kein Puffer)';
    } else {
      state = 'ok';
      statusDetail = 'Gut besetzt';
    }

    const badgeText = `${config.shortLabel} ${observed}/${rule.minStaff}`;
    const ariaLabel = `${badgeText} - ${config.label} (${windowText}): ${observed} von mindestens ${rule.minStaff} besetzt - ${statusDetail}`;
    const tooltip = `${config.label} (${windowText}): ${observed}/${rule.minStaff} (Ideal ${rule.idealStaff}) - ${statusDetail}. Klick hebt geeignete Mitarbeitende hervor.`;

    results.push({
      day,
      slot: slotKey,
      shortLabel: config.shortLabel,
      label: config.label,
      state,
      observed,
      minStaff: rule.minStaff,
      idealStaff: rule.idealStaff,
      delta,
      missingQualified,
      missingKeyHolder,
      badgeText,
      ariaLabel,
      tooltip,
    });
  }

  return results;
}

export function evaluateEligibleStaffForRule(
  day: number,
  rule: CoverageRuleConfig,
  rows: ReadonlyArray<CoverageCellInput>
): CoverageEligibilityResult[] {
  const results: CoverageEligibilityResult[] = [];

  for (const row of rows) {
    const reasons: string[] = [];
    let eligible = true;

    if (!row.canEdit || row.isLocked || row.isWholeWeekInactive || row.hasAbsenceNote) {
      eligible = false;
      reasons.push('Gesperrt oder inaktiv');
    }

    if (eligible && !rowMatchesRuleArea(row, rule.areaId)) {
      eligible = false;
      reasons.push('Anderer Bereich');
    }

    if (eligible && doesBlocksCoverWindow(row.blocks, rule.startMinutes, rule.endMinutes)) {
      eligible = false;
      reasons.push('Deckt Zeitfenster bereits ab');
    }

    if (eligible && doesBlocksOverlapWindow(row.blocks, rule.startMinutes, rule.endMinutes)) {
      eligible = false;
      reasons.push('Bereits im Zeitraum eingeplant');
    }

    if (eligible && day <= 5 && !row.schedulingProfile.allowedWeekdays.includes(day)) {
      eligible = false;
      reasons.push('Wochentag laut Profil gesperrt');
    }

    if (eligible) {
      if (row.schedulingProfile.earliestStartMinutes > rule.startMinutes) {
        eligible = false;
        reasons.push('Fruehester Beginn spaeter als Regelbeginn');
      } else if (row.schedulingProfile.latestEndMinutes < rule.endMinutes) {
        eligible = false;
        reasons.push('Spaetestes Ende frueher als Regelende');
      }
    }

    if (eligible) {
      if (rule.slotKey === 'early') {
        if (
          row.schedulingProfile.blockedEarlyWeekdays.includes(day) ||
          row.schedulingProfile.earlyMaxPerWeek === 0 ||
          row.currentEarlyCountInWeek >= row.schedulingProfile.earlyMaxPerWeek
        ) {
          eligible = false;
          reasons.push('Fruehdienst laut Profil ausgeschlossen oder Limit erreicht');
        }
      } else if (rule.slotKey === 'late') {
        if (
          row.schedulingProfile.blockedLateWeekdays.includes(day) ||
          row.schedulingProfile.lateMaxPerWeek === 0 ||
          row.currentLateCountInWeek >= row.schedulingProfile.lateMaxPerWeek
        ) {
          eligible = false;
          reasons.push('Spaetdienst laut Profil ausgeschlossen oder Limit erreicht');
        }
      }
    }

    if (eligible) {
      let prevEnd: number | null = row.adjacentPrevEndMinutes;
      let prevDayGap = 1;
      if (day === 1 && row.prevWeekLastEndMinutes !== null && row.prevWeekLastDayOfWeek !== null) {
        prevEnd = row.prevWeekLastEndMinutes;
        prevDayGap = 8 - row.prevWeekLastDayOfWeek;
      }

      if (!checkRestPeriodSafe(prevEnd, prevDayGap, rule.startMinutes, row.isMinor)) {
        eligible = false;
        reasons.push(row.isMinor ? 'Ruhezeit unter 12h (JArbSchG)' : 'Ruhezeit unter 11h (ArbZG)');
      }
      if (eligible && !checkRestPeriodSafe(rule.endMinutes, 1, row.adjacentNextStartMinutes, row.isMinor)) {
        eligible = false;
        reasons.push(row.isMinor ? 'Ruhezeit zum Folgetag unter 12h' : 'Ruhezeit zum Folgetag unter 11h');
      }
    }

    if (eligible) {
      if (row.remainingMinutes > 0) {
        reasons.push('Reststunden verfuegbar');
      } else {
        reasons.push('Wochensoll bereits erreicht');
      }
    }

    results.push({
      staffId: row.staffId,
      eligible,
      hasRemainingHours: row.remainingMinutes > 0,
      remainingMinutes: row.remainingMinutes,
      reasons,
    });
  }

  return results;
}

export function evaluateEligibleStaffForSlot(
  day: number,
  slotConfig: CoverageSlotConfig,
  rows: ReadonlyArray<CoverageCellInput>
): CoverageEligibilityResult[] {
  const syntheticRule: CoverageRuleConfig = {
    id: `slot-${slotConfig.key}`,
    name: slotConfig.label,
    shortLabel: slotConfig.shortLabel,
    areaId: null,
    areaName: null,
    scopeLabel: 'Gesamthaus',
    weekdays: [day],
    startMinutes: slotConfig.startMinutes,
    endMinutes: slotConfig.endMinutes,
    minStaff: slotConfig.byDay[String(day)]?.minStaff ?? 0,
    idealStaff: slotConfig.byDay[String(day)]?.idealStaff ?? null,
    maxStaff: null,
    minQualifiedAdults: slotConfig.byDay[String(day)]?.minQualifiedAdults ?? 0,
    requireKeyHolder: slotConfig.byDay[String(day)]?.requireKeyHolder ?? false,
    slotKey: slotConfig.key,
  };

  return evaluateEligibleStaffForRule(day, syntheticRule, rows);
}
