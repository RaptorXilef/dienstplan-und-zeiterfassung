import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  createDirtyTracker,
  createSubmitBypassState,
  evaluateSubmitBypass,
  SUBMIT_BYPASS_RECOVERY_MS,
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

  it('scopes submit bypass strictly to non-prevented tracked POST forms without other dirty forms', () => {
    assert.ok(SUBMIT_BYPASS_RECOVERY_MS >= 10_000);

    // Canceled submit (validation or JS preventDefault) must never disable beforeunload
    assert.deepEqual(evaluateSubmitBypass('post', true, true, false), {
      bypass: false,
      recoveryDelayMs: null,
    });

    // Unrelated or modal <dialog> POST form must never disable beforeunload for tracked forms
    assert.deepEqual(evaluateSubmitBypass('post', false, false, false), {
      bypass: false,
      recoveryDelayMs: null,
    });

    // Tracked GET form must never bypass beforeunload
    assert.deepEqual(evaluateSubmitBypass('get', false, true, false), {
      bypass: false,
      recoveryDelayMs: null,
    });

    // Submitting one tracked form while another tracked form on the page is still dirty keeps the guard active
    assert.deepEqual(evaluateSubmitBypass('post', false, true, true), {
      bypass: false,
      recoveryDelayMs: null,
    });

    // Real non-prevented POST submit of a tracked form with no other dirty tracked forms bypasses with recovery delay
    assert.deepEqual(evaluateSubmitBypass('POST', false, true, false), {
      bypass: true,
      recoveryDelayMs: SUBMIT_BYPASS_RECOVERY_MS,
    });

    // Explicit confirmed bypass (e.g. mail test submit after in-app confirmation dialog) bypasses even on untracked POST form (S4-09)
    assert.deepEqual(evaluateSubmitBypass('POST', false, false, true, true), {
      bypass: true,
      recoveryDelayMs: SUBMIT_BYPASS_RECOVERY_MS,
    });

    // Explicit bypass still respects canceled submits and GET forms
    assert.deepEqual(evaluateSubmitBypass('POST', true, false, false, true), {
      bypass: false,
      recoveryDelayMs: null,
    });
    assert.deepEqual(evaluateSubmitBypass('GET', false, false, false, true), {
      bypass: false,
      recoveryDelayMs: null,
    });
  });

  it('keeps beforeunload bypassed across async Firefox POST redirect and re-arms on pageshow or recovery timeout', () => {
    let nextTimerId = 1;
    const scheduled = new Map<number, { callback: () => void; delayMs: number }>();
    const bypassState = createSubmitBypassState(
      (callback, delayMs) => {
        const id = nextTimerId++;
        scheduled.set(id, { callback, delayMs });
        return id;
      },
      (timerId) => {
        scheduled.delete(timerId);
      }
    );

    assert.equal(bypassState.isBypassing(), false);

    // Invalid/prevented submission must never arm bypass
    bypassState.applyDecision(evaluateSubmitBypass('POST', true, true, false));
    assert.equal(bypassState.isBypassing(), false);
    assert.equal(scheduled.size, 0);

    // Legitimate POST submit arms bypass with recovery delay >= 10s (never 0ms setTimeout!)
    bypassState.applyDecision(evaluateSubmitBypass('POST', false, true, false));
    assert.equal(bypassState.isBypassing(), true);
    assert.equal(scheduled.size, 1);
    const firstTimer = Array.from(scheduled.values())[0];
    assert.ok(firstTimer !== undefined);
    assert.equal(firstTimer.delayMs, SUBMIT_BYPASS_RECOVERY_MS);
    assert.ok(firstTimer.delayMs >= 10_000);

    // When Firefox receives 302 redirect headers 250ms later and fires beforeunload, bypass is still active
    assert.equal(bypassState.isBypassing(), true);

    // Back-navigation via bfcache (pageshow) clears bypass and cancels recovery timer
    bypassState.clear();
    assert.equal(bypassState.isBypassing(), false);
    assert.equal(scheduled.size, 0);

    // If a POST returns a file download / HTTP 204 without unloading, recovery timer re-arms guard
    bypassState.applyDecision(evaluateSubmitBypass('POST', false, true, false));
    assert.equal(bypassState.isBypassing(), true);
    const recoveryTimer = Array.from(scheduled.values())[0];
    assert.ok(recoveryTimer !== undefined);
    recoveryTimer.callback();
    assert.equal(bypassState.isBypassing(), false);
  });
});
