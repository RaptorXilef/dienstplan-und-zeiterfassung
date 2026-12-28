import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  filterVisibleOpenKeys,
  formatReleaseYearLeaveMessage,
  formatSelectOpenWeeksLabel,
  shouldGuardReleaseYearChange,
} from '../../assets/schedule/release-calendar.ts';

describe('release-calendar pure logic', () => {
  it('formats select-open button labels for 0, 1, and multiple visible open weeks', () => {
    assert.equal(formatSelectOpenWeeksLabel(0), 'Keine offenen in dieser Ansicht');
    assert.equal(formatSelectOpenWeeksLabel(1), '1 sichtbare offene auswaehlen');
    assert.equal(formatSelectOpenWeeksLabel(4), 'Alle 4 sichtbaren offenen auswaehlen');
  });

  it('filters only visible week keys', () => {
    assert.deepEqual(
      filterVisibleOpenKeys([
        { key: '2026-W10', isHidden: false },
        { key: '2026-W11', isHidden: true },
        { key: '2026-W12', isHidden: false },
      ]),
      ['2026-W10', '2026-W12']
    );
  });

  it('guards year navigation strictly when at least one week is checked and formats singular/plural message', () => {
    assert.equal(shouldGuardReleaseYearChange(0), false);
    assert.equal(shouldGuardReleaseYearChange(1), true);
    assert.equal(shouldGuardReleaseYearChange(3), true);

    assert.equal(
      formatReleaseYearLeaveMessage(1),
      'Sie haben 1 Woche fuer die Sammel-Freigabe ausgewaehlt. Beim Jahreswechsel wird diese Auswahl verworfen.'
    );
    assert.equal(
      formatReleaseYearLeaveMessage(3),
      'Sie haben 3 Wochen fuer die Sammel-Freigabe ausgewaehlt. Beim Jahreswechsel wird diese Auswahl verworfen.'
    );
  });
});
