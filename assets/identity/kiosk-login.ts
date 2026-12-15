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

export function initKioskLoginUi(): void {
  initCopyKioskUrlButtons();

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
