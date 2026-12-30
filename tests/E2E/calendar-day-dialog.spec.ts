import { expect, test } from '@playwright/test';
import {
  attachZeroErrorGuards,
  loadFixture,
  loginAs,
  runAxeAudit,
  selectThemeInTopbar,
  setThemeCookie,
  type ThemePreference,
} from './helpers.ts';

const AUDIT_THEMES: readonly ThemePreference[] = ['light', 'dark'];

test.describe('Phase 30E: Annual calendar day dialog inline decisions', () => {
  for (const theme of AUDIT_THEMES) {
    test(`renders full range, quota conflict, inline override and reject panels in ${theme} mode without overflow or CSP errors`, async ({
      page,
      context,
    }) => {
      test.setTimeout(60_000);

      const fixture = loadFixture();
      const guard = await attachZeroErrorGuards(page);
      await setThemeCookie(context, theme);

      await loginAs(page, fixture.leitungEmail, fixture.leitungPassword);
      await selectThemeInTopbar(page, theme);

      // Intercept day detail JSON so the test exercises conflict UI without mutating shared E2E fixture state.
      await page.route(`**/facilities/${fixture.facilityId}/requests/calendar/day*`, async (route) => {
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            dateIso: `${fixture.year}-10-12`,
            dateGerman: `12.10.${fixture.year}`,
            weekdayShort: 'Di',
            isWeekend: false,
            isHoliday: false,
            holidayLabel: null,
            status: 'tight',
            canViewSensitive: true,
            approvedCount: 0,
            sickCount: 0,
            pendingCount: 1,
            ruleStatus: null,
            entries: [
              {
                staffDisplayName: 'Carla Konflikt',
                areaName: 'Bereich X',
                category: 'urlaub',
                typeLabel: 'Urlaub',
                shortCode: 'U',
                isPending: true,
                isSick: false,
                recordedByManagement: false,
                confirmationStatus: 'not_required',
                confirmationLabel: '',
                hourlyWindow: null,
                requestId: '01950000-0000-7000-8000-00000030e099',
                startDateIso: `${fixture.year}-10-12`,
                endDateIso: `${fixture.year}-10-16`,
                dateRangeLabel: `12.10.${fixture.year} - 16.10.${fixture.year}`,
                canDecide: true,
                decideUrl: `/facilities/${fixture.facilityId}/requests/01950000-0000-7000-8000-00000030e099/decide`,
                csrfToken: 'e2e-dummy-csrf-token',
                quotaEvaluation: {
                  hasConflict: true,
                  conflictSummary: `Verletzt Regel 'Bereich X Oktober' am 14.10.${fixture.year} - Bereich Bereich X (Bereichs-Ausnahme) (1/1 belegt)`,
                  conflicts: [
                    {
                      dateIso: `${fixture.year}-10-14`,
                      dateGerman: `14.10.${fixture.year}`,
                      tier: 'area_specific',
                      ruleName: 'Bereich X Oktober',
                      scopeLabel: 'Bereich Bereich X (Bereichs-Ausnahme)',
                      currentCount: 1,
                      maxAllowed: 1,
                      message: `Verletzt Regel 'Bereich X Oktober' am 14.10.${fixture.year} - Bereich Bereich X (Bereichs-Ausnahme) (1/1 belegt)`,
                    },
                  ],
                },
              },
            ],
            approvalsUrl: `/facilities/${fixture.facilityId}/requests?tab=approvals`,
          }),
        });
      });

      try {
        await page.goto(`/facilities/${fixture.facilityId}/requests?tab=calendar&year=${fixture.year}`);
        await expect(page.locator('html')).toHaveAttribute('data-theme', theme);

        await page.locator('button[data-annual-cal-day]').first().click();
        const dialog = page.locator('#annual-calendar-day-dialog');
        await expect(dialog).toBeVisible();
        await expect(dialog).toContainText(`Zeitraum: 12.10.${fixture.year} - 16.10.${fixture.year}`);
        await expect(dialog).toContainText('Regelverletzung');
        await expect(dialog).toContainText(`14.10.${fixture.year}`);

        await dialog.locator('[data-cal-approve-trigger]').click();
        await expect(dialog.locator('[data-cal-override-panel]')).toBeVisible();
        await expect(dialog).toContainText('Regel wirklich uebergehen und trotzdem bewilligen?');
        await runAxeAudit(page, `calendar day dialog override [${theme}]`);

        await dialog.locator('[data-cal-reject-trigger]').click();
        await expect(dialog.locator('[data-cal-override-panel]')).toBeHidden();
        await expect(dialog.locator('[data-cal-reject-panel]')).toBeVisible();
        await runAxeAudit(page, `calendar day dialog reject [${theme}]`);

        // 360px mobile overflow check
        await page.setViewportSize({ width: 360, height: 800 });
        const hasOverflow = await page.evaluate(() => {
          const dlg = document.querySelector('#annual-calendar-day-dialog');
          const dlgOverflow = dlg ? dlg.scrollWidth > dlg.clientWidth + 1 : false;
          const docOverflow = document.documentElement.scrollWidth > document.documentElement.clientWidth + 1;
          return dlgOverflow || docOverflow;
        });
        expect(hasOverflow, `Horizontal overflow detected at 360px in ${theme} mode`).toBe(false);

        await page.keyboard.press('Escape');
        await expect(dialog).not.toBeVisible();
      } finally {
        const dialog = page.locator('#annual-calendar-day-dialog');
        if (await dialog.isVisible().catch(() => false)) {
          await page.keyboard.press('Escape');
        }
        await page.setViewportSize({ width: 1280, height: 720 });
        await selectThemeInTopbar(page, 'system');
      }

      await guard.assertZeroErrors();
    });
  }
});
