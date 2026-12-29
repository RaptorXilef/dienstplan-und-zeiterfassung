import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  applyLocalDraftToPayload,
  buildCanonicalDraftFingerprint,
  buildLocalDraftStorageKey,
  clearLocalDraft,
  clearLocalDraftsForWeek,
  extractLocalDraftRows,
  formatDraftTimeHhMm,
  type LocalDraftStorage,
  loadRecoverableLocalDraft,
  resolveNextServerRevision,
  saveLocalDraft,
} from '../../assets/schedule/local-draft-recovery.ts';
import type { ScheduleRequestPayload } from '../../assets/schedule/types.ts';

class InMemoryStorage implements LocalDraftStorage {
  readonly store = new Map<string, string>();

  get length(): number {
    return this.store.size;
  }

  key(index: number): string | null {
    const keys = Array.from(this.store.keys());
    return keys[index] ?? null;
  }

  getItem(key: string): string | null {
    return this.store.get(key) ?? null;
  }

  setItem(key: string, value: string): void {
    this.store.set(key, value);
  }

  removeItem(key: string): void {
    this.store.delete(key);
  }
}

class ThrowingStorage implements LocalDraftStorage {
  getItem(): string | null {
    throw new Error('SecurityError');
  }

  setItem(): void {
    throw new Error('QuotaExceededError');
  }

  removeItem(): void {
    throw new Error('SecurityError');
  }
}

function makePayload(
  block1Start: string | null,
  block1End: string | null,
  dayNote: string | null = null
): ScheduleRequestPayload {
  return {
    selectedAreaId: null,
    detailLevel: 3,
    rows: [
      {
        staffId: '01950000-0000-7000-8000-000000000001',
        weeklyWorkDaysOverride: null,
        extraRowVisible: false,
        days: {
          '1': {
            dayOfWeek: 1,
            block1Start,
            block1End,
            block2Start: null,
            block2End: null,
            additionalBlocks: [],
            dayNote,
            timesheetRemarkOverride: 'Vertrauliche Bemerkung',
            manualBreakCorrectionMinutes: 0,
            manualOvertimeCorrectionDecimal: 0,
            manualOvertimeCorrectionMinutes: 0,
            weeklyHoursOverride: null,
            actualBlock1Start: null,
            actualBlock1End: null,
            actualBlock2Start: null,
            actualBlock2End: null,
            actualAdditionalBlocks: [],
            actualBreakCorrectionMinutes: null,
            actualCorrectionReason: 'Geheimer Korrekturgrund',
            dayEvents: [
              {
                id: 'evt-1',
                templateId: null,
                code: 'TERM',
                title: 'Elterngespraech',
                start: '10:00',
                end: '11:00',
                countsInGroupCoverage: false,
                targetAreaId: null,
                note: 'Privater Terminhinweis',
                privateNote: 'Sensible Privatnotiz',
                enteredByEmployee: false,
                createdByDisplayName: 'Anna Leitung',
              },
            ],
            planningStatus: block1Start !== null ? 'manual' : 'auto',
            isFlextimeDay: false,
            flextimeLabel: '',
          },
        },
      },
    ],
  };
}

describe('local-draft-recovery pure engine', () => {
  it('builds strictly scoped storage keys including area isolation without PII (S4-01)', () => {
    const keyA = buildLocalDraftStorageKey('u123456789ab', 'fac-1', 2026, 12);
    const keyArea1 = buildLocalDraftStorageKey('u123456789ab', 'fac-1', 2026, 12, 'area-eg');
    const keyArea2 = buildLocalDraftStorageKey('u123456789ab', 'fac-1', 2026, 12, 'area-og');
    const keyB = buildLocalDraftStorageKey('u999999999cd', 'fac-1', 2026, 12);
    const keyC = buildLocalDraftStorageKey('u123456789ab', 'fac-2', 2026, 12);
    const keyD = buildLocalDraftStorageKey('u123456789ab', 'fac-1', 2026, 13);

    assert.equal(keyA, 'schedule_autodraft_v1:u123456789ab:fac-1:2026:12:area:all');
    assert.equal(keyArea1, 'schedule_autodraft_v1:u123456789ab:fac-1:2026:12:area:area-eg');
    assert.notEqual(keyA, keyArea1);
    assert.notEqual(keyArea1, keyArea2);
    assert.notEqual(keyA, keyB);
    assert.notEqual(keyA, keyC);
    assert.notEqual(keyA, keyD);
  });

  it('preserves rows outside coveredStaffIds and never blanks missing rows in legacy drafts (S4-01)', () => {
    const rowA = makePayload('08:00', '16:00', 'Notiz A').rows[0];
    const rowB = makePayload('09:00', '17:00', 'Notiz B').rows[0];
    assert.ok(rowA);
    assert.ok(rowB);

    const baseTwoStaff: ScheduleRequestPayload = {
      selectedAreaId: null,
      detailLevel: 3,
      rows: [
        rowA,
        {
          ...rowB,
          staffId: '01950000-0000-7000-8000-000000000002',
        },
      ],
    };

    // Draft captured while filtered to area with only staff-1 (changed Monday to 07:00-15:00)
    const areaDraftRows = extractLocalDraftRows(makePayload('07:00', '15:00'));

    // With coveredStaffIds = [staff-1]: staff-1 updates, staff-2 stays completely untouched
    const mergedScoped = applyLocalDraftToPayload(baseTwoStaff, areaDraftRows, [
      '01950000-0000-7000-8000-000000000001',
    ]);
    assert.equal(mergedScoped.rows[0]?.days['1']?.block1Start, '07:00');
    assert.equal(mergedScoped.rows[1]?.days['1']?.block1Start, '09:00');
    assert.equal(mergedScoped.rows[1]?.days['1']?.block1End, '17:00');

    // Legacy draft without coveredStaffIds: missing staff-2 must NEVER be blanked
    const mergedLegacy = applyLocalDraftToPayload(baseTwoStaff, areaDraftRows);
    assert.equal(mergedLegacy.rows[0]?.days['1']?.block1Start, '07:00');
    assert.equal(mergedLegacy.rows[1]?.days['1']?.block1Start, '09:00');
    assert.equal(mergedLegacy.rows[1]?.days['1']?.block1End, '17:00');

    // Within a covered staff member, an erased shift restores as empty
    const erasedAreaDraft = extractLocalDraftRows(makePayload(null, null));
    const mergedErased = applyLocalDraftToPayload(baseTwoStaff, erasedAreaDraft, [
      '01950000-0000-7000-8000-000000000001',
    ]);
    assert.equal(mergedErased.rows[0]?.days['1']?.block1Start, null);
    assert.equal(mergedErased.rows[1]?.days['1']?.block1Start, '09:00');
  });

  it('persists coveredStaffIds and clears all area drafts plus legacy key for a published week (S4-01)', () => {
    const storage = new InMemoryStorage();
    const keyAll = buildLocalDraftStorageKey('user1', 'fac1', 2026, 10, 'all');
    const keyEg = buildLocalDraftStorageKey('user1', 'fac1', 2026, 10, 'area-eg');
    const legacyKey = 'schedule_autodraft_v1:user1:fac1:2026:10';
    const otherWeekKey = buildLocalDraftStorageKey('user1', 'fac1', 2026, 11, 'area-eg');

    const baselineFp = buildCanonicalDraftFingerprint(extractLocalDraftRows(makePayload('08:00', '16:00')));
    const editedRows = extractLocalDraftRows(makePayload('07:30', '15:30'));

    saveLocalDraft(storage, keyEg, editedRows, baselineFp, 'rev-1', new Date(2026, 2, 10, 8, 30, 0), [
      '01950000-0000-7000-8000-000000000001',
    ]);
    const loaded = loadRecoverableLocalDraft(storage, keyEg, baselineFp, 'rev-1');
    assert.deepEqual(loaded?.draft.coveredStaffIds, ['01950000-0000-7000-8000-000000000001']);

    storage.setItem(keyAll, '{"version":1}');
    storage.setItem(legacyKey, '{"version":1}');
    storage.setItem(otherWeekKey, '{"version":1}');

    clearLocalDraftsForWeek(storage, 'user1', 'fac1', 2026, 10);
    assert.equal(storage.getItem(keyAll), null);
    assert.equal(storage.getItem(keyEg), null);
    assert.equal(storage.getItem(legacyKey), null);
    assert.equal(storage.getItem(otherWeekKey), '{"version":1}');
  });

  it('persists DSGVO-minimal payload with zero notes, remarks, or PII and skips unchanged baseline', () => {
    const storage = new InMemoryStorage();
    const key = buildLocalDraftStorageKey('user1', 'fac1', 2026, 10);

    const serverPayload = makePayload('08:00', '16:00', 'Krankheit sehr vertraulich');
    const baselineRows = extractLocalDraftRows(serverPayload);
    const baselineFingerprint = buildCanonicalDraftFingerprint(baselineRows);

    // Unchanged state must NOT persist a draft
    const unchangedResult = saveLocalDraft(storage, key, baselineRows, baselineFingerprint, 'rev-aaa');
    assert.equal(unchangedResult.saved, false);
    assert.equal(unchangedResult.cleared, true);
    assert.equal(storage.getItem(key), null);

    // Edited shift persists ONLY shift coordinates + planningStatus
    const editedPayload = makePayload('07:30', '15:30', 'Krankheit sehr vertraulich');
    const editedRows = extractLocalDraftRows(editedPayload);
    const fixedTime = new Date(2026, 2, 10, 14, 7, 0);
    const savedResult = saveLocalDraft(storage, key, editedRows, baselineFingerprint, 'rev-aaa', fixedTime);
    assert.equal(savedResult.saved, true);
    assert.equal(savedResult.savedAtLabel, '14:07');

    const rawStored = storage.getItem(key) ?? '';
    assert.equal(rawStored.includes('07:30'), true);
    assert.equal(rawStored.includes('15:30'), true);
    assert.equal(rawStored.includes('Krankheit'), false);
    assert.equal(rawStored.includes('Vertrauliche'), false);
    assert.equal(rawStored.includes('Geheimer'), false);
    assert.equal(rawStored.includes('Sensible'), false);
    assert.equal(rawStored.includes('Anna Leitung'), false);
  });

  it('detects server revision conflicts and clears stale identical drafts on load', () => {
    const storage = new InMemoryStorage();
    const key = buildLocalDraftStorageKey('user1', 'fac1', 2026, 10);

    const serverPayload = makePayload('08:00', '16:00');
    const baselineFp = buildCanonicalDraftFingerprint(extractLocalDraftRows(serverPayload));
    const editedRows = extractLocalDraftRows(makePayload('09:00', '17:00'));

    saveLocalDraft(storage, key, editedRows, baselineFp, 'rev-111', new Date(2026, 2, 10, 9, 45, 0));

    // Same server revision -> recoverable without conflict
    const clean = loadRecoverableLocalDraft(storage, key, baselineFp, 'rev-111');
    assert.notEqual(clean, null);
    assert.equal(clean?.hasServerConflict, false);
    assert.equal(clean?.savedAtLabel, '09:45');

    // Different server revision -> recoverable WITH explicit server conflict flag
    const conflict = loadRecoverableLocalDraft(storage, key, baselineFp, 'rev-222');
    assert.notEqual(conflict, null);
    assert.equal(conflict?.hasServerConflict, true);

    // If server now matches the draft content -> stale draft silently cleared and returns null
    const editedFp = buildCanonicalDraftFingerprint(editedRows);
    const stale = loadRecoverableLocalDraft(storage, key, editedFp, 'rev-222');
    assert.equal(stale, null);
    assert.equal(storage.getItem(key), null);
  });

  it('merges restored draft shifts onto server payload without losing server notes or events', () => {
    const serverPayload = makePayload('08:00', '16:00', 'Urlaub');
    const draftRows = extractLocalDraftRows(makePayload('07:00', '15:00'));

    const merged = applyLocalDraftToPayload(serverPayload, draftRows);
    const mon = merged.rows[0]?.days['1'];
    assert.equal(mon?.block1Start, '07:00');
    assert.equal(mon?.block1End, '15:00');
    assert.equal(mon?.dayNote, 'Urlaub');
    assert.equal(mon?.timesheetRemarkOverride, 'Vertrauliche Bemerkung');
    assert.equal(mon?.dayEvents.length, 1);
  });

  it('handles storage exceptions, corrupt JSON, and time formatting gracefully', () => {
    const throwing = new ThrowingStorage();
    const key = buildLocalDraftStorageKey('user1', 'fac1', 2026, 10);
    const rows = extractLocalDraftRows(makePayload('08:00', '16:00'));

    const saveRes = saveLocalDraft(throwing, key, rows, '[]', 'rev-1');
    assert.equal(saveRes.saved, false);
    assert.equal(loadRecoverableLocalDraft(throwing, key, '[]', 'rev-1'), null);
    assert.doesNotThrow(() => clearLocalDraft(throwing, key));

    const mem = new InMemoryStorage();
    mem.setItem(key, '{broken-json');
    assert.equal(loadRecoverableLocalDraft(mem, key, '[]', 'rev-1'), null);
    assert.equal(mem.getItem(key), null);

    assert.equal(formatDraftTimeHhMm('invalid-date'), '--:--');
  });

  it('synchronizes serverRevision after discard-auto even when hasUnsavedEdits is true (H-05)', () => {
    const storage = new InMemoryStorage();
    const key = buildLocalDraftStorageKey('user1', 'fac1', 2026, 20);
    const baselineFp = buildCanonicalDraftFingerprint(extractLocalDraftRows(makePayload('08:00', '16:00')));
    const manualEdits = extractLocalDraftRows(makePayload('07:30', '16:00'));

    // Server had rev-A; planner has unsaved manual edits and clicks discard-auto -> server persists rev-B
    let currentServerRevision = 'rev-A';
    currentServerRevision = resolveNextServerRevision(currentServerRevision, 'rev-B');
    assert.equal(currentServerRevision, 'rev-B');

    // Empty or undefined incoming revisions must preserve current revision
    assert.equal(resolveNextServerRevision('rev-B', undefined), 'rev-B');
    assert.equal(resolveNextServerRevision('rev-B', '   '), 'rev-B');

    // Saving local draft with the synchronized rev-B produces zero false server conflict
    saveLocalDraft(storage, key, manualEdits, baselineFp, currentServerRevision);
    const recovered = loadRecoverableLocalDraft(storage, key, baselineFp, 'rev-B');
    assert.notEqual(recovered, null);
    assert.equal(recovered?.hasServerConflict, false);
  });
});
