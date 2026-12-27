import type { ShiftBlockPair } from './types.ts';

export interface GhostShiftHint {
  block1Start: string;
  block1End: string;
  block2Start: string;
  block2End: string;
  additionalBlocks: ReadonlyArray<ShiftBlockPair>;
}

export interface GhostCopyCellCandidate {
  staffId: string;
  day: number;
  isLocked: boolean;
  canEdit: boolean;
  hasCurrentShiftContent: boolean;
  ghost: GhostShiftHint | null;
}

interface GhostCopyTarget {
  staffId: string;
  day: number;
  ghost: GhostShiftHint;
}

export interface GhostCopyPlan {
  toCopy: GhostCopyTarget[];
  skippedLocked: number;
  skippedFilled: number;
  skippedNoHint: number;
}

export const GHOST_HINTS_STORAGE_KEY = 'schedule_ghost_hints_enabled';

export function formatGhostHintLabel(ghost: GhostShiftHint): string {
  const extraCount = (ghost.block2Start !== '' && ghost.block2End !== '' ? 1 : 0) + ghost.additionalBlocks.length;
  const suffix = extraCount > 0 ? ` +${extraCount}` : '';
  return `Vorw.: ${ghost.block1Start}-${ghost.block1End}${suffix}`;
}

export function planGhostCopy(candidates: ReadonlyArray<GhostCopyCellCandidate>): GhostCopyPlan {
  const toCopy: GhostCopyTarget[] = [];
  let skippedLocked = 0;
  let skippedFilled = 0;
  let skippedNoHint = 0;

  for (const candidate of candidates) {
    if (!candidate.canEdit || candidate.isLocked) {
      skippedLocked += 1;
      continue;
    }
    if (candidate.hasCurrentShiftContent) {
      skippedFilled += 1;
      continue;
    }
    if (candidate.ghost === null || candidate.ghost.block1Start === '' || candidate.ghost.block1End === '') {
      skippedNoHint += 1;
      continue;
    }

    toCopy.push({
      staffId: candidate.staffId,
      day: candidate.day,
      ghost: candidate.ghost,
    });
  }

  return {
    toCopy,
    skippedLocked,
    skippedFilled,
    skippedNoHint,
  };
}
