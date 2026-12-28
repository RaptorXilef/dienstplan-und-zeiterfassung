import assert from 'node:assert/strict';
import test from 'node:test';
import {
  applyGroupSelection,
  type FilterCheckboxLike,
  isFunctionsFilterDirty,
} from '../../assets/reporting/functions-filter.ts';

test('applyGroupSelection checks all unchecked boxes and counts mutations', () => {
  const boxes: FilterCheckboxLike[] = [{ checked: false }, { checked: true }, { checked: false }];

  const changed = applyGroupSelection(boxes, true);

  assert.equal(changed, 2);
  assert.deepEqual(
    boxes.map((box) => box.checked),
    [true, true, true]
  );
});

test('applyGroupSelection unchecks all checked boxes and returns 0 when already cleared', () => {
  const boxes: FilterCheckboxLike[] = [{ checked: true }, { checked: true }];

  assert.equal(applyGroupSelection(boxes, false), 2);
  assert.deepEqual(
    boxes.map((box) => box.checked),
    [false, false]
  );
  assert.equal(applyGroupSelection(boxes, false), 0);
});

test('applyGroupSelection handles empty checkbox lists safely', () => {
  assert.equal(applyGroupSelection([], true), 0);
  assert.equal(applyGroupSelection([], false), 0);
});

test('isFunctionsFilterDirty detects checkbox changes and returns false when restored', () => {
  const initial = [true, false, true];
  assert.equal(isFunctionsFilterDirty(initial, [true, false, true]), false);
  assert.equal(isFunctionsFilterDirty(initial, [true, true, true]), true);
  assert.equal(isFunctionsFilterDirty(initial, [true, false]), true);
});
