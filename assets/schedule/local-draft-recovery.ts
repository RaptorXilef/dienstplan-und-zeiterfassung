import type { CellPlanningStatus } from './planning-tools.ts';
import type { ScheduleRequestPayload } from './types.ts';

export interface LocalDraftStorage {
  readonly length?: number;
  key?(index: number): string | null;
  getItem(key: string): string | null;
  setItem(key: string, value: string): void;
  removeItem(key: string): void;
}

interface LocalDraftBlock {
  start: string | null;
  end: string | null;
}

interface LocalDraftDayEntry {
  b1: LocalDraftBlock | null;
  b2: LocalDraftBlock | null;
  extra: LocalDraftBlock[];
  planningStatus: CellPlanningStatus;
  isFlextimeDay: boolean;
  flextimeLabel: string;
}

export type LocalDraftRowsMap = Record<string, Record<string, LocalDraftDayEntry>>;

interface LocalDraftPayloadV1 {
  version: 1;
  savedAtIso: string;
  serverRevision: string;
  rows: LocalDraftRowsMap;
  coveredStaffIds?: string[];
}

export interface LocalDraftSaveResult {
  saved: boolean;
  cleared: boolean;
  savedAtLabel: string | null;
}

export interface RecoverableLocalDraft {
  draft: LocalDraftPayloadV1;
  savedAtLabel: string;
  hasServerConflict: boolean;
}

const VALID_PLANNING_STATUSES: ReadonlySet<string> = new Set(['auto', 'manual', 'pinned']);

export function buildLocalDraftStorageKey(
  userKey: string,
  facilityId: string,
  year: number | string,
  week: number | string,
  areaId: string | null | undefined = 'all'
): string {
  const safeUser = userKey.trim() || 'anon';
  const safeFac = facilityId.trim() || 'fac';
  const safeArea = (areaId ?? '').trim() || 'all';
  return `schedule_autodraft_v1:${safeUser}:${safeFac}:${String(year)}:${String(week)}:area:${safeArea}`;
}

export function clearLocalDraftsForWeek(
  storage: LocalDraftStorage | null | undefined,
  userKey: string,
  facilityId: string,
  year: number | string,
  week: number | string
): void {
  if (!storage) {
    return;
  }
  const safeUser = userKey.trim() || 'anon';
  const safeFac = facilityId.trim() || 'fac';
  const legacyKey = `schedule_autodraft_v1:${safeUser}:${safeFac}:${String(year)}:${String(week)}`;
  const areaPrefix = `${legacyKey}:area:`;

  clearLocalDraft(storage, legacyKey);

  try {
    if (typeof storage.length === 'number' && typeof storage.key === 'function') {
      const keysToRemove: string[] = [];
      for (let i = 0; i < storage.length; i += 1) {
        const key = storage.key(i);
        if (key !== null && (key === legacyKey || key.startsWith(areaPrefix))) {
          keysToRemove.push(key);
        }
      }
      for (const key of keysToRemove) {
        clearLocalDraft(storage, key);
      }
    }
  } catch {
    // Ignore storage enumeration errors in restricted browsing modes
  }
}

export function resolveNextServerRevision(currentRevision: string, incomingRevision: string | undefined): string {
  if (incomingRevision === undefined) {
    return currentRevision;
  }
  const trimmed = incomingRevision.trim();
  return trimmed !== '' ? trimmed : currentRevision;
}

function normalizeTimeValue(raw: unknown): string | null {
  if (typeof raw !== 'string') {
    return null;
  }
  const trimmed = raw.trim();
  return trimmed === '' ? null : trimmed;
}

function normalizeBlock(start: unknown, end: unknown): LocalDraftBlock | null {
  const s = normalizeTimeValue(start);
  const e = normalizeTimeValue(end);
  if (s === null && e === null) {
    return null;
  }
  return { start: s, end: e };
}

function normalizePlanningStatus(raw: unknown): CellPlanningStatus {
  if (typeof raw === 'string' && VALID_PLANNING_STATUSES.has(raw)) {
    return raw as CellPlanningStatus;
  }
  return 'auto';
}

function isEmptyDefaultEntry(entry: LocalDraftDayEntry): boolean {
  return (
    entry.b1 === null &&
    entry.b2 === null &&
    entry.extra.length === 0 &&
    !entry.isFlextimeDay &&
    entry.flextimeLabel === '' &&
    entry.planningStatus === 'auto'
  );
}

/**
 * Extracts strictly DSGVO-safe shift coordinates & cell states from the grid payload.
 * Never persists staff names, emails, day notes, sick reasons, remarks, or private event notes.
 */
export function extractLocalDraftRows(payload: ScheduleRequestPayload): LocalDraftRowsMap {
  const rows: LocalDraftRowsMap = {};

  for (const row of payload.rows) {
    const staffId = row.staffId.trim();
    if (staffId === '') {
      continue;
    }

    const dayEntries: Record<string, LocalDraftDayEntry> = {};
    for (let day = 1; day <= 7; day += 1) {
      const dayKey = String(day);
      const dayPayload = row.days[dayKey];
      if (!dayPayload) {
        continue;
      }

      const b1 = normalizeBlock(dayPayload.block1Start, dayPayload.block1End);
      const b2 = normalizeBlock(dayPayload.block2Start, dayPayload.block2End);
      const extra: LocalDraftBlock[] = [];
      for (const extraBlock of dayPayload.additionalBlocks) {
        const normalized = normalizeBlock(extraBlock.start, extraBlock.end);
        if (normalized !== null) {
          extra.push(normalized);
        }
      }

      const isFlextimeDay = dayPayload.isFlextimeDay === true;
      const flextimeLabel = isFlextimeDay ? (dayPayload.flextimeLabel ?? '').trim() : '';
      const planningStatus = normalizePlanningStatus(dayPayload.planningStatus);

      const entry: LocalDraftDayEntry = {
        b1,
        b2,
        extra,
        planningStatus,
        isFlextimeDay,
        flextimeLabel,
      };

      if (!isEmptyDefaultEntry(entry)) {
        dayEntries[dayKey] = entry;
      }
    }

    if (Object.keys(dayEntries).length > 0) {
      rows[staffId] = dayEntries;
    }
  }

  return rows;
}

export function buildCanonicalDraftFingerprint(rows: LocalDraftRowsMap): string {
  const sortedStaffIds = Object.keys(rows).sort();
  const normalized: Array<[string, Array<[string, LocalDraftDayEntry]>]> = [];

  for (const staffId of sortedStaffIds) {
    const staffDays = rows[staffId];
    if (!staffDays) {
      continue;
    }
    const dayTuples: Array<[string, LocalDraftDayEntry]> = [];
    for (let day = 1; day <= 7; day += 1) {
      const dayKey = String(day);
      const entry = staffDays[dayKey];
      if (!entry || isEmptyDefaultEntry(entry)) {
        continue;
      }
      dayTuples.push([dayKey, entry]);
    }
    if (dayTuples.length > 0) {
      normalized.push([staffId, dayTuples]);
    }
  }

  return JSON.stringify(normalized);
}

export function formatDraftTimeHhMm(isoOrDate: string | Date): string {
  const date = isoOrDate instanceof Date ? isoOrDate : new Date(isoOrDate);
  if (Number.isNaN(date.getTime())) {
    return '--:--';
  }
  const hh = String(date.getHours()).padStart(2, '0');
  const mm = String(date.getMinutes()).padStart(2, '0');
  return `${hh}:${mm}`;
}

export function clearLocalDraft(storage: LocalDraftStorage | null | undefined, key: string): void {
  if (!storage || key === '') {
    return;
  }
  try {
    storage.removeItem(key);
  } catch {
    // Ignore storage unavailability / privacy mode restrictions
  }
}

export function saveLocalDraft(
  storage: LocalDraftStorage | null | undefined,
  key: string,
  rows: LocalDraftRowsMap,
  baselineFingerprint: string,
  serverRevision: string,
  now: Date = new Date(),
  coveredStaffIds?: readonly string[]
): LocalDraftSaveResult {
  if (!storage || key === '') {
    return { saved: false, cleared: false, savedAtLabel: null };
  }

  const currentFingerprint = buildCanonicalDraftFingerprint(rows);
  if (currentFingerprint === baselineFingerprint) {
    clearLocalDraft(storage, key);
    return { saved: false, cleared: true, savedAtLabel: null };
  }

  const normalizedCoveredIds =
    coveredStaffIds !== undefined
      ? Array.from(new Set(coveredStaffIds.map((id) => id.trim()).filter((id) => id !== '')))
      : [];

  const payload: LocalDraftPayloadV1 = {
    version: 1,
    savedAtIso: now.toISOString(),
    serverRevision,
    rows,
    ...(normalizedCoveredIds.length > 0 ? { coveredStaffIds: normalizedCoveredIds } : {}),
  };

  try {
    storage.setItem(key, JSON.stringify(payload));
    return {
      saved: true,
      cleared: false,
      savedAtLabel: formatDraftTimeHhMm(now),
    };
  } catch {
    return { saved: false, cleared: false, savedAtLabel: null };
  }
}

function parseStoredRows(raw: unknown): LocalDraftRowsMap | null {
  if (typeof raw !== 'object' || raw === null || Array.isArray(raw)) {
    return null;
  }

  const result: LocalDraftRowsMap = {};
  for (const [staffId, rawDays] of Object.entries(raw as Record<string, unknown>)) {
    if (staffId.trim() === '' || typeof rawDays !== 'object' || rawDays === null || Array.isArray(rawDays)) {
      continue;
    }

    const dayEntries: Record<string, LocalDraftDayEntry> = {};
    for (const [dayKey, rawEntry] of Object.entries(rawDays as Record<string, unknown>)) {
      const dayNum = Number.parseInt(dayKey, 10);
      if (!Number.isInteger(dayNum) || dayNum < 1 || dayNum > 7) {
        continue;
      }
      if (typeof rawEntry !== 'object' || rawEntry === null || Array.isArray(rawEntry)) {
        continue;
      }

      const rec = rawEntry as Record<string, unknown>;
      const rawB1 = typeof rec.b1 === 'object' && rec.b1 !== null ? (rec.b1 as Record<string, unknown>) : null;
      const rawB2 = typeof rec.b2 === 'object' && rec.b2 !== null ? (rec.b2 as Record<string, unknown>) : null;
      const b1 = rawB1 ? normalizeBlock(rawB1.start, rawB1.end) : null;
      const b2 = rawB2 ? normalizeBlock(rawB2.start, rawB2.end) : null;

      const extra: LocalDraftBlock[] = [];
      if (Array.isArray(rec.extra)) {
        for (const item of rec.extra) {
          if (typeof item === 'object' && item !== null) {
            const itemRec = item as Record<string, unknown>;
            const normalized = normalizeBlock(itemRec.start, itemRec.end);
            if (normalized !== null) {
              extra.push(normalized);
            }
          }
        }
      }

      const isFlextimeDay = rec.isFlextimeDay === true;
      const flextimeLabel = isFlextimeDay && typeof rec.flextimeLabel === 'string' ? rec.flextimeLabel.trim() : '';
      const entry: LocalDraftDayEntry = {
        b1,
        b2,
        extra,
        planningStatus: normalizePlanningStatus(rec.planningStatus),
        isFlextimeDay,
        flextimeLabel,
      };

      if (!isEmptyDefaultEntry(entry)) {
        dayEntries[String(dayNum)] = entry;
      }
    }

    if (Object.keys(dayEntries).length > 0) {
      result[staffId] = dayEntries;
    }
  }

  return result;
}

export function loadRecoverableLocalDraft(
  storage: LocalDraftStorage | null | undefined,
  key: string,
  baselineFingerprint: string,
  currentServerRevision: string
): RecoverableLocalDraft | null {
  if (!storage || key === '') {
    return null;
  }

  let raw: string | null = null;
  try {
    raw = storage.getItem(key);
  } catch {
    return null;
  }

  if (!raw) {
    return null;
  }

  try {
    const parsed: unknown = JSON.parse(raw);
    if (typeof parsed !== 'object' || parsed === null) {
      clearLocalDraft(storage, key);
      return null;
    }

    const rec = parsed as Record<string, unknown>;
    if (rec.version !== 1 || typeof rec.savedAtIso !== 'string') {
      clearLocalDraft(storage, key);
      return null;
    }

    const rows = parseStoredRows(rec.rows);
    if (rows === null) {
      clearLocalDraft(storage, key);
      return null;
    }

    const draftFingerprint = buildCanonicalDraftFingerprint(rows);
    if (draftFingerprint === baselineFingerprint) {
      clearLocalDraft(storage, key);
      return null;
    }

    const serverRevision = typeof rec.serverRevision === 'string' ? rec.serverRevision : '';
    const hasServerConflict =
      serverRevision !== '' && currentServerRevision !== '' && serverRevision !== currentServerRevision;
    const coveredStaffIds = Array.isArray(rec.coveredStaffIds)
      ? Array.from(
          new Set(
            rec.coveredStaffIds
              .filter((item): item is string => typeof item === 'string')
              .map((item) => item.trim())
              .filter((item) => item !== '')
          )
        )
      : undefined;

    return {
      draft: {
        version: 1,
        savedAtIso: rec.savedAtIso,
        serverRevision,
        rows,
        ...(coveredStaffIds && coveredStaffIds.length > 0 ? { coveredStaffIds } : {}),
      },
      savedAtLabel: formatDraftTimeHhMm(rec.savedAtIso),
      hasServerConflict,
    };
  } catch {
    clearLocalDraft(storage, key);
    return null;
  }
}

/**
 * Merges DSGVO-minimal draft entries onto a fresh base ScheduleRequestPayload,
 * preserving all server-side notes, remarks, actuals, day events, and rows outside
 * the draft's covered area scope.
 */
export function applyLocalDraftToPayload(
  basePayload: ScheduleRequestPayload,
  draftRows: LocalDraftRowsMap,
  coveredStaffIds?: readonly string[]
): ScheduleRequestPayload {
  const normalizedCovered =
    coveredStaffIds !== undefined ? coveredStaffIds.map((id) => id.trim()).filter((id) => id !== '') : [];
  const coveredSet = normalizedCovered.length > 0 ? new Set(normalizedCovered) : null;

  return {
    ...basePayload,
    rows: basePayload.rows.map((row) => {
      if (coveredSet !== null && !coveredSet.has(row.staffId)) {
        return row;
      }

      const staffDraft = draftRows[row.staffId];
      if (coveredSet === null && !staffDraft) {
        return row;
      }

      const nextDays: ScheduleRequestPayload['rows'][number]['days'] = {};

      for (const [dayKey, dayPayload] of Object.entries(row.days)) {
        const draftDay = staffDraft?.[dayKey];
        if (!draftDay) {
          if (coveredSet === null) {
            nextDays[dayKey] = dayPayload;
            continue;
          }

          nextDays[dayKey] = {
            ...dayPayload,
            block1Start: null,
            block1End: null,
            block2Start: null,
            block2End: null,
            additionalBlocks: [],
            planningStatus: 'auto',
            autoGenerated: false,
            isFlextimeDay: false,
            flextimeLabel: '',
          };
          continue;
        }

        nextDays[dayKey] = {
          ...dayPayload,
          block1Start: draftDay.b1?.start ?? null,
          block1End: draftDay.b1?.end ?? null,
          block2Start: draftDay.b2?.start ?? null,
          block2End: draftDay.b2?.end ?? null,
          additionalBlocks: draftDay.extra.map((b) => ({ start: b.start, end: b.end })),
          planningStatus: draftDay.planningStatus,
          autoGenerated: draftDay.planningStatus === 'auto',
          isFlextimeDay: draftDay.isFlextimeDay,
          flextimeLabel: draftDay.flextimeLabel,
        };
      }

      return {
        ...row,
        days: nextDays,
      };
    }),
  };
}
