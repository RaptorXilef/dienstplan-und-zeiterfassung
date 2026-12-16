interface BeforeInstallPromptEvent extends Event {
  prompt(): Promise<void>;
  readonly userChoice: Promise<{ outcome: 'accepted' | 'dismissed'; platform: string }>;
}

function initKioskPwa(): void {
  const swHost = document.querySelector<HTMLElement>('[data-sw-url]');
  if (swHost && 'serviceWorker' in navigator) {
    const swUrl = swHost.dataset.swUrl ?? '';
    const swScope = swHost.dataset.swScope ?? '';
    if (swUrl !== '' && swScope !== '') {
      void navigator.serviceWorker.register(swUrl, { scope: swScope }).catch(() => {
        // Ignore service worker registration errors in unsupported or restricted contexts
      });
    }
  }

  const installBtn = document.querySelector<HTMLButtonElement>('[data-kiosk-install-btn]');
  if (!installBtn) {
    return;
  }

  let deferredPrompt: BeforeInstallPromptEvent | null = null;

  window.addEventListener('beforeinstallprompt', (event: Event) => {
    event.preventDefault();
    deferredPrompt = event as BeforeInstallPromptEvent;
    installBtn.hidden = false;
  });

  window.addEventListener('appinstalled', () => {
    deferredPrompt = null;
    installBtn.hidden = true;
  });

  installBtn.addEventListener('click', () => {
    if (!deferredPrompt) {
      return;
    }
    const promptEvent = deferredPrompt;
    deferredPrompt = null;
    void promptEvent
      .prompt()
      .then(() => promptEvent.userChoice)
      .then((choice) => {
        if (choice.outcome === 'accepted') {
          installBtn.hidden = true;
        }
      });
  });
}

function initCopyKioskUrlButtons(): void {
  const buttons = document.querySelectorAll<HTMLButtonElement>('[data-copy-kiosk-url]');
  for (const button of buttons) {
    const url = button.dataset.copyKioskUrl;
    if (!url) {
      continue;
    }

    const originalLabel = button.textContent?.trim() || 'Link kopieren';
    button.addEventListener('click', () => {
      if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        void navigator.clipboard.writeText(url).then(
          () => {
            button.textContent = 'Kopiert';
            window.setTimeout(() => {
              button.textContent = originalLabel;
            }, 2000);
          },
          () => {
            button.textContent = 'Kopieren fehlgeschlagen';
            window.setTimeout(() => {
              button.textContent = originalLabel;
            }, 2000);
          }
        );
      }
    });
  }
}

function updateDialogAvatar(
  avatarContainer: HTMLElement | null,
  initialsElement: HTMLElement | null,
  avatarUrl: string,
  displayName: string,
  initials: string
): void {
  if (!avatarContainer) {
    return;
  }

  const existingImg = avatarContainer.querySelector<HTMLImageElement>('img.avatar-img');
  if (avatarUrl !== '') {
    if (existingImg) {
      existingImg.src = avatarUrl;
      existingImg.alt = displayName;
    } else {
      const img = document.createElement('img');
      img.className = 'avatar-img';
      img.src = avatarUrl;
      img.alt = displayName;
      avatarContainer.appendChild(img);
    }

    if (initialsElement) {
      initialsElement.hidden = true;
    }
    return;
  }

  if (existingImg) {
    existingImg.remove();
  }

  if (initialsElement) {
    initialsElement.textContent = initials;
    initialsElement.hidden = false;
  }
}

function initKioskIdleAutoRefresh(
  kioskRoot: HTMLElement,
  pinDialog: HTMLDialogElement,
  forgetDialog: Element | null
): void {
  const rawSeconds = kioskRoot.dataset.kioskAutoRefreshSeconds ?? '';
  const refreshSeconds = Number.parseInt(rawSeconds, 10);
  if (!Number.isFinite(refreshSeconds) || refreshSeconds <= 0) {
    return;
  }

  const thresholdMs = refreshSeconds * 1000;
  const checkIntervalMs = 60_000;
  const emailInput = kioskRoot.querySelector<HTMLInputElement>('#kiosk-login-email');
  const passwordInput = kioskRoot.querySelector<HTMLInputElement>('#kiosk-login-password');

  let lastInteractionAt = Date.now();
  let reloading = false;

  const recordInteraction = (): void => {
    lastInteractionAt = Date.now();
  };

  const canSafelyReload = (): boolean => {
    if (pinDialog.open) {
      return false;
    }

    if (forgetDialog instanceof HTMLDialogElement && forgetDialog.open) {
      return false;
    }

    if (emailInput && emailInput.value.trim() !== '') {
      return false;
    }

    if (passwordInput && passwordInput.value !== '') {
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

  window.setInterval(maybeReload, checkIntervalMs);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      maybeReload();
    }
  });
}

export function initKioskLoginUi(): void {
  initCopyKioskUrlButtons();
  initKioskPwa();

  const kioskRoot = document.querySelector<HTMLElement>('[data-kiosk-page]');
  if (!kioskRoot) {
    return;
  }

  const pinDialog = document.getElementById('kiosk-pin-dialog');
  if (!(pinDialog instanceof HTMLDialogElement)) {
    return;
  }

  const dialogName = pinDialog.querySelector<HTMLElement>('[data-kiosk-dialog-name]');
  const dialogAvatar = pinDialog.querySelector<HTMLElement>('[data-kiosk-dialog-avatar]');
  const dialogInitials = pinDialog.querySelector<HTMLElement>('[data-kiosk-dialog-initials]');
  const userIdInput = pinDialog.querySelector<HTMLInputElement>('[data-kiosk-pin-user-id]');
  const pinInput = pinDialog.querySelector<HTMLInputElement>('[data-kiosk-pin-input]');
  const openForgetButton = pinDialog.querySelector<HTMLButtonElement>('[data-kiosk-open-forget]');

  const forgetDialog = document.getElementById('kiosk-forget-dialog');
  const forgetName =
    forgetDialog instanceof HTMLDialogElement
      ? forgetDialog.querySelector<HTMLElement>('[data-kiosk-forget-name]')
      : null;
  const forgetUserIdInput =
    forgetDialog instanceof HTMLDialogElement
      ? forgetDialog.querySelector<HTMLInputElement>('[data-kiosk-forget-user-id]')
      : null;

  initKioskIdleAutoRefresh(kioskRoot, pinDialog, forgetDialog);

  let activeUserId = '';
  let activeDisplayName = '';

  const cardTriggers = kioskRoot.querySelectorAll<HTMLButtonElement>('[data-kiosk-card-trigger]');
  for (const trigger of cardTriggers) {
    trigger.addEventListener('click', () => {
      const userId = trigger.dataset.userId ?? '';
      const displayName = trigger.dataset.displayName ?? '';
      const initials = trigger.dataset.initials ?? '?';
      const avatarUrl = trigger.dataset.avatarUrl ?? '';

      activeUserId = userId;
      activeDisplayName = displayName;

      if (dialogName) {
        dialogName.textContent = displayName !== '' ? displayName : 'PIN eingeben';
      }

      updateDialogAvatar(dialogAvatar, dialogInitials, avatarUrl, displayName, initials);

      if (userIdInput) {
        userIdInput.value = userId;
      }

      if (pinInput) {
        pinInput.value = '';
      }

      if (!pinDialog.open) {
        pinDialog.showModal();
      }

      pinInput?.focus();
    });
  }

  const maxLength = pinInput && pinInput.maxLength > 0 ? pinInput.maxLength : 12;

  const digitButtons = pinDialog.querySelectorAll<HTMLButtonElement>('[data-kiosk-digit]');
  for (const button of digitButtons) {
    button.addEventListener('click', () => {
      const digit = button.dataset.kioskDigit ?? '';
      if (!pinInput || digit === '' || pinInput.value.length >= maxLength) {
        return;
      }

      pinInput.value += digit;
      pinInput.focus();
    });
  }

  const clearButton = pinDialog.querySelector<HTMLButtonElement>('[data-kiosk-key-clear]');
  if (clearButton) {
    clearButton.addEventListener('click', () => {
      if (!pinInput) {
        return;
      }
      pinInput.value = '';
      pinInput.focus();
    });
  }

  const backspaceButton = pinDialog.querySelector<HTMLButtonElement>('[data-kiosk-key-backspace]');
  if (backspaceButton) {
    backspaceButton.addEventListener('click', () => {
      if (!pinInput) {
        return;
      }
      pinInput.value = pinInput.value.slice(0, -1);
      pinInput.focus();
    });
  }

  if (openForgetButton && forgetDialog instanceof HTMLDialogElement) {
    openForgetButton.addEventListener('click', () => {
      if (forgetName) {
        forgetName.textContent = activeDisplayName;
      }
      if (forgetUserIdInput) {
        forgetUserIdInput.value = activeUserId;
      }

      if (pinDialog.open) {
        pinDialog.close();
      }

      if (!forgetDialog.open) {
        forgetDialog.showModal();
      }
    });
  }
}
