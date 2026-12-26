import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { canEraseCell, nextStatusAfterPinClick, resolveBulkPinAction } from '../../assets/schedule/planning-tools.ts';

describe('planning-tools pure transitions', () => {
  it('toggles auto <-> pinned while keeping manual and locked cells protected', () => {
    assert.deepEqual(nextStatusAfterPinClick('auto', true, false), {
      nextStatus: 'pinned',
      changed: true,
      reason: 'ok',
    });

    assert.deepEqual(nextStatusAfterPinClick('pinned', true, false), {
      nextStatus: 'auto',
      changed: true,
      reason: 'ok',
    });

    assert.deepEqual(nextStatusAfterPinClick('manual', true, false), {
      nextStatus: 'manual',
      changed: false,
      reason: 'manual_protected',
    });

    assert.deepEqual(nextStatusAfterPinClick('auto', false, false), {
      nextStatus: 'auto',
      changed: false,
      reason: 'empty',
    });

    assert.deepEqual(nextStatusAfterPinClick('auto', true, true), {
      nextStatus: 'auto',
      changed: false,
      reason: 'locked',
    });
  });

  it('guards eraser against locked cells', () => {
    assert.equal(canEraseCell(false), true);
    assert.equal(canEraseCell(true), false);
  });

  it('resolves bulk pin vs unpin actions across editable cells only', () => {
    assert.deepEqual(
      resolveBulkPinAction([
        { status: 'auto', hasShiftContent: true, isLocked: false },
        { status: 'pinned', hasShiftContent: true, isLocked: false },
        { status: 'manual', hasShiftContent: true, isLocked: false },
      ]),
      { mode: 'pin_all', affectedCount: 1 }
    );

    assert.deepEqual(
      resolveBulkPinAction([
        { status: 'pinned', hasShiftContent: true, isLocked: false },
        { status: 'pinned', hasShiftContent: true, isLocked: false },
        { status: 'auto', hasShiftContent: true, isLocked: true },
      ]),
      { mode: 'unpin_all', affectedCount: 2 }
    );

    assert.deepEqual(
      resolveBulkPinAction([
        { status: 'manual', hasShiftContent: true, isLocked: false },
        { status: 'auto', hasShiftContent: false, isLocked: false },
      ]),
      { mode: 'none', affectedCount: 0 }
    );
  });
});
