import { expect, test } from '@playwright/test';
import {
  assertNoHorizontalOverflow,
  attachZeroErrorGuards,
  loadFixture,
  loginAs,
  runAxeAudit,
  setThemeCookie,
} from './helpers.ts';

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

  test('supports 3-option daily distribution, detached contract phases, clean save without beforeunload, WCAG AA and 360px layout', async ({
    page,
    context,
  }) => {
    const fixture = loadFixture();
    const guard = await attachZeroErrorGuards(page);

    const unexpectedDialogs: string[] = [];
    page.on('dialog', async (dialog) => {
      unexpectedDialogs.push(`${dialog.type()}: ${dialog.message()}`);
      await dialog.dismiss();
    });

    await setThemeCookie(context, 'light');
    await loginAs(page, fixture.leitungEmail, fixture.leitungPassword);
    await page.goto(`/facilities/${fixture.facilityId}/staff/new`);

    const wizard = page.locator('[data-staff-wizard]');
    await expect(wizard).toBeVisible();

    // Step 1
    const staffName = 'E2E 30A Pakete';
    await page.locator('#staff-display-name').fill(staffName);
    await wizard.locator('[data-wizard-next]').click();

    // Step 2: 3-option daily distribution switching (disables hidden panels!)
    await expect(wizard.locator('[data-wizard-step="2"]')).toBeVisible();
    await expect(wizard.locator('input[type="radio"][name="default_distribution_mode"]')).toHaveCount(3);
    await expect(wizard.locator('[data-default-weekday-panel]')).toBeHidden();
    await expect(wizard.locator('[data-default-pool-panel]')).toBeHidden();

    await page.locator('#staff-weekly-hours').fill('39.4');
    await wizard.locator('input[type="radio"][name="default_distribution_mode"][value="custom_fixed"]').check();
    await expect(wizard.locator('[data-default-weekday-panel]')).toBeVisible();
    await expect(wizard.locator('[data-default-pool-panel]')).toBeHidden();

    await wizard.locator('input[type="radio"][name="default_distribution_mode"][value="custom_flexible_pool"]').check();
    await expect(wizard.locator('[data-default-weekday-panel]')).toBeHidden();
    await expect(wizard.locator('[data-default-pool-panel]')).toBeVisible();
    await page.locator('#staff-default-flexible-pool').fill('8, 8, 8, 8, 7.5');
    await expect(wizard.locator('[data-default-pool-sum]')).toContainText('+0,10 h/Woche aufs Mehrzeitkonto');

    // Detached "Anpassung der Wochenarbeitszeit" section
    await expect(wizard.locator('[data-wizard-phases-panel]')).toBeHidden();
    await wizard.locator('input[type="radio"][data-wizard-q="contract-phases"][value="yes"]').check();
    await expect(wizard.locator('[data-wizard-phases-panel]')).toBeVisible();
    await wizard.locator('input[type="radio"][data-wizard-q="contract-phases"][value="no"]').check();
    await expect(wizard.locator('[data-wizard-phases-panel]')).toBeHidden();

    // WCAG 2.1 AA in Light + Dark & 360px mobile overflow check on Step 2
    await runAxeAudit(page, 'staff-create-step2-light');
    await setThemeCookie(context, 'dark');
    await page.evaluate(async () => {
      document.documentElement.dataset.theme = 'dark';
      await Promise.all(document.getAnimations().map((animation) => animation.finished));
    });
    await runAxeAudit(page, 'staff-create-step2-dark');

    await page.setViewportSize({ width: 360, height: 800 });
    await assertNoHorizontalOverflow(page, 'staff-create-step2-360px');
    await page.setViewportSize({ width: 1280, height: 800 });

    // Advance to Step 4 summary and submit cleanly without triggering beforeunload
    await wizard.locator('[data-wizard-step-btn="4"]').click();
    await expect(wizard.locator('[data-wizard-summary]')).toContainText('Tagesstunden-Pakete: 8, 8, 8, 8, 7.5');

    await Promise.all([
      page.waitForURL((url) => url.pathname === `/facilities/${fixture.facilityId}/staff`),
      wizard.locator('[data-wizard-submit]').click(),
    ]);
    expect(unexpectedDialogs, 'Regular Save must never trigger beforeunload dialog').toEqual([]);

    // Open Edit Mode for the created employee and verify Tab 2
    const row = page.locator('tr', { hasText: staffName });
    await expect(row).toBeVisible();
    await row.getByRole('link', { name: 'Bearbeiten' }).click();
    await expect(page.locator('[data-staff-tabs]')).toBeVisible();

    await page.locator('[data-staff-tabs] button[role="tab"][data-tab-key="vertrag"]').click();
    await expect(page.locator('#staff-edit-tab-contract')).toBeVisible();
    await expect(
      page.locator('#staff-edit-tab-contract input[type="radio"][name="default_distribution_mode"]')
    ).toHaveCount(3);
    await expect(
      page.locator(
        '#staff-edit-tab-contract input[type="radio"][name="default_distribution_mode"][value="custom_flexible_pool"]'
      )
    ).toBeChecked();
    await expect(page.locator('#staff-edit-default-flexible-pool')).toHaveValue('8, 8, 8, 8, 7.5');
    await expect(page.locator('#staff-edit-tab-contract')).toContainText('Anpassung der Wochenarbeitszeit');

    await runAxeAudit(page, 'staff-edit-contract-dark');
    await setThemeCookie(context, 'light');
    await page.evaluate(async () => {
      document.documentElement.dataset.theme = 'light';
      await Promise.all(document.getAnimations().map((animation) => animation.finished));
    });
    await runAxeAudit(page, 'staff-edit-contract-light');

    await page.setViewportSize({ width: 360, height: 800 });
    await assertNoHorizontalOverflow(page, 'staff-edit-contract-360px');
    await page.setViewportSize({ width: 1280, height: 800 });

    // Edit & submit cleanly without triggering beforeunload
    await page.locator('#staff-edit-default-flexible-pool').fill('8, 8, 8, 8, 7.4');
    await Promise.all([
      page.waitForURL((url) => url.pathname === `/facilities/${fixture.facilityId}/staff`),
      page.getByRole('button', { name: 'Aenderungen speichern' }).click(),
    ]);
    expect(unexpectedDialogs, 'Edit Save must never trigger beforeunload dialog').toEqual([]);

    await guard.assertZeroErrors();
  });
});
