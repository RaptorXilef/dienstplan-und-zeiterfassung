import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  createDirtyTracker,
  serializeTrackedEntries,
  shouldBypassBeforeUnloadForSubmit,
} from '../../assets/ui/unsaved-changes.ts';

describe('automation unsaved-changes dirty tracker', () => {
  it('serializes form entries deterministically regardless of insertion order', () => {
    const a = serializeTrackedEntries([
      ['weekdays[]', '2'],
      ['name', 'Fruehdienst'],
      ['weekdays[]', '1'],
    ]);
    const b = serializeTrackedEntries([
      ['name', 'Fruehdienst'],
      ['weekdays[]', '1'],
      ['weekdays[]', '2'],
    ]);

    assert.equal(a, b);
  });

  it('tracks dirty state per form and clears automatically when reverted to baseline', () => {
    const baselineA = serializeTrackedEntries([
      ['name', 'Alt'],
      ['min_staff', '2'],
    ]);
    const baselineB = serializeTrackedEntries([['enforce_min_rest_period', '1']]);

    const tracker = createDirtyTracker({
      formA: baselineA,
      formB: baselineB,
    });

    assert.equal(tracker.isDirty(), false);
    assert.equal(tracker.isDirty('formA'), false);

    // Editing formA marks only formA dirty
    const editedA = serializeTrackedEntries([
      ['name', 'Neu'],
      ['min_staff', '2'],
    ]);
    assert.equal(tracker.update('formA', editedA), true);
    assert.equal(tracker.isDirty(), true);
    assert.equal(tracker.isDirty('formA'), true);
    assert.equal(tracker.isDirty('formB'), false);

    // Reverting formA back to initial values clears dirty state without false positives
    assert.equal(tracker.update('formA', baselineA), false);
    assert.equal(tracker.isDirty(), false);
    assert.equal(tracker.isDirty('formA'), false);

    // Resetting clears dirty state and preserves baseline
    tracker.update('formB', serializeTrackedEntries([]));
    assert.equal(tracker.isDirty('formB'), true);
    tracker.reset('formB');
    assert.equal(tracker.isDirty('formB'), false);
    assert.equal(tracker.getBaseline('formB'), baselineB);
  });

  it('bypasses beforeunload for POST submissions while still guarding GET filter forms', () => {
    assert.equal(shouldBypassBeforeUnloadForSubmit('post'), true);
    assert.equal(shouldBypassBeforeUnloadForSubmit('POST'), true);
    assert.equal(shouldBypassBeforeUnloadForSubmit('get'), false);
    assert.equal(shouldBypassBeforeUnloadForSubmit('GET'), false);
    assert.equal(shouldBypassBeforeUnloadForSubmit('  get  '), false);
  });
});
