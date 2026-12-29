export interface RowDialogAttribute {
  readonly name: string;
  readonly value: string;
}

export type RowDialogSubmitVariant = 'primary' | 'danger' | 'secondary';

export interface RowDialogPayload {
  targetId: string;
  action: string | null;
  csrf: string | null;
  texts: Record<string, string>;
  fields: Record<string, string>;
  checks: Record<string, string[]>;
  sections: Record<string, boolean>;
  detailsOpen: boolean | null;
  submitForm: string | null;
  submitLabel: string | null;
  submitVariant: RowDialogSubmitVariant | null;
}

export interface RowDialogControlLike {
  readonly kind: 'checkbox' | 'radio' | 'select' | 'color' | 'other';
  readonly name: string;
  readonly noChangeEvent?: boolean;
  value: string;
  checked?: boolean;
  dispatchChange(): void;
}

export interface RowDialogTargetAdapter {
  setFormAction(action: string): void;
  setCsrfToken(token: string): void;
  setTextSlots(key: string, text: string): void;
  getControlsByName(name: string): ReadonlyArray<RowDialogControlLike>;
  setSectionVisible(key: string, visible: boolean): void;
  setDetailsOpen(open: boolean): void;
  setSubmitForm(formId: string): void;
  setSubmitLabel(label: string): void;
  setSubmitVariant(variant: RowDialogSubmitVariant): void;
  dispatchPopulatedEvent(): void;
}

const TEXT_PREFIX = 'data-row-text-';
const FIELD_PREFIX = 'data-row-field-';
const CHECKS_PREFIX = 'data-row-checks-';
const SECTION_PREFIX = 'data-row-section-';

const SUBMIT_VARIANTS: Readonly<Record<RowDialogSubmitVariant, string>> = {
  primary: 'btn-primary',
  danger: 'btn-danger',
  secondary: 'btn-secondary',
};

function parseBooleanFlag(value: string): boolean {
  const normalized = value.trim().toLowerCase();
  return normalized === '1' || normalized === 'true';
}

function parseSubmitVariant(value: string): RowDialogSubmitVariant | null {
  const normalized = value.trim().toLowerCase();
  if (normalized === 'primary' || normalized === 'danger' || normalized === 'secondary') {
    return normalized;
  }
  return null;
}

export function extractRowDialogPayload(attributes: ReadonlyArray<RowDialogAttribute>): RowDialogPayload | null {
  let targetId = '';
  let action: string | null = null;
  let csrf: string | null = null;
  const texts: Record<string, string> = {};
  const fields: Record<string, string> = {};
  const checks: Record<string, string[]> = {};
  const sections: Record<string, boolean> = {};
  let detailsOpen: boolean | null = null;
  let submitForm: string | null = null;
  let submitLabel: string | null = null;
  let submitVariant: RowDialogSubmitVariant | null = null;

  for (const attr of attributes) {
    const name = attr.name.toLowerCase();
    const value = attr.value;

    if (name === 'data-row-dialog-target') {
      targetId = value.trim();
      continue;
    }
    if (name === 'data-row-action') {
      action = value;
      continue;
    }
    if (name === 'data-row-csrf') {
      csrf = value;
      continue;
    }
    if (name === 'data-row-details-open') {
      detailsOpen = parseBooleanFlag(value);
      continue;
    }
    if (name === 'data-row-submit-form') {
      submitForm = value.trim();
      continue;
    }
    if (name === 'data-row-submit-label') {
      submitLabel = value;
      continue;
    }
    if (name === 'data-row-submit-variant') {
      submitVariant = parseSubmitVariant(value);
      continue;
    }
    if (name.startsWith(TEXT_PREFIX)) {
      const key = name.slice(TEXT_PREFIX.length);
      if (key !== '') {
        texts[key] = value;
      }
      continue;
    }
    if (name.startsWith(FIELD_PREFIX)) {
      const key = name.slice(FIELD_PREFIX.length);
      if (key !== '') {
        fields[key] = value;
      }
      continue;
    }
    if (name.startsWith(CHECKS_PREFIX)) {
      const key = name.slice(CHECKS_PREFIX.length);
      if (key !== '') {
        checks[key] = value
          .split(',')
          .map((item) => item.trim())
          .filter((item) => item !== '');
      }
      continue;
    }
    if (name.startsWith(SECTION_PREFIX)) {
      const key = name.slice(SECTION_PREFIX.length);
      if (key !== '') {
        sections[key] = parseBooleanFlag(value);
      }
    }
  }

  if (targetId === '') {
    return null;
  }

  return {
    targetId,
    action,
    csrf,
    texts,
    fields,
    checks,
    sections,
    detailsOpen,
    submitForm,
    submitLabel,
    submitVariant,
  };
}

export function applyRowDialogPayload(adapter: RowDialogTargetAdapter, payload: RowDialogPayload): void {
  if (payload.action !== null) {
    adapter.setFormAction(payload.action);
  }
  if (payload.csrf !== null) {
    adapter.setCsrfToken(payload.csrf);
  }

  for (const [key, text] of Object.entries(payload.texts)) {
    adapter.setTextSlots(key, text);
  }

  // Apply non-checkbox values first (e.g. color pickers before custom-color checkboxes),
  // then checkboxes and checkbox groups, dispatching non-bubbling change events only where safe.
  const checkboxControlsToNotify: RowDialogControlLike[] = [];
  const selectControlsToNotify: RowDialogControlLike[] = [];

  for (const [fieldName, fieldValue] of Object.entries(payload.fields)) {
    const controls = adapter.getControlsByName(fieldName);
    for (const control of controls) {
      if (control.kind === 'checkbox') {
        continue;
      }
      if (control.kind === 'radio') {
        control.checked = control.value === fieldValue;
        continue;
      }
      control.value = fieldValue;
      if (control.kind === 'select' && !control.noChangeEvent) {
        selectControlsToNotify.push(control);
      }
    }
  }

  for (const [fieldName, fieldValue] of Object.entries(payload.fields)) {
    const controls = adapter.getControlsByName(fieldName);
    const shouldCheck = parseBooleanFlag(fieldValue);
    for (const control of controls) {
      if (control.kind !== 'checkbox') {
        continue;
      }
      control.checked = shouldCheck;
      if (!control.noChangeEvent) {
        checkboxControlsToNotify.push(control);
      }
    }
  }

  for (const [groupName, values] of Object.entries(payload.checks)) {
    const selected = new Set(values);
    const arrayControls = adapter.getControlsByName(`${groupName}[]`);
    const controls = arrayControls.length > 0 ? arrayControls : adapter.getControlsByName(groupName);
    for (const control of controls) {
      if (control.kind !== 'checkbox') {
        continue;
      }
      control.checked = selected.has(control.value);
      if (!control.noChangeEvent) {
        checkboxControlsToNotify.push(control);
      }
    }
  }

  for (const control of selectControlsToNotify) {
    control.dispatchChange();
  }
  for (const control of checkboxControlsToNotify) {
    control.dispatchChange();
  }

  for (const [sectionKey, visible] of Object.entries(payload.sections)) {
    adapter.setSectionVisible(sectionKey, visible);
  }

  if (payload.detailsOpen !== null) {
    adapter.setDetailsOpen(payload.detailsOpen);
  }

  if (payload.submitForm !== null && payload.submitForm !== '') {
    adapter.setSubmitForm(payload.submitForm);
  }

  if (payload.submitLabel !== null) {
    adapter.setSubmitLabel(payload.submitLabel);
  }

  if (payload.submitVariant !== null) {
    adapter.setSubmitVariant(payload.submitVariant);
  }

  adapter.dispatchPopulatedEvent();
}

function classifyControl(element: Element): RowDialogControlLike | null {
  if (element instanceof HTMLInputElement) {
    const inputType = element.type.toLowerCase();
    const kind: RowDialogControlLike['kind'] =
      inputType === 'checkbox'
        ? 'checkbox'
        : inputType === 'radio'
          ? 'radio'
          : inputType === 'color'
            ? 'color'
            : 'other';

    return {
      kind,
      name: element.name,
      noChangeEvent: element.hasAttribute('data-row-dialog-no-change'),
      get value(): string {
        return element.value;
      },
      set value(next: string) {
        element.value = next;
      },
      get checked(): boolean {
        return element.checked;
      },
      set checked(next: boolean) {
        element.checked = next;
      },
      dispatchChange(): void {
        element.dispatchEvent(new Event('change', { bubbles: false }));
      },
    };
  }

  if (element instanceof HTMLSelectElement) {
    return {
      kind: 'select',
      name: element.name,
      noChangeEvent: element.hasAttribute('data-row-dialog-no-change'),
      get value(): string {
        return element.value;
      },
      set value(next: string) {
        element.value = next;
      },
      dispatchChange(): void {
        element.dispatchEvent(new Event('change', { bubbles: false }));
      },
    };
  }

  if (element instanceof HTMLTextAreaElement) {
    return {
      kind: 'other',
      name: element.name,
      noChangeEvent: element.hasAttribute('data-row-dialog-no-change'),
      get value(): string {
        return element.value;
      },
      set value(next: string) {
        element.value = next;
      },
      dispatchChange(): void {
        element.dispatchEvent(new Event('change', { bubbles: false }));
      },
    };
  }

  return null;
}

function createDomDialogAdapter(dialog: HTMLDialogElement): RowDialogTargetAdapter {
  const form = dialog.querySelector<HTMLFormElement>('form');

  return {
    setFormAction(action: string): void {
      if (form) {
        form.setAttribute('action', action);
      }
    },

    setCsrfToken(token: string): void {
      const tokenInput = form?.querySelector<HTMLInputElement>('input[name="_token"]') ?? null;
      if (tokenInput) {
        tokenInput.value = token;
      }
    },

    setTextSlots(key: string, text: string): void {
      for (const slot of dialog.querySelectorAll<HTMLElement>('[data-dialog-text]')) {
        if (slot.dataset.dialogText === key) {
          slot.textContent = text;
        }
      }
    },

    getControlsByName(name: string): ReadonlyArray<RowDialogControlLike> {
      if (!form) {
        return [];
      }
      const matched: RowDialogControlLike[] = [];
      for (const element of form.querySelectorAll('input, select, textarea')) {
        if (element.getAttribute('name') !== name) {
          continue;
        }
        const control = classifyControl(element);
        if (control !== null) {
          matched.push(control);
        }
      }
      return matched;
    },

    setSectionVisible(key: string, visible: boolean): void {
      for (const section of dialog.querySelectorAll<HTMLElement>('[data-dialog-section]')) {
        if (section.dataset.dialogSection !== key) {
          continue;
        }
        section.hidden = !visible;
        for (const field of section.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
          'input:not([type="hidden"]), select, textarea'
        )) {
          field.disabled = !visible;
        }
      }
    },

    setDetailsOpen(open: boolean): void {
      for (const details of dialog.querySelectorAll<HTMLDetailsElement>('details.settings-advanced')) {
        details.open = open;
      }
    },

    setSubmitForm(formId: string): void {
      const submitBtn = dialog.querySelector<HTMLButtonElement>('button[type="submit"]');
      if (submitBtn) {
        submitBtn.setAttribute('form', formId);
      }
    },

    setSubmitLabel(label: string): void {
      const submitBtn = dialog.querySelector<HTMLButtonElement>('button[type="submit"]');
      if (submitBtn) {
        submitBtn.textContent = label;
      }
    },

    setSubmitVariant(variant: RowDialogSubmitVariant): void {
      const submitBtn = dialog.querySelector<HTMLButtonElement>('button[type="submit"]');
      if (!submitBtn) {
        return;
      }
      for (const className of Object.values(SUBMIT_VARIANTS)) {
        submitBtn.classList.remove(className);
      }
      submitBtn.classList.add(SUBMIT_VARIANTS[variant]);
    },

    dispatchPopulatedEvent(): void {
      if (form) {
        form.dispatchEvent(new CustomEvent('row-dialog:populated', { bubbles: false }));
      }
    },
  };
}

function focusFirstEditableField(dialog: HTMLDialogElement): void {
  const form = dialog.querySelector<HTMLFormElement>('form');
  if (!form) {
    return;
  }

  for (const field of form.querySelectorAll<HTMLElement>(
    'input:not([type="hidden"]):not([disabled]), select:not([disabled]), textarea:not([disabled])'
  )) {
    if (field.closest('[hidden]') !== null) {
      continue;
    }
    const closedDetails = field.closest('details');
    if (closedDetails !== null && !closedDetails.open) {
      continue;
    }
    field.focus();
    return;
  }
}

export function validateExternalDialogForms(dialog: HTMLDialogElement): boolean {
  const formIds = new Set<string>();
  const submitControls = dialog.querySelectorAll<HTMLElement>(
    'button[type="submit"][form], input[type="submit"][form]'
  );
  for (const control of submitControls) {
    const formId = (control.getAttribute('form') ?? '').trim();
    if (formId !== '') {
      formIds.add(formId);
    }
  }

  for (const formId of formIds) {
    const form = document.getElementById(formId);
    if (form instanceof HTMLFormElement && !form.reportValidity()) {
      return false;
    }
  }

  return true;
}

export function initTableRowDialogs(): void {
  const triggers = document.querySelectorAll<HTMLElement>('[data-row-dialog-target]');
  if (triggers.length === 0) {
    return;
  }

  const lastOpenerByDialog = new WeakMap<HTMLDialogElement, HTMLElement>();
  const boundCloseDialogs = new WeakSet<HTMLDialogElement>();

  for (const trigger of triggers) {
    trigger.addEventListener('click', () => {
      const payload = extractRowDialogPayload(Array.from(trigger.attributes));
      if (payload === null) {
        return;
      }

      const dialog = document.getElementById(payload.targetId);
      if (!(dialog instanceof HTMLDialogElement)) {
        return;
      }

      const adapter = createDomDialogAdapter(dialog);
      applyRowDialogPayload(adapter, payload);

      if (!validateExternalDialogForms(dialog)) {
        return;
      }

      lastOpenerByDialog.set(dialog, trigger);
      if (!boundCloseDialogs.has(dialog)) {
        boundCloseDialogs.add(dialog);
        dialog.addEventListener('close', () => {
          const opener = lastOpenerByDialog.get(dialog);
          if (opener?.isConnected) {
            opener.focus();
          }
        });
      }

      if (!dialog.open) {
        dialog.showModal();
      }
      focusFirstEditableField(dialog);
    });
  }
}
