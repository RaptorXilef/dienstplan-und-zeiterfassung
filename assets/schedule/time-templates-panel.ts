import { parseJsonResponse, SessionExpiredError } from '../ui/json-response.ts';
import { normalizeTimeInput } from './time-input.ts';
import {
  formatTemplateModeLabel,
  formatTemplateTimeHint,
  MAX_TIME_TEMPLATES_PER_SCOPE,
  parseShiftTimeTemplatesJson,
  type ScopedShiftTimeTemplate,
  type ShiftTimeTemplateDto,
  type ShiftTimeTemplateMode,
  type ShiftTimeTemplateScope,
  validateTimeTemplateDraft,
} from './time-templates.ts';

interface TemplateApiSuccess {
  ok: true;
  scope: ShiftTimeTemplateScope;
  staffId: string | null;
  templates: ShiftTimeTemplateDto[];
}

interface TemplateApiError {
  error: string;
}

export interface TimeTemplatesPanelOptions {
  root: HTMLElement;
  barElement: HTMLElement;
  dialogElement: HTMLDialogElement | null;
  year: number;
  onToggleStamp: (template: ScopedShiftTimeTemplate) => void;
  onTemplateDragStart: (template: ScopedShiftTimeTemplate) => void;
  onTemplateDragEnd: () => void;
  onTemplateRemoved: (templateId: string) => void;
  onToast: (message: string, variant: 'success' | 'error') => void;
}

export class TimeTemplatesPanelController {
  private readonly root: HTMLElement;
  private readonly bar: HTMLElement;
  private readonly dialog: HTMLDialogElement | null;
  private readonly year: number;
  private readonly csrfToken: string;
  private readonly canEditFacilityTemplates: boolean;
  private readonly facilitySaveUrl: string;
  private readonly facilityDeleteUrl: string;
  private readonly staffSaveUrlTemplate: string;
  private readonly staffDeleteUrlTemplate: string;
  private readonly onToggleStamp: (template: ScopedShiftTimeTemplate) => void;
  private readonly onTemplateDragStart: (template: ScopedShiftTimeTemplate) => void;
  private readonly onTemplateDragEnd: () => void;
  private readonly onTemplateRemoved: (templateId: string) => void;
  private readonly onToast: (message: string, variant: 'success' | 'error') => void;

  private facilityTemplates: ShiftTimeTemplateDto[] = [];
  private readonly staffTemplatesById = new Map<string, ShiftTimeTemplateDto[]>();
  private selectedStaffId: string | null = null;
  private selectedStaffName = '';
  private selectedStaffCanEdit = false;
  private activeStampTemplateId: string | null = null;
  private activeDialogScope: ShiftTimeTemplateScope = 'facility';
  private editingTemplateId: string | null = null;
  private isSubmitting = false;

  // Bar elements
  private readonly staffNameBadge: HTMLElement | null;
  private readonly emptyPromptEl: HTMLElement | null;
  private readonly chipsContainer: HTMLElement | null;
  private readonly manageButton: HTMLButtonElement | null;

  // Dialog elements
  private readonly tabFacilityBtn: HTMLButtonElement | null;
  private readonly tabStaffBtn: HTMLButtonElement | null;
  private readonly scopeHintEl: HTMLElement | null;
  private readonly dialogErrorEl: HTMLElement | null;
  private readonly dialogListEl: HTMLElement | null;
  private readonly dialogForm: HTMLFormElement | null;
  private readonly formTitleEl: HTMLElement | null;
  private readonly labelInput: HTMLInputElement | null;
  private readonly modeSelect: HTMLSelectElement | null;
  private readonly startWrap: HTMLElement | null;
  private readonly endWrap: HTMLElement | null;
  private readonly startInput: HTMLInputElement | null;
  private readonly endInput: HTMLInputElement | null;
  private readonly submitBtn: HTMLButtonElement | null;
  private readonly cancelEditBtn: HTMLButtonElement | null;

  constructor(options: TimeTemplatesPanelOptions) {
    this.root = options.root;
    this.bar = options.barElement;
    this.dialog = options.dialogElement;
    this.year = options.year;
    this.onToggleStamp = options.onToggleStamp;
    this.onTemplateDragStart = options.onTemplateDragStart;
    this.onTemplateDragEnd = options.onTemplateDragEnd;
    this.onTemplateRemoved = options.onTemplateRemoved;
    this.onToast = options.onToast;

    this.csrfToken = this.root.dataset.timeTemplateCsrfToken ?? '';
    this.canEditFacilityTemplates = this.root.dataset.canEditFacilityTemplates === '1';
    this.facilitySaveUrl = this.root.dataset.timeTemplatesFacilitySaveUrl ?? '';
    this.facilityDeleteUrl = this.root.dataset.timeTemplatesFacilityDeleteUrl ?? '';
    this.staffSaveUrlTemplate = this.root.dataset.timeTemplatesStaffSaveUrlTemplate ?? '';
    this.staffDeleteUrlTemplate = this.root.dataset.timeTemplatesStaffDeleteUrlTemplate ?? '';

    this.facilityTemplates = parseShiftTimeTemplatesJson(this.root.dataset.facilityTimeTemplates);

    const rows = this.root.querySelectorAll<HTMLTableRowElement>('[data-employee-row]');
    for (const row of rows) {
      const staffId = row.dataset.staffId ?? '';
      if (staffId !== '') {
        this.staffTemplatesById.set(staffId, parseShiftTimeTemplatesJson(row.dataset.staffTimeTemplates));
      }
    }

    this.staffNameBadge = this.bar.querySelector<HTMLElement>('[data-template-bar-staff-name]');
    this.emptyPromptEl = this.bar.querySelector<HTMLElement>('[data-template-bar-prompt]');
    this.chipsContainer = this.bar.querySelector<HTMLElement>('[data-template-bar-chips]');
    this.manageButton = this.bar.querySelector<HTMLButtonElement>('[data-time-templates-manage-open]');

    this.tabFacilityBtn = this.dialog?.querySelector<HTMLButtonElement>('[data-templates-tab="facility"]') ?? null;
    this.tabStaffBtn = this.dialog?.querySelector<HTMLButtonElement>('[data-templates-tab="staff"]') ?? null;
    this.scopeHintEl = this.dialog?.querySelector<HTMLElement>('[data-templates-scope-hint]') ?? null;
    this.dialogErrorEl = this.dialog?.querySelector<HTMLElement>('[data-templates-dialog-error]') ?? null;
    this.dialogListEl = this.dialog?.querySelector<HTMLElement>('[data-templates-dialog-list]') ?? null;
    this.dialogForm = this.dialog?.querySelector<HTMLFormElement>('[data-templates-dialog-form]') ?? null;
    this.formTitleEl = this.dialog?.querySelector<HTMLElement>('[data-templates-form-title]') ?? null;
    this.labelInput = this.dialog?.querySelector<HTMLInputElement>('[data-templates-field="label"]') ?? null;
    this.modeSelect = this.dialog?.querySelector<HTMLSelectElement>('[data-templates-field="mode"]') ?? null;
    this.startWrap = this.dialog?.querySelector<HTMLElement>('[data-templates-field-wrap="startTime"]') ?? null;
    this.endWrap = this.dialog?.querySelector<HTMLElement>('[data-templates-field-wrap="endTime"]') ?? null;
    this.startInput = this.dialog?.querySelector<HTMLInputElement>('[data-templates-field="startTime"]') ?? null;
    this.endInput = this.dialog?.querySelector<HTMLInputElement>('[data-templates-field="endTime"]') ?? null;
    this.submitBtn = this.dialog?.querySelector<HTMLButtonElement>('[data-templates-submit]') ?? null;
    this.cancelEditBtn = this.dialog?.querySelector<HTMLButtonElement>('[data-templates-cancel-edit]') ?? null;

    this.bindEvents();
    this.renderBar();
  }

  public selectRow(row: HTMLTableRowElement): void {
    const staffId = row.dataset.staffId ?? '';
    if (staffId === '' || row.dataset.canEdit !== '1') {
      return;
    }

    if (this.selectedStaffId === staffId) {
      return;
    }

    const previousSelected = this.root.querySelectorAll<HTMLTableRowElement>(
      '[data-employee-row][data-selected-staff-row="true"]'
    );
    for (const prev of previousSelected) {
      delete prev.dataset.selectedStaffRow;
    }

    row.dataset.selectedStaffRow = 'true';
    this.selectedStaffId = staffId;
    this.selectedStaffName = row.dataset.employeeName ?? '';
    this.selectedStaffCanEdit = row.dataset.canEditStaffTemplates === '1' || row.dataset.canEdit === '1';

    if (!this.staffTemplatesById.has(staffId)) {
      this.staffTemplatesById.set(staffId, parseShiftTimeTemplatesJson(row.dataset.staffTimeTemplates));
    }

    this.renderBar();
  }

  public setActiveStampTemplateId(templateId: string | null): void {
    this.activeStampTemplateId = templateId;
    this.syncChipActiveStates();
  }

  public findTemplateById(templateId: string): ScopedShiftTimeTemplate | null {
    for (const tpl of this.facilityTemplates) {
      if (tpl.id === templateId) {
        return { ...tpl, scope: 'facility' };
      }
    }
    if (this.selectedStaffId !== null) {
      for (const tpl of this.staffTemplatesById.get(this.selectedStaffId) ?? []) {
        if (tpl.id === templateId) {
          return { ...tpl, scope: 'staff' };
        }
      }
    }
    for (const templates of this.staffTemplatesById.values()) {
      for (const tpl of templates) {
        if (tpl.id === templateId) {
          return { ...tpl, scope: 'staff' };
        }
      }
    }
    return null;
  }

  public openManagementDialog(): void {
    if (!this.dialog) {
      return;
    }

    if (!this.canEditFacilityTemplates && this.selectedStaffId !== null && this.selectedStaffCanEdit) {
      this.activeDialogScope = 'staff';
    } else if (this.selectedStaffId !== null && this.selectedStaffCanEdit && this.activeDialogScope === 'staff') {
      this.activeDialogScope = 'staff';
    } else {
      this.activeDialogScope = 'facility';
    }

    this.resetForm();
    this.clearDialogError();
    this.renderDialog();

    if (!this.dialog.open) {
      this.dialog.showModal();
    }
  }

  private bindEvents(): void {
    if (this.manageButton) {
      this.manageButton.addEventListener('click', () => {
        this.openManagementDialog();
      });
    }

    if (!this.dialog) {
      return;
    }

    const closeButtons = this.dialog.querySelectorAll<HTMLButtonElement>('[data-dialog-close]');
    for (const btn of closeButtons) {
      btn.addEventListener('click', () => {
        this.dialog?.close();
      });
    }

    if (this.tabFacilityBtn) {
      this.tabFacilityBtn.addEventListener('click', () => {
        this.activeDialogScope = 'facility';
        this.resetForm();
        this.clearDialogError();
        this.renderDialog();
      });
    }

    if (this.tabStaffBtn) {
      this.tabStaffBtn.addEventListener('click', () => {
        if (this.selectedStaffId === null) {
          return;
        }
        this.activeDialogScope = 'staff';
        this.resetForm();
        this.clearDialogError();
        this.renderDialog();
      });
    }

    if (this.modeSelect) {
      this.modeSelect.addEventListener('change', () => {
        this.syncModeFieldVisibility();
      });
    }

    if (this.startInput) {
      this.startInput.addEventListener('blur', () => {
        if (this.startInput) {
          this.startInput.value = normalizeTimeInput(this.startInput.value);
        }
      });
    }

    if (this.endInput) {
      this.endInput.addEventListener('blur', () => {
        if (this.endInput) {
          this.endInput.value = normalizeTimeInput(this.endInput.value);
        }
      });
    }

    if (this.cancelEditBtn) {
      this.cancelEditBtn.addEventListener('click', () => {
        this.resetForm();
        this.clearDialogError();
      });
    }

    if (this.dialogForm) {
      this.dialogForm.addEventListener('submit', (event: SubmitEvent) => {
        event.preventDefault();
        void this.handleFormSubmit();
      });
    }
  }

  private renderBar(): void {
    const hasSelectedRow = this.selectedStaffId !== null;
    if (this.staffNameBadge) {
      this.staffNameBadge.hidden = !hasSelectedRow;
      this.staffNameBadge.textContent = hasSelectedRow ? `Vorlagen fuer ${this.selectedStaffName}:` : '';
    }

    if (this.emptyPromptEl) {
      this.emptyPromptEl.hidden = hasSelectedRow;
    }

    if (!this.chipsContainer) {
      return;
    }

    this.chipsContainer.replaceChildren();
    if (!hasSelectedRow) {
      this.chipsContainer.hidden = true;
      return;
    }

    this.chipsContainer.hidden = false;
    const personalTemplates =
      this.selectedStaffId !== null ? (this.staffTemplatesById.get(this.selectedStaffId) ?? []) : [];

    const scopedList: ScopedShiftTimeTemplate[] = [
      ...this.facilityTemplates.map((tpl) => ({ ...tpl, scope: 'facility' as const })),
      ...personalTemplates.map((tpl) => ({ ...tpl, scope: 'staff' as const })),
    ];

    if (scopedList.length === 0) {
      const emptyHint = document.createElement('span');
      emptyHint.className = 'text-muted schedule-template-empty-hint';
      emptyHint.textContent = 'Noch keine Zeitvorlagen hinterlegt - ueber "Vorlagen verwalten" anlegen.';
      this.chipsContainer.appendChild(emptyHint);
      return;
    }

    for (const template of scopedList) {
      const chip = document.createElement('button');
      chip.type = 'button';
      chip.className =
        template.scope === 'staff'
          ? 'schedule-template-chip schedule-template-chip--staff'
          : 'schedule-template-chip schedule-template-chip--facility';
      chip.draggable = true;
      chip.dataset.templateId = template.id;
      chip.dataset.templateScope = template.scope;

      const isActive = this.activeStampTemplateId === template.id;
      chip.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      chip.classList.toggle('is-active', isActive);

      const hint = formatTemplateTimeHint(template);
      const scopeDesc = template.scope === 'staff' ? 'Persoenliche Vorlage' : 'Einrichtungs-Standard';
      chip.title = `${scopeDesc}: ${template.label} (${hint}) - Klicken fuer Stempel-Modus oder auf Tag ziehen`;

      const labelSpan = document.createElement('span');
      labelSpan.className = 'schedule-template-chip-label';
      labelSpan.textContent = template.label;

      const timeSpan = document.createElement('span');
      timeSpan.className = 'schedule-template-chip-time tabular-nums';
      timeSpan.textContent = hint;

      chip.appendChild(labelSpan);
      chip.appendChild(timeSpan);

      if (template.scope === 'staff') {
        const personalTag = document.createElement('span');
        personalTag.className = 'schedule-template-chip-tag';
        personalTag.textContent = 'Persoenlich';
        chip.appendChild(personalTag);
      }

      chip.addEventListener('click', () => {
        this.onToggleStamp(template);
      });

      chip.addEventListener('dragstart', (event: DragEvent) => {
        if (event.dataTransfer) {
          event.dataTransfer.effectAllowed = 'copy';
          event.dataTransfer.setData('application/x-schedule-template', template.id);
          event.dataTransfer.setData('text/plain', `template:${template.id}`);
        }
        chip.classList.add('is-dragging');
        this.onTemplateDragStart(template);
      });

      chip.addEventListener('dragend', () => {
        chip.classList.remove('is-dragging');
        this.onTemplateDragEnd();
      });

      this.chipsContainer.appendChild(chip);
    }
  }

  private syncChipActiveStates(): void {
    if (!this.chipsContainer) {
      return;
    }
    const chips = this.chipsContainer.querySelectorAll<HTMLButtonElement>('[data-template-id]');
    for (const chip of chips) {
      const active = this.activeStampTemplateId !== null && chip.dataset.templateId === this.activeStampTemplateId;
      chip.setAttribute('aria-pressed', active ? 'true' : 'false');
      chip.classList.toggle('is-active', active);
    }
  }

  private canEditCurrentDialogScope(): boolean {
    if (this.activeDialogScope === 'facility') {
      return this.canEditFacilityTemplates;
    }
    return this.selectedStaffId !== null && this.selectedStaffCanEdit;
  }

  private currentDialogTemplates(): ShiftTimeTemplateDto[] {
    if (this.activeDialogScope === 'facility') {
      return this.facilityTemplates;
    }
    return this.selectedStaffId !== null ? (this.staffTemplatesById.get(this.selectedStaffId) ?? []) : [];
  }

  private renderDialog(): void {
    if (!this.dialog) {
      return;
    }

    if (this.tabFacilityBtn) {
      const isFac = this.activeDialogScope === 'facility';
      this.tabFacilityBtn.setAttribute('aria-selected', isFac ? 'true' : 'false');
      this.tabFacilityBtn.classList.toggle('is-active', isFac);
    }

    if (this.tabStaffBtn) {
      const hasStaff = this.selectedStaffId !== null;
      this.tabStaffBtn.disabled = !hasStaff;
      const isStaff = this.activeDialogScope === 'staff';
      this.tabStaffBtn.setAttribute('aria-selected', isStaff ? 'true' : 'false');
      this.tabStaffBtn.classList.toggle('is-active', isStaff);
      this.tabStaffBtn.textContent = hasStaff
        ? `Persoenlich: ${this.selectedStaffName}`
        : 'Persoenlich (Zeile waehlen)';
    }

    const canEdit = this.canEditCurrentDialogScope();
    const templates = this.currentDialogTemplates();

    if (this.scopeHintEl) {
      if (this.activeDialogScope === 'facility') {
        this.scopeHintEl.textContent = canEdit
          ? `Einrichtungsweite Standard-Vorlagen (${templates.length}/${MAX_TIME_TEMPLATES_PER_SCOPE}). Gelten als Schnellauswahl fuer alle Mitarbeitenden.`
          : 'Nur Lesezugriff: Bereichs-Planer koennen Einrichtungs-Standards verwenden, aber nur Einrichtungsleitungen oder Gesamt-Planer duerfen sie bearbeiten.';
      } else {
        this.scopeHintEl.textContent = `Persoenliche Zeitvorlagen fuer ${this.selectedStaffName} (${templates.length}/${MAX_TIME_TEMPLATES_PER_SCOPE}).`;
      }
    }

    if (this.dialogListEl) {
      this.dialogListEl.replaceChildren();
      if (templates.length === 0) {
        const empty = document.createElement('p');
        empty.className = 'text-muted schedule-templates-empty';
        empty.textContent = 'In diesem Bereich sind noch keine Vorlagen angelegt.';
        this.dialogListEl.appendChild(empty);
      } else {
        for (const tpl of templates) {
          const item = document.createElement('div');
          item.className = 'schedule-templates-list-item';

          const info = document.createElement('div');
          info.className = 'schedule-templates-list-info';

          const title = document.createElement('strong');
          title.textContent = tpl.label;

          const meta = document.createElement('span');
          meta.className = 'text-muted tabular-nums';
          meta.textContent = `${formatTemplateModeLabel(tpl.mode)} (${formatTemplateTimeHint(tpl)})`;

          info.appendChild(title);
          info.appendChild(meta);
          item.appendChild(info);

          if (canEdit) {
            const actions = document.createElement('div');
            actions.className = 'schedule-templates-list-actions';

            const editBtn = document.createElement('button');
            editBtn.type = 'button';
            editBtn.className = 'btn btn-secondary schedule-templates-item-btn';
            editBtn.textContent = 'Bearbeiten';
            editBtn.addEventListener('click', () => {
              this.loadIntoForm(tpl);
            });

            const deleteBtn = document.createElement('button');
            deleteBtn.type = 'button';
            deleteBtn.className = 'btn btn-danger schedule-templates-item-btn';
            deleteBtn.textContent = 'Loeschen';
            deleteBtn.addEventListener('click', () => {
              void this.handleDelete(tpl.id);
            });

            actions.appendChild(editBtn);
            actions.appendChild(deleteBtn);
            item.appendChild(actions);
          }

          this.dialogListEl.appendChild(item);
        }
      }
    }

    if (this.dialogForm) {
      this.dialogForm.hidden = !canEdit;
    }

    this.syncModeFieldVisibility();
  }

  private loadIntoForm(template: ShiftTimeTemplateDto): void {
    this.editingTemplateId = template.id;
    if (this.formTitleEl) {
      this.formTitleEl.textContent = `Vorlage "${template.label}" bearbeiten`;
    }
    if (this.labelInput) {
      this.labelInput.value = template.label;
    }
    if (this.modeSelect) {
      this.modeSelect.value = template.mode;
    }
    if (this.startInput) {
      this.startInput.value = template.startTime ?? '';
    }
    if (this.endInput) {
      this.endInput.value = template.endTime ?? '';
    }
    if (this.cancelEditBtn) {
      this.cancelEditBtn.hidden = false;
    }
    this.clearDialogError();
    this.syncModeFieldVisibility();
    this.labelInput?.focus();
  }

  private resetForm(): void {
    this.editingTemplateId = null;
    if (this.formTitleEl) {
      this.formTitleEl.textContent = 'Neue Zeitvorlage anlegen';
    }
    if (this.labelInput) {
      this.labelInput.value = '';
    }
    if (this.modeSelect) {
      this.modeSelect.value = 'start_only';
    }
    if (this.startInput) {
      this.startInput.value = '';
    }
    if (this.endInput) {
      this.endInput.value = '';
    }
    if (this.cancelEditBtn) {
      this.cancelEditBtn.hidden = true;
    }
    this.syncModeFieldVisibility();
  }

  private syncModeFieldVisibility(): void {
    const mode = this.readModeValue();
    if (this.startWrap) {
      this.startWrap.hidden = mode === 'end_only';
    }
    if (this.endWrap) {
      this.endWrap.hidden = mode === 'start_only';
    }
  }

  private readModeValue(): ShiftTimeTemplateMode {
    const raw = this.modeSelect?.value;
    if (raw === 'end_only' || raw === 'fixed_range') {
      return raw;
    }
    return 'start_only';
  }

  private showDialogError(message: string): void {
    if (!this.dialogErrorEl) {
      return;
    }
    this.dialogErrorEl.textContent = message;
    this.dialogErrorEl.hidden = false;
  }

  private clearDialogError(): void {
    if (!this.dialogErrorEl) {
      return;
    }
    this.dialogErrorEl.textContent = '';
    this.dialogErrorEl.hidden = true;
  }

  private async handleFormSubmit(): Promise<void> {
    if (this.isSubmitting || !this.canEditCurrentDialogScope()) {
      return;
    }

    const mode = this.readModeValue();
    const label = this.labelInput?.value.trim() ?? '';
    const startTime = mode === 'end_only' ? '' : normalizeTimeInput(this.startInput?.value ?? '');
    const endTime = mode === 'start_only' ? '' : normalizeTimeInput(this.endInput?.value ?? '');

    if (this.startInput && mode !== 'end_only') {
      this.startInput.value = startTime;
    }
    if (this.endInput && mode !== 'start_only') {
      this.endInput.value = endTime;
    }

    const validationError = validateTimeTemplateDraft({ label, mode, startTime, endTime });
    if (validationError !== null) {
      this.showDialogError(validationError);
      return;
    }

    const url =
      this.activeDialogScope === 'facility'
        ? this.facilitySaveUrl
        : this.selectedStaffId !== null
          ? this.staffSaveUrlTemplate.replace('__STAFF_ID__', encodeURIComponent(this.selectedStaffId))
          : '';
    if (url === '') {
      this.showDialogError('Ziel-URL fuer Zeitvorlagen fehlt.');
      return;
    }

    this.isSubmitting = true;
    if (this.submitBtn) {
      this.submitBtn.disabled = true;
    }
    this.clearDialogError();

    try {
      const bodyPayload: Record<string, unknown> = {
        label,
        mode,
        startTime: mode === 'end_only' ? null : startTime,
        endTime: mode === 'start_only' ? null : endTime,
        year: this.year,
      };
      if (this.editingTemplateId !== null) {
        bodyPayload.id = this.editingTemplateId;
      }

      const response = await fetch(url, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': this.csrfToken,
        },
        body: JSON.stringify(bodyPayload),
      });

      const data: unknown = await parseJsonResponse<unknown>(response);
      if (!response.ok) {
        const message =
          typeof data === 'object' &&
          data !== null &&
          'error' in data &&
          typeof (data as TemplateApiError).error === 'string'
            ? (data as TemplateApiError).error
            : 'Zeitvorlage konnte nicht gespeichert werden.';
        this.showDialogError(message);
        return;
      }

      const typed = data as TemplateApiSuccess;
      this.applyUpdatedTemplates(typed.scope, typed.staffId, typed.templates);
      this.resetForm();
      this.renderDialog();
      this.renderBar();
      this.onToast('Zeitvorlage gespeichert.', 'success');
    } catch (error) {
      if (error instanceof SessionExpiredError) {
        this.showDialogError(error.message);
        return;
      }
      this.showDialogError('Verbindungsfehler beim Speichern der Zeitvorlage.');
    } finally {
      this.isSubmitting = false;
      if (this.submitBtn) {
        this.submitBtn.disabled = false;
      }
    }
  }

  private async handleDelete(templateId: string): Promise<void> {
    if (this.isSubmitting || !this.canEditCurrentDialogScope()) {
      return;
    }

    const url =
      this.activeDialogScope === 'facility'
        ? this.facilityDeleteUrl
        : this.selectedStaffId !== null
          ? this.staffDeleteUrlTemplate.replace('__STAFF_ID__', encodeURIComponent(this.selectedStaffId))
          : '';
    if (url === '') {
      return;
    }

    this.isSubmitting = true;
    this.clearDialogError();

    try {
      const response = await fetch(url, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': this.csrfToken,
        },
        body: JSON.stringify({ id: templateId, year: this.year }),
      });

      const data: unknown = await parseJsonResponse<unknown>(response);
      if (!response.ok) {
        const message =
          typeof data === 'object' &&
          data !== null &&
          'error' in data &&
          typeof (data as TemplateApiError).error === 'string'
            ? (data as TemplateApiError).error
            : 'Zeitvorlage konnte nicht geloescht werden.';
        this.showDialogError(message);
        return;
      }

      const typed = data as TemplateApiSuccess;
      this.applyUpdatedTemplates(typed.scope, typed.staffId, typed.templates);
      if (this.editingTemplateId === templateId) {
        this.resetForm();
      }
      this.onTemplateRemoved(templateId);
      this.renderDialog();
      this.renderBar();
      this.onToast('Zeitvorlage geloescht.', 'success');
    } catch (error) {
      if (error instanceof SessionExpiredError) {
        this.showDialogError(error.message);
        return;
      }
      this.showDialogError('Verbindungsfehler beim Loeschen der Zeitvorlage.');
    } finally {
      this.isSubmitting = false;
    }
  }

  private applyUpdatedTemplates(
    scope: ShiftTimeTemplateScope,
    staffId: string | null,
    templates: ShiftTimeTemplateDto[]
  ): void {
    if (scope === 'facility') {
      this.facilityTemplates = templates;
      this.root.dataset.facilityTimeTemplates = JSON.stringify(templates);
      return;
    }

    if (staffId !== null) {
      this.staffTemplatesById.set(staffId, templates);
      const row = this.root.querySelector<HTMLTableRowElement>(
        `[data-employee-row][data-staff-id="${CSS.escape(staffId)}"]`
      );
      if (row) {
        row.dataset.staffTimeTemplates = JSON.stringify(templates);
      }
    }
  }
}
