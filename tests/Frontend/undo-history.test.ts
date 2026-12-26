import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { clearPersistedUndoHistory, UndoHistory, type UndoHistoryStorage } from '../../assets/schedule/undo-history.ts';

function createMemoryStorage(): UndoHistoryStorage {
  const store = new Map<string, string>();
  return {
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
});
