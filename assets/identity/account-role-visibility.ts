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
  const isFacilityRole = isLeitung || isPlaner || role === 'ROLE_MITARBEITER';

  return {
    showCarrierSection: isCarrier || (isRegionalLead && hasCarrierSelect),
    showRegionalCarrierLocked: isRegionalLead && !hasCarrierSelect,
    showRegionalFacilitiesSection: isRegionalLead,
    showFacilitySection: isFacilityRole,
    showLinkedStaffSection: isFacilityRole,
    showAreasSection: isPlaner,
    showLeitungDelegations: isLeitung,
    showPlanerDelegations: isPlaner,
    showCarrierDelegations: isCarrier,
    showRegionalLeadDelegations: isRegionalLead,
  };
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
