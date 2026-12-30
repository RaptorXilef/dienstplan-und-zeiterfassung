export type UnsavedDialogContext = 'navigation' | 'signature';

export interface UnsavedDialogCopy {
  message: string;
  saveLabel: string;
  discardLabel: string;
  allowSaveAndProceed: boolean;
}

export function resolveUnsavedDialogCopy(context: UnsavedDialogContext, dirtyFormCount = 1): UnsavedDialogCopy {
  if (dirtyFormCount > 1) {
    if (context === 'signature') {
      return {
        message:
          'Sie haben sowohl dienstliche als auch persoenliche Bemerkungen geaendert. Bitte speichern Sie beide Bereiche einzeln, bevor Sie unterschreiben, damit keine Eingabe verloren geht.',
        saveLabel: '',
        discardLabel: 'Ohne Bemerkungen unterschreiben',
        allowSaveAndProceed: false,
      };
    }

    return {
      message:
        'Sie haben sowohl dienstliche als auch persoenliche Bemerkungen geaendert. Bitte speichern Sie beide Bereiche einzeln, bevor Sie die Seite verlassen, damit keine Eingabe verloren geht.',
      saveLabel: '',
      discardLabel: 'Ohne Speichern verlassen',
      allowSaveAndProceed: false,
    };
  }

  if (context === 'signature') {
    return {
      message:
        'Sie haben ungespeicherte Bemerkungen. Wenn Sie jetzt unterschreiben, gilt Ihre Unterschrift nur fuer den bereits gespeicherten Monatsstand (die neuen Bemerkungen gehen verloren).',
      saveLabel: 'Bemerkungen zuerst speichern',
      discardLabel: 'Ohne Bemerkungen unterschreiben',
      allowSaveAndProceed: true,
    };
  }

  return {
    message:
      'Sie haben Aenderungen an den Bemerkungen vorgenommen, die noch nicht gespeichert wurden. Moechten Sie vor dem Verlassen der Seite speichern?',
    saveLabel: 'Speichern & Seite verlassen',
    discardLabel: 'Ohne Speichern verlassen',
    allowSaveAndProceed: true,
  };
}

export function shouldInterceptSignatureSubmit(hasDirtyRemarks: boolean, allowImmediate: boolean): boolean {
  return hasDirtyRemarks && !allowImmediate;
}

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
  const navForms = document.querySelectorAll<HTMLFormElement>('[data-timesheet-nav-form]');

  if (remarkForms.length === 0) {
    for (const navForm of navForms) {
      const formSelects = Array.from(navForm.querySelectorAll<HTMLSelectElement>('select'));
      for (const select of formSelects) {
        select.addEventListener('change', () => {
          navForm.requestSubmit();
        });
      }
    }
    return;
  }

  const dialog = document.getElementById('timesheet-unsaved-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const messageEl = dialog.querySelector<HTMLElement>('[data-timesheet-unsaved-message]');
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

    const hideScheduleButtons = Array.from(form.querySelectorAll<HTMLButtonElement>('[data-hide-schedule-note]'));
    for (const hideBtn of hideScheduleButtons) {
      const targetId = hideBtn.dataset.hideScheduleNote ?? '';
      if (targetId === '') {
        continue;
      }
      const targetInput = document.getElementById(targetId);
      if (!(targetInput instanceof HTMLInputElement)) {
        continue;
      }

      const syncHideButton = (): void => {
        const isHidden = targetInput.value.trim().toLowerCase() === 'x';
        hideBtn.setAttribute('aria-pressed', isHidden ? 'true' : 'false');
        hideBtn.textContent = isHidden ? 'Einblenden' : 'Ausblenden';
        hideBtn.title = isHidden
          ? 'Automatische Dienstplan-Notiz wieder anzeigen'
          : 'Automatische Dienstplan-Notiz fuer diesen Tag ausblenden';
      };

      syncHideButton();
      targetInput.addEventListener('input', syncHideButton);
      hideBtn.addEventListener('click', () => {
        const isHidden = targetInput.value.trim().toLowerCase() === 'x';
        targetInput.value = isHidden ? '' : 'x';
        syncHideButton();
        targetInput.dispatchEvent(new Event('input', { bubbles: true }));
      });
    }
  }

  let allowImmediateNavigation = false;
  let bypassSignatureIntercept = false;
  let pendingTargetUrl: string | null = null;
  let pendingSignatureForm: HTMLFormElement | null = null;
  let pendingDirtyForm: HTMLFormElement | null = null;
  let pendingSelectReset: (() => void) | null = null;

  const applyDialogCopy = (context: UnsavedDialogContext, dirtyFormCount = 1): void => {
    const copy = resolveUnsavedDialogCopy(context, dirtyFormCount);
    if (messageEl) {
      messageEl.textContent = copy.message;
    }
    if (saveAndLeaveBtn) {
      saveAndLeaveBtn.hidden = !copy.allowSaveAndProceed;
      saveAndLeaveBtn.disabled = !copy.allowSaveAndProceed;
      saveAndLeaveBtn.textContent = copy.saveLabel;
    }
    if (confirmLeaveBtn) {
      confirmLeaveBtn.textContent = copy.discardLabel;
    }
  };

  const findDirtyForms = (): HTMLFormElement[] => {
    const dirty: HTMLFormElement[] = [];
    for (const form of remarkForms) {
      const inputs = inputsByForm.get(form) ?? [];
      for (const input of inputs) {
        if (input.value !== (initialValues.get(input) ?? '')) {
          dirty.push(form);
          break;
        }
      }
    }

    return dirty;
  };

  const isDirty = (): boolean => !allowImmediateNavigation && findDirtyForms().length > 0;

  const openLeaveDialog = (targetUrl: string, dirtyForms: HTMLFormElement[], onCancel?: () => void): void => {
    pendingTargetUrl = targetUrl;
    pendingSignatureForm = null;
    pendingDirtyForm = dirtyForms.length === 1 ? (dirtyForms[0] ?? null) : null;
    pendingSelectReset = onCancel ?? null;
    applyDialogCopy('navigation', dirtyForms.length);

    if (!dialog.open) {
      dialog.showModal();
    }
  };

  const openSignatureDialog = (sigForm: HTMLFormElement, dirtyForms: HTMLFormElement[]): void => {
    pendingTargetUrl = null;
    pendingSignatureForm = sigForm;
    pendingDirtyForm = dirtyForms.length === 1 ? (dirtyForms[0] ?? null) : null;
    pendingSelectReset = null;
    applyDialogCopy('signature', dirtyForms.length);

    if (!dialog.open) {
      dialog.showModal();
    }
  };

  const resetPendingState = (restoreSelect: boolean): void => {
    if (restoreSelect && pendingSelectReset !== null) {
      pendingSelectReset();
    }
    pendingTargetUrl = null;
    pendingSignatureForm = null;
    pendingDirtyForm = null;
    pendingSelectReset = null;
    applyDialogCopy('navigation', 1);
  };

  for (const form of remarkForms) {
    form.addEventListener('submit', () => {
      allowImmediateNavigation = true;
    });
  }

  const signatureForms = document.querySelectorAll<HTMLFormElement>('[data-signature-pad-form]');
  for (const sigForm of signatureForms) {
    sigForm.addEventListener(
      'submit',
      (event: SubmitEvent) => {
        const dirtyForms = !allowImmediateNavigation && !bypassSignatureIntercept ? findDirtyForms() : [];
        if (
          !shouldInterceptSignatureSubmit(dirtyForms.length > 0, allowImmediateNavigation || bypassSignatureIntercept)
        ) {
          return;
        }
        if (dirtyForms.length === 0) {
          return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();
        openSignatureDialog(sigForm, dirtyForms);
      },
      true
    );

    sigForm.addEventListener('submit', (event: SubmitEvent) => {
      if (!event.defaultPrevented) {
        allowImmediateNavigation = true;
      }
    });
  }

  window.addEventListener('pageshow', () => {
    allowImmediateNavigation = false;
  });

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

      const dirtyForms = !allowImmediateNavigation ? findDirtyForms() : [];
      if (dirtyForms.length === 0) {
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
      openLeaveDialog(relativeTarget, dirtyForms);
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
        const dirtyForms = !allowImmediateNavigation ? findDirtyForms() : [];
        if (dirtyForms.length === 0) {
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
        openLeaveDialog(relativeTarget, dirtyForms, () => {
          select.value = valueToRestore;
        });
      },
      true
    );
  }

  for (const navForm of navForms) {
    const formSelects = Array.from(navForm.querySelectorAll<HTMLSelectElement>('select'));
    const previousValues = new Map<HTMLSelectElement, string>();
    let lastChangedSelect: HTMLSelectElement | null = null;
    let lastChangedPreviousValue = '';

    for (const select of formSelects) {
      previousValues.set(select, select.value);
      select.addEventListener('focus', () => {
        previousValues.set(select, select.value);
      });
      select.addEventListener('change', () => {
        lastChangedSelect = select;
        lastChangedPreviousValue = previousValues.get(select) ?? select.value;
        navForm.requestSubmit();
      });
    }

    navForm.addEventListener('submit', (event: SubmitEvent) => {
      const dirtyForms = !allowImmediateNavigation ? findDirtyForms() : [];
      if (dirtyForms.length === 0) {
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
      const changedSelect = lastChangedSelect;
      const restoreValue = lastChangedPreviousValue;
      lastChangedSelect = null;
      openLeaveDialog(
        relativeTarget,
        dirtyForms,
        changedSelect !== null
          ? () => {
              changedSelect.value = restoreValue;
              previousValues.set(changedSelect, restoreValue);
            }
          : undefined
      );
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
      if (redirectInput) {
        redirectInput.value = pendingTargetUrl ?? '';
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
      const sigForm = pendingSignatureForm;
      resetPendingState(false);

      if (dialog.open) {
        dialog.close();
      }

      if (sigForm !== null) {
        bypassSignatureIntercept = true;
        try {
          sigForm.requestSubmit();
        } finally {
          bypassSignatureIntercept = false;
        }
        return;
      }

      allowImmediateNavigation = true;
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
    if (!allowImmediateNavigation && (pendingTargetUrl !== null || pendingSignatureForm !== null)) {
      resetPendingState(true);
    }
  });
}
