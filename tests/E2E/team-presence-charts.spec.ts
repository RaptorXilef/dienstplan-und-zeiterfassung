import { expect, test } from '@playwright/test';
import {
  assertNoHorizontalOverflow,
  attachZeroErrorGuards,
  loadFixture,
  loginAs,
  runAxeAudit,
  selectThemeInTopbar,
} from './helpers.ts';

test.describe('Phase 30G team presence charts lazy-load, unload, a11y & 360px overflow', () => {
  test('starts collapsed with 0 fetch/SVG, expands, filters, passes Light/Dark axe & 360px overflow, then unloads', async ({
    page,
  }) => {
    const fixture = loadFixture();
    const guard = await attachZeroErrorGuards(page);

    const chartRequests: string[] = [];
    page.on('request', (req) => {
      if (req.url().includes('/time-tracking/team/presence-chart')) {
        chartRequests.push(req.url());
      }
    });

    await loginAs(page, fixture.leitungEmail, fixture.leitungPassword);
    await page.goto(`/facilities/${fixture.facilityId}/time-tracking/overview`);

    const chartCard = page.locator('[data-presence-charts]');
    const toggleBtn = page.locator('[data-presence-charts-toggle]');
    const chartGrid = page.locator('[data-presence-charts-grid]');

    await expect(chartCard).toBeVisible();
    await expect(toggleBtn).toHaveAttribute('aria-expanded', 'false');
    await expect(chartGrid.locator('svg')).toHaveCount(0);
    expect(chartRequests).toHaveLength(0);

    // Expand -> fetches JSON and renders SVG charts
    const firstResponsePromise = page.waitForResponse(
      (res) => res.url().includes('/time-tracking/team/presence-chart') && res.status() === 200
    );
    await toggleBtn.click();
    await firstResponsePromise;

    await expect(toggleBtn).toHaveAttribute('aria-expanded', 'true');
    const svgCount = await chartGrid.locator('svg').count();
    expect(svgCount).toBeGreaterThanOrEqual(1);
    expect(chartRequests.length).toBe(1);

    // Toggle qualification filter -> re-fetches specialist
    const specResponsePromise = page.waitForResponse(
      (res) => res.url().includes('qualification=specialist') && res.status() === 200
    );
    await page.locator('[data-presence-charts-qual="specialist"]').click();
    await specResponsePromise;
    await expect(page.locator('[data-presence-charts-qual="specialist"]')).toHaveAttribute('aria-pressed', 'true');

    // Light mode WCAG 2.1 AA audit
    await selectThemeInTopbar(page, 'light');
    await runAxeAudit(page, 'time-tracking-overview-charts-light');

    // Dark mode WCAG 2.1 AA audit
    await selectThemeInTopbar(page, 'dark');
    await runAxeAudit(page, 'time-tracking-overview-charts-dark');

    // 360px zero horizontal overflow with charts expanded
    await page.setViewportSize({ width: 360, height: 800 });
    await assertNoHorizontalOverflow(page, 'time-tracking-overview-charts (360px)');

    // Collapse -> completely unloads SVG DOM
    await toggleBtn.click();
    await expect(toggleBtn).toHaveAttribute('aria-expanded', 'false');
    await expect(chartGrid.locator('svg')).toHaveCount(0);

    await guard.assertZeroErrors();
  });
});
