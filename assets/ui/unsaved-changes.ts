export interface DirtyTracker {
  update(formId: string, snapshot: string): boolean;
  isDirty(formId?: string): boolean;
  reset(formId?: string): void;
  getBaseline(formId: string): string | undefined;
}

export function serializeTrackedEntries(entries: ReadonlyArray<readonly [string, string]>): string {
  const sorted = [...entries].sort((a, b) => {
    if (a[0] !== b[0]) {
      return a[0] < b[0] ? -1 : 1;
    }
    return a[1] < b[1] ? -1 : a[1] > b[1] ? 1 : 0;
  });
  return JSON.stringify(sorted);
}

export function createDirtyTracker(initialSnapshots: Readonly<Record<string, string>>): DirtyTracker {
  const baselines = new Map<string, string>(Object.entries(initialSnapshots));
  const current = new Map<string, string>(Object.entries(initialSnapshots));

  return {
    update(formId: string, snapshot: string): boolean {
      if (!baselines.has(formId)) {
        baselines.set(formId, snapshot);
      }
      current.set(formId, snapshot);
      return current.get(formId) !== baselines.get(formId);
    },

    isDirty(formId?: string): boolean {
      if (formId !== undefined) {
        return current.get(formId) !== baselines.get(formId);
      }
      for (const [id, baseline] of baselines.entries()) {
        if (current.get(id) !== baseline) {
          return true;
        }
      }
      return false;
    },

    reset(formId?: string): void {
      if (formId !== undefined) {
        const baseline = baselines.get(formId);
        if (baseline !== undefined) {
          current.set(formId, baseline);
        }
        return;
      }
      for (const [id, baseline] of baselines.entries()) {
        current.set(id, baseline);
      }
    },

    getBaseline(formId: string): string | undefined {
      return baselines.get(formId);
    },
  };
}

interface SectionTabBeforeChangeDetail {
  fromKey: string;
  toKey: string;
  fromPanel: HTMLElement;
  toPanel: HTMLElement;
  proceed: () => void;
}

function serializeFormState(form: HTMLFormElement): string {
  const entries: Array<readonly [string, string]> = [];
  const formData = new FormData(form);
  for (const [key, value] of formData.entries()) {
    if (key === '_token') {
      continue;
    }
    if (typeof value === 'string') {
      entries.push([key, value]);
    }
  }
  return serializeTrackedEntries(entries);
}

export const SUBMIT_BYPASS_RECOVERY_MS = 15_000;

export function shouldBypassBeforeUnloadForSubmit(formMethod: string): boolean {
  return formMethod.trim().toLowerCase() !== 'get';
}

export interface SubmitBypassDecision {
  bypass: boolean;
  recoveryDelayMs: number | null;
}

export function evaluateSubmitBypass(
  formMethod: string,
  defaultPrevented: boolean,
  isTrackedForm: boolean,
  hasOtherDirtyTrackedForms: boolean,
  explicitBypass = false
): SubmitBypassDecision {
  if (defaultPrevented || !shouldBypassBeforeUnloadForSubmit(formMethod)) {
    return { bypass: false, recoveryDelayMs: null };
  }

  if (explicitBypass) {
    return { bypass: true, recoveryDelayMs: SUBMIT_BYPASS_RECOVERY_MS };
  }

  if (!isTrackedForm) {
    return { bypass: false, recoveryDelayMs: null };
  }

  if (hasOtherDirtyTrackedForms) {
    return { bypass: false, recoveryDelayMs: null };
  }

  return {
    bypass: true,
    recoveryDelayMs: SUBMIT_BYPASS_RECOVERY_MS,
  };
}

export interface SubmitBypassState {
  isBypassing(): boolean;
  applyDecision(decision: SubmitBypassDecision): void;
  clear(): void;
}

export function createSubmitBypassState(
  scheduleTimeout: (callback: () => void, delayMs: number) => number,
  cancelTimeout: (timerId: number) => void
): SubmitBypassState {
  let isSubmitting = false;
  let recoveryTimerId: number | null = null;

  const clear = (): void => {
    isSubmitting = false;
    if (recoveryTimerId !== null) {
      cancelTimeout(recoveryTimerId);
      recoveryTimerId = null;
    }
  };

  return {
    isBypassing(): boolean {
      return isSubmitting;
    },

    applyDecision(decision: SubmitBypassDecision): void {
      if (!decision.bypass) {
        return;
      }

      isSubmitting = true;
      if (recoveryTimerId !== null) {
        cancelTimeout(recoveryTimerId);
        recoveryTimerId = null;
      }

      if (decision.recoveryDelayMs !== null && decision.recoveryDelayMs > 0) {
        recoveryTimerId = scheduleTimeout(() => {
          isSubmitting = false;
          recoveryTimerId = null;
        }, decision.recoveryDelayMs);
      }
    },

    clear,
  };
}

export function initUnsavedChangesGuard(): void {
  const trackedForms = Array.from(document.querySelectorAll<HTMLFormElement>('form[data-track-unsaved]')).filter(
    (form) => form.closest('dialog') === null
  );
  if (trackedForms.length === 0) {
    return;
  }

  const formIds = new Map<HTMLFormElement, string>();
  const hiddenBaselines = new Map<HTMLFormElement, Map<HTMLInputElement, string>>();
  const initialSnapshots: Record<string, string> = {};

  trackedForms.forEach((form, index) => {
    const id = `tracked-form-${index}`;
    formIds.set(form, id);
    initialSnapshots[id] = serializeFormState(form);

    const hiddenMap = new Map<HTMLInputElement, string>();
    for (const hiddenInput of form.querySelectorAll<HTMLInputElement>('input[type="hidden"]')) {
      if (hiddenInput.name !== '_token') {
        hiddenMap.set(hiddenInput, hiddenInput.value);
      }
    }
    hiddenBaselines.set(form, hiddenMap);
  });

  const tracker = createDirtyTracker(initialSnapshots);
  const submitBypass = createSubmitBypassState(
    (callback, delayMs) => window.setTimeout(callback, delayMs),
    (timerId) => window.clearTimeout(timerId)
  );

  for (const form of trackedForms) {
    const id = formIds.get(form);
    if (!id) {
      continue;
    }

    const sync = (): void => {
      tracker.update(id, serializeFormState(form));
    };

    form.addEventListener('input', sync);
    form.addEventListener('change', sync);
  }

  // Bypass beforeunload only for real non-prevented non-GET submissions of a tracked form
  // when no other tracked form on the page still has unsaved changes.
  // Keep bypass active until the page unloads (Firefox fires beforeunload only after the
  // server responds with redirect headers, never on the same tick as submit).
  document.addEventListener(
    'submit',
    (event: SubmitEvent) => {
      const submittedForm = event.target instanceof HTMLFormElement ? event.target : null;
      const submittedFormId = submittedForm ? formIds.get(submittedForm) : undefined;
      const isTrackedForm = submittedFormId !== undefined;
      const hasOtherDirtyTrackedForms = trackedForms.some((form) => {
        const id = formIds.get(form);
        return id !== undefined && id !== submittedFormId && tracker.isDirty(id);
      });

      const explicitBypass = submittedForm?.dataset.bypassUnsavedSubmit === '1';
      if (submittedForm && explicitBypass) {
        delete submittedForm.dataset.bypassUnsavedSubmit;
      }

      const decision = evaluateSubmitBypass(
        submittedForm?.method ?? 'get',
        event.defaultPrevented,
        isTrackedForm,
        hasOtherDirtyTrackedForms,
        explicitBypass
      );

      submitBypass.applyDecision(decision);
    },
    false
  );

  window.addEventListener('pageshow', () => {
    submitBypass.clear();
  });
  window.addEventListener('pagehide', () => {
    submitBypass.clear();
  });

  window.addEventListener('beforeunload', (event: BeforeUnloadEvent) => {
    if (submitBypass.isBypassing() || !tracker.isDirty()) {
      return;
    }
    event.preventDefault();
    event.returnValue = '';
  });

  const roots = Array.from(
    document.querySelectorAll<HTMLElement>('[data-unsaved-root], [data-automation-unsaved-root]')
  );
  for (const root of roots) {
    const dialog =
      root.querySelector<HTMLDialogElement>('dialog[data-unsaved-dialog]') ??
      document.getElementById('unsaved-changes-dialog') ??
      document.getElementById('automation-unsaved-dialog');
    const stayBtn = dialog?.querySelector<HTMLButtonElement>('[data-unsaved-stay]') ?? null;
    const discardBtn = dialog?.querySelector<HTMLButtonElement>('[data-unsaved-discard]') ?? null;
    let pendingProceed: (() => void) | null = null;
    let pendingPanel: HTMLElement | null = null;

    const resetFormsInPanel = (panel: HTMLElement): void => {
      for (const form of trackedForms) {
        if (!panel.contains(form)) {
          continue;
        }
        form.reset();
        const hiddenMap = hiddenBaselines.get(form);
        if (hiddenMap) {
          for (const [hiddenInput, initialVal] of hiddenMap.entries()) {
            hiddenInput.value = initialVal;
          }
        }
        form.dispatchEvent(new CustomEvent('unsaved:form-reset', { bubbles: false }));
        form.dispatchEvent(new CustomEvent('automation:form-reset', { bubbles: false }));
        const id = formIds.get(form);
        if (id) {
          tracker.reset(id);
        }
      }
    };

    stayBtn?.addEventListener('click', () => {
      pendingProceed = null;
      pendingPanel = null;
      if (dialog instanceof HTMLDialogElement && dialog.open) {
        dialog.close();
      }
    });

    discardBtn?.addEventListener('click', () => {
      const panelToReset = pendingPanel;
      const proceed = pendingProceed;
      pendingProceed = null;
      pendingPanel = null;

      if (panelToReset) {
        resetFormsInPanel(panelToReset);
      }
      if (dialog instanceof HTMLDialogElement && dialog.open) {
        dialog.close();
      }
      if (proceed) {
        proceed();
      }
    });

    root.addEventListener('section-tab:before-change', (event: Event) => {
      const customEvent = event as CustomEvent<SectionTabBeforeChangeDetail>;
      const detail = customEvent.detail;
      if (!detail) {
        return;
      }

      const hasDirtyInFromPanel = trackedForms.some((form) => {
        if (!detail.fromPanel.contains(form)) {
          return false;
        }
        const id = formIds.get(form);
        return id !== undefined && tracker.isDirty(id);
      });

      if (!hasDirtyInFromPanel) {
        return;
      }

      event.preventDefault();
      pendingPanel = detail.fromPanel;
      pendingProceed = detail.proceed;

      if (dialog instanceof HTMLDialogElement && !dialog.open) {
        dialog.showModal();
      }
    });
  }
}
