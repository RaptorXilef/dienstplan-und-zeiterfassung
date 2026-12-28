import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  buildLiveWarningsModel,
  formatCoverageDetailText,
  shortenCoverageRuleName,
} from '../../assets/schedule/live-warnings.ts';
import type { DayRuleCoverageFindingDto, WeekScheduleDto } from '../../assets/schedule/types.ts';

function makeFinding(overrides: Partial<DayRuleCoverageFindingDto> = {}): DayRuleCoverageFindingDto {
  return {
    ruleId: 'r-1',
    ruleName: 'Fruehdienst (Mindestbesetzung)',
    areaId: null,
    areaName: null,
    scopeLabel: 'Gesamthaus',
    dayOfWeek: 1,
    windowStartFormatted: '06:15',
    windowEndFormatted: '07:30',
    timeRangeLabel: '06:15-07:30',
    minStaff: 1,
    idealStaff: null,
    maxStaff: null,
    minQualifiedAdults: 1,
    requireKeyHolder: true,
    minObservedStaff: 0,
    maxObservedStaff: 0,
    minObservedQualifiedAdults: 0,
    keyHolderCovered: false,
    status: 'violation',
    statusLabel: 'Unterbesetzt',
    issues: [
      {
        startFormatted: '06:15',
        endFormatted: '07:30',
        observedStaff: 0,
        observedQualifiedAdults: 0,
        keyHolderCovered: false,
        reason: '0 statt mind. 1, 0 statt mind. 1 qual. Fach-/Ergaenzungskraft, kein Schluesseltraeger',
        isHardViolation: true,
        summary: '06:15-07:30: 0 statt mind. 1',
      },
    ],
    ...overrides,
  };
}

function makeSchedule(findings: DayRuleCoverageFindingDto[], validationErrors: string[] = []): WeekScheduleDto {
  return {
    facilityId: 'fac-1',
    facilityName: 'Kita Test',
    planningYear: 2026,
    year: 2026,
    weekNumber: 1,
    weeksInYear: 53,
    weekRangeLabel: '29.12.2025 - 04.01.2026',
    workspaceLoaded: true,
    isDirty: false,
    detailLevel: 1,
    maxDetailLevel: 6,
    selectedAreaId: null,
    canEditAny: true,
    canEditFacilityNotices: true,
    canEditOvertimeCorrections: true,
    hasSensitiveAccess: true,
    facilityDayNotices: {},
    keywordColorGroups: [],
    rows: [
      {
        staffId: 's-1',
        displayName: 'Anna Muster',
        shortName: 'AM',
        areaId: null,
        areaName: null,
        isMinor: false,
        isActive: true,
        isWholeWeekInactive: false,
        isOwnRow: false,
        canEdit: true,
        contractWeeklyWorkDays: 5,
        contractWeeklyHours: 40,
        weeklyWorkDaysOverride: null,
        extraRowVisible: false,
        days: {},
        effectiveWorkdays: 5,
        weeklyBreakMinutes: 0,
        weeklyTargetMinutes: 2400,
        weeklyTargetFormatted: '40:00',
        weeklyActualMinutes: 0,
        weeklyActualFormatted: '00:00',
        weeklyDeltaMinutes: -2400,
        weeklyDeltaFormatted: '-40:00',
        remainingPlannableMinutes: 2400,
        remainingPlannableLabel: 'Noch 40:00 h',
        remainingPlannableStatus: 'under',
        overtimeBalanceMinutes: 0,
        overtimeBalanceFormatted: '00:00',
        remainingLeaveDays: 30,
        additionalLeaveDays: 0,
        remainingAzvDays: 0,
        remainingRegenerationDays: 0,
        annualCounters: null,
        validationErrors: validationErrors.map((message) => ({
          code: 'REST',
          message,
          dayOfWeek: 1,
          blockNumber: null,
        })),
      },
    ],
    coverageReport: {
      weekNumber: 1,
      hasActiveRules: true,
      overallStatus: findings.some((f) => f.status === 'violation') ? 'violation' : 'optimal',
      overallStatusLabel: 'Pruefen',
      violationCount: findings.filter((f) => f.status === 'violation').length,
      belowIdealCount: 0,
      optimalCount: 0,
      holidaySkippedCount: 0,
      dayStatuses: {},
      findings,
    },
  };
}

describe('live-warnings formatter', () => {
  it('groups violations by day, strips noisy suffixes, and deduplicates scope & time window', () => {
    const model = buildLiveWarningsModel(
      makeSchedule(
        [
          makeFinding(),
          makeFinding({
            ruleId: 'r-2',
            ruleName: 'Kernzeit',
            areaId: 'a-1',
            areaName: 'Gruppe 1',
            scopeLabel: 'Gruppe 1',
            windowStartFormatted: '08:00',
            windowEndFormatted: '14:00',
            timeRangeLabel: '08:00-14:00',
            minStaff: 2,
            minQualifiedAdults: 1,
            requireKeyHolder: false,
            minObservedStaff: 1,
            minObservedQualifiedAdults: 1,
            keyHolderCovered: true,
            issues: [
              {
                startFormatted: '08:00',
                endFormatted: '14:00',
                observedStaff: 1,
                observedQualifiedAdults: 1,
                keyHolderCovered: true,
                reason: '1 statt mind. 2',
                isHardViolation: true,
                summary: '08:00-14:00: 1 statt mind. 2',
              },
            ],
          }),
          makeFinding({
            ruleId: 'r-3',
            ruleName: 'Spaetdienst',
            dayOfWeek: 2,
            windowStartFormatted: '15:00',
            windowEndFormatted: '17:00',
            timeRangeLabel: '15:00-17:00',
            minStaff: 2,
            minQualifiedAdults: 0,
            requireKeyHolder: false,
            minObservedStaff: 0,
            minObservedQualifiedAdults: 0,
            keyHolderCovered: true,
            issues: [
              {
                startFormatted: '15:00',
                endFormatted: '17:00',
                observedStaff: 0,
                observedQualifiedAdults: 0,
                keyHolderCovered: true,
                reason: '0 statt mind. 2',
                isHardViolation: true,
                summary: '15:00-17:00: 0 statt mind. 2',
              },
            ],
          }),
        ],
        ['Vorwoche So -> Mo: Ruhezeit unter 11 Stunden.']
      )
    );

    assert.equal(model.totalCount, 4);
    assert.equal(model.dayGroups.length, 2);
    assert.equal(model.dayGroups[0]?.dayLabel, 'Mo');
    assert.equal(model.dayGroups[0]?.items[0]?.shortLabel, 'Fruehdienst (0/1)');
    assert.equal(
      model.dayGroups[0]?.items[0]?.detailText,
      'Gesamthaus, 06:15-07:30: Es fehlen 1 Person, 1 qual. Fach-/Ergaenzungskraft und 1 Schluesseltraeger.'
    );
    assert.equal(model.dayGroups[0]?.items[0]?.plainSummary.split('06:15-07:30').length - 1, 1);
    assert.equal(model.dayGroups[0]?.items[0]?.plainSummary.split('Gesamthaus').length - 1, 1);

    assert.equal(model.dayGroups[0]?.items[1]?.shortLabel, 'Kernzeit - Gruppe 1 (1/2)');
    assert.equal(model.dayGroups[0]?.items[1]?.detailText, 'Gruppe 1, 08:00-14:00: Es fehlt 1 Person.');

    assert.equal(model.dayGroups[1]?.dayLabel, 'Di');
    assert.equal(model.dayGroups[1]?.items[0]?.shortLabel, 'Spaetdienst (0/2)');
    assert.equal(model.dayGroups[1]?.items[0]?.detailText, 'Gesamthaus, 15:00-17:00: Es fehlen 2 Personen.');

    assert.equal(model.employeeWarnings.length, 1);
    assert.equal(model.employeeWarnings[0]?.plainSummary, 'Anna Muster: Vorwoche So -> Mo: Ruhezeit unter 11 Stunden.');
  });

  it('shortens rule names without duplicating area names and formats key-holder-only details', () => {
    assert.equal(shortenCoverageRuleName('Kernzeit Gruppe 1 (Mindestbesetzung)', 'Gruppe 1'), 'Kernzeit Gruppe 1');
    assert.equal(shortenCoverageRuleName('Fruehdienst (Gesamthaus)', null), 'Fruehdienst');

    const keyOnly = makeFinding({
      minStaff: 1,
      minObservedStaff: 1,
      minQualifiedAdults: 0,
      minObservedQualifiedAdults: 1,
      requireKeyHolder: true,
      keyHolderCovered: false,
      issues: [
        {
          startFormatted: '06:15',
          endFormatted: '07:30',
          observedStaff: 1,
          observedQualifiedAdults: 1,
          keyHolderCovered: false,
          reason: 'kein Schluesseltraeger',
          isHardViolation: true,
          summary: '06:15-07:30: kein Schluesseltraeger',
        },
      ],
    });
    assert.equal(formatCoverageDetailText(keyOnly), 'Gesamthaus, 06:15-07:30: Es fehlt 1 Schluesseltraeger.');
  });
});
