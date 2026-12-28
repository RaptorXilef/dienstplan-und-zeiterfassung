import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { isMailSettingsDirty, shouldShowCustomCronSecretRow } from '../../assets/notifications/mail-settings.ts';

describe('mail-settings pure helpers', () => {
  it('hides custom cron secret row when disabled and no stored secret exists', () => {
    assert.equal(shouldShowCustomCronSecretRow(false, false), false);
    assert.equal(shouldShowCustomCronSecretRow(true, false), true);
    assert.equal(shouldShowCustomCronSecretRow(false, true), true);
    assert.equal(shouldShowCustomCronSecretRow(true, true), true);
  });

  it('detects unsaved mail settings edits before test mail send', () => {
    const baseline = '[["driver","smtp"],["smtp_host","smtp.example.org"]]';
    const unchanged = '[["driver","smtp"],["smtp_host","smtp.example.org"]]';
    const edited = '[["driver","smtp"],["smtp_host","smtp.changed.org"]]';

    assert.equal(isMailSettingsDirty(baseline, unchanged), false);
    assert.equal(isMailSettingsDirty(baseline, edited), true);
  });
});
