import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { resolveUnsavedDialogCopy, shouldInterceptSignatureSubmit } from '../../assets/reporting/timesheet-remarks.ts';

describe('timesheet-remarks multi-form guard (S4-11)', () => {
  it('allows single-click save-and-proceed when exactly one remarks form is dirty', () => {
    const navSingle = resolveUnsavedDialogCopy('navigation', 1);
    assert.equal(navSingle.allowSaveAndProceed, true);
    assert.notEqual(navSingle.saveLabel, '');

    const sigSingle = resolveUnsavedDialogCopy('signature', 1);
    assert.equal(sigSingle.allowSaveAndProceed, true);
    assert.notEqual(sigSingle.saveLabel, '');
  });

  it('disables single-form save-and-proceed when both official and personal remarks forms are dirty', () => {
    const navBoth = resolveUnsavedDialogCopy('navigation', 2);
    assert.equal(navBoth.allowSaveAndProceed, false);
    assert.equal(navBoth.saveLabel, '');
    assert.equal(navBoth.message.includes('beide Bereiche einzeln'), true);

    const sigBoth = resolveUnsavedDialogCopy('signature', 2);
    assert.equal(sigBoth.allowSaveAndProceed, false);
    assert.equal(sigBoth.saveLabel, '');
    assert.equal(sigBoth.message.includes('beide Bereiche einzeln'), true);

    assert.equal(shouldInterceptSignatureSubmit(true, false), true);
    assert.equal(shouldInterceptSignatureSubmit(true, true), false);
    assert.equal(shouldInterceptSignatureSubmit(false, false), false);
  });
});
