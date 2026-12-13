export function initReportingControls(): void {
  const printTriggers = document.querySelectorAll<HTMLElement>('[data-print-trigger]');
  for (const trigger of printTriggers) {
    trigger.addEventListener('click', () => {
      window.print();
    });
  }

  const navSelects = document.querySelectorAll<HTMLSelectElement>('[data-report-nav-select]');
  for (const select of navSelects) {
    select.addEventListener('change', () => {
      const targetUrl = select.value.trim();
      if (targetUrl !== '') {
        window.location.assign(targetUrl);
      }
    });
  }

  const rolloverForm = document.querySelector<HTMLFormElement>('[data-rollover-form]');
  const overwriteConfirmBtn = document.querySelector<HTMLButtonElement>('[data-rollover-confirm-overwrite]');

  if (rolloverForm && overwriteConfirmBtn) {
    overwriteConfirmBtn.addEventListener('click', () => {
      const overwriteInput = rolloverForm.querySelector<HTMLInputElement>('[data-rollover-overwrite-input]');
      if (overwriteInput) {
        overwriteInput.value = '1';
      }

      const dialog = overwriteConfirmBtn.closest('dialog');
      if (dialog instanceof HTMLDialogElement && dialog.open) {
        dialog.close();
      }

      rolloverForm.submit();
    });
  }
}
