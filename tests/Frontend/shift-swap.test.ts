import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  buildShiftSwapOptionPreviews,
  computeIncomingShiftPlacement,
  evaluateShiftSwap,
  resolveShiftSwapPlacements,
  type SwapCellSnapshot,
} from '../../assets/schedule/shift-swap.ts';

function makeCell(overrides: Partial<SwapCellSnapshot> = {}): SwapCellSnapshot {
  return {
    staffId: 'staff-a',
    staffName: 'Anna',
    day: 1,
    dayLabel: 'Mo',
    isLocked: false,
    isMinor: false,
    targetNetMinutes: 480,
    avgDailyNetMinutes: 480,
    block1Start: '07:30',
    block1End: '16:00',
    block2Start: '',
    block2End: '',
    additionalBlocks: [],
    ...overrides,
  };
}

describe('shift-swap pure engine', () => {
  it('rejects same cell, locked cells, and two empty cells cleanly', () => {
    const cellA = makeCell();
    assert.equal(evaluateShiftSwap(cellA, cellA).reason, 'same_cell');

    const lockedTarget = makeCell({ staffId: 'staff-b', isLocked: true });
    assert.equal(evaluateShiftSwap(cellA, lockedTarget).reason, 'locked');

    const emptyA = makeCell({ block1Start: '', block1End: '' });
    const emptyB = makeCell({ staffId: 'staff-b', block1Start: '', block1End: '' });
    assert.equal(evaluateShiftSwap(emptyA, emptyB).reason, 'both_empty');
  });

  it('executes directly without dialog when daily targets and minor break rules match', () => {
    const a = makeCell({ staffId: 'staff-a', targetNetMinutes: 480, block1Start: '07:00', block1End: '15:30' });
    const b = makeCell({ staffId: 'staff-b', targetNetMinutes: 480, block1Start: '08:30', block1End: '17:00' });

    const evaluation = evaluateShiftSwap(a, b);
    assert.equal(evaluation.canExecute, true);
    assert.equal(evaluation.isMoveToEmpty, false);
    assert.equal(evaluation.requiresModeDialog, false);

    const placed = resolveShiftSwapPlacements(evaluation, 'exact_1to1', 'minute_exact');
    assert.equal(placed.sourceAfter.block1Start, '08:30');
    assert.equal(placed.sourceAfter.block1End, '17:00');
    assert.equal(placed.targetAfter.block1Start, '07:00');
    assert.equal(placed.targetAfter.block1End, '15:30');
  });

  it('computes all 4 unequal-duration modes accurately including exact midpoint 8h <-> 6h examples', () => {
    const staff8h = makeCell({
      staffId: 'staff-8h',
      staffName: 'Anna',
      day: 1,
      dayLabel: 'Mo',
      targetNetMinutes: 480,
      avgDailyNetMinutes: 480,
      block1Start: '07:30',
      block1End: '16:00',
    });
    const staff6h = makeCell({
      staffId: 'staff-6h',
      staffName: 'Ben',
      day: 2,
      dayLabel: 'Di',
      targetNetMinutes: 360,
      avgDailyNetMinutes: 360,
      block1Start: '08:30',
      block1End: '14:30',
    });

    const evaluation = evaluateShiftSwap(staff8h, staff6h);
    assert.equal(evaluation.canExecute, true);
    assert.equal(evaluation.requiresModeDialog, true);

    const previews = buildShiftSwapOptionPreviews(evaluation, 'minute_exact');
    assert.equal(previews.length, 4);

    // 1. keep_start: Ben receives 07:30 + 6h = 13:30; Anna receives 08:30 + 8h30m = 17:00
    const keepStart = previews[0];
    assert.equal(keepStart?.mode, 'keep_start');
    assert.equal(keepStart?.targetAfter.block1Start, '07:30');
    assert.equal(keepStart?.targetAfter.block1End, '13:30');
    assert.equal(keepStart?.sourceAfter.block1Start, '08:30');
    assert.equal(keepStart?.sourceAfter.block1End, '17:00');

    // 2. keep_end: Ben receives 16:00 - 6h = 10:00..16:00; Anna receives 14:30 - 8h30m = 06:00..14:30
    const keepEnd = previews[1];
    assert.equal(keepEnd?.mode, 'keep_end');
    assert.equal(keepEnd?.targetAfter.block1Start, '10:00');
    assert.equal(keepEnd?.targetAfter.block1End, '16:00');
    assert.equal(keepEnd?.sourceAfter.block1Start, '06:00');
    assert.equal(keepEnd?.sourceAfter.block1End, '14:30');

    // 3. keep_midpoint: Ben receives 08:45-14:45; Anna receives 07:15-15:45
    const keepMid = previews[2];
    assert.equal(keepMid?.mode, 'keep_midpoint');
    assert.equal(keepMid?.recommended, true);
    assert.equal(keepMid?.targetAfter.block1Start, '08:45');
    assert.equal(keepMid?.targetAfter.block1End, '14:45');
    assert.equal(keepMid?.sourceAfter.block1Start, '07:15');
    assert.equal(keepMid?.sourceAfter.block1End, '15:45');

    // 4. exact_1to1: exact copy verbatim
    const exact = previews[3];
    assert.equal(exact?.mode, 'exact_1to1');
    assert.equal(exact?.targetAfter.block1Start, '07:30');
    assert.equal(exact?.targetAfter.block1End, '16:00');
    assert.equal(exact?.sourceAfter.block1Start, '08:30');
    assert.equal(exact?.sourceAfter.block1End, '14:30');
  });

  it('clamps keep_midpoint cleanly at 00:00 and 23:59 boundaries on the 15-minute grid', () => {
    const receiver8h = makeCell({ staffId: 'staff-8h', targetNetMinutes: 480 });

    const veryEarly = makeCell({ block1Start: '00:15', block1End: '06:15', targetNetMinutes: 360 });
    const clampedEarly = computeIncomingShiftPlacement(veryEarly, receiver8h, 'keep_midpoint', 'minute_exact');
    assert.equal(clampedEarly.block1Start, '00:00');
    assert.equal(clampedEarly.block1End, '08:30');
    assert.equal(clampedEarly.outOfBounds, false);

    const veryLate = makeCell({ block1Start: '18:00', block1End: '23:00', targetNetMinutes: 300 });
    const clampedLate = computeIncomingShiftPlacement(veryLate, receiver8h, 'keep_midpoint', 'minute_exact');
    assert.equal(clampedLate.block1Start, '15:15');
    assert.equal(clampedLate.block1End, '23:45');
    assert.equal(clampedLate.outOfBounds, false);
  });

  it('triggers dialog and applies JArbSchG youth break when adult 6h swaps with minor 6h', () => {
    const adult6h = makeCell({
      staffId: 'adult',
      isMinor: false,
      targetNetMinutes: 360,
      block1Start: '07:30',
      block1End: '13:30',
    });
    const minor6h = makeCell({
      staffId: 'minor',
      isMinor: true,
      targetNetMinutes: 360,
      block1Start: '08:00',
      block1End: '14:30',
    });

    const evaluation = evaluateShiftSwap(adult6h, minor6h);
    assert.equal(evaluation.requiresModeDialog, true);

    // Minor with 6h (360m) net requires 60m JArbSchG break -> 420m gross (7h) centered around 10:30 = 07:00-14:00
    const minorMid = computeIncomingShiftPlacement(adult6h, minor6h, 'keep_midpoint', 'full_deduction');
    assert.equal(minorMid.block1Start, '07:00');
    assert.equal(minorMid.block1End, '14:00');
  });

  it('handles move-to-empty cell and split-shift recommendations cleanly', () => {
    const splitSource = makeCell({
      staffId: 'staff-a',
      targetNetMinutes: 480,
      block1Start: '07:00',
      block1End: '12:00',
      block2Start: '13:00',
      block2End: '16:00',
    });
    const emptyTarget6h = makeCell({
      staffId: 'staff-b',
      day: 3,
      targetNetMinutes: 360,
      block1Start: '',
      block1End: '',
    });

    const evaluation = evaluateShiftSwap(splitSource, emptyTarget6h);
    assert.equal(evaluation.canExecute, true);
    assert.equal(evaluation.isMoveToEmpty, true);
    assert.equal(evaluation.requiresModeDialog, true);
    assert.equal(evaluation.hasSplitShifts, true);

    const previews = buildShiftSwapOptionPreviews(evaluation, 'minute_exact');
    assert.equal(previews[3]?.recommended, true);
    assert.equal(previews[0]?.clearsAdditionalBlocks, true);
    assert.equal(previews[3]?.targetAfter.block2Start, '13:00');
    assert.equal(previews[3]?.targetAfter.block2End, '16:00');
    assert.equal(previews[3]?.sourceAfter.block1Start, '');
  });
});
