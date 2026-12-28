type ReleaseFilterKey = 'all' | 'open' | 'draft' | 'modified_after_publish' | 'published';

export function formatSelectOpenWeeksLabel(visibleOpenCount: number): string {
  if (visibleOpenCount <= 0) {
    return 'Keine offenen in dieser Ansicht';
  }
  if (visibleOpenCount === 1) {
    return '1 sichtbare offene auswaehlen';
  }
  return `Alle ${visibleOpenCount} sichtbaren offenen auswaehlen`;
}

export function filterVisibleOpenKeys(items: ReadonlyArray<{ key: string; isHidden: boolean }>): string[] {
  const result: string[] = [];
  for (const item of items) {
    if (!item.isHidden) {
      result.push(item.key);
    }
  }
  return result;
}

export function shouldGuardReleaseYearChange(selectedCount: number): boolean {
  return selectedCount > 0;
}

export function formatReleaseYearLeaveMessage(selectedCount: number): string {
  const unit = selectedCount === 1 ? 'Woche' : 'Wochen';
  return `Sie haben ${selectedCount} ${unit} fuer die Sammel-Freigabe ausgewaehlt. Beim Jahreswechsel wird diese Auswahl verworfen.`;
}

function isReleaseFilterKey(value: string): value is ReleaseFilterKey {
  return (
    value === 'all' ||
    value === 'open' ||
    value === 'draft' ||
    value === 'modified_after_publish' ||
    value === 'published'
  );
}

export function initReleaseCalendar(root: HTMLElement): void {
  const yearSelect = root.querySelector<HTMLSelectElement>('[data-release-year-select]');
  const yearSubmitBtn = root.querySelector<HTMLButtonElement>('[data-release-year-submit]');
  const yearLinks = Array.from(root.querySelectorAll<HTMLAnchorElement>('[data-release-year-link]'));
  const filterLinks = Array.from(root.querySelectorAll<HTMLAnchorElement>('[data-release-filter]'));
  const monthSections = Array.from(root.querySelectorAll<HTMLElement>('[data-release-month-section]'));
  const weekCards = Array.from(root.querySelectorAll<HTMLElement>('[data-release-week-card]'));
  const checkboxes = Array.from(root.querySelectorAll<HTMLInputElement>('[data-release-week-checkbox]'));
  const selectOpenBtn = root.querySelector<HTMLButtonElement>('[data-release-select-open]');
  const clearSelectionBtn = root.querySelector<HTMLButtonElement>('[data-release-clear-selection]');
  const selectedCountBadge = root.querySelector<HTMLElement>('[data-release-selected-count]');
  const bulkBar = root.querySelector<HTMLElement>('[data-release-bulk-bar]');
  const bulkOpenBtn = root.querySelector<HTMLButtonElement>('[data-release-bulk-open]');
  const emptyFilterNotice = root.querySelector<HTMLElement>('[data-release-filter-empty]');
  const confirmDialogElement = root.querySelector<HTMLElement>('[data-release-confirm-dialog]');
  const confirmDialog = confirmDialogElement instanceof HTMLDialogElement ? confirmDialogElement : null;
  const dialogWeeksContainer = confirmDialog?.querySelector<HTMLElement>('[data-release-dialog-weeks]') ?? null;
  const yearLeaveDialogElement = root.querySelector<HTMLElement>('[data-release-year-leave-dialog]');
  const yearLeaveDialog = yearLeaveDialogElement instanceof HTMLDialogElement ? yearLeaveDialogElement : null;
  const yearLeaveMessage = yearLeaveDialog?.querySelector<HTMLElement>('[data-release-year-leave-message]') ?? null;
  const yearLeaveStayBtn = yearLeaveDialog?.querySelector<HTMLButtonElement>('[data-release-leave-stay]') ?? null;
  const yearLeaveConfirmBtn = yearLeaveDialog?.querySelector<HTMLButtonElement>('[data-release-leave-confirm]') ?? null;

  let activeFilter: ReleaseFilterKey = isReleaseFilterKey(root.dataset.activeFilter ?? '')
    ? (root.dataset.activeFilter as ReleaseFilterKey)
    : 'all';

  if (yearSubmitBtn) {
    yearSubmitBtn.hidden = true;
  }

  const initialYear = yearSelect?.value ?? root.dataset.year ?? '';
  let pendingYearUrl: string | null = null;

  const getSelectedCount = (): number => checkboxes.filter((cb) => cb.checked).length;

  const requestYearNavigation = (targetUrl: string): void => {
    const selectedCount = getSelectedCount();
    if (!shouldGuardReleaseYearChange(selectedCount) || !yearLeaveDialog) {
      window.location.assign(targetUrl);
      return;
    }

    pendingYearUrl = targetUrl;
    if (yearLeaveMessage) {
      yearLeaveMessage.textContent = formatReleaseYearLeaveMessage(selectedCount);
    }
    if (!yearLeaveDialog.open) {
      yearLeaveDialog.showModal();
    }
  };

  if (yearLeaveStayBtn && yearLeaveDialog) {
    yearLeaveStayBtn.addEventListener('click', () => {
      pendingYearUrl = null;
      if (yearLeaveDialog.open) {
        yearLeaveDialog.close();
      }
    });
  }

  if (yearLeaveConfirmBtn && yearLeaveDialog) {
    yearLeaveConfirmBtn.addEventListener('click', () => {
      const targetUrl = pendingYearUrl;
      pendingYearUrl = null;
      if (yearLeaveDialog.open) {
        yearLeaveDialog.close();
      }
      if (targetUrl) {
        window.location.assign(targetUrl);
      }
    });
  }

  if (yearSelect) {
    yearSelect.addEventListener('change', () => {
      const selectedOption = yearSelect.selectedOptions[0];
      const targetUrl = selectedOption?.dataset.yearUrl;
      if (!targetUrl) {
        return;
      }
      if (shouldGuardReleaseYearChange(getSelectedCount()) && yearLeaveDialog) {
        yearSelect.value = initialYear;
        requestYearNavigation(targetUrl);
        return;
      }
      window.location.assign(targetUrl);
    });
  }

  for (const link of yearLinks) {
    link.addEventListener('click', (event: MouseEvent) => {
      if (!shouldGuardReleaseYearChange(getSelectedCount()) || !yearLeaveDialog) {
        return;
      }
      event.preventDefault();
      requestYearNavigation(link.href);
    });
  }

  function cardMatchesFilter(card: HTMLElement, filter: ReleaseFilterKey): boolean {
    if (filter === 'all') {
      return true;
    }
    const status = card.dataset.status ?? '';
    if (filter === 'open') {
      return card.dataset.releasable === '1';
    }
    return status === filter;
  }

  function applyFilter(filter: ReleaseFilterKey, updateUrl: boolean): void {
    activeFilter = filter;
    root.dataset.activeFilter = filter;

    for (const link of filterLinks) {
      const isMatch = link.dataset.releaseFilter === filter;
      link.classList.toggle('is-active', isMatch);
      link.setAttribute('aria-pressed', isMatch ? 'true' : 'false');
    }

    let visibleCardCount = 0;
    for (const section of monthSections) {
      const sectionCards = Array.from(section.querySelectorAll<HTMLElement>('[data-release-week-card]'));
      let visibleInMonth = 0;
      for (const card of sectionCards) {
        const visible = cardMatchesFilter(card, filter);
        card.hidden = !visible;
        if (visible) {
          visibleInMonth += 1;
          visibleCardCount += 1;
        }
      }
      section.hidden = visibleInMonth === 0;
    }

    if (emptyFilterNotice) {
      emptyFilterNotice.hidden = visibleCardCount > 0;
    }

    syncSelectOpenButton();

    if (updateUrl) {
      const url = new URL(window.location.href);
      if (filter === 'all') {
        url.searchParams.delete('filter');
      } else {
        url.searchParams.set('filter', filter);
      }
      window.history.replaceState(null, '', url.toString());
    }
  }

  function getVisibleOpenCheckboxes(): HTMLInputElement[] {
    return checkboxes.filter((cb) => {
      const card = cb.closest<HTMLElement>('[data-release-week-card]');
      return card !== null && !card.hidden;
    });
  }

  function syncSelectOpenButton(): void {
    if (!selectOpenBtn) {
      return;
    }
    const visibleCount = getVisibleOpenCheckboxes().length;
    selectOpenBtn.disabled = visibleCount === 0;
    selectOpenBtn.textContent = formatSelectOpenWeeksLabel(visibleCount);
  }

  function syncSelectionState(): void {
    const checkedBoxes = checkboxes.filter((cb) => cb.checked);
    const count = checkedBoxes.length;

    if (selectedCountBadge) {
      selectedCountBadge.textContent = count === 1 ? '1 Woche ausgewaehlt' : `${count} Wochen ausgewaehlt`;
    }

    if (bulkOpenBtn) {
      bulkOpenBtn.disabled = count === 0;
    }

    if (clearSelectionBtn) {
      clearSelectionBtn.disabled = count === 0;
    }

    if (bulkBar) {
      bulkBar.classList.toggle('has-selection', count > 0);
    }

    for (const card of weekCards) {
      const cb = card.querySelector<HTMLInputElement>('[data-release-week-checkbox]');
      card.classList.toggle('is-selected', Boolean(cb?.checked));
    }
  }

  for (const link of filterLinks) {
    link.addEventListener('click', (event: MouseEvent) => {
      const rawKey = link.dataset.releaseFilter ?? '';
      if (!isReleaseFilterKey(rawKey)) {
        return;
      }
      event.preventDefault();
      applyFilter(rawKey, true);
    });
  }

  for (const cb of checkboxes) {
    cb.addEventListener('change', () => {
      syncSelectionState();
    });
  }

  if (selectOpenBtn) {
    selectOpenBtn.addEventListener('click', () => {
      const visibleCheckboxes = getVisibleOpenCheckboxes();
      for (const cb of visibleCheckboxes) {
        cb.checked = true;
      }
      syncSelectionState();
    });
  }

  if (clearSelectionBtn) {
    clearSelectionBtn.addEventListener('click', () => {
      for (const cb of checkboxes) {
        cb.checked = false;
      }
      syncSelectionState();
    });
  }

  if (bulkOpenBtn && confirmDialog) {
    bulkOpenBtn.addEventListener('click', () => {
      const selectedLabels: string[] = [];
      for (const cb of checkboxes) {
        if (!cb.checked) {
          continue;
        }
        const card = cb.closest<HTMLElement>('[data-release-week-card]');
        const label = card?.dataset.weekLabel ?? cb.value;
        selectedLabels.push(label);
      }

      if (selectedLabels.length === 0) {
        return;
      }

      if (dialogWeeksContainer) {
        const badges = selectedLabels.map((label) => {
          const span = document.createElement('span');
          span.className = 'badge';
          span.textContent = label;
          return span;
        });
        dialogWeeksContainer.replaceChildren(...badges);
      }

      if (!confirmDialog.open) {
        confirmDialog.showModal();
      }
    });
  }

  applyFilter(activeFilter, false);
  syncSelectionState();
}
