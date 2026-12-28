import { expect, test } from '@playwright/test';
import { attachZeroErrorGuards, loadFixture, loginAs } from './helpers.ts';

test.describe('Weekly schedule, 3 view modes, live coverage dialog and print view', () => {
  test('renders seeded shifts, opens live coverage dialog, toggles Weitere Aktionen, and switches modes cleanly', async ({
    page,
  }) => {
    const fixture = loadFixture();
    const guard = await attachZeroErrorGuards(page);

    await loginAs(page, fixture.leitungEmail, fixture.leitungPassword);
    await page.goto(`/facilities/${fixture.facilityId}/schedule/${fixture.year}/${fixture.week}`);

    await expect(page.locator('[data-schedule-matrix]')).toBeVisible();
    await expect(page.locator('[data-schedule-matrix]')).toContainText(fixture.employeeDisplayName);
    await expect(page.locator('[data-schedule-mode-switcher]')).toBeVisible();

    // Planning matrix clarity guard: visible micro-labels, distinct input borders, and column dividers
    const firstTimeLabel = page.locator('.schedule-field-group--time .schedule-field-label').first();
    const firstNoteLabel = page.locator('.schedule-field-group--note .schedule-field-label').first();
    await expect(firstTimeLabel).toBeVisible();
    await expect(firstTimeLabel).toHaveText('Zeit (von - bis)');
    await expect(firstNoteLabel).toBeVisible();
    await expect(firstNoteLabel).toHaveText('Notiz / Code');

    const matrixVisualStyles = await page.evaluate(() => {
      const timeInput = document.querySelector('.schedule-time-input');
      const noteInput = document.querySelector('.schedule-note-input');
      const stickyCell = document.querySelector('.schedule-table tbody .schedule-sticky-col');
      const dayCell = document.querySelector('.schedule-table tbody .schedule-day-cell');
      if (!timeInput || !noteInput || !stickyCell || !dayCell) {
        return null;
      }

      const timeStyle = getComputedStyle(timeInput);
      const noteStyle = getComputedStyle(noteInput);
      const stickyStyle = getComputedStyle(stickyCell);
      const dayStyle = getComputedStyle(dayCell);

      return {
        timeBorderStyle: timeStyle.borderRightStyle,
        timeBorderWidth: timeStyle.borderRightWidth,
        noteBorderStyle: noteStyle.borderRightStyle,
        noteBorderWidth: noteStyle.borderRightWidth,
        stickyBorderRightWidth: stickyStyle.borderRightWidth,
        dayBorderRightWidth: dayStyle.borderRightWidth,
      };
    });
    expect(matrixVisualStyles).not.toBeNull();
    expect(matrixVisualStyles?.timeBorderStyle).toBe('solid');
    expect(matrixVisualStyles?.timeBorderWidth).not.toBe('0px');
    expect(matrixVisualStyles?.noteBorderStyle).toBe('dashed');
    expect(matrixVisualStyles?.noteBorderWidth).not.toBe('0px');
    expect(matrixVisualStyles?.stickyBorderRightWidth).not.toBe('0px');
    expect(matrixVisualStyles?.dayBorderRightWidth).not.toBe('0px');

    // Regression guard: empty / unpinned cells must NEVER show the "Fixiert" badge visually
    const visiblePinnedBadges = page.locator('[data-pinned-badge]:visible');
    await expect(visiblePinnedBadges).toHaveCount(0);

    // Compact Live-Hinweise: if warnings are present, clicking a chip opens its plain-German detail popover and Escape closes it
    const liveWarningChips = page.locator('[data-schedule-live-warnings] [data-live-warning-chip]');
    if ((await liveWarningChips.count()) > 0) {
      const firstChip = liveWarningChips.first();
      const panelId = await firstChip.getAttribute('aria-controls');
      expect(panelId).toBeTruthy();
      const firstPopover = page.locator(`#${panelId}`);
      await expect(firstPopover).not.toBeVisible();
      await firstChip.click();
      await expect(firstPopover).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(firstPopover).not.toBeVisible();
    }

    // Open unified Live Coverage Detail <dialog>
    const liveCoverageDialog = page.locator('#schedule-live-coverage-dialog');
    await page.locator('[data-coverage-dialog-open]').click();
    await expect(liveCoverageDialog).toBeVisible();
    const isCoverageModal = await liveCoverageDialog.evaluate(
      (el) => el instanceof HTMLDialogElement && el.matches(':modal')
    );
    expect(isCoverageModal).toBe(true);
    await liveCoverageDialog.locator('[data-dialog-close]').first().click();
    await expect(liveCoverageDialog).not.toBeVisible();

    // Open and close "Weitere Aktionen" with Escape
    const actionsMenu = page.locator('[data-schedule-actions-menu]');
    const actionsTrigger = page.locator('[data-schedule-actions-trigger]');
    await actionsTrigger.click();
    await expect(actionsMenu).toHaveAttribute('open', '');

    await page.keyboard.press('Escape');
    await expect(actionsMenu).not.toHaveAttribute('open', '');

    // Open native <dialog>.showModal() for "Freigeben & Benachrichtigen"
    const publishDialog = page.locator('#schedule-publish-dialog');
    await page.locator('[data-schedule-publish-open]').click();
    await expect(publishDialog).toBeVisible();

    const isModal = await publishDialog.evaluate((el) => el instanceof HTMLDialogElement && el.matches(':modal'));
    expect(isModal).toBe(true);

    await publishDialog.locator('[data-dialog-close]').click();
    await expect(publishDialog).not.toBeVisible();

    // Switch to Einzelansicht (?view=personal)
    await Promise.all([
      page.waitForURL((url) => url.searchParams.get('view') === 'personal'),
      page.locator('[data-schedule-view-personal-link]').click(),
    ]);
    await expect(page.locator('[data-personal-schedule-view]')).toBeVisible();
    await expect(page.locator('[data-personal-period-switcher]')).toBeVisible();

    // Switch to Druck & Aushang via ?view=simple
    await Promise.all([
      page.waitForURL((url) => url.searchParams.get('view') === 'simple'),
      page.locator('[data-schedule-view-simple-link]').click(),
    ]);

    await expect(page.locator('[data-simple-schedule-view]')).toBeVisible();
    await expect(page.locator('[data-simple-schedule-sheet]')).toBeVisible();
    const employeeRows = page.locator('[data-simple-employee-row]');
    expect(await employeeRows.count()).toBeGreaterThanOrEqual(2);
    await expect(page.locator('[data-simple-schedule-sheet]')).toContainText(fixture.employeeDisplayName);

    await guard.assertZeroErrors();
  });
});
