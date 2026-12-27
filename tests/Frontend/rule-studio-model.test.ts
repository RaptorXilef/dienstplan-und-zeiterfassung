import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  canAssignTemplateToStaff,
  type EmployeeCardMeta,
  filterEmployeeCards,
  formatRollingPeriodGerman,
  parseDragPayload,
  serializeDragPayload,
  summarizeRuleTemplateGerman,
  toggleStampTemplate,
  validateRollingPeriod,
} from '../../assets/automation/rule-studio-model.ts';

describe('rule-studio-model pure logic', () => {
  it('formats and validates flexible rolling periods in days, weeks, and months', () => {
    assert.equal(formatRollingPeriodGerman(1, 'days'), '1 Tag');
    assert.equal(formatRollingPeriodGerman(60, 'days'), '60 Tage');
    assert.equal(formatRollingPeriodGerman(1, 'weeks'), '1 Woche');
    assert.equal(formatRollingPeriodGerman(4, 'weeks'), '4 Wochen');
    assert.equal(formatRollingPeriodGerman(1, 'months'), '1 Monat');
    assert.equal(formatRollingPeriodGerman(2, 'months'), '2 Monate');

    assert.equal(validateRollingPeriod(60, 'days'), null);
    assert.equal(validateRollingPeriod(52, 'weeks'), null);
    assert.equal(validateRollingPeriod(12, 'months'), null);

    assert.notEqual(validateRollingPeriod(0, 'days'), null);
    assert.notEqual(validateRollingPeriod(366, 'days'), null);
    assert.notEqual(validateRollingPeriod(53, 'weeks'), null);
    assert.notEqual(validateRollingPeriod(13, 'months'), null);
    assert.notEqual(validateRollingPeriod(1.5, 'months'), null);
  });

  it('builds crisp plain-German template summaries', () => {
    const summary = summarizeRuleTemplateGerman(
      {
        priority: 'must',
        blockedWeekdays: [3],
        excludedShiftTypeIds: ['st-fd'],
        preferredShiftTypeIds: [],
        preferredWeekdays: [],
        earliestStartTime: '08:00',
        latestEndTime: '16:00',
        maxShiftTypeId: 'st-sd',
        maxShiftCount: 4,
        maxShiftPeriod: { value: 60, unit: 'days' },
        allowSecondaryAreas: false,
      },
      { 'st-fd': 'Fruehdienst', 'st-sd': 'Spaetdienst' }
    );

    assert.match(summary, /Kein Fruehdienst/);
    assert.match(summary, /Hoechstens 4x Spaetdienst in 60 Tage/);
    assert.match(summary, /Mittwoch frei \(nicht einplanen\)/);
    assert.match(summary, /Arbeitszeit 08:00-16:00 Uhr/);
    assert.match(summary, /Keine Ausleihe in Zweitbereiche/);

    const weekendSummary = summarizeRuleTemplateGerman(
      {
        priority: 'must',
        blockedWeekdays: [6, 7],
        excludedShiftTypeIds: [],
        preferredShiftTypeIds: [],
        preferredWeekdays: [],
        earliestStartTime: null,
        latestEndTime: null,
        maxShiftTypeId: null,
        maxShiftCount: null,
        maxShiftPeriod: null,
        allowSecondaryAreas: null,
      },
      {}
    );
    assert.match(weekendSummary, /Sa, So nicht einplanen/);
  });

  it('filters employee cards by search query, area, priority, and custom-only flag', () => {
    const cards: EmployeeCardMeta[] = [
      {
        staffId: 's1',
        name: 'Anna Beispiel',
        areaId: 'a1',
        areaName: 'Krippe',
        hasCustomRules: true,
        assignedTemplateIds: ['tpl-1'],
        assignedPriorities: ['must'],
        summaryText: 'Kein Fruehdienst',
      },
      {
        staffId: 's2',
        name: 'Berta Muster',
        areaId: 'a2',
        areaName: 'Hort',
        hasCustomRules: false,
        assignedTemplateIds: [],
        assignedPriorities: [],
        summaryText: '',
      },
      {
        staffId: 's3',
        name: 'Clara Wunsch',
        areaId: 'a1',
        areaName: 'Krippe',
        hasCustomRules: true,
        assignedTemplateIds: ['tpl-2'],
        assignedPriorities: ['should'],
        summaryText: 'Freitag moeglichst frei',
      },
    ];

    assert.deepEqual(filterEmployeeCards(cards, { query: '', areaId: 'a1', priority: 'all', onlyCustom: false }), [
      's1',
      's3',
    ]);
    assert.deepEqual(filterEmployeeCards(cards, { query: '', areaId: '', priority: 'must', onlyCustom: false }), [
      's1',
    ]);
    assert.deepEqual(filterEmployeeCards(cards, { query: '', areaId: '', priority: 'all', onlyCustom: true }), [
      's1',
      's3',
    ]);
    assert.deepEqual(
      filterEmployeeCards(cards, { query: 'fruehdienst', areaId: '', priority: 'all', onlyCustom: false }),
      ['s1']
    );
  });

  it('guards against duplicate assignment and handles stamp & drag payload transitions', () => {
    assert.equal(canAssignTemplateToStaff(['tpl-1'], 'tpl-1'), false);
    assert.equal(canAssignTemplateToStaff(['tpl-1'], 'tpl-2'), true);
    assert.equal(canAssignTemplateToStaff([], '   '), false);

    assert.equal(toggleStampTemplate(null, 'tpl-1'), 'tpl-1');
    assert.equal(toggleStampTemplate('tpl-1', 'tpl-1'), null);
    assert.equal(toggleStampTemplate('tpl-1', 'tpl-2'), 'tpl-2');

    const assignRaw = serializeDragPayload({ type: 'assign', templateId: 'tpl-1' });
    assert.deepEqual(parseDragPayload(assignRaw), { type: 'assign', templateId: 'tpl-1' });

    const unassignRaw = serializeDragPayload({
      type: 'unassign',
      staffId: 'staff-1',
      templateId: 'tpl-1',
    });
    assert.deepEqual(parseDragPayload(unassignRaw), {
      type: 'unassign',
      staffId: 'staff-1',
      templateId: 'tpl-1',
    });

    assert.equal(parseDragPayload('not-json'), null);
    assert.equal(parseDragPayload('{"type":"unknown"}'), null);
  });
});
