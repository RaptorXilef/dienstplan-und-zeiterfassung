import { expect, test } from '@playwright/test';
import { attachZeroErrorGuards, loadFixture, loginAs } from './helpers.ts';

test.describe('Employee Mein Dienstplan and account security settings', () => {
  test('shows 7-day cards with Heute marker and opens info-tip popover and advanced details on account security', async ({
    page,
  }) => {
    const fixture = loadFixture();
    const guard = await attachZeroErrorGuards(page);

    await loginAs(page, fixture.employeeEmail, fixture.employeePassword);
    await page.goto(`/facilities/${fixture.facilityId}/schedule/${fixture.year}/${fixture.week}`);

    const myWeekSection = page.locator('[data-my-week-cards]');
    await expect(myWeekSection).toBeVisible();
    await expect(myWeekSection.locator('[data-my-week-day]')).toHaveCount(7);

    const todayMarker = myWeekSection.locator('[data-today-marker]');
    await expect(todayMarker).toBeVisible();
    await expect(todayMarker).toContainText('Heute');

    // Open /account/security and verify (i) info-tip popover + Escape dismissal
    await page.goto('/account/security');
    const firstTipTrigger = page.locator('[data-info-tip-trigger]:visible').first();
    await expect(firstTipTrigger).toBeVisible();

    const panelId = await firstTipTrigger.getAttribute('aria-controls');
    expect(panelId).toBeTruthy();

    const tipPanel = page.locator(`#${panelId ?? ''}`);
    await expect(tipPanel).toBeHidden();

    await firstTipTrigger.click();
    await expect(firstTipTrigger).toHaveAttribute('aria-expanded', 'true');
    await expect(tipPanel).toBeVisible();

    await page.keyboard.press('Escape');
    await expect(firstTipTrigger).toHaveAttribute('aria-expanded', 'false');
    await expect(tipPanel).toBeHidden();

    // Expand <details class="settings-advanced">
    const advancedDetails = page.locator('details.settings-advanced:visible').first();
    await expect(advancedDetails).toBeVisible();
    await advancedDetails.locator('> summary').click();
    await expect(advancedDetails).toHaveAttribute('open', '');
    await expect(advancedDetails.locator('.settings-advanced-body')).toBeVisible();

    await guard.assertZeroErrors();
  });
});
