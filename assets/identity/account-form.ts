function setSectionVisible(section: HTMLElement | null, visible: boolean): void {
  if (!section) {
    return;
  }

  section.hidden = !visible;
  const controls = section.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
    'input, select, textarea'
  );
  for (const control of controls) {
    if (control.type === 'hidden') {
      continue;
    }
    if (!visible && control instanceof HTMLInputElement && control.type === 'checkbox') {
      control.checked = false;
    }
    control.disabled = !visible;
  }
}

function normalizePersonnelLocalPart(value: string): string {
  return value
    .trim()
    .toLowerCase()
    .replace(/\s+/g, '')
    .replace(/[^a-z0-9._-]/g, '')
    .replace(/^[._-]+|[._-]+$/g, '');
}

function addYearsLeapSafe(isoDate: string, years: number): string | null {
  const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(isoDate.trim());
  if (!match) {
    return null;
  }

  const baseYear = Number(match[1]);
  const month = Number(match[2]);
  const day = Number(match[3]);
  if (!Number.isInteger(baseYear) || !Number.isInteger(month) || !Number.isInteger(day)) {
    return null;
  }

  const targetYear = baseYear + years;
  const maxDayInMonth = new Date(Date.UTC(targetYear, month, 0)).getUTCDate();
  const clampedDay = Math.min(day, maxDayInMonth);

  const monthStr = String(month).padStart(2, '0');
  const dayStr = String(clampedDay).padStart(2, '0');
  return `${targetYear}-${monthStr}-${dayStr}`;
}

export function initLifecycleRetentionGroup(container: HTMLElement): void {
  const deletionInput = container.querySelector<HTMLInputElement>('[data-lifecycle-deletion-date]');
  if (!deletionInput) {
    return;
  }

  const endDateInput = container.querySelector<HTMLInputElement>('[data-lifecycle-end-date]');
  const defaultReference = (container.dataset.lifecycleDefaultReference ?? '').trim();

  const resolveReferenceDate = (): string => {
    const endDateVal = endDateInput?.value.trim() ?? '';
    if (endDateVal !== '') {
      return endDateVal;
    }
    if (defaultReference !== '') {
      return defaultReference;
    }
    const now = new Date();
    const y = now.getFullYear();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    return `${y}-${m}-${d}`;
  };

  for (const presetButton of container.querySelectorAll<HTMLButtonElement>('[data-retention-preset-years]')) {
    presetButton.addEventListener('click', () => {
      const years = Number(presetButton.dataset.retentionPresetYears ?? '');
      if (!Number.isInteger(years) || years < 1 || years > 30) {
        return;
      }

      const calculated = addYearsLeapSafe(resolveReferenceDate(), years);
      if (calculated !== null) {
        deletionInput.value = calculated;
        deletionInput.dispatchEvent(new Event('change', { bubbles: true }));
      }
    });
  }

  const clearButton = container.querySelector<HTMLButtonElement>('[data-retention-clear]');
  clearButton?.addEventListener('click', () => {
    deletionInput.value = '';
    deletionInput.dispatchEvent(new Event('change', { bubbles: true }));
  });
}

export function initAccountForm(form: HTMLFormElement): void {
  const roleSelect = form.querySelector<HTMLSelectElement>('[data-account-role]');
  if (!roleSelect) {
    return;
  }

  const carrierSection = form.querySelector<HTMLElement>('[data-role-section="carrier"]');
  const facilitySection = form.querySelector<HTMLElement>('[data-role-section="facility"]');
  const linkedStaffSection = form.querySelector<HTMLElement>('[data-role-section="linked-staff"]');
  const areasSection = form.querySelector<HTMLElement>('[data-role-section="areas"]');
  const permissionGroupSection = form.querySelector<HTMLElement>('[data-role-section="permission-group"]');
  const leitungDelegationsSection = form.querySelector<HTMLElement>('[data-role-section="leitung-delegations"]');
  const planerDelegationsSection = form.querySelector<HTMLElement>('[data-role-section="planer-delegations"]');
  const carrierDelegationsSection = form.querySelector<HTMLElement>('[data-role-section="carrier-delegations"]');
  const fictionalEmailSection = form.querySelector<HTMLElement>('[data-role-section="fictional-email"]');

  const carrierSelect = form.querySelector<HTMLSelectElement>('[data-account-carrier]');
  const facilitySelect = form.querySelector<HTMLSelectElement>('[data-account-facility]');
  const linkedStaffSelect = form.querySelector<HTMLSelectElement>('[data-account-linked-staff]');
  const permissionGroupSelect = form.querySelector<HTMLSelectElement>('[data-account-permission-group]');
  const areasList = form.querySelector<HTMLElement>('[data-account-areas-list]');

  const emailInput = form.querySelector<HTMLInputElement>('[data-account-email]');
  const fictionalPnrInput = form.querySelector<HTMLInputElement>('[data-fictional-pnr]');
  const fictionalPreview = form.querySelector<HTMLElement>('[data-fictional-preview]');
  const fictionalApplyButton = form.querySelector<HTMLButtonElement>('[data-fictional-apply]');

  const resolveActiveCarrierDomain = (): { shortCode: string; suffix: string } | null => {
    const role = roleSelect.value;
    let sourceOption: HTMLOptionElement | null = null;

    if (role === 'ROLE_CARRIER' && carrierSelect) {
      sourceOption = carrierSelect.selectedOptions[0] ?? null;
    } else if ((role === 'ROLE_LEITUNG' || role === 'ROLE_PLANER' || role === 'ROLE_MITARBEITER') && facilitySelect) {
      sourceOption = facilitySelect.selectedOptions[0] ?? null;
    }

    const shortCode = (sourceOption?.dataset.carrierShortCode ?? '').trim().toLowerCase();
    if (shortCode === '') {
      return null;
    }

    const suffix = (sourceOption?.dataset.carrierDomainSuffix ?? 'de').trim().toLowerCase() || 'de';
    return { shortCode, suffix };
  };

  const syncFictionalEmailHelper = (): void => {
    if (!fictionalEmailSection || !fictionalPnrInput || !fictionalPreview) {
      return;
    }

    const domain = resolveActiveCarrierDomain();
    if (!domain) {
      fictionalEmailSection.hidden = true;
      fictionalPnrInput.disabled = true;
      if (fictionalApplyButton) {
        fictionalApplyButton.disabled = true;
      }
      fictionalPreview.textContent = '-';
      return;
    }

    fictionalEmailSection.hidden = false;
    fictionalPnrInput.disabled = false;
    const localPart = normalizePersonnelLocalPart(fictionalPnrInput.value);
    if (localPart !== '' && !localPart.includes('..')) {
      const built = `${localPart}@${domain.shortCode}.${domain.suffix}`;
      fictionalPreview.textContent = built;
      if (fictionalApplyButton) {
        fictionalApplyButton.disabled = false;
      }
    } else {
      fictionalPreview.textContent = `[Personalnummer]@${domain.shortCode}.${domain.suffix}`;
      if (fictionalApplyButton) {
        fictionalApplyButton.disabled = true;
      }
    }
  };

  const syncPermissionGroups = (role: string): void => {
    if (!permissionGroupSelect) {
      return;
    }

    let matchingCount = 0;
    for (const option of Array.from(permissionGroupSelect.options)) {
      const targetRole = option.dataset.targetRole ?? '';
      if (targetRole === '') {
        option.hidden = false;
        option.disabled = false;
        continue;
      }

      const matches = targetRole === role;
      option.hidden = !matches;
      option.disabled = !matches;
      if (matches) {
        matchingCount += 1;
      } else if (option.selected) {
        permissionGroupSelect.value = '';
      }
    }

    setSectionVisible(permissionGroupSection, matchingCount > 0);
  };

  const syncFacilityChildren = (): void => {
    const selectedFacilityId = facilitySelect?.value ?? '';

    if (linkedStaffSelect) {
      for (const option of Array.from(linkedStaffSelect.options)) {
        const optionFacilityId = option.dataset.facilityId ?? '';
        if (optionFacilityId === '') {
          option.hidden = false;
          option.disabled = false;
          continue;
        }
        const matches = selectedFacilityId !== '' && optionFacilityId === selectedFacilityId;
        option.hidden = !matches;
        option.disabled = !matches;
        if (!matches && option.selected) {
          linkedStaffSelect.value = '';
        }
      }
    }

    if (areasList && areasSection && !areasSection.hidden) {
      let visibleAreas = 0;
      const labels = areasList.querySelectorAll<HTMLElement>('[data-area-facility-id]');
      for (const label of labels) {
        const areaFacilityId = label.dataset.areaFacilityId ?? '';
        const matches = selectedFacilityId !== '' && areaFacilityId === selectedFacilityId;
        label.hidden = !matches;
        const checkbox = label.querySelector<HTMLInputElement>('input[type="checkbox"]');
        if (checkbox) {
          if (!matches) {
            checkbox.checked = false;
          }
          checkbox.disabled = !matches;
        }
        if (matches) {
          visibleAreas += 1;
        }
      }

      areasSection.hidden = visibleAreas === 0;
    }

    syncFictionalEmailHelper();
  };

  const syncByRole = (): void => {
    const role = roleSelect.value;
    const isCarrier = role === 'ROLE_CARRIER';
    const isLeitung = role === 'ROLE_LEITUNG';
    const isFacilityRole = isLeitung || role === 'ROLE_PLANER' || role === 'ROLE_MITARBEITER';
    const isPlaner = role === 'ROLE_PLANER';

    setSectionVisible(carrierSection, isCarrier);
    setSectionVisible(facilitySection, isFacilityRole);
    setSectionVisible(linkedStaffSection, isFacilityRole);
    setSectionVisible(areasSection, isPlaner);
    setSectionVisible(leitungDelegationsSection, isLeitung);
    setSectionVisible(planerDelegationsSection, isPlaner);
    setSectionVisible(carrierDelegationsSection, isCarrier);

    syncPermissionGroups(role);
    syncFacilityChildren();
  };

  roleSelect.addEventListener('change', syncByRole);
  carrierSelect?.addEventListener('change', syncFictionalEmailHelper);
  facilitySelect?.addEventListener('change', syncFacilityChildren);

  linkedStaffSelect?.addEventListener('change', () => {
    if (!fictionalPnrInput) {
      return;
    }
    const selectedOption = linkedStaffSelect.selectedOptions[0];
    const personnelNumber = (selectedOption?.dataset.personnelNumber ?? '').trim();
    if (personnelNumber !== '') {
      fictionalPnrInput.value = personnelNumber;
      syncFictionalEmailHelper();
    }
  });

  const applyFictionalEmail = (): void => {
    if (!emailInput || !fictionalPnrInput) {
      return;
    }
    const domain = resolveActiveCarrierDomain();
    const localPart = normalizePersonnelLocalPart(fictionalPnrInput.value);
    if (!domain || localPart === '' || localPart.includes('..')) {
      return;
    }
    emailInput.value = `${localPart}@${domain.shortCode}.${domain.suffix}`;
    emailInput.dispatchEvent(new Event('input', { bubbles: true }));
    emailInput.focus();
  };

  fictionalPnrInput?.addEventListener('input', syncFictionalEmailHelper);
  fictionalPnrInput?.addEventListener('keydown', (event: KeyboardEvent) => {
    if (event.key === 'Enter') {
      event.preventDefault();
      applyFictionalEmail();
    }
  });

  fictionalApplyButton?.addEventListener('click', applyFictionalEmail);

  syncByRole();
}
