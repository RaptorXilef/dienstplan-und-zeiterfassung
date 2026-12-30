import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  activateBasePlanningTool,
  canEraseCell,
  countEditablePinnedCells,
  createInitialPlanningToolState,
  isInactiveLockedCell,
  nextStatusAfterPinClick,
  resetPlanningToolState,
  resolveBulkPinAction,
  toggleKeyboardSwapSource,
  toggleStampTemplateTool,
} from '../../assets/schedule/planning-tools.ts';

describe('planning-tools pure transitions', () => {
  it('toggles auto <-> pinned, releases manual to auto, and ignores empty/locked cells', () => {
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
      nextStatus: 'auto',
      changed: true,
      reason: 'released_manual',
    });

    assert.deepEqual(nextStatusAfterPinClick('auto', false, false), {
      nextStatus: 'auto',
      changed: false,
      reason: 'empty',
    });

    assert.deepEqual(nextStatusAfterPinClick('pinned', false, false), {
      nextStatus: 'pinned',
      changed: false,
      reason: 'empty',
    });

    assert.deepEqual(nextStatusAfterPinClick('auto', true, true), {
      nextStatus: 'auto',
      changed: false,
      reason: 'locked',
    });
  });

  it('counts only editable non-empty pinned cells', () => {
    assert.equal(
      countEditablePinnedCells([
        { status: 'pinned', hasShiftContent: true, isLocked: false },
        { status: 'pinned', hasShiftContent: false, isLocked: false },
        { status: 'pinned', hasShiftContent: true, isLocked: true },
        { status: 'auto', hasShiftContent: true, isLocked: false },
        { status: 'manual', hasShiftContent: true, isLocked: false },
      ]),
      1
    );
  });

  it('guards eraser against locked cells', () => {
    assert.equal(canEraseCell(false), true);
    assert.equal(canEraseCell(true), false);
  });

  it('detects inactive locked day cells from data-inactive-day attribute', () => {
    assert.equal(isInactiveLockedCell({ inactiveDay: '1' }), true);
    assert.equal(isInactiveLockedCell({ inactiveDay: '0' }), false);
    assert.equal(isInactiveLockedCell({}), false);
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

  it('manages stamp-brush mode, keyboard swap source, and Esc reset cleanly', () => {
    const initial = createInitialPlanningToolState();
    assert.deepEqual(initial, { activeTool: 'select', activeTemplateId: null, swapSource: null });

    const stamped = toggleStampTemplateTool(initial, 'tpl-early');
    assert.deepEqual(stamped, { activeTool: 'stamp', activeTemplateId: 'tpl-early', swapSource: null });

    // Switching to another template keeps stamp mode with new template ID
    const switchedTemplate = toggleStampTemplateTool(stamped, 'tpl-late');
    assert.deepEqual(switchedTemplate, { activeTool: 'stamp', activeTemplateId: 'tpl-late', swapSource: null });

    // Re-clicking active template returns to select
    const toggledOff = toggleStampTemplateTool(switchedTemplate, 'tpl-late');
    assert.deepEqual(toggledOff, { activeTool: 'select', activeTemplateId: null, swapSource: null });

    // Activating keyboard swap clears stamp mode and sets source cell
    const withSwap = toggleKeyboardSwapSource(stamped, { staffId: 'staff-1', day: 2 });
    assert.deepEqual(withSwap, {
      activeTool: 'select',
      activeTemplateId: null,
      swapSource: { staffId: 'staff-1', day: 2 },
    });

    // Re-clicking same swap source cancels cleanly
    const cancelledSwap = toggleKeyboardSwapSource(withSwap, { staffId: 'staff-1', day: 2 });
    assert.deepEqual(cancelledSwap, { activeTool: 'select', activeTemplateId: null, swapSource: null });

    // Activating pin clears swap source
    const pinned = activateBasePlanningTool('pin');
    assert.deepEqual(pinned, { activeTool: 'pin', activeTemplateId: null, swapSource: null });

    // Esc reset always returns to select
    assert.deepEqual(resetPlanningToolState(), { activeTool: 'select', activeTemplateId: null, swapSource: null });
  });
});
