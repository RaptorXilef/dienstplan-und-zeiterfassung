export function initCutoffControls(): void {
  const groups = document.querySelectorAll<HTMLElement>('[data-cutoff-group]');
  for (const group of groups) {
    const modeSelect = group.querySelector<HTMLSelectElement>('[data-cutoff-mode-select]');
    const overrideContainer = group.querySelector<HTMLElement>('[data-cutoff-override-fields]');
    const dayInput = group.querySelector<HTMLInputElement>('[data-cutoff-day]');
    const monthSelect = group.querySelector<HTMLSelectElement>('[data-cutoff-month]');

    const syncVisibility = (): void => {
      if (!modeSelect || !overrideContainer) {
        return;
      }
      overrideContainer.hidden = modeSelect.value !== 'override';
    };

    if (modeSelect) {
      syncVisibility();
      modeSelect.addEventListener('change', syncVisibility);
    }

    const presetButtons = group.querySelectorAll<HTMLButtonElement>(
      '[data-cutoff-preset-day][data-cutoff-preset-month]'
    );
    for (const button of presetButtons) {
      button.addEventListener('click', () => {
        const presetDay = button.dataset.cutoffPresetDay ?? '';
        const presetMonth = button.dataset.cutoffPresetMonth ?? '';
        if (dayInput && presetDay !== '') {
          dayInput.value = presetDay;
        }
        if (monthSelect && presetMonth !== '') {
          monthSelect.value = presetMonth;
        }
        if (modeSelect && modeSelect.value !== 'override') {
          modeSelect.value = 'override';
          syncVisibility();
        }
      });
    }
  }
}
