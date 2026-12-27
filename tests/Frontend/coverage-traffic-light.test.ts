import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  type CoverageCellInput,
  type CoverageRuleConfig,
  type CoverageSlotConfigMap,
  checkRestPeriodSafe,
  DEFAULT_SCHEDULING_PROFILE_META,
  doesBlocksCoverWindow,
  evaluateCoverageRulesForDay,
  evaluateCoverageSlotsForDay,
  evaluateEligibleStaffForRule,
  evaluateEligibleStaffForSlot,
  isFacilityFreeDayNotice,
  parseCoverageRuleConfigs,
  parseCoverageSlotConfigs,
  parseSchedulingProfileMeta,
  selectVisibleDayBadges,
} from '../../assets/schedule/coverage-traffic-light.ts';

function buildTestSlotConfigs(): CoverageSlotConfigMap {
  return {
    early: {
      key: 'early',
      shortLabel: 'F',
      label: 'Frueh',
      startMinutes: 375, // 06:15
      endMinutes: 450, // 07:30
      byDay: {
        '1': { minStaff: 1, idealStaff: 2, minQualifiedAdults: 1, requireKeyHolder: true, hasRule: true },
        '6': { minStaff: 0, idealStaff: 0, minQualifiedAdults: 0, requireKeyHolder: false, hasRule: false },
      },
    },
    core: {
      key: 'core',
      shortLabel: 'K',
      label: 'Kern',
      startMinutes: 570, // 09:30
      endMinutes: 870, // 14:30
      byDay: {
        '1': { minStaff: 2, idealStaff: 3, minQualifiedAdults: 1, requireKeyHolder: false, hasRule: true },
        '6': { minStaff: 0, idealStaff: 0, minQualifiedAdults: 0, requireKeyHolder: false, hasRule: false },
      },
    },
    late: {
      key: 'late',
      shortLabel: 'S',
      label: 'Spaet',
      startMinutes: 990, // 16:30
      endMinutes: 1050, // 17:30
      byDay: {
        '1': { minStaff: 1, idealStaff: 1, minQualifiedAdults: 0, requireKeyHolder: false, hasRule: true },
        '6': { minStaff: 0, idealStaff: 0, minQualifiedAdults: 0, requireKeyHolder: false, hasRule: false },
      },
    },
  };
}

function makeCellInput(overrides: Partial<CoverageCellInput> = {}): CoverageCellInput {
  return {
    staffId: 'staff-1',
    day: 1,
    isLocked: false,
    canEdit: true,
    isMinor: false,
    isWholeWeekInactive: false,
    isFlextimeDay: false,
    hasAbsenceNote: false,
    isQualifiedAdult: true,
    isKeyHolder: true,
    blocks: [],
    schedulingProfile: { ...DEFAULT_SCHEDULING_PROFILE_META },
    remainingMinutes: 480,
    prevWeekLastEndMinutes: null,
    prevWeekLastDayOfWeek: null,
    adjacentPrevEndMinutes: null,
    adjacentNextStartMinutes: null,
    currentEarlyCountInWeek: 0,
    currentLateCountInWeek: 0,
    ...overrides,
  };
}

describe('coverage-traffic-light pure engine', () => {
  it('merges contiguous split shifts when checking window coverage', () => {
    assert.equal(
      doesBlocksCoverWindow(
        [
          { start: 375, end: 420 },
          { start: 420, end: 465 },
        ],
        375,
        450
      ),
      true
    );
    assert.equal(
      doesBlocksCoverWindow(
        [
          { start: 375, end: 410 },
          { start: 420, end: 465 },
        ],
        375,
        450
      ),
      false
    );
  });

  it('detects facility free day notices case- and umlaut-insensitively', () => {
    assert.equal(isFacilityFreeDayNotice('Feiertag', ['feiertag', 'frei']), true);
    assert.equal(isFacilityFreeDayNotice('Schulferien | Frei', ['feiertag', 'frei']), true);
    assert.equal(isFacilityFreeDayNotice('Wandertag', ['feiertag', 'frei']), false);
  });

  it('evaluates under, tight, ok, holiday, and inactive states including qualified & keyholder gaps', () => {
    const configs = buildTestSlotConfigs();

    // 1 non-keyholder covering early -> under due to missing keyholder
    // 3 staff covering core (1 qualified) -> ok (> min 2 and >= ideal 3)
    // 1 staff covering late (min 1, ideal 1) -> tight (exact boundary, no buffer)
    const rows: CoverageCellInput[] = [
      makeCellInput({
        staffId: 's1',
        isKeyHolder: false,
        isQualifiedAdult: true,
        blocks: [{ start: 375, end: 870 }],
      }),
      makeCellInput({
        staffId: 's2',
        isKeyHolder: false,
        isQualifiedAdult: false,
        blocks: [{ start: 540, end: 900 }],
      }),
      makeCellInput({
        staffId: 's3',
        isKeyHolder: false,
        isQualifiedAdult: false,
        blocks: [{ start: 570, end: 1050 }],
      }),
    ];

    const evals = evaluateCoverageSlotsForDay(1, configs, rows, false);
    assert.equal(evals.length, 3);
    assert.equal(evals[0]?.state, 'under');
    assert.equal(evals[0]?.missingKeyHolder, true);
    assert.equal(evals[0]?.badgeText, 'F 1/1');

    assert.equal(evals[1]?.state, 'ok');
    assert.equal(evals[1]?.observed, 3);
    assert.equal(evals[1]?.badgeText, 'K 3/2');

    assert.equal(evals[2]?.state, 'tight');
    assert.equal(evals[2]?.observed, 1);
    assert.equal(evals[2]?.badgeText, 'S 1/1');

    // Holiday overrides active rules
    const holidayEvals = evaluateCoverageSlotsForDay(1, configs, rows, true);
    assert.equal(holidayEvals[0]?.state, 'holiday');
    assert.equal(holidayEvals[0]?.badgeText, 'F -');

    // Unconfigured Saturday yields inactive
    const saturdayEvals = evaluateCoverageSlotsForDay(6, configs, [], false);
    assert.equal(saturdayEvals[0]?.state, 'inactive');
  });

  it('enforces 11h adult and 12h minor rest periods including cross-week Monday boundary', () => {
    // Sunday 20:00 (1200) -> Monday 06:15 (375): gap = 1 day -> 1440 - 1200 + 375 = 615 min (< 660)
    assert.equal(checkRestPeriodSafe(1200, 1, 375, false), false);
    // Friday 17:30 (1050) -> Monday 06:15 (375): gap = 3 days -> plenty
    assert.equal(checkRestPeriodSafe(1050, 3, 375, false), true);
    // Minor: 18:30 (1110) -> 06:15 (375): 1440 - 1110 + 375 = 705 min -> safe for adult (>= 660), unsafe for minor (< 720)
    assert.equal(checkRestPeriodSafe(1110, 1, 375, false), true);
    assert.equal(checkRestPeriodSafe(1110, 1, 375, true), false);
  });

  it('filters eligible staff for clicked coverage slot respecting locks, profile exclusions, and cross-week rest', () => {
    const configs = buildTestSlotConfigs();
    const rows: CoverageCellInput[] = [
      // Eligible with free hours
      makeCellInput({ staffId: 'ok-staff', remainingMinutes: 360 }),
      // Locked absence
      makeCellInput({ staffId: 'locked-staff', isLocked: true }),
      // Already covering early
      makeCellInput({ staffId: 'already-early', blocks: [{ start: 375, end: 870 }] }),
      // Profile blocks early on Mondays
      makeCellInput({
        staffId: 'no-early-mon',
        schedulingProfile: {
          ...DEFAULT_SCHEDULING_PROFILE_META,
          blockedEarlyWeekdays: [1],
        },
      }),
      // Cross-week Sunday late shift violating 11h rest before Monday 06:15
      makeCellInput({
        staffId: 'sunday-late',
        prevWeekLastEndMinutes: 1200,
        prevWeekLastDayOfWeek: 7,
      }),
      // Eligible but 0 remaining hours
      makeCellInput({ staffId: 'zero-remaining', remainingMinutes: 0 }),
    ];

    const eligibility = evaluateEligibleStaffForSlot(1, configs.early, rows);
    const byId = new Map(eligibility.map((e) => [e.staffId, e]));

    assert.equal(byId.get('ok-staff')?.eligible, true);
    assert.equal(byId.get('ok-staff')?.hasRemainingHours, true);
    assert.equal(byId.get('locked-staff')?.eligible, false);
    assert.equal(byId.get('already-early')?.eligible, false);
    assert.equal(byId.get('no-early-mon')?.eligible, false);
    assert.equal(byId.get('sunday-late')?.eligible, false);
    assert.equal(byId.get('zero-remaining')?.eligible, true);
    assert.equal(byId.get('zero-remaining')?.hasRemainingHours, false);
  });

  it('parses serialized coverage configs and scheduling profile JSON safely', () => {
    const configs = buildTestSlotConfigs();
    const parsed = parseCoverageSlotConfigs(JSON.stringify(configs));
    assert.notEqual(parsed, null);
    assert.equal(parsed?.early.startMinutes, 375);
    assert.equal(parseCoverageSlotConfigs('{invalid'), null);

    const profile = parseSchedulingProfileMeta(
      JSON.stringify({
        allowedWeekdays: [1, 2, 3],
        earliestStartMinutes: 450,
        latestEndMinutes: 990,
        allowSecondaryAreas: true,
        blockedEarlyWeekdays: [1],
        blockedLateWeekdays: [5],
        earlyMaxPerWeek: 2,
        lateMaxPerWeek: 1,
      })
    );
    assert.deepEqual(profile.allowedWeekdays, [1, 2, 3]);
    assert.equal(profile.earliestStartMinutes, 450);
    assert.equal(profile.allowSecondaryAreas, true);
    assert.equal(parseSchedulingProfileMeta(undefined).earlyMaxPerWeek, 5);
  });

  it('evaluates all configured rules with problem-oriented priority, max 3+N cap, auto-shift, and green OK checkmark', () => {
    const makeRule = (
      id: string,
      shortLabel: string,
      startMinutes: number,
      endMinutes: number,
      minStaff: number,
      idealStaff: number | null = null,
      areaId: string | null = null
    ): CoverageRuleConfig => ({
      id,
      name: `Regel ${shortLabel}`,
      shortLabel,
      areaId,
      areaName: areaId ? 'Krippe' : null,
      scopeLabel: areaId ? 'Krippe' : 'Gesamthaus',
      weekdays: [1],
      startMinutes,
      endMinutes,
      minStaff,
      idealStaff,
      maxStaff: null,
      minQualifiedAdults: 0,
      requireKeyHolder: false,
      slotKey: null,
    });

    // 5 open rules: 3 under (Red) + 2 tight (Amber)
    const rules: CoverageRuleConfig[] = [
      makeRule('r-tight-1', 'T1', 480, 540, 1, 2),
      makeRule('r-under-small', 'U1', 540, 600, 1, 2),
      makeRule('r-under-big', 'U2', 600, 720, 3, 4),
      makeRule('r-tight-2', 'T2', 720, 780, 1, 2),
      makeRule('r-under-mid', 'U3', 780, 840, 2, 3),
    ];

    const oneStaff: CoverageCellInput[] = [
      makeCellInput({
        staffId: 's1',
        blocks: [
          { start: 480, end: 540 },
          { start: 720, end: 780 },
        ],
      }),
    ];

    const evals = evaluateCoverageRulesForDay(1, rules, oneStaff, false);
    const projection = selectVisibleDayBadges(evals, 'Mo');

    assert.equal(projection.mode, 'open');
    // 5 open rules -> capped to 3 visible + "+2" overflow (never "+1")
    assert.equal(projection.visible.length, 3);
    assert.equal(projection.overflowCount, 2);
    assert.equal(projection.overflowLabel, '+2');
    assert.equal(projection.overflowAriaLabel.startsWith('+2'), true);

    // Priority: Red ('under') sorted by missingStaff desc -> U2 (-3), U3 (-2), U1 (-1)
    assert.equal(projection.visible[0]?.rule.shortLabel, 'U2');
    assert.equal(projection.visible[0]?.badgeText, 'U2 0/3'); // NO duplicate "(-3)"!
    assert.equal(projection.visible[0]?.ariaLabel.startsWith('U2 0/3'), true);
    assert.equal(projection.visible[1]?.rule.shortLabel, 'U3');
    assert.equal(projection.visible[1]?.badgeText, 'U3 0/2');
    assert.equal(projection.visible[2]?.rule.shortLabel, 'U1');
    assert.equal(projection.visible[2]?.badgeText, 'U1 0/1');

    // Satisfying U2 (4 staff) makes it disappear and shifts T1 up -> 4 open rules left -> all 4 shown, overflow = 0
    const withU2Fixed: CoverageCellInput[] = [
      ...oneStaff,
      makeCellInput({ staffId: 's2', blocks: [{ start: 600, end: 720 }] }),
      makeCellInput({ staffId: 's3', blocks: [{ start: 600, end: 720 }] }),
      makeCellInput({ staffId: 's4', blocks: [{ start: 600, end: 720 }] }),
      makeCellInput({ staffId: 's5', blocks: [{ start: 600, end: 720 }] }),
    ];
    const evalsAfterFix = evaluateCoverageRulesForDay(1, rules, withU2Fixed, false);
    const projAfterFix = selectVisibleDayBadges(evalsAfterFix, 'Mo');
    assert.equal(projAfterFix.mode, 'open');
    assert.equal(projAfterFix.visible.length, 4);
    assert.equal(projAfterFix.overflowCount, 0);
    assert.deepEqual(
      projAfterFix.visible.map((e) => e.rule.shortLabel),
      ['U3', 'U1', 'T1', 'T2']
    );

    // When all rules are met (>= idealStaff), emit single green OK checkmark state
    const fullStaff: CoverageCellInput[] = [
      makeCellInput({ staffId: 'f1', blocks: [{ start: 480, end: 840 }] }),
      makeCellInput({ staffId: 'f2', blocks: [{ start: 480, end: 840 }] }),
      makeCellInput({ staffId: 'f3', blocks: [{ start: 480, end: 840 }] }),
      makeCellInput({ staffId: 'f4', blocks: [{ start: 480, end: 840 }] }),
    ];
    const evalsAllOk = evaluateCoverageRulesForDay(1, rules, fullStaff, false);
    const projAllOk = selectVisibleDayBadges(evalsAllOk, 'Mo');
    assert.equal(projAllOk.mode, 'all_ok');
    assert.equal(projAllOk.visible.length, 0);
    assert.equal(projAllOk.allOkLabel, 'OK');
    assert.equal(projAllOk.allOkAriaLabel.startsWith('OK'), true);
  });

  it('evaluates area-scoped rules with secondary areas and parses fallback rules from slot configs', () => {
    const areaRule: CoverageRuleConfig = {
      id: 'rule-krippe',
      name: 'Krippe Kern',
      shortLabel: 'KrK',
      areaId: 'area-krippe',
      areaName: 'Krippe',
      scopeLabel: 'Krippe',
      weekdays: [1],
      startMinutes: 540,
      endMinutes: 720,
      minStaff: 2,
      idealStaff: 2,
      maxStaff: 3,
      minQualifiedAdults: 1,
      requireKeyHolder: false,
      slotKey: 'core',
    };

    const rows: CoverageCellInput[] = [
      makeCellInput({
        staffId: 'primary-krippe',
        areaId: 'area-krippe',
        blocks: [{ start: 540, end: 720 }],
      }),
      makeCellInput({
        staffId: 'secondary-allowed',
        areaId: 'area-hort',
        secondaryAreaIds: ['area-krippe'],
        schedulingProfile: { ...DEFAULT_SCHEDULING_PROFILE_META, allowSecondaryAreas: true },
        blocks: [],
      }),
      makeCellInput({
        staffId: 'other-area-blocked',
        areaId: 'area-hort',
        secondaryAreaIds: [],
        schedulingProfile: { ...DEFAULT_SCHEDULING_PROFILE_META, allowSecondaryAreas: false },
        blocks: [],
      }),
    ];

    const evals = evaluateCoverageRulesForDay(1, [areaRule], rows, false);
    assert.equal(evals[0]?.minObservedStaff, 1);
    assert.equal(evals[0]?.state, 'under');
    assert.equal(evals[0]?.badgeText, 'KrK 1/2');

    const eligibility = evaluateEligibleStaffForRule(1, areaRule, rows);
    const byId = new Map(eligibility.map((e) => [e.staffId, e]));
    assert.equal(byId.get('primary-krippe')?.eligible, false);
    assert.equal(byId.get('secondary-allowed')?.eligible, true);
    assert.equal(byId.get('other-area-blocked')?.eligible, false);

    // Fallback synthesis when coverageRules JSON is empty
    const fallbackRules = parseCoverageRuleConfigs(undefined, buildTestSlotConfigs());
    assert.equal(fallbackRules.length, 3);
    assert.deepEqual(
      fallbackRules.map((r) => r.shortLabel),
      ['F', 'K', 'S']
    );
  });

  it('evaluates expanded each_area rules independently per area with area-scoped eligible staff', () => {
    const expandedEachAreaRules: CoverageRuleConfig[] = [
      {
        id: 'rule-each:area-krippe',
        name: 'Kernzeit je Gruppe',
        shortLabel: 'KrK',
        areaId: 'area-krippe',
        areaName: 'Krippe',
        scopeLabel: 'Krippe',
        weekdays: [1],
        startMinutes: 540,
        endMinutes: 840,
        minStaff: 1,
        idealStaff: 1,
        maxStaff: null,
        minQualifiedAdults: 0,
        requireKeyHolder: false,
        slotKey: 'core',
      },
      {
        id: 'rule-each:area-hort',
        name: 'Kernzeit je Gruppe',
        shortLabel: 'HoK',
        areaId: 'area-hort',
        areaName: 'Hort',
        scopeLabel: 'Hort',
        weekdays: [1],
        startMinutes: 540,
        endMinutes: 840,
        minStaff: 1,
        idealStaff: 1,
        maxStaff: null,
        minQualifiedAdults: 0,
        requireKeyHolder: false,
        slotKey: 'core',
      },
    ];

    const rows: CoverageCellInput[] = [
      makeCellInput({ staffId: 'krippe-staff', areaId: 'area-krippe', blocks: [{ start: 540, end: 840 }] }),
      makeCellInput({ staffId: 'hort-free', areaId: 'area-hort', blocks: [] }),
    ];

    const evals = evaluateCoverageRulesForDay(1, expandedEachAreaRules, rows, false);
    assert.equal(evals.length, 2);
    assert.equal(evals[0]?.state, 'ok');
    assert.equal(evals[0]?.rule.shortLabel, 'KrK');
    assert.equal(evals[1]?.state, 'under');
    assert.equal(evals[1]?.rule.shortLabel, 'HoK');

    const hortRule = expandedEachAreaRules[1];
    assert.ok(hortRule);
    const hortEligible = evaluateEligibleStaffForRule(1, hortRule, rows);
    const byId = new Map(hortEligible.map((e) => [e.staffId, e]));
    assert.equal(byId.get('hort-free')?.eligible, true);
    assert.equal(byId.get('krippe-staff')?.eligible, false);
  });
});
