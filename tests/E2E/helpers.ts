import { readFileSync } from 'node:fs';
import path from 'node:path';
import AxeBuilder from '@axe-core/playwright';
import { type BrowserContext, expect, type Page } from '@playwright/test';

export type ThemePreference = 'system' | 'light' | 'dark';

export interface E2eFixture {
  facilityId: string;
  facilityName: string;
  kioskCode: string;
  year: number;
  week: number;
  leitungEmail: string;
  leitungPassword: string;
  leitungDisplayName: string;
  employeeEmail: string;
  employeePassword: string;
  employeeDisplayName: string;
  employeePin: string;
}

interface CspViolationRecord {
  violatedDirective: string;
  effectiveDirective: string;
  blockedURI: string;
  sourceFile: string;
  lineNumber: number;
}

interface WindowWithCspViolations extends Window {
  __e2eCspViolations?: CspViolationRecord[];
}

export interface ZeroErrorGuard {
  assertZeroErrors: () => Promise<void>;
}

const BASE_URL = 'http://127.0.0.1:8089';

export function loadFixture(): E2eFixture {
  const fixturePath = path.resolve(process.cwd(), 'var/e2e/fixture.json');
  const raw = readFileSync(fixturePath, 'utf8');
  return JSON.parse(raw) as E2eFixture;
}

export async function attachZeroErrorGuards(page: Page): Promise<ZeroErrorGuard> {
  const pageErrors: string[] = [];
  const consoleErrors: string[] = [];

  await page.addInitScript(() => {
    const win = window as WindowWithCspViolations;
    win.__e2eCspViolations = [];
    document.addEventListener('securitypolicyviolation', (event: SecurityPolicyViolationEvent) => {
      win.__e2eCspViolations?.push({
        violatedDirective: event.violatedDirective,
        effectiveDirective: event.effectiveDirective,
        blockedURI: event.blockedURI,
        sourceFile: event.sourceFile,
        lineNumber: event.lineNumber,
      });
    });
  });

  page.on('pageerror', (error: Error) => {
    pageErrors.push(error.message);
  });

  page.on('console', (message) => {
    if (message.type() === 'error') {
      consoleErrors.push(message.text());
    }
  });

  return {
    assertZeroErrors: async (): Promise<void> => {
      let cspViolations: CspViolationRecord[] = [];
      if (!page.isClosed()) {
        cspViolations = await page.evaluate(() => {
          const win = window as WindowWithCspViolations;
          return win.__e2eCspViolations ?? [];
        });
      }

      expect(pageErrors, `Unexpected uncaught pageerror(s): ${pageErrors.join(' | ')}`).toEqual([]);
      expect(consoleErrors, `Unexpected console.error(s): ${consoleErrors.join(' | ')}`).toEqual([]);
      expect(cspViolations, `Unexpected CSP securitypolicyviolation(s): ${JSON.stringify(cspViolations)}`).toEqual([]);
    },
  };
}

export async function loginAs(page: Page, email: string, password: string): Promise<void> {
  await page.goto('/login');
  await page.locator('#login-email').fill(email);
  await page.locator('#login-password').fill(password);
  await Promise.all([
    page.waitForURL((url) => !url.pathname.endsWith('/login')),
    page.locator('form[action="/login"] button[type="submit"]').click(),
  ]);
  await expect(page.locator('html')).toHaveAttribute('data-app-ready', 'true');
}

export async function logoutViaTopbar(page: Page): Promise<void> {
  const popover = page.locator('#profile-menu-popover');
  if (await popover.isHidden()) {
    await page.locator('[data-shell-popover-trigger="profile-menu"]').click();
    await expect(popover).toBeVisible();
  }

  await Promise.all([
    page.waitForURL((url) => url.pathname.endsWith('/login') || url.pathname.startsWith('/kiosk/')),
    popover.locator('form[action="/logout"] button[type="submit"]').click(),
  ]);
}

export async function selectThemeInTopbar(page: Page, theme: ThemePreference): Promise<void> {
  const popover = page.locator('#profile-menu-popover');
  if (await popover.isHidden()) {
    await page.locator('[data-shell-popover-trigger="profile-menu"]').click();
    await expect(popover).toBeVisible();
  }

  const saveResponsePromise = page.waitForResponse(
    (response) => response.url().includes('/account/security/theme') && response.request().method() === 'POST'
  );

  await popover.locator(`[data-theme-option="${theme}"]`).click();

  const saveResponse = await saveResponsePromise;
  expect(saveResponse.ok()).toBe(true);
  await expect(page.locator('html')).toHaveAttribute('data-theme', theme);
}

export async function setThemeCookie(context: BrowserContext, theme: ThemePreference): Promise<void> {
  await context.addCookies([
    {
      name: 'dp_theme',
      value: theme,
      url: BASE_URL,
      sameSite: 'Lax',
    },
  ]);
}

export async function enrollAndLoginKioskPin(page: Page, fixture: E2eFixture): Promise<void> {
  const kioskUrl = `/kiosk/${fixture.facilityId}`;
  await page.goto(kioskUrl);

  const existingCards = page.locator('[data-kiosk-card-trigger]');
  if ((await existingCards.count()) === 0) {
    const passwordCard = page.locator('[data-kiosk-password-card]');
    await passwordCard.locator('#kiosk-login-email').fill(fixture.employeeEmail);
    await passwordCard.locator('#kiosk-login-password').fill(fixture.employeePassword);
    await Promise.all([
      page.waitForURL((url) => url.pathname.endsWith(`/kiosk/${fixture.facilityId}/pin-setup`)),
      passwordCard.locator('button[type="submit"]').click(),
    ]);

    const useExistingPinCheckbox = page.locator('input[name="use_existing_pin"]');
    if ((await useExistingPinCheckbox.count()) === 0) {
      await page.locator('#kiosk-setup-pin').fill(fixture.employeePin);
      await page.locator('#kiosk-setup-pin-confirm').fill(fixture.employeePin);
    }

    await Promise.all([
      page.waitForURL((url) => url.pathname.endsWith(`/kiosk/${fixture.facilityId}/punch`)),
      page.getByRole('button', { name: 'PIN-Login fuer dieses Geraet aktivieren' }).click(),
    ]);

    await Promise.all([
      page.waitForURL((url) => url.pathname.endsWith(kioskUrl)),
      page.getByRole('button', { name: 'Fertig / Abmelden (zurueck zur Auswahl)' }).click(),
    ]);
  }

  await expect(existingCards.first()).toBeVisible();
  await existingCards.first().click();

  const pinDialog = page.locator('#kiosk-pin-dialog');
  await expect(pinDialog).toBeVisible();

  for (const digit of fixture.employeePin) {
    await pinDialog.locator(`[data-kiosk-digit="${digit}"]`).click();
  }

  await Promise.all([
    page.waitForURL((url) => url.pathname.endsWith(`/kiosk/${fixture.facilityId}/punch`)),
    pinDialog.locator('button[type="submit"]').click(),
  ]);
  await expect(page.locator('html')).toHaveAttribute('data-app-ready', 'true');
}

export async function assertNoHorizontalOverflow(page: Page, label: string): Promise<void> {
  const metrics = await page.evaluate(() => {
    const innerWidth = window.innerWidth;
    const scrollWidth = document.documentElement.scrollWidth;
    const offenders: string[] = [];

    if (scrollWidth > innerWidth) {
      const hasScrollOrHideAncestor = (el: HTMLElement): boolean => {
        let parent = el.parentElement;
        while (parent && parent !== document.body && parent !== document.documentElement) {
          const overflowX = window.getComputedStyle(parent).overflowX;
          if (overflowX === 'auto' || overflowX === 'scroll' || overflowX === 'hidden') {
            return true;
          }
          parent = parent.parentElement;
        }
        return false;
      };

      const candidates: Array<{ label: string; right: number }> = [];
      const elements = document.querySelectorAll<HTMLElement>('body *');
      for (const el of elements) {
        const style = window.getComputedStyle(el);
        if (style.display === 'none' || style.visibility === 'hidden') {
          continue;
        }
        if (hasScrollOrHideAncestor(el)) {
          continue;
        }
        const rect = el.getBoundingClientRect();
        if (rect.width > 0 && rect.right > innerWidth + 1) {
          const idPart = el.id ? `#${el.id}` : '';
          const classPart =
            typeof el.className === 'string' && el.className.trim() !== ''
              ? `.${el.className.trim().split(/\s+/).slice(0, 2).join('.')}`
              : '';
          candidates.push({
            label: `${el.tagName.toLowerCase()}${idPart}${classPart} (right=${Math.round(rect.right)}px, w=${Math.round(rect.width)}px, sw=${el.scrollWidth}px)`,
            right: rect.right,
          });
        }
      }
      candidates.sort((a, b) => b.right - a.right);
      for (const item of candidates.slice(0, 8)) {
        offenders.push(item.label);
      }
    }

    return { innerWidth, scrollWidth, offenders };
  });

  expect(
    metrics.scrollWidth,
    `Horizontal overflow on ${label}: scrollWidth=${metrics.scrollWidth}px > innerWidth=${metrics.innerWidth}px. Offenders: ${metrics.offenders.join(', ')}`
  ).toBeLessThanOrEqual(metrics.innerWidth);
}

export async function runAxeAudit(page: Page, label: string): Promise<void> {
  const results = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze();

  const formatted = results.violations.map((violation) => {
    const firstNode = violation.nodes[0];
    const target = firstNode ? firstNode.target.join(' ') : '(unknown)';
    const summary = firstNode?.failureSummary?.replace(/\s+/g, ' ').trim() ?? violation.help;
    return `[${label}] ${violation.id} (${violation.impact ?? 'unknown'}): ${violation.help} | target=${target} | ${summary}`;
  });

  expect(formatted, formatted.join('\n')).toEqual([]);
}
