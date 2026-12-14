export function initPermissionGroupForm(form: HTMLFormElement): void {
  const roleSelect = form.querySelector<HTMLSelectElement>('[data-pg-role]');
  if (!roleSelect) {
    return;
  }

  const items = Array.from(form.querySelectorAll<HTMLElement>('[data-pg-perm-item]'));

  const syncPermissionsForRole = (): void => {
    const selectedRole = roleSelect.value;

    for (const item of items) {
      const allowedRoles = (item.dataset.allowedRoles ?? '').split(/\s+/).filter(Boolean);
      const isAllowed = allowedRoles.includes(selectedRole);

      item.hidden = !isAllowed;
      const checkbox = item.querySelector<HTMLInputElement>('input[type="checkbox"]');
      if (checkbox) {
        if (!isAllowed) {
          checkbox.checked = false;
        }
        checkbox.disabled = !isAllowed;
      }
    }
  };

  roleSelect.addEventListener('change', syncPermissionsForRole);
  syncPermissionsForRole();
}
