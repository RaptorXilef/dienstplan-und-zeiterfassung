import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  matchesRegionalFacilityFilter,
  resolveAccountRoleVisibility,
} from '../../assets/identity/account-role-visibility.ts';

describe('account-role-visibility pure logic', () => {
  describe('resolveAccountRoleVisibility', () => {
    it('shows carrier select, regional facilities, and regional delegations for ROLE_REGIONAL_LEAD when carrier select is present (Admin/SuperAdmin)', () => {
      const vis = resolveAccountRoleVisibility('ROLE_REGIONAL_LEAD', true);
      assert.equal(vis.showCarrierSection, true);
      assert.equal(vis.showRegionalCarrierLocked, false);
      assert.equal(vis.showRegionalFacilitiesSection, true);
      assert.equal(vis.showRegionalLeadDelegations, true);
      assert.equal(vis.showFacilitySection, false);
      assert.equal(vis.showLinkedStaffSection, false);
      assert.equal(vis.showAreasSection, false);
      assert.equal(vis.showLeitungDelegations, false);
      assert.equal(vis.showPlanerDelegations, false);
      assert.equal(vis.showCarrierDelegations, false);
    });

    it('shows locked carrier hint instead of carrier select for ROLE_REGIONAL_LEAD when carrier select is absent (ROLE_CARRIER actor)', () => {
      const vis = resolveAccountRoleVisibility('ROLE_REGIONAL_LEAD', false);
      assert.equal(vis.showCarrierSection, false);
      assert.equal(vis.showRegionalCarrierLocked, true);
      assert.equal(vis.showRegionalFacilitiesSection, true);
      assert.equal(vis.showRegionalLeadDelegations, true);
      assert.equal(vis.showFacilitySection, false);
    });

    it('keeps ROLE_CARRIER, ROLE_LEITUNG, ROLE_PLANER, ROLE_MITARBEITER, and ROLE_ADMIN sections cleanly separated', () => {
      const carrier = resolveAccountRoleVisibility('ROLE_CARRIER', true);
      assert.equal(carrier.showCarrierSection, true);
      assert.equal(carrier.showCarrierDelegations, true);
      assert.equal(carrier.showRegionalFacilitiesSection, false);
      assert.equal(carrier.showRegionalLeadDelegations, false);

      const planer = resolveAccountRoleVisibility('ROLE_PLANER', true);
      assert.equal(planer.showFacilitySection, true);
      assert.equal(planer.showLinkedStaffSection, true);
      assert.equal(planer.showAreasSection, true);
      assert.equal(planer.showPlanerDelegations, true);
      assert.equal(planer.showRegionalFacilitiesSection, false);

      const admin = resolveAccountRoleVisibility('ROLE_ADMIN', true);
      assert.equal(admin.showCarrierSection, false);
      assert.equal(admin.showFacilitySection, false);
      assert.equal(admin.showRegionalFacilitiesSection, false);
    });
  });

  describe('matchesRegionalFacilityFilter', () => {
    it('matches only facilities belonging to selected carrier when carrier select is present', () => {
      assert.equal(matchesRegionalFacilityFilter('carrier-1', 'carrier-1'), true);
      assert.equal(matchesRegionalFacilityFilter('carrier-2', 'carrier-1'), false);
      assert.equal(matchesRegionalFacilityFilter('', 'carrier-1'), false);
      assert.equal(matchesRegionalFacilityFilter('carrier-1', ''), false);
    });

    it('matches all carrier-bound facilities when in carrier-locked mode (selectedCarrierId is null)', () => {
      assert.equal(matchesRegionalFacilityFilter('carrier-1', null), true);
      assert.equal(matchesRegionalFacilityFilter('', null), false);
      assert.equal(matchesRegionalFacilityFilter('   ', null), false);
    });
  });
});
