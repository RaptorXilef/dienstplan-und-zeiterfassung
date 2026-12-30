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

    // K-02: Subtle red logout button meets >= 44px touch target & redirects cleanly back to /kiosk/{id}
    const logoutBtn = page.locator('form[data-idle-logout-form] button.btn-kiosk-logout');
    await expect(logoutBtn).toBeVisible();
    const logoutBox = await logoutBtn.boundingBox();
    expect(logoutBox).not.toBeNull();
    expect(logoutBox?.height ?? 0).toBeGreaterThanOrEqual(44);

    // K-03: 60s default kiosk timeout uses 10s warning lead time
    const idleDialog = page.locator('#idle-timeout-warning-dialog[data-idle-timeout-root]');
    await expect(idleDialog).toHaveAttribute('data-idle-timeout-seconds', '60');
    await expect(idleDialog).toHaveAttribute('data-idle-warning-seconds', '10');

    await Promise.all([
      page.waitForURL((url) => url.pathname.endsWith(`/kiosk/${fixture.facilityId}`)),
      logoutBtn.click(),
    ]);

    // K-01: Keyboard toggle inside PIN modal hides [data-kiosk-keypad] cleanly and restores it on toggle back
    const firstCard = page.locator('[data-kiosk-card-trigger]').first();
    await expect(firstCard).toBeVisible();
    await firstCard.click();

    const pinDialog = page.locator('#kiosk-pin-dialog');
    await expect(pinDialog).toBeVisible();
    const keypad = pinDialog.locator('[data-kiosk-keypad]');
    const toggleKeyboardBtn = pinDialog.locator('[data-kiosk-toggle-keyboard]');
    const pinInput = pinDialog.locator('[data-kiosk-pin-input]');

    await expect(keypad).toBeVisible();
    await expect(toggleKeyboardBtn).toHaveAttribute('aria-pressed', 'false');

    await toggleKeyboardBtn.click();
    await expect(keypad).toBeHidden();
    await expect(toggleKeyboardBtn).toHaveAttribute('aria-pressed', 'true');
    await expect(pinInput).toHaveAttribute('inputmode', 'numeric');

    await toggleKeyboardBtn.click();
    await expect(keypad).toBeVisible();
    await expect(toggleKeyboardBtn).toHaveAttribute('aria-pressed', 'false');

    await pinDialog.locator('[data-dialog-close]').click();
    await expect(pinDialog).toBeHidden();

    await guard.assertZeroErrors();
  });

  test('opens Kiosk 60s idle warning dialog only at 10s remaining (not 30s) (K-03)', async ({ page }) => {
    const fixture = loadFixture();
    const guard = await attachZeroErrorGuards(page);

    await page.clock.install();
    await enrollAndLoginKioskPin(page, fixture);

    const idleDialog = page.locator('#idle-timeout-warning-dialog[data-idle-timeout-root]');
    await expect(idleDialog).toHaveAttribute('data-idle-timeout-seconds', '60');
    await expect(idleDialog).toHaveAttribute('data-idle-warning-seconds', '10');

    const expiresAtMs = Number(await idleDialog.getAttribute('data-idle-expires-at-ms'));
    const serverNowMs = Number(await idleDialog.getAttribute('data-idle-server-now-ms'));
    const remainingMs = expiresAtMs - serverNowMs;
    expect(remainingMs).toBeGreaterThan(12_000);

    // Stop safely before the 10s warning threshold (12s remaining): dialog must STILL be hidden
    await page.clock.fastForward(remainingMs - 12_000);
    await expect(idleDialog).toBeHidden();

    // Advance past the 10s warning threshold (<= 10s remaining): dialog MUST open visibly
    await page.clock.fastForward(2_500);
    await expect(idleDialog).toBeVisible();

    await guard.assertZeroErrors();
  });
});
