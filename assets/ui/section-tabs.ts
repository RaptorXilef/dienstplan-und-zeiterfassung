interface TabEntry {
  button: HTMLButtonElement;
  panel: HTMLElement;
  key: string;
  panelId: string;
}

const STORAGE_PREFIX = 'dp_section_tab:';

function readStoredTab(storageKey: string): string | null {
  try {
    return window.sessionStorage.getItem(storageKey);
  } catch {
    return null;
  }
}

function writeStoredTab(storageKey: string, value: string): void {
  try {
    window.sessionStorage.setItem(storageKey, value);
  } catch {
    // Ignore storage failures in restricted browser contexts.
  }
}

function findTabByHash(
  entries: TabEntry[],
  rawHash: string
): { entry: TabEntry; scrollTarget: HTMLElement | null } | null {
  const hash = rawHash.replace(/^#/, '');
  if (!hash) {
    return null;
  }

  for (const entry of entries) {
    if (hash === `tab-${entry.key}` || hash === entry.key || hash === entry.panelId) {
      return { entry, scrollTarget: null };
    }
  }

  const targetEl = document.getElementById(hash);
  if (targetEl) {
    for (const entry of entries) {
      if (entry.panel === targetEl || entry.panel.contains(targetEl)) {
        return { entry, scrollTarget: targetEl };
      }
    }
  }

  return null;
}

function findTabWithError(entries: TabEntry[]): TabEntry | null {
  for (const entry of entries) {
    if (entry.panel.querySelector('.is-invalid, .flash-error, [aria-invalid="true"]')) {
      return entry;
    }
  }
  return null;
}

export function initSectionTabs(): void {
  const roots = Array.from(document.querySelectorAll<HTMLElement>('[data-section-tabs]'));
  if (roots.length === 0) {
    return;
  }

  for (const root of roots) {
    const tablist = root.querySelector<HTMLElement>('[role="tablist"]');
    if (!tablist || tablist.closest('[data-section-tabs]') !== root) {
      continue;
    }

    const buttons = Array.from(
      tablist.querySelectorAll<HTMLButtonElement>('button[role="tab"][data-tab-target]')
    ).filter((btn) => btn.closest('[data-section-tabs]') === root);

    const entries: TabEntry[] = [];
    for (const button of buttons) {
      const panelId = button.dataset.tabTarget ?? '';
      if (!panelId) {
        continue;
      }
      const panel = document.getElementById(panelId);
      if (!(panel instanceof HTMLElement) || panel.closest('[data-section-tabs]') !== root) {
        continue;
      }
      const key = button.dataset.tabKey ?? panelId;
      entries.push({ button, panel, key, panelId });
    }

    const firstEntry = entries[0];
    if (!firstEntry) {
      continue;
    }

    const storageScope = root.dataset.sectionTabs || window.location.pathname;
    const storageKey = `${STORAGE_PREFIX}${window.location.pathname}${storageScope !== window.location.pathname ? `:${storageScope}` : ''}`;

    const activate = (target: TabEntry, options: { syncHash: boolean; focusTab: boolean }): void => {
      for (const entry of entries) {
        const isActive = entry === target;
        entry.button.setAttribute('aria-selected', isActive ? 'true' : 'false');
        entry.button.tabIndex = isActive ? 0 : -1;
        entry.panel.hidden = !isActive;
      }

      // Optional shared elements bound to specific tabs (e.g. a shared form footer across Tab 1 & Tab 2).
      const scopedElements = root.querySelectorAll<HTMLElement>('[data-tab-visible-for]');
      for (const el of scopedElements) {
        if (el.closest('[data-section-tabs]') !== root) {
          continue;
        }
        const allowedKeys = (el.dataset.tabVisibleFor ?? '')
          .split(',')
          .map((item) => item.trim())
          .filter((item) => item.length > 0);
        el.hidden = !allowedKeys.includes(target.key) && !allowedKeys.includes(target.panelId);
      }

      writeStoredTab(storageKey, target.key);

      if (options.syncHash) {
        const nextHash = `#tab-${target.key}`;
        if (window.location.hash !== nextHash) {
          window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}${nextHash}`);
        }
      }

      if (options.focusTab) {
        target.button.focus();
      }
    };

    const resolveInitial = (): { entry: TabEntry; scrollTarget: HTMLElement | null } => {
      const errorTab = findTabWithError(entries);
      if (errorTab) {
        return { entry: errorTab, scrollTarget: null };
      }

      const hashMatch = findTabByHash(entries, window.location.hash);
      if (hashMatch) {
        return hashMatch;
      }

      const stored = readStoredTab(storageKey);
      if (stored) {
        const storedMatch = entries.find((entry) => entry.key === stored || entry.panelId === stored);
        if (storedMatch) {
          return { entry: storedMatch, scrollTarget: null };
        }
      }

      const preselected = entries.find((entry) => entry.button.getAttribute('aria-selected') === 'true');
      return { entry: preselected ?? firstEntry, scrollTarget: null };
    };

    const getActiveEntry = (): TabEntry => {
      return entries.find((entry) => entry.button.getAttribute('aria-selected') === 'true') ?? firstEntry;
    };

    const requestActivate = (target: TabEntry, options: { syncHash: boolean; focusTab: boolean }): void => {
      const current = getActiveEntry();
      if (current === target) {
        activate(target, options);
        return;
      }

      const beforeChangeEvent = new CustomEvent('section-tab:before-change', {
        bubbles: true,
        cancelable: true,
        detail: {
          fromKey: current.key,
          toKey: target.key,
          fromPanel: current.panel,
          toPanel: target.panel,
          proceed: () => {
            activate(target, options);
          },
        },
      });

      const allowed = root.dispatchEvent(beforeChangeEvent);
      if (allowed) {
        activate(target, options);
      }
    };

    const initial = resolveInitial();
    activate(initial.entry, { syncHash: false, focusTab: false });
    if (initial.scrollTarget) {
      initial.scrollTarget.scrollIntoView({ block: 'start' });
    }

    for (let index = 0; index < entries.length; index += 1) {
      const entry = entries[index];
      if (!entry) {
        continue;
      }
      entry.button.addEventListener('click', () => {
        requestActivate(entry, { syncHash: true, focusTab: false });
      });

      entry.button.addEventListener('keydown', (event: KeyboardEvent) => {
        let nextIndex: number | null = null;
        if (event.key === 'ArrowRight') {
          nextIndex = (index + 1) % entries.length;
        } else if (event.key === 'ArrowLeft') {
          nextIndex = (index - 1 + entries.length) % entries.length;
        } else if (event.key === 'Home') {
          nextIndex = 0;
        } else if (event.key === 'End') {
          nextIndex = entries.length - 1;
        }

        if (nextIndex !== null) {
          const nextEntry = entries[nextIndex];
          if (nextEntry) {
            event.preventDefault();
            requestActivate(nextEntry, { syncHash: true, focusTab: true });
          }
        }
      });
    }

    root.addEventListener(
      'invalid',
      (event: Event) => {
        const target = event.target;
        if (!(target instanceof HTMLElement)) {
          return;
        }
        let ancestor = target.parentElement;
        while (ancestor) {
          if (ancestor instanceof HTMLDetailsElement && !ancestor.open) {
            ancestor.open = true;
          }
          ancestor = ancestor.parentElement;
        }
        const owner = entries.find((entry) => entry.panel.contains(target));
        if (owner?.panel.hidden) {
          activate(owner, { syncHash: true, focusTab: false });
        }
      },
      true
    );

    window.addEventListener('hashchange', () => {
      const match = findTabByHash(entries, window.location.hash);
      if (match) {
        activate(match.entry, { syncHash: false, focusTab: false });
        if (match.scrollTarget) {
          match.scrollTarget.scrollIntoView({ block: 'start' });
        }
      }
    });
  }
}
