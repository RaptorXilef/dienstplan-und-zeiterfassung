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
      const isOverride = modeSelect.value === 'override';
      overrideContainer.hidden = !isOverride;
      const controls = overrideContainer.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
        'input, select, textarea'
      );
      for (const control of controls) {
        control.disabled = !isOverride;
      }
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
        (dayInput ?? monthSelect ?? modeSelect)?.dispatchEvent(new Event('change', { bubbles: true }));
      });
    }
  }

  initFacilitySettingsProgressiveDisclosure();
}

function initFacilitySettingsProgressiveDisclosure(): void {
  const syncRetentionCallbacks: Array<() => void> = [];

  const unlimitedCheckboxes = document.querySelectorAll<HTMLInputElement>('[data-kiosk-retention-unlimited]');
  for (const checkbox of unlimitedCheckboxes) {
    const wrapper = checkbox.closest<HTMLElement>('[data-kiosk-retention-group]');
    const daysWrap = wrapper?.querySelector<HTMLElement>('[data-kiosk-retention-days-wrap]') ?? null;
    const daysInput = daysWrap?.querySelector<HTMLInputElement>('input') ?? null;

    if (!daysWrap) {
      continue;
    }

    const syncRetention = (): void => {
      const unlimited = checkbox.checked;
      daysWrap.hidden = unlimited;
      if (daysInput) {
        daysInput.disabled = unlimited || checkbox.disabled;
      }
    };

    syncRetentionCallbacks.push(syncRetention);
    checkbox.addEventListener('change', syncRetention);
    syncRetention();
  }

  const masterToggles = document.querySelectorAll<HTMLInputElement>('[data-time-tracking-master-toggle]');
  for (const toggle of masterToggles) {
    const scope = toggle.closest('form') ?? document;
    const dependentBlocks = Array.from(scope.querySelectorAll<HTMLElement>('[data-time-tracking-dependent]'));
    if (dependentBlocks.length === 0) {
      continue;
    }

    const syncMaster = (): void => {
      const enabled = toggle.checked;
      for (const block of dependentBlocks) {
        block.hidden = !enabled;
        const controls = block.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
          'input, select, textarea'
        );
        for (const control of controls) {
          if (!enabled) {
            if (control.required) {
              control.dataset.wasRequired = '1';
              control.required = false;
            }
            if (control.disabled) {
              control.dataset.wasDisabled = '1';
            } else {
              control.disabled = true;
            }
          } else {
            if (control.dataset.wasRequired === '1') {
              control.required = true;
            }
            if (control.dataset.wasDisabled === '1') {
              delete control.dataset.wasDisabled;
            } else {
              control.disabled = false;
            }
          }
        }
      }
      for (const syncRetention of syncRetentionCallbacks) {
        syncRetention();
      }
    };

    toggle.addEventListener('change', syncMaster);
    syncMaster();
  }
}
