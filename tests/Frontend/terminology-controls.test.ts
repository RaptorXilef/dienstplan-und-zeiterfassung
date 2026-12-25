import assert from 'node:assert/strict';
import test from 'node:test';
import {
  DEFAULT_TERMINOLOGY_VALUES,
  EMPTY_TERMINOLOGY_VALUES,
  extractPresetValues,
  formatTerminologyPreview,
} from '../../assets/facility/terminology-controls.ts';

test('extractPresetValues trims dataset attributes cleanly', () => {
  const result = extractPresetValues({
    termOrgSingular: ' Unternehmen ',
    termOrgPlural: 'Unternehmen',
    termRegionSingular: ' Bezirk',
    termRegionPlural: 'Bezirke ',
    termUnitSingular: 'Heizwerk',
    termUnitPlural: 'Heizwerke',
  });

  assert.deepEqual(result, {
    orgSingular: 'Unternehmen',
    orgPlural: 'Unternehmen',
    regionSingular: 'Bezirk',
    regionPlural: 'Bezirke',
    unitSingular: 'Heizwerk',
    unitPlural: 'Heizwerke',
  });
});

test('extractPresetValues defaults missing keys to empty strings', () => {
  assert.deepEqual(extractPresetValues({}), EMPTY_TERMINOLOGY_VALUES);
});

test('formatTerminologyPreview falls back to defaults for blank levels', () => {
  assert.equal(
    formatTerminologyPreview(EMPTY_TERMINOLOGY_VALUES),
    `${DEFAULT_TERMINOLOGY_VALUES.orgSingular} / ${DEFAULT_TERMINOLOGY_VALUES.regionSingular} / ${DEFAULT_TERMINOLOGY_VALUES.unitSingular}`
  );

  assert.equal(
    formatTerminologyPreview({
      orgSingular: 'Firma',
      orgPlural: 'Firmen',
      regionSingular: '',
      regionPlural: '',
      unitSingular: 'Filiale',
      unitPlural: 'Filialen',
    }),
    'Firma / Regionalbuero / Filiale'
  );
});
