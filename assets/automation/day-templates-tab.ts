import {
  formatTemplateTimeHint,
  type ShiftTimeTemplateDto,
  type ShiftTimeTemplateMode,
  validateTimeTemplateDraft,
} from '../schedule/time-templates.ts';
import { parseJsonResponse, SessionExpiredError } from '../ui/json-response.ts';

interface StaffTemplatesScopeDto {
  name: string;
  templates: ShiftTimeTemplateDto[];
  saveUrl: string;
  deleteUrl: string;
}

export interface DayTemplateModeVisibility {
  showStart: boolean;
  showEnd: boolean;
}

export function resolveDayTemplateModeVisibility(mode: ShiftTimeTemplateMode): DayTemplateModeVisibility {
  return {
    showStart: mode === 'start_only' || mode === 'fixed_range',
    showEnd: mode === 'end_only' || mode === 'fixed_range',
  };
}

function parseJson<T>(raw: string | undefined, fallback: T): T {
  if (!raw) {
    return fallback;
  }
  try {
    return JSON.parse(raw) as T;
  } catch {
    return fallback;
  }
}

export function initAutomationDayTemplates(): void {
  const root = document.querySelector<HTMLElement>('[data-automation-day-templates]');
  if (!root) {
    return;
  }

  const csrfToken = root.dataset.csrfToken ?? '';
  const planningYear = Number(root.dataset.planningYear ?? '0');
  const canManageFacility = root.dataset.canManageFacility === 'true';
  const facilitySaveUrl = root.dataset.facilitySaveUrl ?? '';
  const facilityDeleteUrl = root.dataset.facilityDeleteUrl ?? '';

  let facilityTemplates = parseJson<ShiftTimeTemplateDto[]>(root.dataset.facilityTemplates, []);
  const staffScopes = parseJson<Record<string, StaffTemplatesScopeDto>>(root.dataset.staffTemplates, {});

  const scopeSelect = root.querySelector<HTMLSelectElement>('[data-day-tpl-scope]');
  const listEl = root.querySelector<HTMLElement>('[data-day-tpl-list]');
  const toastEl = root.querySelector<HTMLElement>('[data-day-tpl-toast]');
  const editorBlock = root.querySelector<HTMLElement>('[data-day-tpl-editor-block]');
  const formTitleEl = root.querySelector<HTMLElement>('[data-day-tpl-form-title]');
  const errorEl = root.querySelector<HTMLElement>('[data-day-tpl-error]');
  const idInput = root.querySelector<HTMLInputElement>('[data-day-tpl-id-input]');
  const labelInput = root.querySelector<HTMLInputElement>('[data-day-tpl-label]');
  const modeSelect = root.querySelector<HTMLSelectElement>('[data-day-tpl-mode]');
  const startWrap = root.querySelector<HTMLElement>('[data-day-tpl-start-wrap]');
  const startInput = root.querySelector<HTMLInputElement>('[data-day-tpl-start]');
  const endWrap = root.querySelector<HTMLElement>('[data-day-tpl-end-wrap]');
  const endInput = root.querySelector<HTMLInputElement>('[data-day-tpl-end]');
  const saveBtn = root.querySelector<HTMLButtonElement>('[data-day-tpl-save]');
  const cancelBtn = root.querySelector<HTMLButtonElement>('[data-day-tpl-cancel]');

  let toastTimer: number | null = null;

  function showToast(message: string): void {
    if (!toastEl) {
      return;
    }
    toastEl.textContent = message;
    toastEl.hidden = false;
    if (toastTimer !== null) {
      window.clearTimeout(toastTimer);
    }
    toastTimer = window.setTimeout(() => {
      toastEl.hidden = true;
    }, 3200);
  }

  function showError(message: string | null): void {
    if (!errorEl) {
      return;
    }
    if (message === null || message === '') {
      errorEl.hidden = true;
      errorEl.textContent = '';
      return;
    }
    errorEl.textContent = message;
    errorEl.hidden = false;
  }

  function currentScope(): string {
    return scopeSelect?.value ?? 'facility';
  }

  function canEditCurrentScope(): boolean {
    const scope = currentScope();
    if (scope === 'facility') {
      return canManageFacility;
    }
    return staffScopes[scope] !== undefined;
  }

  function currentTemplates(): ShiftTimeTemplateDto[] {
    const scope = currentScope();
    if (scope === 'facility') {
      return facilityTemplates;
    }
    return staffScopes[scope]?.templates ?? [];
  }

  function setCurrentTemplates(templates: ShiftTimeTemplateDto[]): void {
    const scope = currentScope();
    if (scope === 'facility') {
      facilityTemplates = templates;
    } else if (staffScopes[scope]) {
      staffScopes[scope].templates = templates;
    }
  }

  function syncModeVisibility(): void {
    const rawMode = modeSelect?.value ?? 'start_only';
    const mode: ShiftTimeTemplateMode = rawMode === 'end_only' || rawMode === 'fixed_range' ? rawMode : 'start_only';
    const visibility = resolveDayTemplateModeVisibility(mode);

    if (startWrap) {
      startWrap.hidden = !visibility.showStart;
    }
    if (startInput) {
      startInput.disabled = !visibility.showStart;
      if (!visibility.showStart) {
        startInput.value = '';
      }
    }

    if (endWrap) {
      endWrap.hidden = !visibility.showEnd;
    }
    if (endInput) {
      endInput.disabled = !visibility.showEnd;
      if (!visibility.showEnd) {
        endInput.value = '';
      }
    }
  }

  function resetForm(): void {
    if (idInput) {
      idInput.value = '';
    }
    if (labelInput) {
      labelInput.value = '';
    }
    if (modeSelect) {
      modeSelect.value = 'start_only';
    }
    if (startInput) {
      startInput.value = '';
    }
    if (endInput) {
      endInput.value = '';
    }
    if (formTitleEl) {
      formTitleEl.textContent = 'Neue Tagesvorlage anlegen';
    }
    if (cancelBtn) {
      cancelBtn.hidden = true;
    }
    showError(null);
    syncModeVisibility();
  }

  function loadTemplateForEdit(template: ShiftTimeTemplateDto): void {
    if (idInput) {
      idInput.value = template.id;
    }
    if (labelInput) {
      labelInput.value = template.label;
    }
    if (modeSelect) {
      modeSelect.value = template.mode;
    }
    syncModeVisibility();
    if (startInput) {
      startInput.value = template.startTime ?? '';
    }
    if (endInput) {
      endInput.value = template.endTime ?? '';
    }
    if (formTitleEl) {
      formTitleEl.textContent = `Tagesvorlage "${template.label}" bearbeiten`;
    }
    if (cancelBtn) {
      cancelBtn.hidden = false;
    }
    showError(null);
    labelInput?.focus();
  }

  async function postJson(url: string, payload: Record<string, unknown>): Promise<ShiftTimeTemplateDto[] | null> {
    try {
      const response = await fetch(url, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify(payload),
      });

      const data = await parseJsonResponse<{
        ok?: boolean;
        error?: string;
        templates?: ShiftTimeTemplateDto[];
      }>(response);

      if (!response.ok || !data.ok || !Array.isArray(data.templates)) {
        showError(data.error ?? 'Tagesvorlage konnte nicht gespeichert werden.');
        return null;
      }

      return data.templates;
    } catch (error) {
      if (error instanceof SessionExpiredError) {
        showError(error.message);
        return null;
      }
      showError('Netzwerkfehler beim Speichern der Tagesvorlage.');
      return null;
    }
  }

  function renderList(): void {
    if (!listEl) {
      return;
    }

    const templates = currentTemplates();
    const editable = canEditCurrentScope();

    if (editorBlock) {
      editorBlock.hidden = !editable;
    }

    if (templates.length === 0) {
      const empty = document.createElement('p');
      empty.className = 'text-muted';
      empty.textContent =
        currentScope() === 'facility'
          ? 'Noch keine Einrichtungs-Tagesvorlagen angelegt.'
          : 'Noch keine persoenlichen Tagesvorlagen fuer diese Person angelegt.';
      listEl.replaceChildren(empty);
      return;
    }

    const items: HTMLElement[] = [];
    for (const tpl of templates) {
      const chip = document.createElement('article');
      chip.className = 'day-template-chip';
      chip.dataset.dayTplId = tpl.id;

      const main = document.createElement('div');
      main.className = 'day-template-chip-main';

      const title = document.createElement('strong');
      title.textContent = tpl.label;

      const hint = document.createElement('span');
      hint.className = 'text-muted';
      hint.textContent = `${formatTemplateTimeHint(tpl)} Uhr`;

      main.append(title, hint);
      chip.append(main);

      if (editable) {
        const actions = document.createElement('div');
        actions.className = 'day-template-chip-actions';

        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'btn btn-secondary';
        editBtn.textContent = 'Bearbeiten';
        editBtn.addEventListener('click', () => {
          loadTemplateForEdit(tpl);
        });

        const deleteBtn = document.createElement('button');
        deleteBtn.type = 'button';
        deleteBtn.className = 'btn btn-danger';
        deleteBtn.textContent = 'Entfernen';
        deleteBtn.addEventListener('click', async () => {
          const scope = currentScope();
          const deleteUrl = scope === 'facility' ? facilityDeleteUrl : (staffScopes[scope]?.deleteUrl ?? '');
          if (deleteUrl === '') {
            return;
          }
          const payload: Record<string, unknown> = { id: tpl.id };
          if (scope !== 'facility' && planningYear > 0) {
            payload.year = planningYear;
          }
          const updated = await postJson(deleteUrl, payload);
          if (updated !== null) {
            setCurrentTemplates(updated);
            if (idInput?.value === tpl.id) {
              resetForm();
            }
            renderList();
            showToast('Gespeichert');
          }
        });

        actions.append(editBtn, deleteBtn);
        chip.append(actions);
      }

      items.push(chip);
    }

    listEl.replaceChildren(...items);
  }

  scopeSelect?.addEventListener('change', () => {
    resetForm();
    renderList();
  });

  modeSelect?.addEventListener('change', () => {
    syncModeVisibility();
  });

  cancelBtn?.addEventListener('click', () => {
    resetForm();
  });

  saveBtn?.addEventListener('click', async () => {
    const rawMode = modeSelect?.value ?? 'start_only';
    const mode: ShiftTimeTemplateMode = rawMode === 'end_only' || rawMode === 'fixed_range' ? rawMode : 'start_only';
    const draft = {
      label: labelInput?.value ?? '',
      mode,
      startTime: startInput?.value ?? '',
      endTime: endInput?.value ?? '',
    };

    const validationError = validateTimeTemplateDraft(draft);
    if (validationError !== null) {
      showError(validationError);
      return;
    }

    showError(null);

    const scope = currentScope();
    const saveUrl = scope === 'facility' ? facilitySaveUrl : (staffScopes[scope]?.saveUrl ?? '');
    if (saveUrl === '') {
      return;
    }

    const payload: Record<string, unknown> = {
      label: draft.label.trim(),
      mode: draft.mode,
      startTime: draft.mode === 'end_only' ? null : draft.startTime.trim(),
      endTime: draft.mode === 'start_only' ? null : draft.endTime.trim(),
    };
    if (idInput && idInput.value.trim() !== '') {
      payload.id = idInput.value.trim();
    }
    if (scope !== 'facility' && planningYear > 0) {
      payload.year = planningYear;
    }

    const updated = await postJson(saveUrl, payload);
    if (updated !== null) {
      setCurrentTemplates(updated);
      resetForm();
      renderList();
      showToast('Gespeichert');
    }
  });

  syncModeVisibility();
  renderList();
}
