function padTwo(value: number): string {
  return String(Math.max(0, Math.floor(value))).padStart(2, '0');
}

function formatClockTime(date: Date): string {
  return `${padTwo(date.getHours())}:${padTwo(date.getMinutes())}:${padTwo(date.getSeconds())}`;
}

function formatDurationSeconds(totalSeconds: number): string {
  const safe = Math.max(0, Math.floor(totalSeconds));
  const hours = Math.floor(safe / 3600);
  const minutes = Math.floor((safe % 3600) / 60);
  const seconds = safe % 60;

  return `${padTwo(hours)}:${padTwo(minutes)}:${padTwo(seconds)}`;
}

function initLiveClock(clockRoot: HTMLElement): void {
  const displayEl = clockRoot.querySelector<HTMLElement>('[data-live-clock]');
  const elapsedEl = clockRoot.querySelector<HTMLElement>('[data-elapsed-timer]');
  const serverNowRaw = clockRoot.dataset.serverNow;
  const activeSinceRaw = clockRoot.dataset.activeSince;

  const serverNowMs = serverNowRaw ? Date.parse(serverNowRaw) : Number.NaN;
  const offsetMs = Number.isNaN(serverNowMs) ? 0 : serverNowMs - Date.now();
  const activeSinceMs = activeSinceRaw ? Date.parse(activeSinceRaw) : Number.NaN;

  const render = (): void => {
    const nowMs = Date.now() + offsetMs;
    if (displayEl) {
      displayEl.textContent = formatClockTime(new Date(nowMs));
    }
    if (elapsedEl && !Number.isNaN(activeSinceMs)) {
      const elapsedSeconds = (nowMs - activeSinceMs) / 1000;
      elapsedEl.textContent = formatDurationSeconds(elapsedSeconds);
    }
  };

  render();
  window.setInterval(render, 1000);
}

function initDisputeDialog(): void {
  const dialog = document.getElementById('employee-dispute-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const form = dialog.querySelector<HTMLFormElement>('[data-dispute-form]');
  const tokenInput = dialog.querySelector<HTMLInputElement>('[data-dispute-token-input]');
  const dateLabel = dialog.querySelector<HTMLElement>('[data-dispute-date-label]');
  const noteInput = dialog.querySelector<HTMLTextAreaElement>('textarea[name="note"]');

  const triggers = document.querySelectorAll<HTMLElement>('[data-dispute-trigger]');
  for (const trigger of triggers) {
    trigger.addEventListener('click', () => {
      if (form && trigger.dataset.disputeAction) {
        form.action = trigger.dataset.disputeAction;
      }
      if (tokenInput) {
        tokenInput.value = trigger.dataset.disputeToken ?? '';
      }
      if (dateLabel) {
        dateLabel.textContent = trigger.dataset.disputeDate ?? '-';
      }
      if (noteInput) {
        noteInput.value = '';
      }
      if (!dialog.open) {
        dialog.showModal();
      }
    });
  }
}

function initRetroactiveEditDialog(): void {
  const dialog = document.getElementById('retroactive-edit-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const titleEl = dialog.querySelector<HTMLElement>('[data-retro-dialog-title]');
  const staffField = dialog.querySelector<HTMLSelectElement>('[data-retro-field="staffId"]');
  const dateField = dialog.querySelector<HTMLInputElement>('[data-retro-field="workDate"]');
  const b1StartField = dialog.querySelector<HTMLInputElement>('[data-retro-field="b1Start"]');
  const b1EndField = dialog.querySelector<HTMLInputElement>('[data-retro-field="b1End"]');
  const b2StartField = dialog.querySelector<HTMLInputElement>('[data-retro-field="b2Start"]');
  const b2EndField = dialog.querySelector<HTMLInputElement>('[data-retro-field="b2End"]');
  const breakField = dialog.querySelector<HTMLInputElement>('[data-retro-field="breakMinutes"]');
  const reasonField = dialog.querySelector<HTMLTextAreaElement>('[data-retro-field="reason"]');

  const triggers = document.querySelectorAll<HTMLElement>('[data-retro-edit-trigger]');
  for (const trigger of triggers) {
    trigger.addEventListener('click', () => {
      const mode = trigger.dataset.editMode ?? 'edit';
      if (titleEl) {
        titleEl.textContent =
          mode === 'create' ? 'Fehlenden Arbeitstag nachtragen' : 'Stempelzeit nachtraeglich korrigieren';
      }
      if (staffField) {
        staffField.value = trigger.dataset.editStaffId ?? '';
      }
      if (dateField) {
        dateField.value = trigger.dataset.editWorkDate ?? '';
      }
      if (b1StartField) {
        b1StartField.value = trigger.dataset.editB1Start ?? '';
      }
      if (b1EndField) {
        b1EndField.value = trigger.dataset.editB1End ?? '';
      }
      if (b2StartField) {
        b2StartField.value = trigger.dataset.editB2Start ?? '';
      }
      if (b2EndField) {
        b2EndField.value = trigger.dataset.editB2End ?? '';
      }
      if (breakField) {
        breakField.value = trigger.dataset.editBreak ?? '0';
      }
      if (reasonField) {
        reasonField.value = '';
      }
      if (!dialog.open) {
        dialog.showModal();
      }
    });
  }
}

function initCheckoutChoiceDialog(): void {
  const dialog = document.getElementById('tt-checkout-choice-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const reasonInput = dialog.querySelector<HTMLTextAreaElement>('[data-checkout-reason]');
  const spontaneousCheckbox = dialog.querySelector<HTMLInputElement>('[data-spontaneous-no-break]');
  const presetButtons = dialog.querySelectorAll<HTMLButtonElement>('[data-reason-preset]');

  for (const button of presetButtons) {
    button.addEventListener('click', () => {
      if (!reasonInput) {
        return;
      }
      const preset = button.dataset.reasonPreset ?? '';
      if (preset === '') {
        return;
      }
      reasonInput.value = preset;
      reasonInput.focus();
    });
  }

  if (spontaneousCheckbox && reasonInput) {
    const syncRequired = (): void => {
      reasonInput.required = spontaneousCheckbox.checked;
    };
    spontaneousCheckbox.addEventListener('change', syncRequired);
    syncRequired();
  }
}

export function initTimeTrackingUi(): void {
  const clockRoot = document.querySelector<HTMLElement>('[data-time-tracking-clock]');
  if (clockRoot) {
    initLiveClock(clockRoot);
  }
  initDisputeDialog();
  initRetroactiveEditDialog();
  initCheckoutChoiceDialog();
}
