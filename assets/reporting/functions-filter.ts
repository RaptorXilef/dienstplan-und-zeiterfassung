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

export function isFunctionsFilterDirty(
  initialStates: ReadonlyArray<boolean>,
  currentStates: ReadonlyArray<boolean>
): boolean {
  if (initialStates.length !== currentStates.length) {
    return true;
  }

  for (let index = 0; index < initialStates.length; index += 1) {
    if (initialStates[index] !== currentStates[index]) {
      return true;
    }
  }

  return false;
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
    const allCheckboxes = Array.from(form.querySelectorAll<HTMLInputElement>('input[type="checkbox"]'));
    const initialStates = allCheckboxes.map((checkbox) => checkbox.checked);
    const dirtyBadge = form.querySelector<HTMLElement>('[data-functions-filter-dirty]');

    const syncDirtyNotice = (): void => {
      if (!dirtyBadge) {
        return;
      }
      const currentStates = allCheckboxes.map((checkbox) => checkbox.checked);
      dirtyBadge.hidden = !isFunctionsFilterDirty(initialStates, currentStates);
    };

    for (const checkbox of allCheckboxes) {
      checkbox.addEventListener('change', syncDirtyNotice);
    }

    const selectAllButtons = form.querySelectorAll<HTMLButtonElement>('[data-select-all-target]');
    for (const button of selectAllButtons) {
      const target = button.dataset.selectAllTarget;
      if (!target) {
        continue;
      }

      button.addEventListener('click', () => {
        applyGroupSelection(getGroupCheckboxes(form, target), true);
        syncDirtyNotice();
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
        syncDirtyNotice();
      });
    }

    syncDirtyNotice();
  }
}
