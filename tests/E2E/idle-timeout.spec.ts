import { expect, test } from '@playwright/test';
import { attachZeroErrorGuards, loadFixture, loginAs } from './helpers.ts';

test.describe('Idle timeout warning dialog and multi-tab BroadcastChannel sync', () => {
  test('opens real modal warning dialog, blocks Escape, recovers via keepalive, and syncs logout across tabs', async ({
    context,
  }) => {
    const fixture = loadFixture();
    const pageA = await context.newPage();
    const guardA = await attachZeroErrorGuards(pageA);

    await pageA.clock.install();
    await loginAs(pageA, fixture.leitungEmail, fixture.leitungPassword);
    await pageA.goto(`/facilities/${fixture.facilityId}/dashboard`);

    const dialog = pageA.locator('#idle-timeout-warning-dialog');
    const timeoutSeconds = Number.parseInt((await dialog.getAttribute('data-idle-timeout-seconds')) ?? '900', 10);
    const warningSeconds = Number.parseInt((await dialog.getAttribute('data-idle-warning-seconds')) ?? '30', 10);
    expect(timeoutSeconds).toBeGreaterThan(warningSeconds);

    // Fast-forward into the warning window (leaving ~15s before expiry)
    const advanceMs = (timeoutSeconds - Math.max(5, warningSeconds - 10)) * 1000;
    await pageA.clock.fastForward(advanceMs);

    await expect(dialog).toBeVisible();
    const isModal = await dialog.evaluate((el) => el instanceof HTMLDialogElement && el.matches(':modal'));
    expect(isModal).toBe(true);

    // Pressing Escape must NOT dismiss the idle-timeout warning dialog
    await pageA.keyboard.press('Escape');
    await expect(dialog).toBeVisible();

    // Clicking "Eingeloggt bleiben" triggers real POST /session/keepalive and closes the dialog
    const keepalivePromise = pageA.waitForResponse(
      (response) => response.url().includes('/session/keepalive') && response.request().method() === 'POST'
    );
    await dialog.locator('[data-idle-stay-logged-in]').click();
    const keepaliveResponse = await keepalivePromise;
    expect(keepaliveResponse.status()).toBe(200);
    await expect(dialog).not.toBeVisible();

    // Open a second tab in the same BrowserContext and verify BroadcastChannel logout propagation
    const pageB = await context.newPage();
    const guardB = await attachZeroErrorGuards(pageB);
    await pageB.goto(`/facilities/${fixture.facilityId}/dashboard`);
    await expect(pageB.locator('html')).toHaveAttribute('data-app-ready', 'true');

    // Submit logout form on Page A -> Page B automatically redirects to /login via BroadcastChannel
    await pageA.locator('[data-shell-popover-trigger="profile-menu"]').click();
    const logoutButton = pageA.locator('#profile-menu-popover form[data-idle-logout-form] button[type="submit"]');
    await expect(logoutButton).toBeVisible();

    await Promise.all([
      pageA.waitForURL((url) => url.pathname.endsWith('/login')),
      pageB.waitForURL((url) => url.pathname.endsWith('/login')),
      logoutButton.click(),
    ]);

    await guardA.assertZeroErrors();
    await guardB.assertZeroErrors();
  });
});
