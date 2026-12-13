export function initAbsenceRequestsUi(): void {
  initHourlyOvertimeFields();
  initRejectDialog();
}

function initHourlyOvertimeFields(): void {
  const typeSelect = document.querySelector<HTMLSelectElement>('[data-request-type-select]');
  const hourlyFields = document.querySelector<HTMLElement>('[data-hourly-window-fields]');
  if (!typeSelect || !hourlyFields) {
    return;
  }

  const startInput = hourlyFields.querySelector<HTMLInputElement>('input[name="start_time"]');
  const endInput = hourlyFields.querySelector<HTMLInputElement>('input[name="end_time"]');

  const syncVisibility = (): void => {
    const isHourly = typeSelect.value === 'overtime_reduction_hourly';
    hourlyFields.hidden = !isHourly;
    if (startInput) {
      startInput.required = isHourly;
    }
    if (endInput) {
      endInput.required = isHourly;
    }
  };

  typeSelect.addEventListener('change', syncVisibility);
  syncVisibility();
}

function initRejectDialog(): void {
  const dialog = document.getElementById('request-reject-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const form = dialog.querySelector<HTMLFormElement>('[data-reject-form]');
  const tokenInput = dialog.querySelector<HTMLInputElement>('[data-reject-token-input]');
  const summaryLabel = dialog.querySelector<HTMLElement>('[data-reject-summary-label]');
  const reasonField = dialog.querySelector<HTMLTextAreaElement>('textarea[name="decision_reason"]');

  if (!form || !tokenInput || !summaryLabel) {
    return;
  }

  const triggers = document.querySelectorAll<HTMLButtonElement>('[data-reject-trigger]');
  for (const trigger of triggers) {
    trigger.addEventListener('click', () => {
      const action = trigger.dataset.rejectAction ?? '';
      const token = trigger.dataset.rejectToken ?? '';
      const summary = trigger.dataset.rejectSummary ?? '-';

      form.action = action;
      tokenInput.value = token;
      summaryLabel.textContent = summary;
      if (reasonField) {
        reasonField.value = '';
      }

      if (!dialog.open) {
        dialog.showModal();
      }
    });
  }
}
