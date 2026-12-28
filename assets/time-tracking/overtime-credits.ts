const OTHER_PRESET = 'sonstiges';

function isOtherPreset(value: string): boolean {
  return value.trim().toLowerCase() === OTHER_PRESET;
}

function initGrantForm(form: HTMLFormElement): void {
  const presetInput = form.querySelector<HTMLInputElement>('[data-overtime-credit-preset-input]');
  const presetButtons = Array.from(form.querySelectorAll<HTMLButtonElement>('[data-overtime-credit-preset]'));
  const customWrap = form.querySelector<HTMLElement>('[data-overtime-credit-custom-wrap]');
  const customTextarea = form.querySelector<HTMLTextAreaElement>('[data-overtime-credit-custom-note]');

  const syncCustomVisibility = (selectedPreset: string, shouldFocus: boolean): void => {
    const showCustom = isOtherPreset(selectedPreset);
    if (customWrap) {
      customWrap.hidden = !showCustom;
    }
    if (customTextarea) {
      customTextarea.required = showCustom;
      if (!showCustom) {
        customTextarea.value = '';
      } else if (shouldFocus) {
        customTextarea.focus();
      }
    }
  };

  for (const button of presetButtons) {
    button.addEventListener('click', () => {
      const value = button.dataset.overtimeCreditPreset ?? '';
      if (presetInput) {
        presetInput.value = value;
        presetInput.dispatchEvent(new Event('change', { bubbles: true }));
      }
      for (const candidate of presetButtons) {
        const isSelected = candidate === button;
        candidate.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
        candidate.classList.toggle('is-selected', isSelected);
      }
      syncCustomVisibility(value, true);
    });
  }

  syncCustomVisibility(presetInput?.value ?? '', false);
}

function initRevokeDialog(): void {
  const dialog = document.getElementById('overtime-credit-revoke-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const form = dialog.querySelector<HTMLFormElement>('[data-revoke-credit-form]');
  const staffLabel = dialog.querySelector<HTMLElement>('[data-revoke-staff-label]');
  const dateLabel = dialog.querySelector<HTMLElement>('[data-revoke-date-label]');
  const durationLabel = dialog.querySelector<HTMLElement>('[data-revoke-duration-label]');
  const reasonInput = dialog.querySelector<HTMLTextAreaElement>('[data-revoke-reason-input]');

  const triggers = document.querySelectorAll<HTMLElement>('[data-revoke-credit-trigger]');
  for (const trigger of triggers) {
    trigger.addEventListener('click', () => {
      if (form && trigger.dataset.revokeAction) {
        form.action = trigger.dataset.revokeAction;
      }
      if (staffLabel) {
        staffLabel.textContent = trigger.dataset.revokeStaff ?? '-';
      }
      if (dateLabel) {
        dateLabel.textContent = trigger.dataset.revokeDate ?? '-';
      }
      if (durationLabel) {
        durationLabel.textContent = trigger.dataset.revokeDuration ?? '-';
      }
      if (reasonInput) {
        reasonInput.value = '';
      }
      if (!dialog.open) {
        dialog.showModal();
      }
      reasonInput?.focus();
    });
  }
}

export function initOvertimeCreditsUi(): void {
  for (const form of document.querySelectorAll<HTMLFormElement>('[data-overtime-credit-form]')) {
    initGrantForm(form);
  }
  initRevokeDialog();
}
