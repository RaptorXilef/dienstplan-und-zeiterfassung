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

        // 5b. Absence Requests Approvals (direct absence recording) & 12-Month Annual Calendar + Day Dialog
        await page.goto(`/facilities/${fixture.facilityId}/requests?tab=approvals`);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(page.locator('#ar-direct-record-card')).toBeVisible();
        await runAxeAudit(page, `requests/approvals [${theme}]`);

        await page.goto(`/facilities/${fixture.facilityId}/requests?tab=calendar&year=${fixture.year}`);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(page.locator('.mgmt-cal-month-card')).toHaveCount(12);
        await runAxeAudit(page, `requests/calendar [${theme}]`);

        // Open day-detail <dialog> and audit accessibility
        const firstWorkdayBtn = page.locator('button[data-annual-cal-day]').first();
        await firstWorkdayBtn.click();
        const dayDialog = page.locator('#annual-calendar-day-dialog');
        await expect(dayDialog).toBeVisible();
        await expect(dayDialog.locator('[data-annual-cal-dialog-body]')).not.toContainText('Lade Tagesdetails');
        await expect(dayDialog.locator('[data-annual-cal-dialog-body]')).not.toContainText(
          'konnten nicht geladen werden'
        );
        await runAxeAudit(page, `requests/calendar day dialog [${theme}]`);
        await page.keyboard.press('Escape');
        await expect(dayDialog).not.toBeVisible();

        // 5c. 3-Tier Quota Rules tab (?tab=quotas)
        await page.goto(`/facilities/${fixture.facilityId}/requests?tab=quotas`);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
        await expect(page.locator('[data-quota-form]')).toBeVisible();
        await runAxeAudit(page, `requests/quotas [${theme}]`);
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
