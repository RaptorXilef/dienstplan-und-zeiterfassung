export interface AccountRowFilterData {
  searchHaystack: string;
  role: string;
  facilityIds: ReadonlyArray<string>;
  status: 'active' | 'inactive';
  mfa: 'active' | 'pending' | 'off';
}

export interface AccountsListFilterQuery {
  search: string;
  role: string;
  facilityId: string;
  status: 'all' | 'active' | 'inactive';
  mfa: 'all' | 'active' | 'open';
}

export function matchesAccountsListFilter(row: AccountRowFilterData, query: AccountsListFilterQuery): boolean {
  if (query.status !== 'all' && row.status !== query.status) {
    return false;
  }

  if (query.role !== '' && row.role !== query.role) {
    return false;
  }

  if (query.facilityId !== '' && !row.facilityIds.includes(query.facilityId)) {
    return false;
  }

  if (query.mfa === 'active' && row.mfa !== 'active') {
    return false;
  }

  if (query.mfa === 'open' && row.mfa === 'active') {
    return false;
  }

  const normalizedSearch = query.search.trim().toLowerCase();
  if (normalizedSearch !== '' && !row.searchHaystack.toLowerCase().includes(normalizedSearch)) {
    return false;
  }

  return true;
}

export function initAccountsListFilter(): void {
  const container = document.querySelector<HTMLElement>('[data-accounts-list-root]');
  if (!container) {
    return;
  }

  const searchInput = container.querySelector<HTMLInputElement>('[data-accounts-filter-search]');
  const roleSelect = container.querySelector<HTMLSelectElement>('[data-accounts-filter-role]');
  const facilitySelect = container.querySelector<HTMLSelectElement>('[data-accounts-filter-facility]');
  const statusSelect = container.querySelector<HTMLSelectElement>('[data-accounts-filter-status]');
  const mfaSelect = container.querySelector<HTMLSelectElement>('[data-accounts-filter-mfa]');
  const resetBtn = container.querySelector<HTMLButtonElement>('[data-accounts-filter-reset]');
  const countBadge = container.querySelector<HTMLElement>('[data-accounts-filter-count]');
  const emptyRow = container.querySelector<HTMLElement>('[data-accounts-filter-empty]');
  const rows = Array.from(container.querySelectorAll<HTMLElement>('[data-account-row]'));

  if (rows.length === 0) {
    return;
  }

  const applyFilter = (): void => {
    const rawStatus = statusSelect?.value ?? 'all';
    const status: 'all' | 'active' | 'inactive' =
      rawStatus === 'active' || rawStatus === 'inactive' ? rawStatus : 'all';

    const rawMfa = mfaSelect?.value ?? 'all';
    const mfa: 'all' | 'active' | 'open' = rawMfa === 'active' || rawMfa === 'open' ? rawMfa : 'all';

    const query: AccountsListFilterQuery = {
      search: searchInput?.value ?? '',
      role: roleSelect?.value ?? '',
      facilityId: facilitySelect?.value ?? '',
      status,
      mfa,
    };

    const isFilterActive =
      query.search.trim() !== '' ||
      query.role !== '' ||
      query.facilityId !== '' ||
      query.status !== 'all' ||
      query.mfa !== 'all';

    let visibleCount = 0;
    for (const row of rows) {
      const rawFacilities = (row.dataset.accountFacility ?? '').trim();
      const facilityIds = rawFacilities === '' ? [] : rawFacilities.split(/\s+/);
      const rawRowStatus = row.dataset.accountStatus;
      const rowStatus: 'active' | 'inactive' = rawRowStatus === 'inactive' ? 'inactive' : 'active';
      const rawRowMfa = row.dataset.accountMfa;
      const rowMfa: 'active' | 'pending' | 'off' =
        rawRowMfa === 'active' ? 'active' : rawRowMfa === 'pending' ? 'pending' : 'off';

      const matches = matchesAccountsListFilter(
        {
          searchHaystack: row.dataset.accountSearch ?? '',
          role: row.dataset.accountRole ?? '',
          facilityIds,
          status: rowStatus,
          mfa: rowMfa,
        },
        query
      );

      row.hidden = !matches;
      if (matches) {
        visibleCount += 1;
      }
    }

    if (countBadge) {
      countBadge.textContent = `${visibleCount} von ${rows.length} Konten`;
    }

    if (emptyRow) {
      emptyRow.hidden = visibleCount > 0;
    }

    if (resetBtn) {
      resetBtn.hidden = !isFilterActive;
    }
  };

  searchInput?.addEventListener('input', applyFilter);
  roleSelect?.addEventListener('change', applyFilter);
  facilitySelect?.addEventListener('change', applyFilter);
  statusSelect?.addEventListener('change', applyFilter);
  mfaSelect?.addEventListener('change', applyFilter);

  resetBtn?.addEventListener('click', () => {
    if (searchInput) {
      searchInput.value = '';
    }
    if (roleSelect) {
      roleSelect.value = '';
    }
    if (facilitySelect) {
      facilitySelect.value = '';
    }
    if (statusSelect) {
      statusSelect.value = 'all';
    }
    if (mfaSelect) {
      mfaSelect.value = 'all';
    }
    applyFilter();
  });

  applyFilter();
}
