import { initAuthIdleAutoRefresh } from './auth-idle-refresh.ts';

interface BeforeInstallPromptEvent extends Event {
  prompt(): Promise<void>;
  readonly userChoice: Promise<{ outcome: 'accepted' | 'dismissed'; platform: string }>;
}

export function shouldShowKioskPwaHelpTrigger(isStandalone: boolean, hasInstallPrompt: boolean): boolean {
  return !isStandalone && !hasInstallPrompt;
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
  const pwaHelpTrigger = document.querySelector<HTMLButtonElement>('[data-kiosk-pwa-help-trigger]');
  const pwaHelpDetails = document.querySelector<HTMLDetailsElement>('[data-kiosk-pwa-help]');

  const isStandalone =
    (typeof window.matchMedia === 'function' && window.matchMedia('(display-mode: standalone)').matches) ||
    Boolean((navigator as Navigator & { standalone?: boolean }).standalone);

  if (pwaHelpTrigger) {
    pwaHelpTrigger.hidden = !shouldShowKioskPwaHelpTrigger(isStandalone, false);
    pwaHelpTrigger.addEventListener('click', () => {
      if (!pwaHelpDetails) {
        return;
      }
      pwaHelpDetails.open = true;
      pwaHelpDetails.scrollIntoView({ behavior: 'smooth', block: 'start' });
      pwaHelpDetails.querySelector<HTMLElement>('summary')?.focus();
    });
  }

  if (!installBtn) {
    return;
  }

  let deferredPrompt: BeforeInstallPromptEvent | null = null;

  window.addEventListener('beforeinstallprompt', (event: Event) => {
    event.preventDefault();
    deferredPrompt = event as BeforeInstallPromptEvent;
    installBtn.hidden = false;
    if (pwaHelpTrigger) {
      pwaHelpTrigger.hidden = true;
    }
  });

  window.addEventListener('appinstalled', () => {
    deferredPrompt = null;
    installBtn.hidden = true;
    if (pwaHelpTrigger) {
      pwaHelpTrigger.hidden = true;
    }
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
          if (pwaHelpTrigger) {
            pwaHelpTrigger.hidden = true;
          }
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

export function resolveKioskPinInputMode(isFinePointer: boolean, manualKeyboardEnabled: boolean): 'numeric' | 'none' {
  if (isFinePointer || manualKeyboardEnabled) {
    return 'numeric';
  }
  return 'none';
}

export function shouldFocusKioskPinInput(isFinePointer: boolean, manualKeyboardEnabled: boolean): boolean {
  return isFinePointer || manualKeyboardEnabled;
}

export function shouldHideKioskKeypad(manualKeyboardEnabled: boolean): boolean {
  return manualKeyboardEnabled;
}

export function shouldDisableNewPinFields(useExistingPinChecked: boolean): boolean {
  return useExistingPinChecked;
}

function initKioskPinSetupUi(): void {
  const form = document.querySelector<HTMLFormElement>('[data-kiosk-pin-setup-form]');
  if (!form) {
    return;
  }

  const useExistingCheckbox = form.querySelector<HTMLInputElement>('[data-kiosk-use-existing-pin]');
  const newPinFieldsWrap = form.querySelector<HTMLElement>('[data-kiosk-new-pin-fields]');
  const pinInput = form.querySelector<HTMLInputElement>('#kiosk-setup-pin');
  const pinConfirmInput = form.querySelector<HTMLInputElement>('#kiosk-setup-pin-confirm');

  if (!useExistingCheckbox || !newPinFieldsWrap) {
    return;
  }

  const syncNewPinFields = (focusOnReveal: boolean): void => {
    const hideNewPin = shouldDisableNewPinFields(useExistingCheckbox.checked);
    newPinFieldsWrap.hidden = hideNewPin;

    for (const input of [pinInput, pinConfirmInput]) {
      if (!input) {
        continue;
      }
      input.disabled = hideNewPin;
      input.required = !hideNewPin;
      if (hideNewPin) {
        input.value = '';
      }
    }

    if (!hideNewPin && focusOnReveal && pinInput) {
      pinInput.focus();
    }
  };

  useExistingCheckbox.addEventListener('change', () => {
    syncNewPinFields(true);
  });

  syncNewPinFields(false);
}

export function initKioskLoginUi(): void {
  initCopyKioskUrlButtons();
  initKioskPwa();
  initKioskPinSetupUi();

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
  const keypad = pinDialog.querySelector<HTMLElement>('[data-kiosk-keypad]');
  const toggleKeyboardButton = pinDialog.querySelector<HTMLButtonElement>('[data-kiosk-toggle-keyboard]');
  const deviceOptions = pinDialog.querySelector<HTMLDetailsElement>('[data-kiosk-device-options]');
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

  initAuthIdleAutoRefresh(kioskRoot);

  const isFinePointer = typeof window.matchMedia === 'function' && window.matchMedia('(pointer: fine)').matches;
  let manualKeyboardEnabled = false;
  let activeUserId = '';
  let activeDisplayName = '';

  const syncKeyboardMode = (focusIfAllowed: boolean): void => {
    const mode = resolveKioskPinInputMode(isFinePointer, manualKeyboardEnabled);
    if (pinInput) {
      pinInput.setAttribute('inputmode', mode);
    }
    if (keypad) {
      keypad.hidden = shouldHideKioskKeypad(manualKeyboardEnabled);
    }
    if (toggleKeyboardButton) {
      toggleKeyboardButton.textContent = manualKeyboardEnabled ? 'Ziffernfeld nutzen' : 'Tastatur nutzen';
      toggleKeyboardButton.setAttribute('aria-pressed', manualKeyboardEnabled ? 'true' : 'false');
    }
    if (focusIfAllowed && pinInput && shouldFocusKioskPinInput(isFinePointer, manualKeyboardEnabled)) {
      pinInput.focus();
    }
  };

  if (toggleKeyboardButton) {
    toggleKeyboardButton.addEventListener('click', () => {
      manualKeyboardEnabled = !manualKeyboardEnabled;
      syncKeyboardMode(false);
      if (manualKeyboardEnabled && pinInput) {
        pinInput.focus();
      }
    });
  }

  const cardTriggers = kioskRoot.querySelectorAll<HTMLButtonElement>('[data-kiosk-card-trigger]');
  for (const trigger of cardTriggers) {
    trigger.addEventListener('click', () => {
      const userId = trigger.dataset.userId ?? '';
      const displayName = trigger.dataset.displayName ?? '';
      const initials = trigger.dataset.initials ?? '?';
      const avatarUrl = trigger.dataset.avatarUrl ?? '';

      activeUserId = userId;
      activeDisplayName = displayName;
      manualKeyboardEnabled = false;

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

      if (deviceOptions) {
        deviceOptions.open = false;
      }

      if (!pinDialog.open) {
        pinDialog.showModal();
      }

      syncKeyboardMode(true);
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
      if (shouldFocusKioskPinInput(isFinePointer, manualKeyboardEnabled)) {
        pinInput.focus();
      }
    });
  }

  const clearButton = pinDialog.querySelector<HTMLButtonElement>('[data-kiosk-key-clear]');
  if (clearButton) {
    clearButton.addEventListener('click', () => {
      if (!pinInput) {
        return;
      }
      pinInput.value = '';
      if (shouldFocusKioskPinInput(isFinePointer, manualKeyboardEnabled)) {
        pinInput.focus();
      }
    });
  }

  const backspaceButton = pinDialog.querySelector<HTMLButtonElement>('[data-kiosk-key-backspace]');
  if (backspaceButton) {
    backspaceButton.addEventListener('click', () => {
      if (!pinInput) {
        return;
      }
      pinInput.value = pinInput.value.slice(0, -1);
      if (shouldFocusKioskPinInput(isFinePointer, manualKeyboardEnabled)) {
        pinInput.focus();
      }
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
