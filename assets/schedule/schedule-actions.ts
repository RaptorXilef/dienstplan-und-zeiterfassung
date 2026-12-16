import { normalizeTimeInput } from './time-input.ts';

interface SelectedShift {
  staffId: string;
  staffName: string;
  isOwn: boolean;
  dateIso: string;
  dateLabel: string;
  block1Start: string;
  block1End: string;
  block2Start: string;
  block2End: string;
}

function readSelection(checkbox: HTMLInputElement): SelectedShift {
  return {
    staffId: checkbox.dataset.staffId ?? '',
    staffName: checkbox.dataset.staffName ?? '',
    isOwn: checkbox.dataset.isOwn === '1',
    dateIso: checkbox.dataset.dateIso ?? '',
    dateLabel: checkbox.dataset.dateLabel ?? '',
    block1Start: checkbox.dataset.block1Start ?? '',
    block1End: checkbox.dataset.block1End ?? '',
    block2Start: checkbox.dataset.block2Start ?? '',
    block2End: checkbox.dataset.block2End ?? '',
  };
}

function initSchedulePublishDialog(root: HTMLElement): void {
  const publishTrigger = root.querySelector<HTMLButtonElement>('[data-schedule-publish-open]');
  const publishDialogEl = document.getElementById('schedule-publish-dialog');
  const publishDialog = publishDialogEl instanceof HTMLDialogElement ? publishDialogEl : null;

  if (!publishTrigger || !publishDialog) {
    return;
  }

  const unsavedWarning = publishDialog.querySelector<HTMLElement>('[data-publish-unsaved-warning]');

  publishTrigger.addEventListener('click', () => {
    const statusPill = root.querySelector<HTMLElement>('[data-save-status]');
    const hasUnsaved = statusPill?.dataset.state === 'unsaved';

    if (unsavedWarning) {
      unsavedWarning.hidden = !hasUnsaved;
    }

    if (!publishDialog.open) {
      publishDialog.showModal();
    }
  });
}

export function initScheduleActions(root: HTMLElement): void {
  initSchedulePublishDialog(root);

  const bar = root.querySelector<HTMLElement>('[data-shift-actions-bar]');
  if (!bar) {
    return;
  }

  const checkboxes = Array.from(root.querySelectorAll<HTMLInputElement>('[data-shift-select]'));
  const statusEl = bar.querySelector<HTMLElement>('[data-shift-actions-status]');
  const swapButton = bar.querySelector<HTMLButtonElement>('[data-shift-swap-open]');
  const adjustButton = bar.querySelector<HTMLButtonElement>('[data-shift-adjust-open]');
  const clearButton = bar.querySelector<HTMLButtonElement>('[data-shift-select-clear]');

  const swapDialogEl = document.getElementById('direct-shift-swap-dialog');
  const swapDialog = swapDialogEl instanceof HTMLDialogElement ? swapDialogEl : null;

  const adjustDialogEl = document.getElementById('direct-shift-adjust-dialog');
  const adjustDialog = adjustDialogEl instanceof HTMLDialogElement ? adjustDialogEl : null;

  function getSelectedShifts(): SelectedShift[] {
    return checkboxes.filter((cb) => cb.checked).map(readSelection);
  }

  function updateToolbar(): void {
    const selected = getSelectedShifts();
    const ownShifts = selected.filter((item) => item.isOwn);
    const colleagueShifts = selected.filter((item) => !item.isOwn);

    const canSwap = ownShifts.length === 1 && colleagueShifts.length === 1 && selected.length === 2;
    const canAdjust = ownShifts.length === 1 && selected.length === 1;

    if (swapButton) {
      swapButton.disabled = !canSwap;
    }
    if (adjustButton) {
      adjustButton.disabled = !canAdjust;
    }
    if (clearButton) {
      clearButton.hidden = selected.length === 0;
    }

    if (!statusEl) {
      return;
    }

    if (selected.length === 0) {
      statusEl.textContent =
        'Waehlen Sie eine eigene Schicht fuer "Zeit anpassen" oder eine eigene + eine Kollegen-Schicht fuer "Tauschen".';
      return;
    }

    if (canAdjust && ownShifts[0]) {
      const own = ownShifts[0];
      statusEl.textContent = `1 eigene Schicht ausgewaehlt (${own.dateLabel}, ${own.block1Start}-${own.block1End}) - "Zeit anpassen" bereit oder weitere Kollegen-Schicht zum Tauschen waehlen.`;
      return;
    }

    if (canSwap && ownShifts[0] && colleagueShifts[0]) {
      const own = ownShifts[0];
      const colleague = colleagueShifts[0];
      statusEl.textContent = `Tausch bereit: ${own.dateLabel} (${own.block1Start}-${own.block1End}) <-> ${colleague.staffName} ${colleague.dateLabel} (${colleague.block1Start}-${colleague.block1End}).`;
      return;
    }

    statusEl.textContent =
      'Bitte genau 1 eigene Schicht fuer "Zeit anpassen" oder 1 eigene + 1 Kollegen-Schicht fuer "Tauschen" auswaehlen.';
  }

  for (const checkbox of checkboxes) {
    checkbox.addEventListener('change', () => {
      updateToolbar();
    });
  }

  if (clearButton) {
    clearButton.addEventListener('click', () => {
      for (const checkbox of checkboxes) {
        checkbox.checked = false;
      }
      updateToolbar();
    });
  }

  if (swapButton && swapDialog) {
    const timeInputs = swapDialog.querySelectorAll<HTMLInputElement>(
      '[data-swap-field="initiatorBlock1Start"], [data-swap-field="initiatorBlock1End"], [data-swap-field="partnerBlock1Start"], [data-swap-field="partnerBlock1End"]'
    );
    for (const input of timeInputs) {
      input.addEventListener('blur', () => {
        input.value = normalizeTimeInput(input.value);
      });
    }

    swapButton.addEventListener('click', () => {
      const selected = getSelectedShifts();
      const own = selected.find((item) => item.isOwn);
      const colleague = selected.find((item) => !item.isOwn);
      if (!own || !colleague) {
        return;
      }

      const summaryEl = swapDialog.querySelector<HTMLElement>('[data-swap-summary]');
      if (summaryEl) {
        summaryEl.textContent = `Aktuell: Sie am ${own.dateLabel} (${own.block1Start}-${own.block1End}) | ${colleague.staffName} am ${colleague.dateLabel} (${colleague.block1Start}-${colleague.block1End}).`;
      }

      const ownLabelEl = swapDialog.querySelector<HTMLElement>('[data-swap-own-label]');
      if (ownLabelEl) {
        ownLabelEl.textContent = own.dateLabel;
      }

      const partnerLabelEl = swapDialog.querySelector<HTMLElement>('[data-swap-partner-label]');
      if (partnerLabelEl) {
        partnerLabelEl.textContent = `${colleague.staffName}, ${colleague.dateLabel}`;
      }

      const setField = (name: string, value: string): void => {
        const el = swapDialog.querySelector<HTMLInputElement>(`[data-swap-field="${name}"]`);
        if (el) {
          el.value = value;
        }
      };

      setField('partnerStaffId', colleague.staffId);
      setField('workDate', own.dateIso);
      setField('partnerWorkDate', colleague.dateIso);
      setField('initiatorBlock1Start', colleague.block1Start);
      setField('initiatorBlock1End', colleague.block1End);
      setField('partnerBlock1Start', own.block1Start);
      setField('partnerBlock1End', own.block1End);

      if (!swapDialog.open) {
        swapDialog.showModal();
      }
    });
  }

  if (adjustButton && adjustDialog) {
    const timeInputs = adjustDialog.querySelectorAll<HTMLInputElement>(
      '[data-adjust-field="block1Start"], [data-adjust-field="block1End"], [data-adjust-field="block2Start"], [data-adjust-field="block2End"]'
    );
    for (const input of timeInputs) {
      input.addEventListener('blur', () => {
        input.value = normalizeTimeInput(input.value);
      });
    }

    adjustButton.addEventListener('click', () => {
      const selected = getSelectedShifts();
      const own = selected.find((item) => item.isOwn);
      if (!own || selected.length !== 1) {
        return;
      }

      const summaryEl = adjustDialog.querySelector<HTMLElement>('[data-adjust-summary]');
      if (summaryEl) {
        summaryEl.textContent = `Aktuell geplant am ${own.dateLabel}: ${own.block1Start}-${own.block1End}. Der Antrag wird an Dienstplaner/Leitung zur Bestaetigung gesendet.`;
      }

      const setField = (name: string, value: string): void => {
        const el = adjustDialog.querySelector<HTMLInputElement>(`[data-adjust-field="${name}"]`);
        if (el) {
          el.value = value;
        }
      };

      setField('workDate', own.dateIso);
      setField('block1Start', own.block1Start);
      setField('block1End', own.block1End);
      setField('block2Start', own.block2Start);
      setField('block2End', own.block2End);

      if (!adjustDialog.open) {
        adjustDialog.showModal();
      }
    });
  }

  updateToolbar();
}
