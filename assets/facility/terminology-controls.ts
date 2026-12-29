export interface TerminologyFieldValues {
  orgSingular: string;
  orgPlural: string;
  regionSingular: string;
  regionPlural: string;
  unitSingular: string;
  unitPlural: string;
}

export const DEFAULT_TERMINOLOGY_VALUES: Readonly<TerminologyFieldValues> = {
  orgSingular: 'Traeger',
  orgPlural: 'Traeger',
  regionSingular: 'Regionalbuero',
  regionPlural: 'Regionalbueros',
  unitSingular: 'Einrichtung',
  unitPlural: 'Einrichtungen',
};

export const EMPTY_TERMINOLOGY_VALUES: Readonly<TerminologyFieldValues> = {
  orgSingular: '',
  orgPlural: '',
  regionSingular: '',
  regionPlural: '',
  unitSingular: '',
  unitPlural: '',
};

export function extractPresetValues(dataset: Readonly<Record<string, string | undefined>>): TerminologyFieldValues {
  return {
    orgSingular: (dataset.termOrgSingular ?? '').trim(),
    orgPlural: (dataset.termOrgPlural ?? '').trim(),
    regionSingular: (dataset.termRegionSingular ?? '').trim(),
    regionPlural: (dataset.termRegionPlural ?? '').trim(),
    unitSingular: (dataset.termUnitSingular ?? '').trim(),
    unitPlural: (dataset.termUnitPlural ?? '').trim(),
  };
}

export function formatTerminologyPreview(values: Readonly<TerminologyFieldValues>): string {
  const org = values.orgSingular.trim() || DEFAULT_TERMINOLOGY_VALUES.orgSingular;
  const region = values.regionSingular.trim() || DEFAULT_TERMINOLOGY_VALUES.regionSingular;
  const unit = values.unitSingular.trim() || DEFAULT_TERMINOLOGY_VALUES.unitSingular;

  return `${org} / ${region} / ${unit}`;
}

export function initTerminologyControls(): void {
  const groups = document.querySelectorAll<HTMLElement>('[data-terminology-group]');

  for (const group of groups) {
    const orgSingularInput = group.querySelector<HTMLInputElement>('[data-terminology-input="org_singular"]');
    const orgPluralInput = group.querySelector<HTMLInputElement>('[data-terminology-input="org_plural"]');
    const regionSingularInput = group.querySelector<HTMLInputElement>('[data-terminology-input="region_singular"]');
    const regionPluralInput = group.querySelector<HTMLInputElement>('[data-terminology-input="region_plural"]');
    const unitSingularInput = group.querySelector<HTMLInputElement>('[data-terminology-input="unit_singular"]');
    const unitPluralInput = group.querySelector<HTMLInputElement>('[data-terminology-input="unit_plural"]');
    const previewEl = group.querySelector<HTMLElement>('[data-terminology-preview]');

    const allInputs = [
      orgSingularInput,
      orgPluralInput,
      regionSingularInput,
      regionPluralInput,
      unitSingularInput,
      unitPluralInput,
    ].filter((el): el is HTMLInputElement => el !== null);

    const syncPreview = (): void => {
      if (!previewEl) {
        return;
      }

      previewEl.textContent = formatTerminologyPreview({
        orgSingular: orgSingularInput?.value ?? '',
        orgPlural: orgPluralInput?.value ?? '',
        regionSingular: regionSingularInput?.value ?? '',
        regionPlural: regionPluralInput?.value ?? '',
        unitSingular: unitSingularInput?.value ?? '',
        unitPlural: unitPluralInput?.value ?? '',
      });
    };

    const applyValues = (values: Readonly<TerminologyFieldValues>): void => {
      if (orgSingularInput) {
        orgSingularInput.value = values.orgSingular;
      }
      if (orgPluralInput) {
        orgPluralInput.value = values.orgPlural;
      }
      if (regionSingularInput) {
        regionSingularInput.value = values.regionSingular;
      }
      if (regionPluralInput) {
        regionPluralInput.value = values.regionPlural;
      }
      if (unitSingularInput) {
        unitSingularInput.value = values.unitSingular;
      }
      if (unitPluralInput) {
        unitPluralInput.value = values.unitPlural;
      }
      syncPreview();
      (allInputs[0] ?? group).dispatchEvent(new Event('change', { bubbles: true }));
    };

    for (const input of allInputs) {
      input.addEventListener('input', syncPreview);
    }

    const presetButtons = group.querySelectorAll<HTMLButtonElement>('[data-terminology-preset-btn]');
    for (const button of presetButtons) {
      button.addEventListener('click', () => {
        applyValues(extractPresetValues(button.dataset));
      });
    }

    const resetButton = group.querySelector<HTMLButtonElement>('[data-terminology-reset-btn]');
    if (resetButton) {
      resetButton.addEventListener('click', () => {
        applyValues(EMPTY_TERMINOLOGY_VALUES);
      });
    }

    syncPreview();
  }
}
