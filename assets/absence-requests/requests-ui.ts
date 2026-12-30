import { initAnnualCalendarDialog, resolveDirectAbsenceHourlyVisible } from './annual-calendar.ts';

const ABSENCE_LABELS: Record<string, string> = {
  urlaub: 'Urlaub beantragen',
  azv: 'AZV beantragen',
  regenerationstag: 'Regenerationstag (RT) beantragen',
  bildungsurlaub: 'Bildungsurlaub (BU) beantragen',
  overtime_reduction_day: 'Mehrzeitabbau beantragen',
  overtime_reduction_hourly: 'Mehrzeitabbau (Stundenweise) beantragen',
};

export function resolveAbsenceDialogTitleText(
  value: string,
  fallbackLabel?: string,
  customOptionLabel?: string
): string {
  if (value in ABSENCE_LABELS) {
    return ABSENCE_LABELS[value] ?? 'Abwesenheit beantragen';
  }
  if (fallbackLabel && fallbackLabel.trim() !== '') {
    return `${fallbackLabel.trim()} beantragen`;
  }
  if (customOptionLabel && customOptionLabel.trim() !== '') {
    return `${customOptionLabel.trim()} beantragen`;
  }
  return 'Abwesenheit beantragen';
}

function resolveAbsenceDialogTitle(selectEl: HTMLSelectElement | null, value: string, fallbackLabel?: string): string {
  const customOptionLabel = selectEl?.selectedOptions.item(0)?.dataset.customCodeLabel;
  return resolveAbsenceDialogTitleText(value, fallbackLabel, customOptionLabel);
}

const SICK_LABELS: Record<string, string> = {
  sick_certificate: 'Krank (Attest) melden - KA',
  sick_child: 'Krank (Kind) melden - KK',
  sick_karenz: 'Krank (Karenz) melden - KO',
};

export function resolveSickDialogTitle(sickType: string): string {
  return SICK_LABELS[sickType] ?? 'Krankmeldung einreichen';
}

export function shouldShowKarenzHint(sickType: string): boolean {
  return sickType === 'sick_karenz';
}

export function formatGermanDate(isoDate: string): string {
  const parts = isoDate.split('-');
  if (parts.length !== 3) {
    return isoDate;
  }

  return `${parts[2]}.${parts[1]}.${parts[0]}`;
}

export function countWeekdaysInclusive(startIso: string, endIso: string): number {
  if (startIso === '' || endIso === '' || endIso < startIso) {
    return 0;
  }

  const start = new Date(`${startIso}T00:00:00Z`);
  const end = new Date(`${endIso}T00:00:00Z`);
  if (Number.isNaN(start.getTime()) || Number.isNaN(end.getTime())) {
    return 0;
  }

  let count = 0;
  const cursor = new Date(start.getTime());
  while (cursor <= end) {
    const day = cursor.getUTCDay();
    if (day >= 1 && day <= 5) {
      count += 1;
    }
    cursor.setUTCDate(cursor.getUTCDate() + 1);
  }

  return count;
}

export function nextDateRangeSelection(
  currentStart: string | null,
  currentEnd: string | null,
  clickedIso: string
): { rangeStart: string; rangeEnd: string } {
  if (currentStart === null || (currentEnd !== null && currentStart !== currentEnd)) {
    return { rangeStart: clickedIso, rangeEnd: clickedIso };
  }

  return { rangeStart: currentStart, rangeEnd: clickedIso };
}

export function normalizeDateRange(rangeStart: string | null, rangeEnd: string | null): [string, string] | null {
  if (rangeStart === null || rangeEnd === null) {
    return null;
  }

  return rangeStart <= rangeEnd ? [rangeStart, rangeEnd] : [rangeEnd, rangeStart];
}

export function getEffectiveDateRange(
  rangeStart: string | null,
  rangeEnd: string | null,
  defaultDate: string,
  todayIso: string
): [string, string] {
  const normalized = normalizeDateRange(rangeStart, rangeEnd);
  if (normalized !== null) {
    return normalized;
  }

  const fallback = defaultDate !== '' ? defaultDate : todayIso;
  return [fallback, fallback];
}

export interface CalendarSelectionDayInfo {
  iso: string;
  dateGerman?: string;
  hasOccupiedAbsence: boolean;
  occupiedAbsenceLabel?: string;
  ownLabel?: string;
}

export interface OccupiedSelectionEvaluation {
  hasOccupiedDay: boolean;
  firstOccupiedDescription: string | null;
  disableAbsenceActions: boolean;
}

export function evaluateOccupiedSelection(days: ReadonlyArray<CalendarSelectionDayInfo>): OccupiedSelectionEvaluation {
  let hasOccupiedDay = false;
  let firstOccupiedDescription: string | null = null;

  for (const day of days) {
    if (!day.hasOccupiedAbsence) {
      continue;
    }

    hasOccupiedDay = true;
    if (firstOccupiedDescription === null) {
      const occupiedLabel = day.occupiedAbsenceLabel ?? day.ownLabel ?? 'Eintrag';
      const dateGerman = day.dateGerman ?? formatGermanDate(day.iso);
      firstOccupiedDescription = `${occupiedLabel} am ${dateGerman}`;
    }
  }

  return {
    hasOccupiedDay,
    firstOccupiedDescription,
    disableAbsenceActions: hasOccupiedDay,
  };
}

export type QuotaScopeMode = 'default' | 'period';

export function resolveQuotaScopeMode(startDateIso: string, endDateIso: string): QuotaScopeMode {
  return startDateIso.trim() !== '' || endDateIso.trim() !== '' ? 'period' : 'default';
}

export function shouldRequireQuotaPeriodDates(mode: QuotaScopeMode): boolean {
  return mode === 'period';
}

export function shouldConfirmSickLeaveEntry(startIso: string, endIso: string, todayIso: string): boolean {
  if (startIso === '' || endIso === '' || endIso < startIso) {
    return false;
  }

  const isMultiDay = startIso !== endIso || countWeekdaysInclusive(startIso, endIso) > 1;
  const isRetroactive = todayIso !== '' && startIso < todayIso;

  return isMultiDay || isRetroactive;
}

export function formatSickLeaveWorkdaysPreview(startIso: string, endIso: string): string {
  const workdays = countWeekdaysInclusive(startIso, endIso);
  if (workdays <= 0) {
    return 'Bitte gueltigen Zeitraum mit mindestens einem Werktag (Mo-Fr) waehlen.';
  }
  const unit = workdays === 1 ? 'Werktag' : 'Werktage';
  if (startIso === endIso) {
    return `Umfang: ${formatGermanDate(startIso)} (${workdays} ${unit}, Mo-Fr ohne Feiertage)`;
  }

  return `Umfang: ${formatGermanDate(startIso)} - ${formatGermanDate(endIso)} (${workdays} ${unit}, Mo-Fr ohne Feiertage)`;
}

export function initAbsenceRequestsUi(): void {
  initHourlyOvertimeFields();
  initDirectAbsenceRecordForm();
  initAbsenceDisputeDialog();
  initAnnualCalendarDialog();
  initRejectDialog();
  initRequireCertificateDialog();
  initFullYearCapacityCalendar();
  initQuotaRuleForm();
  initSickLeaveWizardForm();
}

function initDirectAbsenceRecordForm(): void {
  const form = document.querySelector<HTMLFormElement>('[data-direct-absence-form]');
  if (!form) {
    return;
  }

  const typeSelect = form.querySelector<HTMLSelectElement>('[data-direct-type-select]');
  const hourlyFields = form.querySelector<HTMLElement>('[data-direct-hourly-fields]');
  const startTimeInput = hourlyFields?.querySelector<HTMLInputElement>('input[name="start_time"]') ?? null;
  const endTimeInput = hourlyFields?.querySelector<HTMLInputElement>('input[name="end_time"]') ?? null;
  const startDateInput = form.querySelector<HTMLInputElement>('#direct-start-date');
  const endDateInput = form.querySelector<HTMLInputElement>('#direct-end-date');
  const previewEl = form.querySelector<HTMLElement>('[data-direct-workdays-preview]');

  const syncHourly = (): void => {
    if (!typeSelect || !hourlyFields) {
      return;
    }
    const isHourly = resolveDirectAbsenceHourlyVisible(typeSelect.value);
    hourlyFields.hidden = !isHourly;
    if (startTimeInput) {
      startTimeInput.required = isHourly;
    }
    if (endTimeInput) {
      endTimeInput.required = isHourly;
    }
  };

  const syncPreview = (): void => {
    if (!startDateInput || !endDateInput || !previewEl) {
      return;
    }
    previewEl.textContent = formatSickLeaveWorkdaysPreview(startDateInput.value, endDateInput.value);
  };

  typeSelect?.addEventListener('change', syncHourly);
  startDateInput?.addEventListener('change', syncPreview);
  startDateInput?.addEventListener('input', syncPreview);
  endDateInput?.addEventListener('change', syncPreview);
  endDateInput?.addEventListener('input', syncPreview);

  syncHourly();
  syncPreview();
}

function initAbsenceDisputeDialog(): void {
  const dialog = document.getElementById('absence-dispute-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const form = dialog.querySelector<HTMLFormElement>('[data-dispute-absence-form]');
  const tokenInput = dialog.querySelector<HTMLInputElement>('[data-dispute-absence-token]');
  const summaryLabel = dialog.querySelector<HTMLElement>('[data-dispute-absence-summary]');
  const noteField = dialog.querySelector<HTMLTextAreaElement>('textarea[name="note"]');

  if (!form || !tokenInput || !summaryLabel) {
    return;
  }

  const triggers = document.querySelectorAll<HTMLButtonElement>('[data-dispute-absence-trigger]');
  for (const trigger of triggers) {
    trigger.addEventListener('click', () => {
      form.action = trigger.dataset.disputeAction ?? '';
      tokenInput.value = trigger.dataset.disputeToken ?? '';
      summaryLabel.textContent = trigger.dataset.disputeSummary ?? '-';
      if (noteField) {
        noteField.value = trigger.dataset.disputeExistingNote ?? '';
      }
      if (!dialog.open) {
        dialog.showModal();
      }
    });
  }
}

function initSickLeaveWizardForm(): void {
  const form = document.querySelector<HTMLFormElement>('[data-sick-leave-wizard-form]');
  if (!form) {
    return;
  }

  const staffSelect = form.querySelector<HTMLSelectElement>('#sick-staff-id');
  const typeSelect = form.querySelector<HTMLSelectElement>('#sick-type');
  const startInput = form.querySelector<HTMLInputElement>('#sick-start-date');
  const endInput = form.querySelector<HTMLInputElement>('#sick-end-date');
  const workdaysEl = form.querySelector<HTMLElement>('[data-sick-wizard-workdays]');
  const dialog = document.getElementById('sick-leave-confirm-dialog');
  const confirmDialog = dialog instanceof HTMLDialogElement ? dialog : null;
  const summaryEl = confirmDialog?.querySelector<HTMLElement>('[data-sick-confirm-summary]') ?? null;
  const retroactiveEl = confirmDialog?.querySelector<HTMLElement>('[data-sick-confirm-retroactive]') ?? null;
  const confirmSubmitBtn = confirmDialog?.querySelector<HTMLButtonElement>('[data-sick-confirm-submit]') ?? null;
  const todayIso = form.dataset.todayIso ?? '';

  const syncWorkdays = (): void => {
    if (!startInput || !endInput || !workdaysEl) {
      return;
    }
    workdaysEl.textContent = formatSickLeaveWorkdaysPreview(startInput.value, endInput.value);
  };

  startInput?.addEventListener('change', syncWorkdays);
  startInput?.addEventListener('input', syncWorkdays);
  endInput?.addEventListener('change', syncWorkdays);
  endInput?.addEventListener('input', syncWorkdays);
  syncWorkdays();

  let confirmed = false;

  if (confirmSubmitBtn && confirmDialog) {
    confirmSubmitBtn.addEventListener('click', () => {
      confirmed = true;
      if (confirmDialog.open) {
        confirmDialog.close();
      }
      if (typeof form.requestSubmit === 'function') {
        form.requestSubmit();
      } else {
        form.submit();
      }
    });
  }

  form.addEventListener('submit', (event: SubmitEvent) => {
    if (confirmed) {
      confirmed = false;
      return;
    }
    if (!startInput || !endInput || !confirmDialog) {
      return;
    }

    const startIso = startInput.value;
    const endIso = endInput.value;
    if (!shouldConfirmSickLeaveEntry(startIso, endIso, todayIso)) {
      return;
    }

    event.preventDefault();

    const staffName = staffSelect?.selectedOptions.item(0)?.textContent?.trim() || 'Ausgewaehlte Person';
    const typeLabel = typeSelect?.selectedOptions.item(0)?.textContent?.trim() || 'Krankmeldung';
    const workdays = countWeekdaysInclusive(startIso, endIso);
    const unit = workdays === 1 ? 'Werktag' : 'Werktage';
    const rangeLabel =
      startIso === endIso
        ? formatGermanDate(startIso)
        : `${formatGermanDate(startIso)} bis ${formatGermanDate(endIso)}`;

    if (summaryEl) {
      summaryEl.textContent = `${typeLabel} fuer ${staffName} im Zeitraum ${rangeLabel} (${workdays} ${unit}) direkt in den Dienstplan eintragen?`;
    }

    if (retroactiveEl) {
      retroactiveEl.hidden = !(todayIso !== '' && startIso < todayIso);
    }

    if (!confirmDialog.open) {
      confirmDialog.showModal();
    }
  });
}

function initQuotaRuleForm(): void {
  const form = document.querySelector<HTMLFormElement>('[data-quota-form]');
  if (!form) {
    return;
  }

  const ruleIdInput = form.querySelector<HTMLInputElement>('[data-quota-rule-id]');
  const nameInput = form.querySelector<HTMLInputElement>('#quota-name');
  const startInput = form.querySelector<HTMLInputElement>('#quota-start-date');
  const endInput = form.querySelector<HTMLInputElement>('#quota-end-date');
  const targetAreaWrap = form.querySelector<HTMLElement>('[data-quota-target-area-wrap]');
  const targetAreaSelect = form.querySelector<HTMLSelectElement>('#quota-target-area');
  const maxAreaWrap = form.querySelector<HTMLElement>('[data-quota-max-area-wrap]');
  const maxAreaInput = form.querySelector<HTMLInputElement>('#quota-max-area');
  const maxFacilityWrap = form.querySelector<HTMLElement>('[data-quota-max-facility-wrap]');
  const maxFacilityInput = form.querySelector<HTMLInputElement>('#quota-max-facility');
  const activeCheckbox = form.querySelector<HTMLInputElement>('input[name="is_active"]');
  const periodWrap = form.querySelector<HTMLElement>('[data-quota-period-fields]');
  const scopeRadios = Array.from(form.querySelectorAll<HTMLInputElement>('[data-quota-scope-radio]'));
  const tierRadios = Array.from(form.querySelectorAll<HTMLInputElement>('[data-quota-tier-radio]'));
  const legacyRadioWrap = form.querySelector<HTMLElement>('[data-quota-legacy-radio-wrap]');
  const legacyRadio = legacyRadioWrap?.querySelector<HTMLInputElement>('input[value="legacy_combined"]') ?? null;
  const formTitle = document.querySelector<HTMLElement>('[data-quota-form-title]');
  const submitBtn = form.querySelector<HTMLButtonElement>('[data-quota-submit-btn]');
  const cancelEditBtn = form.querySelector<HTMLButtonElement>('[data-quota-cancel-edit]');

  type QuotaRuleTier = 'global_facility' | 'general_area' | 'area_specific' | 'legacy_combined';

  const getSelectedTier = (): QuotaRuleTier => {
    for (const radio of tierRadios) {
      if (
        radio.checked &&
        (radio.value === 'global_facility' ||
          radio.value === 'general_area' ||
          radio.value === 'area_specific' ||
          radio.value === 'legacy_combined')
      ) {
        return radio.value;
      }
    }
    return 'global_facility';
  };

  const setSelectedTier = (tier: QuotaRuleTier): void => {
    const isLegacy = tier === 'legacy_combined';
    if (legacyRadioWrap) {
      legacyRadioWrap.hidden = !isLegacy;
    }
    if (legacyRadio) {
      legacyRadio.disabled = !isLegacy;
    }
    for (const radio of tierRadios) {
      radio.checked = radio.value === tier;
    }
  };

  const getSelectedScopeMode = (): QuotaScopeMode => {
    for (const radio of scopeRadios) {
      if (radio.checked && radio.value === 'period') {
        return 'period';
      }
    }
    return 'default';
  };

  const setScopeMode = (mode: QuotaScopeMode): void => {
    for (const radio of scopeRadios) {
      radio.checked = radio.value === mode;
    }
  };

  const syncTierFields = (clearHidden: boolean): void => {
    const tier = getSelectedTier();
    const showTargetArea = tier === 'area_specific';
    const showAreaMax = tier === 'general_area' || tier === 'area_specific' || tier === 'legacy_combined';
    const showFacilityMax = tier === 'global_facility' || tier === 'legacy_combined';

    if (targetAreaWrap) {
      targetAreaWrap.hidden = !showTargetArea;
    }
    if (targetAreaSelect) {
      targetAreaSelect.disabled = !showTargetArea;
      targetAreaSelect.required = showTargetArea;
      if (!showTargetArea && clearHidden) {
        targetAreaSelect.value = '';
      }
    }

    if (maxAreaWrap) {
      maxAreaWrap.hidden = !showAreaMax;
    }
    if (maxAreaInput) {
      maxAreaInput.disabled = !showAreaMax;
      maxAreaInput.required = showAreaMax;
      if (showAreaMax && maxAreaInput.value === '') {
        maxAreaInput.value = '2';
      }
    }

    if (maxFacilityWrap) {
      maxFacilityWrap.hidden = !showFacilityMax;
    }
    if (maxFacilityInput) {
      maxFacilityInput.disabled = !showFacilityMax;
      maxFacilityInput.required = showFacilityMax;
      if (showFacilityMax && maxFacilityInput.value === '') {
        maxFacilityInput.value = '4';
      }
    }
  };

  const syncScopeFields = (clearOnDefault: boolean): void => {
    const mode = getSelectedScopeMode();
    const isPeriod = shouldRequireQuotaPeriodDates(mode);
    if (periodWrap) {
      periodWrap.hidden = !isPeriod;
    }
    if (startInput) {
      startInput.disabled = !isPeriod;
      startInput.required = isPeriod;
      if (!isPeriod && clearOnDefault) {
        startInput.value = '';
      }
    }
    if (endInput) {
      endInput.disabled = !isPeriod;
      endInput.required = isPeriod;
      if (!isPeriod && clearOnDefault) {
        endInput.value = '';
      }
    }
  };

  const resetToCreateMode = (): void => {
    if (ruleIdInput) {
      ruleIdInput.value = '';
    }
    if (nameInput) {
      nameInput.value = '';
    }
    if (startInput) {
      startInput.value = '';
    }
    if (endInput) {
      endInput.value = '';
    }
    if (targetAreaSelect) {
      targetAreaSelect.value = '';
    }
    if (maxAreaInput) {
      maxAreaInput.value = '2';
    }
    if (maxFacilityInput) {
      maxFacilityInput.value = '4';
    }
    if (activeCheckbox) {
      activeCheckbox.checked = true;
    }
    setSelectedTier('global_facility');
    setScopeMode('default');
    syncTierFields(true);
    syncScopeFields(true);
    if (formTitle) {
      formTitle.textContent = 'Abwesenheits-Kontingent anlegen';
    }
    if (submitBtn) {
      submitBtn.textContent = 'Kontingent-Regel speichern';
    }
    if (cancelEditBtn) {
      cancelEditBtn.hidden = true;
    }
  };

  for (const radio of scopeRadios) {
    radio.addEventListener('change', () => {
      syncScopeFields(true);
    });
  }

  for (const radio of tierRadios) {
    radio.addEventListener('change', () => {
      syncTierFields(true);
    });
  }

  const editTriggers = document.querySelectorAll<HTMLButtonElement>('[data-quota-edit-trigger]');
  for (const trigger of editTriggers) {
    trigger.addEventListener('click', () => {
      const ruleId = trigger.dataset.ruleId ?? '';
      const ruleName = trigger.dataset.ruleName ?? '';
      const ruleScopeRaw = trigger.dataset.ruleScope ?? 'legacy_combined';
      const ruleTargetAreaId = trigger.dataset.ruleTargetAreaId ?? '';
      const ruleStart = trigger.dataset.ruleStart ?? '';
      const ruleEnd = trigger.dataset.ruleEnd ?? '';
      const ruleMaxArea = trigger.dataset.ruleMaxArea ?? '';
      const ruleMaxFacility = trigger.dataset.ruleMaxFacility ?? '';
      const ruleActive = trigger.dataset.ruleActive !== '0';

      const tier: QuotaRuleTier =
        ruleScopeRaw === 'global_facility' ||
        ruleScopeRaw === 'general_area' ||
        ruleScopeRaw === 'area_specific' ||
        ruleScopeRaw === 'legacy_combined'
          ? ruleScopeRaw
          : 'legacy_combined';

      if (ruleIdInput) {
        ruleIdInput.value = ruleId;
      }
      if (nameInput) {
        nameInput.value = ruleName;
      }
      if (startInput) {
        startInput.value = ruleStart;
      }
      if (endInput) {
        endInput.value = ruleEnd;
      }
      if (targetAreaSelect) {
        targetAreaSelect.value = ruleTargetAreaId;
      }
      if (maxAreaInput) {
        maxAreaInput.value = ruleMaxArea;
      }
      if (maxFacilityInput) {
        maxFacilityInput.value = ruleMaxFacility;
      }
      if (activeCheckbox) {
        activeCheckbox.checked = ruleActive;
      }

      setSelectedTier(tier);
      const mode = resolveQuotaScopeMode(ruleStart, ruleEnd);
      setScopeMode(mode);
      syncTierFields(false);
      syncScopeFields(false);

      if (formTitle) {
        formTitle.textContent = 'Kontingent-Regel bearbeiten';
      }
      if (submitBtn) {
        submitBtn.textContent = 'Aenderungen speichern';
      }
      if (cancelEditBtn) {
        cancelEditBtn.hidden = false;
      }

      nameInput?.focus();
    });
  }

  if (cancelEditBtn) {
    cancelEditBtn.addEventListener('click', () => {
      resetToCreateMode();
    });
  }

  syncTierFields(false);
  syncScopeFields(false);
}

function initHourlyOvertimeFields(): void {
  const typeSelect = document.querySelector<HTMLSelectElement>('[data-request-type-select]');
  const hourlyFields = document.querySelector<HTMLElement>('[data-hourly-window-fields]');
  if (!typeSelect || !hourlyFields) {
    return;
  }

  const startInput = hourlyFields.querySelector<HTMLInputElement>('input[name="start_time"]');
  const endInput = hourlyFields.querySelector<HTMLInputElement>('input[name="end_time"]');

  const syncVisibility = (): void => {
    const isHourly = typeSelect.value === 'overtime_reduction_hourly';
    hourlyFields.hidden = !isHourly;
    if (startInput) {
      startInput.required = isHourly;
    }
    if (endInput) {
      endInput.required = isHourly;
    }
  };

  typeSelect.addEventListener('change', syncVisibility);
  syncVisibility();
}

function initRejectDialog(): void {
  const dialog = document.getElementById('request-reject-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const form = dialog.querySelector<HTMLFormElement>('[data-reject-form]');
  const tokenInput = dialog.querySelector<HTMLInputElement>('[data-reject-token-input]');
  const summaryLabel = dialog.querySelector<HTMLElement>('[data-reject-summary-label]');
  const reasonField = dialog.querySelector<HTMLTextAreaElement>('textarea[name="decision_reason"]');

  if (!form || !tokenInput || !summaryLabel) {
    return;
  }

  const triggers = document.querySelectorAll<HTMLButtonElement>('[data-reject-trigger]');
  for (const trigger of triggers) {
    trigger.addEventListener('click', () => {
      const action = trigger.dataset.rejectAction ?? '';
      const token = trigger.dataset.rejectToken ?? '';
      const summary = trigger.dataset.rejectSummary ?? '-';

      form.action = action;
      tokenInput.value = token;
      summaryLabel.textContent = summary;
      if (reasonField) {
        reasonField.value = '';
      }

      if (!dialog.open) {
        dialog.showModal();
      }
    });
  }
}

function initRequireCertificateDialog(): void {
  const dialog = document.getElementById('require-certificate-dialog');
  if (!(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const form = dialog.querySelector<HTMLFormElement>('[data-require-cert-form]');
  const tokenInput = dialog.querySelector<HTMLInputElement>('[data-require-cert-token]');
  const returnTabInput = dialog.querySelector<HTMLInputElement>('[data-require-cert-return-tab]');
  const summaryLabel = dialog.querySelector<HTMLElement>('[data-require-cert-summary]');
  const noteField = dialog.querySelector<HTMLTextAreaElement>('textarea[name="certificate_note"]');

  if (!form || !tokenInput || !summaryLabel) {
    return;
  }

  const triggers = document.querySelectorAll<HTMLButtonElement>('[data-require-cert-trigger]');
  for (const trigger of triggers) {
    trigger.addEventListener('click', () => {
      form.action = trigger.dataset.requireCertAction ?? '';
      tokenInput.value = trigger.dataset.requireCertToken ?? '';
      summaryLabel.textContent = trigger.dataset.requireCertSummary ?? '-';
      if (returnTabInput) {
        returnTabInput.value = trigger.dataset.requireCertReturnTab ?? 'approvals';
      }
      if (noteField) {
        noteField.value = '';
      }

      if (!dialog.open) {
        dialog.showModal();
      }
    });
  }
}

function initFullYearCapacityCalendar(): void {
  const root = document.querySelector<HTMLElement>('[data-capacity-calendar-root]');
  const dialog = document.getElementById('calendar-action-dialog');
  if (!root || !(dialog instanceof HTMLDialogElement)) {
    return;
  }

  const defaultDate = root.dataset.defaultDate ?? '';
  const dayButtons = Array.from(root.querySelectorAll<HTMLButtonElement>('button[data-capacity-date]'));
  const selectionSummary = root.querySelector<HTMLElement>('[data-cap-selection-summary]');
  const clearBtn = root.querySelector<HTMLButtonElement>('[data-cap-clear-selection]');
  const withdrawBarBtn = root.querySelector<HTMLButtonElement>('[data-cap-withdraw-action-btn]');
  const cancelBarBtn = root.querySelector<HTMLButtonElement>('[data-cap-cancel-action-btn]');
  const occupiedHintEl = root.querySelector<HTMLElement>('[data-cap-occupied-hint]');
  const absenceActionButtons = Array.from(root.querySelectorAll<HTMLButtonElement>('[data-cal-action="absence"]'));

  const dialogTitle = dialog.querySelector<HTMLElement>('[data-cal-dialog-title]');
  const absencePanel = dialog.querySelector<HTMLFormElement>('[data-cal-dialog-panel="absence"]');
  const sickPanel = dialog.querySelector<HTMLFormElement>('[data-cal-dialog-panel="sick"]');
  const cancelPanel = dialog.querySelector<HTMLFormElement>('[data-cal-dialog-panel="cancel"]');
  const withdrawPanel = dialog.querySelector<HTMLFormElement>('[data-cal-dialog-panel="withdraw"]');

  const absenceTypeSelect = dialog.querySelector<HTMLSelectElement>('[data-request-type-select]');
  const absenceStartInput = dialog.querySelector<HTMLInputElement>('[data-cal-absence-start]');
  const absenceEndInput = dialog.querySelector<HTMLInputElement>('[data-cal-absence-end]');
  const absenceWorkdaysEl = dialog.querySelector<HTMLElement>('[data-cal-absence-workdays]');

  const sickTypeSelect = dialog.querySelector<HTMLSelectElement>('[data-cal-sick-select]');
  const sickStartInput = dialog.querySelector<HTMLInputElement>('[data-cal-sick-start]');
  const sickEndInput = dialog.querySelector<HTMLInputElement>('[data-cal-sick-end]');
  const sickWorkdaysEl = dialog.querySelector<HTMLElement>('[data-cal-sick-workdays]');
  const karenzHintEl = dialog.querySelector<HTMLElement>('[data-cal-karenz-hint]');

  const cancelTokenInput = dialog.querySelector<HTMLInputElement>('[data-cal-cancel-token]');
  const cancelSummaryEl = dialog.querySelector<HTMLElement>('[data-cal-cancel-summary]');
  const cancelReasonField = dialog.querySelector<HTMLTextAreaElement>('textarea[name="cancellation_reason"]');

  const withdrawTokenInput = dialog.querySelector<HTMLInputElement>('[data-cal-withdraw-token]');
  const withdrawSummaryEl = dialog.querySelector<HTMLElement>('[data-cal-withdraw-summary]');

  let rangeStart: string | null = null;
  let rangeEnd: string | null = null;
  let selectedApprovedCancelInfo: { action: string; token: string; summary: string } | null = null;
  let selectedPendingWithdrawInfo: { action: string; token: string; summary: string } | null = null;

  const updateWorkdaysText = (
    startEl: HTMLInputElement | null,
    endEl: HTMLInputElement | null,
    targetEl: HTMLElement | null
  ): void => {
    if (!startEl || !endEl || !targetEl) {
      return;
    }
    const workdays = countWeekdaysInclusive(startEl.value, endEl.value);
    if (workdays <= 0) {
      targetEl.textContent = 'Bitte gueltigen Zeitraum mit mindestens einem Werktag (Mo-Fr) waehlen.';
      return;
    }
    const unit = workdays === 1 ? 'Werktag' : 'Werktage';
    targetEl.textContent = `Ausgewaehlter Zeitraum: ${formatGermanDate(startEl.value)} - ${formatGermanDate(endEl.value)} (${workdays} ${unit})`;
  };

  const syncKarenzHint = (): void => {
    if (!karenzHintEl || !sickTypeSelect) {
      return;
    }
    karenzHintEl.hidden = !shouldShowKarenzHint(sickTypeSelect.value);
  };

  const syncSelectionUi = (): void => {
    selectedApprovedCancelInfo = null;
    selectedPendingWithdrawInfo = null;

    const normalizedRange = normalizeDateRange(rangeStart, rangeEnd);
    const minDate = normalizedRange?.[0] ?? null;
    const maxDate = normalizedRange?.[1] ?? null;

    const selectedDays: CalendarSelectionDayInfo[] = [];

    for (const btn of dayButtons) {
      const iso = btn.dataset.capacityDate ?? '';
      const isSelected = minDate !== null && maxDate !== null && iso >= minDate && iso <= maxDate;
      btn.classList.toggle('cap-day-selected', isSelected);
      btn.setAttribute('aria-pressed', isSelected ? 'true' : 'false');

      if (isSelected) {
        const dateGerman = btn.dataset.dateGerman ?? formatGermanDate(iso);
        selectedDays.push({
          iso,
          dateGerman,
          hasOccupiedAbsence: btn.dataset.hasOccupiedAbsence === '1',
          occupiedAbsenceLabel: btn.dataset.occupiedAbsenceLabel,
          ownLabel: btn.dataset.ownLabel,
        });

        const withdrawUrl = btn.dataset.pendingWithdrawUrl ?? '';
        const withdrawCsrf = btn.dataset.pendingWithdrawCsrf ?? '';
        if (withdrawUrl !== '' && withdrawCsrf !== '' && selectedPendingWithdrawInfo === null) {
          const reqLabel = btn.dataset.pendingRequestLabel ?? btn.dataset.ownLabel ?? 'Offener Antrag';
          const reqRange = btn.dataset.pendingRequestRange ?? dateGerman;
          selectedPendingWithdrawInfo = {
            action: withdrawUrl,
            token: withdrawCsrf,
            summary: `${reqLabel} (${reqRange})`,
          };
        }

        const cancelAction = btn.dataset.cancelAction ?? '';
        const cancelToken = btn.dataset.cancelToken ?? '';
        if (cancelAction !== '' && cancelToken !== '' && selectedApprovedCancelInfo === null) {
          const approvedLabel = btn.dataset.approvedRequestLabel ?? btn.dataset.ownLabel ?? 'Genehmigte Abwesenheit';
          const approvedRange = btn.dataset.approvedRequestRange ?? `u. a. ${dateGerman}`;
          selectedApprovedCancelInfo = {
            action: cancelAction,
            token: cancelToken,
            summary: `${approvedLabel} (${approvedRange})`,
          };
        }
      }
    }

    const selectedWorkdayCount = selectedDays.length;
    const {
      hasOccupiedDay: selectionHasOccupiedDay,
      firstOccupiedDescription,
      disableAbsenceActions,
    } = evaluateOccupiedSelection(selectedDays);

    if (selectionSummary) {
      if (minDate === null || maxDate === null) {
        selectionSummary.textContent =
          'Tipp: 1. Klick = Einzeltag, 2. Klick = Zeitraum (Von - Bis). Oder direkt eine Aktion waehlen.';
      } else if (minDate === maxDate) {
        selectionSummary.textContent = `Ausgewaehlt: ${formatGermanDate(minDate)} (1 Werktag)`;
      } else {
        const unit = selectedWorkdayCount === 1 ? 'Werktag' : 'Werktage';
        selectionSummary.textContent = `Ausgewaehlt: ${formatGermanDate(minDate)} - ${formatGermanDate(maxDate)} (${selectedWorkdayCount} ${unit})`;
      }
    }

    if (clearBtn) {
      clearBtn.hidden = minDate === null;
    }

    // Lock all non-sick absence buttons whenever selection touches an occupied day; KA/KK/KO stay enabled.
    for (const absenceBtn of absenceActionButtons) {
      absenceBtn.disabled = disableAbsenceActions;
    }

    if (occupiedHintEl) {
      occupiedHintEl.hidden = !selectionHasOccupiedDay;
      if (selectionHasOccupiedDay) {
        const detail = firstOccupiedDescription !== null ? ` (${firstOccupiedDescription})` : '';
        occupiedHintEl.textContent = `An mindestens einem ausgewaehlten Tag besteht bereits ein Antrag/Eintrag${detail}. Nur Krankmeldungen oder Ruecknahme/Zurueckziehen sind moeglich.`;
      } else {
        occupiedHintEl.textContent = '';
      }
    }

    if (withdrawBarBtn) {
      withdrawBarBtn.disabled = selectedPendingWithdrawInfo === null;
    }

    if (cancelBarBtn) {
      cancelBarBtn.disabled = selectedApprovedCancelInfo === null;
    }
  };

  const showPanel = (panelName: 'absence' | 'sick' | 'cancel' | 'withdraw', title: string): void => {
    if (dialogTitle) {
      dialogTitle.textContent = title;
    }
    if (absencePanel) {
      absencePanel.hidden = panelName !== 'absence';
    }
    if (sickPanel) {
      sickPanel.hidden = panelName !== 'sick';
    }
    if (cancelPanel) {
      cancelPanel.hidden = panelName !== 'cancel';
    }
    if (withdrawPanel) {
      withdrawPanel.hidden = panelName !== 'withdraw';
    }
    if (!dialog.open) {
      dialog.showModal();
    }
  };

  const getEffectiveRange = (): [string, string] =>
    getEffectiveDateRange(rangeStart, rangeEnd, defaultDate, new Date().toISOString().slice(0, 10));

  for (const btn of dayButtons) {
    btn.addEventListener('click', () => {
      const iso = btn.dataset.capacityDate ?? '';
      if (iso === '') {
        return;
      }

      const next = nextDateRangeSelection(rangeStart, rangeEnd, iso);
      rangeStart = next.rangeStart;
      rangeEnd = next.rangeEnd;

      syncSelectionUi();
    });
  }

  if (clearBtn) {
    clearBtn.addEventListener('click', () => {
      rangeStart = null;
      rangeEnd = null;
      syncSelectionUi();
    });
  }

  const actionButtons = root.querySelectorAll<HTMLButtonElement>('[data-cal-action]');
  for (const btn of actionButtons) {
    btn.addEventListener('click', () => {
      const action = btn.dataset.calAction ?? '';
      const [startIso, endIso] = getEffectiveRange();

      if (action === 'absence') {
        if (btn.disabled) {
          return;
        }
        const absenceType = btn.dataset.calAbsenceType ?? 'urlaub';
        const customCodeLabel = btn.dataset.customCodeLabel;
        if (absenceTypeSelect) {
          absenceTypeSelect.value = absenceType;
          absenceTypeSelect.dispatchEvent(new Event('change', { bubbles: true }));
        }
        if (absenceStartInput) {
          absenceStartInput.value = startIso;
        }
        if (absenceEndInput) {
          absenceEndInput.value = endIso;
        }
        updateWorkdaysText(absenceStartInput, absenceEndInput, absenceWorkdaysEl);
        showPanel('absence', resolveAbsenceDialogTitle(absenceTypeSelect, absenceType, customCodeLabel));
        return;
      }

      if (action === 'sick') {
        const sickType = btn.dataset.calSickType ?? 'sick_certificate';
        if (sickTypeSelect) {
          sickTypeSelect.value = sickType;
          syncKarenzHint();
        }
        if (sickStartInput) {
          sickStartInput.value = startIso;
        }
        if (sickEndInput) {
          sickEndInput.value = endIso;
        }
        updateWorkdaysText(sickStartInput, sickEndInput, sickWorkdaysEl);
        showPanel('sick', resolveSickDialogTitle(sickType));
        return;
      }

      if (action === 'withdraw' && selectedPendingWithdrawInfo !== null) {
        if (withdrawPanel && withdrawTokenInput && withdrawSummaryEl) {
          withdrawPanel.action = selectedPendingWithdrawInfo.action;
          withdrawTokenInput.value = selectedPendingWithdrawInfo.token;
          withdrawSummaryEl.textContent = `Offener Antrag: ${selectedPendingWithdrawInfo.summary}`;
          showPanel('withdraw', 'Antrag zurueckziehen');
        }
        return;
      }

      if (action === 'cancel' && selectedApprovedCancelInfo !== null) {
        if (cancelPanel && cancelTokenInput && cancelSummaryEl) {
          cancelPanel.action = selectedApprovedCancelInfo.action;
          cancelTokenInput.value = selectedApprovedCancelInfo.token;
          cancelSummaryEl.textContent = `Genehmigte Abwesenheit: ${selectedApprovedCancelInfo.summary}`;
          if (cancelReasonField) {
            cancelReasonField.value = '';
          }
          showPanel('cancel', 'Ruecknahme beantragen');
        }
      }
    });
  }

  const tableCancelTriggers = document.querySelectorAll<HTMLButtonElement>('[data-cancel-request-trigger]');
  for (const trigger of tableCancelTriggers) {
    trigger.addEventListener('click', () => {
      if (!cancelPanel || !cancelTokenInput || !cancelSummaryEl) {
        return;
      }
      cancelPanel.action = trigger.dataset.cancelAction ?? '';
      cancelTokenInput.value = trigger.dataset.cancelToken ?? '';
      cancelSummaryEl.textContent = `Genehmigte Abwesenheit: ${trigger.dataset.cancelSummary ?? '-'}`;
      if (cancelReasonField) {
        cancelReasonField.value = '';
      }
      showPanel('cancel', 'Ruecknahme beantragen');
    });
  }

  if (absenceStartInput && absenceEndInput) {
    const syncAbsenceWorkdays = (): void => updateWorkdaysText(absenceStartInput, absenceEndInput, absenceWorkdaysEl);
    absenceStartInput.addEventListener('change', syncAbsenceWorkdays);
    absenceEndInput.addEventListener('change', syncAbsenceWorkdays);
  }

  if (absenceTypeSelect) {
    absenceTypeSelect.addEventListener('change', () => {
      if (dialogTitle && absencePanel && !absencePanel.hidden) {
        dialogTitle.textContent = resolveAbsenceDialogTitle(absenceTypeSelect, absenceTypeSelect.value);
      }
    });
  }

  if (sickStartInput && sickEndInput) {
    const syncSickWorkdays = (): void => updateWorkdaysText(sickStartInput, sickEndInput, sickWorkdaysEl);
    sickStartInput.addEventListener('change', syncSickWorkdays);
    sickEndInput.addEventListener('change', syncSickWorkdays);
  }

  if (sickTypeSelect) {
    sickTypeSelect.addEventListener('change', () => {
      syncKarenzHint();
      if (dialogTitle && sickPanel && !sickPanel.hidden) {
        dialogTitle.textContent = resolveSickDialogTitle(sickTypeSelect.value);
      }
    });
  }

  syncSelectionUi();
}
