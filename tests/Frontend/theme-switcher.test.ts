import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import { buildThemeCookieValue, isThemePreference, type ThemePreference } from '../../assets/ui/theme-switcher.ts';

describe('theme-switcher pure logic', () => {
  describe('isThemePreference', () => {
    it('accepts strictly whitelisted theme values', () => {
      const validThemes: ThemePreference[] = ['system', 'light', 'dark'];
      for (const theme of validThemes) {
        assert.equal(isThemePreference(theme), true);
      }
    });

    it('rejects unknown, tampered, empty, or undefined values', () => {
      assert.equal(isThemePreference(undefined), false);
      assert.equal(isThemePreference(''), false);
      assert.equal(isThemePreference('LIGHT'), false);
      assert.equal(isThemePreference('auto'), false);
      assert.equal(isThemePreference('dark '), false);
      assert.equal(isThemePreference('system; Path=/'), false);
    });
  });

  describe('buildThemeCookieValue', () => {
    it('builds Lax cookie string without Secure flag on non-HTTPS protocols', () => {
      assert.equal(buildThemeCookieValue('system', false), 'dp_theme=system; Path=/; Max-Age=31536000; SameSite=Lax');
      assert.equal(buildThemeCookieValue('light', false), 'dp_theme=light; Path=/; Max-Age=31536000; SameSite=Lax');
      assert.equal(buildThemeCookieValue('dark', false), 'dp_theme=dark; Path=/; Max-Age=31536000; SameSite=Lax');
    });

    it('appends Secure attribute on HTTPS protocol', () => {
      assert.equal(
        buildThemeCookieValue('dark', true),
        'dp_theme=dark; Path=/; Max-Age=31536000; SameSite=Lax; Secure'
      );
      assert.equal(
        buildThemeCookieValue('system', true),
        'dp_theme=system; Path=/; Max-Age=31536000; SameSite=Lax; Secure'
      );
    });
  });
});
