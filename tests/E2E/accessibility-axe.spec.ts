import { expect, test } from '@playwright/test';
import {
  attachZeroErrorGuards,
  enrollAndLoginKioskPin,
  loadFixture,
  loginAs,
  logoutViaTopbar,
  runAxeAudit,
  selectThemeInTopbar,
  setThemeCookie,
  type ThemePreference,
} from './helpers.ts';

const AUDIT_THEMES: readonly ThemePreference[] = ['light', 'dark'];

test.describe('WCAG 2.1 AA accessibility audit in Light and Dark Mode', () => {
  for (const theme of AUDIT_THEMES) {
    test(`passes WCAG 2.1 AA with zero violations in ${theme} mode across all core views`, async ({
      page,
      context,
    }) => {
      test.setTimeout(90_000);

      const fixture = loadFixture();
      const guard = await attachZeroErrorGuards(page);

      await setThemeCookie(context, theme);

      // 1. Login
      await page.goto('/login');
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await runAxeAudit(page, `/login [${theme}]`);

      // 2. Wochenplan (ROLE_LEITUNG)
      await loginAs(page, fixture.leitungEmail, fixture.leitungPassword);
      await selectThemeInTopbar(page, theme);
      try {
        await page.goto(`/facilities/${fixture.facilityId}/schedule/${fixture.year}/${fixture.week}`);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await runAxeAudit(page, `Wochenplan [${theme}]`);

        // 3. Guided Staff Onboarding Wizard
        await page.goto(`/facilities/${fixture.facilityId}/staff/new`);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await runAxeAudit(page, `staff/new [${theme}]`);

        // 4. Facility settings
        await page.goto(`/facilities/${fixture.facilityId}/settings`);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await runAxeAudit(page, `facility/settings [${theme}]`);

        // 5. Account security
        await page.goto('/account/security');
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await runAxeAudit(page, `account/security [${theme}]`);
      } finally {
        await selectThemeInTopbar(page, 'system');
      }

      // 6. Employee Mein Dienstplan
      await logoutViaTopbar(page);
      await loginAs(page, fixture.employeeEmail, fixture.employeePassword);
      await selectThemeInTopbar(page, theme);
      try {
        await page.goto(`/facilities/${fixture.facilityId}/schedule/${fixture.year}/${fixture.week}`);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await runAxeAudit(page, `Mein Dienstplan [${theme}]`);
      } finally {
        await selectThemeInTopbar(page, 'system');
      }

      // 7. Kiosk Stempeluhr punch (device-local theme switcher)
      await logoutViaTopbar(page);
      await enrollAndLoginKioskPin(page, fixture);
      await page.locator(`[data-theme-switcher] [data-theme-option="${theme}"]`).click();
      await page.reload();
      await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
      await runAxeAudit(page, `kiosk/punch [${theme}]`);

      await guard.assertZeroErrors();
    });
  }
});
