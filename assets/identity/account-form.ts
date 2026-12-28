import {
  matchesLinkedStaffOption,
  matchesRegionalFacilityFilter,
  resolveAccountRoleVisibility,
} from './account-role-visibility.ts';
import {
  buildFictionalEmailSuggestion,
  normalizeLoginLocalPart,
  resolveFictionalLoginDomain,
  wirePasswordFieldHelpers,
} from './email-mode-helper.ts';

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

  wirePasswordFieldHelpers(form);

  const carrierSection = form.querySelector<HTMLElement>('[data-role-section="carrier"]');
  const regionalCarrierLockedSection = form.querySelector<HTMLElement>('[data-role-section="regional-carrier-locked"]');
  const regionalFacilitiesSection = form.querySelector<HTMLElement>('[data-role-section="regional-facilities"]');
  const facilitySection = form.querySelector<HTMLElement>('[data-role-section="facility"]');
  const linkedStaffSection = form.querySelector<HTMLElement>('[data-role-section="linked-staff"]');
  const areasSection = form.querySelector<HTMLElement>('[data-role-section="areas"]');
  const permissionGroupSection = form.querySelector<HTMLElement>('[data-role-section="permission-group"]');
  const leitungDelegationsSection = form.querySelector<HTMLElement>('[data-role-section="leitung-delegations"]');
  const planerDelegationsSection = form.querySelector<HTMLElement>('[data-role-section="planer-delegations"]');
  const carrierDelegationsSection = form.querySelector<HTMLElement>('[data-role-section="carrier-delegations"]');
  const regionalLeadDelegationsSection = form.querySelector<HTMLElement>(
    '[data-role-section="regional-lead-delegations"]'
  );
  const fictionalEmailSection = form.querySelector<HTMLElement>('[data-fictional-email-helper]');

  const carrierSelect = form.querySelector<HTMLSelectElement>('[data-account-carrier]');
  const facilitySelect = form.querySelector<HTMLSelectElement>('[data-account-facility]');
  const linkedStaffSelect = form.querySelector<HTMLSelectElement>('[data-account-linked-staff]');
  const permissionGroupSelect = form.querySelector<HTMLSelectElement>('[data-account-permission-group]');
  const areasList = form.querySelector<HTMLElement>('[data-account-areas-list]');
  const regionalFacilitiesList = form.querySelector<HTMLElement>('[data-account-regional-facilities-list]');
  const regionalFacilitiesEmptyHint = form.querySelector<HTMLElement>('[data-account-regional-facilities-empty]');

  const emailInput = form.querySelector<HTMLInputElement>('[data-account-email]');
  const displayNameInput = form.querySelector<HTMLInputElement>('input[name="display_name"]');
  const emailModeRadios = Array.from(form.querySelectorAll<HTMLInputElement>('input[name="email_mode"]'));
  const emailModeHint = form.querySelector<HTMLElement>('[data-email-mode-hint]');
  const fictionalPnrInput = form.querySelector<HTMLInputElement>('[data-fictional-pnr]');
  const fictionalPreview = form.querySelector<HTMLElement>('[data-fictional-preview]');
  const fictionalApplyButton = form.querySelector<HTMLButtonElement>('[data-fictional-apply]');

  const resolveActiveCarrierInfo = (): { shortCode: string; suffix: string } => {
    const role = roleSelect.value;
    let sourceElement: HTMLElement | null = null;

    if ((role === 'ROLE_CARRIER' || role === 'ROLE_REGIONAL_LEAD') && carrierSelect) {
      sourceElement = carrierSelect.selectedOptions[0] ?? null;
    } else if (role === 'ROLE_REGIONAL_LEAD' && regionalCarrierLockedSection) {
      sourceElement = regionalCarrierLockedSection;
    } else if ((role === 'ROLE_LEITUNG' || role === 'ROLE_PLANER' || role === 'ROLE_MITARBEITER') && facilitySelect) {
      sourceElement = facilitySelect.selectedOptions[0] ?? null;
    }

    const shortCode = (sourceElement?.dataset.carrierShortCode ?? '').trim().toLowerCase();
    const suffix = (sourceElement?.dataset.carrierDomainSuffix ?? 'de').trim().toLowerCase() || 'de';
    return { shortCode, suffix };
  };

  const isFictionalModeSelected = (): boolean => {
    const checked = emailModeRadios.find((radio) => radio.checked);
    return checked?.value === 'fictional';
  };

  const syncFictionalEmailHelper = (): void => {
    const fictionalMode = isFictionalModeSelected();

    if (emailModeHint) {
      emailModeHint.textContent = fictionalMode
        ? 'Reiner Anmeldename ohne E-Mail-Postfach. Es werden niemals E-Mails versendet; In-App-Benachrichtigungen in der Glocke bleiben aktiv.'
        : 'Eindeutiger Anmeldename beim Login sowie Zieladresse fuer Benachrichtigungen und Passwort-Reset (bei aktiviertem E-Mail-Ausgang).';
    }

    if (!fictionalEmailSection || !fictionalPnrInput || !fictionalPreview) {
      return;
    }

    if (!fictionalMode) {
      fictionalEmailSection.hidden = true;
      fictionalPnrInput.disabled = true;
      if (fictionalApplyButton) {
        fictionalApplyButton.disabled = true;
      }
      return;
    }

    fictionalEmailSection.hidden = false;
    fictionalPnrInput.disabled = false;

    const { shortCode, suffix } = resolveActiveCarrierInfo();
    const domain = resolveFictionalLoginDomain(shortCode, suffix, 'einrichtung.local');
    const typedLocal = normalizeLoginLocalPart(fictionalPnrInput.value);
    const nameFallback = normalizeLoginLocalPart(displayNameInput?.value ?? '');

    if (typedLocal !== '') {
      fictionalPreview.textContent = `${typedLocal}@${domain}`;
      if (fictionalApplyButton) {
        fictionalApplyButton.disabled = false;
      }
    } else if (nameFallback !== '') {
      fictionalPreview.textContent = `${nameFallback}@${domain}`;
      if (fictionalApplyButton) {
        fictionalApplyButton.disabled = false;
      }
    } else {
      fictionalPreview.textContent = `[Personalnummer oder Name]@${domain}`;
      if (fictionalApplyButton) {
        fictionalApplyButton.disabled = false;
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
    const role = roleSelect.value;
    const selectedFacilityId = facilitySelect?.value ?? '';
    const selectedFacilityOption = facilitySelect?.selectedOptions[0] ?? null;
    const selectedFacilityCarrierId = (selectedFacilityOption?.dataset.carrierId ?? '').trim();
    const selectedCarrierId = carrierSelect ? carrierSelect.value : null;

    if (linkedStaffSelect) {
      for (const option of Array.from(linkedStaffSelect.options)) {
        const optionFacilityId = option.dataset.facilityId ?? '';
        const optionCarrierId = option.dataset.carrierId ?? '';
        if (optionFacilityId === '') {
          option.hidden = false;
          option.disabled = false;
          continue;
        }
        const matches = matchesLinkedStaffOption(
          role,
          optionFacilityId,
          optionCarrierId,
          selectedFacilityId,
          selectedFacilityCarrierId,
          selectedCarrierId
        );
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

  const syncRegionalFacilities = (): void => {
    if (!regionalFacilitiesList || !regionalFacilitiesSection || regionalFacilitiesSection.hidden) {
      return;
    }

    const selectedCarrierId = carrierSelect ? carrierSelect.value : null;
    const labels = regionalFacilitiesList.querySelectorAll<HTMLElement>('[data-regional-facility-carrier-id]');
    let visibleCount = 0;

    for (const label of labels) {
      const facilityCarrierId = label.dataset.regionalFacilityCarrierId ?? '';
      const matches = matchesRegionalFacilityFilter(facilityCarrierId, selectedCarrierId);
      label.hidden = !matches;
      const checkbox = label.querySelector<HTMLInputElement>('input[type="checkbox"]');
      if (checkbox) {
        if (!matches) {
          checkbox.checked = false;
        }
        checkbox.disabled = !matches;
      }
      if (matches) {
        visibleCount += 1;
      }
    }

    if (regionalFacilitiesEmptyHint) {
      regionalFacilitiesEmptyHint.hidden = visibleCount > 0;
    }
  };

  const syncByRole = (): void => {
    const role = roleSelect.value;
    const visibility = resolveAccountRoleVisibility(role, carrierSelect !== null);

    setSectionVisible(carrierSection, visibility.showCarrierSection);
    setSectionVisible(regionalCarrierLockedSection, visibility.showRegionalCarrierLocked);
    setSectionVisible(regionalFacilitiesSection, visibility.showRegionalFacilitiesSection);
    setSectionVisible(facilitySection, visibility.showFacilitySection);
    setSectionVisible(linkedStaffSection, visibility.showLinkedStaffSection);
    setSectionVisible(areasSection, visibility.showAreasSection);
    setSectionVisible(leitungDelegationsSection, visibility.showLeitungDelegations);
    setSectionVisible(planerDelegationsSection, visibility.showPlanerDelegations);
    setSectionVisible(carrierDelegationsSection, visibility.showCarrierDelegations);
    setSectionVisible(regionalLeadDelegationsSection, visibility.showRegionalLeadDelegations);

    syncPermissionGroups(role);
    syncRegionalFacilities();
    syncFacilityChildren();
  };

  roleSelect.addEventListener('change', syncByRole);
  carrierSelect?.addEventListener('change', () => {
    syncRegionalFacilities();
    syncFacilityChildren();
  });
  facilitySelect?.addEventListener('change', syncFacilityChildren);
  displayNameInput?.addEventListener('input', syncFictionalEmailHelper);

  for (const radio of emailModeRadios) {
    radio.addEventListener('change', syncFictionalEmailHelper);
  }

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
    if (!emailInput) {
      return;
    }
    const { shortCode, suffix } = resolveActiveCarrierInfo();
    emailInput.value = buildFictionalEmailSuggestion({
      personnelNumber: fictionalPnrInput?.value ?? '',
      displayName: displayNameInput?.value ?? '',
      carrierShortCode: shortCode,
      carrierDomainSuffix: suffix,
      fallbackDomain: 'einrichtung.local',
    });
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
