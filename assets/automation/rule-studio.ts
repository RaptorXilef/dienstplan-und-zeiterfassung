import { parseJsonResponse, SessionExpiredError } from '../ui/json-response.ts';
import {
  canAssignTemplateToStaff,
  type EmployeeCardMeta,
  filterEmployeeCards,
  parseDragPayload,
  type RollingPeriod,
  type RollingPeriodUnit,
  type RulePriority,
  type RuleTemplateDraft,
  type RuleTemplateItem,
  serializeDragPayload,
  summarizeRuleTemplateGerman,
  toggleStampTemplate,
  validateRollingPeriod,
} from './rule-studio-model.ts';

interface ShiftTypeMeta {
  id: string;
  name: string;
  timeRangeLabel: string;
}

interface StaffProfileSeed {
  staffId: string;
  autoScheduleEnabled: boolean;
  allowedWeekdays: number[];
  earliestStart: string;
  latestEnd: string;
  preferredStart: string;
  allowSecondaryAreas: boolean;
  allowances: Record<
    string,
    {
      minPerWeek: number;
      targetPerWeek: number;
      maxPerWeek: number;
      maxPerMonth: number | null;
      rollingCount: number | null;
      rollingValue: number | null;
      rollingUnit: RollingPeriodUnit | null;
      allowedWeekdays: number[];
      preferredWeekdays: number[];
    }
  >;
}

interface AssignApiResponse {
  ok?: boolean;
  error?: string;
  staffId?: string;
  templateId?: string;
  assignedTemplateIds?: string[];
  appliedTemplates?: RuleTemplateItem[];
  customRuleSummaries?: string[];
  effectiveSummaryLines?: string[];
  conflicts?: string[];
  hasCustomRules?: boolean;
}

interface SaveTemplateApiResponse {
  ok?: boolean;
  error?: string;
  template?: RuleTemplateItem;
  templates?: RuleTemplateItem[];
}

interface DeleteTemplateApiResponse {
  ok?: boolean;
  error?: string;
  deletedId?: string;
  templates?: RuleTemplateItem[];
}

const DRAG_MIME = 'application/x-dp-rule-studio';

function parseJsonAttribute<T>(el: HTMLElement, attr: string, fallback: T): T {
  const raw = el.dataset[attr];
  if (!raw) {
    return fallback;
  }
  try {
    return JSON.parse(raw) as T;
  } catch {
    return fallback;
  }
}

export function initRuleStudio(): void {
  const root = document.querySelector<HTMLElement>('[data-rule-studio]');
  if (!root) {
    return;
  }

  const csrfToken = root.dataset.csrfToken ?? '';
  const saveTemplateUrl = root.dataset.saveTemplateUrl ?? '';
  const deleteTemplateUrl = root.dataset.deleteTemplateUrl ?? '';
  const assignUrl = root.dataset.assignUrl ?? '';
  const unassignUrl = root.dataset.unassignUrl ?? '';
  const canManageTemplates = root.dataset.canManageTemplates === 'true';
  const focusedStaffId = root.dataset.focusedStaffId ?? '';

  let templates: RuleTemplateItem[] = parseJsonAttribute<RuleTemplateItem[]>(root, 'templates', []);
  const shiftTypes: ShiftTypeMeta[] = parseJsonAttribute<ShiftTypeMeta[]>(root, 'shiftTypes', []);
  const staffProfilesById: Record<string, StaffProfileSeed> = parseJsonAttribute<Record<string, StaffProfileSeed>>(
    root,
    'staffProfiles',
    {}
  );

  const shiftTypeNamesById: Record<string, string> = {};
  for (const st of shiftTypes) {
    shiftTypeNamesById[st.id] = st.name;
  }

  const paletteList = root.querySelector<HTMLElement>('[data-rule-template-list]');
  const removeDropzone = root.querySelector<HTMLElement>('[data-rule-remove-dropzone]');
  const stampBanner = root.querySelector<HTMLElement>('[data-rule-stamp-banner]');
  const stampBannerLabel = root.querySelector<HTMLElement>('[data-rule-stamp-label]');
  const stampCancelBtn = root.querySelector<HTMLButtonElement>('[data-rule-stamp-cancel]');
  const liveRegion = root.querySelector<HTMLElement>('[data-rule-studio-live]');
  const toastEl = root.querySelector<HTMLElement>('[data-rule-studio-toast]');

  const searchInput = root.querySelector<HTMLInputElement>('[data-studio-search]');
  const areaFilter = root.querySelector<HTMLSelectElement>('[data-studio-area-filter]');
  const priorityFilter = root.querySelector<HTMLSelectElement>('[data-studio-priority-filter]');
  const onlyCustomToggle = root.querySelector<HTMLInputElement>('[data-studio-only-custom]');
  const visibleCountEl = root.querySelector<HTMLElement>('[data-studio-visible-count]');

  const templateDialog = document.getElementById('rule-template-dialog');
  const templateForm =
    templateDialog instanceof HTMLDialogElement
      ? templateDialog.querySelector<HTMLFormElement>('[data-rule-template-form]')
      : null;
  const templateDialogTitle =
    templateDialog instanceof HTMLDialogElement
      ? templateDialog.querySelector<HTMLElement>('[data-rule-template-dialog-title]')
      : null;
  const templatePreviewEl =
    templateDialog instanceof HTMLDialogElement
      ? templateDialog.querySelector<HTMLElement>('[data-rule-template-preview]')
      : null;
  const templateErrorEl =
    templateDialog instanceof HTMLDialogElement
      ? templateDialog.querySelector<HTMLElement>('[data-rule-template-error]')
      : null;

  const deleteTemplateDialog = document.getElementById('rule-template-delete-dialog');
  const deleteTemplateNameEl =
    deleteTemplateDialog instanceof HTMLDialogElement
      ? deleteTemplateDialog.querySelector<HTMLElement>('[data-delete-template-name]')
      : null;
  const deleteTemplateConfirmBtn =
    deleteTemplateDialog instanceof HTMLDialogElement
      ? deleteTemplateDialog.querySelector<HTMLButtonElement>('[data-confirm-delete-template]')
      : null;

  const assignDialog = document.getElementById('rule-assign-dialog');
  const assignDialogStaffName =
    assignDialog instanceof HTMLDialogElement
      ? assignDialog.querySelector<HTMLElement>('[data-assign-dialog-staff-name]')
      : null;
  const assignDialogList =
    assignDialog instanceof HTMLDialogElement
      ? assignDialog.querySelector<HTMLElement>('[data-assign-dialog-list]')
      : null;

  const staffProfileDialog = document.getElementById('rule-staff-profile-dialog');
  const staffProfileForm =
    staffProfileDialog instanceof HTMLDialogElement
      ? staffProfileDialog.querySelector<HTMLFormElement>('[data-studio-profile-form]')
      : null;
  const staffProfileTitle =
    staffProfileDialog instanceof HTMLDialogElement
      ? staffProfileDialog.querySelector<HTMLElement>('[data-studio-profile-title]')
      : null;

  let activeStampTemplateId: string | null = null;
  let pendingDeleteTemplateId: string | null = null;
  let toastTimeoutId: number | null = null;

  const announce = (message: string): void => {
    if (liveRegion) {
      liveRegion.textContent = message;
    }
  };

  const showToast = (message: string, tone: 'success' | 'error' | 'info' = 'success'): void => {
    announce(message);
    if (!toastEl) {
      return;
    }
    toastEl.textContent = message;
    toastEl.classList.remove('rule-studio-toast--success', 'rule-studio-toast--error', 'rule-studio-toast--info');
    toastEl.classList.add(`rule-studio-toast--${tone}`);
    toastEl.hidden = false;
    if (toastTimeoutId !== null) {
      window.clearTimeout(toastTimeoutId);
    }
    toastTimeoutId = window.setTimeout(() => {
      toastEl.hidden = true;
    }, 4200);
  };

  const getTemplateById = (id: string): RuleTemplateItem | undefined => templates.find((tpl) => tpl.id === id);

  const getStaffCards = (): HTMLElement[] => Array.from(root.querySelectorAll<HTMLElement>('[data-studio-staff-card]'));

  const getAssignedIdsForCard = (card: HTMLElement): string[] => {
    const raw = card.dataset.assignedTemplateIds ?? '';
    return raw
      .split(',')
      .map((item) => item.trim())
      .filter((item) => item.length > 0);
  };

  const updateStampModeUi = (): void => {
    const activeTpl = activeStampTemplateId ? getTemplateById(activeStampTemplateId) : undefined;
    if (!activeTpl) {
      activeStampTemplateId = null;
    }

    if (stampBanner && stampBannerLabel) {
      if (activeTpl) {
        stampBannerLabel.textContent = `Zuweisungs-Pinsel aktiv: "${activeTpl.name}" - Mitarbeitende anklicken zum Zuweisen (Esc beendet)`;
        stampBanner.hidden = false;
      } else {
        stampBanner.hidden = true;
      }
    }

    for (const btn of root.querySelectorAll<HTMLButtonElement>('[data-template-stamp-btn]')) {
      const tplId = btn.dataset.templateStampBtn ?? '';
      const isActive = activeStampTemplateId !== null && tplId === activeStampTemplateId;
      btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      btn.closest('[data-rule-template-chip]')?.classList.toggle('is-stamp-active', isActive);
    }

    for (const card of getStaffCards()) {
      const editable = card.dataset.ruleDropTarget === 'editable';
      card.classList.toggle('is-stamp-ready', Boolean(activeTpl) && editable);
    }
  };

  const collectCardMetas = (): EmployeeCardMeta[] =>
    getStaffCards().map((card) => {
      const assignedIds = getAssignedIdsForCard(card);
      const assignedPriorities: RulePriority[] = [];
      for (const tplId of assignedIds) {
        const tpl = getTemplateById(tplId);
        if (tpl) {
          assignedPriorities.push(tpl.priority);
        }
      }
      return {
        staffId: card.dataset.staffId ?? '',
        name: card.dataset.staffName ?? '',
        areaId: card.dataset.areaId ?? '',
        areaName: card.dataset.areaName ?? '',
        hasCustomRules: card.dataset.hasCustomRules === 'true',
        assignedTemplateIds: assignedIds,
        assignedPriorities,
        summaryText: card.dataset.summaryText ?? '',
      };
    });

  const applyFilters = (): void => {
    const metas = collectCardMetas();
    const rawPriority = priorityFilter?.value ?? 'all';
    const priority: 'all' | RulePriority = rawPriority === 'must' || rawPriority === 'should' ? rawPriority : 'all';

    const matchedIds = new Set(
      filterEmployeeCards(metas, {
        query: searchInput?.value ?? '',
        areaId: areaFilter?.value ?? '',
        priority,
        onlyCustom: onlyCustomToggle?.checked ?? false,
      })
    );

    let shown = 0;
    for (const card of getStaffCards()) {
      const visible = matchedIds.has(card.dataset.staffId ?? '');
      card.hidden = !visible;
      if (visible) {
        shown += 1;
      }
    }

    if (visibleCountEl) {
      visibleCountEl.textContent = `${shown} von ${metas.length}`;
    }
  };

  const buildPriorityBadge = (priority: RulePriority, label: string): HTMLSpanElement => {
    const badge = document.createElement('span');
    badge.className = `rule-priority-badge rule-priority-badge--${priority}`;
    badge.textContent = label;
    return badge;
  };

  const renderStaffCardRules = (card: HTMLElement, data: AssignApiResponse): void => {
    const staffId = card.dataset.staffId ?? '';
    const staffName = card.dataset.staffName ?? 'Mitarbeitende';
    const editable = card.dataset.ruleDropTarget === 'editable';
    const appliedTemplates = data.appliedTemplates ?? [];
    const customSummaries = data.customRuleSummaries ?? [];
    const conflicts = data.conflicts ?? [];
    const assignedIds = data.assignedTemplateIds ?? [];

    card.dataset.assignedTemplateIds = assignedIds.join(',');
    card.dataset.hasCustomRules = data.hasCustomRules ? 'true' : 'false';
    card.dataset.summaryText = [...appliedTemplates.map((t) => `${t.name} ${t.summary}`), ...customSummaries].join(' ');

    const chipsContainer = card.querySelector<HTMLElement>('[data-staff-assigned-chips]');
    if (chipsContainer) {
      chipsContainer.replaceChildren();
      for (const tpl of appliedTemplates) {
        const chip = document.createElement('span');
        chip.className = `rule-assigned-chip rule-assigned-chip--${tpl.priority}`;
        chip.dataset.assignedTemplateChip = 'true';
        chip.dataset.staffId = staffId;
        chip.dataset.templateId = tpl.id;
        chip.title = `${tpl.priorityFullLabel}: ${tpl.summary}`;
        if (editable) {
          chip.draggable = true;
          bindAssignedChipDrag(chip);
        }

        chip.append(buildPriorityBadge(tpl.priority, tpl.priorityLabel));

        const nameSpan = document.createElement('span');
        nameSpan.className = 'rule-assigned-chip-name';
        nameSpan.textContent = tpl.name;
        chip.append(nameSpan);

        if (editable) {
          const removeBtn = document.createElement('button');
          removeBtn.type = 'button';
          removeBtn.className = 'rule-chip-remove-btn';
          removeBtn.dataset.unassignTemplateBtn = 'true';
          removeBtn.dataset.staffId = staffId;
          removeBtn.dataset.templateId = tpl.id;
          removeBtn.setAttribute('aria-label', `Vorlage ${tpl.name} von ${staffName} entfernen`);
          removeBtn.textContent = 'x';
          chip.append(removeBtn);
        }

        chipsContainer.append(chip);
      }
    }

    const summaryContainer = card.querySelector<HTMLElement>('[data-staff-custom-summary]');
    if (summaryContainer) {
      summaryContainer.replaceChildren();
      if (customSummaries.length === 0 && appliedTemplates.length === 0) {
        const p = document.createElement('p');
        p.className = 'text-muted rule-studio-standard-note';
        p.textContent = 'Einrichtungs-Standard (keine persoenlichen Abweichungen)';
        summaryContainer.append(p);
      } else if (customSummaries.length > 0) {
        const list = document.createElement('ul');
        list.className = 'rule-summary-list';
        for (const line of customSummaries) {
          const li = document.createElement('li');
          li.textContent = line;
          list.append(li);
        }
        summaryContainer.append(list);
      }
    }

    const conflictsContainer = card.querySelector<HTMLElement>('[data-staff-conflicts]');
    if (conflictsContainer) {
      conflictsContainer.replaceChildren();
      conflictsContainer.hidden = conflicts.length === 0;
      for (const conflict of conflicts) {
        const alertItem = document.createElement('div');
        alertItem.className = 'rule-conflict-note';
        alertItem.setAttribute('role', 'alert');
        alertItem.textContent = conflict;
        conflictsContainer.append(alertItem);
      }
    }

    applyFilters();
  };

  const postJson = async <TResponse extends { ok?: boolean; error?: string }>(
    url: string,
    body: Record<string, unknown>
  ): Promise<{ ok: boolean; status: number; sessionExpired?: boolean; data: TResponse }> => {
    try {
      const response = await fetch(url, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
          Accept: 'application/json',
          'X-CSRF-Token': csrfToken,
        },
        body: JSON.stringify(body),
      });

      const data = await parseJsonResponse<TResponse>(response);
      return { ok: response.ok && data.ok === true, status: response.status, data };
    } catch (error: unknown) {
      if (error instanceof SessionExpiredError) {
        return {
          ok: false,
          status: 401,
          sessionExpired: true,
          data: { error: error.message } as TResponse,
        };
      }
      return {
        ok: false,
        status: 0,
        data: { error: 'Verbindungsfehler bei der Kommunikation mit dem Server.' } as TResponse,
      };
    }
  };

  const pendingAssignmentKeys = new Set<string>();

  const assignTemplate = async (staffId: string, templateId: string): Promise<void> => {
    const card = root.querySelector<HTMLElement>(`[data-studio-staff-card][data-staff-id="${CSS.escape(staffId)}"]`);
    if (card?.dataset.ruleDropTarget !== 'editable') {
      showToast('Keine Bearbeitungsberechtigung fuer diesen Bereich.', 'error');
      return;
    }

    const assignedIds = getAssignedIdsForCard(card);
    if (!canAssignTemplateToStaff(assignedIds, templateId)) {
      showToast('Diese Regelvorlage ist der Person bereits zugewiesen.', 'info');
      return;
    }

    const opKey = `assign:${staffId}:${templateId}`;
    if (pendingAssignmentKeys.has(opKey)) {
      return;
    }
    pendingAssignmentKeys.add(opKey);

    try {
      const tpl = getTemplateById(templateId);
      const result = await postJson<AssignApiResponse>(assignUrl, { staffId, templateId });
      if (!result.ok) {
        showToast(result.data.error ?? 'Regelvorlage konnte nicht zugewiesen werden.', 'error');
        return;
      }

      renderStaffCardRules(card, result.data);
      showToast(`Vorlage "${tpl?.name ?? ''}" wurde ${card.dataset.staffName ?? ''} zugewiesen.`, 'success');
    } finally {
      pendingAssignmentKeys.delete(opKey);
    }
  };

  const unassignTemplate = async (staffId: string, templateId: string): Promise<void> => {
    const card = root.querySelector<HTMLElement>(`[data-studio-staff-card][data-staff-id="${CSS.escape(staffId)}"]`);
    if (card?.dataset.ruleDropTarget !== 'editable') {
      showToast('Keine Bearbeitungsberechtigung fuer diesen Bereich.', 'error');
      return;
    }

    const opKey = `unassign:${staffId}:${templateId}`;
    if (pendingAssignmentKeys.has(opKey)) {
      return;
    }
    pendingAssignmentKeys.add(opKey);

    try {
      const tpl = getTemplateById(templateId);
      const result = await postJson<AssignApiResponse>(unassignUrl, { staffId, templateId });
      if (!result.ok) {
        showToast(result.data.error ?? 'Regelvorlage konnte nicht entfernt werden.', 'error');
        return;
      }

      renderStaffCardRules(card, result.data);
      showToast(
        `Vorlage "${tpl?.name ?? ''}" wurde von ${card.dataset.staffName ?? ''} entfernt (Einzelregeln blieben unveraendert).`,
        'success'
      );
    } finally {
      pendingAssignmentKeys.delete(opKey);
    }
  };

  const setDropTargetsHighlighted = (active: boolean): void => {
    for (const card of getStaffCards()) {
      const editable = card.dataset.ruleDropTarget === 'editable';
      card.classList.toggle('is-drop-target', active && editable);
      if (!active) {
        card.classList.remove('is-drop-hover');
      }
    }
  };

  const setRemoveZoneVisible = (visible: boolean): void => {
    if (!removeDropzone) {
      return;
    }
    removeDropzone.hidden = !visible;
    removeDropzone.classList.remove('is-drop-hover');
    if (visible) {
      announce('Regelvorlage hierher ziehen zum Entfernen von dieser Person.');
    }
  };

  const bindPaletteChipDrag = (chipEl: HTMLElement): void => {
    chipEl.addEventListener('dragstart', (event: DragEvent) => {
      const templateId = chipEl.dataset.ruleTemplateId ?? '';
      if (!templateId || !event.dataTransfer) {
        return;
      }
      const payload = serializeDragPayload({ type: 'assign', templateId });
      event.dataTransfer.setData(DRAG_MIME, payload);
      event.dataTransfer.setData('text/plain', payload);
      event.dataTransfer.effectAllowed = 'copy';
      chipEl.classList.add('is-dragging');
      setDropTargetsHighlighted(true);
    });

    chipEl.addEventListener('dragend', () => {
      chipEl.classList.remove('is-dragging');
      setDropTargetsHighlighted(false);
    });
  };

  const bindAssignedChipDrag = (chipEl: HTMLElement): void => {
    chipEl.addEventListener('dragstart', (event: DragEvent) => {
      const staffId = chipEl.dataset.staffId ?? '';
      const templateId = chipEl.dataset.templateId ?? '';
      if (!staffId || !templateId || !event.dataTransfer) {
        return;
      }
      const payload = serializeDragPayload({ type: 'unassign', staffId, templateId });
      event.dataTransfer.setData(DRAG_MIME, payload);
      event.dataTransfer.setData('text/plain', payload);
      event.dataTransfer.effectAllowed = 'move';
      chipEl.classList.add('is-dragging');
      setRemoveZoneVisible(true);
    });

    chipEl.addEventListener('dragend', () => {
      chipEl.classList.remove('is-dragging');
      setRemoveZoneVisible(false);
    });
  };

  const renderPalette = (): void => {
    if (!paletteList) {
      return;
    }
    paletteList.replaceChildren();

    if (templates.length === 0) {
      const empty = document.createElement('p');
      empty.className = 'text-muted rule-studio-empty-note';
      empty.textContent =
        'Noch keine Regelvorlagen angelegt. Erstellen Sie Vorlagen wie "Kein Fruehdienst" oder "Max. 4 Spaetdienste / 60 Tage" und ziehen Sie sie einfach auf Mitarbeitende.';
      paletteList.append(empty);
      return;
    }

    for (const tpl of templates) {
      const card = document.createElement('article');
      card.className = `rule-template-chip rule-template-chip--${tpl.priority}`;
      card.dataset.ruleTemplateChip = 'true';
      card.dataset.ruleTemplateId = tpl.id;
      card.dataset.rulePriority = tpl.priority;
      card.draggable = true;
      bindPaletteChipDrag(card);

      const mainBtn = document.createElement('button');
      mainBtn.type = 'button';
      mainBtn.className = 'rule-template-chip-main';
      mainBtn.dataset.templateStampBtn = tpl.id;
      mainBtn.setAttribute('aria-pressed', activeStampTemplateId === tpl.id ? 'true' : 'false');

      const headerRow = document.createElement('span');
      headerRow.className = 'rule-template-chip-header';
      headerRow.append(buildPriorityBadge(tpl.priority, tpl.priorityLabel));

      const titleEl = document.createElement('strong');
      titleEl.className = 'rule-template-chip-title';
      titleEl.textContent = tpl.name;
      headerRow.append(titleEl);
      mainBtn.append(headerRow);

      const summaryEl = document.createElement('span');
      summaryEl.className = 'rule-template-chip-summary';
      summaryEl.textContent = tpl.summary;
      mainBtn.append(summaryEl);

      card.append(mainBtn);

      if (canManageTemplates) {
        const actions = document.createElement('div');
        actions.className = 'rule-template-chip-actions';

        const editBtn = document.createElement('button');
        editBtn.type = 'button';
        editBtn.className = 'btn btn-secondary rule-template-action-btn';
        editBtn.dataset.editRuleTemplate = tpl.id;
        editBtn.setAttribute('aria-label', `Regelvorlage ${tpl.name} bearbeiten`);
        editBtn.textContent = 'Bearbeiten';
        actions.append(editBtn);

        const delBtn = document.createElement('button');
        delBtn.type = 'button';
        delBtn.className = 'btn btn-danger rule-template-action-btn';
        delBtn.dataset.deleteRuleTemplate = tpl.id;
        delBtn.setAttribute('aria-label', `Regelvorlage ${tpl.name} loeschen`);
        delBtn.textContent = 'Loeschen';
        actions.append(delBtn);

        card.append(actions);
      }

      paletteList.append(card);
    }

    updateStampModeUi();
  };

  const readTemplateFormDraft = (): {
    id: string | null;
    name: string;
    description: string | null;
    draft: RuleTemplateDraft;
    periodError: string | null;
  } => {
    if (!templateForm) {
      return {
        id: null,
        name: '',
        description: null,
        draft: {
          priority: 'must',
          blockedWeekdays: [],
          excludedShiftTypeIds: [],
          preferredShiftTypeIds: [],
          preferredWeekdays: [],
          earliestStartTime: null,
          latestEndTime: null,
          maxShiftTypeId: null,
          maxShiftCount: null,
          maxShiftPeriod: null,
          allowSecondaryAreas: null,
        },
        periodError: null,
      };
    }

    const fd = new FormData(templateForm);
    const rawId = String(fd.get('id') ?? '').trim();
    const name = String(fd.get('name') ?? '').trim();
    const rawPriority = String(fd.get('priority') ?? 'must');
    const priority: RulePriority = rawPriority === 'should' ? 'should' : 'must';
    const rawDescription = String(fd.get('description') ?? '').trim();

    const blockedWeekdays = fd
      .getAll('blockedWeekdays[]')
      .map((val) => Number(val))
      .filter((n) => Number.isInteger(n) && n >= 1 && n <= 7);
    const preferredWeekdays = fd
      .getAll('preferredWeekdays[]')
      .map((val) => Number(val))
      .filter((n) => Number.isInteger(n) && n >= 1 && n <= 7);
    const excludedShiftTypeIds = fd
      .getAll('excludedShiftTypeIds[]')
      .map((val) => String(val).trim())
      .filter((s) => s.length > 0);
    const preferredShiftTypeIds = fd
      .getAll('preferredShiftTypeIds[]')
      .map((val) => String(val).trim())
      .filter((s) => s.length > 0);

    const rawEarliest = String(fd.get('earliestStartTime') ?? '').trim();
    const rawLatest = String(fd.get('latestEndTime') ?? '').trim();

    const rawMaxShiftTypeId = String(fd.get('maxShiftTypeId') ?? '').trim();
    const rawMaxShiftCount = String(fd.get('maxShiftCount') ?? '').trim();
    const rawPeriodVal = String(fd.get('maxShiftPeriodValue') ?? '').trim();
    const rawPeriodUnit = String(fd.get('maxShiftPeriodUnit') ?? 'days').trim();

    let maxShiftPeriod: RollingPeriod | null = null;
    let periodError: string | null = null;
    const maxShiftCount = rawMaxShiftCount !== '' ? Number(rawMaxShiftCount) : null;

    if (rawMaxShiftTypeId !== '' || rawMaxShiftCount !== '' || rawPeriodVal !== '') {
      const unit: RollingPeriodUnit = rawPeriodUnit === 'weeks' || rawPeriodUnit === 'months' ? rawPeriodUnit : 'days';
      const parsedVal = Number(rawPeriodVal);
      if (rawPeriodVal !== '') {
        periodError = validateRollingPeriod(parsedVal, unit);
        if (periodError === null) {
          maxShiftPeriod = { value: parsedVal, unit };
        }
      }
    }

    const rawSecondary = String(fd.get('allowSecondaryAreas') ?? '');
    const allowSecondaryAreas = rawSecondary === 'false' ? false : rawSecondary === 'true' ? true : null;

    return {
      id: rawId !== '' ? rawId : null,
      name,
      description: rawDescription !== '' ? rawDescription : null,
      draft: {
        priority,
        blockedWeekdays,
        excludedShiftTypeIds,
        preferredShiftTypeIds,
        preferredWeekdays,
        earliestStartTime: rawEarliest !== '' ? rawEarliest : null,
        latestEndTime: rawLatest !== '' ? rawLatest : null,
        maxShiftTypeId: rawMaxShiftTypeId !== '' ? rawMaxShiftTypeId : null,
        maxShiftCount: maxShiftCount !== null && Number.isInteger(maxShiftCount) ? maxShiftCount : null,
        maxShiftPeriod,
        allowSecondaryAreas,
      },
      periodError,
    };
  };

  const updateTemplateLivePreview = (): void => {
    if (!templatePreviewEl) {
      return;
    }
    const { draft } = readTemplateFormDraft();
    const prefix = draft.priority === 'must' ? '[Muss] ' : '[Soll/Kann] ';
    templatePreviewEl.textContent = `${prefix}${summarizeRuleTemplateGerman(draft, shiftTypeNamesById)}`;
  };

  const openTemplateDialog = (existing: RuleTemplateItem | null): void => {
    if (!(templateDialog instanceof HTMLDialogElement) || !templateForm) {
      return;
    }
    templateForm.reset();
    if (templateErrorEl) {
      templateErrorEl.hidden = true;
      templateErrorEl.textContent = '';
    }
    if (templateDialogTitle) {
      templateDialogTitle.textContent = existing ? 'Regelvorlage bearbeiten' : 'Neue Regelvorlage anlegen';
    }

    const setField = (selector: string, value: string): void => {
      const field = templateForm.querySelector<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(selector);
      if (field) {
        field.value = value;
      }
    };

    if (existing) {
      setField('[name="id"]', existing.id);
      setField('[name="name"]', existing.name);
      setField('[name="priority"]', existing.priority);
      setField('[name="description"]', existing.description ?? '');
      setField('[name="earliestStartTime"]', existing.earliestStartTime ?? '');
      setField('[name="latestEndTime"]', existing.latestEndTime ?? '');
      setField('[name="maxShiftTypeId"]', existing.maxShiftTypeId ?? '');
      setField('[name="maxShiftCount"]', existing.maxShiftCount !== null ? String(existing.maxShiftCount) : '');
      setField(
        '[name="maxShiftPeriodValue"]',
        existing.maxShiftPeriod !== null ? String(existing.maxShiftPeriod.value) : ''
      );
      setField('[name="maxShiftPeriodUnit"]', existing.maxShiftPeriod?.unit ?? 'days');
      setField(
        '[name="allowSecondaryAreas"]',
        existing.allowSecondaryAreas === null ? '' : existing.allowSecondaryAreas ? 'true' : 'false'
      );

      for (const cb of templateForm.querySelectorAll<HTMLInputElement>('input[name="blockedWeekdays[]"]')) {
        cb.checked = existing.blockedWeekdays.includes(Number(cb.value));
      }
      for (const cb of templateForm.querySelectorAll<HTMLInputElement>('input[name="preferredWeekdays[]"]')) {
        cb.checked = existing.preferredWeekdays.includes(Number(cb.value));
      }
      for (const cb of templateForm.querySelectorAll<HTMLInputElement>('input[name="excludedShiftTypeIds[]"]')) {
        cb.checked = existing.excludedShiftTypeIds.includes(cb.value);
      }
      for (const cb of templateForm.querySelectorAll<HTMLInputElement>('input[name="preferredShiftTypeIds[]"]')) {
        cb.checked = existing.preferredShiftTypeIds.includes(cb.value);
      }
    } else {
      setField('[name="id"]', '');
      setField('[name="priority"]', 'must');
      setField('[name="maxShiftPeriodUnit"]', 'days');
    }

    updateTemplateLivePreview();
    if (!templateDialog.open) {
      templateDialog.showModal();
    }
  };

  const openAssignDialogForStaff = (card: HTMLElement): void => {
    if (!(assignDialog instanceof HTMLDialogElement) || !assignDialogList) {
      return;
    }
    const staffId = card.dataset.staffId ?? '';
    const staffName = card.dataset.staffName ?? '';
    const assignedIds = getAssignedIdsForCard(card);

    if (assignDialogStaffName) {
      assignDialogStaffName.textContent = staffName;
    }
    assignDialogList.replaceChildren();

    const available = templates.filter((tpl) => canAssignTemplateToStaff(assignedIds, tpl.id));
    if (available.length === 0) {
      const note = document.createElement('p');
      note.className = 'text-muted';
      note.textContent =
        templates.length === 0
          ? 'Es sind noch keine Regelvorlagen angelegt.'
          : 'Alle vorhandenen Regelvorlagen sind dieser Person bereits zugewiesen.';
      assignDialogList.append(note);
    } else {
      for (const tpl of available) {
        const optionBtn = document.createElement('button');
        optionBtn.type = 'button';
        optionBtn.className = 'rule-assign-option-btn';

        const header = document.createElement('span');
        header.className = 'rule-template-chip-header';
        header.append(buildPriorityBadge(tpl.priority, tpl.priorityLabel));
        const nameEl = document.createElement('strong');
        nameEl.textContent = tpl.name;
        header.append(nameEl);
        optionBtn.append(header);

        const summary = document.createElement('span');
        summary.className = 'rule-template-chip-summary';
        summary.textContent = tpl.summary;
        optionBtn.append(summary);

        optionBtn.addEventListener('click', () => {
          assignDialog.close();
          void assignTemplate(staffId, tpl.id);
        });

        assignDialogList.append(optionBtn);
      }
    }

    if (!assignDialog.open) {
      assignDialog.showModal();
    }
  };

  const openStaffProfileDialog = (card: HTMLElement): void => {
    if (!(staffProfileDialog instanceof HTMLDialogElement) || !staffProfileForm) {
      return;
    }
    const staffId = card.dataset.staffId ?? '';
    const staffName = card.dataset.staffName ?? '';
    const seed = staffProfilesById[staffId];

    staffProfileForm.reset();
    if (staffProfileTitle) {
      staffProfileTitle.textContent = `Einzelregeln: ${staffName}`;
    }

    const staffInput = staffProfileForm.querySelector<HTMLInputElement>('input[name="staff_id"]');
    if (staffInput) {
      staffInput.value = staffId;
    }

    const setInput = (selector: string, val: string): void => {
      const el = staffProfileForm.querySelector<HTMLInputElement | HTMLSelectElement>(selector);
      if (el) {
        el.value = val;
      }
    };
    const setCheck = (selector: string, checked: boolean): void => {
      const el = staffProfileForm.querySelector<HTMLInputElement>(selector);
      if (el) {
        el.checked = checked;
      }
    };

    if (seed) {
      setCheck('input[name="auto_schedule_enabled"]', seed.autoScheduleEnabled);
      setCheck('input[name="allow_secondary_areas"]', seed.allowSecondaryAreas);
      setInput('input[name="earliest_start"]', seed.earliestStart);
      setInput('input[name="latest_end"]', seed.latestEnd);
      setInput('input[name="preferred_start"]', seed.preferredStart);

      for (const cb of staffProfileForm.querySelectorAll<HTMLInputElement>('input[name="allowed_weekdays[]"]')) {
        cb.checked = seed.allowedWeekdays.includes(Number(cb.value));
      }

      for (const st of shiftTypes) {
        const al = seed.allowances[st.id];
        setCheck(`input[name="allowance_enabled[${CSS.escape(st.id)}]"]`, Boolean(al));
        setInput(`input[name="allowance_min[${CSS.escape(st.id)}]"]`, String(al?.minPerWeek ?? 0));
        setInput(`input[name="allowance_target[${CSS.escape(st.id)}]"]`, String(al?.targetPerWeek ?? 0));
        setInput(`input[name="allowance_max[${CSS.escape(st.id)}]"]`, String(al?.maxPerWeek ?? 2));
        setInput(
          `input[name="allowance_max_per_month[${CSS.escape(st.id)}]"]`,
          al?.maxPerMonth !== null && al?.maxPerMonth !== undefined ? String(al.maxPerMonth) : ''
        );
        setInput(
          `input[name="allowance_rolling_count[${CSS.escape(st.id)}]"]`,
          al?.rollingCount !== null && al?.rollingCount !== undefined ? String(al.rollingCount) : ''
        );
        setInput(
          `input[name="allowance_rolling_period_value[${CSS.escape(st.id)}]"]`,
          al?.rollingValue !== null && al?.rollingValue !== undefined ? String(al.rollingValue) : ''
        );
        setInput(`select[name="allowance_rolling_period_unit[${CSS.escape(st.id)}]"]`, al?.rollingUnit ?? 'days');

        for (const cb of staffProfileForm.querySelectorAll<HTMLInputElement>(
          `input[name="allowance_allowed_weekdays[${CSS.escape(st.id)}][]"]`
        )) {
          cb.checked = al ? al.allowedWeekdays.includes(Number(cb.value)) : false;
        }
        for (const cb of staffProfileForm.querySelectorAll<HTMLInputElement>(
          `input[name="allowance_preferred_weekdays[${CSS.escape(st.id)}][]"]`
        )) {
          cb.checked = al ? al.preferredWeekdays.includes(Number(cb.value)) : false;
        }
      }
    }

    if (!staffProfileDialog.open) {
      staffProfileDialog.showModal();
    }
  };

  // Wire initial drag listeners on server-rendered chips
  for (const chip of root.querySelectorAll<HTMLElement>('[data-rule-template-chip]')) {
    bindPaletteChipDrag(chip);
  }
  for (const chip of root.querySelectorAll<HTMLElement>('[data-assigned-template-chip]')) {
    if (chip.draggable) {
      bindAssignedChipDrag(chip);
    }
  }

  // Wire drop targets on employee cards
  for (const card of getStaffCards()) {
    const editable = card.dataset.ruleDropTarget === 'editable';
    if (!editable) {
      continue;
    }

    card.addEventListener('dragover', (event: DragEvent) => {
      event.preventDefault();
      if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'copy';
      }
      card.classList.add('is-drop-hover');
    });

    card.addEventListener('dragleave', (event: DragEvent) => {
      if (event.relatedTarget instanceof Node && card.contains(event.relatedTarget)) {
        return;
      }
      card.classList.remove('is-drop-hover');
    });

    card.addEventListener('drop', (event: DragEvent) => {
      event.preventDefault();
      card.classList.remove('is-drop-hover');
      setDropTargetsHighlighted(false);
      const raw = event.dataTransfer?.getData(DRAG_MIME) || event.dataTransfer?.getData('text/plain') || '';
      const payload = parseDragPayload(raw);
      if (payload?.type === 'assign') {
        void assignTemplate(card.dataset.staffId ?? '', payload.templateId);
      }
    });

    card.addEventListener('click', (event: MouseEvent) => {
      if (!activeStampTemplateId) {
        return;
      }
      const target = event.target;
      if (target instanceof HTMLElement && target.closest('button, a, input, select')) {
        return;
      }
      void assignTemplate(card.dataset.staffId ?? '', activeStampTemplateId);
    });
  }

  // Wire remove dropzone
  if (removeDropzone) {
    removeDropzone.addEventListener('dragover', (event: DragEvent) => {
      event.preventDefault();
      if (event.dataTransfer) {
        event.dataTransfer.dropEffect = 'move';
      }
      removeDropzone.classList.add('is-drop-hover');
    });

    removeDropzone.addEventListener('dragleave', () => {
      removeDropzone.classList.remove('is-drop-hover');
    });

    removeDropzone.addEventListener('drop', (event: DragEvent) => {
      event.preventDefault();
      removeDropzone.classList.remove('is-drop-hover');
      setRemoveZoneVisible(false);
      const raw = event.dataTransfer?.getData(DRAG_MIME) || event.dataTransfer?.getData('text/plain') || '';
      const payload = parseDragPayload(raw);
      if (payload?.type === 'unassign') {
        void unassignTemplate(payload.staffId, payload.templateId);
      }
    });
  }

  // Delegated click handlers inside Studio root
  root.addEventListener('click', (event: MouseEvent) => {
    const target = event.target;
    if (!(target instanceof HTMLElement)) {
      return;
    }

    const createTrigger = target.closest<HTMLElement>('[data-create-rule-template]');
    if (createTrigger) {
      openTemplateDialog(null);
      return;
    }

    const editTrigger = target.closest<HTMLElement>('[data-edit-rule-template]');
    if (editTrigger) {
      const tpl = getTemplateById(editTrigger.dataset.editRuleTemplate ?? '');
      if (tpl) {
        openTemplateDialog(tpl);
      }
      return;
    }

    const deleteTrigger = target.closest<HTMLElement>('[data-delete-rule-template]');
    if (deleteTrigger && deleteTemplateDialog instanceof HTMLDialogElement) {
      const tpl = getTemplateById(deleteTrigger.dataset.deleteRuleTemplate ?? '');
      if (tpl) {
        pendingDeleteTemplateId = tpl.id;
        if (deleteTemplateNameEl) {
          deleteTemplateNameEl.textContent = tpl.name;
        }
        if (!deleteTemplateDialog.open) {
          deleteTemplateDialog.showModal();
        }
      }
      return;
    }

    const stampBtn = target.closest<HTMLButtonElement>('[data-template-stamp-btn]');
    if (stampBtn) {
      activeStampTemplateId = toggleStampTemplate(activeStampTemplateId, stampBtn.dataset.templateStampBtn ?? '');
      updateStampModeUi();
      return;
    }

    const unassignBtn = target.closest<HTMLButtonElement>('[data-unassign-template-btn]');
    if (unassignBtn) {
      void unassignTemplate(unassignBtn.dataset.staffId ?? '', unassignBtn.dataset.templateId ?? '');
      return;
    }

    const openAssignBtn = target.closest<HTMLButtonElement>('[data-open-assign-dialog]');
    if (openAssignBtn) {
      const card = openAssignBtn.closest<HTMLElement>('[data-studio-staff-card]');
      if (card) {
        openAssignDialogForStaff(card);
      }
      return;
    }

    const openProfileBtn = target.closest<HTMLButtonElement>('[data-open-staff-profile]');
    if (openProfileBtn) {
      const card = openProfileBtn.closest<HTMLElement>('[data-studio-staff-card]');
      if (card) {
        openStaffProfileDialog(card);
      }
    }
  });

  if (stampCancelBtn) {
    stampCancelBtn.addEventListener('click', () => {
      activeStampTemplateId = null;
      updateStampModeUi();
    });
  }

  document.addEventListener('keydown', (event: KeyboardEvent) => {
    if (event.key === 'Escape' && activeStampTemplateId !== null) {
      activeStampTemplateId = null;
      updateStampModeUi();
    }
  });

  // Template create/edit form submit
  if (templateForm && templateDialog instanceof HTMLDialogElement) {
    templateForm.addEventListener('input', updateTemplateLivePreview);
    templateForm.addEventListener('change', updateTemplateLivePreview);

    templateForm.addEventListener('submit', (event: SubmitEvent) => {
      event.preventDefault();
      const { id, name, description, draft, periodError } = readTemplateFormDraft();
      if (periodError) {
        if (templateErrorEl) {
          templateErrorEl.textContent = periodError;
          templateErrorEl.hidden = false;
        }
        return;
      }

      const submitBtn = templateForm.querySelector<HTMLButtonElement>('button[type="submit"]');
      if (submitBtn?.disabled) {
        return;
      }

      void (async () => {
        if (submitBtn) {
          submitBtn.disabled = true;
        }
        try {
          const result = await postJson<SaveTemplateApiResponse>(saveTemplateUrl, {
            id,
            name,
            priority: draft.priority,
            description,
            blockedWeekdays: draft.blockedWeekdays,
            excludedShiftTypeIds: draft.excludedShiftTypeIds,
            preferredShiftTypeIds: draft.preferredShiftTypeIds,
            preferredWeekdays: draft.preferredWeekdays,
            earliestStartTime: draft.earliestStartTime,
            latestEndTime: draft.latestEndTime,
            maxShiftTypeId: draft.maxShiftTypeId,
            maxShiftCount: draft.maxShiftCount,
            maxShiftPeriod: draft.maxShiftPeriod,
            allowSecondaryAreas: draft.allowSecondaryAreas,
          });

          if (!result.ok || !result.data.templates) {
            if (templateErrorEl) {
              templateErrorEl.textContent = result.data.error ?? 'Regelvorlage konnte nicht gespeichert werden.';
              templateErrorEl.hidden = false;
            }
            return;
          }

          templates = result.data.templates;
          renderPalette();
          templateDialog.close();
          showToast(`Regelvorlage "${result.data.template?.name ?? name}" gespeichert.`, 'success');
        } finally {
          if (submitBtn) {
            submitBtn.disabled = false;
          }
        }
      })();
    });
  }

  // Delete template confirm
  if (deleteTemplateConfirmBtn && deleteTemplateDialog instanceof HTMLDialogElement) {
    deleteTemplateConfirmBtn.addEventListener('click', () => {
      const targetId = pendingDeleteTemplateId;
      if (!targetId || deleteTemplateConfirmBtn.disabled) {
        return;
      }

      void (async () => {
        deleteTemplateConfirmBtn.disabled = true;
        try {
          const result = await postJson<DeleteTemplateApiResponse>(deleteTemplateUrl, { id: targetId });
          if (!result.ok || !result.data.templates) {
            showToast(result.data.error ?? 'Regelvorlage konnte nicht geloescht werden.', 'error');
            return;
          }

          templates = result.data.templates;
          if (activeStampTemplateId === targetId) {
            activeStampTemplateId = null;
          }
          renderPalette();

          // Remove deleted chip from any staff card cleanly in the DOM
          for (const chip of root.querySelectorAll<HTMLElement>(
            `[data-assigned-template-chip][data-template-id="${CSS.escape(targetId)}"]`
          )) {
            const card = chip.closest<HTMLElement>('[data-studio-staff-card]');
            chip.remove();
            if (card) {
              const nextIds = getAssignedIdsForCard(card).filter((item) => item !== targetId);
              card.dataset.assignedTemplateIds = nextIds.join(',');
            }
          }

          deleteTemplateDialog.close();
          pendingDeleteTemplateId = null;
          showToast('Regelvorlage wurde geloescht.', 'success');
          applyFilters();
        } finally {
          deleteTemplateConfirmBtn.disabled = false;
        }
      })();
    });
  }

  // Filter controls
  searchInput?.addEventListener('input', applyFilters);
  areaFilter?.addEventListener('change', applyFilters);
  priorityFilter?.addEventListener('change', applyFilters);
  onlyCustomToggle?.addEventListener('change', applyFilters);
  applyFilters();

  // Focus & highlight specific staff member when navigated from ?staff=<id>
  if (focusedStaffId !== '') {
    const focusedCard = root.querySelector<HTMLElement>(
      `[data-studio-staff-card][data-staff-id="${CSS.escape(focusedStaffId)}"]`
    );
    if (focusedCard) {
      focusedCard.classList.add('rule-studio-staff-card--focused');
      focusedCard.scrollIntoView({ block: 'nearest' });
    }
  }
}
