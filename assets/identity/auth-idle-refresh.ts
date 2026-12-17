const CHECK_INTERVAL_MS = 60_000;

function hasOpenDialog(): boolean {
  return document.querySelector('dialog[open]') !== null;
}

function hasNonEmptyCredentialInput(root: HTMLElement): boolean {
  const inputs = root.querySelectorAll<HTMLInputElement>(
    'input[type="email"], input[type="password"], input[name="_username"], input[name="email"], input[name="password"], input[name="_password"]'
  );
  for (const input of inputs) {
    if (input.type === 'password' ? input.value !== '' : input.value.trim() !== '') {
      return true;
    }
  }

  return false;
}

export function initAuthIdleAutoRefresh(root?: HTMLElement | null): void {
  const target =
    root ?? document.querySelector<HTMLElement>('[data-auth-auto-refresh-seconds], [data-kiosk-auto-refresh-seconds]');
  if (!target) {
    return;
  }

  if (target.dataset.authIdleRefreshBound === 'true') {
    return;
  }

  const rawSeconds = target.dataset.authAutoRefreshSeconds ?? target.dataset.kioskAutoRefreshSeconds ?? '';
  const refreshSeconds = Number.parseInt(rawSeconds, 10);
  if (!Number.isFinite(refreshSeconds) || refreshSeconds <= 0) {
    return;
  }

  target.dataset.authIdleRefreshBound = 'true';

  const thresholdMs = refreshSeconds * 1000;
  let lastInteractionAt = Date.now();
  let reloading = false;

  const recordInteraction = (): void => {
    lastInteractionAt = Date.now();
  };

  const canSafelyReload = (): boolean => {
    if (hasOpenDialog()) {
      return false;
    }

    if (hasNonEmptyCredentialInput(target)) {
      return false;
    }

    return true;
  };

  const maybeReload = (): void => {
    if (reloading || document.visibilityState === 'hidden') {
      return;
    }

    if (Date.now() - lastInteractionAt < thresholdMs) {
      return;
    }

    if (!canSafelyReload()) {
      return;
    }

    reloading = true;
    window.location.reload();
  };

  document.addEventListener('pointerdown', recordInteraction, { passive: true });
  document.addEventListener('keydown', recordInteraction, { passive: true });
  document.addEventListener('touchstart', recordInteraction, { passive: true });
  document.addEventListener('input', recordInteraction, { passive: true });

  window.setInterval(maybeReload, CHECK_INTERVAL_MS);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      maybeReload();
    }
  });
}
