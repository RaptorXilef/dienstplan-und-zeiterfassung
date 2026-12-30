type PlanningTool = 'select' | 'pin' | 'eraser' | 'stamp';

export type CellPlanningStatus = 'manual' | 'pinned' | 'auto';

export interface SwapCellRef {
  staffId: string;
  day: number;
}

export interface PlanningToolState {
  activeTool: PlanningTool;
  activeTemplateId: string | null;
  swapSource: SwapCellRef | null;
}

export function createInitialPlanningToolState(): PlanningToolState {
  return {
    activeTool: 'select',
    activeTemplateId: null,
    swapSource: null,
  };
}

export function activateBasePlanningTool(tool: 'select' | 'pin' | 'eraser'): PlanningToolState {
  return {
    activeTool: tool,
    activeTemplateId: null,
    swapSource: null,
  };
}

export function toggleStampTemplateTool(state: PlanningToolState, templateId: string): PlanningToolState {
  const normalizedId = templateId.trim();
  if (normalizedId === '') {
    return createInitialPlanningToolState();
  }

  if (state.activeTool === 'stamp' && state.activeTemplateId === normalizedId) {
    return createInitialPlanningToolState();
  }

  return {
    activeTool: 'stamp',
    activeTemplateId: normalizedId,
    swapSource: null,
  };
}

export function toggleKeyboardSwapSource(state: PlanningToolState, cell: SwapCellRef): PlanningToolState {
  if (state.swapSource !== null && state.swapSource.staffId === cell.staffId && state.swapSource.day === cell.day) {
    return createInitialPlanningToolState();
  }

  return {
    activeTool: 'select',
    activeTemplateId: null,
    swapSource: { staffId: cell.staffId, day: cell.day },
  };
}

export function resetPlanningToolState(): PlanningToolState {
  return createInitialPlanningToolState();
}

export interface PinClickResult {
  nextStatus: CellPlanningStatus;
  changed: boolean;
  reason: 'ok' | 'locked' | 'empty' | 'released_manual';
}

/**
 * Pure Pin-Brush transition rule:
 * - Locked cells (absence, inactive, seconded) cannot be modified.
 * - Empty cells are already free for auto-planning and have nothing to pin.
 * - Auto -> Pinned fixes the shift so auto-planning never overwrites it.
 * - Pinned -> Auto releases the pin so auto-planning may replan it.
 * - Manual -> Auto intentionally releases a manually edited shift back to auto-planning.
 */
export function nextStatusAfterPinClick(
  current: CellPlanningStatus,
  hasShiftContent: boolean,
  isLocked: boolean
): PinClickResult {
  if (isLocked) {
    return { nextStatus: current, changed: false, reason: 'locked' };
  }
  if (!hasShiftContent) {
    return { nextStatus: current, changed: false, reason: 'empty' };
  }
  if (current === 'manual') {
    return { nextStatus: 'auto', changed: true, reason: 'released_manual' };
  }
  if (current === 'auto') {
    return { nextStatus: 'pinned', changed: true, reason: 'ok' };
  }
  return { nextStatus: 'auto', changed: true, reason: 'ok' };
}

export function canEraseCell(isLocked: boolean): boolean {
  return !isLocked;
}

export function isInactiveLockedCell(dataset: { inactiveDay?: string }): boolean {
  return dataset.inactiveDay === '1';
}

export interface BulkPinCandidate {
  status: CellPlanningStatus;
  hasShiftContent: boolean;
  isLocked: boolean;
}

export interface BulkPinPlan {
  mode: 'pin_all' | 'unpin_all' | 'none';
  affectedCount: number;
}

export function countEditablePinnedCells(cells: ReadonlyArray<BulkPinCandidate>): number {
  let count = 0;
  for (const cell of cells) {
    if (!cell.isLocked && cell.hasShiftContent && cell.status === 'pinned') {
      count += 1;
    }
  }
  return count;
}

/**
 * Determines whether the bulk Pin button pins all auto-generated shifts
 * or releases all currently pinned shifts back to auto.
 */
export function resolveBulkPinAction(cells: ReadonlyArray<BulkPinCandidate>): BulkPinPlan {
  let autoCount = 0;
  let pinnedCount = 0;

  for (const cell of cells) {
    if (cell.isLocked || !cell.hasShiftContent) {
      continue;
    }
    if (cell.status === 'auto') {
      autoCount += 1;
    } else if (cell.status === 'pinned') {
      pinnedCount += 1;
    }
  }

  if (autoCount > 0) {
    return { mode: 'pin_all', affectedCount: autoCount };
  }
  if (pinnedCount > 0) {
    return { mode: 'unpin_all', affectedCount: pinnedCount };
  }
  return { mode: 'none', affectedCount: 0 };
}
