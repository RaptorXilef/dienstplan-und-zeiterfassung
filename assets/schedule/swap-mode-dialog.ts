import type { BreakMode } from './auto-duration.ts';
import {
  buildShiftSwapOptionPreviews,
  formatNetHoursLabel,
  type ShiftSwapEvaluation,
  type ShiftSwapMode,
} from './shift-swap.ts';

export interface OpenSwapModeDialogParams {
  evaluation: ShiftSwapEvaluation;
  breakMode: BreakMode;
  onSelect: (mode: ShiftSwapMode) => void;
}

export class SwapModeDialogController {
  private readonly dialog: HTMLDialogElement;
  private readonly summaryEl: HTMLElement | null;
  private readonly splitNoticeEl: HTMLElement | null;
  private readonly optionsContainer: HTMLElement | null;
  private activeOnSelect: ((mode: ShiftSwapMode) => void) | null = null;

  constructor(dialog: HTMLDialogElement) {
    this.dialog = dialog;
    this.summaryEl = dialog.querySelector<HTMLElement>('[data-swap-mode-summary]');
    this.splitNoticeEl = dialog.querySelector<HTMLElement>('[data-swap-mode-split-notice]');
    this.optionsContainer = dialog.querySelector<HTMLElement>('[data-swap-mode-options]');

    const closeButtons = dialog.querySelectorAll<HTMLButtonElement>('[data-dialog-close]');
    for (const btn of closeButtons) {
      btn.addEventListener('click', () => {
        this.close();
      });
    }

    dialog.addEventListener('cancel', () => {
      this.activeOnSelect = null;
    });
  }

  public open(params: OpenSwapModeDialogParams): void {
    const { evaluation, breakMode, onSelect } = params;
    this.activeOnSelect = onSelect;

    const { effectiveSource, effectiveTarget, isMoveToEmpty, hasSplitShifts } = evaluation;
    const sourceHours = formatNetHoursLabel(
      effectiveSource.targetNetMinutes > 0 ? effectiveSource.targetNetMinutes : effectiveSource.avgDailyNetMinutes
    );
    const targetHours = formatNetHoursLabel(
      effectiveTarget.targetNetMinutes > 0 ? effectiveTarget.targetNetMinutes : effectiveTarget.avgDailyNetMinutes
    );

    if (this.summaryEl) {
      const sourceMinorTag = effectiveSource.isMinor ? ' [Jugendlich]' : '';
      const targetMinorTag = effectiveTarget.isMinor ? ' [Jugendlich]' : '';
      const verb = isMoveToEmpty ? 'verschieben nach' : 'tauschen mit';
      this.summaryEl.textContent =
        `${effectiveSource.staffName} (${effectiveSource.dayLabel}, Soll ${sourceHours}${sourceMinorTag}) ` +
        `${verb} ` +
        `${effectiveTarget.staffName} (${effectiveTarget.dayLabel}, Soll ${targetHours}${targetMinorTag})`;
    }

    if (this.splitNoticeEl) {
      this.splitNoticeEl.hidden = !hasSplitShifts;
    }

    if (this.optionsContainer) {
      this.optionsContainer.replaceChildren();
      const previews = buildShiftSwapOptionPreviews(evaluation, breakMode);

      for (const option of previews) {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = option.recommended ? 'schedule-swap-option-btn is-recommended' : 'schedule-swap-option-btn';
        button.dataset.swapModeChoice = option.mode;
        button.disabled = option.disabled;

        const header = document.createElement('div');
        header.className = 'schedule-swap-option-header';

        const titleEl = document.createElement('strong');
        titleEl.textContent = option.title;
        header.appendChild(titleEl);

        if (option.recommended) {
          const recBadge = document.createElement('span');
          recBadge.className = 'badge badge-info';
          recBadge.textContent = 'Empfohlen';
          header.appendChild(recBadge);
        }

        const descEl = document.createElement('span');
        descEl.className = 'schedule-swap-option-desc text-muted';
        descEl.textContent = option.description;

        const previewBox = document.createElement('div');
        previewBox.className = 'schedule-swap-option-preview tabular-nums';

        const targetLine = document.createElement('div');
        targetLine.className = 'schedule-swap-option-line';
        targetLine.textContent = option.targetPreviewLine;
        previewBox.appendChild(targetLine);

        if (option.sourcePreviewLine !== null) {
          const sourceLine = document.createElement('div');
          sourceLine.className = 'schedule-swap-option-line';
          sourceLine.textContent = option.sourcePreviewLine;
          previewBox.appendChild(sourceLine);
        }

        button.appendChild(header);
        button.appendChild(descEl);
        button.appendChild(previewBox);

        if (option.warningText !== null) {
          const warnEl = document.createElement('div');
          warnEl.className = option.disabled ? 'schedule-swap-option-warning is-error' : 'schedule-swap-option-warning';
          warnEl.textContent = option.warningText;
          button.appendChild(warnEl);
        }

        button.addEventListener('click', () => {
          const cb = this.activeOnSelect;
          this.close();
          if (cb) {
            cb(option.mode);
          }
        });

        this.optionsContainer.appendChild(button);
      }
    }

    if (!this.dialog.open) {
      this.dialog.showModal();
    }
  }

  public close(): void {
    this.activeOnSelect = null;
    if (this.dialog.open) {
      this.dialog.close();
    }
  }
}
