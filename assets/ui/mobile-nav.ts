export function initMobileNav(): void {
  const toggle = document.querySelector<HTMLButtonElement>('[data-mobile-nav-toggle]');
  const panel = document.querySelector<HTMLElement>('[data-mobile-nav-panel]');
  if (!toggle || !panel) {
    return;
  }

  const setOpen = (isOpen: boolean): void => {
    toggle.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
    panel.classList.toggle('is-open', isOpen);
  };

  toggle.addEventListener('click', () => {
    const currentlyOpen = toggle.getAttribute('aria-expanded') === 'true';
    setOpen(!currentlyOpen);
  });

  document.addEventListener('keydown', (event: KeyboardEvent) => {
    if (event.key === 'Escape' && toggle.getAttribute('aria-expanded') === 'true') {
      setOpen(false);
      toggle.focus();
    }
  });

  const desktopQuery = window.matchMedia('(min-width: 901px)');
  desktopQuery.addEventListener('change', (event: MediaQueryListEvent) => {
    if (event.matches) {
      setOpen(false);
    }
  });
}
