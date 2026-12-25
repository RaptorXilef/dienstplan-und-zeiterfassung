export function initAccountPromoteForm(form: HTMLFormElement): void {
  const roleSelect = form.querySelector<HTMLSelectElement>('[data-promote-role]');
  const carrierSelect = form.querySelector<HTMLSelectElement>('[data-promote-carrier]');
  const facilitySection = form.querySelector<HTMLElement>('[data-promote-section="facility"]');
  const staffLinkSection = form.querySelector<HTMLElement>('[data-promote-section="staff-link"]');
  const carrierSection = form.querySelector<HTMLElement>('[data-promote-section="carrier"]');
  const regionalSection = form.querySelector<HTMLElement>('[data-promote-section="regional-facilities"]');
  const regionalList = form.querySelector<HTMLElement>('[data-promote-regional-list]');
  const regionalEmpty = form.querySelector<HTMLElement>('[data-promote-regional-empty]');
  const facilitySelect = form.querySelector<HTMLSelectElement>('[data-promote-facility]');
  const keepRadio = form.querySelector<HTMLInputElement>('[data-promote-staff-link-keep]');
  const detachRadio = form.querySelector<HTMLInputElement>('[data-promote-staff-link-detach]');
  const currentFacilityId = form.dataset.currentFacilityId ?? '';
  const fixedCarrierId = form.dataset.fixedCarrierId ?? '';

  if (!roleSelect) {
    return;
  }

  const filterRegionalFacilities = (): void => {
    if (!regionalList) {
      return;
    }

    const activeCarrierId = carrierSelect ? carrierSelect.value : fixedCarrierId;
    let visibleCount = 0;
    for (const label of regionalList.querySelectorAll<HTMLElement>('[data-promote-regional-carrier-id]')) {
      const itemCarrierId = label.dataset.promoteRegionalCarrierId ?? '';
      const matches = activeCarrierId !== '' && itemCarrierId === activeCarrierId;
      label.hidden = !matches;
      const checkbox = label.querySelector<HTMLInputElement>('input[type="checkbox"]');
      if (checkbox) {
        checkbox.disabled = !matches;
        if (!matches) {
          checkbox.checked = false;
        }
      }
      if (matches) {
        visibleCount += 1;
      }
    }

    if (regionalEmpty) {
      regionalEmpty.hidden = visibleCount > 0;
    }
  };

  const syncStaffLinkConstraint = (): void => {
    if (!keepRadio || !detachRadio || !facilitySelect) {
      return;
    }

    const sameFacility = currentFacilityId !== '' && facilitySelect.value === currentFacilityId;
    keepRadio.disabled = !sameFacility;
    if (!sameFacility && keepRadio.checked) {
      detachRadio.checked = true;
    }
  };

  const syncVisibility = (): void => {
    const selectedRole = roleSelect.value;
    const isLeitung = selectedRole === 'ROLE_LEITUNG';
    const isRegional = selectedRole === 'ROLE_REGIONAL_LEAD';
    const isCarrier = selectedRole === 'ROLE_CARRIER';

    if (facilitySection) {
      facilitySection.hidden = !isLeitung;
    }
    if (staffLinkSection) {
      staffLinkSection.hidden = !isLeitung;
    }
    if (carrierSection) {
      carrierSection.hidden = !(isRegional || isCarrier);
    }
    if (regionalSection) {
      regionalSection.hidden = !isRegional;
    }

    syncStaffLinkConstraint();
    if (isRegional) {
      filterRegionalFacilities();
    }
  };

  roleSelect.addEventListener('change', syncVisibility);
  carrierSelect?.addEventListener('change', filterRegionalFacilities);
  facilitySelect?.addEventListener('change', syncStaffLinkConstraint);
  syncVisibility();
}
