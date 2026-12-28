import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  type CalendarSelectionDayInfo,
  countWeekdaysInclusive,
  evaluateOccupiedSelection,
  formatGermanDate,
  formatSickLeaveWorkdaysPreview,
  getEffectiveDateRange,
  nextDateRangeSelection,
  normalizeDateRange,
  type OccupiedSelectionEvaluation,
  resolveAbsenceDialogTitleText,
  resolveQuotaScopeMode,
  resolveSickDialogTitle,
  shouldConfirmSickLeaveEntry,
  shouldRequireQuotaPeriodDates,
  shouldShowKarenzHint,
} from '../../assets/absence-requests/requests-ui.ts';

describe('requests-ui pure logic', () => {
  describe('formatGermanDate', () => {
    it('formats ISO YYYY-MM-DD dates into DD.MM.YYYY and keeps non-ISO strings unchanged', () => {
      assert.equal(formatGermanDate('2026-03-15'), '15.03.2026');
      assert.equal(formatGermanDate('2026-12-31'), '31.12.2026');
      assert.equal(formatGermanDate('2027-01-01'), '01.01.2027');
      assert.equal(formatGermanDate('invalid'), 'invalid');
      assert.equal(formatGermanDate(''), '');
    });
  });

  describe('countWeekdaysInclusive', () => {
    it('counts Monday through Friday inclusively across single days, weekends, year boundaries, and DST transitions', () => {
      // 2026-03-16 is Monday; 2026-03-21 is Saturday; 2026-03-22 is Sunday
      assert.equal(countWeekdaysInclusive('2026-03-16', '2026-03-16'), 1);
      assert.equal(countWeekdaysInclusive('2026-03-21', '2026-03-21'), 0);
      assert.equal(countWeekdaysInclusive('2026-03-22', '2026-03-22'), 0);
      assert.equal(countWeekdaysInclusive('2026-03-20', '2026-03-23'), 2); // Fri -> Mon
      assert.equal(countWeekdaysInclusive('2026-03-16', '2026-03-22'), 5); // Mon -> Sun

      // Year boundary: 2026-12-30 (Wed), 12-31 (Thu), 2027-01-01 (Fri), 01-02 (Sat), 01-03 (Sun), 01-04 (Mon)
      assert.equal(countWeekdaysInclusive('2026-12-30', '2027-01-04'), 4);

      // Europe/Berlin DST spring forward (2026-03-29) and fall back (2026-10-25)
      assert.equal(countWeekdaysInclusive('2026-03-27', '2026-03-30'), 2);
      assert.equal(countWeekdaysInclusive('2026-10-23', '2026-10-26'), 2);
    });

    it('returns 0 fail-safe for reversed, empty, or invalid dates', () => {
      assert.equal(countWeekdaysInclusive('2026-05-10', '2026-05-01'), 0);
      assert.equal(countWeekdaysInclusive('', '2026-05-01'), 0);
      assert.equal(countWeekdaysInclusive('2026-05-01', ''), 0);
      assert.equal(countWeekdaysInclusive('not-a-date', '2026-05-01'), 0);
      assert.equal(countWeekdaysInclusive('2026-05-01', '2026-99-99'), 0);
    });
  });

  describe('12-month calendar range selection and normalization', () => {
    it('follows 1st click single day, 2nd click range, 3rd click restart cycle', () => {
      const first = nextDateRangeSelection(null, null, '2026-06-10');
      assert.deepEqual(first, { rangeStart: '2026-06-10', rangeEnd: '2026-06-10' });

      const forwardSecond = nextDateRangeSelection(first.rangeStart, first.rangeEnd, '2026-06-15');
      assert.deepEqual(forwardSecond, { rangeStart: '2026-06-10', rangeEnd: '2026-06-15' });

      const thirdReset = nextDateRangeSelection(forwardSecond.rangeStart, forwardSecond.rangeEnd, '2026-07-01');
      assert.deepEqual(thirdReset, { rangeStart: '2026-07-01', rangeEnd: '2026-07-01' });

      // Backward second click across year boundary
      const backwardSecond = nextDateRangeSelection('2027-01-05', '2027-01-05', '2026-12-28');
      assert.deepEqual(backwardSecond, { rangeStart: '2027-01-05', rangeEnd: '2026-12-28' });

      // Clicking the same day twice keeps single-day range
      assert.deepEqual(nextDateRangeSelection('2026-06-10', '2026-06-10', '2026-06-10'), {
        rangeStart: '2026-06-10',
        rangeEnd: '2026-06-10',
      });
    });

    it('normalizes forward and backward ranges and handles null selections', () => {
      assert.equal(normalizeDateRange(null, null), null);
      assert.equal(normalizeDateRange('2026-06-10', null), null);
      assert.deepEqual(normalizeDateRange('2026-06-10', '2026-06-15'), ['2026-06-10', '2026-06-15']);
      assert.deepEqual(normalizeDateRange('2027-01-05', '2026-12-28'), ['2026-12-28', '2027-01-05']);
    });

    it('resolves effective date range from active selection, defaultDate, or todayIso fallback', () => {
      assert.deepEqual(getEffectiveDateRange('2026-08-14', '2026-08-10', '2026-01-01', '2026-03-01'), [
        '2026-08-10',
        '2026-08-14',
      ]);
      assert.deepEqual(getEffectiveDateRange(null, null, '2026-04-01', '2026-03-01'), ['2026-04-01', '2026-04-01']);
      assert.deepEqual(getEffectiveDateRange(null, null, '', '2026-03-01'), ['2026-03-01', '2026-03-01']);
    });
  });

  describe('dialog title and Karenz hint helpers', () => {
    it('resolves built-in, fallback, custom option, and default absence dialog titles', () => {
      assert.equal(resolveAbsenceDialogTitleText('urlaub'), 'Urlaub beantragen');
      assert.equal(resolveAbsenceDialogTitleText('azv'), 'AZV beantragen');
      assert.equal(resolveAbsenceDialogTitleText('regenerationstag'), 'Regenerationstag (RT) beantragen');
      assert.equal(resolveAbsenceDialogTitleText('bildungsurlaub'), 'Bildungsurlaub (BU) beantragen');
      assert.equal(resolveAbsenceDialogTitleText('overtime_reduction_day'), 'Mehrzeitabbau beantragen');
      assert.equal(
        resolveAbsenceDialogTitleText('overtime_reduction_hourly'),
        'Mehrzeitabbau (Stundenweise) beantragen'
      );

      assert.equal(resolveAbsenceDialogTitleText('custom_fb', '  Fortbildung  '), 'Fortbildung beantragen');
      assert.equal(resolveAbsenceDialogTitleText('custom_fb', '   ', '  Sonderurlaub '), 'Sonderurlaub beantragen');
      assert.equal(resolveAbsenceDialogTitleText('unknown_code', '', ''), 'Abwesenheit beantragen');
    });

    it('resolves sick dialog titles and enables Karenz hint strictly for sick_karenz', () => {
      assert.equal(resolveSickDialogTitle('sick_certificate'), 'Krank (Attest) melden - KA');
      assert.equal(resolveSickDialogTitle('sick_child'), 'Krank (Kind) melden - KK');
      assert.equal(resolveSickDialogTitle('sick_karenz'), 'Krank (Karenz) melden - KO');
      assert.equal(resolveSickDialogTitle('unknown'), 'Krankmeldung einreichen');

      assert.equal(shouldShowKarenzHint('sick_karenz'), true);
      assert.equal(shouldShowKarenzHint('sick_certificate'), false);
      assert.equal(shouldShowKarenzHint('sick_child'), false);
      assert.equal(shouldShowKarenzHint(''), false);
    });
  });

  describe('evaluateOccupiedSelection', () => {
    it('allows absence actions when no selected day is occupied', () => {
      const days: CalendarSelectionDayInfo[] = [
        { iso: '2026-05-04', dateGerman: '04.05.2026', hasOccupiedAbsence: false },
        { iso: '2026-05-05', hasOccupiedAbsence: false },
      ];
      const evaluation: OccupiedSelectionEvaluation = evaluateOccupiedSelection(days);
      assert.deepEqual(evaluation, {
        hasOccupiedDay: false,
        firstOccupiedDescription: null,
        disableAbsenceActions: false,
      });
    });

    it('disables absence actions and captures the first occupied day description with fallbacks', () => {
      const days: CalendarSelectionDayInfo[] = [
        { iso: '2026-05-04', hasOccupiedAbsence: false },
        { iso: '2026-05-05', dateGerman: '05.05.2026', hasOccupiedAbsence: true, occupiedAbsenceLabel: 'Urlaub' },
        { iso: '2026-05-06', dateGerman: '06.05.2026', hasOccupiedAbsence: true, occupiedAbsenceLabel: 'AZV' },
      ];
      assert.deepEqual(evaluateOccupiedSelection(days), {
        hasOccupiedDay: true,
        firstOccupiedDescription: 'Urlaub am 05.05.2026',
        disableAbsenceActions: true,
      });

      const fallbackDay: CalendarSelectionDayInfo[] = [{ iso: '2026-05-07', hasOccupiedAbsence: true }];
      assert.deepEqual(evaluateOccupiedSelection(fallbackDay), {
        hasOccupiedDay: true,
        firstOccupiedDescription: 'Eintrag am 07.05.2026',
        disableAbsenceActions: true,
      });

      const ownLabelFallback: CalendarSelectionDayInfo[] = [
        { iso: '2026-05-08', hasOccupiedAbsence: true, ownLabel: 'Offener Antrag' },
      ];
      assert.deepEqual(evaluateOccupiedSelection(ownLabelFallback), {
        hasOccupiedDay: true,
        firstOccupiedDescription: 'Offener Antrag am 08.05.2026',
        disableAbsenceActions: true,
      });
    });
  });

  describe('quota rule scope toggle helpers', () => {
    it('classifies empty dates as default year-round rule and populated dates as period rule', () => {
      assert.equal(resolveQuotaScopeMode('', ''), 'default');
      assert.equal(resolveQuotaScopeMode('   ', ''), 'default');
      assert.equal(resolveQuotaScopeMode('2026-07-01', '2026-08-15'), 'period');
      assert.equal(resolveQuotaScopeMode('2026-07-01', ''), 'period');
      assert.equal(shouldRequireQuotaPeriodDates('default'), false);
      assert.equal(shouldRequireQuotaPeriodDates('period'), true);
    });
  });

  describe('management sick-leave wizard helpers', () => {
    it('requires confirmation for multi-day or retroactive entries, but not for single current/future days', () => {
      // Single day today -> direct submit
      assert.equal(shouldConfirmSickLeaveEntry('2026-06-15', '2026-06-15', '2026-06-15'), false);
      // Single day in future -> direct submit
      assert.equal(shouldConfirmSickLeaveEntry('2026-06-16', '2026-06-16', '2026-06-15'), false);
      // Multi-day -> confirm
      assert.equal(shouldConfirmSickLeaveEntry('2026-06-15', '2026-06-17', '2026-06-15'), true);
      // Retroactive single day -> confirm
      assert.equal(shouldConfirmSickLeaveEntry('2026-06-12', '2026-06-12', '2026-06-15'), true);
      // Invalid or reversed -> false
      assert.equal(shouldConfirmSickLeaveEntry('2026-06-18', '2026-06-15', '2026-06-15'), false);
      assert.equal(shouldConfirmSickLeaveEntry('', '2026-06-15', '2026-06-15'), false);
    });

    it('formats live workday preview for single-day, multi-day, and invalid/weekend selections', () => {
      assert.equal(
        formatSickLeaveWorkdaysPreview('2026-06-15', '2026-06-15'),
        'Umfang: 15.06.2026 (1 Werktag, Mo-Fr ohne Feiertage)'
      );
      assert.equal(
        formatSickLeaveWorkdaysPreview('2026-06-15', '2026-06-19'),
        'Umfang: 15.06.2026 - 19.06.2026 (5 Werktage, Mo-Fr ohne Feiertage)'
      );
      assert.equal(
        formatSickLeaveWorkdaysPreview('2026-06-20', '2026-06-21'),
        'Bitte gueltigen Zeitraum mit mindestens einem Werktag (Mo-Fr) waehlen.'
      );
    });
  });
});
