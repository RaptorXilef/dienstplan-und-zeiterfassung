export function initLeadApprovalControls(): void {
  const forms = document.querySelectorAll<HTMLFormElement>('[data-lead-approval-form]');
  for (const form of forms) {
    const toggle = form.querySelector<HTMLInputElement>('[data-lead-approval-toggle]');
    const checkboxes = Array.from(form.querySelectorAll<HTMLInputElement>('[data-lead-approver-checkbox]'));
    const hint = form.querySelector<HTMLElement>('[data-lead-approval-validation-hint]');
    const approversRow = form.querySelector<HTMLElement>('[data-lead-approval-approvers-row]');

    if (!toggle || !hint) {
      continue;
    }

    const syncHint = (): void => {
      const checkedCount = checkboxes.filter((checkbox) => checkbox.checked).length;
      hint.hidden = !(toggle.checked && checkedCount === 0);
      if (approversRow) {
        approversRow.hidden = !toggle.checked;
      }
    };

    toggle.addEventListener('change', syncHint);
    for (const checkbox of checkboxes) {
      checkbox.addEventListener('change', syncHint);
    }

    syncHint();
  }
}
