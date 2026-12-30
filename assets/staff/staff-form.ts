import { initOvertimeMinutesPreviews } from './overtime-format.ts';

function countFullEmployedMonths(planningYear: number, entryIso: string, exitIso: string): number {
  const yearStart = `${String(planningYear).padStart(4, '0')}-01-01`;
  const yearEnd = `${String(planningYear).padStart(4, '0')}-12-31`;

  const effectiveStart = entryIso !== '' && entryIso > yearStart ? entryIso : yearStart;
  const effectiveEnd = exitIso !== '' && exitIso < yearEnd ? exitIso : yearEnd;

  if (effectiveStart > effectiveEnd) {
    return 0;
  }

  let months = 0;
  for (let month = 1; month <= 12; month += 1) {
    const mm = String(month).padStart(2, '0');
    const lastDay = new Date(Date.UTC(planningYear, month, 0)).getUTCDate();
    const monthStart = `${String(planningYear).padStart(4, '0')}-${mm}-01`;
    const monthEnd = `${String(planningYear).padStart(4, '0')}-${mm}-${String(lastDay).padStart(2, '0')}`;

    if (effectiveStart <= monthStart && effectiveEnd >= monthEnd) {
      months += 1;
    }
  }

  return months;
}

function parseNumber(raw: string): number {
  const normalized = raw.trim().replace(',', '.');
  const parsed = Number.parseFloat(normalized);
  return Number.isFinite(parsed) && parsed >= 0 ? parsed : 0;
}

function wireDynamicList(
  container: HTMLElement,
  listSelector: string,
  templateSelector: string,
  addSelector: string,
  rowSelector: string,
  onChange?: () => void
): void {
  const list = container.querySelector<HTMLElement>(listSelector);
  const template = container.querySelector<HTMLTemplateElement>(templateSelector);
  const addButton = container.querySelector<HTMLButtonElement>(addSelector);

  if (!list || !template || !addButton) {
    return;
  }

  let nextIndex = list.querySelectorAll(rowSelector).length;

  list.addEventListener('click', (event: MouseEvent) => {
    const target = event.target;
    if (!(target instanceof HTMLElement)) {
      return;
    }
    const removeButton = target.closest('[data-remove-row]');
    if (!removeButton) {
      return;
    }
    const row = removeButton.closest(rowSelector);
    if (row) {
      row.remove();
      onChange?.();
      list.dispatchEvent(new Event('change', { bubbles: true }));
    }
  });

  addButton.addEventListener('click', () => {
    const fragment = template.content.cloneNode(true);
    if (!(fragment instanceof DocumentFragment)) {
      return;
    }
    const indexStr = String(nextIndex);
    nextIndex += 1;

    const namedElements = fragment.querySelectorAll<HTMLElement>('[name]');
    for (const el of namedElements) {
      const currentName = el.getAttribute('name');
      if (currentName !== null) {
        el.setAttribute('name', currentName.replaceAll('__INDEX__', indexStr));
      }
      const currentValue = el.getAttribute('value');
      if (currentValue?.includes('__INDEX__')) {
        el.setAttribute('value', currentValue.replaceAll('__INDEX__', indexStr));
      }
    }

    list.append(fragment);
    onChange?.();
    list.dispatchEvent(new Event('change', { bubbles: true }));
  });
}

export function initStaffForm(root: HTMLElement): void {
  const planningYear = Number.parseInt(root.dataset.planningYear ?? '', 10) || new Date().getFullYear();

  // Sync default specialist flag across all qualification rows when qualification selections change
  const qualificationList = root.querySelector<HTMLElement>('[data-qualification-list]');
  const specialistCheckbox = root.querySelector<HTMLInputElement>('[data-specialist-checkbox]');
  const syncSpecialistDefaultFromQualifications = (): void => {
    if (!qualificationList || !specialistCheckbox) {
      return;
    }
    const selects = qualificationList.querySelectorAll<HTMLSelectElement>('[data-qualification-select]');
    if (selects.length === 0) {
      return;
    }
    let anyQualified = false;
    for (const select of selects) {
      const selected = select.selectedOptions[0];
      if (selected && selected.dataset.defaultSpecialist === '1') {
        anyQualified = true;
        break;
      }
    }
    specialistCheckbox.checked = anyQualified;
  };

  if (qualificationList && specialistCheckbox) {
    qualificationList.addEventListener('change', (event: Event) => {
      const target = event.target;
      if (target instanceof HTMLSelectElement && target.matches('[data-qualification-select]')) {
        syncSpecialistDefaultFromQualifications();
      }
    });
  }

  // Pro-rata leave calculator
  const entryInput = root.querySelector<HTMLInputElement>('[data-pro-rata-entry]');
  const exitInput = root.querySelector<HTMLInputElement>('[data-pro-rata-exit]');
  const fullLeaveInput = root.querySelector<HTMLInputElement>('[data-pro-rata-full]');
  const targetLeaveInput = root.querySelector<HTMLInputElement>('[data-pro-rata-target]');
  const outputEl = root.querySelector<HTMLElement>('[data-pro-rata-output]');
  const applyButton = root.querySelector<HTMLButtonElement>('[data-pro-rata-apply]');

  let lastSuggested = 30.0;

  const recalculate = (): void => {
    const fullLeave = parseNumber(fullLeaveInput?.value ?? '30');
    const entryIso = entryInput?.value.trim() ?? '';
    const exitIso = exitInput?.value.trim() ?? '';

    if (entryIso !== '' && exitIso !== '' && entryIso > exitIso) {
      if (outputEl) {
        outputEl.textContent = 'Hinweis: Eintrittsdatum liegt nach dem Austrittsdatum.';
      }
      return;
    }

    const months = countFullEmployedMonths(planningYear, entryIso, exitIso);
    lastSuggested = Math.round(fullLeave * (months / 12) * 100) / 100;

    if (outputEl) {
      outputEl.textContent = `${months}/12 volle Monate -> Vorschlag: ${lastSuggested.toFixed(2).replace('.', ',')} Tage`;
    }
  };

  if (entryInput && exitInput && fullLeaveInput) {
    entryInput.addEventListener('input', recalculate);
    entryInput.addEventListener('change', recalculate);
    exitInput.addEventListener('input', recalculate);
    exitInput.addEventListener('change', recalculate);
    fullLeaveInput.addEventListener('input', recalculate);
    recalculate();
  }

  if (applyButton && targetLeaveInput) {
    applyButton.addEventListener('click', () => {
      recalculate();
      targetLeaveInput.value = lastSuggested.toFixed(2);
      targetLeaveInput.dispatchEvent(new Event('change', { bubbles: true }));
    });
  }

  const setSectionDisabled = (section: HTMLElement, disabled: boolean): void => {
    const controls = section.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
      'input, select, textarea'
    );
    for (const control of controls) {
      control.disabled = disabled;
    }
  };

  // Contract phases progressive disclosure (even vs. custom_fixed vs. custom_flexible_pool)
  const phaseList = root.querySelector<HTMLElement>('[data-phase-list]');
  const syncPhaseRow = (row: HTMLElement): void => {
    const modeSelect = row.querySelector<HTMLSelectElement>('select[name*="[distribution_mode]"]');
    const fixedWrap = row.querySelector<HTMLElement>('[data-phase-fixed-wrap]');
    const poolWrap = row.querySelector<HTMLElement>('[data-phase-pool-wrap]');
    if (!modeSelect) {
      return;
    }
    const mode = modeSelect.value;
    if (fixedWrap) {
      const showFixed = mode === 'custom_fixed';
      fixedWrap.hidden = !showFixed;
      setSectionDisabled(fixedWrap, !showFixed);
    }
    if (poolWrap) {
      const showPool = mode === 'custom_flexible_pool';
      poolWrap.hidden = !showPool;
      setSectionDisabled(poolWrap, !showPool);
    }
  };

  const syncAllPhaseRows = (): void => {
    if (!phaseList) {
      return;
    }
    for (const row of phaseList.querySelectorAll<HTMLElement>('[data-phase-row]')) {
      syncPhaseRow(row);
    }
  };

  // Dynamic rows for qualifications, Kita roles, contract phases & inactive periods
  wireDynamicList(
    root,
    '[data-qualification-list]',
    '[data-qualification-template]',
    '[data-add-qualification]',
    '[data-qualification-row]',
    syncSpecialistDefaultFromQualifications
  );
  wireDynamicList(
    root,
    '[data-kita-role-list]',
    '[data-kita-role-template]',
    '[data-add-kita-role]',
    '[data-kita-role-row]'
  );
  wireDynamicList(
    root,
    '[data-phase-list]',
    '[data-phase-template]',
    '[data-add-phase]',
    '[data-phase-row]',
    syncAllPhaseRows
  );
  wireDynamicList(
    root,
    '[data-inactive-list]',
    '[data-inactive-template]',
    '[data-add-inactive]',
    '[data-inactive-row]'
  );

  if (phaseList) {
    phaseList.addEventListener('change', (event: Event) => {
      const target = event.target;
      if (target instanceof HTMLSelectElement && target.name.includes('[distribution_mode]')) {
        const row = target.closest<HTMLElement>('[data-phase-row]');
        if (row) {
          syncPhaseRow(row);
        }
      }
    });
    syncAllPhaseRows();
  }

  // 3-tier flextime mode progressive disclosure & hybrid rule rows
  const flextimeModeSelect = root.querySelector<HTMLSelectElement>('[data-flextime-mode-select]');
  const flextimeHybridPanel = root.querySelector<HTMLElement>('[data-flextime-hybrid-panel]');
  const flextimeRuleList = root.querySelector<HTMLElement>('[data-flextime-rule-list]');
  const flextimeAddButton = root.querySelector<HTMLButtonElement>('[data-add-flextime-rule]');

  const syncFlextimeRuleRow = (row: HTMLElement, panelHidden = false): void => {
    const typeSelect = row.querySelector<HTMLSelectElement>('[data-flextime-rule-type]');
    const fixedFields = row.querySelector<HTMLElement>('[data-flextime-fixed-fields]');
    const flexibleFields = row.querySelector<HTMLElement>('[data-flextime-flexible-fields]');
    if (!typeSelect || !fixedFields || !flexibleFields) {
      return;
    }
    const isFixed = typeSelect.value === 'fixed_weekday';
    fixedFields.hidden = !isFixed;
    flexibleFields.hidden = isFixed;
    setSectionDisabled(fixedFields, panelHidden || !isFixed);
    setSectionDisabled(flexibleFields, panelHidden || isFixed);
  };

  const syncFlextimePanel = (): void => {
    const isHybrid = flextimeModeSelect ? flextimeModeSelect.value === 'hybrid_flextime' : false;
    if (flextimeModeSelect && flextimeHybridPanel) {
      flextimeHybridPanel.hidden = !isHybrid;
    }
    if (flextimeRuleList) {
      const rows = flextimeRuleList.querySelectorAll<HTMLElement>('[data-flextime-rule-row]');
      for (const row of rows) {
        syncFlextimeRuleRow(row, !isHybrid);
      }
      if (flextimeAddButton) {
        flextimeAddButton.disabled = !isHybrid || rows.length >= 5;
      }
    }
  };

  wireDynamicList(
    root,
    '[data-flextime-rule-list]',
    '[data-flextime-rule-template]',
    '[data-add-flextime-rule]',
    '[data-flextime-rule-row]',
    syncFlextimePanel
  );

  if (flextimeModeSelect) {
    flextimeModeSelect.addEventListener('change', syncFlextimePanel);
  }
  if (flextimeRuleList) {
    flextimeRuleList.addEventListener('change', (event: Event) => {
      const target = event.target;
      if (target instanceof HTMLSelectElement && target.matches('[data-flextime-rule-type]')) {
        const row = target.closest<HTMLElement>('[data-flextime-rule-row]');
        if (row) {
          syncFlextimeRuleRow(row);
        }
      }
    });
  }
  syncFlextimePanel();

  // Non-facility days toggle & mode/kind progressive disclosure
  const nfCheckbox = root.querySelector<HTMLInputElement>('#staff-nf-enabled');
  const nfFields = root.querySelector<HTMLElement>('[data-non-facility-fields]');
  const nfModeSelect = root.querySelector<HTMLSelectElement>('#nf-mode');
  const nfKindSelect = root.querySelector<HTMLSelectElement>('#nf-kind');
  const nfFixedWrap = root.querySelector<HTMLElement>('[data-nf-fixed-wrap]');
  const nfCandidateWrap = root.querySelector<HTMLElement>('[data-nf-candidate-wrap]');
  const nfExternalHoursWrap = root.querySelector<HTMLElement>('[data-nf-external-hours-wrap]');

  const syncNonFacilitySubFields = (): void => {
    const enabled = nfCheckbox ? nfCheckbox.checked : true;
    const mode = nfModeSelect?.value ?? 'fixed';
    const kind = nfKindSelect?.value ?? 'frei';

    if (nfFixedWrap) {
      const showFixed = mode === 'fixed';
      nfFixedWrap.hidden = !showFixed;
      setSectionDisabled(nfFixedWrap, !enabled || !showFixed);
    }
    if (nfCandidateWrap) {
      const showCandidates = mode === 'auto_from_selection';
      nfCandidateWrap.hidden = !showCandidates;
      setSectionDisabled(nfCandidateWrap, !enabled || !showCandidates);
    }
    if (nfExternalHoursWrap) {
      const showExternalHours = kind === 'external_work_day';
      nfExternalHoursWrap.hidden = !showExternalHours;
      setSectionDisabled(nfExternalHoursWrap, !enabled || !showExternalHours);
    }
  };

  const syncNonFacilityFields = (): void => {
    if (!nfCheckbox || !nfFields) {
      return;
    }
    const enabled = nfCheckbox.checked;
    nfFields.hidden = !enabled;
    setSectionDisabled(nfFields, !enabled);
    if (enabled) {
      syncNonFacilitySubFields();
    }
  };

  if (nfCheckbox && nfFields) {
    nfCheckbox.addEventListener('change', syncNonFacilityFields);
    nfModeSelect?.addEventListener('change', syncNonFacilitySubFields);
    nfKindSelect?.addEventListener('change', syncNonFacilitySubFields);
    syncNonFacilityFields();
  }

  // Birth date hides manual Jugendlich (< 18) fallback checkbox
  const birthDateInput = root.querySelector<HTMLInputElement>('#staff-birth-date');
  const minorFallbackRow = root.querySelector<HTMLElement>('[data-minor-fallback-row]');
  const minorAutoHint = root.querySelector<HTMLElement>('[data-minor-auto-hint]');
  if (birthDateInput && minorFallbackRow) {
    const syncMinorFallback = (): void => {
      const hasBirthDate = birthDateInput.value.trim() !== '';
      minorFallbackRow.hidden = hasBirthDate;
      if (minorAutoHint) {
        minorAutoHint.hidden = !hasBirthDate;
      }
    };
    birthDateInput.addEventListener('input', syncMinorFallback);
    birthDateInput.addEventListener('change', syncMinorFallback);
    syncMinorFallback();
  }

  initOvertimeMinutesPreviews(root);

  // Default daily working-time distribution (even vs. custom_fixed vs. custom_flexible_pool)
  const weeklyHoursInput = root.querySelector<HTMLInputElement>('[data-weekly-hours-input]');
  const distModeControls = Array.from(
    root.querySelectorAll<HTMLInputElement | HTMLSelectElement>('[data-default-distribution-mode]')
  );
  const distWeekdayPanel = root.querySelector<HTMLElement>('[data-default-weekday-panel]');
  const distWeekdaySum = root.querySelector<HTMLElement>('[data-default-weekday-sum]');
  const distWeekdayInputs = Array.from(root.querySelectorAll<HTMLInputElement>('[data-default-weekday-input]'));
  const distPoolPanel = root.querySelector<HTMLElement>('[data-default-pool-panel]');
  const distPoolInput = root.querySelector<HTMLInputElement>('[data-default-pool-input]');
  const distPoolSum = root.querySelector<HTMLElement>('[data-default-pool-sum]');

  const getActiveDistributionMode = (): string => {
    for (const control of distModeControls) {
      if (control instanceof HTMLSelectElement) {
        return control.value;
      }
      if (control instanceof HTMLInputElement && control.type === 'radio' && control.checked) {
        return control.value;
      }
    }
    return 'even';
  };

  const parsePoolValues = (raw: string): number[] => {
    const trimmed = raw.trim();
    if (trimmed === '') {
      return [];
    }
    let parts = trimmed.split(/\s*;\s*|\s*,\s+|\s+/);
    if (parts.length === 1 && /^\d+(?:\.\d+)?(?:,\d+(?:\.\d+)?){2,}$/.test(parts[0] ?? '')) {
      parts = (parts[0] ?? '').split(',');
    }
    const values: number[] = [];
    for (const part of parts) {
      const cleaned = part.replace(/^[,;\s]+|[,;\s]+$/g, '');
      if (cleaned === '') {
        continue;
      }
      const parsed = Number.parseFloat(cleaned.replace(',', '.'));
      if (Number.isFinite(parsed) && parsed > 0 && parsed <= 12) {
        values.push(Math.round(parsed * 100) / 100);
      } else {
        return [];
      }
    }
    return values;
  };

  const updateDefaultWeekdaySum = (): void => {
    if (!distWeekdaySum) {
      return;
    }
    const targetWeekly = parseNumber(weeklyHoursInput?.value ?? '0');
    let sum = 0;
    for (const input of distWeekdayInputs) {
      sum += parseNumber(input.value);
    }
    const diff = Math.round((sum - targetWeekly) * 100) / 100;
    const sumFmt = sum.toFixed(2).replace('.', ',');
    const targetFmt = targetWeekly.toFixed(2).replace('.', ',');
    if (Math.abs(diff) <= 0.05) {
      distWeekdaySum.textContent = `Summe: ${sumFmt} / ${targetFmt} h (passt genau)`;
      distWeekdaySum.dataset.sumState = 'ok';
    } else {
      const sign = diff > 0 ? '+' : '';
      distWeekdaySum.textContent = `Summe: ${sumFmt} / ${targetFmt} h (Abweichung: ${sign}${diff.toFixed(2).replace('.', ',')} h)`;
      distWeekdaySum.dataset.sumState = 'mismatch';
    }
  };

  const updateDefaultPoolSum = (): void => {
    if (!distPoolSum) {
      return;
    }
    const targetWeekly = parseNumber(weeklyHoursInput?.value ?? '0');
    const values = parsePoolValues(distPoolInput?.value ?? '');
    if (values.length === 0 || values.length > 5) {
      distPoolSum.textContent = 'Bitte 1 bis 5 Tagesstunden-Pakete eingeben (z. B. 8, 8, 8, 8, 7.5).';
      distPoolSum.dataset.sumState = 'mismatch';
      return;
    }
    const sum = values.reduce((acc, value) => acc + value, 0);
    const diff = Math.round((sum - targetWeekly) * 100) / 100;
    const sumFmt = sum.toFixed(2).replace('.', ',');
    const targetFmt = targetWeekly.toFixed(2).replace('.', ',');
    if (diff >= -0.5 && diff <= 1.5) {
      if (Math.abs(diff) <= 0.05) {
        distPoolSum.textContent = `Summe (${values.length} Pakete): ${sumFmt} / ${targetFmt} h (passt genau)`;
      } else if (diff > 0) {
        distPoolSum.textContent = `Summe (${values.length} Pakete): ${sumFmt} / ${targetFmt} h (+${diff.toFixed(2).replace('.', ',')} h/Woche aufs Mehrzeitkonto)`;
      } else {
        distPoolSum.textContent = `Summe (${values.length} Pakete): ${sumFmt} / ${targetFmt} h (${diff.toFixed(2).replace('.', ',')} h/Woche vom Mehrzeitkonto)`;
      }
      distPoolSum.dataset.sumState = 'ok';
    } else {
      const sign = diff > 0 ? '+' : '';
      distPoolSum.textContent = `Summe (${values.length} Pakete): ${sumFmt} / ${targetFmt} h (Abweichung: ${sign}${diff.toFixed(2).replace('.', ',')} h ausserhalb -0,50 bis +1,50 h)`;
      distPoolSum.dataset.sumState = 'mismatch';
    }
  };

  const syncDefaultDistributionProfile = (): void => {
    if (distModeControls.length === 0) {
      return;
    }
    const mode = getActiveDistributionMode();
    const isFixed = mode === 'custom_fixed';
    const isPool = mode === 'custom_flexible_pool';

    if (distWeekdayPanel) {
      distWeekdayPanel.hidden = !isFixed;
      setSectionDisabled(distWeekdayPanel, !isFixed);
      if (isFixed) {
        updateDefaultWeekdaySum();
      }
    }

    if (distPoolPanel) {
      distPoolPanel.hidden = !isPool;
      setSectionDisabled(distPoolPanel, !isPool);
      if (isPool) {
        updateDefaultPoolSum();
      }
    }
  };

  if (distModeControls.length > 0) {
    for (const control of distModeControls) {
      control.addEventListener('change', syncDefaultDistributionProfile);
    }
    if (weeklyHoursInput) {
      weeklyHoursInput.addEventListener('input', () => {
        updateDefaultWeekdaySum();
        updateDefaultPoolSum();
      });
    }
    for (const input of distWeekdayInputs) {
      input.addEventListener('input', updateDefaultWeekdaySum);
    }
    distPoolInput?.addEventListener('input', updateDefaultPoolSum);
    syncDefaultDistributionProfile();
  }
}
