import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  type BreakMode,
  completeShiftPair,
  lookupStatutoryBreakMinutes,
  resolveGrossMinutesForTargetNet,
} from '../../assets/schedule/auto-duration.ts';

describe('auto-duration statutory break and shift completion (ArbZG & JArbSchG)', () => {
  const modes: BreakMode[] = ['minute_exact', 'full_deduction'];

  it('computes exact adult ArbZG gross and break minutes matching PHP BreakCalculator', () => {
    const cases: Array<[number, number, number]> = [
      // [targetNet, expectedBreak, expectedGross]
      [0, 0, 0],
      [-10, 0, 0],
      [240, 0, 240],
      [360, 0, 360],
      [361, 30, 391],
      [480, 30, 510],
      [510, 30, 540],
      [511, 45, 556],
      [540, 45, 585],
      [570, 45, 615],
      [600, 45, 645],
    ];

    for (const mode of modes) {
      for (const [targetNet, expectedBreak, expectedGross] of cases) {
        const res = resolveGrossMinutesForTargetNet(targetNet, false, mode);
        assert.equal(res.grossMinutes, expectedGross, `adult gross targetNet=${targetNet} mode=${mode}`);
        assert.equal(res.breakMinutes, expectedBreak, `adult break targetNet=${targetNet} mode=${mode}`);
      }
    }
  });

  it('computes exact minor JArbSchG gross and break minutes matching PHP BreakCalculator', () => {
    const cases: Array<[number, number, number]> = [
      [240, 0, 240],
      [270, 0, 270],
      [271, 30, 301],
      [300, 30, 330],
      [330, 30, 360],
      [331, 60, 391],
      [360, 60, 420],
      [480, 60, 540],
    ];

    for (const mode of modes) {
      for (const [targetNet, expectedBreak, expectedGross] of cases) {
        const res = resolveGrossMinutesForTargetNet(targetNet, true, mode);
        assert.equal(res.grossMinutes, expectedGross, `minor gross targetNet=${targetNet} mode=${mode}`);
        assert.equal(res.breakMinutes, expectedBreak, `minor break targetNet=${targetNet} mode=${mode}`);
      }
    }
  });

  it('distinguishes minute_exact ramp vs full_deduction in lookupStatutoryBreakMinutes', () => {
    assert.equal(lookupStatutoryBreakMinutes(370, false, 'minute_exact'), 10);
    assert.equal(lookupStatutoryBreakMinutes(370, false, 'full_deduction'), 30);
    assert.equal(lookupStatutoryBreakMinutes(545, false, 'minute_exact'), 35);
    assert.equal(lookupStatutoryBreakMinutes(545, false, 'full_deduction'), 45);
    assert.equal(lookupStatutoryBreakMinutes(280, true, 'minute_exact'), 10);
    assert.equal(lookupStatutoryBreakMinutes(280, true, 'full_deduction'), 30);
    assert.equal(lookupStatutoryBreakMinutes(375, true, 'minute_exact'), 45);
    assert.equal(lookupStatutoryBreakMinutes(375, true, 'full_deduction'), 60);
  });

  it('completes start->end and end->start cleanly and guards midnight & split-shift edges', () => {
    const adult8h = completeShiftPair({
      editedField: 'start',
      value: '08:00',
      targetNetMinutes: 480,
      isMinor: false,
      breakMode: 'minute_exact',
      hasAdditionalBlocks: false,
    });
    assert.deepEqual(adult8h, { start: '08:00', end: '16:30', outOfBounds: false });

    const adult9h = completeShiftPair({
      editedField: 'start',
      value: '08:00',
      targetNetMinutes: 540,
      isMinor: false,
      breakMode: 'minute_exact',
      hasAdditionalBlocks: false,
    });
    assert.deepEqual(adult9h, { start: '08:00', end: '17:45', outOfBounds: false });

    const minor6hFromEnd = completeShiftPair({
      editedField: 'end',
      value: '15:00',
      targetNetMinutes: 360,
      isMinor: true,
      breakMode: 'full_deduction',
      hasAdditionalBlocks: false,
    });
    assert.deepEqual(minor6hFromEnd, { start: '08:00', end: '15:00', outOfBounds: false });

    // Midnight overflow
    const overflowEnd = completeShiftPair({
      editedField: 'start',
      value: '18:00',
      targetNetMinutes: 480,
      isMinor: false,
      breakMode: 'minute_exact',
      hasAdditionalBlocks: false,
    });
    assert.equal(overflowEnd?.outOfBounds, true);

    const overflowStart = completeShiftPair({
      editedField: 'end',
      value: '05:00',
      targetNetMinutes: 480,
      isMinor: false,
      breakMode: 'minute_exact',
      hasAdditionalBlocks: false,
    });
    assert.equal(overflowStart?.outOfBounds, true);

    // Split shift or zero target day returns null
    assert.equal(
      completeShiftPair({
        editedField: 'start',
        value: '08:00',
        targetNetMinutes: 480,
        isMinor: false,
        breakMode: 'minute_exact',
        hasAdditionalBlocks: true,
      }),
      null
    );
    assert.equal(
      completeShiftPair({
        editedField: 'start',
        value: '08:00',
        targetNetMinutes: 0,
        isMinor: false,
        breakMode: 'minute_exact',
        hasAdditionalBlocks: false,
      }),
      null
    );
  });
});
