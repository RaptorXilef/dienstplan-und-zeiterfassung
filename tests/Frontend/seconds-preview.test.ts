import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { formatSecondsPreview } from '../../assets/ui/seconds-preview.ts';

describe('seconds-preview formatter', () => {
  it('formats exact minutes cleanly', () => {
    assert.equal(formatSecondsPreview(60), '1 Min.');
    assert.equal(formatSecondsPreview('900'), '15 Min.');
    assert.equal(formatSecondsPreview('3600'), '60 Min.');
  });

  it('formats sub-minute and mixed durations cleanly', () => {
    assert.equal(formatSecondsPreview(45), '45 Sek.');
    assert.equal(formatSecondsPreview('90'), '1 Min. 30 Sek.');
    assert.equal(formatSecondsPreview(125), '2 Min. 5 Sek.');
  });

  it('returns empty string for empty, zero, negative, or invalid input', () => {
    assert.equal(formatSecondsPreview(''), '');
    assert.equal(formatSecondsPreview('0'), '');
    assert.equal(formatSecondsPreview(-10), '');
    assert.equal(formatSecondsPreview('abc'), '');
  });
});
