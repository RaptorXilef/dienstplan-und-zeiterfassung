export function initNotificationsUi(): void {
  const root = document.querySelector<HTMLElement>('[data-notifications-inbox]');
  if (!root) {
    return;
  }

  const selectAllCheckbox = root.querySelector<HTMLInputElement>('[data-notifications-select-all]');
  const itemCheckboxes = Array.from(root.querySelectorAll<HTMLInputElement>('[data-notification-checkbox]'));
  const deleteSelectedBtn = root.querySelector<HTMLButtonElement>('[data-notifications-delete-selected-btn]');
  const deleteSelectedCountEl = root.querySelector<HTMLElement>('[data-notifications-delete-selected-count]');

  if (itemCheckboxes.length === 0) {
    return;
  }

  const syncSelectionState = (): void => {
    const selectedCount = itemCheckboxes.filter((cb) => cb.checked).length;

    if (selectAllCheckbox) {
      selectAllCheckbox.checked = selectedCount === itemCheckboxes.length;
      selectAllCheckbox.indeterminate = selectedCount > 0 && selectedCount < itemCheckboxes.length;
    }

    if (deleteSelectedBtn) {
      deleteSelectedBtn.disabled = selectedCount === 0;
      deleteSelectedBtn.textContent =
        selectedCount > 0 ? `Ausgewaehlte loeschen (${selectedCount})` : 'Ausgewaehlte loeschen';
    }

    if (deleteSelectedCountEl) {
      deleteSelectedCountEl.textContent = String(selectedCount);
    }
  };

  if (selectAllCheckbox) {
    selectAllCheckbox.addEventListener('change', () => {
      const checked = selectAllCheckbox.checked;
      for (const checkbox of itemCheckboxes) {
        checkbox.checked = checked;
      }
      syncSelectionState();
    });
  }

  for (const checkbox of itemCheckboxes) {
    checkbox.addEventListener('change', syncSelectionState);
  }

  syncSelectionState();
}
