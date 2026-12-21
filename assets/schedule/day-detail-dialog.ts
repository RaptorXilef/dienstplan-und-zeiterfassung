import { formatSignedMinutes, normalizeTimeInput, parseSignedMinutes } from './time-input.ts';
import type {
  DayDetailState,
  DayEventDto,
  DayEventTemplateDto,
  FacilityAreaOption,
  KeywordColorGroup,
  ScheduleCodeOptionDto,
  ShiftBlockPair,
} from './types.ts';

export interface DayDetailDialogContext {
  employeeName: string;
  weekdayLabel: string;
  state: DayDetailState;
  weeklyWorkDaysOverride: number | null;
  canEditOvertime: boolean;
  templates: DayEventTemplateDto[];
  areas: FacilityAreaOption[];
  keywordGroups: KeywordColorGroup[];
  suggestedNotes: string[];
  scheduleCodeOptions?: ScheduleCodeOptionDto[];
  onApply: (nextState: DayDetailState, nextWeeklyWorkDaysOverride: number | null) => void;
}

function parseTimeToMinutes(value: string): number | null {
  const match = /^(\d{2}):(\d{2})$/.exec(value);
  if (!match) {
    return null;
  }
  const hour = Number.parseInt(match[1] ?? '', 10);
  const minute = Number.parseInt(match[2] ?? '', 10);
  if (!Number.isInteger(hour) || !Number.isInteger(minute) || minute < 0 || minute > 59) {
    return null;
  }
  if (hour < 0 || hour > 24 || (hour === 24 && minute !== 0)) {
    return null;
  }
  return hour * 60 + minute;
}

function appendTokenToNote(currentRaw: string, code: string): string {
  const trimmedCode = code.trim();
  if (trimmedCode === '') {
    return currentRaw.trim();
  }

  const existingTokens = currentRaw
    .split('|')
    .map((part) => part.trim())
    .filter((part) => part !== '');

  if (existingTokens.length === 0) {
    return trimmedCode;
  }

  return [...existingTokens, trimmedCode].join(' | ');
}

export class DayDetailDialogController {
  private readonly dialog: HTMLDialogElement;
  private readonly form: HTMLFormElement;
  private readonly heading: HTMLElement;
  private readonly subheading: HTMLElement;
  private readonly errorBox: HTMLElement;
  private readonly block1StartInput: HTMLInputElement;
  private readonly block1EndInput: HTMLInputElement;
  private readonly block2StartInput: HTMLInputElement;
  private readonly block2EndInput: HTMLInputElement;
  private readonly additionalBlocksListEl: HTMLElement | null;
  private readonly additionalBlockAddBtn: HTMLButtonElement | null;
  private readonly dayNoteInput: HTMLInputElement;
  private readonly isFlextimeDayCheckbox: HTMLInputElement | null;
  private readonly flextimeLabelInput: HTMLInputElement | null;
  private readonly noteAppendSelect: HTMLSelectElement | null;
  private readonly noteAppendBtn: HTMLButtonElement | null;
  private readonly noteQuickPills: HTMLButtonElement[];
  private readonly manualBreakInput: HTMLInputElement;
  private readonly timesheetRemarkOverrideInput: HTMLInputElement | null;
  private readonly weeklyHoursInput: HTMLInputElement;
  private readonly weeklyWorkDaysInput: HTMLInputElement;
  private readonly overtimeDecimalInput: HTMLInputElement | null;
  private readonly overtimeTimeInput: HTMLInputElement | null;
  private readonly actualDetailsEl: HTMLDetailsElement | null;
  private readonly actualBlock1StartInput: HTMLInputElement | null;
  private readonly actualBlock1EndInput: HTMLInputElement | null;
  private readonly actualBlock2StartInput: HTMLInputElement | null;
  private readonly actualBlock2EndInput: HTMLInputElement | null;
  private readonly actualAdditionalBlocksListEl: HTMLElement | null;
  private readonly actualAdditionalBlockAddBtn: HTMLButtonElement | null;
  private readonly actualBreakInput: HTMLInputElement | null;
  private readonly actualReasonInput: HTMLInputElement | null;
  private readonly eventsListEl: HTMLElement | null;
  private readonly eventTemplateSelect: HTMLSelectElement | null;
  private readonly eventTitleInput: HTMLInputElement | null;
  private readonly eventStartInput: HTMLInputElement | null;
  private readonly eventEndInput: HTMLInputElement | null;
  private readonly eventTargetAreaWrap: HTMLElement | null;
  private readonly eventTargetAreaSelect: HTMLSelectElement | null;
  private readonly eventCountsCheckbox: HTMLInputElement | null;
  private readonly eventNoteInput: HTMLInputElement | null;
  private readonly eventPrivateNoteWrap: HTMLElement | null;
  private readonly eventPrivateNoteInput: HTMLInputElement | null;
  private readonly eventAddButton: HTMLButtonElement | null;
  private activeContext: DayDetailDialogContext | null = null;
  private workingEvents: DayEventDto[] = [];
  private workingAdditionalBlocks: ShiftBlockPair[] = [];
  private workingActualAdditionalBlocks: ShiftBlockPair[] = [];

  public constructor(dialog: HTMLDialogElement) {
    const form = dialog.querySelector<HTMLFormElement>('[data-day-detail-form]');
    const heading = dialog.querySelector<HTMLElement>('[data-dialog-heading]');
    const subheading = dialog.querySelector<HTMLElement>('[data-dialog-subheading]');
    const errorBox = dialog.querySelector<HTMLElement>('[data-dialog-error]');
    const block1StartInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="block1Start"]');
    const block1EndInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="block1End"]');
    const block2StartInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="block2Start"]');
    const block2EndInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="block2End"]');
    const dayNoteInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="dayNote"]');
    const manualBreakInput = dialog.querySelector<HTMLInputElement>(
      '[data-dialog-field="manualBreakCorrectionMinutes"]'
    );
    const weeklyHoursInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="weeklyHoursOverride"]');
    const weeklyWorkDaysInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="weeklyWorkDaysOverride"]');

    if (
      !form ||
      !heading ||
      !subheading ||
      !errorBox ||
      !block1StartInput ||
      !block1EndInput ||
      !block2StartInput ||
      !block2EndInput ||
      !dayNoteInput ||
      !manualBreakInput ||
      !weeklyHoursInput ||
      !weeklyWorkDaysInput
    ) {
      throw new Error('Day detail dialog is missing required form controls.');
    }

    this.dialog = dialog;
    this.form = form;
    this.heading = heading;
    this.subheading = subheading;
    this.errorBox = errorBox;
    this.block1StartInput = block1StartInput;
    this.block1EndInput = block1EndInput;
    this.block2StartInput = block2StartInput;
    this.block2EndInput = block2EndInput;
    this.additionalBlocksListEl = dialog.querySelector<HTMLElement>('[data-additional-blocks-list]');
    this.additionalBlockAddBtn = dialog.querySelector<HTMLButtonElement>('[data-additional-block-add]');
    this.dayNoteInput = dayNoteInput;
    this.isFlextimeDayCheckbox = dialog.querySelector<HTMLInputElement>('[data-dialog-field="isFlextimeDay"]');
    this.flextimeLabelInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="flextimeLabel"]');
    this.noteAppendSelect = dialog.querySelector<HTMLSelectElement>('[data-note-append-select]');
    this.noteAppendBtn = dialog.querySelector<HTMLButtonElement>('[data-note-append-btn]');
    this.noteQuickPills = Array.from(dialog.querySelectorAll<HTMLButtonElement>('[data-note-quick-pill]'));
    this.manualBreakInput = manualBreakInput;
    this.timesheetRemarkOverrideInput = dialog.querySelector<HTMLInputElement>(
      '[data-dialog-field="timesheetRemarkOverride"]'
    );
    this.weeklyHoursInput = weeklyHoursInput;
    this.weeklyWorkDaysInput = weeklyWorkDaysInput;
    this.overtimeDecimalInput = dialog.querySelector<HTMLInputElement>(
      '[data-dialog-field="manualOvertimeCorrectionDecimal"]'
    );
    this.overtimeTimeInput = dialog.querySelector<HTMLInputElement>(
      '[data-dialog-field="manualOvertimeCorrectionTime"]'
    );
    this.actualDetailsEl = dialog.querySelector<HTMLDetailsElement>('[data-actual-details]');
    this.actualBlock1StartInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="actualBlock1Start"]');
    this.actualBlock1EndInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="actualBlock1End"]');
    this.actualBlock2StartInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="actualBlock2Start"]');
    this.actualBlock2EndInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="actualBlock2End"]');
    this.actualAdditionalBlocksListEl = dialog.querySelector<HTMLElement>('[data-actual-additional-blocks-list]');
    this.actualAdditionalBlockAddBtn = dialog.querySelector<HTMLButtonElement>('[data-actual-additional-block-add]');
    this.actualBreakInput = dialog.querySelector<HTMLInputElement>(
      '[data-dialog-field="actualBreakCorrectionMinutes"]'
    );
    this.actualReasonInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="actualCorrectionReason"]');
    this.eventsListEl = dialog.querySelector<HTMLElement>('[data-dialog-events-list]');
    this.eventTemplateSelect = dialog.querySelector<HTMLSelectElement>('[data-event-add-template]');
    this.eventTitleInput = dialog.querySelector<HTMLInputElement>('[data-event-add-title]');
    this.eventStartInput = dialog.querySelector<HTMLInputElement>('[data-event-add-start]');
    this.eventEndInput = dialog.querySelector<HTMLInputElement>('[data-event-add-end]');
    this.eventTargetAreaWrap = dialog.querySelector<HTMLElement>('[data-event-target-area-wrap]');
    this.eventTargetAreaSelect = dialog.querySelector<HTMLSelectElement>('[data-event-add-target-area]');
    this.eventCountsCheckbox = dialog.querySelector<HTMLInputElement>('[data-event-add-counts]');
    this.eventNoteInput = dialog.querySelector<HTMLInputElement>('[data-event-add-note]');
    this.eventPrivateNoteWrap = dialog.querySelector<HTMLElement>('[data-event-private-note-wrap]');
    this.eventPrivateNoteInput = dialog.querySelector<HTMLInputElement>('[data-event-add-private-note]');
    this.eventAddButton = dialog.querySelector<HTMLButtonElement>('[data-event-add-btn]');

    this.bindEvents();
  }

  public open(context: DayDetailDialogContext): void {
    this.activeContext = context;
    this.workingEvents = context.state.dayEvents.map((ev) => ({ ...ev }));
    this.workingAdditionalBlocks = context.state.additionalBlocks.map((b) => ({ ...b }));
    this.workingActualAdditionalBlocks = context.state.actualAdditionalBlocks.map((b) => ({ ...b }));
    this.heading.textContent = `Tagesdetails: ${context.employeeName}`;
    this.subheading.textContent = context.weekdayLabel;
    this.clearError();

    this.block1StartInput.value = context.state.block1Start;
    this.block1EndInput.value = context.state.block1End;
    this.block2StartInput.value = context.state.block2Start;
    this.block2EndInput.value = context.state.block2End;
    this.renderAdditionalBlocks();

    this.dayNoteInput.value = context.state.dayNote;
    if (this.isFlextimeDayCheckbox) {
      this.isFlextimeDayCheckbox.checked = context.state.isFlextimeDay;
    }
    if (this.flextimeLabelInput) {
      this.flextimeLabelInput.value = context.state.flextimeLabel;
    }
    this.populateNoteAppendOptions(context.scheduleCodeOptions ?? [], context.keywordGroups, context.suggestedNotes);

    this.manualBreakInput.value = String(context.state.manualBreakCorrectionMinutes);
    if (this.timesheetRemarkOverrideInput) {
      this.timesheetRemarkOverrideInput.value = context.state.timesheetRemarkOverride;
    }
    this.weeklyHoursInput.value =
      context.state.weeklyHoursOverride !== null ? String(context.state.weeklyHoursOverride) : '';
    this.weeklyWorkDaysInput.value =
      context.weeklyWorkDaysOverride !== null ? String(context.weeklyWorkDaysOverride) : '';

    if (this.overtimeDecimalInput) {
      this.overtimeDecimalInput.value = String(context.state.manualOvertimeCorrectionDecimal);
    }

    if (this.overtimeTimeInput) {
      this.overtimeTimeInput.value = formatSignedMinutes(context.state.manualOvertimeCorrectionMinutes);
    }

    if (this.actualBlock1StartInput) {
      this.actualBlock1StartInput.value = context.state.actualBlock1Start;
    }
    if (this.actualBlock1EndInput) {
      this.actualBlock1EndInput.value = context.state.actualBlock1End;
    }
    if (this.actualBlock2StartInput) {
      this.actualBlock2StartInput.value = context.state.actualBlock2Start;
    }
    if (this.actualBlock2EndInput) {
      this.actualBlock2EndInput.value = context.state.actualBlock2End;
    }
    this.renderActualAdditionalBlocks();
    if (this.actualBreakInput) {
      this.actualBreakInput.value =
        context.state.actualBreakCorrectionMinutes !== null ? String(context.state.actualBreakCorrectionMinutes) : '';
    }
    if (this.actualReasonInput) {
      this.actualReasonInput.value = context.state.actualCorrectionReason;
    }

    if (this.actualDetailsEl) {
      const hasAnyActualData =
        context.state.actualBlock1Start !== '' ||
        context.state.actualBlock1End !== '' ||
        context.state.actualBlock2Start !== '' ||
        context.state.actualBlock2End !== '' ||
        context.state.actualAdditionalBlocks.length > 0 ||
        context.state.actualBreakCorrectionMinutes !== null ||
        context.state.actualCorrectionReason !== '';
      this.actualDetailsEl.open = hasAnyActualData;
    }

    this.populateEventControls(context.templates, context.areas);
    this.renderWorkingEvents();

    if (!this.dialog.open) {
      this.dialog.showModal();
    }
    this.block1StartInput.focus();
  }

  private bindEvents(): void {
    const timeInputs = [
      this.block1StartInput,
      this.block1EndInput,
      this.block2StartInput,
      this.block2EndInput,
      this.actualBlock1StartInput,
      this.actualBlock1EndInput,
      this.actualBlock2StartInput,
      this.actualBlock2EndInput,
      this.eventStartInput,
      this.eventEndInput,
    ];
    for (const input of timeInputs) {
      if (!input) {
        continue;
      }
      input.addEventListener('blur', () => {
        input.value = normalizeTimeInput(input.value);
      });
    }

    if (this.noteAppendBtn && this.noteAppendSelect) {
      this.noteAppendBtn.addEventListener('click', () => {
        const selectedCode = this.noteAppendSelect?.value ?? '';
        if (selectedCode.trim() === '') {
          return;
        }
        this.dayNoteInput.value = appendTokenToNote(this.dayNoteInput.value, selectedCode);
        this.dayNoteInput.focus();
      });
    }

    for (const pill of this.noteQuickPills) {
      pill.addEventListener('click', () => {
        const code = pill.dataset.noteQuickPill ?? '';
        if (code === '') {
          return;
        }
        this.dayNoteInput.value = appendTokenToNote(this.dayNoteInput.value, code);
        this.dayNoteInput.focus();
      });
    }

    if (this.eventTemplateSelect) {
      this.eventTemplateSelect.addEventListener('change', () => {
        this.syncTemplateSelection();
      });
    }

    if (this.additionalBlockAddBtn) {
      this.additionalBlockAddBtn.addEventListener('click', () => {
        this.syncAdditionalBlocksFromDom();
        this.workingAdditionalBlocks.push({ start: '', end: '' });
        this.renderAdditionalBlocks();
      });
    }

    if (this.actualAdditionalBlockAddBtn) {
      this.actualAdditionalBlockAddBtn.addEventListener('click', () => {
        this.syncActualAdditionalBlocksFromDom();
        this.workingActualAdditionalBlocks.push({ start: '', end: '' });
        this.renderActualAdditionalBlocks();
      });
    }

    if (this.eventAddButton) {
      this.eventAddButton.addEventListener('click', () => {
        this.handleAddEvent();
      });
    }

    this.form.addEventListener('submit', (event: SubmitEvent) => {
      event.preventDefault();
      this.handleSubmit();
    });
  }

  private populateNoteAppendOptions(
    scheduleCodeOptions: ScheduleCodeOptionDto[],
    keywordGroups: KeywordColorGroup[],
    suggestedNotes: string[]
  ): void {
    const select = this.noteAppendSelect;
    if (!select) {
      return;
    }

    const seen = new Set<string>();
    const options: HTMLOptionElement[] = [];

    const placeholder = document.createElement('option');
    placeholder.value = '';
    placeholder.textContent = '-- Code auswaehlen --';
    options.push(placeholder);

    const pushOption = (rawCode: string, displayLabel?: string): void => {
      const code = rawCode.trim();
      const key = code.toLowerCase();
      if (code === '' || seen.has(key)) {
        return;
      }
      seen.add(key);
      const option = document.createElement('option');
      option.value = code;
      option.textContent = displayLabel && displayLabel.trim() !== '' ? displayLabel.trim() : code;
      options.push(option);
    };

    for (const opt of scheduleCodeOptions) {
      pushOption(opt.code, opt.label);
    }

    for (const group of keywordGroups) {
      for (const kw of group.keywords) {
        pushOption(kw, `${kw} (${group.label})`);
      }
    }

    for (const note of suggestedNotes) {
      pushOption(note);
    }

    select.replaceChildren(...options);
  }

  private populateEventControls(templates: DayEventTemplateDto[], areas: FacilityAreaOption[]): void {
    if (this.eventTemplateSelect) {
      const options: HTMLOptionElement[] = [];
      for (const tpl of templates) {
        const option = document.createElement('option');
        option.value = tpl.id;
        option.textContent = tpl.name;
        options.push(option);
      }
      this.eventTemplateSelect.replaceChildren(...options);
    }

    if (this.eventTargetAreaSelect) {
      const options: HTMLOptionElement[] = [];
      const placeholder = document.createElement('option');
      placeholder.value = '';
      placeholder.textContent = '-- Zielgruppe waehlen --';
      options.push(placeholder);
      for (const area of areas) {
        const option = document.createElement('option');
        option.value = area.id;
        option.textContent = area.name;
        options.push(option);
      }
      this.eventTargetAreaSelect.replaceChildren(...options);
    }

    this.resetEventAddFields();
    this.syncTemplateSelection();
  }

  private resetEventAddFields(): void {
    if (this.eventStartInput) {
      this.eventStartInput.value = '';
    }
    if (this.eventEndInput) {
      this.eventEndInput.value = '';
    }
    if (this.eventTargetAreaSelect) {
      this.eventTargetAreaSelect.value = '';
    }
    if (this.eventNoteInput) {
      this.eventNoteInput.value = '';
    }
    if (this.eventPrivateNoteInput) {
      this.eventPrivateNoteInput.value = '';
    }
  }

  private getSelectedTemplate(): DayEventTemplateDto | null {
    const context = this.activeContext;
    if (!context || !this.eventTemplateSelect) {
      return null;
    }
    const selectedId = this.eventTemplateSelect.value;
    return context.templates.find((tpl) => tpl.id === selectedId) ?? null;
  }

  private syncTemplateSelection(): void {
    const tpl = this.getSelectedTemplate();
    if (!tpl) {
      return;
    }
    if (this.eventTitleInput) {
      this.eventTitleInput.value = tpl.code === 'individuelle_notiz' ? '' : tpl.name;
    }
    if (this.eventTargetAreaWrap) {
      this.eventTargetAreaWrap.hidden = !tpl.requiresTargetArea;
    }
    if (this.eventPrivateNoteWrap) {
      this.eventPrivateNoteWrap.hidden = !tpl.supportsPrivateNote;
    }
    if (this.eventCountsCheckbox) {
      this.eventCountsCheckbox.checked = tpl.countsInGroupCoverage;
      this.eventCountsCheckbox.disabled = tpl.code !== 'individuelle_notiz';
    }
  }

  private handleAddEvent(): void {
    const context = this.activeContext;
    if (!context) {
      return;
    }

    this.clearError();
    const tpl = this.getSelectedTemplate();
    const rawTitle = (this.eventTitleInput?.value ?? '').trim();
    const title = rawTitle !== '' ? rawTitle : (tpl?.name ?? '');
    if (title === '') {
      this.showError('Bitte geben Sie eine Bezeichnung fuer das Tagesereignis ein.');
      return;
    }

    const start = normalizeTimeInput(this.eventStartInput?.value ?? '');
    const end = normalizeTimeInput(this.eventEndInput?.value ?? '');
    if ((start !== '') !== (end !== '')) {
      this.showError('Fuer ein zeitliches Ereignis muessen Beginn und Ende gemeinsam angegeben werden.');
      return;
    }
    if (start !== '' && end !== '') {
      const startMinutes = parseTimeToMinutes(start);
      const endMinutes = parseTimeToMinutes(end);
      if (startMinutes === null || endMinutes === null || startMinutes >= endMinutes) {
        this.showError('Die Startzeit des Tagesereignisses muss vor der Endzeit liegen.');
        return;
      }
    }

    const targetAreaId = (this.eventTargetAreaSelect?.value ?? '').trim();
    if (tpl?.requiresTargetArea && targetAreaId === '') {
      this.showError(`Fuer "${tpl.name}" muss eine Zielgruppe ausgewaehlt werden.`);
      return;
    }

    const targetArea = targetAreaId !== '' ? (context.areas.find((a) => a.id === targetAreaId) ?? null) : null;
    const countsInGroupCoverage =
      tpl && tpl.code !== 'individuelle_notiz'
        ? tpl.countsInGroupCoverage
        : (this.eventCountsCheckbox?.checked ?? false);
    const note = (this.eventNoteInput?.value ?? '').trim();
    const privateNote = (this.eventPrivateNoteInput?.value ?? '').trim();
    const timeRangeFormatted = start !== '' && end !== '' ? `${start}-${end}` : null;
    const baseLabel = targetArea ? `Springen -> ${targetArea.name}` : title;
    const pillLabel = timeRangeFormatted ? `${baseLabel} ${timeRangeFormatted}` : baseLabel;

    this.workingEvents.push({
      id: '',
      templateId: tpl?.id ?? null,
      code: tpl?.code ?? 'custom',
      title,
      start: start !== '' ? start : null,
      end: end !== '' ? end : null,
      timeRangeFormatted,
      countsInGroupCoverage,
      targetAreaId: targetAreaId !== '' ? targetAreaId : null,
      targetAreaName: targetArea?.name ?? null,
      note: note !== '' ? note : null,
      privateNote: privateNote !== '' ? privateNote : null,
      enteredByEmployee: false,
      createdByDisplayName: null,
      pillLabel,
    });

    this.resetEventAddFields();
    this.syncTemplateSelection();
    this.renderWorkingEvents();
  }

  private renderWorkingEvents(): void {
    const container = this.eventsListEl;
    if (!container) {
      return;
    }

    if (this.workingEvents.length === 0) {
      const empty = document.createElement('p');
      empty.className = 'text-muted';
      empty.textContent = 'Keine Tagesereignisse fuer diesen Tag eingetragen.';
      container.replaceChildren(empty);
      return;
    }

    const items: HTMLDivElement[] = [];
    for (let index = 0; index < this.workingEvents.length; index += 1) {
      const ev = this.workingEvents[index];
      if (!ev) {
        continue;
      }

      const row = document.createElement('div');
      row.className = 'schedule-dialog-event-item';

      const info = document.createElement('div');
      const strong = document.createElement('strong');
      strong.textContent = ev.pillLabel;
      info.append(strong);

      const metaParts: string[] = [];
      metaParts.push(ev.countsInGroupCoverage ? 'Zaehlt in Gruppenabdeckung' : 'Nicht in Gruppenabdeckung');
      if (ev.enteredByEmployee) {
        metaParts.push('MA-Meldung');
      }
      if (ev.note) {
        metaParts.push(ev.note);
      }
      if (ev.privateNote) {
        metaParts.push(`Vertraulich: ${ev.privateNote}`);
      }

      const meta = document.createElement('div');
      meta.className = 'text-muted';
      meta.textContent = metaParts.join(' - ');
      info.append(meta);

      const removeBtn = document.createElement('button');
      removeBtn.type = 'button';
      removeBtn.className = 'btn btn-danger';
      removeBtn.textContent = 'Entfernen';
      removeBtn.addEventListener('click', () => {
        this.workingEvents.splice(index, 1);
        this.renderWorkingEvents();
      });

      row.append(info, removeBtn);
      items.push(row);
    }

    container.replaceChildren(...items);
  }

  private syncAdditionalBlocksFromDom(): void {
    const container = this.additionalBlocksListEl;
    if (!container) {
      return;
    }

    const rows = container.querySelectorAll<HTMLElement>('[data-additional-block-row]');
    const next: ShiftBlockPair[] = [];
    for (const row of rows) {
      const startInput = row.querySelector<HTMLInputElement>('[data-additional-block-start]');
      const endInput = row.querySelector<HTMLInputElement>('[data-additional-block-end]');
      next.push({
        start: normalizeTimeInput(startInput?.value ?? ''),
        end: normalizeTimeInput(endInput?.value ?? ''),
      });
    }
    this.workingAdditionalBlocks = next;
  }

  private renderAdditionalBlocks(): void {
    const container = this.additionalBlocksListEl;
    if (!container) {
      return;
    }

    if (this.workingAdditionalBlocks.length === 0) {
      container.replaceChildren();
      return;
    }

    const nodes: HTMLDivElement[] = [];
    for (let index = 0; index < this.workingAdditionalBlocks.length; index += 1) {
      const pair = this.workingAdditionalBlocks[index];
      if (!pair) {
        continue;
      }
      const blockNumber = index + 3;

      const row = document.createElement('div');
      row.className = 'schedule-dialog-block-row has-remove';
      row.dataset.additionalBlockRow = String(index);

      const startField = document.createElement('div');
      startField.className = 'form-field';
      const startLabel = document.createElement('label');
      const startId = `dialog-additional-block-${blockNumber}-start`;
      startLabel.htmlFor = startId;
      startLabel.textContent = `Block ${blockNumber} von (HH:MM)`;
      const startInput = document.createElement('input');
      startInput.id = startId;
      startInput.type = 'text';
      startInput.inputMode = 'numeric';
      startInput.maxLength = 5;
      startInput.placeholder = 'z. B. 16:15';
      startInput.dataset.additionalBlockStart = '';
      startInput.value = pair.start;
      startInput.addEventListener('blur', () => {
        startInput.value = normalizeTimeInput(startInput.value);
      });
      startField.append(startLabel, startInput);

      const endField = document.createElement('div');
      endField.className = 'form-field';
      const endLabel = document.createElement('label');
      const endId = `dialog-additional-block-${blockNumber}-end`;
      endLabel.htmlFor = endId;
      endLabel.textContent = `Block ${blockNumber} bis (HH:MM)`;
      const endInput = document.createElement('input');
      endInput.id = endId;
      endInput.type = 'text';
      endInput.inputMode = 'numeric';
      endInput.maxLength = 5;
      endInput.placeholder = 'z. B. 17:30';
      endInput.dataset.additionalBlockEnd = '';
      endInput.value = pair.end;
      endInput.addEventListener('blur', () => {
        endInput.value = normalizeTimeInput(endInput.value);
      });
      endField.append(endLabel, endInput);

      const removeBtn = document.createElement('button');
      removeBtn.type = 'button';
      removeBtn.className = 'btn btn-danger';
      removeBtn.textContent = 'Entfernen';
      removeBtn.addEventListener('click', () => {
        this.syncAdditionalBlocksFromDom();
        this.workingAdditionalBlocks.splice(index, 1);
        this.renderAdditionalBlocks();
      });

      row.append(startField, endField, removeBtn);
      nodes.push(row);
    }

    container.replaceChildren(...nodes);
  }

  private syncActualAdditionalBlocksFromDom(): void {
    const container = this.actualAdditionalBlocksListEl;
    if (!container) {
      return;
    }

    const rows = container.querySelectorAll<HTMLElement>('[data-actual-additional-block-row]');
    const next: ShiftBlockPair[] = [];
    for (const row of rows) {
      const startInput = row.querySelector<HTMLInputElement>('[data-actual-additional-block-start]');
      const endInput = row.querySelector<HTMLInputElement>('[data-actual-additional-block-end]');
      next.push({
        start: normalizeTimeInput(startInput?.value ?? ''),
        end: normalizeTimeInput(endInput?.value ?? ''),
      });
    }
    this.workingActualAdditionalBlocks = next;
  }

  private renderActualAdditionalBlocks(): void {
    const container = this.actualAdditionalBlocksListEl;
    if (!container) {
      return;
    }

    if (this.workingActualAdditionalBlocks.length === 0) {
      container.replaceChildren();
      return;
    }

    const nodes: HTMLDivElement[] = [];
    for (let index = 0; index < this.workingActualAdditionalBlocks.length; index += 1) {
      const pair = this.workingActualAdditionalBlocks[index];
      if (!pair) {
        continue;
      }
      const blockNumber = index + 3;

      const row = document.createElement('div');
      row.className = 'schedule-dialog-block-row has-remove';
      row.dataset.actualAdditionalBlockRow = String(index);

      const startField = document.createElement('div');
      startField.className = 'form-field';
      const startLabel = document.createElement('label');
      const startId = `dialog-actual-additional-block-${blockNumber}-start`;
      startLabel.htmlFor = startId;
      startLabel.textContent = `Ist-Block ${blockNumber} von (HH:MM)`;
      const startInput = document.createElement('input');
      startInput.id = startId;
      startInput.type = 'text';
      startInput.inputMode = 'numeric';
      startInput.maxLength = 5;
      startInput.placeholder = 'z. B. 16:15';
      startInput.dataset.actualAdditionalBlockStart = '';
      startInput.value = pair.start;
      startInput.addEventListener('blur', () => {
        startInput.value = normalizeTimeInput(startInput.value);
      });
      startField.append(startLabel, startInput);

      const endField = document.createElement('div');
      endField.className = 'form-field';
      const endLabel = document.createElement('label');
      const endId = `dialog-actual-additional-block-${blockNumber}-end`;
      endLabel.htmlFor = endId;
      endLabel.textContent = `Ist-Block ${blockNumber} bis (HH:MM)`;
      const endInput = document.createElement('input');
      endInput.id = endId;
      endInput.type = 'text';
      endInput.inputMode = 'numeric';
      endInput.maxLength = 5;
      endInput.placeholder = 'z. B. 17:30';
      endInput.dataset.actualAdditionalBlockEnd = '';
      endInput.value = pair.end;
      endInput.addEventListener('blur', () => {
        endInput.value = normalizeTimeInput(endInput.value);
      });
      endField.append(endLabel, endInput);

      const removeBtn = document.createElement('button');
      removeBtn.type = 'button';
      removeBtn.className = 'btn btn-danger';
      removeBtn.textContent = 'Entfernen';
      removeBtn.addEventListener('click', () => {
        this.syncActualAdditionalBlocksFromDom();
        this.workingActualAdditionalBlocks.splice(index, 1);
        this.renderActualAdditionalBlocks();
      });

      row.append(startField, endField, removeBtn);
      nodes.push(row);
    }

    container.replaceChildren(...nodes);
  }

  private handleSubmit(): void {
    const context = this.activeContext;
    if (!context) {
      this.dialog.close();
      return;
    }

    const block1Start = normalizeTimeInput(this.block1StartInput.value);
    const block1End = normalizeTimeInput(this.block1EndInput.value);
    const block2Start = normalizeTimeInput(this.block2StartInput.value);
    const block2End = normalizeTimeInput(this.block2EndInput.value);

    this.syncAdditionalBlocksFromDom();
    const additionalBlocks: ShiftBlockPair[] = [];
    for (let index = 0; index < this.workingAdditionalBlocks.length; index += 1) {
      const pair = this.workingAdditionalBlocks[index];
      if (!pair || (pair.start === '' && pair.end === '')) {
        continue;
      }
      if ((pair.start !== '') !== (pair.end !== '')) {
        this.showError(`Fuer Dienstblock ${index + 3} muessen Beginn und Ende gemeinsam angegeben werden.`);
        return;
      }
      additionalBlocks.push({ start: pair.start, end: pair.end });
    }

    const dayNote = this.dayNoteInput.value.trim();
    const timesheetRemarkOverride = (this.timesheetRemarkOverrideInput?.value ?? '').trim();

    const manualBreakRaw = this.manualBreakInput.value.trim();
    const manualBreak = manualBreakRaw === '' ? 0 : Number.parseInt(manualBreakRaw, 10);
    if (!Number.isInteger(manualBreak) || manualBreak < -480 || manualBreak > 480) {
      this.showError('Die manuelle Pausenkorrektur muss zwischen -480 und 480 Minuten liegen.');
      return;
    }

    const weeklyHoursRaw = this.weeklyHoursInput.value.trim().replace(',', '.');
    let weeklyHoursOverride: number | null = null;
    if (weeklyHoursRaw !== '') {
      const parsed = Number.parseFloat(weeklyHoursRaw);
      if (!Number.isFinite(parsed) || parsed < 0 || parsed > 60) {
        this.showError('Die Wochenstunden-Ueberschreibung muss zwischen 0 und 60 liegen.');
        return;
      }
      weeklyHoursOverride = parsed;
    }

    const workDaysRaw = this.weeklyWorkDaysInput.value.trim();
    let weeklyWorkDaysOverride: number | null = null;
    if (workDaysRaw !== '') {
      const parsed = Number.parseInt(workDaysRaw, 10);
      if (!Number.isInteger(parsed) || parsed < 1 || parsed > 5) {
        this.showError('Wochenarbeitstage muessen zwischen 1 und 5 liegen.');
        return;
      }
      weeklyWorkDaysOverride = parsed;
    }

    let overtimeDecimal = context.state.manualOvertimeCorrectionDecimal;
    let overtimeMinutes = context.state.manualOvertimeCorrectionMinutes;

    if (context.canEditOvertime && this.overtimeDecimalInput && this.overtimeTimeInput) {
      const decRaw = this.overtimeDecimalInput.value.trim().replace(',', '.');
      const parsedDec = decRaw === '' ? 0 : Number.parseFloat(decRaw);
      if (!Number.isFinite(parsedDec) || parsedDec < -100 || parsedDec > 100) {
        this.showError('Mehrzeit-Korrektur (Dezimal) muss zwischen -100 und 100 liegen.');
        return;
      }
      overtimeDecimal = parsedDec;

      const parsedTime = parseSignedMinutes(this.overtimeTimeInput.value);
      if (parsedTime === null) {
        this.showError('Mehrzeit-Korrektur (HH:MM) muss im Format HH:MM, +HH:MM oder -HH:MM vorliegen.');
        return;
      }
      overtimeMinutes = parsedTime;
    }

    const actualBlock1Start = normalizeTimeInput(this.actualBlock1StartInput?.value ?? '');
    const actualBlock1End = normalizeTimeInput(this.actualBlock1EndInput?.value ?? '');
    const actualBlock2Start = normalizeTimeInput(this.actualBlock2StartInput?.value ?? '');
    const actualBlock2End = normalizeTimeInput(this.actualBlock2EndInput?.value ?? '');

    this.syncActualAdditionalBlocksFromDom();
    const actualAdditionalBlocks: ShiftBlockPair[] = [];
    for (let index = 0; index < this.workingActualAdditionalBlocks.length; index += 1) {
      const pair = this.workingActualAdditionalBlocks[index];
      if (!pair || (pair.start === '' && pair.end === '')) {
        continue;
      }
      if ((pair.start !== '') !== (pair.end !== '')) {
        this.expandActualDetailsOnError();
        this.showError(`Fuer Ist-Block ${index + 3} muessen Beginn und Ende gemeinsam angegeben werden.`);
        return;
      }
      actualAdditionalBlocks.push({ start: pair.start, end: pair.end });
    }

    if ((actualBlock1Start !== '') !== (actualBlock1End !== '')) {
      this.expandActualDetailsOnError();
      this.showError('Fuer Ist-Block 1 muessen Beginn und Ende gemeinsam angegeben werden.');
      return;
    }
    if ((actualBlock2Start !== '') !== (actualBlock2End !== '')) {
      this.expandActualDetailsOnError();
      this.showError('Fuer Ist-Block 2 muessen Beginn und Ende gemeinsam angegeben werden.');
      return;
    }
    if ((actualBlock2Start !== '' || actualAdditionalBlocks.length > 0) && actualBlock1Start === '') {
      this.expandActualDetailsOnError();
      this.showError('Fuer weitere Ist-Bloecke muss zuerst Ist-Block 1 angegeben werden.');
      return;
    }

    // Validate chronological non-overlap across all actual correction blocks
    const actualSequence: Array<{ number: number; start: number; end: number; label: string }> = [];
    const rawActualBlocks: Array<{ number: number; start: string; end: string }> = [];
    if (actualBlock1Start !== '' && actualBlock1End !== '') {
      rawActualBlocks.push({ number: 1, start: actualBlock1Start, end: actualBlock1End });
    }
    if (actualBlock2Start !== '' && actualBlock2End !== '') {
      rawActualBlocks.push({ number: 2, start: actualBlock2Start, end: actualBlock2End });
    }
    for (let idx = 0; idx < actualAdditionalBlocks.length; idx += 1) {
      const extra = actualAdditionalBlocks[idx];
      if (extra) {
        rawActualBlocks.push({ number: idx + 3, start: extra.start, end: extra.end });
      }
    }

    for (const block of rawActualBlocks) {
      const startMin = parseTimeToMinutes(block.start);
      const endMin = parseTimeToMinutes(block.end);
      if (startMin === null || endMin === null || endMin <= startMin) {
        this.expandActualDetailsOnError();
        this.showError(`Ist-Block ${block.number}: Die Endzeit muss nach der Startzeit liegen.`);
        return;
      }
      const prev = actualSequence[actualSequence.length - 1];
      if (prev && startMin < prev.end) {
        this.expandActualDetailsOnError();
        this.showError(
          `Ist-Block ${block.number} (${block.start}-${block.end}) beginnt vor Ende von Ist-Block ${prev.number} (${prev.label}).`
        );
        return;
      }
      actualSequence.push({ number: block.number, start: startMin, end: endMin, label: `${block.start}-${block.end}` });
    }

    let actualBreakCorrectionMinutes: number | null = null;
    const actualBreakRaw = (this.actualBreakInput?.value ?? '').trim();
    if (actualBreakRaw !== '') {
      const parsedActualBreak = Number.parseInt(actualBreakRaw, 10);
      if (!Number.isInteger(parsedActualBreak) || parsedActualBreak < -480 || parsedActualBreak > 480) {
        this.expandActualDetailsOnError();
        this.showError('Die Ist-Pausenkorrektur muss zwischen -480 und 480 Minuten liegen.');
        return;
      }
      actualBreakCorrectionMinutes = parsedActualBreak;
    }

    const actualCorrectionReason = (this.actualReasonInput?.value ?? '').trim();
    const isFlextimeDay = this.isFlextimeDayCheckbox?.checked ?? context.state.isFlextimeDay;
    const flextimeLabel = isFlextimeDay ? (this.flextimeLabelInput?.value ?? '').trim() : '';
    if (flextimeLabel.includes('|')) {
      this.showError('Die Gleitzeit-Bezeichnung darf das Zeichen "|" nicht enthalten.');
      return;
    }

    this.clearError();
    this.dialog.close();

    context.onApply(
      {
        block1Start,
        block1End,
        block2Start,
        block2End,
        additionalBlocks,
        dayNote,
        timesheetRemarkOverride,
        manualBreakCorrectionMinutes: manualBreak,
        manualOvertimeCorrectionDecimal: overtimeDecimal,
        manualOvertimeCorrectionMinutes: overtimeMinutes,
        weeklyHoursOverride,
        actualBlock1Start,
        actualBlock1End,
        actualBlock2Start: actualBlock1Start !== '' ? actualBlock2Start : '',
        actualBlock2End: actualBlock1Start !== '' ? actualBlock2End : '',
        actualAdditionalBlocks: actualBlock1Start !== '' ? actualAdditionalBlocks : [],
        actualBreakCorrectionMinutes: actualBlock1Start !== '' ? actualBreakCorrectionMinutes : null,
        actualCorrectionReason: actualBlock1Start !== '' ? actualCorrectionReason : '',
        dayEvents: this.workingEvents.map((ev) => ({ ...ev })),
        isFlextimeDay,
        flextimeLabel,
      },
      weeklyWorkDaysOverride
    );
  }

  private expandActualDetailsOnError(): void {
    if (this.actualDetailsEl) {
      this.actualDetailsEl.open = true;
    }
  }

  private showError(message: string): void {
    this.errorBox.textContent = message;
    this.errorBox.hidden = false;
    this.errorBox.scrollIntoView({ block: 'nearest' });
  }

  private clearError(): void {
    this.errorBox.textContent = '';
    this.errorBox.hidden = true;
  }
}
