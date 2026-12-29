import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  resolveKioskPinInputMode,
  shouldDisableNewPinFields,
  shouldFocusKioskPinInput,
  shouldHideKioskKeypad,
  shouldShowKioskPwaHelpTrigger,
} from '../../assets/identity/kiosk-login.ts';

describe('kiosk-login pure logic', () => {
  it('resolves PIN inputmode and autofocus for touch vs fine pointer and manual keyboard toggle', () => {
    assert.equal(resolveKioskPinInputMode(false, false), 'none');
    assert.equal(resolveKioskPinInputMode(true, false), 'numeric');
    assert.equal(resolveKioskPinInputMode(false, true), 'numeric');

    assert.equal(shouldFocusKioskPinInput(false, false), false);
    assert.equal(shouldFocusKioskPinInput(true, false), true);
    assert.equal(shouldFocusKioskPinInput(false, true), true);
    assert.equal(shouldDisableNewPinFields(true), true);
    assert.equal(shouldDisableNewPinFields(false), false);
  });

  it('hides the on-screen numeric keypad when manual keyboard mode is toggled on and restores it when toggled off (K-01)', () => {
    assert.equal(shouldHideKioskKeypad(false), false);
    assert.equal(shouldHideKioskKeypad(true), true);
  });

  it('shows PWA help trigger in header only when not in standalone mode and no native install prompt is active', () => {
    assert.equal(shouldShowKioskPwaHelpTrigger(false, false), true);
    assert.equal(shouldShowKioskPwaHelpTrigger(true, false), false);
    assert.equal(shouldShowKioskPwaHelpTrigger(false, true), false);
    assert.equal(shouldShowKioskPwaHelpTrigger(true, true), false);
  });
});
