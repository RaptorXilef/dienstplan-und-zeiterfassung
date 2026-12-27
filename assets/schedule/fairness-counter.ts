import { doesBlocksCoverWindow, type MinuteInterval } from './coverage-traffic-light.ts';

export interface FairnessCounts {
  weekEarly: number;
  weekLate: number;
  totalEarly: number;
  totalLate: number;
  label: string;
  ariaLabel: string;
}

export interface ComputeEmployeeFairnessParams {
  baseEarly: number;
  baseLate: number;
  weekDayBlocks: ReadonlyArray<ReadonlyArray<MinuteInterval>>;
  earlyWindow: { start: number; end: number } | null;
  lateWindow: { start: number; end: number } | null;
  windowLabel: string;
}

export function computeEmployeeFairnessCounts(params: ComputeEmployeeFairnessParams): FairnessCounts {
  const { baseEarly, baseLate, weekDayBlocks, earlyWindow, lateWindow, windowLabel } = params;

  let weekEarly = 0;
  let weekLate = 0;

  for (const blocks of weekDayBlocks) {
    if (blocks.length === 0) {
      continue;
    }
    if (earlyWindow !== null && doesBlocksCoverWindow(blocks, earlyWindow.start, earlyWindow.end)) {
      weekEarly += 1;
    }
    if (lateWindow !== null && doesBlocksCoverWindow(blocks, lateWindow.start, lateWindow.end)) {
      weekLate += 1;
    }
  }

  const safeBaseEarly = Math.max(0, Math.trunc(baseEarly));
  const safeBaseLate = Math.max(0, Math.trunc(baseLate));
  const totalEarly = safeBaseEarly + weekEarly;
  const totalLate = safeBaseLate + weekLate;

  const periodSuffix = windowLabel.trim() !== '' ? ` (${windowLabel.trim()})` : '';

  return {
    weekEarly,
    weekLate,
    totalEarly,
    totalLate,
    label: `F: ${totalEarly} / S: ${totalLate}`,
    ariaLabel: `Fairness${periodSuffix}: ${totalEarly} Fruehdienste, ${totalLate} Spaetdienste`,
  };
}
