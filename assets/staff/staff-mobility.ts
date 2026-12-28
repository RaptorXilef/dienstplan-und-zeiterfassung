import { initOvertimeMinutesPreviews } from './overtime-format.ts';

export function initStaffMobilityForm(form: HTMLFormElement): void {
  initOvertimeMinutesPreviews(form);

  const facilitySelect = form.querySelector<HTMLSelectElement>('[data-mobility-facility-select]');
  const areaSelect = form.querySelector<HTMLSelectElement>('[data-mobility-area-select]');
  if (!facilitySelect || !areaSelect) {
    return;
  }

  const syncAreas = (): void => {
    const selectedFacilityId = facilitySelect.value;
    let selectedStillVisible = false;

    for (const option of Array.from(areaSelect.options)) {
      const optionFacilityId = option.dataset.facilityId ?? '';
      const visible = optionFacilityId === '' || optionFacilityId === selectedFacilityId;
      option.hidden = !visible;
      option.disabled = !visible;
      if (visible && option.selected) {
        selectedStillVisible = true;
      }
    }

    if (!selectedStillVisible) {
      areaSelect.value = '';
    }
  };

  facilitySelect.addEventListener('change', syncAreas);
  syncAreas();
}
