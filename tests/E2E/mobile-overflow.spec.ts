import { expect, test } from '@playwright/test';
import {
  assertNoHorizontalOverflow,
  attachZeroErrorGuards,
  enrollAndLoginKioskPin,
  loadFixture,
  loginAs,
  logoutViaTopbar,
} from './helpers.ts';

test.describe('Mobile 360px zero horizontal overflow and drawer guard', () => {
  test.use({ viewport: { width: 360, height: 800 } });

  test('has zero horizontal overflow across core routes at 360px and toggles mobile sidebar drawer', async ({
    page,
  }) => {
    const fixture = loadFixture();
    const guard = await attachZeroErrorGuards(page);

    // 1. /login
    await page.goto('/login');
    await assertNoHorizontalOverflow(page, '/login (360px)');

    // 2. Wochenplan (ROLE_LEITUNG) + mobile sidebar drawer open & Escape close
    await loginAs(page, fixture.leitungEmail, fixture.leitungPassword);
    await page.goto(`/facilities/${fixture.facilityId}/schedule/${fixture.year}/${fixture.week}`);
    await assertNoHorizontalOverflow(page, 'Wochenplan (360px)');

    const mobileDrawerBtn = page.locator('[data-mobile-drawer-toggle]');
    await expect(mobileDrawerBtn).toBeVisible();
    await mobileDrawerBtn.click();
    await expect(page.locator('[data-app-shell]')).toHaveClass(/is-mobile-drawer-open/);
    await page.keyboard.press('Escape');
    await expect(page.locator('[data-app-shell]')).not.toHaveClass(/is-mobile-drawer-open/);

    // 3. Guided Staff Onboarding Wizard
    await page.goto(`/facilities/${fixture.facilityId}/staff/new`);
    await assertNoHorizontalOverflow(page, 'staff/new (360px)');

    // 4. Account security
    await page.goto('/account/security');
    await assertNoHorizontalOverflow(page, 'account/security (360px)');

    // 4b. Absence Requests Approvals & 12-Month Annual Calendar (360px)
    await page.goto(`/facilities/${fixture.facilityId}/requests?tab=approvals`);
    await assertNoHorizontalOverflow(page, 'requests/approvals (360px)');

    await page.goto(`/facilities/${fixture.facilityId}/requests?tab=calendar&year=${fixture.year}`);
    await expect(page.locator('.mgmt-cal-month-card')).toHaveCount(12);
    await assertNoHorizontalOverflow(page, 'requests/calendar (360px)');

    // 4c. 3-Tier Quota Rules tab (360px)
    await page.goto(`/facilities/${fixture.facilityId}/requests?tab=quotas`);
    await expect(page.locator('[data-quota-form]')).toBeVisible();
    await assertNoHorizontalOverflow(page, 'requests/quotas (360px)');

    // 5. Employee Mein Dienstplan (7-day cards)
    await logoutViaTopbar(page);
    await loginAs(page, fixture.employeeEmail, fixture.employeePassword);
    await page.goto(`/facilities/${fixture.facilityId}/schedule/${fixture.year}/${fixture.week}`);
    await assertNoHorizontalOverflow(page, 'Mein Dienstplan (360px)');

    // 6. Kiosk Stempeluhr punch screen
    await logoutViaTopbar(page);
    await enrollAndLoginKioskPin(page, fixture);
    await assertNoHorizontalOverflow(page, 'kiosk/punch (360px)');

    await guard.assertZeroErrors();
  });
});
