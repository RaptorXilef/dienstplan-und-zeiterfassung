import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  resolveKioskPinInputMode,
  shouldDisableNewPinFields,
  shouldFocusKioskPinInput,
} from '../../assets/identity/kiosk-login.ts';
import { isBulkEesFilterKey, matchesBulkEesFilter } from '../../assets/reporting/bulk-timesheet-filter.ts';
import { resolveUnsavedDialogCopy, shouldInterceptSignatureSubmit } from '../../assets/reporting/timesheet-remarks.ts';
import { shouldDisableMyEventTimeInputs } from '../../assets/schedule/my-events-form.ts';
import { filterVisibleOpenKeys, formatSelectOpenWeeksLabel } from '../../assets/schedule/release-calendar.ts';
import { resolveCoveragePartnerState, shouldEnablePartnerWorkDate } from '../../assets/schedule/shift-change-form.ts';

describe('Phase 26C pure frontend helpers', () => {
  describe('bulk-timesheet-filter', () => {
    it('validates allowed EES filter keys fail-closed', () => {
      assert.equal(isBulkEesFilterKey('all'), true);
      assert.equal(isBulkEesFilterKey('unsigned'), true);
      assert.equal(isBulkEesFilterKey('changed_after_signature'), true);
      assert.equal(isBulkEesFilterKey('valid'), true);
      assert.equal(isBulkEesFilterKey('unknown'), false);
      assert.equal(isBulkEesFilterKey(''), false);
    });

    it('matches bulk sheet EES status strictly against active filter key', () => {
      assert.equal(matchesBulkEesFilter('valid', 'all'), true);
      assert.equal(matchesBulkEesFilter('none', 'all'), true);
      assert.equal(matchesBulkEesFilter('unsigned', 'unsigned'), true);
      assert.equal(matchesBulkEesFilter('valid', 'unsigned'), false);
      assert.equal(matchesBulkEesFilter('changed_after_signature', 'changed_after_signature'), true);
      assert.equal(matchesBulkEesFilter('valid', 'valid'), true);
      assert.equal(matchesBulkEesFilter('none', 'valid'), false);
    });
  });

  describe('kiosk-login touch keyboard and PIN setup helpers', () => {
    it('prevents virtual keyboard popup on coarse touch unless explicitly toggled, while keeping fine pointer typing', () => {
      assert.equal(resolveKioskPinInputMode(false, false), 'none');
      assert.equal(shouldFocusKioskPinInput(false, false), false);

      assert.equal(resolveKioskPinInputMode(false, true), 'numeric');
      assert.equal(shouldFocusKioskPinInput(false, true), true);

      assert.equal(resolveKioskPinInputMode(true, false), 'numeric');
      assert.equal(shouldFocusKioskPinInput(true, false), true);
    });

    it('hides and disables new PIN fields when use_existing_pin is checked', () => {
      assert.equal(shouldDisableNewPinFields(true), true);
      assert.equal(shouldDisableNewPinFields(false), false);
    });
  });

  describe('timesheet-remarks EES unsaved guard helpers', () => {
    it('intercepts signature pad submit only when remarks are dirty and immediate navigation is not allowed', () => {
      assert.equal(shouldInterceptSignatureSubmit(true, false), true);
      assert.equal(shouldInterceptSignatureSubmit(false, false), false);
      assert.equal(shouldInterceptSignatureSubmit(true, true), false);
    });

    it('returns explicit signature warning copy distinct from standard navigation copy', () => {
      const sigCopy = resolveUnsavedDialogCopy('signature');
      assert.match(sigCopy.message, /bereits gespeicherten Monatsstand/);
      assert.equal(sigCopy.saveLabel, 'Bemerkungen zuerst speichern');
      assert.equal(sigCopy.discardLabel, 'Ohne Bemerkungen unterschreiben');

      const navCopy = resolveUnsavedDialogCopy('navigation');
      assert.match(navCopy.message, /Verlassen der Seite/);
      assert.equal(navCopy.saveLabel, 'Speichern & Seite verlassen');
      assert.equal(navCopy.discardLabel, 'Ohne Speichern verlassen');
    });
  });

  describe('release-calendar visible-open-only helpers', () => {
    it('never falls back to hidden weeks when 0 open weeks are visible', () => {
      const hiddenOnly = [
        { key: '2026-W01', isHidden: true },
        { key: '2026-W02', isHidden: true },
      ];
      assert.deepEqual(filterVisibleOpenKeys(hiddenOnly), []);

      const mixed = [
        { key: '2026-W01', isHidden: true },
        { key: '2026-W02', isHidden: false },
        { key: '2026-W03', isHidden: false },
      ];
      assert.deepEqual(filterVisibleOpenKeys(mixed), ['2026-W02', '2026-W03']);
    });

    it('formats dynamic select-open button labels for 0, 1, and n visible weeks', () => {
      assert.equal(formatSelectOpenWeeksLabel(0), 'Keine offenen in dieser Ansicht');
      assert.equal(formatSelectOpenWeeksLabel(1), '1 sichtbare offene auswaehlen');
      assert.equal(formatSelectOpenWeeksLabel(5), 'Alle 5 sichtbaren offenen auswaehlen');
    });
  });

  describe('shift-change-form and my-events-form helpers', () => {
    it('hides partner for shift_adjustment, requires it for sick_coverage, and keeps it optional for shift_extension', () => {
      assert.deepEqual(resolveCoveragePartnerState('shift_adjustment'), { visible: false, required: false });
      assert.deepEqual(resolveCoveragePartnerState('sick_coverage'), { visible: true, required: true });
      assert.deepEqual(resolveCoveragePartnerState('shift_extension'), { visible: true, required: false });
    });

    it('toggles partner_work_date and my-events all-day inputs cleanly', () => {
      assert.equal(shouldEnablePartnerWorkDate(false), false);
      assert.equal(shouldEnablePartnerWorkDate(true), true);
      assert.equal(shouldDisableMyEventTimeInputs(true), true);
      assert.equal(shouldDisableMyEventTimeInputs(false), false);
    });
  });
});
