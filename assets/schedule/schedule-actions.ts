import { buildLocalDraftStorageKey, clearLocalDraft } from './local-draft-recovery.ts';
import { normalizeTimeInput } from './time-input.ts';
import { clearPersistedUndoHistory } from './undo-history.ts';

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
  netFormatted: string;
  breakMinutes: string;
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
    netFormatted: checkbox.dataset.netFormatted ?? '',
    breakMinutes: checkbox.dataset.breakMinutes ?? '',
  };
}

function parseHhMmToMinutes(value: string): number | null {
  const match = /^(\d{1,2}):(\d{2})$/.exec(value.trim());
  if (!match) {
    return null;
  }
  const hours = Number.parseInt(match[1] ?? '', 10);
  const minutes = Number.parseInt(match[2] ?? '', 10);
  if (Number.isNaN(hours) || Number.isNaN(minutes) || minutes < 0 || minutes > 59) {
    return null;
  }
  return hours * 60 + minutes;
}

function blockDurationMinutes(start: string, end: string): number {
  const s = parseHhMmToMinutes(start);
  const e = parseHhMmToMinutes(end);
  if (s === null || e === null || e <= s) {
    return 0;
  }
  return e - s;
}

function computeNetMinutes(shift: SelectedShift): number {
  const parsedNet = parseHhMmToMinutes(shift.netFormatted);
  if (parsedNet !== null && parsedNet > 0) {
    return parsedNet;
  }

  const gross =
    blockDurationMinutes(shift.block1Start, shift.block1End) + blockDurationMinutes(shift.block2Start, shift.block2End);

  const explicitBreak = Number.parseInt(shift.breakMinutes, 10);
  if (!Number.isNaN(explicitBreak) && explicitBreak >= 0 && shift.breakMinutes.trim() !== '') {
    return Math.max(0, gross - explicitBreak);
  }

  // Fallback statutory ArbZG break deduction when colleague metrics are hidden in employee view
  let statutoryBreak = 0;
  if (gross > 540) {
    statutoryBreak = Math.min(45, 30 + (gross - 540));
  } else if (gross > 360) {
    statutoryBreak = Math.min(30, gross - 360);
  }
  return Math.max(0, gross - statutoryBreak);
}

function formatDurationHours(minutes: number): string {
  const safe = Math.max(0, Math.round(minutes));
  const h = Math.floor(safe / 60);
  const m = safe % 60;
  return `${String(h).padStart(2, '0')}:${String(m).padStart(2, '0')} h`;
}

function formatShiftBlocksText(shift: SelectedShift): string {
  const base = `${shift.block1Start}-${shift.block1End}`;
  if (shift.block2Start !== '' && shift.block2End !== '') {
    return `${base} + ${shift.block2Start}-${shift.block2End}`;
  }
  return base;
}

function collectLiveWarningsFromDom(root: HTMLElement): string[] {
  const panel = root.querySelector<HTMLElement>('[data-live-warning-panel]');
  if (!panel || panel.dataset.warningState === 'ok') {
    return [];
  }

  const summaries = Array.from(panel.querySelectorAll<HTMLElement>('[data-live-warning-summary]'))
    .map((el) => (el.dataset.liveWarningSummary ?? '').trim())
    .filter((text) => text !== '');
  if (summaries.length > 0) {
    return summaries;
  }

  const list = root.querySelector<HTMLUListElement>('[data-coverage-warning-list]');
  if (!list || list.hidden) {
    return [];
  }
  const items = Array.from(list.querySelectorAll<HTMLLIElement>('li'));
  return items.map((li) => (li.textContent ?? '').trim()).filter((text) => text !== '');
}

function initSchedulePublishDialog(root: HTMLElement): void {
  const publishTrigger = root.querySelector<HTMLButtonElement>('[data-schedule-publish-open]');
  const publishDialogEl = document.getElementById('schedule-publish-dialog');
  const publishDialog = publishDialogEl instanceof HTMLDialogElement ? publishDialogEl : null;

  if (!publishTrigger || !publishDialog) {
    return;
  }

  const warningsDialogEl = document.getElementById('schedule-publish-warnings-dialog');
  const warningsDialog = warningsDialogEl instanceof HTMLDialogElement ? warningsDialogEl : null;
  const warningsListEl = warningsDialog?.querySelector<HTMLUListElement>('[data-publish-warnings-list]') ?? null;
  const warningsConfirmBtn =
    warningsDialog?.querySelector<HTMLButtonElement>('[data-publish-warnings-confirm]') ?? null;

  const unsavedWarning = publishDialog.querySelector<HTMLElement>('[data-publish-unsaved-warning]');
  const confirmWarningsInput = publishDialog.querySelector<HTMLInputElement>('[data-publish-confirm-warnings-input]');
  const publishForm = publishDialog.querySelector<HTMLFormElement>('form');

  const openPublishDialog = (confirmedWarnings: boolean): void => {
    const statusPill = root.querySelector<HTMLElement>('[data-save-status]');
    const hasUnsaved = statusPill?.dataset.state === 'unsaved';

    if (unsavedWarning) {
      unsavedWarning.hidden = !hasUnsaved;
    }
    if (confirmWarningsInput) {
      confirmWarningsInput.value = confirmedWarnings ? '1' : '0';
    }

    if (!publishDialog.open) {
      publishDialog.showModal();
    }
  };

  publishTrigger.addEventListener('click', () => {
    const activeWarnings = collectLiveWarningsFromDom(root);
    if (activeWarnings.length > 0 && warningsDialog && warningsListEl) {
      warningsListEl.replaceChildren(
        ...activeWarnings.map((warningText) => {
          const li = document.createElement('li');
          li.textContent = warningText;
          return li;
        })
      );
      if (!warningsDialog.open) {
        warningsDialog.showModal();
      }
      return;
    }

    openPublishDialog(false);
  });

  if (warningsConfirmBtn && warningsDialog) {
    warningsConfirmBtn.addEventListener('click', () => {
      warningsDialog.close();
      openPublishDialog(true);
    });
  }

  if (publishForm) {
    publishForm.addEventListener('submit', () => {
      root.dataset.submitting = '1';
      const facilityId = root.dataset.facilityId ?? '';
      const year = root.dataset.year ?? '';
      const week = root.dataset.week ?? '';
      const userKey = root.dataset.userKey ?? '';
      if (facilityId !== '' && year !== '' && week !== '') {
        clearPersistedUndoHistory(`schedule_undo:${facilityId}:${year}:${week}`, window.sessionStorage);
        if (userKey !== '') {
          clearLocalDraft(window.localStorage, buildLocalDraftStorageKey(userKey, facilityId, year, week));
        }
      }
    });
  }
}

function initScheduleActionsMenu(root: HTMLElement): void {
  const menu = root.querySelector<HTMLDetailsElement>('[data-schedule-actions-menu]');
  if (!menu) {
    return;
  }

  const trigger = menu.querySelector<HTMLElement>('[data-schedule-actions-trigger]');

  const syncAriaExpanded = (): void => {
    if (trigger) {
      trigger.setAttribute('aria-expanded', menu.open ? 'true' : 'false');
    }
  };

  menu.addEventListener('toggle', syncAriaExpanded);
  syncAriaExpanded();

  document.addEventListener('click', (event: MouseEvent) => {
    if (!menu.open) {
      return;
    }
    const target = event.target;
    if (target instanceof Node && !menu.contains(target)) {
      menu.open = false;
    }
  });

  document.addEventListener('keydown', (event: KeyboardEvent) => {
    if (event.key !== 'Escape' || !menu.open) {
      return;
    }
    event.preventDefault();
    menu.open = false;
    trigger?.focus();
  });

  const legendJump = menu.querySelector<HTMLAnchorElement>('[data-schedule-legend-jump]');
  if (legendJump) {
    legendJump.addEventListener('click', (event: MouseEvent) => {
      const legendEl = document.getElementById('schedule-legend');
      if (legendEl instanceof HTMLDetailsElement) {
        event.preventDefault();
        legendEl.open = true;
        menu.open = false;
        legendEl.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    });
  }

  const printTrigger = menu.querySelector<HTMLButtonElement>('[data-print-trigger]');
  if (printTrigger) {
    printTrigger.addEventListener('click', () => {
      menu.open = false;
    });
  }
}

export function initScheduleActions(root: HTMLElement): void {
  initScheduleActionsMenu(root);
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
    const unequalPanel = swapDialog.querySelector<HTMLElement>('[data-swap-unequal-panel]');
    const deltaNoticeEl = swapDialog.querySelector<HTMLElement>('[data-swap-delta-notice]');
    const adjustToggle = swapDialog.querySelector<HTMLInputElement>('[data-swap-adjust-toggle]');
    const adjustFields = swapDialog.querySelector<HTMLElement>('[data-swap-adjust-fields]');
    const proposedInputs = Array.from(swapDialog.querySelectorAll<HTMLInputElement>('[data-swap-proposed]'));

    const syncAdjustFieldsVisibility = (): void => {
      const enabled = Boolean(adjustToggle?.checked) && Boolean(unequalPanel && !unequalPanel.hidden);
      if (adjustFields) {
        adjustFields.hidden = !enabled;
      }
      for (const input of proposedInputs) {
        input.disabled = !enabled;
        input.required = enabled;
      }
    };

    if (adjustToggle) {
      adjustToggle.addEventListener('change', syncAdjustFieldsVisibility);
    }

    swapButton.addEventListener('click', () => {
      const selected = getSelectedShifts();
      const own = selected.find((item) => item.isOwn);
      const colleague = selected.find((item) => !item.isOwn);
      if (!own || !colleague) {
        return;
      }

      const ownNet = computeNetMinutes(own);
      const colleagueNet = computeNetMinutes(colleague);
      const deltaMinutes = Math.abs(ownNet - colleagueNet);

      const summaryEl = swapDialog.querySelector<HTMLElement>('[data-swap-summary]');
      if (summaryEl) {
        summaryEl.textContent =
          deltaMinutes === 0
            ? 'Beide Schichten haben die gleiche Dauer - direkter 1-Klick-Tausch.'
            : 'Die ausgewaehlten Schichten sind unterschiedlich lang. Sie koennen die Zeiten optional anpassen.';
      }

      const setText = (selector: string, value: string): void => {
        const el = swapDialog.querySelector<HTMLElement>(selector);
        if (el) {
          el.textContent = value;
        }
      };

      setText('[data-swap-own-date]', own.dateLabel);
      setText('[data-swap-own-time]', formatShiftBlocksText(own));
      setText('[data-swap-own-duration]', `Netto: ${formatDurationHours(ownNet)}`);

      setText('[data-swap-partner-heading]', `Dienst von ${colleague.staffName}`);
      setText('[data-swap-partner-date]', colleague.dateLabel);
      setText('[data-swap-partner-time]', formatShiftBlocksText(colleague));
      setText('[data-swap-partner-duration]', `Netto: ${formatDurationHours(colleagueNet)}`);

      setText('[data-swap-own-label]', own.dateLabel);
      setText('[data-swap-partner-label]', `${colleague.staffName} am ${colleague.dateLabel}`);

      const setField = (name: string, value: string): void => {
        const el = swapDialog.querySelector<HTMLInputElement>(`[data-swap-field="${name}"]`);
        if (el) {
          el.value = value;
        }
      };

      const setProposed = (name: string, value: string): void => {
        const el = swapDialog.querySelector<HTMLInputElement>(`[data-swap-proposed="${name}"]`);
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

      if (deltaMinutes > 0) {
        if (unequalPanel) {
          unequalPanel.hidden = false;
        }
        if (deltaNoticeEl) {
          deltaNoticeEl.textContent = `Unterschiedliche Schichtdauer (Differenz: ${formatDurationHours(deltaMinutes)}) - Zeiten koennen optional fuer den Tausch angepasst werden.`;
        }
        setProposed('initiatorStart', colleague.block1Start);
        setProposed('initiatorEnd', colleague.block1End);
        setProposed('partnerStart', own.block1Start);
        setProposed('partnerEnd', own.block1End);
        if (adjustToggle) {
          adjustToggle.checked = true;
        }
      } else {
        if (unequalPanel) {
          unequalPanel.hidden = true;
        }
        if (adjustToggle) {
          adjustToggle.checked = false;
        }
        setProposed('initiatorStart', '');
        setProposed('initiatorEnd', '');
        setProposed('partnerStart', '');
        setProposed('partnerEnd', '');
      }

      syncAdjustFieldsVisibility();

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
