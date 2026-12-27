const HOVER_CLOSE_DELAY_MS = 180;

interface InfoTipController {
  root: HTMLElement;
  trigger: HTMLButtonElement;
  panel: HTMLElement;
  pinned: boolean;
  closeTimer: number | null;
}

const controllers: InfoTipController[] = [];
let globalListenersAttached = false;

function clearTimer(controller: InfoTipController): void {
  if (controller.closeTimer !== null) {
    window.clearTimeout(controller.closeTimer);
    controller.closeTimer = null;
  }
}

function closeTip(controller: InfoTipController): void {
  clearTimer(controller);
  controller.pinned = false;
  controller.trigger.setAttribute('aria-expanded', 'false');
  controller.panel.hidden = true;
  controller.panel.classList.remove('is-align-right', 'is-align-left', 'is-above');
}

function pruneDetachedControllers(): void {
  for (let i = controllers.length - 1; i >= 0; i -= 1) {
    const item = controllers[i];
    if (item && !item.root.isConnected) {
      clearTimer(item);
      controllers.splice(i, 1);
    }
  }
}

function closeAllExcept(except: InfoTipController | null): void {
  pruneDetachedControllers();
  for (const item of controllers) {
    if (item !== except) {
      closeTip(item);
    }
  }
}

function positionPanel(controller: InfoTipController): void {
  const { panel } = controller;
  panel.classList.remove('is-align-right', 'is-align-left', 'is-above');

  const rect = panel.getBoundingClientRect();
  const viewportWidth = window.innerWidth;
  const viewportHeight = window.innerHeight;

  if (rect.right > viewportWidth - 12) {
    panel.classList.add('is-align-right');
  } else if (rect.left < 12) {
    panel.classList.add('is-align-left');
  }

  if (rect.bottom > viewportHeight - 12) {
    panel.classList.add('is-above');
  }
}

function openTip(controller: InfoTipController, pin: boolean): void {
  clearTimer(controller);
  closeAllExcept(controller);
  if (pin) {
    controller.pinned = true;
  }
  controller.trigger.setAttribute('aria-expanded', 'true');
  controller.panel.hidden = false;
  positionPanel(controller);
}

function scheduleHoverClose(controller: InfoTipController): void {
  if (controller.pinned) {
    return;
  }
  clearTimer(controller);
  controller.closeTimer = window.setTimeout(() => {
    if (!controller.pinned) {
      closeTip(controller);
    }
  }, HOVER_CLOSE_DELAY_MS);
}

function ensureGlobalListeners(): void {
  if (globalListenersAttached) {
    return;
  }
  globalListenersAttached = true;

  document.addEventListener('click', (event) => {
    pruneDetachedControllers();
    const target = event.target;
    if (!(target instanceof Node)) {
      closeAllExcept(null);
      return;
    }

    for (const controller of controllers) {
      if (controller.root.contains(target)) {
        return;
      }
    }

    closeAllExcept(null);
  });

  document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') {
      return;
    }
    pruneDetachedControllers();
    for (const controller of controllers) {
      if (!controller.panel.hidden) {
        const shouldRestoreFocus =
          document.activeElement instanceof Node && controller.root.contains(document.activeElement);
        closeTip(controller);
        if (shouldRestoreFocus) {
          controller.trigger.focus();
        }
      }
    }
  });
}

export function bindInfoPopover(root: HTMLElement): void {
  if (root.dataset.infoTipBound === '1') {
    return;
  }
  const trigger = root.querySelector<HTMLButtonElement>('[data-info-tip-trigger]');
  const panel = root.querySelector<HTMLElement>('[data-info-tip-panel]');
  if (!trigger || !panel) {
    return;
  }

  root.dataset.infoTipBound = '1';
  ensureGlobalListeners();
  pruneDetachedControllers();

  const controller: InfoTipController = {
    root,
    trigger,
    panel,
    pinned: false,
    closeTimer: null,
  };
  controllers.push(controller);

  trigger.addEventListener('click', (event) => {
    event.preventDefault();
    event.stopPropagation();

    if (controller.pinned && !controller.panel.hidden) {
      closeTip(controller);
      return;
    }
    openTip(controller, true);
  });

  root.addEventListener('mouseenter', () => {
    openTip(controller, controller.pinned);
  });

  root.addEventListener('mouseleave', () => {
    scheduleHoverClose(controller);
  });

  trigger.addEventListener('focus', () => {
    openTip(controller, controller.pinned);
  });

  root.addEventListener('focusout', (event) => {
    const nextFocus = event.relatedTarget;
    if (nextFocus instanceof Node && root.contains(nextFocus)) {
      return;
    }
    scheduleHoverClose(controller);
  });
}

export function initInfoPopovers(): void {
  const roots = Array.from(document.querySelectorAll<HTMLElement>('[data-info-tip]'));
  for (const root of roots) {
    bindInfoPopover(root);
  }
}
