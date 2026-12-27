import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  formatGhostHintLabel,
  GHOST_HINTS_STORAGE_KEY,
  type GhostShiftHint,
  planGhostCopy,
} from '../../assets/schedule/ghost-hints.ts';

describe('ghost-hints pure engine', () => {
  it('formats single-block and split-block previous-week hints concisely', () => {
    const single: GhostShiftHint = {
      block1Start: '07:30',
      block1End: '15:30',
      block2Start: '',
      block2End: '',
      additionalBlocks: [],
    };
    assert.equal(formatGhostHintLabel(single), 'Vorw.: 07:30-15:30');

    const split: GhostShiftHint = {
      block1Start: '07:30',
      block1End: '12:00',
      block2Start: '13:30',
      block2End: '16:30',
      additionalBlocks: [{ start: '17:00', end: '18:00' }],
    };
    assert.equal(formatGhostHintLabel(split), 'Vorw.: 07:30-12:00 +2');
    assert.equal(GHOST_HINTS_STORAGE_KEY, 'schedule_ghost_hints_enabled');
  });

  it('strictly skips locked, read-only, already-filled, and empty-hint cells while copying eligible shifts', () => {
    const ghostA: GhostShiftHint = {
      block1Start: '06:15',
      block1End: '14:15',
      block2Start: '',
      block2End: '',
      additionalBlocks: [],
    };
    const ghostB: GhostShiftHint = {
      block1Start: '08:00',
      block1End: '12:00',
      block2Start: '13:00',
      block2End: '16:00',
      additionalBlocks: [],
    };

    const plan = planGhostCopy([
      // Copyable
      { staffId: 's1', day: 1, isLocked: false, canEdit: true, hasCurrentShiftContent: false, ghost: ghostA },
      // Locked absence -> MUST skip
      { staffId: 's1', day: 2, isLocked: true, canEdit: true, hasCurrentShiftContent: false, ghost: ghostA },
      // Already filled -> MUST skip
      { staffId: 's1', day: 3, isLocked: false, canEdit: true, hasCurrentShiftContent: true, ghost: ghostA },
      // No hint -> MUST skip
      { staffId: 's1', day: 4, isLocked: false, canEdit: true, hasCurrentShiftContent: false, ghost: null },
      // Read-only row -> MUST skip
      { staffId: 's2', day: 1, isLocked: false, canEdit: false, hasCurrentShiftContent: false, ghost: ghostB },
      // Copyable split shift
      { staffId: 's3', day: 5, isLocked: false, canEdit: true, hasCurrentShiftContent: false, ghost: ghostB },
    ]);

    assert.equal(plan.toCopy.length, 2);
    assert.equal(plan.toCopy[0]?.staffId, 's1');
    assert.equal(plan.toCopy[0]?.day, 1);
    assert.equal(plan.toCopy[1]?.staffId, 's3');
    assert.equal(plan.toCopy[1]?.ghost.block2Start, '13:00');
    assert.equal(plan.skippedLocked, 2);
    assert.equal(plan.skippedFilled, 1);
    assert.equal(plan.skippedNoHint, 1);
  });
});
