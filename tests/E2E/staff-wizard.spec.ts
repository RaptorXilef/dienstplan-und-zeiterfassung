import { expect, test } from '@playwright/test';
import { attachZeroErrorGuards, loadFixture, loginAs } from './helpers.ts';

test.describe('Guided 4-step staff onboarding wizard', () => {
  test('walks through steps, toggles choices, preserves values in expert mode, and updates live summary', async ({
    page,
  }) => {
    const fixture = loadFixture();
    const guard = await attachZeroErrorGuards(page);

    await loginAs(page, fixture.leitungEmail, fixture.leitungPassword);
    await page.goto(`/facilities/${fixture.facilityId}/staff/new`);

    const wizard = page.locator('[data-staff-wizard]');
    await expect(wizard).toBeVisible();
    await expect(wizard.locator('[data-wizard-mode="guided"]')).toHaveAttribute('aria-pressed', 'true');

    // Step 1: Enter required display name and advance
    const testName = 'E2E Probe Fachkraft';
    await page.locator('#staff-display-name').fill(testName);
    await wizard.locator('[data-wizard-next]').click();

    // Step 2: Toggle Yes/No questions for non-facility day and remote work
    await expect(wizard.locator('[data-wizard-step="2"]')).toBeVisible();
    await wizard.locator('input[type="radio"][data-wizard-q="non-facility"][value="yes"]').check();
    await wizard.locator('input[type="radio"][data-wizard-q="remote-work"][value="yes"]').check();

    // Toggle to expert mode and verify entered values remain preserved
    await wizard.locator('[data-wizard-mode="expert"]').click();
    await expect(wizard.locator('[data-wizard-mode="expert"]')).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('#staff-display-name')).toHaveValue(testName);
    await expect(page.locator('#staff-nf-enabled')).toBeChecked();
    await expect(page.locator('#staff-remote-work-allowed')).toBeChecked();

    // Switch back to guided mode and advance to Step 4 live summary
    await wizard.locator('[data-wizard-mode="guided"]').click();
    await expect(wizard.locator('[data-wizard-mode="guided"]')).toHaveAttribute('aria-pressed', 'true');

    await wizard.locator('[data-wizard-step-btn="3"]').click();
    await expect(wizard.locator('[data-wizard-step="3"]')).toBeVisible();

    await wizard.locator('[data-wizard-next]').click();
    await expect(wizard.locator('[data-wizard-step="4"]')).toBeVisible();

    const summary = wizard.locator('[data-wizard-summary]');
    await expect(summary).toBeVisible();
    await expect(summary).toContainText(testName);
    await expect(summary).toContainText('Homeoffice erlaubt');

    await guard.assertZeroErrors();
  });
});
