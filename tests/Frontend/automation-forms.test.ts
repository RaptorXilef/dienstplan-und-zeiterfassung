import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { resolveDayTemplateModeVisibility } from '../../assets/automation/day-templates-tab.ts';
import {
  buildFairnessLimitRuleFromDraft,
  resolveFairnessTargetVisibility,
  summarizeFairnessLimitGerman,
  validateFairnessLimitDraft,
} from '../../assets/automation/fairness-limits.ts';
import { resolveStaffingRuleAutofill, shouldShowAreaSelect } from '../../assets/automation/staffing-rule-form.ts';

describe('Phase 25B automation forms pure helpers', () => {
  it('autofills staffing rule name and times from selected shift type without overwriting custom user names', () => {
    const shiftType = { name: 'Fruehdienst', startTime: '06:15', endTime: '07:30' };

    // Empty name -> autofilled
    const first = resolveStaffingRuleAutofill(shiftType, '', false);
    assert.deepEqual(first, {
      name: 'Fruehdienst',
      nameAutofilled: true,
      startTime: '06:15',
      endTime: '07:30',
    });

    // Switching shift type while still autofilled -> updates name & times
    const second = resolveStaffingRuleAutofill(
      { name: 'Spaetdienst', startTime: '15:00', endTime: '17:30' },
      first.name,
      first.nameAutofilled
    );
    assert.equal(second.name, 'Spaetdienst');
    assert.equal(second.startTime, '15:00');
    assert.equal(second.endTime, '17:30');

    // User customized name -> times still autofill, custom name preserved!
    const custom = resolveStaffingRuleAutofill(shiftType, 'Eigener Regelname', false);
    assert.equal(custom.name, 'Eigener Regelname');
    assert.equal(custom.nameAutofilled, false);
    assert.equal(custom.startTime, '06:15');
    assert.equal(custom.endTime, '07:30');

    // Progressive Disclosure for area selector
    assert.equal(shouldShowAreaSelect('facility'), false);
    assert.equal(shouldShowAreaSelect('each_area'), false);
    assert.equal(shouldShowAreaSelect('area'), true);
  });

  it('enforces mutual exclusion, maxShould <= maxMust, and German summaries for unified fairness limits', () => {
    assert.deepEqual(resolveFairnessTargetVisibility('shift_type'), {
      showShiftType: true,
      showManualRange: false,
    });
    assert.deepEqual(resolveFairnessTargetVisibility('manual_range'), {
      showShiftType: false,
      showManualRange: true,
    });

    // maxShould > maxMust rejected
    assert.notEqual(
      validateFairnessLimitDraft({
        id: '',
        label: '',
        targetMode: 'shift_type',
        shiftTypeCode: 'spaetdienst',
        startTime: '',
        endTime: '',
        restrictWeekdays: false,
        weekdays: [],
        maxMustRaw: '1',
        maxShouldRaw: '2',
        periodValueRaw: '1',
        periodUnit: 'weeks',
      }),
      null
    );

    // Valid manual range with Saturday & Sunday
    const manualDraft = {
      id: '',
      label: 'Wochenende',
      targetMode: 'manual_range' as const,
      shiftTypeCode: '',
      startTime: '14:00',
      endTime: '17:30',
      restrictWeekdays: true,
      weekdays: [6, 7],
      maxMustRaw: '2',
      maxShouldRaw: '1',
      periodValueRaw: '4',
      periodUnit: 'weeks' as const,
    };
    assert.equal(validateFairnessLimitDraft(manualDraft), null);

    const rule = buildFairnessLimitRuleFromDraft(manualDraft, 'fl-1');
    assert.equal(rule.shift_type_code, null);
    assert.equal(rule.start_time, '14:00');
    assert.equal(rule.end_time, '17:30');
    assert.deepEqual(rule.weekdays, [6, 7]);
    assert.equal(
      summarizeFairnessLimitGerman(rule, {}),
      '14:00-17:30 Uhr (Sa, So): Soll 1x / Muss max. 2x pro 4 Wochen'
    );
  });

  it('applies Progressive Disclosure for Tagesvorlagen modes', () => {
    assert.deepEqual(resolveDayTemplateModeVisibility('start_only'), { showStart: true, showEnd: false });
    assert.deepEqual(resolveDayTemplateModeVisibility('end_only'), { showStart: false, showEnd: true });
    assert.deepEqual(resolveDayTemplateModeVisibility('fixed_range'), { showStart: true, showEnd: true });
  });
});
