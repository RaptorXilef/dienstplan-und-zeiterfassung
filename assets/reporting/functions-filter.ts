export interface FilterCheckboxLike {
  checked: boolean;
}

export function applyGroupSelection(checkboxes: Iterable<FilterCheckboxLike>, checked: boolean): number {
  let changed = 0;
  for (const checkbox of checkboxes) {
    if (checkbox.checked !== checked) {
      checkbox.checked = checked;
      changed += 1;
    }
  }
  return changed;
}

function getGroupCheckboxes(form: HTMLFormElement, groupName: string): HTMLInputElement[] {
  const all = form.querySelectorAll<HTMLInputElement>('input[type="checkbox"][data-filter-group]');
  const matched: HTMLInputElement[] = [];
  for (const checkbox of all) {
    if (checkbox.dataset.filterGroup === groupName) {
      matched.push(checkbox);
    }
  }
  return matched;
}

export function initFunctionOverviewFilter(): void {
  const forms = document.querySelectorAll<HTMLFormElement>('[data-functions-filter-form]');
  for (const form of forms) {
    const selectAllButtons = form.querySelectorAll<HTMLButtonElement>('[data-select-all-target]');
    for (const button of selectAllButtons) {
      const target = button.dataset.selectAllTarget;
      if (!target) {
        continue;
      }

      button.addEventListener('click', () => {
        applyGroupSelection(getGroupCheckboxes(form, target), true);
      });
    }

    const selectNoneButtons = form.querySelectorAll<HTMLButtonElement>('[data-select-none-target]');
    for (const button of selectNoneButtons) {
      const target = button.dataset.selectNoneTarget;
      if (!target) {
        continue;
      }

      button.addEventListener('click', () => {
        applyGroupSelection(getGroupCheckboxes(form, target), false);
      });
    }
  }
}
