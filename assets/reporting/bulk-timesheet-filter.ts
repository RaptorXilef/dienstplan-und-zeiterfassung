export type BulkEesFilterKey = 'all' | 'unsigned' | 'changed_after_signature' | 'valid';

export function isBulkEesFilterKey(value: string): value is BulkEesFilterKey {
  return value === 'all' || value === 'unsigned' || value === 'changed_after_signature' || value === 'valid';
}

export function matchesBulkEesFilter(sheetStatus: string, filterKey: BulkEesFilterKey): boolean {
  if (filterKey === 'all') {
    return true;
  }

  return sheetStatus === filterKey;
}

export function initBulkTimesheetFilter(): void {
  const filterBar = document.querySelector<HTMLElement>('[data-bulk-ees-filter-bar]');
  if (!filterBar) {
    return;
  }

  const filterButtons = Array.from(filterBar.querySelectorAll<HTMLButtonElement>('[data-bulk-ees-filter]'));
  const sheets = Array.from(document.querySelectorAll<HTMLElement>('[data-bulk-sheet]'));
  const jumpIndex = document.querySelector<HTMLElement>('[data-bulk-jump-index]');
  const jumpLinks = Array.from(document.querySelectorAll<HTMLAnchorElement>('[data-bulk-jump-link]'));
  const emptyNotice = document.querySelector<HTMLElement>('[data-bulk-filter-empty]');

  if (filterButtons.length === 0 || sheets.length === 0) {
    return;
  }

  const applyFilter = (filterKey: BulkEesFilterKey): void => {
    for (const button of filterButtons) {
      const isMatch = button.dataset.bulkEesFilter === filterKey;
      button.classList.toggle('is-active', isMatch);
      button.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
    }

    let visibleSheetCount = 0;
    for (const sheet of sheets) {
      const status = sheet.dataset.eesStatus ?? 'none';
      const visible = matchesBulkEesFilter(status, filterKey);
      sheet.hidden = !visible;
      if (visible) {
        visibleSheetCount += 1;
      }
    }

    let visibleJumpCount = 0;
    for (const link of jumpLinks) {
      const status = link.dataset.eesStatus ?? 'none';
      const visible = matchesBulkEesFilter(status, filterKey);
      link.hidden = !visible;
      if (visible) {
        visibleJumpCount += 1;
      }
    }

    if (jumpIndex) {
      jumpIndex.hidden = visibleJumpCount === 0;
    }

    if (emptyNotice) {
      emptyNotice.hidden = visibleSheetCount > 0;
    }
  };

  for (const button of filterButtons) {
    button.addEventListener('click', () => {
      const rawKey = button.dataset.bulkEesFilter ?? '';
      if (!isBulkEesFilterKey(rawKey)) {
        return;
      }
      applyFilter(rawKey);
    });
  }
}
