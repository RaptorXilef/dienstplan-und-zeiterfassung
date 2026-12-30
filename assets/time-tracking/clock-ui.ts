export function padTwo(value: number): string {
  return String(Math.max(0, Math.floor(value))).padStart(2, '0');
}

export function formatClockTime(date: Date): string {
  return `${padTwo(date.getHours())}:${padTwo(date.getMinutes())}:${padTwo(date.getSeconds())}`;
}

export function formatDurationSeconds(totalSeconds: number): string {
  const safe = Math.max(0, Math.floor(totalSeconds));
  const hours = Math.floor(safe / 3600);
  const minutes = Math.floor((safe % 3600) / 60);
  const seconds = safe % 60;

  return `${padTwo(hours)}:${padTwo(minutes)}:${padTwo(seconds)}`;
}

export function formatMinutesHHMM(totalMinutes: number): string {
  const safe = Math.max(0, Math.floor(totalMinutes));
  const hours = Math.floor(safe / 60);
  const minutes = safe % 60;

  return `${padTwo(hours)}:${padTwo(minutes)}`;
}

export function formatSignedMinutesHHMM(deltaMinutes: number): string {
  if (deltaMinutes === 0) {
    return '+00:00';
  }
  const sign = deltaMinutes > 0 ? '+' : '-';
  const abs = Math.abs(Math.trunc(deltaMinutes));
  const hours = Math.floor(abs / 60);
  const minutes = abs % 60;

  return `${sign}${padTwo(hours)}:${padTwo(minutes)}`;
}

export function calculateRequiredStatutoryBreakMinutes(grossMinutes: number, isMinor: boolean): number {
  if (grossMinutes <= 0) {
    return 0;
  }

  if (isMinor) {
    if (grossMinutes <= 270) {
      return 0;
    }
    return grossMinutes <= 360 ? 30 : 60;
  }

  if (grossMinutes <= 360) {
    return 0;
  }
  return grossMinutes <= 540 ? 30 : 45;
}

export type LiveWorkStatus = 'working' | 'on_break';

export interface LiveSummaryProjectionInput {
  status: LiveWorkStatus;
  elapsedSecondsSinceLoad: number;
  baseGrossMinutes: number;
  baseStampedBreakMinutes: number;
  grossSubminuteSeconds: number;
  breakSubminuteSeconds: number;
  plannedTargetNetMinutes: number;
  isMinor: boolean;
  breakGraceMinutes: number;
  spontaneousNoBreak: boolean;
}

export interface LiveSummaryProjection {
  currentGrossMinutes: number;
  currentStampedBreak: number;
  requiredStatutoryBreak: number;
  appliedGrace: number;
  effectiveBreak: number;
  creditedNet: number;
  overtimeDelta: number;
  overtimeState: 'positive' | 'negative' | 'neutral';
  showDeficitHint: boolean;
}

export function computeLiveSummaryProjection(input: LiveSummaryProjectionInput): LiveSummaryProjection {
  const safeDeltaSeconds = Math.max(0, Math.floor(input.elapsedSecondsSinceLoad));
  const breakGrace = Math.max(0, input.breakGraceMinutes);

  const addedGrossMinutes = Math.floor((input.grossSubminuteSeconds + safeDeltaSeconds) / 60);
  const addedBreakMinutes =
    input.status === 'on_break' ? Math.floor((input.breakSubminuteSeconds + safeDeltaSeconds) / 60) : 0;

  const currentGrossMinutes = input.baseGrossMinutes + addedGrossMinutes;
  const currentStampedBreak = input.baseStampedBreakMinutes + addedBreakMinutes;

  const requiredStatutoryBreak = calculateRequiredStatutoryBreakMinutes(currentGrossMinutes, input.isMinor);
  let appliedGrace = 0;
  let billedBreak = currentStampedBreak;

  if (!(input.spontaneousNoBreak && currentStampedBreak === 0 && requiredStatutoryBreak > 0)) {
    if (requiredStatutoryBreak > 0 && currentStampedBreak > requiredStatutoryBreak && breakGrace > 0) {
      appliedGrace = Math.min(currentStampedBreak - requiredStatutoryBreak, breakGrace);
      billedBreak = currentStampedBreak - appliedGrace;
    }
  }

  const effectiveBreak = billedBreak;
  const creditedNet = Math.max(0, currentGrossMinutes - effectiveBreak);
  const overtimeDelta = creditedNet - input.plannedTargetNetMinutes;
  const overtimeState: 'positive' | 'negative' | 'neutral' =
    overtimeDelta > 0 ? 'positive' : overtimeDelta < 0 ? 'negative' : 'neutral';

  return {
    currentGrossMinutes,
    currentStampedBreak,
    requiredStatutoryBreak,
    appliedGrace,
    effectiveBreak,
    creditedNet,
    overtimeDelta,
    overtimeState,
    showDeficitHint: overtimeDelta < 0,
  };
}

export interface LiveWeeklyProgressProjection {
  workedMinutes: number;
  balanceMinutes: number;
  balanceState: 'positive' | 'negative' | 'neutral';
}

export function computeLiveWeeklyProgress(
  otherDaysCreditedNetMinutes: number,
  currentDayCreditedNetMinutes: number,
  weeklyTargetMinutes: number
): LiveWeeklyProgressProjection {
  const safeOther = Math.max(0, Math.trunc(otherDaysCreditedNetMinutes));
  const safeCurrent = Math.max(0, Math.trunc(currentDayCreditedNetMinutes));
  const safeTarget = Math.max(0, Math.trunc(weeklyTargetMinutes));
  const workedMinutes = safeOther + safeCurrent;
  const balanceMinutes = workedMinutes - safeTarget;
  const balanceState: 'positive' | 'negative' | 'neutral' =
    balanceMinutes > 0 ? 'positive' : balanceMinutes < 0 ? 'negative' : 'neutral';

  return {
    workedMinutes,
    balanceMinutes,
    balanceState,
  };
}

export function resolveLiveOvertimeNote(
  overtimeState: 'positive' | 'negative' | 'neutral',
  targetSource: string
): string {
  if (overtimeState === 'positive') {
    return '+Mehrzeit bei Feierabend jetzt';
  }
  if (overtimeState === 'negative') {
    return 'Noch offen bis Tagessoll';
  }
  if (targetSource === 'extra_day_overtime') {
    return 'Zusatztag: volle Mehrzeit';
  }
  if (targetSource === 'free_day') {
    return 'Freier Tag: volle Mehrzeit';
  }

  return 'Tagessoll exakt erreicht';
}

function updateLiveSummaryCounters(clockRoot: HTMLElement, elapsedSecondsSinceLoad: number): void {
  const grid = clockRoot.querySelector<HTMLElement>('[data-live-summary-grid]');
  if (grid?.dataset.liveProjection !== '1') {
    return;
  }

  const status = grid.dataset.liveStatus ?? '';
  if (status !== 'working' && status !== 'on_break') {
    return;
  }

  const projection = computeLiveSummaryProjection({
    status,
    elapsedSecondsSinceLoad,
    baseGrossMinutes: Number.parseInt(grid.dataset.liveBaseGrossMinutes ?? '0', 10) || 0,
    baseStampedBreakMinutes: Number.parseInt(grid.dataset.liveBaseStampedBreakMinutes ?? '0', 10) || 0,
    grossSubminuteSeconds: Number.parseInt(grid.dataset.liveGrossSubminuteSeconds ?? '0', 10) || 0,
    breakSubminuteSeconds: Number.parseInt(grid.dataset.liveBreakSubminuteSeconds ?? '0', 10) || 0,
    plannedTargetNetMinutes: Number.parseInt(grid.dataset.livePlannedNetMinutes ?? '0', 10) || 0,
    isMinor: grid.dataset.liveIsMinor === '1',
    breakGraceMinutes: Math.max(0, Number.parseInt(grid.dataset.liveBreakGraceMinutes ?? '0', 10) || 0),
    spontaneousNoBreak: grid.dataset.liveSpontaneousNoBreak === '1',
  });

  const { currentGrossMinutes, currentStampedBreak, appliedGrace, effectiveBreak, creditedNet, overtimeDelta } =
    projection;

  const grossEl = grid.querySelector<HTMLElement>('[data-live-gross]');
  const stampedBreakEl = grid.querySelector<HTMLElement>('[data-live-stamped-break]');
  const effectiveBreakEl = grid.querySelector<HTMLElement>('[data-live-effective-break]');
  const badgesEl = grid.querySelector<HTMLElement>('[data-live-break-badges]');
  const netEl = grid.querySelector<HTMLElement>('[data-live-net]');
  const overtimeCard = grid.querySelector<HTMLElement>('[data-live-overtime-card]');
  const overtimeEl = grid.querySelector<HTMLElement>('[data-live-overtime]');
  const overtimeNoteEl = grid.querySelector<HTMLElement>('[data-live-overtime-note]');

  if (grossEl) {
    grossEl.textContent = `${formatMinutesHHMM(currentGrossMinutes)} h`;
  }
  if (stampedBreakEl) {
    stampedBreakEl.textContent = `${currentStampedBreak} min`;
  }
  if (effectiveBreakEl) {
    effectiveBreakEl.textContent = `${effectiveBreak} min`;
  }
  if (badgesEl) {
    badgesEl.replaceChildren();
    if (appliedGrace > 0) {
      const graceBadge = document.createElement('span');
      graceBadge.className = 'badge badge-success-soft';
      graceBadge.textContent = `-${appliedGrace} min Karenz`;
      badgesEl.append(graceBadge);
    }
  }
  if (netEl) {
    netEl.textContent = `${formatMinutesHHMM(creditedNet)} h`;
  }
  if (overtimeEl) {
    overtimeEl.textContent = `${formatSignedMinutesHHMM(overtimeDelta)} h`;
  }
  if (overtimeCard) {
    overtimeCard.classList.remove('tt-kpi-positive', 'tt-kpi-negative', 'tt-kpi-neutral');
    if (projection.overtimeState === 'positive') {
      overtimeCard.classList.add('tt-kpi-positive');
    } else if (projection.overtimeState === 'negative') {
      overtimeCard.classList.add('tt-kpi-negative');
    } else {
      overtimeCard.classList.add('tt-kpi-neutral');
    }
  }
  if (overtimeNoteEl) {
    overtimeNoteEl.textContent = resolveLiveOvertimeNote(projection.overtimeState, grid.dataset.liveTargetSource ?? '');
  }

  const weeklyStrip = clockRoot.querySelector<HTMLElement>('[data-weekly-progress-strip]');
  if (weeklyStrip) {
    const otherNetMinutes = Number.parseInt(weeklyStrip.dataset.weeklyOtherNetMinutes ?? '0', 10) || 0;
    const weeklyTargetMinutes = Number.parseInt(weeklyStrip.dataset.weeklyTargetMinutes ?? '0', 10) || 0;
    const weekly = computeLiveWeeklyProgress(otherNetMinutes, creditedNet, weeklyTargetMinutes);

    const weeklyWorkedEl = weeklyStrip.querySelector<HTMLElement>('[data-weekly-worked]');
    const weeklyBalanceEl = weeklyStrip.querySelector<HTMLElement>('[data-weekly-balance]');
    const weeklyBalanceCard = weeklyStrip.querySelector<HTMLElement>('[data-weekly-balance-card]');

    if (weeklyWorkedEl) {
      weeklyWorkedEl.textContent = formatMinutesHHMM(weekly.workedMinutes);
    }
    if (weeklyBalanceEl) {
      weeklyBalanceEl.textContent = `${formatSignedMinutesHHMM(weekly.balanceMinutes)} h`;
    }
    if (weeklyBalanceCard) {
      weeklyBalanceCard.classList.remove('tt-kpi-positive', 'tt-kpi-negative', 'tt-kpi-neutral');
      weeklyBalanceCard.classList.add(`tt-kpi-${weekly.balanceState}`);
    }
  }

  const deficitHint = clockRoot.querySelector<HTMLElement>('[data-early-arrival-deficit-hint]');
  if (deficitHint) {
    deficitHint.hidden = !projection.showDeficitHint;
  }
}

function initLiveClock(clockRoot: HTMLElement): void {
  const displayEl = clockRoot.querySelector<HTMLElement>('[data-live-clock]');
  const elapsedEl = clockRoot.querySelector<HTMLElement>('[data-elapsed-timer]');
  const serverNowRaw = clockRoot.dataset.serverNow;
  const activeSinceRaw = clockRoot.dataset.activeSince;

  const serverNowMs = serverNowRaw ? Date.parse(serverNowRaw) : Number.NaN;
  const loadedClientMs = Date.now();
  const offsetMs = Number.isNaN(serverNowMs) ? 0 : serverNowMs - loadedClientMs;
  const activeSinceMs = activeSinceRaw ? Date.parse(activeSinceRaw) : Number.NaN;

  const render = (): void => {
    const clientNowMs = Date.now();
    const nowMs = clientNowMs + offsetMs;
    if (displayEl) {
      displayEl.textContent = formatClockTime(new Date(nowMs));
    }
    if (elapsedEl && !Number.isNaN(activeSinceMs)) {
      const elapsedSeconds = (nowMs - activeSinceMs) / 1000;
      elapsedEl.textContent = formatDurationSeconds(elapsedSeconds);
    }

    const elapsedSecondsSinceLoad = (clientNowMs - loadedClientMs) / 1000;
    if (elapsedSecondsSinceLoad >= 1) {
      updateLiveSummaryCounters(clockRoot, elapsedSecondsSinceLoad);
    }
  };

  render();
  window.setInterval(render, 1000);
}

function initDisputeDialog(): void {
  const dialog = document.getElementById('employee-dispute-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const form = dialog.querySelector<HTMLFormElement>('[data-dispute-form]');
  const tokenInput = dialog.querySelector<HTMLInputElement>('[data-dispute-token-input]');
  const dateLabel = dialog.querySelector<HTMLElement>('[data-dispute-date-label]');
  const noteInput = dialog.querySelector<HTMLTextAreaElement>('textarea[name="note"]');

  const triggers = document.querySelectorAll<HTMLElement>('[data-dispute-trigger]');
  for (const trigger of triggers) {
    trigger.addEventListener('click', () => {
      if (form && trigger.dataset.disputeAction) {
        form.action = trigger.dataset.disputeAction;
      }
      if (tokenInput) {
        tokenInput.value = trigger.dataset.disputeToken ?? '';
      }
      if (dateLabel) {
        dateLabel.textContent = trigger.dataset.disputeDate ?? '-';
      }
      if (noteInput) {
        noteInput.value = '';
      }
      if (!dialog.open) {
        dialog.showModal();
      }
    });
  }
}

export interface RetroAdditionalBlockInput {
  start: string;
  end: string;
  location: string;
  endsNextDay: boolean;
}

export function parseAdditionalBlocksJson(raw: string | undefined): RetroAdditionalBlockInput[] {
  if (!raw || raw.trim() === '') {
    return [];
  }
  try {
    const parsed: unknown = JSON.parse(raw);
    if (!Array.isArray(parsed)) {
      return [];
    }
    const items: RetroAdditionalBlockInput[] = [];
    for (const entry of parsed) {
      if (typeof entry !== 'object' || entry === null) {
        continue;
      }
      const record = entry as Record<string, unknown>;
      items.push({
        start: typeof record.start === 'string' ? record.start : '',
        end: typeof record.end === 'string' ? record.end : '',
        location: typeof record.location === 'string' ? record.location : 'on_site',
        endsNextDay: Boolean(record.endsNextDay),
      });
    }
    return items;
  } catch {
    return [];
  }
}

function buildRetroAdditionalBlockRow(
  blockNumber: number,
  rowIndex: number,
  initial: RetroAdditionalBlockInput,
  onRemove: (rowEl: HTMLElement) => void
): HTMLElement {
  const row = document.createElement('div');
  row.className = 'form-row';
  row.dataset.retroAdditionalRow = '1';

  const startField = document.createElement('div');
  startField.className = 'form-field';
  const startLabel = document.createElement('label');
  startLabel.textContent = `Block ${blockNumber} Beginn (HH:MM)`;
  const startInput = document.createElement('input');
  startInput.type = 'text';
  startInput.name = 'additional_blocks_start[]';
  startInput.inputMode = 'numeric';
  startInput.maxLength = 5;
  startInput.placeholder = 'HH:MM';
  startInput.value = initial.start;
  startField.append(startLabel, startInput);

  const endField = document.createElement('div');
  endField.className = 'form-field';
  const endLabel = document.createElement('label');
  endLabel.textContent = `Block ${blockNumber} Ende (HH:MM)`;
  const endInput = document.createElement('input');
  endInput.type = 'text';
  endInput.name = 'additional_blocks_end[]';
  endInput.inputMode = 'numeric';
  endInput.maxLength = 5;
  endInput.placeholder = 'HH:MM';
  endInput.value = initial.end;
  endField.append(endLabel, endInput);

  const locField = document.createElement('div');
  locField.className = 'form-field';
  const locLabel = document.createElement('label');
  locLabel.textContent = `Block ${blockNumber} Arbeitsort`;
  const locSelect = document.createElement('select');
  locSelect.name = 'additional_blocks_location[]';
  const optOnSite = document.createElement('option');
  optOnSite.value = 'on_site';
  optOnSite.textContent = 'Vor Ort';
  const optRemote = document.createElement('option');
  optRemote.value = 'remote';
  optRemote.textContent = 'Homeoffice / Telearbeit';
  locSelect.append(optOnSite, optRemote);
  locSelect.value = initial.location === 'remote' ? 'remote' : 'on_site';
  locField.append(locLabel, locSelect);

  const nextDayField = document.createElement('div');
  nextDayField.className = 'form-field';
  const nextDayLabel = document.createElement('label');
  nextDayLabel.className = 'checkbox-label';
  const nextDayCheckbox = document.createElement('input');
  nextDayCheckbox.type = 'checkbox';
  nextDayCheckbox.name = `additional_blocks_ends_next_day[${rowIndex}]`;
  nextDayCheckbox.value = '1';
  nextDayCheckbox.checked = initial.endsNextDay;
  nextDayCheckbox.dataset.retroAdditionalNextDay = '1';
  const nextDayText = document.createElement('span');
  nextDayText.textContent = 'Ende am Folgetag';
  nextDayLabel.append(nextDayCheckbox, nextDayText);
  nextDayField.append(nextDayLabel);

  const removeWrap = document.createElement('div');
  removeWrap.className = 'form-field';
  const removeBtn = document.createElement('button');
  removeBtn.type = 'button';
  removeBtn.className = 'btn btn-secondary touch-action';
  removeBtn.textContent = 'Entfernen';
  removeBtn.addEventListener('click', () => {
    onRemove(row);
  });
  removeWrap.append(removeBtn);

  row.append(startField, endField, locField, nextDayField, removeWrap);
  return row;
}

function initRetroactiveEditDialog(): void {
  const dialog = document.getElementById('retroactive-edit-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const titleEl = dialog.querySelector<HTMLElement>('[data-retro-dialog-title]');
  const staffField = dialog.querySelector<HTMLSelectElement>('[data-retro-field="staffId"]');
  const dateField = dialog.querySelector<HTMLInputElement>('[data-retro-field="workDate"]');
  const b1StartField = dialog.querySelector<HTMLInputElement>('[data-retro-field="b1Start"]');
  const b1EndField = dialog.querySelector<HTMLInputElement>('[data-retro-field="b1End"]');
  const b1LocationField = dialog.querySelector<HTMLSelectElement>('[data-retro-field="b1Location"]');
  const b1EndsNextDayField = dialog.querySelector<HTMLInputElement>('[data-retro-field="b1EndsNextDay"]');
  const b2StartField = dialog.querySelector<HTMLInputElement>('[data-retro-field="b2Start"]');
  const b2EndField = dialog.querySelector<HTMLInputElement>('[data-retro-field="b2End"]');
  const b2LocationField = dialog.querySelector<HTMLSelectElement>('[data-retro-field="b2Location"]');
  const b2EndsNextDayField = dialog.querySelector<HTMLInputElement>('[data-retro-field="b2EndsNextDay"]');
  const breakField = dialog.querySelector<HTMLInputElement>('[data-retro-field="breakMinutes"]');
  const reasonField = dialog.querySelector<HTMLTextAreaElement>('[data-retro-field="reason"]');
  const additionalContainer = dialog.querySelector<HTMLElement>('[data-retro-additional-blocks]');
  const addBlockBtn = dialog.querySelector<HTMLButtonElement>('[data-retro-add-block]');

  const renumberAdditionalRows = (): void => {
    if (!additionalContainer) {
      return;
    }
    const rows = additionalContainer.querySelectorAll<HTMLElement>('[data-retro-additional-row]');
    rows.forEach((row, idx) => {
      const num = idx + 3;
      const labels = row.querySelectorAll<HTMLLabelElement>('label');
      if (labels[0]) {
        labels[0].textContent = `Block ${num} Beginn (HH:MM)`;
      }
      if (labels[1]) {
        labels[1].textContent = `Block ${num} Ende (HH:MM)`;
      }
      if (labels[2]) {
        labels[2].textContent = `Block ${num} Arbeitsort`;
      }
      const nextDayInput = row.querySelector<HTMLInputElement>('[data-retro-additional-next-day]');
      if (nextDayInput) {
        nextDayInput.name = `additional_blocks_ends_next_day[${idx}]`;
      }
    });
  };

  const appendAdditionalRow = (initial: RetroAdditionalBlockInput): void => {
    if (!additionalContainer) {
      return;
    }
    const rowIndex = additionalContainer.querySelectorAll('[data-retro-additional-row]').length;
    const nextNum = rowIndex + 3;
    const row = buildRetroAdditionalBlockRow(nextNum, rowIndex, initial, (rowEl) => {
      rowEl.remove();
      renumberAdditionalRows();
    });
    additionalContainer.append(row);
  };

  if (addBlockBtn) {
    addBlockBtn.addEventListener('click', () => {
      appendAdditionalRow({ start: '', end: '', location: 'on_site', endsNextDay: false });
    });
  }

  const triggers = document.querySelectorAll<HTMLElement>('[data-retro-edit-trigger]');
  for (const trigger of triggers) {
    trigger.addEventListener('click', () => {
      const mode = trigger.dataset.editMode ?? 'edit';
      if (titleEl) {
        titleEl.textContent =
          mode === 'create' ? 'Fehlenden Arbeitstag nachtragen' : 'Stempelzeit nachtraeglich korrigieren';
      }
      if (staffField) {
        staffField.value = trigger.dataset.editStaffId ?? '';
      }
      if (dateField) {
        dateField.value = trigger.dataset.editWorkDate ?? '';
      }
      if (b1StartField) {
        b1StartField.value = trigger.dataset.editB1Start ?? '';
      }
      if (b1EndField) {
        b1EndField.value = trigger.dataset.editB1End ?? '';
      }
      if (b1LocationField) {
        b1LocationField.value = trigger.dataset.editB1Location ?? 'on_site';
      }
      if (b1EndsNextDayField) {
        b1EndsNextDayField.checked = trigger.dataset.editB1EndsNextDay === '1';
      }
      if (b2StartField) {
        b2StartField.value = trigger.dataset.editB2Start ?? '';
      }
      if (b2EndField) {
        b2EndField.value = trigger.dataset.editB2End ?? '';
      }
      if (b2LocationField) {
        b2LocationField.value = trigger.dataset.editB2Location ?? 'on_site';
      }
      if (b2EndsNextDayField) {
        b2EndsNextDayField.checked = trigger.dataset.editB2EndsNextDay === '1';
      }
      if (additionalContainer) {
        additionalContainer.replaceChildren();
        for (const extra of parseAdditionalBlocksJson(trigger.dataset.editAdditionalBlocks)) {
          appendAdditionalRow(extra);
        }
      }
      if (breakField) {
        breakField.value = trigger.dataset.editBreak ?? '0';
      }
      if (reasonField) {
        reasonField.value = '';
      }
      if (!dialog.open) {
        dialog.showModal();
      }
    });
  }
}

const PRESET_OTHER = 'Sonstiges';

function syncCustomReasonField(
  noteWrap: HTMLElement | null,
  noteInput: HTMLTextAreaElement | null,
  showCustomInput: boolean,
  shouldFocus: boolean
): void {
  if (noteWrap) {
    noteWrap.hidden = !showCustomInput;
  }

  if (!noteInput) {
    return;
  }

  noteInput.required = showCustomInput;
  if (!showCustomInput) {
    noteInput.value = '';
    return;
  }

  if (shouldFocus) {
    noteInput.focus();
  }
}

function initCheckInChoiceDialog(): void {
  const dialog = document.getElementById('tt-checkin-choice-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const reasonBox = dialog.querySelector<HTMLElement>('[data-early-checkin-reason-box]');
  const presetInput = dialog.querySelector<HTMLInputElement>('[data-early-preset-input]');
  const noteWrap = dialog.querySelector<HTMLElement>('[data-early-reason-note-wrap]');
  const reasonNote = dialog.querySelector<HTMLTextAreaElement>('[data-early-reason-note]');
  const choiceRadios = dialog.querySelectorAll<HTMLInputElement>('[data-checkin-choice-radio]');
  const presetButtons = dialog.querySelectorAll<HTMLButtonElement>('[data-early-reason-preset]');

  const syncState = (shouldFocus = false): void => {
    const physicalRadio = dialog.querySelector<HTMLInputElement>('[data-checkin-choice-radio][value="physical"]');
    const isPhysicalSelected = physicalRadio?.checked ?? false;
    const selectedPreset = presetInput?.value.trim() ?? '';

    if (reasonBox) {
      reasonBox.hidden = !isPhysicalSelected;
    }

    for (const candidate of presetButtons) {
      const selected = selectedPreset !== '' && candidate.dataset.earlyReasonPreset === selectedPreset;
      candidate.classList.toggle('is-selected', selected);
      candidate.setAttribute('aria-pressed', selected ? 'true' : 'false');
    }

    const showCustomInput = isPhysicalSelected && selectedPreset === PRESET_OTHER;
    syncCustomReasonField(noteWrap, reasonNote, showCustomInput, shouldFocus);
  };

  for (const radio of choiceRadios) {
    radio.addEventListener('change', () => {
      syncState(false);
    });
  }

  for (const button of presetButtons) {
    button.addEventListener('click', () => {
      const preset = button.dataset.earlyReasonPreset ?? '';
      if (!presetInput) {
        return;
      }

      const isAlreadySelected = presetInput.value === preset;
      const nextValue = isAlreadySelected ? '' : preset;
      presetInput.value = nextValue;
      syncState(nextValue === PRESET_OTHER);
    });
  }

  for (const trigger of document.querySelectorAll<HTMLElement>('[data-dialog-open="tt-checkin-choice-dialog"]')) {
    trigger.addEventListener('click', () => {
      syncState(false);
    });
  }

  syncState(false);
}

function initSameDayAdjustmentDialog(): void {
  const dialog = document.getElementById('tt-same-day-adjust-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const presetInput = dialog.querySelector<HTMLInputElement>('[data-adjust-preset-input]');
  const noteWrap = dialog.querySelector<HTMLElement>('[data-adjust-reason-note-wrap]');
  const reasonNote = dialog.querySelector<HTMLTextAreaElement>('[data-adjust-reason-note]');
  const startInput = dialog.querySelector<HTMLInputElement>('[data-adjust-start-input]');
  const presetButtons = dialog.querySelectorAll<HTMLButtonElement>('[data-adjust-reason-preset]');
  const setStartButtons = dialog.querySelectorAll<HTMLButtonElement>('[data-adjust-set-start]');

  const syncState = (shouldFocus = false): void => {
    const selectedPreset = presetInput?.value.trim() ?? '';

    for (const candidate of presetButtons) {
      const selected = selectedPreset !== '' && candidate.dataset.adjustReasonPreset === selectedPreset;
      candidate.classList.toggle('is-selected', selected);
      candidate.setAttribute('aria-pressed', selected ? 'true' : 'false');
    }

    syncCustomReasonField(noteWrap, reasonNote, selectedPreset === PRESET_OTHER, shouldFocus);
  };

  for (const button of presetButtons) {
    button.addEventListener('click', () => {
      if (!presetInput) {
        return;
      }
      const preset = button.dataset.adjustReasonPreset ?? '';
      const isAlreadySelected = presetInput.value === preset;
      const nextValue = isAlreadySelected ? '' : preset;
      presetInput.value = nextValue;
      syncState(nextValue === PRESET_OTHER);
    });
  }

  for (const button of setStartButtons) {
    button.addEventListener('click', () => {
      const targetStart = button.dataset.adjustSetStart ?? '';
      if (startInput && targetStart !== '') {
        startInput.value = targetStart;
        startInput.focus();
      }
    });
  }

  for (const trigger of document.querySelectorAll<HTMLElement>('[data-dialog-open="tt-same-day-adjust-dialog"]')) {
    trigger.addEventListener('click', () => {
      syncState(false);
    });
  }

  syncState(false);
}

function initCheckoutChoiceDialog(): void {
  const dialog = document.getElementById('tt-checkout-choice-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const presetInput = dialog.querySelector<HTMLInputElement>('[data-checkout-preset-input]');
  const noteWrap = dialog.querySelector<HTMLElement>('[data-checkout-reason-note-wrap]');
  const reasonInput = dialog.querySelector<HTMLTextAreaElement>('[data-checkout-reason]');
  const presetButtons = dialog.querySelectorAll<HTMLButtonElement>('[data-reason-preset]');

  const syncState = (shouldFocus = false): void => {
    const selectedPreset = presetInput?.value.trim() ?? '';

    for (const candidate of presetButtons) {
      const selected = selectedPreset !== '' && candidate.dataset.reasonPreset === selectedPreset;
      candidate.classList.toggle('is-selected', selected);
      candidate.setAttribute('aria-pressed', selected ? 'true' : 'false');
    }

    syncCustomReasonField(noteWrap, reasonInput, selectedPreset === PRESET_OTHER, shouldFocus);
  };

  for (const button of presetButtons) {
    button.addEventListener('click', () => {
      if (!presetInput) {
        return;
      }
      const preset = button.dataset.reasonPreset ?? '';
      if (preset === '') {
        return;
      }

      const isAlreadySelected = presetInput.value === preset;
      const nextValue = isAlreadySelected ? '' : preset;
      presetInput.value = nextValue;
      syncState(nextValue === PRESET_OTHER);
    });
  }

  for (const trigger of document.querySelectorAll<HTMLElement>('[data-dialog-open="tt-checkout-choice-dialog"]')) {
    trigger.addEventListener('click', () => {
      syncState(false);
    });
  }

  syncState(false);
}

export function initTimeTrackingUi(): void {
  const clockRoot = document.querySelector<HTMLElement>('[data-time-tracking-clock]');
  if (clockRoot) {
    initLiveClock(clockRoot);
  }
  initDisputeDialog();
  initRetroactiveEditDialog();
  initCheckInChoiceDialog();
  initCheckoutChoiceDialog();
  initSameDayAdjustmentDialog();
}
