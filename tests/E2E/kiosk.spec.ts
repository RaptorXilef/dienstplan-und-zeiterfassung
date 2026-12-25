import { expect, test } from '@playwright/test';
import { attachZeroErrorGuards, enrollAndLoginKioskPin, loadFixture } from './helpers.ts';

test.describe('Kiosk PIN punch UI and hard firewall', () => {
  test('enrolls device, logs in with PIN, enforces Kiosk Hard Firewall, and toggles local theme', async ({ page }) => {
    const fixture = loadFixture();
    const guard = await attachZeroErrorGuards(page);

    await enrollAndLoginKioskPin(page, fixture);

    // Kiosk Hard Firewall: no app topbar, no sidebar, zero external links inside <main>
    await expect(page.locator('header.app-topbar')).toHaveCount(0);
    await expect(page.locator('aside.app-sidebar')).toHaveCount(0);
    await expect(page.locator('main a[href]')).toHaveCount(0);

    // Any <a> on the entire document must be limited to the skip-link or legal footer links
    const allHrefs = await page
      .locator('a[href]')
      .evaluateAll((links) => links.map((link) => link.getAttribute('href') ?? ''));
    const allowedHrefs = new Set(['#main-content', '/impressum', '/datenschutz']);
    for (const href of allHrefs) {
      expect(allowedHrefs.has(href), `Disallowed external link on Kiosk punch screen: ${href}`).toBe(true);
    }

    // Toggle device-local Dark/Light theme switcher on Kiosk punch screen
    const themeSwitcher = page.locator('[data-theme-switcher]');
    await expect(themeSwitcher).toBeVisible();

    await themeSwitcher.locator('[data-theme-option="dark"]').click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

    await themeSwitcher.locator('[data-theme-option="light"]').click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');

    await themeSwitcher.locator('[data-theme-option="system"]').click();
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'system');

    // Live clock initializes and punch buttons render cleanly
    await expect(page.locator('[data-live-clock]')).toHaveText(/^\d{2}:\d{2}:\d{2}$/);
    const checkInBtn = page.locator('.kiosk-punch-actions button').first();
    await expect(checkInBtn).toBeVisible();

    await guard.assertZeroErrors();
  });
});
