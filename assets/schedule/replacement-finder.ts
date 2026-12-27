import {
  type CoverageSlotConfigMap,
  type CoverageSlotKey,
  checkRestPeriodSafe,
  type SchedulingProfileMeta,
} from './coverage-traffic-light.ts';
import type { ShiftBlockPair } from './types.ts';

export interface ReplacementTargetShift {
  staffId: string;
  staffName: string;
  areaId: string | null;
  day: number;
  dayLabel: string;
  isSourceLocked: boolean;
  block1Start: string;
  block1End: string;
  block2Start: string;
  block2End: string;
  additionalBlocks: ReadonlyArray<ShiftBlockPair>;
  startMinutes: number;
  endMinutes: number;
  shiftNetMinutes: number;
  slotKind: CoverageSlotKey;
}

export interface ReplacementCandidateInput {
  staffId: string;
  displayName: string;
  areaId: string | null;
  areaName: string | null;
  secondaryAreaIds: ReadonlyArray<string>;
  canEdit: boolean;
  isLockedOnDay: boolean;
  isWholeWeekInactive: boolean;
  isMinor: boolean;
  isQualifiedAdult: boolean;
  isKeyHolder: boolean;
  hasShiftOnDay: boolean;
  remainingMinutes: number;
  fairnessEarly: number;
  fairnessLate: number;
  schedulingProfile: SchedulingProfileMeta;
  prevEndMinutes: number | null;
  prevDayGap: number;
  nextStartMinutes: number | null;
  currentEarlyCountInWeek: number;
  currentLateCountInWeek: number;
}

export interface RankedReplacementCandidate {
  staffId: string;
  displayName: string;
  areaName: string | null;
  remainingMinutes: number;
  remainingLabel: string;
  fairnessEarly: number;
  fairnessLate: number;
  sameArea: boolean;
  secondaryArea: boolean;
  isQualifiedAdult: boolean;
  isKeyHolder: boolean;
  hasWarnings: boolean;
  warnings: string[];
  reasons: string[];
  score: number;
}

interface ReplacementExcludedSummary {
  locked: number;
  alreadyWorking: number;
  ruleBlocked: number;
  restViolation: number;
  totalChecked: number;
}

export interface ReplacementSearchResult {
  target: ReplacementTargetShift;
  candidates: RankedReplacementCandidate[];
  excludedSummary: ReplacementExcludedSummary;
}

export function classifyShiftSlotKind(
  startMinutes: number,
  endMinutes: number,
  configs: CoverageSlotConfigMap
): CoverageSlotKey {
  if (startMinutes <= configs.early.startMinutes && endMinutes >= configs.early.endMinutes) {
    return 'early';
  }
  if (startMinutes <= configs.late.startMinutes && endMinutes >= configs.late.endMinutes) {
    return 'late';
  }
  return 'core';
}

function formatDurationHhMm(minutes: number): string {
  const safe = Math.max(0, Math.round(minutes));
  const h = Math.floor(safe / 60);
  const m = safe % 60;
  return `${h}:${String(m).padStart(2, '0')}`;
}

export function formatRemainingHoursChip(remainingMinutes: number): string {
  if (remainingMinutes > 0) {
    return `+${formatDurationHhMm(remainingMinutes)} h frei`;
  }
  if (remainingMinutes === 0) {
    return '0:00 h frei';
  }
  return `-${formatDurationHhMm(Math.abs(remainingMinutes))} h ueberplant`;
}

function isRuleBlockedForTarget(candidate: ReplacementCandidateInput, target: ReplacementTargetShift): boolean {
  const profile = candidate.schedulingProfile;
  if (target.day <= 5 && !profile.allowedWeekdays.includes(target.day)) {
    return true;
  }
  if (target.startMinutes < profile.earliestStartMinutes || target.endMinutes > profile.latestEndMinutes) {
    return true;
  }
  if (target.slotKind === 'early') {
    if (
      profile.blockedEarlyWeekdays.includes(target.day) ||
      profile.earlyMaxPerWeek === 0 ||
      candidate.currentEarlyCountInWeek >= profile.earlyMaxPerWeek
    ) {
      return true;
    }
  } else if (target.slotKind === 'late') {
    if (
      profile.blockedLateWeekdays.includes(target.day) ||
      profile.lateMaxPerWeek === 0 ||
      candidate.currentLateCountInWeek >= profile.lateMaxPerWeek
    ) {
      return true;
    }
  }
  return false;
}

function fairnessLoadForSlot(
  candidate: { fairnessEarly: number; fairnessLate: number },
  slot: CoverageSlotKey
): number {
  if (slot === 'early') {
    return candidate.fairnessEarly;
  }
  if (slot === 'late') {
    return candidate.fairnessLate;
  }
  return candidate.fairnessEarly + candidate.fairnessLate;
}

export function findReplacementCandidates(
  target: ReplacementTargetShift,
  candidates: ReadonlyArray<ReplacementCandidateInput>,
  maxResults = 5
): ReplacementSearchResult {
  const excludedSummary: ReplacementExcludedSummary = {
    locked: 0,
    alreadyWorking: 0,
    ruleBlocked: 0,
    restViolation: 0,
    totalChecked: 0,
  };

  interface InternalCandidate {
    ranked: RankedReplacementCandidate;
    areaRank: number;
    hasEnoughHours: boolean;
    fairnessLoad: number;
  }

  const eligibleList: InternalCandidate[] = [];

  for (const candidate of candidates) {
    if (candidate.staffId === target.staffId) {
      continue;
    }
    excludedSummary.totalChecked += 1;

    if (!candidate.canEdit || candidate.isLockedOnDay || candidate.isWholeWeekInactive) {
      excludedSummary.locked += 1;
      continue;
    }

    if (candidate.hasShiftOnDay) {
      excludedSummary.alreadyWorking += 1;
      continue;
    }

    if (isRuleBlockedForTarget(candidate, target)) {
      excludedSummary.ruleBlocked += 1;
      continue;
    }

    const prevSafe = checkRestPeriodSafe(
      candidate.prevEndMinutes,
      candidate.prevDayGap,
      target.startMinutes,
      candidate.isMinor
    );
    const nextSafe = checkRestPeriodSafe(target.endMinutes, 1, candidate.nextStartMinutes, candidate.isMinor);
    if (!prevSafe || !nextSafe) {
      excludedSummary.restViolation += 1;
      continue;
    }

    const warnings: string[] = [];
    const hasEnoughHours = candidate.remainingMinutes >= target.shiftNetMinutes;
    if (!hasEnoughHours && target.shiftNetMinutes > 0) {
      const overage = target.shiftNetMinutes - candidate.remainingMinutes;
      warnings.push(`Ueberschreitet Wochensoll um ${formatDurationHhMm(overage)} h`);
    }

    const sameArea = target.areaId !== null && target.areaId !== '' && candidate.areaId === target.areaId;
    const secondaryArea =
      !sameArea &&
      target.areaId !== null &&
      target.areaId !== '' &&
      candidate.schedulingProfile.allowSecondaryAreas &&
      candidate.secondaryAreaIds.includes(target.areaId);
    const areaRank = sameArea ? 2 : secondaryArea ? 1 : 0;

    const remainingLabel = formatRemainingHoursChip(candidate.remainingMinutes);
    const reasons: string[] = [remainingLabel];
    if (sameArea) {
      reasons.push('Gleicher Bereich');
    } else if (secondaryArea) {
      reasons.push('Zweitbereich');
    }
    if (target.slotKind === 'early') {
      reasons.push(`F: ${candidate.fairnessEarly}`);
    } else if (target.slotKind === 'late') {
      reasons.push(`S: ${candidate.fairnessLate}`);
    } else {
      reasons.push(`F: ${candidate.fairnessEarly} / S: ${candidate.fairnessLate}`);
    }
    if (warnings.length === 0) {
      reasons.push('Konfliktfrei');
    }
    if (candidate.isQualifiedAdult) {
      reasons.push('Fachkraft');
    }
    if (candidate.isKeyHolder) {
      reasons.push('Schluessel');
    }

    const fairnessLoad = fairnessLoadForSlot(candidate, target.slotKind);
    const score =
      (warnings.length === 0 ? 10000 : 0) +
      (hasEnoughHours ? 5000 : 0) +
      areaRank * 1000 +
      Math.max(-500, Math.min(2000, candidate.remainingMinutes)) -
      fairnessLoad * 40;

    eligibleList.push({
      ranked: {
        staffId: candidate.staffId,
        displayName: candidate.displayName,
        areaName: candidate.areaName,
        remainingMinutes: candidate.remainingMinutes,
        remainingLabel,
        fairnessEarly: candidate.fairnessEarly,
        fairnessLate: candidate.fairnessLate,
        sameArea,
        secondaryArea,
        isQualifiedAdult: candidate.isQualifiedAdult,
        isKeyHolder: candidate.isKeyHolder,
        hasWarnings: warnings.length > 0,
        warnings,
        reasons,
        score,
      },
      areaRank,
      hasEnoughHours,
      fairnessLoad,
    });
  }

  eligibleList.sort((left, right) => {
    if (left.ranked.hasWarnings !== right.ranked.hasWarnings) {
      return left.ranked.hasWarnings ? 1 : -1;
    }
    if (left.hasEnoughHours !== right.hasEnoughHours) {
      return left.hasEnoughHours ? -1 : 1;
    }
    if (left.areaRank !== right.areaRank) {
      return right.areaRank - left.areaRank;
    }
    if (left.ranked.remainingMinutes !== right.ranked.remainingMinutes) {
      return right.ranked.remainingMinutes - left.ranked.remainingMinutes;
    }
    if (left.fairnessLoad !== right.fairnessLoad) {
      return left.fairnessLoad - right.fairnessLoad;
    }
    return left.ranked.displayName.localeCompare(right.ranked.displayName, 'de');
  });

  return {
    target,
    candidates: eligibleList.slice(0, Math.max(1, maxResults)).map((item) => item.ranked),
    excludedSummary,
  };
}
