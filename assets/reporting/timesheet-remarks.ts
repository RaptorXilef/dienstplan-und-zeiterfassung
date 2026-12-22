function resolveSafeRelativeTarget(rawUrl: string): string | null {
  try {
    const parsed = new URL(rawUrl, window.location.origin);
    if (parsed.origin !== window.location.origin) {
      return null;
    }

    const relative = `${parsed.pathname}${parsed.search}${parsed.hash}`;
    if (!relative.startsWith('/') || relative.startsWith('//')) {
      return null;
    }

    return relative;
  } catch {
    return null;
  }
}

export function initTimesheetRemarksGuard(): void {
  const remarkForms = Array.from(document.querySelectorAll<HTMLFormElement>('[data-timesheet-remarks-form]'));
  if (remarkForms.length === 0) {
    return;
  }

  const dialog = document.getElementById('timesheet-unsaved-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const saveAndLeaveBtn = dialog.querySelector<HTMLButtonElement>('[data-timesheet-save-and-leave]');
  const confirmLeaveBtn = dialog.querySelector<HTMLButtonElement>('[data-timesheet-confirm-leave]');
  const cancelLeaveBtn = dialog.querySelector<HTMLButtonElement>('[data-timesheet-cancel-leave]');

  const initialValues = new Map<HTMLInputElement, string>();
  const inputsByForm = new Map<HTMLFormElement, HTMLInputElement[]>();

  for (const form of remarkForms) {
    const textInputs = Array.from(form.querySelectorAll<HTMLInputElement>('input[type="text"]'));
    inputsByForm.set(form, textInputs);
    for (const input of textInputs) {
      initialValues.set(input, input.value);
    }

    const clearButtons = Array.from(form.querySelectorAll<HTMLButtonElement>('[data-clear-remark]'));
    for (const clearBtn of clearButtons) {
      const targetId = clearBtn.dataset.clearRemark ?? '';
      if (targetId === '') {
        continue;
      }
      const targetInput = document.getElementById(targetId);
      if (!(targetInput instanceof HTMLInputElement)) {
        continue;
      }

      const syncClearButton = (): void => {
        clearBtn.hidden = targetInput.value.trim() === '';
      };

      syncClearButton();
      targetInput.addEventListener('input', syncClearButton);
      clearBtn.addEventListener('click', () => {
        targetInput.value = '';
        syncClearButton();
        targetInput.dispatchEvent(new Event('input', { bubbles: true }));
        targetInput.focus();
      });
    }
  }

  let allowImmediateNavigation = false;
  let pendingTargetUrl: string | null = null;
  let pendingDirtyForm: HTMLFormElement | null = null;
  let pendingSelectReset: (() => void) | null = null;

  const findFirstDirtyForm = (): HTMLFormElement | null => {
    for (const form of remarkForms) {
      const inputs = inputsByForm.get(form) ?? [];
      for (const input of inputs) {
        if (input.value !== (initialValues.get(input) ?? '')) {
          return form;
        }
      }
    }

    return null;
  };

  const isDirty = (): boolean => !allowImmediateNavigation && findFirstDirtyForm() !== null;

  const openLeaveDialog = (targetUrl: string, dirtyForm: HTMLFormElement, onCancel?: () => void): void => {
    pendingTargetUrl = targetUrl;
    pendingDirtyForm = dirtyForm;
    pendingSelectReset = onCancel ?? null;

    if (!dialog.open) {
      dialog.showModal();
    }
  };

  const resetPendingState = (restoreSelect: boolean): void => {
    if (restoreSelect && pendingSelectReset !== null) {
      pendingSelectReset();
    }
    pendingTargetUrl = null;
    pendingDirtyForm = null;
    pendingSelectReset = null;
  };

  for (const form of remarkForms) {
    form.addEventListener('submit', () => {
      allowImmediateNavigation = true;
    });
  }

  window.addEventListener('beforeunload', (event: BeforeUnloadEvent) => {
    if (!isDirty()) {
      return;
    }

    event.preventDefault();
    event.returnValue = '';
  });

  document.addEventListener(
    'click',
    (event: MouseEvent) => {
      if (
        event.defaultPrevented ||
        event.button !== 0 ||
        event.metaKey ||
        event.ctrlKey ||
        event.shiftKey ||
        event.altKey
      ) {
        return;
      }

      const dirtyForm = !allowImmediateNavigation ? findFirstDirtyForm() : null;
      if (dirtyForm === null) {
        return;
      }

      const target = event.target;
      if (!(target instanceof Element)) {
        return;
      }

      const anchor = target.closest<HTMLAnchorElement>('a[href]');
      if (!anchor) {
        return;
      }

      const rawHref = anchor.getAttribute('href')?.trim() ?? '';
      if (rawHref === '' || rawHref.startsWith('#') || anchor.hasAttribute('download') || anchor.target === '_blank') {
        return;
      }

      const relativeTarget = resolveSafeRelativeTarget(anchor.href);
      if (relativeTarget === null) {
        return;
      }

      event.preventDefault();
      openLeaveDialog(relativeTarget, dirtyForm);
    },
    true
  );

  const navSelects = document.querySelectorAll<HTMLSelectElement>('[data-report-nav-select]');
  for (const select of navSelects) {
    let previousValue = select.value;

    select.addEventListener('focus', () => {
      previousValue = select.value;
    });

    select.addEventListener(
      'change',
      (event: Event) => {
        const dirtyForm = !allowImmediateNavigation ? findFirstDirtyForm() : null;
        if (dirtyForm === null) {
          previousValue = select.value;
          return;
        }

        const relativeTarget = resolveSafeRelativeTarget(select.value.trim());
        if (relativeTarget === null) {
          return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        const valueToRestore = previousValue;
        openLeaveDialog(relativeTarget, dirtyForm, () => {
          select.value = valueToRestore;
        });
      },
      true
    );
  }

  const navForms = document.querySelectorAll<HTMLFormElement>('[data-timesheet-nav-form]');
  for (const navForm of navForms) {
    navForm.addEventListener('submit', (event: SubmitEvent) => {
      const dirtyForm = !allowImmediateNavigation ? findFirstDirtyForm() : null;
      if (dirtyForm === null) {
        return;
      }

      const params = new URLSearchParams();
      const formData = new FormData(navForm);
      for (const [key, value] of formData.entries()) {
        if (typeof value === 'string') {
          params.append(key, value);
        }
      }

      const queryString = params.toString();
      const fullAction = queryString !== '' ? `${navForm.action}?${queryString}` : navForm.action;
      const relativeTarget = resolveSafeRelativeTarget(fullAction);
      if (relativeTarget === null) {
        return;
      }

      event.preventDefault();
      openLeaveDialog(relativeTarget, dirtyForm);
    });
  }

  if (saveAndLeaveBtn) {
    saveAndLeaveBtn.addEventListener('click', () => {
      if (pendingDirtyForm === null) {
        if (dialog.open) {
          dialog.close();
        }
        return;
      }

      const redirectInput = pendingDirtyForm.querySelector<HTMLInputElement>('[data-remarks-redirect-input]');
      if (redirectInput && pendingTargetUrl !== null) {
        redirectInput.value = pendingTargetUrl;
      }

      const formToSubmit = pendingDirtyForm;
      allowImmediateNavigation = true;
      resetPendingState(false);

      if (dialog.open) {
        dialog.close();
      }

      formToSubmit.submit();
    });
  }

  if (confirmLeaveBtn) {
    confirmLeaveBtn.addEventListener('click', () => {
      const targetUrl = pendingTargetUrl;
      allowImmediateNavigation = true;
      resetPendingState(false);

      if (dialog.open) {
        dialog.close();
      }

      if (targetUrl !== null) {
        window.location.assign(targetUrl);
      }
    });
  }

  if (cancelLeaveBtn) {
    cancelLeaveBtn.addEventListener('click', () => {
      resetPendingState(true);
      if (dialog.open) {
        dialog.close();
      }
    });
  }

  dialog.addEventListener('cancel', () => {
    resetPendingState(true);
  });

  dialog.addEventListener('close', () => {
    if (!allowImmediateNavigation && pendingTargetUrl !== null) {
      resetPendingState(true);
    }
  });
}
