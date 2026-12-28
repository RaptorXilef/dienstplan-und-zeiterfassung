export interface AccountRoleVisibility {
  showCarrierSection: boolean;
  showRegionalCarrierLocked: boolean;
  showRegionalFacilitiesSection: boolean;
  showFacilitySection: boolean;
  showLinkedStaffSection: boolean;
  showAreasSection: boolean;
  showLeitungDelegations: boolean;
  showPlanerDelegations: boolean;
  showCarrierDelegations: boolean;
  showRegionalLeadDelegations: boolean;
}

export function resolveAccountRoleVisibility(role: string, hasCarrierSelect: boolean): AccountRoleVisibility {
  const isCarrier = role === 'ROLE_CARRIER';
  const isRegionalLead = role === 'ROLE_REGIONAL_LEAD';
  const isLeitung = role === 'ROLE_LEITUNG';
  const isPlaner = role === 'ROLE_PLANER';
  const isMitarbeiter = role === 'ROLE_MITARBEITER';
  const isAdmin = role === 'ROLE_ADMIN' || role === 'ROLE_SUPER_ADMIN';
  const isFacilityRole = isLeitung || isPlaner || isMitarbeiter;

  return {
    showCarrierSection: isCarrier || (isRegionalLead && hasCarrierSelect),
    showRegionalCarrierLocked: isRegionalLead && !hasCarrierSelect,
    showRegionalFacilitiesSection: isRegionalLead,
    showFacilitySection: isFacilityRole,
    showLinkedStaffSection: isFacilityRole || isRegionalLead || isCarrier || isAdmin,
    showAreasSection: isPlaner,
    showLeitungDelegations: isLeitung,
    showPlanerDelegations: isPlaner,
    showCarrierDelegations: isCarrier,
    showRegionalLeadDelegations: isRegionalLead,
  };
}

/**
 * Determines whether a staff option is eligible for linked_staff_id under the selected role & scope.
 * Enforces strict same-carrier isolation on the UI side (mirrored fail-closed in StaffLinkScopeValidator).
 */
export function matchesLinkedStaffOption(
  role: string,
  optionFacilityId: string,
  optionCarrierId: string,
  selectedFacilityId: string,
  selectedFacilityCarrierId: string,
  selectedCarrierId: string | null
): boolean {
  const normalizedOptionFacility = optionFacilityId.trim();
  if (normalizedOptionFacility === '') {
    return true;
  }

  const normalizedOptionCarrier = optionCarrierId.trim();

  if (role === 'ROLE_ADMIN' || role === 'ROLE_SUPER_ADMIN') {
    return true;
  }

  if (role === 'ROLE_CARRIER' || role === 'ROLE_REGIONAL_LEAD') {
    if (normalizedOptionCarrier === '') {
      return false;
    }
    if (selectedCarrierId === null) {
      return true;
    }
    return selectedCarrierId.trim() !== '' && normalizedOptionCarrier === selectedCarrierId.trim();
  }

  if (role === 'ROLE_LEITUNG') {
    if (selectedFacilityId !== '' && normalizedOptionFacility === selectedFacilityId) {
      return true;
    }
    return selectedFacilityCarrierId !== '' && normalizedOptionCarrier === selectedFacilityCarrierId;
  }

  return selectedFacilityId !== '' && normalizedOptionFacility === selectedFacilityId;
}

/**
 * Determines whether a facility checkbox should be shown in the RegionalLead multi-select.
 * When `selectedCarrierId` is null (carrier-locked mode for ROLE_CARRIER), all facilities
 * rendered by the server already belong to the actor's carrier and only carrier-bound entries match.
 */
export function matchesRegionalFacilityFilter(facilityCarrierId: string, selectedCarrierId: string | null): boolean {
  const normalizedFacilityCarrier = facilityCarrierId.trim();
  if (normalizedFacilityCarrier === '') {
    return false;
  }

  if (selectedCarrierId === null) {
    return true;
  }

  const normalizedSelected = selectedCarrierId.trim();
  return normalizedSelected !== '' && normalizedFacilityCarrier === normalizedSelected;
}
