import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  type CoverageSlotConfigMap,
  DEFAULT_SCHEDULING_PROFILE_META,
} from '../../assets/schedule/coverage-traffic-light.ts';
import {
  classifyShiftSlotKind,
  findReplacementCandidates,
  formatRemainingHoursChip,
  type ReplacementCandidateInput,
  type ReplacementTargetShift,
} from '../../assets/schedule/replacement-finder.ts';

function buildTarget(overrides: Partial<ReplacementTargetShift> = {}): ReplacementTargetShift {
  return {
    staffId: 'sick-staff',
    staffName: 'Alex Muster',
    areaId: 'area-a',
    day: 1,
    dayLabel: 'Mo 08.06.',
    isSourceLocked: true,
    block1Start: '06:15',
    block1End: '14:45',
    block2Start: '',
    block2End: '',
    additionalBlocks: [],
    startMinutes: 375,
    endMinutes: 885,
    shiftNetMinutes: 480,
    slotKind: 'early',
    ...overrides,
  };
}

function buildCandidate(overrides: Partial<ReplacementCandidateInput> = {}): ReplacementCandidateInput {
  return {
    staffId: 'cand-1',
    displayName: 'Berta Beispiel',
    areaId: 'area-a',
    areaName: 'Krippe',
    secondaryAreaIds: [],
    canEdit: true,
    isLockedOnDay: false,
    isWholeWeekInactive: false,
    isMinor: false,
    isQualifiedAdult: true,
    isKeyHolder: true,
    hasShiftOnDay: false,
    remainingMinutes: 480,
    fairnessEarly: 1,
    fairnessLate: 1,
    schedulingProfile: { ...DEFAULT_SCHEDULING_PROFILE_META },
    prevEndMinutes: null,
    prevDayGap: 1,
    nextStartMinutes: null,
    currentEarlyCountInWeek: 0,
    currentLateCountInWeek: 0,
    ...overrides,
  };
}

describe('replacement-finder pure engine', () => {
  it('classifies target shift slot kinds accurately', () => {
    const configs: CoverageSlotConfigMap = {
      early: { key: 'early', shortLabel: 'F', label: 'Frueh', startMinutes: 375, endMinutes: 450, byDay: {} },
      core: { key: 'core', shortLabel: 'K', label: 'Kern', startMinutes: 570, endMinutes: 870, byDay: {} },
      late: { key: 'late', shortLabel: 'S', label: 'Spaet', startMinutes: 990, endMinutes: 1050, byDay: {} },
    };

    assert.equal(classifyShiftSlotKind(375, 885, configs), 'early');
    assert.equal(classifyShiftSlotKind(540, 1050, configs), 'late');
    assert.equal(classifyShiftSlotKind(480, 960, configs), 'core');
  });

  it('excludes hard conflicts and ranks top 5 candidates by warnings, hours, area, and fairness', () => {
    const target = buildTarget();
    const candidates: ReplacementCandidateInput[] = [
      // Self -> skipped silently
      buildCandidate({ staffId: 'sick-staff', displayName: 'Alex Muster' }),
      // Locked -> excludedSummary.locked
      buildCandidate({ staffId: 'locked-1', displayName: 'L Locked', isLockedOnDay: true }),
      // Already working -> excludedSummary.alreadyWorking
      buildCandidate({ staffId: 'working-1', displayName: 'W Working', hasShiftOnDay: true }),
      // Rule blocked (no early shifts) -> excludedSummary.ruleBlocked
      buildCandidate({
        staffId: 'rule-1',
        displayName: 'R RuleBlocked',
        schedulingProfile: { ...DEFAULT_SCHEDULING_PROFILE_META, earlyMaxPerWeek: 0 },
      }),
      // Rest violation (Sunday end 20:00 before Monday 06:15) -> excludedSummary.restViolation
      buildCandidate({
        staffId: 'rest-1',
        displayName: 'V RestViolation',
        prevEndMinutes: 1200,
        prevDayGap: 1,
      }),
      // Candidate A: Same area, 600m free, F: 2
      buildCandidate({
        staffId: 'c-same-high-hours',
        displayName: 'Clara SameArea',
        areaId: 'area-a',
        remainingMinutes: 600,
        fairnessEarly: 2,
      }),
      // Candidate B: Same area, 480m free, F: 0 (below Clara due to fewer remaining hours)
      buildCandidate({
        staffId: 'c-same-low-f',
        displayName: 'Dora SameAreaLowF',
        areaId: 'area-a',
        remainingMinutes: 480,
        fairnessEarly: 0,
      }),
      // Candidate C: Same area, 480m free, F: 3 (below Dora due to higher F)
      buildCandidate({
        staffId: 'c-same-high-f',
        displayName: 'Emil SameAreaHighF',
        areaId: 'area-a',
        remainingMinutes: 480,
        fairnessEarly: 3,
      }),
      // Candidate D: Secondary area, 720m free
      buildCandidate({
        staffId: 'c-secondary',
        displayName: 'Frieda Secondary',
        areaId: 'area-b',
        areaName: 'Elementar',
        secondaryAreaIds: ['area-a'],
        schedulingProfile: { ...DEFAULT_SCHEDULING_PROFILE_META, allowSecondaryAreas: true },
        remainingMinutes: 720,
        fairnessEarly: 0,
      }),
      // Candidate E: Other area, 720m free
      buildCandidate({
        staffId: 'c-other',
        displayName: 'Gustav Other',
        areaId: 'area-c',
        areaName: 'Hort',
        remainingMinutes: 720,
        fairnessEarly: 0,
      }),
      // Candidate F: Soft warning (only 240m remaining for 480m shift) -> ranked 6th, sliced off by maxResults=5!
      buildCandidate({
        staffId: 'c-over-hours',
        displayName: 'Hanna OverHours',
        areaId: 'area-a',
        remainingMinutes: 240,
        fairnessEarly: 0,
      }),
    ];

    const result = findReplacementCandidates(target, candidates, 5);
    assert.equal(result.excludedSummary.locked, 1);
    assert.equal(result.excludedSummary.alreadyWorking, 1);
    assert.equal(result.excludedSummary.ruleBlocked, 1);
    assert.equal(result.excludedSummary.restViolation, 1);
    assert.equal(result.excludedSummary.totalChecked, 10);

    assert.deepEqual(
      result.candidates.map((c) => c.staffId),
      ['c-same-high-hours', 'c-same-low-f', 'c-same-high-f', 'c-secondary', 'c-other']
    );

    assert.ok(result.candidates[0]?.reasons.includes('Gleicher Bereich'));
    assert.ok(result.candidates[0]?.reasons.includes('Konfliktfrei'));
    assert.ok(result.candidates[0]?.reasons.includes('+10:00 h frei'));
    assert.ok(result.candidates[3]?.reasons.includes('Zweitbereich'));

    // With maxResults=6, Hanna appears last with soft warning
    const allSix = findReplacementCandidates(target, candidates, 6);
    assert.equal(allSix.candidates.length, 6);
    assert.equal(allSix.candidates[5]?.staffId, 'c-over-hours');
    assert.equal(allSix.candidates[5]?.hasWarnings, true);
    assert.equal(allSix.candidates[5]?.warnings[0], 'Ueberschreitet Wochensoll um 4:00 h');
  });

  it('formats positive, zero, and negative remaining hours chips cleanly', () => {
    assert.equal(formatRemainingHoursChip(360), '+6:00 h frei');
    assert.equal(formatRemainingHoursChip(0), '0:00 h frei');
    assert.equal(formatRemainingHoursChip(-90), '-1:30 h ueberplant');
  });
});
