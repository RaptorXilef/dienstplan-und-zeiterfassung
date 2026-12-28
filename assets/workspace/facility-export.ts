import { wirePasswordFieldHelpers } from '../identity/email-mode-helper.ts';

export function initFacilityExportForm(form: HTMLFormElement): void {
  const modeRadios = form.querySelectorAll<HTMLInputElement>('[data-export-mode-radio]');
  const yearsSection = form.querySelector<HTMLElement>('[data-export-section="years"]');
  const singleSection = form.querySelector<HTMLElement>('[data-export-section="single_employee"]');
  const singleFields = form.querySelectorAll<HTMLInputElement | HTMLSelectElement>('[data-export-single-field]');
  const yearScopeRadios = form.querySelectorAll<HTMLInputElement>('[data-export-year-scope]');
  const yearCheckboxesContainer = form.querySelector<HTMLElement>('[data-export-year-checkboxes]');
  const defaultPasswordHint = form.querySelector<HTMLElement>('[data-export-password-hint-default]');
  const singlePasswordHint = form.querySelector<HTMLElement>('[data-export-password-hint-single]');
  const passwordInputs = form.querySelectorAll<HTMLInputElement>('[data-export-password-input]');
  const hasStoredDefault = form.dataset.hasStoredDefault === '1';

  const syncYearScope = (): void => {
    if (!yearCheckboxesContainer) {
      return;
    }
    let selectedScope = 'all';
    for (const radio of yearScopeRadios) {
      if (radio.checked) {
        selectedScope = radio.value;
        break;
      }
    }
    yearCheckboxesContainer.hidden = selectedScope !== 'selected';
  };

  const syncMode = (): void => {
    let activeMode = 'full_facility';
    for (const radio of modeRadios) {
      if (radio.checked) {
        activeMode = radio.value;
        break;
      }
    }

    const isSingleEmployee = activeMode === 'single_employee';

    if (yearsSection) {
      yearsSection.hidden = isSingleEmployee;
    }
    if (singleSection) {
      singleSection.hidden = !isSingleEmployee;
    }
    for (const field of singleFields) {
      field.disabled = !isSingleEmployee;
      field.required = isSingleEmployee;
    }

    if (defaultPasswordHint) {
      defaultPasswordHint.hidden = isSingleEmployee;
    }
    if (singlePasswordHint) {
      singlePasswordHint.hidden = !isSingleEmployee;
    }

    const passwordRequired = isSingleEmployee || !hasStoredDefault;
    for (const input of passwordInputs) {
      input.required = passwordRequired;
    }
  };

  for (const radio of modeRadios) {
    radio.addEventListener('change', syncMode);
  }
  for (const radio of yearScopeRadios) {
    radio.addEventListener('change', syncYearScope);
  }

  syncYearScope();
  syncMode();
  wirePasswordFieldHelpers(form);
}
