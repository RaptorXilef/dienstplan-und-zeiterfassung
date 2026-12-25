export type ThemePreference = 'system' | 'light' | 'dark';

const THEME_COOKIE_NAME = 'dp_theme';
const THEME_COOKIE_MAX_AGE_SECONDS = 31_536_000;

const THEME_SETTINGS_LABELS: Record<ThemePreference, string> = {
  system: 'System (geraeteabhaengig)',
  light: 'Hell',
  dark: 'Dunkel',
};

export function isThemePreference(value: string | undefined): value is ThemePreference {
  return value === 'system' || value === 'light' || value === 'dark';
}

export function buildThemeCookieValue(theme: ThemePreference, isSecureProtocol: boolean): string {
  const secureFlag = isSecureProtocol ? '; Secure' : '';
  return `${THEME_COOKIE_NAME}=${theme}; Path=/; Max-Age=${THEME_COOKIE_MAX_AGE_SECONDS}; SameSite=Lax${secureFlag}`;
}

function writeThemeCookie(theme: ThemePreference): void {
  // biome-ignore lint/suspicious/noDocumentCookie: synchronous dp_theme cookie sync for immediate zero-FOUC server reloads across all browsers
  document.cookie = buildThemeCookieValue(theme, window.location.protocol === 'https:');
}

function syncThemeUi(theme: ThemePreference): void {
  document.documentElement.dataset.theme = theme;

  const optionButtons = document.querySelectorAll<HTMLButtonElement>('[data-theme-option]');
  for (const button of optionButtons) {
    const isActive = button.dataset.themeOption === theme;
    button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
  }

  const themeSelects = document.querySelectorAll<HTMLSelectElement>('select[data-theme-select]');
  for (const select of themeSelects) {
    select.value = theme;
  }

  const activeBadges = document.querySelectorAll<HTMLElement>('[data-theme-active-badge]');
  for (const badge of activeBadges) {
    badge.textContent = `Aktiv: ${THEME_SETTINGS_LABELS[theme]}`;
  }
}

function showStatusMessage(container: HTMLElement, message: string, isError: boolean): void {
  const statusEl = container.querySelector<HTMLElement>('[data-theme-status]');
  if (!statusEl) {
    return;
  }

  if (message === '') {
    statusEl.textContent = '';
    statusEl.hidden = true;
    statusEl.classList.remove('theme-switcher-status--error');
    return;
  }

  statusEl.textContent = message;
  statusEl.hidden = false;
  statusEl.classList.toggle('theme-switcher-status--error', isError);
}

async function persistThemeToServer(
  container: HTMLElement,
  saveUrl: string,
  csrfToken: string,
  theme: ThemePreference
): Promise<void> {
  const body = new URLSearchParams();
  body.set('_token', csrfToken);
  body.set('theme', theme);

  try {
    const response = await fetch(saveUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: body.toString(),
    });

    if (!response.ok) {
      showStatusMessage(container, 'Design-Modus lokal aktiv - Speichern im Konto fehlgeschlagen.', true);
      return;
    }

    showStatusMessage(container, '', false);
  } catch {
    showStatusMessage(container, 'Design-Modus lokal aktiv - Server derzeit nicht erreichbar.', true);
  }
}

export function initThemeSwitcher(): void {
  const containers = document.querySelectorAll<HTMLElement>('[data-theme-switcher]');
  for (const container of containers) {
    if (container.dataset.themeSwitcherBound === 'true') {
      continue;
    }
    container.dataset.themeSwitcherBound = 'true';

    const buttons = container.querySelectorAll<HTMLButtonElement>('[data-theme-option]');
    for (const button of buttons) {
      button.addEventListener('click', (event: MouseEvent) => {
        const nextTheme = button.dataset.themeOption;
        if (!isThemePreference(nextTheme)) {
          return;
        }

        const saveUrl = container.dataset.themeSaveUrl;
        const csrfToken = container.dataset.themeCsrfToken;

        if (saveUrl && csrfToken && button.type === 'submit') {
          event.preventDefault();
        }

        syncThemeUi(nextTheme);
        writeThemeCookie(nextTheme);

        if (saveUrl && csrfToken) {
          void persistThemeToServer(container, saveUrl, csrfToken, nextTheme);
        }
      });
    }
  }
}
