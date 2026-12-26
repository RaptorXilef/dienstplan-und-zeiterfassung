import { type BreakMode, resolveGrossMinutesForTargetNet } from './auto-duration.ts';

export type ShiftSwapMode = 'keep_start' | 'keep_end' | 'keep_midpoint' | 'exact_1to1';

const MAX_MINUTE_OF_DAY = 1439; // 23:59
const MIDPOINT_GRID_MINUTES = 15;

interface SwapBlockPair {
  start: string;
  end: string;
}

export interface SwapCellSnapshot {
  staffId: string;
  staffName: string;
  day: number;
  dayLabel: string;
  isLocked: boolean;
  isMinor: boolean;
  targetNetMinutes: number;
  avgDailyNetMinutes: number;
  block1Start: string;
  block1End: string;
  block2Start: string;
  block2End: string;
  additionalBlocks: ReadonlyArray<SwapBlockPair>;
}

export interface ComputedShiftPlacement {
  block1Start: string;
  block1End: string;
  block2Start: string;
  block2End: string;
  additionalBlocks: SwapBlockPair[];
  outOfBounds: boolean;
  clearsAdditionalBlocks: boolean;
  usedFallbackAvgTarget: boolean;
  noTargetAvailable: boolean;
}

export interface ShiftSwapEvaluation {
  canExecute: boolean;
  reason: 'ok' | 'same_cell' | 'locked' | 'both_empty' | 'incomplete_time';
  isMoveToEmpty: boolean;
  requiresModeDialog: boolean;
  hasSplitShifts: boolean;
  effectiveSource: SwapCellSnapshot;
  effectiveTarget: SwapCellSnapshot;
}

export interface ShiftSwapOptionPreview {
  mode: ShiftSwapMode;
  title: string;
  description: string;
  recommended: boolean;
  disabled: boolean;
  outOfBounds: boolean;
  clearsAdditionalBlocks: boolean;
  sourceAfter: ComputedShiftPlacement;
  targetAfter: ComputedShiftPlacement;
  sourcePreviewLine: string | null;
  targetPreviewLine: string;
  warningText: string | null;
}

function pad2(value: number): string {
  return value < 10 ? `0${value}` : String(value);
}

function parseHhMm(value: string): number | null {
  const match = /^(\d{2}):(\d{2})$/.exec(value.trim());
  if (!match) {
    return null;
  }
  const hours = Number.parseInt(match[1] ?? '', 10);
  const minutes = Number.parseInt(match[2] ?? '', 10);
  if (hours < 0 || hours > 23 || minutes < 0 || minutes > 59) {
    return null;
  }
  return hours * 60 + minutes;
}

function formatHhMm(totalMinutes: number): string {
  const clamped = Math.max(0, Math.min(MAX_MINUTE_OF_DAY, Math.round(totalMinutes)));
  const hours = Math.floor(clamped / 60);
  const minutes = clamped % 60;
  return `${pad2(hours)}:${pad2(minutes)}`;
}

export function formatNetHoursLabel(minutes: number): string {
  if (minutes <= 0) {
    return '0:00 h';
  }
  const hours = Math.floor(minutes / 60);
  const rem = minutes % 60;
  return `${hours}:${pad2(rem)} h`;
}

function hasSwapCellShiftContent(cell: SwapCellSnapshot): boolean {
  return (
    cell.block1Start.trim() !== '' ||
    cell.block1End.trim() !== '' ||
    cell.block2Start.trim() !== '' ||
    cell.block2End.trim() !== '' ||
    cell.additionalBlocks.length > 0
  );
}

function hasSwapCellSplitBlocks(cell: SwapCellSnapshot): boolean {
  return cell.block2Start.trim() !== '' || cell.block2End.trim() !== '' || cell.additionalBlocks.length > 0;
}

function resolveEffectiveTargetNetMinutes(cell: SwapCellSnapshot): {
  targetNetMinutes: number;
  usedFallbackAvgTarget: boolean;
} {
  if (cell.targetNetMinutes > 0) {
    return { targetNetMinutes: Math.round(cell.targetNetMinutes), usedFallbackAvgTarget: false };
  }
  if (cell.avgDailyNetMinutes > 0) {
    return { targetNetMinutes: Math.round(cell.avgDailyNetMinutes), usedFallbackAvgTarget: true };
  }
  return { targetNetMinutes: 0, usedFallbackAvgTarget: false };
}

function hasValidBlock1Range(cell: SwapCellSnapshot): boolean {
  const start = parseHhMm(cell.block1Start);
  const end = parseHhMm(cell.block1End);
  return start !== null && end !== null && end > start;
}

function createEmptyPlacement(): ComputedShiftPlacement {
  return {
    block1Start: '',
    block1End: '',
    block2Start: '',
    block2End: '',
    additionalBlocks: [],
    outOfBounds: false,
    clearsAdditionalBlocks: false,
    usedFallbackAvgTarget: false,
    noTargetAvailable: false,
  };
}

/**
 * Evaluates whether a shift swap or move between two cells is permitted and whether
 * the 4-option unequal-duration dialog must be shown.
 */
export function evaluateShiftSwap(source: SwapCellSnapshot, target: SwapCellSnapshot): ShiftSwapEvaluation {
  if (source.staffId === target.staffId && source.day === target.day) {
    return {
      canExecute: false,
      reason: 'same_cell',
      isMoveToEmpty: false,
      requiresModeDialog: false,
      hasSplitShifts: false,
      effectiveSource: source,
      effectiveTarget: target,
    };
  }

  if (source.isLocked || target.isLocked) {
    return {
      canExecute: false,
      reason: 'locked',
      isMoveToEmpty: false,
      requiresModeDialog: false,
      hasSplitShifts: false,
      effectiveSource: source,
      effectiveTarget: target,
    };
  }

  const sourceFilled = hasSwapCellShiftContent(source);
  const targetFilled = hasSwapCellShiftContent(target);

  if (!sourceFilled && !targetFilled) {
    return {
      canExecute: false,
      reason: 'both_empty',
      isMoveToEmpty: false,
      requiresModeDialog: false,
      hasSplitShifts: false,
      effectiveSource: source,
      effectiveTarget: target,
    };
  }

  const effectiveSource = sourceFilled ? source : target;
  const effectiveTarget = sourceFilled ? target : source;
  const isMoveToEmpty = !hasSwapCellShiftContent(effectiveTarget);

  if (!hasValidBlock1Range(effectiveSource) || (!isMoveToEmpty && !hasValidBlock1Range(effectiveTarget))) {
    return {
      canExecute: false,
      reason: 'incomplete_time',
      isMoveToEmpty,
      requiresModeDialog: false,
      hasSplitShifts: false,
      effectiveSource,
      effectiveTarget,
    };
  }

  const sourceTarget = resolveEffectiveTargetNetMinutes(effectiveSource).targetNetMinutes;
  const targetTarget = resolveEffectiveTargetNetMinutes(effectiveTarget).targetNetMinutes;
  const requiresModeDialog = sourceTarget !== targetTarget || effectiveSource.isMinor !== effectiveTarget.isMinor;
  const hasSplitShifts =
    hasSwapCellSplitBlocks(effectiveSource) || (!isMoveToEmpty && hasSwapCellSplitBlocks(effectiveTarget));

  return {
    canExecute: true,
    reason: 'ok',
    isMoveToEmpty,
    requiresModeDialog,
    hasSplitShifts,
    effectiveSource,
    effectiveTarget,
  };
}

/**
 * Computes how a single incoming shift should be placed into a receiving cell
 * under one of the 4 swap modes.
 */
export function computeIncomingShiftPlacement(
  incoming: SwapCellSnapshot,
  receiver: SwapCellSnapshot,
  mode: ShiftSwapMode,
  breakMode: BreakMode
): ComputedShiftPlacement {
  if (!hasSwapCellShiftContent(incoming)) {
    return createEmptyPlacement();
  }

  if (mode === 'exact_1to1') {
    return {
      block1Start: incoming.block1Start.trim(),
      block1End: incoming.block1End.trim(),
      block2Start: incoming.block2Start.trim(),
      block2End: incoming.block2End.trim(),
      additionalBlocks: incoming.additionalBlocks.map((pair) => ({
        start: pair.start.trim(),
        end: pair.end.trim(),
      })),
      outOfBounds: false,
      clearsAdditionalBlocks: false,
      usedFallbackAvgTarget: false,
      noTargetAvailable: false,
    };
  }

  const inStart = parseHhMm(incoming.block1Start);
  const inEnd = parseHhMm(incoming.block1End);
  const clearsAdditionalBlocks = hasSwapCellSplitBlocks(incoming);

  if (inStart === null || inEnd === null || inEnd <= inStart) {
    return {
      ...createEmptyPlacement(),
      outOfBounds: true,
      clearsAdditionalBlocks,
    };
  }

  const { targetNetMinutes, usedFallbackAvgTarget } = resolveEffectiveTargetNetMinutes(receiver);
  if (targetNetMinutes <= 0) {
    return {
      ...createEmptyPlacement(),
      clearsAdditionalBlocks,
      usedFallbackAvgTarget: false,
      noTargetAvailable: true,
    };
  }

  const { grossMinutes } = resolveGrossMinutesForTargetNet(targetNetMinutes, receiver.isMinor, breakMode);
  if (grossMinutes <= 0) {
    return {
      ...createEmptyPlacement(),
      clearsAdditionalBlocks,
      usedFallbackAvgTarget,
      noTargetAvailable: true,
    };
  }

  if (mode === 'keep_start') {
    const endMinutes = inStart + grossMinutes;
    if (endMinutes > MAX_MINUTE_OF_DAY) {
      return {
        block1Start: formatHhMm(inStart),
        block1End: '',
        block2Start: '',
        block2End: '',
        additionalBlocks: [],
        outOfBounds: true,
        clearsAdditionalBlocks,
        usedFallbackAvgTarget,
        noTargetAvailable: false,
      };
    }
    return {
      block1Start: formatHhMm(inStart),
      block1End: formatHhMm(endMinutes),
      block2Start: '',
      block2End: '',
      additionalBlocks: [],
      outOfBounds: false,
      clearsAdditionalBlocks,
      usedFallbackAvgTarget,
      noTargetAvailable: false,
    };
  }

  if (mode === 'keep_end') {
    const startMinutes = inEnd - grossMinutes;
    if (startMinutes < 0) {
      return {
        block1Start: '',
        block1End: formatHhMm(inEnd),
        block2Start: '',
        block2End: '',
        additionalBlocks: [],
        outOfBounds: true,
        clearsAdditionalBlocks,
        usedFallbackAvgTarget,
        noTargetAvailable: false,
      };
    }
    return {
      block1Start: formatHhMm(startMinutes),
      block1End: formatHhMm(inEnd),
      block2Start: '',
      block2End: '',
      additionalBlocks: [],
      outOfBounds: false,
      clearsAdditionalBlocks,
      usedFallbackAvgTarget,
      noTargetAvailable: false,
    };
  }

  // keep_midpoint: center receiver's gross duration around incoming midpoint, snap to 15-min grid, clamp to [0, 1439]
  const mid = Math.round((inStart + inEnd) / 2);
  const rawStart = mid - grossMinutes / 2;
  const snappedStart = Math.round(rawStart / MIDPOINT_GRID_MINUTES) * MIDPOINT_GRID_MINUTES;
  const maxStart = Math.max(
    0,
    Math.floor((MAX_MINUTE_OF_DAY - grossMinutes) / MIDPOINT_GRID_MINUTES) * MIDPOINT_GRID_MINUTES
  );
  const clampedStart = Math.max(0, Math.min(maxStart, snappedStart));
  const clampedEnd = clampedStart + grossMinutes;

  return {
    block1Start: formatHhMm(clampedStart),
    block1End: formatHhMm(clampedEnd),
    block2Start: '',
    block2End: '',
    additionalBlocks: [],
    outOfBounds: clampedEnd > MAX_MINUTE_OF_DAY,
    clearsAdditionalBlocks,
    usedFallbackAvgTarget,
    noTargetAvailable: false,
  };
}

function formatPlacementSummary(cell: SwapCellSnapshot, placement: ComputedShiftPlacement): string {
  if (placement.noTargetAvailable) {
    return `${cell.staffName} (${cell.dayLabel}): Kein Tagessoll hinterlegt`;
  }
  if (placement.outOfBounds) {
    return `${cell.staffName} (${cell.dayLabel}): ausserhalb 00:00-23:59`;
  }
  if (placement.block1Start === '' && placement.block1End === '') {
    return `${cell.staffName} (${cell.dayLabel}): Frei`;
  }
  const extraCount =
    (placement.block2Start !== '' && placement.block2End !== '' ? 1 : 0) + placement.additionalBlocks.length;
  const extraSuffix = extraCount > 0 ? ` (+${extraCount} Block)` : '';
  return `${cell.staffName} (${cell.dayLabel}): ${placement.block1Start}-${placement.block1End}${extraSuffix}`;
}

/**
 * Builds all 4 option previews for the unequal-duration swap dialog.
 */
export function buildShiftSwapOptionPreviews(
  evaluation: ShiftSwapEvaluation,
  breakMode: BreakMode
): ShiftSwapOptionPreview[] {
  const { effectiveSource, effectiveTarget, isMoveToEmpty, hasSplitShifts } = evaluation;
  const modes: ReadonlyArray<{ mode: ShiftSwapMode; title: string; description: string }> = [
    {
      mode: 'keep_start',
      title: '1. Startzeit uebernehmen',
      description: 'Uebernimmt den Beginn und berechnet das Ende passend zum Tagessoll (inkl. gesetzlicher Pause).',
    },
    {
      mode: 'keep_end',
      title: '2. Endzeit uebernehmen',
      description: 'Uebernimmt das Ende und berechnet den Beginn rueckwaerts passend zum Tagessoll (inkl. Pause).',
    },
    {
      mode: 'keep_midpoint',
      title: '3. Mitte / Kernzeit beibehalten',
      description: 'Zentriert die eigene Dienstlaenge um die zeitliche Mitte (auf 15 Min. gerundet).',
    },
    {
      mode: 'exact_1to1',
      title: hasSplitShifts ? '4. Exakte Zeiten 1:1 tauschen (inkl. Block 2+)' : '4. Exakte Zeiten 1:1 tauschen',
      description: 'Uebertraegt die urspruenglichen Zeiten unveraendert (Mehr-/Minderzeit wird im Saldo verbucht).',
    },
  ];

  const anyMissingTarget =
    resolveEffectiveTargetNetMinutes(effectiveTarget).targetNetMinutes <= 0 ||
    (!isMoveToEmpty && resolveEffectiveTargetNetMinutes(effectiveSource).targetNetMinutes <= 0);

  return modes.map((meta) => {
    const targetAfter = computeIncomingShiftPlacement(effectiveSource, effectiveTarget, meta.mode, breakMode);
    const sourceAfter = isMoveToEmpty
      ? createEmptyPlacement()
      : computeIncomingShiftPlacement(effectiveTarget, effectiveSource, meta.mode, breakMode);

    const outOfBounds = targetAfter.outOfBounds || sourceAfter.outOfBounds;
    const noTargetAvailable = targetAfter.noTargetAvailable || sourceAfter.noTargetAvailable;
    const clearsAdditionalBlocks = targetAfter.clearsAdditionalBlocks || sourceAfter.clearsAdditionalBlocks;
    const disabled = outOfBounds || noTargetAvailable;

    let warningText: string | null = null;
    if (noTargetAvailable) {
      warningText = 'Fuer mindestens eine Zelle ist kein Tagessoll hinterlegt - bitte Option 4 verwenden.';
    } else if (outOfBounds) {
      warningText = 'Ergebnis liegt ausserhalb von 00:00-23:59 Uhr.';
    } else if (clearsAdditionalBlocks) {
      warningText = 'Hinweis: Zusatzbloecke (Block 2+) werden bei dieser Option entfernt.';
    } else if (targetAfter.usedFallbackAvgTarget || sourceAfter.usedFallbackAvgTarget) {
      warningText = 'Nutzt durchschnittliches Tagessoll als Fallback fuer einen eigentlich arbeitsfreien Tag.';
    }

    const recommended = hasSplitShifts || anyMissingTarget ? meta.mode === 'exact_1to1' : meta.mode === 'keep_midpoint';

    return {
      mode: meta.mode,
      title: meta.title,
      description: meta.description,
      recommended,
      disabled,
      outOfBounds,
      clearsAdditionalBlocks,
      sourceAfter,
      targetAfter,
      sourcePreviewLine: isMoveToEmpty
        ? `${effectiveSource.staffName} (${effectiveSource.dayLabel}): wird geleert`
        : formatPlacementSummary(effectiveSource, sourceAfter),
      targetPreviewLine: formatPlacementSummary(effectiveTarget, targetAfter),
      warningText,
    };
  });
}

/**
 * Resolves the final placements for source & target under a chosen swap mode.
 */
export function resolveShiftSwapPlacements(
  evaluation: ShiftSwapEvaluation,
  mode: ShiftSwapMode,
  breakMode: BreakMode
): {
  sourceAfter: ComputedShiftPlacement;
  targetAfter: ComputedShiftPlacement;
} {
  const targetAfter = computeIncomingShiftPlacement(
    evaluation.effectiveSource,
    evaluation.effectiveTarget,
    mode,
    breakMode
  );
  const sourceAfter = evaluation.isMoveToEmpty
    ? createEmptyPlacement()
    : computeIncomingShiftPlacement(evaluation.effectiveTarget, evaluation.effectiveSource, mode, breakMode);

  return { sourceAfter, targetAfter };
}
