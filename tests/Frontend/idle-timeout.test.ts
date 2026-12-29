import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  calculateThrottleMs,
  computeClockOffsetMs,
  computeIdleWarningState,
  computeRemainingSeconds,
  formatCountdown,
  type IdleActiveResponse,
  type IdleExpiredResponse,
  type IdleStatusResponse,
  type IdleSyncMessage,
  type IdleWarningState,
  type IncomingActivitySyncResult,
  isIdleStatusPayload,
  isIdleSyncMessage,
  mergeIncomingActivitySync,
  parsePositiveInt,
  resolveDynamicWarningCap,
  resolveIdleWarningSeconds,
  resolveTimeoutRedirectUrl,
  stripTimeoutQueryParam,
} from '../../assets/session/idle-timeout.ts';

describe('idle-timeout pure logic', () => {
  describe('parsePositiveInt', () => {
    it('parses valid positive integer strings', () => {
      assert.equal(parsePositiveInt('900', 30), 900);
      assert.equal(parsePositiveInt('1', 30), 1);
      assert.equal(parsePositiveInt(' 045 ', 30), 45);
      assert.equal(parsePositiveInt('45px', 30), 45);
    });

    it('falls back on zero, negative, empty, non-numeric, or undefined inputs', () => {
      assert.equal(parsePositiveInt('0', 900), 900);
      assert.equal(parsePositiveInt('-15', 900), 900);
      assert.equal(parsePositiveInt('abc', 900), 900);
      assert.equal(parsePositiveInt('', 900), 900);
      assert.equal(parsePositiveInt(undefined, 900), 900);
    });
  });

  describe('formatCountdown', () => {
    it('formats seconds into MM:SS and H:MM:SS', () => {
      assert.equal(formatCountdown(0), '00:00');
      assert.equal(formatCountdown(-12), '00:00');
      assert.equal(formatCountdown(59), '00:59');
      assert.equal(formatCountdown(60), '01:00');
      assert.equal(formatCountdown(905), '15:05');
      assert.equal(formatCountdown(3599), '59:59');
      assert.equal(formatCountdown(3600), '1:00:00');
      assert.equal(formatCountdown(7265), '2:01:05');
      assert.equal(formatCountdown(12.9), '00:12');
    });
  });

  describe('calculateThrottleMs', () => {
    it('clamps keepalive throttle between 5000ms and 15000ms', () => {
      assert.equal(calculateThrottleMs(900), 15_000);
      assert.equal(calculateThrottleMs(30), 10_000);
      assert.equal(calculateThrottleMs(10), 5_000);
      assert.equal(calculateThrottleMs(0), 5_000);
    });
  });

  describe('clock skew and remaining seconds', () => {
    it('computes clock offset for ahead and behind server clocks', () => {
      assert.equal(computeClockOffsetMs(1_005_000, 1_000_000), 5_000);
      assert.equal(computeClockOffsetMs(995_000, 1_000_000), -5_000);
    });

    it('computes remaining seconds using clock offset and ceiling rounding', () => {
      const serverAheadOffset = computeClockOffsetMs(1_005_000, 1_000_000);
      assert.equal(computeRemainingSeconds(1_035_000, 1_000_000, serverAheadOffset), 30);

      const serverBehindOffset = computeClockOffsetMs(995_000, 1_000_000);
      assert.equal(computeRemainingSeconds(1_025_000, 1_000_000, serverBehindOffset), 30);

      // Fractional positive remaining time rounds up to next whole second
      assert.equal(computeRemainingSeconds(1_000_001, 1_000_000, 0), 1);

      // Expired timestamps clamp to 0
      assert.equal(computeRemainingSeconds(999_000, 1_000_000, 0), 0);
    });
  });

  describe('computeIdleWarningState', () => {
    it('classifies normal, warning, critical, and expired thresholds', () => {
      const normal: IdleWarningState = computeIdleWarningState(31, 30);
      assert.deepEqual(normal, {
        isWarning: false,
        isCritical: false,
        shouldOpenDialog: false,
        shouldCloseDialog: true,
      });

      assert.deepEqual(computeIdleWarningState(30, 30), {
        isWarning: true,
        isCritical: false,
        shouldOpenDialog: true,
        shouldCloseDialog: false,
      });

      assert.deepEqual(computeIdleWarningState(11, 30), {
        isWarning: true,
        isCritical: false,
        shouldOpenDialog: true,
        shouldCloseDialog: false,
      });

      assert.deepEqual(computeIdleWarningState(10, 30), {
        isWarning: false,
        isCritical: true,
        shouldOpenDialog: true,
        shouldCloseDialog: false,
      });

      assert.deepEqual(computeIdleWarningState(1, 30), {
        isWarning: false,
        isCritical: true,
        shouldOpenDialog: true,
        shouldCloseDialog: false,
      });

      assert.deepEqual(computeIdleWarningState(0, 30), {
        isWarning: false,
        isCritical: true,
        shouldOpenDialog: false,
        shouldCloseDialog: false,
      });

      assert.deepEqual(computeIdleWarningState(-5, 30), {
        isWarning: false,
        isCritical: true,
        shouldOpenDialog: false,
        shouldCloseDialog: false,
      });
    });
  });

  describe('payload validation', () => {
    it('accepts valid active and expired idle status payloads', () => {
      const active: IdleActiveResponse = {
        authenticated: true,
        expiresAtMs: 1_900_000,
        serverNowMs: 1_000_000,
        remainingSeconds: 900,
        timeoutSeconds: 900,
        warningSeconds: 30,
      };
      const expired: IdleExpiredResponse = {
        authenticated: false,
        expired: true,
        redirectUrl: '/login?reason=timeout',
      };
      const statuses: IdleStatusResponse[] = [active, expired];

      for (const status of statuses) {
        assert.equal(isIdleStatusPayload(status), true);
      }
    });

    it('rejects malformed idle status payloads', () => {
      assert.equal(isIdleStatusPayload(null), false);
      assert.equal(isIdleStatusPayload(undefined), false);
      assert.equal(isIdleStatusPayload('active'), false);
      assert.equal(isIdleStatusPayload({}), false);
      assert.equal(isIdleStatusPayload({ authenticated: true, expiresAtMs: '123' }), false);
      assert.equal(
        isIdleStatusPayload({
          authenticated: true,
          expiresAtMs: 1_900_000,
          serverNowMs: 1_000_000,
          timeoutSeconds: 900,
        }),
        false
      );
    });

    it('validates BroadcastChannel/storage sync messages and rejects malformed ones', () => {
      const activityMsg: IdleSyncMessage = {
        type: 'activity',
        tabId: 'tab-1',
        expiresAtMs: 2_000_000,
        serverNowMs: 1_100_000,
        timeoutSeconds: 900,
        warningSeconds: 30,
        sentAt: 1_100_000,
      };
      const logoutMsg: IdleSyncMessage = {
        type: 'logout',
        tabId: 'tab-2',
        redirectUrl: '/login?reason=timeout',
        sentAt: 1_100_000,
      };

      assert.equal(isIdleSyncMessage(activityMsg), true);
      assert.equal(isIdleSyncMessage(logoutMsg), true);

      assert.equal(isIdleSyncMessage(null), false);
      assert.equal(isIdleSyncMessage('logout'), false);
      assert.equal(isIdleSyncMessage({ type: 'unknown', tabId: 'tab-1', sentAt: 1 }), false);
      assert.equal(isIdleSyncMessage({ type: 'logout', tabId: 'tab-1', sentAt: 1 }), false);
      assert.equal(isIdleSyncMessage({ type: 'logout', tabId: 123, redirectUrl: '/login', sentAt: 1 }), false);
      assert.equal(
        isIdleSyncMessage({
          type: 'activity',
          tabId: 'tab-1',
          expiresAtMs: 2_000_000,
          serverNowMs: 1_100_000,
          timeoutSeconds: '900',
          warningSeconds: 30,
          sentAt: 1_100_000,
        }),
        false
      );
    });
  });

  describe('mergeIncomingActivitySync', () => {
    it('accepts strictly newer expiry timestamps and recalculates clock offset', () => {
      const msg: Extract<IdleSyncMessage, { type: 'activity' }> = {
        type: 'activity',
        tabId: 'other-tab',
        expiresAtMs: 2_500_000,
        serverNowMs: 1_602_000,
        timeoutSeconds: 900,
        warningSeconds: 45,
        sentAt: 1_600_000,
      };

      const merged: IncomingActivitySyncResult = mergeIncomingActivitySync(2_000_000, msg, 1_600_000);
      assert.deepEqual(merged, {
        accepted: true,
        expiresAtMs: 2_500_000,
        clockOffsetMs: 2_000,
        timeoutSeconds: 900,
        warningSeconds: 45,
      });
    });

    it('rejects equal or stale expiry timestamps to preserve monotonicity', () => {
      const equalMsg: Extract<IdleSyncMessage, { type: 'activity' }> = {
        type: 'activity',
        tabId: 'other-tab',
        expiresAtMs: 2_000_000,
        serverNowMs: 1_100_000,
        timeoutSeconds: 900,
        warningSeconds: 30,
        sentAt: 1_100_000,
      };
      const staleMsg: Extract<IdleSyncMessage, { type: 'activity' }> = {
        ...equalMsg,
        expiresAtMs: 1_999_999,
      };

      assert.deepEqual(mergeIncomingActivitySync(2_000_000, equalMsg, 1_100_000), {
        accepted: false,
        expiresAtMs: 2_000_000,
      });
      assert.deepEqual(mergeIncomingActivitySync(2_000_000, staleMsg, 1_100_000), {
        accepted: false,
        expiresAtMs: 2_000_000,
      });
    });
  });

  describe('resolveTimeoutRedirectUrl', () => {
    it('returns non-empty target URL and falls back on blank or undefined', () => {
      assert.equal(resolveTimeoutRedirectUrl('/kiosk/1/login', '/login?reason=timeout'), '/kiosk/1/login');
      assert.equal(resolveTimeoutRedirectUrl('', '/login?reason=timeout'), '/login?reason=timeout');
      assert.equal(resolveTimeoutRedirectUrl('   ', '/login?reason=timeout'), '/login?reason=timeout');
      assert.equal(resolveTimeoutRedirectUrl(undefined, '/login?reason=timeout'), '/login?reason=timeout');
    });
  });

  describe('resolveDynamicWarningCap and resolveIdleWarningSeconds (K-03)', () => {
    it('scales dynamic warning cap across all timeout tiers so 60s kiosk timeout warns at 10s', () => {
      assert.equal(resolveDynamicWarningCap(30), 10);
      assert.equal(resolveDynamicWarningCap(45), 10);
      assert.equal(resolveDynamicWarningCap(60), 10);
      assert.equal(resolveDynamicWarningCap(90), 10);
      assert.equal(resolveDynamicWarningCap(91), 20);
      assert.equal(resolveDynamicWarningCap(120), 20);
      assert.equal(resolveDynamicWarningCap(180), 20);
      assert.equal(resolveDynamicWarningCap(181), 30);
      assert.equal(resolveDynamicWarningCap(300), 30);
      assert.equal(resolveDynamicWarningCap(600), 30);
      assert.equal(resolveDynamicWarningCap(601), 60);
      assert.equal(resolveDynamicWarningCap(900), 60);
    });

    it('resolves warning seconds cleanly for kiosk and normal sessions', () => {
      // 60s kiosk timeout with 30s default -> 10s warning (dialog opens at 50s)
      assert.equal(resolveIdleWarningSeconds(60, 30, true), 10);
      assert.equal(resolveIdleWarningSeconds(60, 30, false), 10);
      assert.equal(resolveIdleWarningSeconds(45, 30, true), 10);
      assert.equal(resolveIdleWarningSeconds(90, 30, true), 10);
      assert.equal(resolveIdleWarningSeconds(120, 30, true), 20);
      assert.equal(resolveIdleWarningSeconds(180, 30, false), 20);
      assert.equal(resolveIdleWarningSeconds(300, 30, false), 30);
      assert.equal(resolveIdleWarningSeconds(600, 30, false), 30);
      // Normal 900s session honors configured 30s or 45s up to 60s cap; kiosk caps at 30s
      assert.equal(resolveIdleWarningSeconds(900, 30, false), 30);
      assert.equal(resolveIdleWarningSeconds(900, 45, false), 45);
      assert.equal(resolveIdleWarningSeconds(900, 120, false), 60);
      assert.equal(resolveIdleWarningSeconds(900, 60, true), 30);
    });
  });

  describe('stripTimeoutQueryParam (K-02)', () => {
    it('strips reason=timeout for manual logout broadcasts without breaking other query params or hashes', () => {
      assert.equal(stripTimeoutQueryParam('/kiosk/fac-1?reason=timeout'), '/kiosk/fac-1');
      assert.equal(stripTimeoutQueryParam('/login?reason=timeout'), '/login');
      assert.equal(stripTimeoutQueryParam('/kiosk/fac-1?foo=1&reason=timeout#top'), '/kiosk/fac-1?foo=1#top');
      assert.equal(stripTimeoutQueryParam('/kiosk/fac-1?reason=other'), '/kiosk/fac-1?reason=other');
      assert.equal(stripTimeoutQueryParam('/kiosk/fac-1'), '/kiosk/fac-1');
    });
  });
});
