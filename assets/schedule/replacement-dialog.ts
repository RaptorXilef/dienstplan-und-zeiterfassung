import type { RankedReplacementCandidate, ReplacementSearchResult } from './replacement-finder.ts';

export interface OpenReplacementDialogParams {
  result: ReplacementSearchResult;
  onAssign: (candidate: RankedReplacementCandidate, clearSourceCell: boolean) => void;
}

const SLOT_LABELS: Record<'early' | 'core' | 'late', string> = {
  early: 'Frueh',
  core: 'Kern',
  late: 'Spaet',
};

export class ReplacementDialogController {
  private readonly dialog: HTMLDialogElement;
  private readonly summaryEl: HTMLElement | null;
  private readonly clearSourceWrap: HTMLElement | null;
  private readonly clearSourceCheckbox: HTMLInputElement | null;
  private readonly listContainer: HTMLElement | null;
  private readonly emptyBox: HTMLElement | null;
  private readonly emptyReasonEl: HTMLElement | null;
  private activeOnAssign: ((candidate: RankedReplacementCandidate, clearSourceCell: boolean) => void) | null = null;

  constructor(dialog: HTMLDialogElement) {
    this.dialog = dialog;
    this.summaryEl = dialog.querySelector<HTMLElement>('[data-replacement-summary]');
    this.clearSourceWrap = dialog.querySelector<HTMLElement>('[data-replacement-clear-source-wrap]');
    this.clearSourceCheckbox = dialog.querySelector<HTMLInputElement>('[data-replacement-clear-source]');
    this.listContainer = dialog.querySelector<HTMLElement>('[data-replacement-candidates]');
    this.emptyBox = dialog.querySelector<HTMLElement>('[data-replacement-empty]');
    this.emptyReasonEl = dialog.querySelector<HTMLElement>('[data-replacement-empty-reason]');

    const closeButtons = dialog.querySelectorAll<HTMLButtonElement>('[data-dialog-close]');
    for (const btn of closeButtons) {
      btn.addEventListener('click', () => {
        this.close();
      });
    }

    dialog.addEventListener('cancel', () => {
      this.activeOnAssign = null;
    });
  }

  public open(params: OpenReplacementDialogParams): void {
    const { result, onAssign } = params;
    const { target, candidates, excludedSummary } = result;
    this.activeOnAssign = onAssign;

    if (this.summaryEl) {
      const slotLabel = SLOT_LABELS[target.slotKind];
      const extraCount =
        (target.block2Start !== '' && target.block2End !== '' ? 1 : 0) + target.additionalBlocks.length;
      const extraSuffix = extraCount > 0 ? ` +${extraCount}` : '';
      this.summaryEl.textContent = `${target.dayLabel} - ${target.staffName} (${target.block1Start}-${target.block1End}${extraSuffix}, ${slotLabel})`;
    }

    if (this.clearSourceWrap && this.clearSourceCheckbox) {
      this.clearSourceWrap.hidden = target.isSourceLocked;
      this.clearSourceCheckbox.checked = !target.isSourceLocked;
    }

    if (this.listContainer) {
      this.listContainer.replaceChildren();
      this.listContainer.hidden = candidates.length === 0;

      for (const candidate of candidates) {
        const card = document.createElement('article');
        card.className = candidate.hasWarnings
          ? 'schedule-replacement-card schedule-replacement-card--warning'
          : 'schedule-replacement-card';

        const info = document.createElement('div');
        info.className = 'schedule-replacement-card-info';

        const head = document.createElement('div');
        head.className = 'schedule-replacement-card-head';

        const nameEl = document.createElement('strong');
        nameEl.textContent = candidate.displayName;
        head.appendChild(nameEl);

        if (candidate.areaName !== null && candidate.areaName !== '') {
          const areaBadge = document.createElement('span');
          areaBadge.className = 'badge';
          areaBadge.textContent = candidate.areaName;
          head.appendChild(areaBadge);
        }

        const chipsRow = document.createElement('div');
        chipsRow.className = 'schedule-replacement-chips tabular-nums';

        for (const reason of candidate.reasons) {
          const chip = document.createElement('span');
          chip.className =
            reason === 'Konfliktfrei'
              ? 'badge badge-success-soft'
              : reason === 'Gleicher Bereich'
                ? 'badge badge-info'
                : 'badge badge-muted';
          chip.textContent = reason;
          chipsRow.appendChild(chip);
        }

        info.append(head, chipsRow);

        for (const warningText of candidate.warnings) {
          const warnEl = document.createElement('div');
          warnEl.className = 'schedule-replacement-warning';
          warnEl.textContent = warningText;
          info.appendChild(warnEl);
        }

        const actionBtn = document.createElement('button');
        actionBtn.type = 'button';
        actionBtn.className = 'btn btn-primary schedule-replacement-apply-btn';
        actionBtn.dataset.replacementApplyStaffId = candidate.staffId;
        actionBtn.textContent = 'Uebernehmen';
        actionBtn.addEventListener('click', () => {
          const cb = this.activeOnAssign;
          const shouldClear = !target.isSourceLocked && (this.clearSourceCheckbox?.checked ?? true);
          this.close();
          if (cb) {
            cb(candidate, shouldClear);
          }
        });

        card.append(info, actionBtn);
        this.listContainer.appendChild(card);
      }
    }

    if (this.emptyBox) {
      this.emptyBox.hidden = candidates.length > 0;
    }
    if (this.emptyReasonEl && candidates.length === 0) {
      const parts: string[] = [];
      if (excludedSummary.alreadyWorking > 0) {
        parts.push(`${excludedSummary.alreadyWorking} bereits im Dienst`);
      }
      if (excludedSummary.locked > 0) {
        parts.push(`${excludedSummary.locked} abwesend/gesperrt`);
      }
      if (excludedSummary.ruleBlocked > 0) {
        parts.push(`${excludedSummary.ruleBlocked} durch Planungsprofil ausgeschlossen`);
      }
      if (excludedSummary.restViolation > 0) {
        parts.push(`${excludedSummary.restViolation} wegen Ruhezeit (< 11h / < 12h) ausgeschlossen`);
      }
      this.emptyReasonEl.textContent =
        parts.length > 0
          ? `Geprueft (${excludedSummary.totalChecked}): ${parts.join(', ')}.`
          : 'Keine weiteren bearbeitbaren Mitarbeitenden fuer diesen Tag vorhanden.';
    }

    if (!this.dialog.open) {
      this.dialog.showModal();
    }
  }

  public close(): void {
    this.activeOnAssign = null;
    if (this.dialog.open) {
      this.dialog.close();
    }
  }
}
