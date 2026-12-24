const SIDEBAR_COLLAPSED_KEY = 'dp_sidebar_collapsed';
const NAV_GROUPS_KEY = 'dp_nav_groups';
const NAV_SUBITEMS_KEY = 'dp_nav_subitems';
const DESKTOP_BREAKPOINT = 1024;
const COMPACT_SCHEDULE_MAX_WIDTH = 1440;

function readStorage(key: string): string | null {
  try {
    return window.localStorage.getItem(key);
  } catch {
    return null;
  }
}

function writeStorage(key: string, value: string): void {
  try {
    window.localStorage.setItem(key, value);
  } catch {
    // Ignore storage errors in private browsing or restricted contexts.
  }
}

function readBooleanMap(storageKey: string): Record<string, boolean> {
  const raw = readStorage(storageKey);
  if (!raw) {
    return {};
  }

  try {
    const parsed: unknown = JSON.parse(raw);
    if (typeof parsed !== 'object' || parsed === null || Array.isArray(parsed)) {
      return {};
    }

    const result: Record<string, boolean> = {};
    for (const [key, value] of Object.entries(parsed)) {
      if (typeof value === 'boolean') {
        result[key] = value;
      }
    }

    return result;
  } catch {
    return {};
  }
}

function writeBooleanMap(storageKey: string, state: Record<string, boolean>): void {
  writeStorage(storageKey, JSON.stringify(state));
}

function initSidebarCollapse(shell: HTMLElement, sidebar: HTMLElement): void {
  const toggleBtn = shell.querySelector<HTMLButtonElement>('[data-sidebar-collapse-toggle]');
  if (!toggleBtn) {
    return;
  }

  const stored = readStorage(SIDEBAR_COLLAPSED_KEY);
  const isScheduleRoute = sidebar.dataset.scheduleRoute === 'true';
  const viewportWidth = window.innerWidth;

  let collapsed = stored === '1';
  if (
    stored === null &&
    isScheduleRoute &&
    viewportWidth >= DESKTOP_BREAKPOINT &&
    viewportWidth <= COMPACT_SCHEDULE_MAX_WIDTH
  ) {
    collapsed = true;
  }

  const applyCollapsedState = (nextCollapsed: boolean): void => {
    shell.classList.toggle('is-sidebar-collapsed', nextCollapsed);
    toggleBtn.setAttribute('aria-expanded', nextCollapsed ? 'false' : 'true');
    toggleBtn.setAttribute('aria-label', nextCollapsed ? 'Seitenleiste ausklappen' : 'Seitenleiste einklappen');
    toggleBtn.setAttribute('title', nextCollapsed ? 'Seitenleiste ausklappen' : 'Seitenleiste einklappen');
  };

  applyCollapsedState(collapsed);

  toggleBtn.addEventListener('click', () => {
    collapsed = !collapsed;
    applyCollapsedState(collapsed);
    writeStorage(SIDEBAR_COLLAPSED_KEY, collapsed ? '1' : '0');
  });
}

function initNavGroups(shell: HTMLElement): void {
  const groupToggles = shell.querySelectorAll<HTMLButtonElement>('[data-nav-group-toggle]');
  if (groupToggles.length === 0) {
    return;
  }

  const storedState = readBooleanMap(NAV_GROUPS_KEY);

  for (const toggle of groupToggles) {
    const groupKey = toggle.dataset.navGroupToggle;
    const controlsId = toggle.getAttribute('aria-controls');
    if (!groupKey || !controlsId) {
      continue;
    }

    const list = document.getElementById(controlsId);
    if (!list) {
      continue;
    }

    const hasActive = toggle.dataset.hasActive === 'true';
    const initialExpanded = hasActive
      ? true
      : typeof storedState[groupKey] === 'boolean'
        ? storedState[groupKey]
        : toggle.getAttribute('aria-expanded') === 'true';

    toggle.setAttribute('aria-expanded', initialExpanded ? 'true' : 'false');
    list.hidden = !initialExpanded;

    toggle.addEventListener('click', () => {
      const nextExpanded = toggle.getAttribute('aria-expanded') !== 'true';
      toggle.setAttribute('aria-expanded', nextExpanded ? 'true' : 'false');
      list.hidden = !nextExpanded;
      const latest = readBooleanMap(NAV_GROUPS_KEY);
      latest[groupKey] = nextExpanded;
      writeBooleanMap(NAV_GROUPS_KEY, latest);
    });
  }
}

function initNavSubitems(shell: HTMLElement): void {
  const subToggles = shell.querySelectorAll<HTMLButtonElement>('[data-nav-sub-toggle]');
  if (subToggles.length === 0) {
    return;
  }

  const storedState = readBooleanMap(NAV_SUBITEMS_KEY);

  for (const toggle of subToggles) {
    const subKey = toggle.dataset.navSubToggle;
    const controlsId = toggle.getAttribute('aria-controls');
    if (!subKey || !controlsId) {
      continue;
    }

    const subList = document.getElementById(controlsId);
    if (!subList) {
      continue;
    }

    const applyExpanded = (expanded: boolean, persist: boolean): void => {
      toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
      subList.hidden = !expanded;
      if (persist) {
        const latest = readBooleanMap(NAV_SUBITEMS_KEY);
        latest[subKey] = expanded;
        writeBooleanMap(NAV_SUBITEMS_KEY, latest);
      }
    };

    const hasActiveChild = toggle.dataset.hasActiveChild === 'true';
    const initialExpanded = hasActiveChild
      ? true
      : typeof storedState[subKey] === 'boolean'
        ? storedState[subKey]
        : toggle.getAttribute('aria-expanded') === 'true';

    applyExpanded(initialExpanded, false);

    toggle.addEventListener('click', () => {
      const nextExpanded = toggle.getAttribute('aria-expanded') !== 'true';
      applyExpanded(nextExpanded, true);
    });

    toggle.addEventListener('keydown', (event: KeyboardEvent) => {
      const isExpanded = toggle.getAttribute('aria-expanded') === 'true';
      if (event.key === 'ArrowRight' && !isExpanded) {
        event.preventDefault();
        applyExpanded(true, true);
      } else if ((event.key === 'ArrowLeft' || event.key === 'Escape') && isExpanded) {
        event.preventDefault();
        applyExpanded(false, true);
      }
    });
  }
}

function initMobileDrawer(shell: HTMLElement): void {
  const openBtn = shell.querySelector<HTMLButtonElement>('[data-mobile-drawer-toggle]');
  const closeBtn = shell.querySelector<HTMLButtonElement>('[data-mobile-drawer-close]');
  const backdrop = shell.querySelector<HTMLElement>('[data-sidebar-backdrop]');
  const sidebar = shell.querySelector<HTMLElement>('[data-app-sidebar]');
  const topbar = shell.querySelector<HTMLElement>('.app-topbar');
  const main = shell.querySelector<HTMLElement>('.app-main');
  const footer = shell.querySelector<HTMLElement>('.app-footer');

  if (!openBtn || !backdrop || !sidebar) {
    return;
  }

  const syncDrawerInert = (isOpen: boolean): void => {
    const isMobile = window.innerWidth < DESKTOP_BREAKPOINT;
    sidebar.inert = isMobile && !isOpen;
    const lockBackground = isMobile && isOpen;
    if (topbar) {
      topbar.inert = lockBackground;
    }
    if (main) {
      main.inert = lockBackground;
    }
    if (footer) {
      footer.inert = lockBackground;
    }
    document.body.style.overflow = lockBackground ? 'hidden' : '';
  };

  syncDrawerInert(false);

  const setOpen = (isOpen: boolean, restoreFocus: boolean): void => {
    shell.classList.toggle('is-mobile-drawer-open', isOpen);
    openBtn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    backdrop.hidden = !isOpen;
    syncDrawerInert(isOpen);

    if (isOpen) {
      if (closeBtn) {
        closeBtn.focus();
      } else {
        const firstLink = sidebar.querySelector<HTMLElement>('a, button');
        firstLink?.focus();
      }
    } else if (restoreFocus) {
      openBtn.focus();
    }
  };

  openBtn.addEventListener('click', () => {
    const isOpen = shell.classList.contains('is-mobile-drawer-open');
    setOpen(!isOpen, isOpen);
  });

  closeBtn?.addEventListener('click', () => {
    setOpen(false, true);
  });

  backdrop.addEventListener('click', () => {
    setOpen(false, true);
  });

  document.addEventListener('keydown', (event: KeyboardEvent) => {
    if (event.key === 'Escape' && shell.classList.contains('is-mobile-drawer-open')) {
      setOpen(false, true);
    }
  });

  window.addEventListener('resize', () => {
    if (window.innerWidth >= DESKTOP_BREAKPOINT) {
      if (shell.classList.contains('is-mobile-drawer-open')) {
        setOpen(false, false);
      } else {
        syncDrawerInert(false);
      }
      return;
    }

    syncDrawerInert(shell.classList.contains('is-mobile-drawer-open'));
  });
}

function initTopbarPopovers(shell: HTMLElement): void {
  const triggers = Array.from(shell.querySelectorAll<HTMLButtonElement>('[data-shell-popover-trigger]'));
  if (triggers.length === 0) {
    return;
  }

  const getPopover = (trigger: HTMLButtonElement): HTMLElement | null => {
    const targetId = trigger.getAttribute('aria-controls');
    return targetId ? document.getElementById(targetId) : null;
  };

  const closeAll = (exceptTrigger: HTMLButtonElement | null): void => {
    for (const trigger of triggers) {
      if (trigger === exceptTrigger) {
        continue;
      }

      const popover = getPopover(trigger);
      trigger.setAttribute('aria-expanded', 'false');
      if (popover) {
        popover.hidden = true;
      }
    }
  };

  for (const trigger of triggers) {
    const popover = getPopover(trigger);
    if (!popover) {
      continue;
    }

    trigger.addEventListener('click', (event: MouseEvent) => {
      event.stopPropagation();
      const willOpen = popover.hidden;
      closeAll(trigger);
      popover.hidden = !willOpen;
      trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');

      if (willOpen) {
        const searchInput = popover.querySelector<HTMLInputElement>('[data-facility-switcher-filter]');
        if (searchInput) {
          searchInput.value = '';
          filterFacilityItems(popover, '');
          searchInput.focus();
        }
      }
    });

    const searchInput = popover.querySelector<HTMLInputElement>('[data-facility-switcher-filter]');
    if (searchInput) {
      searchInput.addEventListener('input', () => {
        filterFacilityItems(popover, searchInput.value);
      });
    }
  }

  document.addEventListener('click', (event: MouseEvent) => {
    const target = event.target;
    if (!(target instanceof Node)) {
      closeAll(null);
      return;
    }

    for (const trigger of triggers) {
      const popover = getPopover(trigger);
      if (trigger.contains(target) || popover?.contains(target)) {
        return;
      }
    }

    closeAll(null);
  });

  document.addEventListener('keydown', (event: KeyboardEvent) => {
    if (event.key !== 'Escape') {
      return;
    }

    let openedTrigger: HTMLButtonElement | null = null;
    for (const trigger of triggers) {
      const popover = getPopover(trigger);
      if (popover && !popover.hidden) {
        openedTrigger = trigger;
        break;
      }
    }

    if (openedTrigger) {
      closeAll(null);
      openedTrigger.focus();
    }
  });
}

function filterFacilityItems(popover: HTMLElement, query: string): void {
  const needle = query.trim().toLowerCase();
  const items = popover.querySelectorAll<HTMLElement>('[data-facility-switcher-item]');
  for (const item of items) {
    const label = (item.dataset.facilitySwitcherItem ?? '').toLowerCase();
    item.hidden = needle !== '' && !label.includes(needle);
  }
}

export function initAppShell(): void {
  const shell = document.querySelector<HTMLElement>('[data-app-shell]');
  const sidebar = shell?.querySelector<HTMLElement>('[data-app-sidebar]');
  if (!shell || !sidebar) {
    return;
  }

  initSidebarCollapse(shell, sidebar);
  initNavGroups(shell);
  initNavSubitems(shell);
  initMobileDrawer(shell);
  initTopbarPopovers(shell);
}
