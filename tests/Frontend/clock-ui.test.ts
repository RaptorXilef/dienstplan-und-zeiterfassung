import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  calculateRequiredStatutoryBreakMinutes,
  computeLiveSummaryProjection,
  computeLiveWeeklyProgress,
  formatClockTime,
  formatDurationSeconds,
  formatMinutesHHMM,
  formatSignedMinutesHHMM,
  type LiveSummaryProjection,
  type LiveSummaryProjectionInput,
  type LiveWorkStatus,
  padTwo,
  parseAdditionalBlocksJson,
  type RetroAdditionalBlockInput,
  resolveLiveOvertimeNote,
} from '../../assets/time-tracking/clock-ui.ts';

function buildProjectionInput(overrides: Partial<LiveSummaryProjectionInput> = {}): LiveSummaryProjectionInput {
  const defaultStatus: LiveWorkStatus = 'working';
  return {
    status: defaultStatus,
    elapsedSecondsSinceLoad: 0,
    baseGrossMinutes: 0,
    baseStampedBreakMinutes: 0,
    grossSubminuteSeconds: 0,
    breakSubminuteSeconds: 0,
    plannedTargetNetMinutes: 480,
    isMinor: false,
    breakGraceMinutes: 0,
    spontaneousNoBreak: false,
    ...overrides,
  };
}

describe('clock-ui pure logic', () => {
  describe('time formatting helpers', () => {
    it('pads single digits and clamps negatives in padTwo', () => {
      assert.equal(padTwo(0), '00');
      assert.equal(padTwo(7), '07');
      assert.equal(padTwo(12), '12');
      assert.equal(padTwo(-5), '00');
      assert.equal(padTwo(9.8), '09');
    });

    it('formats Date instances into HH:MM:SS including midnight boundaries', () => {
      assert.equal(formatClockTime(new Date(2026, 2, 15, 0, 0, 0)), '00:00:00');
      assert.equal(formatClockTime(new Date(2026, 2, 15, 8, 5, 9)), '08:05:09');
      assert.equal(formatClockTime(new Date(2026, 2, 15, 23, 59, 59)), '23:59:59');
    });

    it('formats duration seconds into HH:MM:SS and handles negatives and >24h', () => {
      assert.equal(formatDurationSeconds(0), '00:00:00');
      assert.equal(formatDurationSeconds(-30), '00:00:00');
      assert.equal(formatDurationSeconds(3661), '01:01:01');
      assert.equal(formatDurationSeconds(90_000), '25:00:00');
    });

    it('formats minutes into HH:MM and signed deltas into +/-HH:MM', () => {
      assert.equal(formatMinutesHHMM(0), '00:00');
      assert.equal(formatMinutesHHMM(-15), '00:00');
      assert.equal(formatMinutesHHMM(90), '01:30');
      assert.equal(formatMinutesHHMM(1500), '25:00');

      assert.equal(formatSignedMinutesHHMM(0), '+00:00');
      assert.equal(formatSignedMinutesHHMM(75), '+01:15');
      assert.equal(formatSignedMinutesHHMM(-75), '-01:15');
      assert.equal(formatSignedMinutesHHMM(-1), '-00:01');
      assert.equal(formatSignedMinutesHHMM(61.9), '+01:01');
      assert.equal(formatSignedMinutesHHMM(-61.9), '-01:01');
    });
  });

  describe('calculateRequiredStatutoryBreakMinutes', () => {
    it('enforces adult ArbZG thresholds (<=360: 0, <=540: 30, >540: 45)', () => {
      assert.equal(calculateRequiredStatutoryBreakMinutes(-10, false), 0);
      assert.equal(calculateRequiredStatutoryBreakMinutes(0, false), 0);
      assert.equal(calculateRequiredStatutoryBreakMinutes(360, false), 0);
      assert.equal(calculateRequiredStatutoryBreakMinutes(361, false), 30);
      assert.equal(calculateRequiredStatutoryBreakMinutes(540, false), 30);
      assert.equal(calculateRequiredStatutoryBreakMinutes(541, false), 45);
    });

    it('enforces minor JArbSchG thresholds (<=270: 0, <=360: 30, >360: 60)', () => {
      assert.equal(calculateRequiredStatutoryBreakMinutes(0, true), 0);
      assert.equal(calculateRequiredStatutoryBreakMinutes(270, true), 0);
      assert.equal(calculateRequiredStatutoryBreakMinutes(271, true), 30);
      assert.equal(calculateRequiredStatutoryBreakMinutes(360, true), 30);
      assert.equal(calculateRequiredStatutoryBreakMinutes(361, true), 60);
    });
  });

  describe('computeLiveSummaryProjection', () => {
    it('advances only gross minutes while working (closed breaks stay fixed)', () => {
      const result: LiveSummaryProjection = computeLiveSummaryProjection(
        buildProjectionInput({
          status: 'working',
          elapsedSecondsSinceLoad: 125,
          baseGrossMinutes: 200,
          baseStampedBreakMinutes: 15,
          grossSubminuteSeconds: 40,
          breakSubminuteSeconds: 50,
          plannedTargetNetMinutes: 240,
        })
      );

      // floor((40 + 125) / 60) = 2 added gross minutes; break stays 15
      assert.equal(result.currentGrossMinutes, 202);
      assert.equal(result.currentStampedBreak, 15);
      assert.equal(result.effectiveBreak, 15);
      assert.equal(result.creditedNet, 187);
      assert.equal(result.overtimeDelta, -53);
      assert.equal(result.overtimeState, 'negative');
      assert.equal(result.showDeficitHint, true);
    });

    it('advances both gross and break minutes during an open break (on_break)', () => {
      const result = computeLiveSummaryProjection(
        buildProjectionInput({
          status: 'on_break',
          elapsedSecondsSinceLoad: 130,
          baseGrossMinutes: 300,
          baseStampedBreakMinutes: 10,
          grossSubminuteSeconds: 30,
          breakSubminuteSeconds: 55,
          plannedTargetNetMinutes: 300,
        })
      );

      // gross += floor(160/60) = 2; break += floor(185/60) = 3
      assert.equal(result.currentGrossMinutes, 302);
      assert.equal(result.currentStampedBreak, 13);
      assert.equal(result.effectiveBreak, 13);
      assert.equal(result.creditedNet, 289);
    });

    it('clamps negative elapsedSecondsSinceLoad to 0', () => {
      const result = computeLiveSummaryProjection(
        buildProjectionInput({
          status: 'on_break',
          elapsedSecondsSinceLoad: -300,
          baseGrossMinutes: 120,
          baseStampedBreakMinutes: 10,
          grossSubminuteSeconds: 20,
          breakSubminuteSeconds: 20,
          plannedTargetNetMinutes: 110,
        })
      );

      assert.equal(result.currentGrossMinutes, 120);
      assert.equal(result.currentStampedBreak, 10);
      assert.equal(result.creditedNet, 110);
      assert.equal(result.overtimeDelta, 0);
      assert.equal(result.overtimeState, 'neutral');
      assert.equal(result.showDeficitHint, false);
    });

    it('never auto-deducts unrecorded statutory breaks during live ticking', () => {
      const noBreakYet = computeLiveSummaryProjection(
        buildProjectionInput({
          baseGrossMinutes: 420,
          baseStampedBreakMinutes: 0,
          plannedTargetNetMinutes: 390,
        })
      );
      assert.equal(noBreakYet.requiredStatutoryBreak, 30);
      assert.equal(noBreakYet.effectiveBreak, 0);
      assert.equal(noBreakYet.appliedGrace, 0);
      assert.equal(noBreakYet.creditedNet, 420);
      assert.equal(noBreakYet.overtimeState, 'positive');
      assert.equal(noBreakYet.showDeficitHint, false);

      const partialBreak = computeLiveSummaryProjection(
        buildProjectionInput({
          baseGrossMinutes: 560,
          baseStampedBreakMinutes: 20,
          plannedTargetNetMinutes: 480,
          breakGraceMinutes: 15,
        })
      );
      assert.equal(partialBreak.requiredStatutoryBreak, 45);
      assert.equal(partialBreak.effectiveBreak, 20);
      assert.equal(partialBreak.appliedGrace, 0);
      assert.equal(partialBreak.creditedNet, 540);
    });

    it('applies break grace only to break minutes exceeding statutory requirement and caps at breakGraceMinutes', () => {
      const partialGrace = computeLiveSummaryProjection(
        buildProjectionInput({
          baseGrossMinutes: 420,
          baseStampedBreakMinutes: 40,
          breakGraceMinutes: 15,
          plannedTargetNetMinutes: 390,
        })
      );
      assert.equal(partialGrace.requiredStatutoryBreak, 30);
      assert.equal(partialGrace.appliedGrace, 10);
      assert.equal(partialGrace.effectiveBreak, 30);
      assert.equal(partialGrace.creditedNet, 390);
      assert.equal(partialGrace.overtimeState, 'neutral');

      const cappedGrace = computeLiveSummaryProjection(
        buildProjectionInput({
          baseGrossMinutes: 420,
          baseStampedBreakMinutes: 50,
          breakGraceMinutes: 10,
          plannedTargetNetMinutes: 360,
        })
      );
      assert.equal(cappedGrace.appliedGrace, 10);
      assert.equal(cappedGrace.effectiveBreak, 40);
      assert.equal(cappedGrace.creditedNet, 380);
      assert.equal(cappedGrace.overtimeDelta, 20);
      assert.equal(cappedGrace.overtimeState, 'positive');
    });

    it('keeps appliedGrace at 0 for spontaneousNoBreak with 0 stamped break and clamps creditedNet >= 0', () => {
      const spontaneous = computeLiveSummaryProjection(
        buildProjectionInput({
          baseGrossMinutes: 420,
          baseStampedBreakMinutes: 0,
          breakGraceMinutes: 15,
          spontaneousNoBreak: true,
          plannedTargetNetMinutes: 420,
        })
      );
      assert.equal(spontaneous.appliedGrace, 0);
      assert.equal(spontaneous.effectiveBreak, 0);
      assert.equal(spontaneous.creditedNet, 420);

      const breakExceedsGross = computeLiveSummaryProjection(
        buildProjectionInput({
          baseGrossMinutes: 20,
          baseStampedBreakMinutes: 45,
          plannedTargetNetMinutes: 0,
        })
      );
      assert.equal(breakExceedsGross.creditedNet, 0);
      assert.equal(breakExceedsGross.overtimeDelta, 0);
      assert.equal(breakExceedsGross.overtimeState, 'neutral');
    });
  });

  describe('parseAdditionalBlocksJson', () => {
    it('returns empty array on empty, undefined, invalid JSON, or non-array payloads', () => {
      assert.deepEqual(parseAdditionalBlocksJson(undefined), []);
      assert.deepEqual(parseAdditionalBlocksJson(''), []);
      assert.deepEqual(parseAdditionalBlocksJson('   '), []);
      assert.deepEqual(parseAdditionalBlocksJson('{not-json'), []);
      assert.deepEqual(parseAdditionalBlocksJson('{"start":"08:00"}'), []);
    });

    it('normalizes valid blocks, applies defaults, and skips non-object entries', () => {
      const raw = JSON.stringify([
        null,
        'invalid',
        { start: '14:00', end: '16:30' },
        { start: '22:00', end: '06:00', location: 'remote', endsNextDay: true },
        { start: 123, end: null, location: 99, endsNextDay: 0 },
      ]);

      const expected: RetroAdditionalBlockInput[] = [
        { start: '14:00', end: '16:30', location: 'on_site', endsNextDay: false },
        { start: '22:00', end: '06:00', location: 'remote', endsNextDay: true },
        { start: '', end: '', location: 'on_site', endsNextDay: false },
      ];

      assert.deepEqual(parseAdditionalBlocksJson(raw), expected);
    });
  });

  describe('computeLiveWeeklyProgress & resolveLiveOvertimeNote (Phase 30C)', () => {
    it('computes live weekly worked minutes, signed balance, and KPI state across negative/neutral/positive', () => {
      // 30h/5d contract: Mon-Thu 24:00 (1440m), Fri currently at 04:00 (240m) -> 28:00 / 30:00 (-02:00)
      const negative = computeLiveWeeklyProgress(1440, 240, 1800);
      assert.equal(negative.workedMinutes, 1680);
      assert.equal(negative.balanceMinutes, -120);
      assert.equal(negative.balanceState, 'negative');

      // Fri reaches 06:00 (360m) -> 30:00 / 30:00 (+00:00)
      const neutral = computeLiveWeeklyProgress(1440, 360, 1800);
      assert.equal(neutral.workedMinutes, 1800);
      assert.equal(neutral.balanceMinutes, 0);
      assert.equal(neutral.balanceState, 'neutral');

      // Sat 6th extra day: Mon-Fri 30:00 (1800m) + Sat 01:15 (75m) -> 31:15 / 30:00 (+01:15)
      const positive = computeLiveWeeklyProgress(1800, 75, 1800);
      assert.equal(positive.workedMinutes, 1875);
      assert.equal(positive.balanceMinutes, 75);
      assert.equal(positive.balanceState, 'positive');

      // Clamps negative inputs defensively to 0
      const clamped = computeLiveWeeklyProgress(-60, -30, 1800);
      assert.equal(clamped.workedMinutes, 0);
      assert.equal(clamped.balanceMinutes, -1800);
      assert.equal(clamped.balanceState, 'negative');
    });

    it('renders source-aware live overtime notes for extra_day_overtime, free_day, and contractual targets', () => {
      assert.equal(resolveLiveOvertimeNote('positive', 'extra_day_overtime'), '+Mehrzeit bei Feierabend jetzt');
      assert.equal(resolveLiveOvertimeNote('neutral', 'extra_day_overtime'), 'Zusatztag: volle Mehrzeit');
      assert.equal(resolveLiveOvertimeNote('neutral', 'free_day'), 'Freier Tag: volle Mehrzeit');
      assert.equal(resolveLiveOvertimeNote('neutral', 'contract_fallback'), 'Tagessoll exakt erreicht');
      assert.equal(resolveLiveOvertimeNote('neutral', 'planned_shift'), 'Tagessoll exakt erreicht');
      assert.equal(resolveLiveOvertimeNote('negative', 'contract_fallback'), 'Noch offen bis Tagessoll');
    });
  });
});
