export interface StaffRowFilterData {
  searchHaystack: string;
  areaId: string;
  isActive: boolean;
}

export interface StaffListFilterQuery {
  search: string;
  areaId: string;
  status: 'all' | 'active' | 'inactive';
}

export function matchesStaffListFilter(row: StaffRowFilterData, query: StaffListFilterQuery): boolean {
  if (query.status === 'active' && !row.isActive) {
    return false;
  }
  if (query.status === 'inactive' && row.isActive) {
    return false;
  }

  if (query.areaId !== '' && row.areaId !== query.areaId) {
    return false;
  }

  const normalizedSearch = query.search.trim().toLowerCase();
  if (normalizedSearch !== '' && !row.searchHaystack.toLowerCase().includes(normalizedSearch)) {
    return false;
  }

  return true;
}

export function initStaffListFilter(): void {
  const container = document.querySelector<HTMLElement>('[data-staff-list-root]');
  if (!container) {
    return;
  }

  const searchInput = container.querySelector<HTMLInputElement>('[data-staff-filter-search]');
  const areaSelect = container.querySelector<HTMLSelectElement>('[data-staff-filter-area]');
  const statusSelect = container.querySelector<HTMLSelectElement>('[data-staff-filter-status]');
  const countBadge = container.querySelector<HTMLElement>('[data-staff-filter-count]');
  const emptyRow = container.querySelector<HTMLElement>('[data-staff-filter-empty]');
  const rows = Array.from(container.querySelectorAll<HTMLElement>('[data-staff-row]'));
  const reorderControls = Array.from(container.querySelectorAll<HTMLElement>('[data-staff-reorder-controls]'));

  if (rows.length === 0) {
    return;
  }

  const applyFilter = (): void => {
    const rawStatus = statusSelect?.value ?? 'all';
    const status: 'all' | 'active' | 'inactive' =
      rawStatus === 'active' || rawStatus === 'inactive' ? rawStatus : 'all';

    const query: StaffListFilterQuery = {
      search: searchInput?.value ?? '',
      areaId: areaSelect?.value ?? '',
      status,
    };

    const isFilterActive = query.search.trim() !== '' || query.areaId !== '' || query.status !== 'all';
    let visibleCount = 0;

    for (const row of rows) {
      const matches = matchesStaffListFilter(
        {
          searchHaystack: row.dataset.staffSearch ?? '',
          areaId: row.dataset.staffAreaId ?? '',
          isActive: row.dataset.staffActive === '1',
        },
        query
      );
      row.hidden = !matches;
      if (matches) {
        visibleCount += 1;
      }
    }

    if (countBadge) {
      countBadge.textContent = `${visibleCount} von ${rows.length} Mitarbeitenden`;
    }

    if (emptyRow) {
      emptyRow.hidden = visibleCount > 0;
    }

    for (const control of reorderControls) {
      control.hidden = isFilterActive;
    }
  };

  searchInput?.addEventListener('input', applyFilter);
  areaSelect?.addEventListener('change', applyFilter);
  statusSelect?.addEventListener('change', applyFilter);

  applyFilter();
}
