export interface ShiftTypeAutofillData {
  name: string;
  startTime: string;
  endTime: string;
}

export interface StaffingRuleAutofillResult {
  name: string;
  nameAutofilled: boolean;
  startTime: string | null;
  endTime: string | null;
}

export function shouldShowAreaSelect(scopeMode: string): boolean {
  return scopeMode === 'area';
}

export function resolveStaffingRuleAutofill(
  shiftType: ShiftTypeAutofillData | null,
  currentName: string,
  wasNameAutofilled: boolean
): StaffingRuleAutofillResult {
  if (shiftType === null) {
    return {
      name: currentName,
      nameAutofilled: false,
      startTime: null,
      endTime: null,
    };
  }

  const trimmedCurrent = currentName.trim();
  const shouldReplaceName = trimmedCurrent === '' || wasNameAutofilled;

  return {
    name: shouldReplaceName ? shiftType.name : currentName,
    nameAutofilled: shouldReplaceName,
    startTime: shiftType.startTime,
    endTime: shiftType.endTime,
  };
}

function readSelectedShiftTypeData(select: HTMLSelectElement): ShiftTypeAutofillData | null {
  const option = select.selectedOptions[0];
  if (!option || option.value.trim() === '') {
    return null;
  }

  const name = option.dataset.stName?.trim() ?? '';
  const startTime = option.dataset.stStart?.trim() ?? '';
  const endTime = option.dataset.stEnd?.trim() ?? '';
  if (name === '' && startTime === '' && endTime === '') {
    return null;
  }

  return { name, startTime, endTime };
}

function syncScopeVisibility(form: HTMLFormElement): void {
  const scopeSelect = form.querySelector<HTMLSelectElement>('[data-scope-mode-select]');
  const areaWrap = form.querySelector<HTMLElement>('[data-area-select-wrap]');
  const areaSelect = form.querySelector<HTMLSelectElement>('[data-area-select]');
  if (!scopeSelect || !areaWrap || !areaSelect) {
    return;
  }

  const showArea = shouldShowAreaSelect(scopeSelect.value);
  areaWrap.hidden = !showArea;
  areaSelect.disabled = !showArea;
  areaSelect.required = showArea;
  if (!showArea) {
    areaSelect.value = '';
  }
}

export function initStaffingRuleForms(): void {
  const forms = document.querySelectorAll<HTMLFormElement>('[data-staffing-rule-form]');
  for (const form of forms) {
    const scopeSelect = form.querySelector<HTMLSelectElement>('[data-scope-mode-select]');
    const shiftTypeSelect = form.querySelector<HTMLSelectElement>('[data-shift-type-select]');
    const nameInput = form.querySelector<HTMLInputElement>('[data-rule-name-input]');
    const startInput = form.querySelector<HTMLInputElement>('[data-rule-start-input]');
    const endInput = form.querySelector<HTMLInputElement>('[data-rule-end-input]');

    syncScopeVisibility(form);

    scopeSelect?.addEventListener('change', () => {
      syncScopeVisibility(form);
    });

    nameInput?.addEventListener('input', () => {
      nameInput.dataset.autofilled = 'false';
    });

    shiftTypeSelect?.addEventListener('change', () => {
      const shiftType = readSelectedShiftTypeData(shiftTypeSelect);
      const result = resolveStaffingRuleAutofill(
        shiftType,
        nameInput?.value ?? '',
        nameInput?.dataset.autofilled === 'true'
      );

      if (nameInput && shiftType !== null) {
        nameInput.value = result.name;
        nameInput.dataset.autofilled = result.nameAutofilled ? 'true' : 'false';
      }

      if (startInput && result.startTime !== null) {
        startInput.value = result.startTime;
      }

      if (endInput && result.endTime !== null) {
        endInput.value = result.endTime;
      }

      form.dispatchEvent(new Event('input', { bubbles: true }));
    });

    form.addEventListener('automation:form-reset', () => {
      if (nameInput) {
        nameInput.dataset.autofilled = 'false';
      }
      syncScopeVisibility(form);
    });

    form.addEventListener('row-dialog:populated', () => {
      if (nameInput) {
        nameInput.dataset.autofilled = 'false';
      }
      syncScopeVisibility(form);
    });
  }
}
