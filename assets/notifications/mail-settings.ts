export function initMailSettingsForm(form: HTMLFormElement): void {
  const driverSelect = form.querySelector<HTMLSelectElement>('[data-mail-driver-select]');
  if (!driverSelect) {
    return;
  }

  const descriptionEl = form.querySelector<HTMLElement>('[data-mail-driver-description]');
  const sections = Array.from(form.querySelectorAll<HTMLElement>('[data-driver-section]'));

  const syncDriverFields = (): void => {
    const activeDriver = driverSelect.value;

    for (const section of sections) {
      const supportedDrivers = (section.dataset.driverSection ?? '')
        .split(/\s+/)
        .map((entry) => entry.trim())
        .filter((entry) => entry !== '');

      const isVisible = supportedDrivers.includes(activeDriver);
      section.hidden = !isVisible;
    }

    if (descriptionEl) {
      const selectedOption = driverSelect.selectedOptions[0];
      const description = selectedOption?.dataset.driverDescription;
      if (description) {
        descriptionEl.textContent = description;
      }
    }
  };

  driverSelect.addEventListener('change', syncDriverFields);
  syncDriverFields();
}
