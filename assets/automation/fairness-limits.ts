import { formatRollingPeriodGerman, type RollingPeriodUnit, validateRollingPeriod } from './rule-studio-model.ts';

export type FairnessLimitTargetMode = 'shift_type' | 'manual_range';

export interface FairnessLimitRuleDto {
  id: string;
  label: string;
  target_mode: FairnessLimitTargetMode;
  shift_type_code: string | null;
  start_time: string | null;
  end_time: string | null;
  weekdays: number[];
  max_must: number | null;
  max_should: number | null;
  period: {
    value: number;
    unit: RollingPeriodUnit;
  };
}

export interface FairnessLimitDraft {
  id: string;
  label: string;
  targetMode: FairnessLimitTargetMode;
  shiftTypeCode: string;
  startTime: string;
  endTime: string;
  restrictWeekdays: boolean;
  weekdays: readonly number[];
  maxMustRaw: string;
  maxShouldRaw: string;
  periodValueRaw: string;
  periodUnit: RollingPeriodUnit;
}

export interface FairnessTargetVisibility {
  showShiftType: boolean;
  showManualRange: boolean;
}

interface ShiftTypeOptionDto {
  code: string;
  name: string;
  timeRangeLabel: string;
}

const TIME_PATTERN = /^(?:[01]\d|2[0-3]):[0-5]\d$/;

const WEEKDAY_SHORT: Record<number, string> = {
  1: 'Mo',
  2: 'Di',
  3: 'Mi',
  4: 'Do',
  5: 'Fr',
  6: 'Sa',
  7: 'So',
};

export function resolveFairnessTargetVisibility(targetMode: FairnessLimitTargetMode): FairnessTargetVisibility {
  return {
    showShiftType: targetMode === 'shift_type',
    showManualRange: targetMode === 'manual_range',
  };
}

function parseOptionalInt(raw: string): number | null | 'invalid' {
  const trimmed = raw.trim();
  if (trimmed === '') {
    return null;
  }
  if (!/^\d+$/.test(trimmed)) {
    return 'invalid';
  }
  return Number(trimmed);
}

export function validateFairnessLimitDraft(draft: FairnessLimitDraft): string | null {
  if (draft.targetMode === 'shift_type') {
    if (draft.shiftTypeCode.trim() === '') {
      return 'Bitte einen Schichttyp auswaehlen.';
    }
  } else {
    const start = draft.startTime.trim();
    const end = draft.endTime.trim();
    if (!TIME_PATTERN.test(start) || !TIME_PATTERN.test(end)) {
      return 'Bitte Start- und Endzeit im Format HH:MM (z. B. 14:00 und 17:30) angeben.';
    }
    if (end <= start) {
      return 'Die Endzeit muss nach der Startzeit liegen.';
    }
  }

  const maxMust = parseOptionalInt(draft.maxMustRaw);
  if (maxMust === 'invalid' || (maxMust !== null && (maxMust < 0 || maxMust > 365))) {
    return 'Muss-Limit muss eine Zahl zwischen 0 und 365 sein.';
  }

  const maxShould = parseOptionalInt(draft.maxShouldRaw);
  if (maxShould === 'invalid' || (maxShould !== null && (maxShould < 0 || maxShould > 365))) {
    return 'Soll-Limit muss eine Zahl zwischen 0 und 365 sein.';
  }

  if (maxMust === null && maxShould === null) {
    return 'Bitte mindestens ein Muss-Limit oder ein Soll-Limit angeben.';
  }

  if (maxMust !== null && maxShould !== null && maxShould > maxMust) {
    return 'Das Soll-Limit darf das Muss-Limit nicht ueberschreiten.';
  }

  const periodVal = Number(draft.periodValueRaw.trim());
  const periodError = validateRollingPeriod(periodVal, draft.periodUnit);
  if (periodError !== null) {
    return periodError;
  }

  if (draft.restrictWeekdays && draft.weekdays.length === 0) {
    return 'Bitte mindestens einen Wochentag auswaehlen oder die Einschraenkung deaktivieren.';
  }

  return null;
}

export function buildFairnessLimitRuleFromDraft(draft: FairnessLimitDraft, fallbackId: string): FairnessLimitRuleDto {
  const maxMust = parseOptionalInt(draft.maxMustRaw);
  const maxShould = parseOptionalInt(draft.maxShouldRaw);
  const sortedDays = draft.restrictWeekdays
    ? Array.from(new Set(draft.weekdays.filter((d) => Number.isInteger(d) && d >= 1 && d <= 7))).sort((a, b) => a - b)
    : [];

  return {
    id: draft.id.trim() !== '' ? draft.id.trim() : fallbackId,
    label: draft.label.trim(),
    target_mode: draft.targetMode,
    shift_type_code: draft.targetMode === 'shift_type' ? draft.shiftTypeCode.trim() : null,
    start_time: draft.targetMode === 'manual_range' ? draft.startTime.trim() : null,
    end_time: draft.targetMode === 'manual_range' ? draft.endTime.trim() : null,
    weekdays: sortedDays,
    max_must: typeof maxMust === 'number' ? maxMust : null,
    max_should: typeof maxShould === 'number' ? maxShould : null,
    period: {
      value: Number(draft.periodValueRaw.trim()),
      unit: draft.periodUnit,
    },
  };
}

export function summarizeFairnessLimitGerman(
  rule: FairnessLimitRuleDto,
  shiftTypeNamesByCode: Readonly<Record<string, string>>
): string {
  const targetLabel =
    rule.target_mode === 'shift_type'
      ? (shiftTypeNamesByCode[rule.shift_type_code ?? ''] ?? rule.shift_type_code ?? 'Schichttyp')
      : `${rule.start_time ?? ''}-${rule.end_time ?? ''} Uhr`;

  const daySuffix =
    rule.weekdays.length > 0 ? ` (${rule.weekdays.map((d) => WEEKDAY_SHORT[d] ?? String(d)).join(', ')})` : '';

  const limits: string[] = [];
  if (rule.max_should !== null) {
    limits.push(`Soll ${rule.max_should}x`);
  }
  if (rule.max_must !== null) {
    limits.push(`Muss max. ${rule.max_must}x`);
  }

  const periodText = formatRollingPeriodGerman(rule.period.value, rule.period.unit);
  return `${targetLabel}${daySuffix}: ${limits.join(' / ')} pro ${periodText}`;
}

function parseInitialRules(raw: string): FairnessLimitRuleDto[] {
  try {
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return [];
    }
    return parsed as FairnessLimitRuleDto[];
  } catch {
    return [];
  }
}

function parseShiftTypeNames(raw: string): Record<string, string> {
  try {
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return {};
    }
    const map: Record<string, string> = {};
    for (const item of parsed as ShiftTypeOptionDto[]) {
      if (typeof item.code === 'string' && typeof item.name === 'string') {
        map[item.code] = item.name;
      }
    }
    return map;
  } catch {
    return {};
  }
}

export function initFairnessLimitsEditor(): void {
  const form = document.querySelector<HTMLFormElement>('[data-fairness-editor]');
  if (!form) {
    return;
  }

  const jsonInput = form.querySelector<HTMLInputElement>('[data-fairness-rules-json]');
  const listEl = form.querySelector<HTMLElement>('[data-fairness-rules-list]');
  const countEl = form.querySelector<HTMLElement>('[data-fairness-rule-count]');
  const composerEl = form.querySelector<HTMLElement>('[data-fairness-rule-composer]');
  if (!jsonInput || !listEl || !composerEl) {
    return;
  }

  const composerTitleEl = composerEl.querySelector<HTMLElement>('[data-fairness-composer-title]');
  const errorEl = composerEl.querySelector<HTMLElement>('[data-fairness-composer-error]');
  const previewEl = composerEl.querySelector<HTMLElement>('[data-fairness-rule-preview]');
  const targetModeSelect = composerEl.querySelector<HTMLSelectElement>('[data-fairness-target-mode]');
  const shiftTypeWrap = composerEl.querySelector<HTMLElement>('[data-fairness-shift-type-wrap]');
  const shiftTypeSelect = composerEl.querySelector<HTMLSelectElement>('[data-fairness-shift-type-code]');
  const rangeWraps = Array.from(composerEl.querySelectorAll<HTMLElement>('[data-fairness-range-wrap]'));
  const startInput = composerEl.querySelector<HTMLInputElement>('[data-fairness-start-time]');
  const endInput = composerEl.querySelector<HTMLInputElement>('[data-fairness-end-time]');
  const labelInput = composerEl.querySelector<HTMLInputElement>('[data-fairness-label]');
  const maxMustInput = composerEl.querySelector<HTMLInputElement>('[data-fairness-max-must]');
  const maxShouldInput = composerEl.querySelector<HTMLInputElement>('[data-fairness-max-should]');
  const periodValInput = composerEl.querySelector<HTMLInputElement>('[data-fairness-period-value]');
  const periodUnitSelect = composerEl.querySelector<HTMLSelectElement>('[data-fairness-period-unit]');
  const weekdaysToggle = composerEl.querySelector<HTMLInputElement>('[data-fairness-weekdays-toggle]');
  const weekdaysWrap = composerEl.querySelector<HTMLElement>('[data-fairness-weekdays-wrap]');
  const weekdayCheckboxes = Array.from(composerEl.querySelectorAll<HTMLInputElement>('[data-fairness-weekday]'));
  const applyBtn = composerEl.querySelector<HTMLButtonElement>('[data-fairness-apply-rule]');
  const cancelEditBtn = composerEl.querySelector<HTMLButtonElement>('[data-fairness-cancel-edit]');

  const shiftTypeNamesByCode = parseShiftTypeNames(form.dataset.shiftTypes ?? '[]');
  let rules: FairnessLimitRuleDto[] = parseInitialRules(jsonInput.value);
  let editingRuleId: string | null = null;
  let generatedCounter = 1;

  function readDraft(): FairnessLimitDraft {
    const modeValue = targetModeSelect?.value === 'manual_range' ? 'manual_range' : 'shift_type';
    const unitRaw = periodUnitSelect?.value ?? 'weeks';
    const periodUnit: RollingPeriodUnit = unitRaw === 'days' || unitRaw === 'months' ? unitRaw : 'weeks';
    const checkedDays = weekdayCheckboxes
      .filter((cb) => cb.checked)
      .map((cb) => Number(cb.value))
      .filter((n) => Number.isInteger(n) && n >= 1 && n <= 7);

    return {
      id: editingRuleId ?? '',
      label: labelInput?.value ?? '',
      targetMode: modeValue,
      shiftTypeCode: shiftTypeSelect?.value ?? '',
      startTime: startInput?.value ?? '',
      endTime: endInput?.value ?? '',
      restrictWeekdays: weekdaysToggle?.checked ?? false,
      weekdays: checkedDays,
      maxMustRaw: maxMustInput?.value ?? '',
      maxShouldRaw: maxShouldInput?.value ?? '',
      periodValueRaw: periodValInput?.value ?? '1',
      periodUnit,
    };
  }

  function syncComposerVisibility(): void {
    const modeValue: FairnessLimitTargetMode =
      targetModeSelect?.value === 'manual_range' ? 'manual_range' : 'shift_type';
    const visibility = resolveFairnessTargetVisibility(modeValue);

    if (shiftTypeWrap) {
      shiftTypeWrap.hidden = !visibility.showShiftType;
    }
    if (shiftTypeSelect) {
      shiftTypeSelect.disabled = !visibility.showShiftType;
    }

    for (const wrap of rangeWraps) {
      wrap.hidden = !visibility.showManualRange;
    }
    if (startInput) {
      startInput.disabled = !visibility.showManualRange;
    }
    if (endInput) {
      endInput.disabled = !visibility.showManualRange;
    }

    const showDays = weekdaysToggle?.checked ?? false;
    if (weekdaysWrap) {
      weekdaysWrap.hidden = !showDays;
    }
  }

  function updatePreview(): void {
    if (!previewEl) {
      return;
    }
    const draft = readDraft();
    const error = validateFairnessLimitDraft(draft);
    if (error !== null) {
      previewEl.textContent = error;
      return;
    }
    const previewRule = buildFairnessLimitRuleFromDraft(draft, 'preview');
    previewEl.textContent = summarizeFairnessLimitGerman(previewRule, shiftTypeNamesByCode);
  }

  function resetComposer(): void {
    editingRuleId = null;
    if (composerTitleEl) {
      composerTitleEl.textContent = 'Neue Schichtgrenze hinzufuegen';
    }
    if (applyBtn) {
      applyBtn.textContent = 'Grenze zur Liste hinzufuegen';
    }
    if (cancelEditBtn) {
      cancelEditBtn.hidden = true;
    }
    if (errorEl) {
      errorEl.hidden = true;
      errorEl.textContent = '';
    }
    if (targetModeSelect) {
      targetModeSelect.value = 'shift_type';
    }
    if (startInput) {
      startInput.value = '';
    }
    if (endInput) {
      endInput.value = '';
    }
    if (labelInput) {
      labelInput.value = '';
    }
    if (maxMustInput) {
      maxMustInput.value = '';
    }
    if (maxShouldInput) {
      maxShouldInput.value = '';
    }
    if (periodValInput) {
      periodValInput.value = '1';
    }
    if (periodUnitSelect) {
      periodUnitSelect.value = 'weeks';
    }
    if (weekdaysToggle) {
      weekdaysToggle.checked = false;
    }
    for (const cb of weekdayCheckboxes) {
      cb.checked = false;
    }
    syncComposerVisibility();
    updatePreview();
  }

  function loadRuleIntoComposer(rule: FairnessLimitRuleDto): void {
    editingRuleId = rule.id;
    if (composerTitleEl) {
      composerTitleEl.textContent = 'Schichtgrenze bearbeiten';
    }
    if (applyBtn) {
      applyBtn.textContent = 'Aenderung uebernehmen';
    }
    if (cancelEditBtn) {
      cancelEditBtn.hidden = false;
    }
    if (errorEl) {
      errorEl.hidden = true;
      errorEl.textContent = '';
    }
    if (targetModeSelect) {
      targetModeSelect.value = rule.target_mode;
    }
    if (shiftTypeSelect && rule.shift_type_code) {
      shiftTypeSelect.value = rule.shift_type_code;
    }
    if (startInput) {
      startInput.value = rule.start_time ?? '';
    }
    if (endInput) {
      endInput.value = rule.end_time ?? '';
    }
    if (labelInput) {
      labelInput.value = rule.label;
    }
    if (maxMustInput) {
      maxMustInput.value = rule.max_must !== null ? String(rule.max_must) : '';
    }
    if (maxShouldInput) {
      maxShouldInput.value = rule.max_should !== null ? String(rule.max_should) : '';
    }
    if (periodValInput) {
      periodValInput.value = String(rule.period.value);
    }
    if (periodUnitSelect) {
      periodUnitSelect.value = rule.period.unit;
    }
    if (weekdaysToggle) {
      weekdaysToggle.checked = rule.weekdays.length > 0;
    }
    for (const cb of weekdayCheckboxes) {
      cb.checked = rule.weekdays.includes(Number(cb.value));
    }
    syncComposerVisibility();
    updatePreview();
    composerEl?.scrollIntoView({ block: 'nearest' });
  }

  function syncHiddenJson(emitChange: boolean): void {
    if (!jsonInput) {
      return;
    }
    jsonInput.value = JSON.stringify(rules);
    if (countEl) {
      countEl.textContent = String(rules.length);
    }
    if (emitChange) {
      jsonInput.dispatchEvent(new Event('input', { bubbles: true }));
    }
  }

  function renderRulesList(): void {
    if (!listEl) {
      return;
    }

    if (rules.length === 0) {
      const empty = document.createElement('p');
      empty.className = 'text-muted';
      empty.textContent = 'Noch keine einrichtungsweiten Schichtgrenzen hinterlegt.';
      listEl.replaceChildren(empty);
      return;
    }

    const cards: HTMLElement[] = [];
    for (const rule of rules) {
      const card = document.createElement('article');
      card.className = 'fairness-rule-card';
      card.dataset.fairnessRuleId = rule.id;

      const body = document.createElement('div');
      body.className = 'fairness-rule-card-body';

      const titleRow = document.createElement('div');
      titleRow.className = 'fairness-rule-card-title';

      const summaryText = summarizeFairnessLimitGerman(rule, shiftTypeNamesByCode);
      const strong = document.createElement('strong');
      strong.textContent = rule.label !== '' ? rule.label : summaryText;

      const badges = document.createElement('div');
      badges.className = 'badge-group';

      if (rule.max_must !== null) {
        const mustBadge = document.createElement('span');
        mustBadge.className = 'rule-priority-badge rule-priority-badge--must';
        mustBadge.textContent = `Muss: max. ${rule.max_must}x`;
        badges.append(mustBadge);
      }

      if (rule.max_should !== null) {
        const shouldBadge = document.createElement('span');
        shouldBadge.className = 'rule-priority-badge rule-priority-badge--should';
        shouldBadge.textContent = `Soll: ${rule.max_should}x`;
        badges.append(shouldBadge);
      }

      const periodBadge = document.createElement('span');
      periodBadge.className = 'badge badge-muted';
      periodBadge.textContent = formatRollingPeriodGerman(rule.period.value, rule.period.unit);
      badges.append(periodBadge);

      titleRow.append(strong, badges);

      const summaryPara = document.createElement('p');
      summaryPara.className = 'text-muted';
      summaryPara.textContent = summaryText;

      body.append(titleRow, summaryPara);

      const actions = document.createElement('div');
      actions.className = 'fairness-rule-card-actions';

      const editBtn = document.createElement('button');
      editBtn.type = 'button';
      editBtn.className = 'btn btn-secondary';
      editBtn.textContent = 'Bearbeiten';
      editBtn.addEventListener('click', () => {
        loadRuleIntoComposer(rule);
      });

      const removeBtn = document.createElement('button');
      removeBtn.type = 'button';
      removeBtn.className = 'btn btn-danger';
      removeBtn.textContent = 'Entfernen';
      removeBtn.addEventListener('click', () => {
        rules = rules.filter((item) => item.id !== rule.id);
        if (editingRuleId === rule.id) {
          resetComposer();
        }
        renderRulesList();
        syncHiddenJson(true);
      });

      actions.append(editBtn, removeBtn);
      card.append(body, actions);
      cards.push(card);
    }

    listEl.replaceChildren(...cards);
  }

  targetModeSelect?.addEventListener('change', () => {
    syncComposerVisibility();
    updatePreview();
  });

  weekdaysToggle?.addEventListener('change', () => {
    syncComposerVisibility();
    updatePreview();
  });

  for (const field of [
    shiftTypeSelect,
    startInput,
    endInput,
    labelInput,
    maxMustInput,
    maxShouldInput,
    periodValInput,
    periodUnitSelect,
    ...weekdayCheckboxes,
  ]) {
    field?.addEventListener('input', updatePreview);
    field?.addEventListener('change', updatePreview);
  }

  applyBtn?.addEventListener('click', () => {
    const draft = readDraft();
    const error = validateFairnessLimitDraft(draft);
    if (error !== null) {
      if (errorEl) {
        errorEl.textContent = error;
        errorEl.hidden = false;
      }
      return;
    }

    if (errorEl) {
      errorEl.hidden = true;
      errorEl.textContent = '';
    }

    const fallbackId = `fl-${Date.now()}-${generatedCounter}`;
    generatedCounter += 1;
    const nextRule = buildFairnessLimitRuleFromDraft(draft, fallbackId);

    if (editingRuleId !== null) {
      rules = rules.map((item) => (item.id === editingRuleId ? nextRule : item));
    } else {
      rules = [...rules, nextRule];
    }

    renderRulesList();
    syncHiddenJson(true);
    resetComposer();
  });

  cancelEditBtn?.addEventListener('click', () => {
    resetComposer();
  });

  form.addEventListener('automation:form-reset', () => {
    rules = parseInitialRules(jsonInput.value);
    renderRulesList();
    if (countEl) {
      countEl.textContent = String(rules.length);
    }
    resetComposer();
  });

  renderRulesList();
  syncComposerVisibility();
  updatePreview();
}
