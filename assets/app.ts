import './styles/app.css';

function initDialogs(): void {
  const openTriggers = document.querySelectorAll<HTMLElement>('[data-dialog-open]');
  for (const trigger of openTriggers) {
    const targetId = trigger.dataset.dialogOpen;
    if (!targetId) {
      continue;
    }

    trigger.addEventListener('click', () => {
      const dialog = document.getElementById(targetId);
      if (dialog instanceof HTMLDialogElement && !dialog.open) {
        dialog.showModal();
      }
    });
  }

  const closeTriggers = document.querySelectorAll<HTMLElement>('[data-dialog-close]');
  for (const trigger of closeTriggers) {
    trigger.addEventListener('click', () => {
      const dialog = trigger.closest('dialog');
      if (dialog instanceof HTMLDialogElement && dialog.open) {
        dialog.close();
      }
    });
  }

  const dialogs = document.querySelectorAll<HTMLDialogElement>('dialog.app-dialog');
  for (const dialog of dialogs) {
    dialog.addEventListener('click', (event: MouseEvent) => {
      if (event.target === dialog) {
        dialog.close();
      }
    });
  }
}

function initWorkspace(): void {
  const root = document.documentElement;
  root.dataset.appReady = 'true';
  initDialogs();
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initWorkspace, { once: true });
} else {
  initWorkspace();
}
