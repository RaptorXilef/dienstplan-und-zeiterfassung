import { expect, test } from '@playwright/test';
import { attachZeroErrorGuards, loadFixture, loginAs, logoutViaTopbar, selectThemeInTopbar } from './helpers.ts';

test.describe('CSP baseline, auth, sidebar and 3-way theme switcher', () => {
  test('enforces strict CSP headers with zero browser errors on login', async ({ page }) => {
    const guard = await attachZeroErrorGuards(page);

    const response = await page.goto('/login');
    expect(response).not.toBeNull();
    expect(response?.status()).toBe(200);

    const cspHeader = response?.headers()['content-security-policy'] ?? '';
    expect(cspHeader).toContain("default-src 'self'");
    expect(cspHeader).toContain("script-src 'self'");
    expect(cspHeader).toContain("style-src 'self'");
    expect(cspHeader).toContain("img-src 'self'");
    expect(cspHeader).toContain("object-src 'none'");
    expect(cspHeader).not.toContain('unsafe-inline');
    expect(cspHeader).not.toContain('unsafe-eval');

    await expect(page.locator('html')).toHaveAttribute('data-app-ready', 'true');
    await guard.assertZeroErrors();
  });

  test('switches 3-way theme zero-FOUC across reloads, toggles 2-level sidebar, and logs out', async ({
    page,
    context,
  }) => {
    const fixture = loadFixture();
    const guard = await attachZeroErrorGuards(page);

    await loginAs(page, fixture.leitungEmail, fixture.leitungPassword);
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'system');

    // Switch to dark -> verify cookie + server-rendered HTML has data-theme="dark" on reload
    await selectThemeInTopbar(page, 'dark');
    const cookiesDark = await context.cookies();
    expect(cookiesDark.find((cookie) => cookie.name === 'dp_theme')?.value).toBe('dark');

    const darkReload = await page.reload();
    expect(darkReload).not.toBeNull();
    const darkHtml = await darkReload?.text();
    expect(darkHtml).toContain('<html lang="de" data-theme="dark">');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark');

    // Switch to light -> verify server-rendered HTML has data-theme="light" on reload
    await selectThemeInTopbar(page, 'light');
    const lightReload = await page.reload();
    expect(lightReload).not.toBeNull();
    const lightHtml = await lightReload?.text();
    expect(lightHtml).toContain('<html lang="de" data-theme="light">');
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'light');

    // Restore system default
    await selectThemeInTopbar(page, 'system');

    // Toggle sidebar collapse on desktop
    const collapseBtn = page.locator('[data-sidebar-collapse-toggle]');
    await expect(collapseBtn).toBeVisible();
    await collapseBtn.click();
    await expect(page.locator('[data-app-shell]')).toHaveClass(/is-sidebar-collapsed/);
    await collapseBtn.click();
    await expect(page.locator('[data-app-shell]')).not.toHaveClass(/is-sidebar-collapsed/);

    // Toggle a navigation group expand/collapse
    const firstGroupToggle = page.locator('[data-nav-group-toggle]').first();
    const initialExpanded = await firstGroupToggle.getAttribute('aria-expanded');
    await firstGroupToggle.click();
    await expect(firstGroupToggle).toHaveAttribute('aria-expanded', initialExpanded === 'true' ? 'false' : 'true');
    await firstGroupToggle.click();
    await expect(firstGroupToggle).toHaveAttribute('aria-expanded', initialExpanded ?? 'true');

    // Clean logout
    await logoutViaTopbar(page);
    await expect(page.locator('#login-email')).toBeVisible();

    await guard.assertZeroErrors();
  });
});
