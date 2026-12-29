import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  buildUndoStorageKey,
  clearPersistedUndoHistoriesForWeek,
  clearPersistedUndoHistory,
  UndoHistory,
  type UndoHistoryStorage,
} from '../../assets/schedule/undo-history.ts';

function createMemoryStorage(): UndoHistoryStorage {
  const store = new Map<string, string>();
  return {
    get length(): number {
      return store.size;
    },
    key(index: number): string | null {
      const keys = Array.from(store.keys());
      return keys[index] ?? null;
    },
    getItem(key: string): string | null {
      return store.get(key) ?? null;
    },
    setItem(key: string, value: string): void {
      store.set(key, value);
    },
    removeItem(key: string): void {
      store.delete(key);
    },
  };
}

describe('UndoHistory 100-step ring buffer', () => {
  it('supports push, deduplication, undo, redo, and redo-branch truncation on new edit', () => {
    const history = new UndoHistory<{ v: number }>({ v: 0 });
    assert.equal(history.canUndo(), false);
    assert.equal(history.canRedo(), false);

    // Identical state is deduplicated
    assert.equal(history.push({ v: 0 }), false);
    assert.equal(history.canUndo(), false);

    assert.equal(history.push({ v: 1 }), true);
    assert.equal(history.push({ v: 2 }), true);
    assert.deepEqual(history.counts(), { undo: 2, redo: 0 });

    assert.deepEqual(history.undo(), { v: 1 });
    assert.deepEqual(history.counts(), { undo: 1, redo: 1 });
    assert.equal(history.canRedo(), true);

    // New edit truncates redo branch
    assert.equal(history.push({ v: 99 }), true);
    assert.equal(history.canRedo(), false);
    assert.equal(history.redo(), null);
    assert.deepEqual(history.counts(), { undo: 2, redo: 0 });

    assert.deepEqual(history.undo(), { v: 1 });
    assert.deepEqual(history.undo(), { v: 0 });
    assert.equal(history.undo(), null);
    assert.deepEqual(history.redo(), { v: 1 });
    assert.deepEqual(history.redo(), { v: 99 });
  });

  it('caps history at 100 undo steps by evicting the oldest entries', () => {
    const history = new UndoHistory<number>(0, { maxSteps: 100 });
    for (let i = 1; i <= 125; i += 1) {
      history.push(i);
    }

    assert.deepEqual(history.counts(), { undo: 100, redo: 0 });

    let lastPopped: number | null = null;
    let steps = 0;
    while (history.canUndo()) {
      lastPopped = history.undo();
      steps += 1;
    }

    assert.equal(steps, 100);
    assert.equal(lastPopped, 25);
  });

  it('persists to storage, restores cleanly, and purges completely on publish', () => {
    const storage = createMemoryStorage();
    const key = 'schedule_undo:fac-1:2026:24';

    const first = new UndoHistory<{ shift: string }>(
      { shift: '08:00-16:30' },
      { maxSteps: 100, storageKey: key, storage }
    );
    first.push({ shift: '09:00-17:30' });

    const restored = new UndoHistory<{ shift: string }>(null, { maxSteps: 100, storageKey: key, storage });
    assert.equal(restored.canUndo(), true);
    assert.deepEqual(restored.undo(), { shift: '08:00-16:30' });

    // Simulate publish clearing sessionStorage
    clearPersistedUndoHistory(key, storage);
    assert.equal(storage.getItem(key), null);

    // Clear resets in-memory stacks too
    restored.clear({ shift: '08:00-16:30' });
    assert.deepEqual(restored.counts(), { undo: 0, redo: 0 });
    assert.equal(restored.canUndo(), false);
    assert.equal(restored.canRedo(), false);
  });

  it('scopes storage keys by user & area and invalidates stale storage on server revision mismatch (S4-08)', () => {
    const storage = createMemoryStorage();
    const keyAreaA = buildUndoStorageKey('user1', 'fac-1', 2026, 24, 'area-a');
    const keyAreaB = buildUndoStorageKey('user1', 'fac-1', 2026, 24, 'area-b');
    const keyOtherWeek = buildUndoStorageKey('user1', 'fac-1', 2026, 25, 'area-a');
    assert.equal(keyAreaA, 'schedule_undo_v2:user1:fac-1:2026:24:area:area-a');
    assert.notEqual(keyAreaA, keyAreaB);

    // Save undo stack under revision rev-1
    const first = new UndoHistory<{ shift: string }>(
      { shift: '08:00-16:00' },
      { maxSteps: 100, storageKey: keyAreaA, storage, expectedRevision: 'rev-1' }
    );
    first.push({ shift: '09:00-17:00' });

    // Matching revision restores cleanly
    const sameRev = new UndoHistory<{ shift: string }>(
      { shift: '08:00-16:00' },
      { maxSteps: 100, storageKey: keyAreaA, storage, expectedRevision: 'rev-1' }
    );
    assert.equal(sameRev.canUndo(), true);

    // Rebase revision on save -> persisted revision updates so reload matches new revision
    sameRev.setRevision('rev-2');
    const afterSaveReload = new UndoHistory<{ shift: string }>(
      { shift: '09:00-17:00' },
      { maxSteps: 100, storageKey: keyAreaA, storage, expectedRevision: 'rev-2' }
    );
    assert.equal(afterSaveReload.canUndo(), true);

    // Stale server revision -> purges stale sessionStorage and boots cleanly from fresh initialSnapshot
    const staleRev = new UndoHistory<{ shift: string }>(
      { shift: '07:00-15:00' },
      { maxSteps: 100, storageKey: keyAreaA, storage, expectedRevision: 'rev-3' }
    );
    assert.equal(staleRev.canUndo(), false);
    assert.equal(storage.getItem(keyAreaA), null);

    // Publish week purge removes legacy + all area v2 keys for that week without touching other weeks
    storage.setItem('schedule_undo:fac-1:2026:24', '{}');
    storage.setItem(keyAreaA, '{}');
    storage.setItem(keyAreaB, '{}');
    storage.setItem(keyOtherWeek, '{}');
    clearPersistedUndoHistoriesForWeek('fac-1', 2026, 24, storage);
    assert.equal(storage.getItem('schedule_undo:fac-1:2026:24'), null);
    assert.equal(storage.getItem(keyAreaA), null);
    assert.equal(storage.getItem(keyAreaB), null);
    assert.equal(storage.getItem(keyOtherWeek), '{}');
  });
});
