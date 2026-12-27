export type CoverageSlotKey = 'early' | 'core' | 'late';

type TrafficLightState = 'ok' | 'tight' | 'under' | 'holiday' | 'inactive';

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
        issueParts.push(`Unterdeckt (${delta})`);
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

    const deltaSuffix = delta < 0 ? ` (${delta})` : '';
    const badgeText = `${config.shortLabel} ${observed}/${rule.minStaff}${deltaSuffix}`;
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

export function evaluateEligibleStaffForSlot(
  day: number,
  slotConfig: CoverageSlotConfig,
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

    if (eligible && doesBlocksCoverWindow(row.blocks, slotConfig.startMinutes, slotConfig.endMinutes)) {
      eligible = false;
      reasons.push('Deckt Zeitfenster bereits ab');
    }

    if (eligible && doesBlocksOverlapWindow(row.blocks, slotConfig.startMinutes, slotConfig.endMinutes)) {
      eligible = false;
      reasons.push('Bereits im Zeitraum eingeplant');
    }

    if (eligible && day <= 5 && !row.schedulingProfile.allowedWeekdays.includes(day)) {
      eligible = false;
      reasons.push('Wochentag laut Profil gesperrt');
    }

    if (eligible) {
      if (slotConfig.key === 'early') {
        if (row.schedulingProfile.earliestStartMinutes > slotConfig.startMinutes) {
          eligible = false;
          reasons.push('Fruehester Beginn spaeter als Fruehdienst');
        }
        if (
          row.schedulingProfile.blockedEarlyWeekdays.includes(day) ||
          row.schedulingProfile.earlyMaxPerWeek === 0 ||
          row.currentEarlyCountInWeek >= row.schedulingProfile.earlyMaxPerWeek
        ) {
          eligible = false;
          reasons.push('Fruehdienst laut Profil ausgeschlossen oder Limit erreicht');
        }
      } else if (slotConfig.key === 'late') {
        if (row.schedulingProfile.latestEndMinutes < slotConfig.endMinutes) {
          eligible = false;
          reasons.push('Spaetestes Ende frueher als Spaetdienst');
        }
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

      if (!checkRestPeriodSafe(prevEnd, prevDayGap, slotConfig.startMinutes, row.isMinor)) {
        eligible = false;
        reasons.push(row.isMinor ? 'Ruhezeit unter 12h (JArbSchG)' : 'Ruhezeit unter 11h (ArbZG)');
      }
      if (eligible && !checkRestPeriodSafe(slotConfig.endMinutes, 1, row.adjacentNextStartMinutes, row.isMinor)) {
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
