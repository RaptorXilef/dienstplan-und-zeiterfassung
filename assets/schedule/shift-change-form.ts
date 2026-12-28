import { normalizeTimeInput } from './time-input.ts';

export interface CoveragePartnerState {
  visible: boolean;
  required: boolean;
}

export function resolveCoveragePartnerState(changeType: string): CoveragePartnerState {
  if (changeType === 'shift_adjustment') {
    return { visible: false, required: false };
  }
  if (changeType === 'sick_coverage') {
    return { visible: true, required: true };
  }
  return { visible: true, required: false };
}

export function shouldEnablePartnerWorkDate(crossDayChecked: boolean): boolean {
  return crossDayChecked;
}

export function initShiftChangeForms(): void {
  const swapForm = document.querySelector<HTMLFormElement>('[data-shift-swap-form]');
  if (swapForm) {
    const crossDayToggle = swapForm.querySelector<HTMLInputElement>('[data-swap-cross-day-toggle]');
    const partnerDateWrap = swapForm.querySelector<HTMLElement>('[data-swap-partner-date-wrap]');
    const partnerDateInput = swapForm.querySelector<HTMLInputElement>('#swap-partner-date');

    if (crossDayToggle && partnerDateWrap && partnerDateInput) {
      const syncPartnerDate = (): void => {
        const enabled = shouldEnablePartnerWorkDate(crossDayToggle.checked);
        partnerDateWrap.hidden = !enabled;
        partnerDateInput.disabled = !enabled;
        partnerDateInput.required = enabled;
        if (!enabled) {
          partnerDateInput.value = '';
        }
      };

      crossDayToggle.addEventListener('change', syncPartnerDate);
      syncPartnerDate();
    }

    const swapTimeInputs = swapForm.querySelectorAll<HTMLInputElement>('[data-time-input]');
    for (const input of swapTimeInputs) {
      input.addEventListener('blur', () => {
        input.value = normalizeTimeInput(input.value);
      });
    }
  }

  const coverageForm = document.querySelector<HTMLFormElement>('[data-shift-coverage-form]');
  if (coverageForm) {
    const typeSelect = coverageForm.querySelector<HTMLSelectElement>('#cov-type');
    const partnerWrap = coverageForm.querySelector<HTMLElement>('[data-cov-partner-wrap]');
    const partnerSelect = coverageForm.querySelector<HTMLSelectElement>('#cov-partner');

    if (typeSelect && partnerWrap && partnerSelect) {
      const syncCoveragePartner = (): void => {
        const state = resolveCoveragePartnerState(typeSelect.value);
        partnerWrap.hidden = !state.visible;
        partnerSelect.required = state.required;
        partnerSelect.disabled = !state.visible;
        if (!state.visible) {
          partnerSelect.value = '';
        }
      };

      typeSelect.addEventListener('change', syncCoveragePartner);
      syncCoveragePartner();
    }

    const covTimeInputs = coverageForm.querySelectorAll<HTMLInputElement>('[data-time-input]');
    for (const input of covTimeInputs) {
      input.addEventListener('blur', () => {
        input.value = normalizeTimeInput(input.value);
      });
    }
  }
}
