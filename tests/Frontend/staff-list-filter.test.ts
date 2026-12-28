import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { formatMinutesAsHoursMinutes } from '../../assets/staff/overtime-format.ts';
import { matchesStaffListFilter } from '../../assets/staff/staff-list-filter.ts';

describe('staff-list-filter pure logic', () => {
  const anna = {
    searchHaystack: 'anna muster am p-101',
    areaId: 'area-krippe',
    isActive: true,
  };
  const klaus = {
    searchHaystack: 'klaus beispiel kb p-202',
    areaId: 'area-hort',
    isActive: false,
  };

  it('matches all rows with default empty filter', () => {
    const query = { search: '', areaId: '', status: 'all' as const };
    assert.equal(matchesStaffListFilter(anna, query), true);
    assert.equal(matchesStaffListFilter(klaus, query), true);
  });

  it('filters by search term case-insensitively across name, short name, and personnel number', () => {
    assert.equal(matchesStaffListFilter(anna, { search: 'P-101', areaId: '', status: 'all' }), true);
    assert.equal(matchesStaffListFilter(klaus, { search: 'P-101', areaId: '', status: 'all' }), false);
    assert.equal(matchesStaffListFilter(klaus, { search: '  BEISPIEL ', areaId: '', status: 'all' }), true);
  });

  it('filters by area and active/inactive status', () => {
    assert.equal(matchesStaffListFilter(anna, { search: '', areaId: 'area-krippe', status: 'active' }), true);
    assert.equal(matchesStaffListFilter(anna, { search: '', areaId: 'area-hort', status: 'active' }), false);
    assert.equal(matchesStaffListFilter(klaus, { search: '', areaId: '', status: 'active' }), false);
    assert.equal(matchesStaffListFilter(klaus, { search: '', areaId: 'area-hort', status: 'inactive' }), true);
  });
});

describe('overtime-format pure logic', () => {
  it('formats signed minutes cleanly as h:mm h', () => {
    assert.equal(formatMinutesAsHoursMinutes('0'), '0:00 h');
    assert.equal(formatMinutesAsHoursMinutes('120'), '+2:00 h');
    assert.equal(formatMinutesAsHoursMinutes('75'), '+1:15 h');
    assert.equal(formatMinutesAsHoursMinutes('-90'), '-1:30 h');
    assert.equal(formatMinutesAsHoursMinutes('  -5 '), '-0:05 h');
    assert.equal(formatMinutesAsHoursMinutes(''), null);
    assert.equal(formatMinutesAsHoursMinutes('abc'), null);
  });
});
