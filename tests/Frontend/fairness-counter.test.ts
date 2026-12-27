import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { computeEmployeeFairnessCounts } from '../../assets/schedule/fairness-counter.ts';

describe('fairness-counter pure engine', () => {
  it('adds live edited-week F/S shifts to historical baseline without double-counting', () => {
    const result = computeEmployeeFairnessCounts({
      baseEarly: 2,
      baseLate: 1,
      weekDayBlocks: [
        [{ start: 375, end: 870 }], // Early (06:15-14:30)
        [{ start: 480, end: 960 }], // Core only (08:00-16:00)
        [{ start: 540, end: 1050 }], // Late (09:00-17:30)
        [
          { start: 375, end: 420 },
          { start: 420, end: 480 },
        ], // Contiguous split covering Early
        [],
      ],
      earlyWindow: { start: 375, end: 450 },
      lateWindow: { start: 990, end: 1050 },
      windowLabel: 'KW 21-24 (4 KW, inkl. Entwurf)',
    });

    assert.equal(result.weekEarly, 2);
    assert.equal(result.weekLate, 1);
    assert.equal(result.totalEarly, 4);
    assert.equal(result.totalLate, 2);
    assert.equal(result.label, 'F: 4 / S: 2');
    assert.equal(result.ariaLabel, 'Fairness (KW 21-24 (4 KW, inkl. Entwurf)): 4 Fruehdienste, 2 Spaetdienste');
  });

  it('handles zero baseline and empty week cleanly', () => {
    const result = computeEmployeeFairnessCounts({
      baseEarly: 0,
      baseLate: 0,
      weekDayBlocks: [[], [], [], [], []],
      earlyWindow: { start: 375, end: 450 },
      lateWindow: { start: 990, end: 1050 },
      windowLabel: '',
    });

    assert.equal(result.totalEarly, 0);
    assert.equal(result.totalLate, 0);
    assert.equal(result.label, 'F: 0 / S: 0');
    assert.equal(result.ariaLabel, 'Fairness: 0 Fruehdienste, 0 Spaetdienste');
  });
});
