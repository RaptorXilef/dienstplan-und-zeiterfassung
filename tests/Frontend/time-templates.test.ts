import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  applyTimeTemplate,
  formatTemplateTimeHint,
  type ShiftTimeTemplateDto,
  validateTimeTemplateDraft,
} from '../../assets/schedule/time-templates.ts';

describe('time-templates pure engine', () => {
  it('resolves start_only with statutory break and formats hint', () => {
    const tpl: ShiftTimeTemplateDto = {
      id: 'tpl-1',
      label: 'Fruehdienst',
      mode: 'start_only',
      startTime: '06:30',
      endTime: null,
      sortOrder: 0,
    };

    assert.equal(formatTemplateTimeHint(tpl), 'ab 06:30');

    const result = applyTimeTemplate({
      template: tpl,
      weekdayTargetNetMinutes: 480,
      avgDailyNetMinutes: 480,
      isMinor: false,
      breakMode: 'minute_exact',
    });

    assert.equal(result.ok, true);
    assert.equal(result.block1Start, '06:30');
    assert.equal(result.block1End, '15:00');
    assert.equal(result.usedFallbackAvgTarget, false);
  });

  it('resolves end_only backwards with youth break rules', () => {
    const tpl: ShiftTimeTemplateDto = {
      id: 'tpl-2',
      label: 'Spaetdienst',
      mode: 'end_only',
      startTime: null,
      endTime: '17:30',
      sortOrder: 1,
    };

    assert.equal(formatTemplateTimeHint(tpl), 'bis 17:30');

    const result = applyTimeTemplate({
      template: tpl,
      weekdayTargetNetMinutes: 360,
      avgDailyNetMinutes: 360,
      isMinor: true,
      breakMode: 'full_deduction',
    });

    // Minor with 6h (360m) net requires 60m JArbSchG break -> 420m gross -> 17:30 - 7h = 10:30
    assert.equal(result.ok, true);
    assert.equal(result.block1Start, '10:30');
    assert.equal(result.block1End, '17:30');

    // Minor with 5h (300m) net requires 30m JArbSchG break -> 330m gross -> 17:30 - 5h30m = 12:00
    const result5h = applyTimeTemplate({
      template: tpl,
      weekdayTargetNetMinutes: 300,
      avgDailyNetMinutes: 300,
      isMinor: true,
      breakMode: 'full_deduction',
    });
    assert.equal(result5h.ok, true);
    assert.equal(result5h.block1Start, '12:00');
    assert.equal(result5h.block1End, '17:30');
  });

  it('applies fixed_range verbatim even when target minutes are 0', () => {
    const tpl: ShiftTimeTemplateDto = {
      id: 'tpl-3',
      label: 'Kernzeit',
      mode: 'fixed_range',
      startTime: '08:00',
      endTime: '14:00',
      sortOrder: 2,
    };

    assert.equal(formatTemplateTimeHint(tpl), '08:00-14:00');

    const result = applyTimeTemplate({
      template: tpl,
      weekdayTargetNetMinutes: 0,
      avgDailyNetMinutes: 0,
      isMinor: false,
      breakMode: 'minute_exact',
    });

    assert.equal(result.ok, true);
    assert.equal(result.block1Start, '08:00');
    assert.equal(result.block1End, '14:00');
  });

  it('falls back to average daily minutes when weekday target is 0, and fails cleanly if both are 0', () => {
    const tpl: ShiftTimeTemplateDto = {
      id: 'tpl-4',
      label: 'Frueh',
      mode: 'start_only',
      startTime: '07:00',
      endTime: null,
      sortOrder: 0,
    };

    const withFallback = applyTimeTemplate({
      template: tpl,
      weekdayTargetNetMinutes: 0,
      avgDailyNetMinutes: 360,
      isMinor: false,
      breakMode: 'minute_exact',
    });
    assert.equal(withFallback.ok, true);
    assert.equal(withFallback.usedFallbackAvgTarget, true);
    assert.equal(withFallback.block1Start, '07:00');
    assert.equal(withFallback.block1End, '13:00');

    const missingTarget = applyTimeTemplate({
      template: tpl,
      weekdayTargetNetMinutes: 0,
      avgDailyNetMinutes: 0,
      isMinor: false,
      breakMode: 'minute_exact',
    });
    assert.equal(missingTarget.ok, false);
    assert.equal(missingTarget.reason, 'missing_target');
  });

  it('detects out-of-bounds templates and validates drafts', () => {
    const lateStart: ShiftTimeTemplateDto = {
      id: 'tpl-late',
      label: 'Zu spaet',
      mode: 'start_only',
      startTime: '20:00',
      endTime: null,
      sortOrder: 0,
    };

    const outOfBounds = applyTimeTemplate({
      template: lateStart,
      weekdayTargetNetMinutes: 480,
      avgDailyNetMinutes: 480,
      isMinor: false,
      breakMode: 'minute_exact',
    });
    assert.equal(outOfBounds.ok, false);
    assert.equal(outOfBounds.reason, 'out_of_bounds');

    assert.notEqual(
      validateTimeTemplateDraft({ label: '', mode: 'start_only', startTime: '07:00', endTime: '' }),
      null
    );
    assert.notEqual(
      validateTimeTemplateDraft({ label: 'Test', mode: 'fixed_range', startTime: '14:00', endTime: '12:00' }),
      null
    );
    assert.equal(
      validateTimeTemplateDraft({ label: 'Frueh', mode: 'start_only', startTime: '07:00', endTime: '' }),
      null
    );
  });
});
