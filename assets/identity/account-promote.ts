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
    if (!keepRadio || !detachRadio) {
      return;
    }

    const selectedRole = roleSelect.value;
    if (selectedRole === 'ROLE_LEITUNG' && facilitySelect) {
      const sameFacility = currentFacilityId !== '' && facilitySelect.value === currentFacilityId;
      const selectedOption = facilitySelect.selectedOptions[0] ?? null;
      const targetCarrierId = (selectedOption?.dataset.carrierId ?? '').trim();
      const sameCarrier = fixedCarrierId !== '' && targetCarrierId !== '' && targetCarrierId === fixedCarrierId;
      const canKeep = sameFacility || sameCarrier;
      keepRadio.disabled = !canKeep;
      if (!canKeep && keepRadio.checked) {
        detachRadio.checked = true;
      }
      return;
    }

    if (selectedRole === 'ROLE_REGIONAL_LEAD' || selectedRole === 'ROLE_CARRIER') {
      const activeCarrierId = carrierSelect ? carrierSelect.value.trim() : fixedCarrierId.trim();
      const canKeep = fixedCarrierId !== '' && activeCarrierId === fixedCarrierId;
      keepRadio.disabled = !canKeep;
      if (!canKeep && keepRadio.checked) {
        detachRadio.checked = true;
      }
      return;
    }

    keepRadio.disabled = false;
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
      staffLinkSection.hidden = !(isLeitung || isRegional || isCarrier);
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
  carrierSelect?.addEventListener('change', () => {
    filterRegionalFacilities();
    syncStaffLinkConstraint();
  });
  facilitySelect?.addEventListener('change', syncStaffLinkConstraint);
  syncVisibility();
}
