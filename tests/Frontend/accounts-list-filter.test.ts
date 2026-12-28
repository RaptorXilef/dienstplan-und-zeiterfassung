import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { matchesAccountsListFilter } from '../../assets/identity/accounts-list-filter.ts';

describe('accounts-list-filter pure logic', () => {
  const leitungRow = {
    searchHaystack: 'clara leitung clara@kita-nord.de',
    role: 'ROLE_LEITUNG',
    facilityIds: ['fac-nord'],
    status: 'active' as const,
    mfa: 'active' as const,
  };

  const regionalRow = {
    searchHaystack: 'bernd regional bernd@traeger.de',
    role: 'ROLE_REGIONAL_LEAD',
    facilityIds: ['fac-nord', 'fac-sued'],
    status: 'active' as const,
    mfa: 'pending' as const,
  };

  const inactiveStaffRow = {
    searchHaystack: 'jana mitarbeiter jana@kita-sued.de',
    role: 'ROLE_MITARBEITER',
    facilityIds: ['fac-sued'],
    status: 'inactive' as const,
    mfa: 'off' as const,
  };

  const defaultQuery = {
    search: '',
    role: '',
    facilityId: '',
    status: 'all' as const,
    mfa: 'all' as const,
  };

  it('matches all rows with empty filter', () => {
    assert.equal(matchesAccountsListFilter(leitungRow, defaultQuery), true);
    assert.equal(matchesAccountsListFilter(regionalRow, defaultQuery), true);
    assert.equal(matchesAccountsListFilter(inactiveStaffRow, defaultQuery), true);
  });

  it('filters by name and email case-insensitively', () => {
    assert.equal(matchesAccountsListFilter(leitungRow, { ...defaultQuery, search: 'CLARA@KITA' }), true);
    assert.equal(matchesAccountsListFilter(regionalRow, { ...defaultQuery, search: 'CLARA@KITA' }), false);
  });

  it('filters by role, facility (including multi-facility regional leads), status, and MFA', () => {
    assert.equal(matchesAccountsListFilter(regionalRow, { ...defaultQuery, facilityId: 'fac-sued' }), true);
    assert.equal(matchesAccountsListFilter(leitungRow, { ...defaultQuery, facilityId: 'fac-sued' }), false);
    assert.equal(matchesAccountsListFilter(regionalRow, { ...defaultQuery, role: 'ROLE_REGIONAL_LEAD' }), true);
    assert.equal(matchesAccountsListFilter(inactiveStaffRow, { ...defaultQuery, status: 'inactive' }), true);
    assert.equal(matchesAccountsListFilter(leitungRow, { ...defaultQuery, status: 'inactive' }), false);
    assert.equal(matchesAccountsListFilter(leitungRow, { ...defaultQuery, mfa: 'active' }), true);
    assert.equal(matchesAccountsListFilter(regionalRow, { ...defaultQuery, mfa: 'open' }), true);
    assert.equal(matchesAccountsListFilter(inactiveStaffRow, { ...defaultQuery, mfa: 'open' }), true);
    assert.equal(matchesAccountsListFilter(leitungRow, { ...defaultQuery, mfa: 'open' }), false);
  });
});
