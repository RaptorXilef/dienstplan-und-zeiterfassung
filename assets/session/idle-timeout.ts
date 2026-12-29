export type IdleActiveResponse = {
  authenticated: true;
  expiresAtMs: number;
  serverNowMs: number;
  remainingSeconds: number;
  timeoutSeconds: number;
  warningSeconds: number;
};

export type IdleExpiredResponse = {
  authenticated: false;
  expired?: boolean;
  redirectUrl?: string;
};

export type IdleStatusResponse = IdleActiveResponse | IdleExpiredResponse;

export type IdleSyncMessage =
  | {
      type: 'activity';
      tabId: string;
      expiresAtMs: number;
      serverNowMs: number;
      timeoutSeconds: number;
      warningSeconds: number;
      sentAt: number;
    }
  | {
      type: 'logout';
      tabId: string;
      redirectUrl: string;
      sentAt: number;
    };

export interface IdleWarningState {
  isWarning: boolean;
  isCritical: boolean;
  shouldOpenDialog: boolean;
  shouldCloseDialog: boolean;
}

export interface IncomingActivitySyncResult {
  accepted: boolean;
  expiresAtMs: number;
  clockOffsetMs?: number;
  timeoutSeconds?: number;
  warningSeconds?: number;
}

export function parsePositiveInt(raw: string | undefined, fallback: number): number {
  if (!raw) {
    return fallback;
  }

  const parsed = Number.parseInt(raw, 10);
  return Number.isFinite(parsed) && parsed > 0 ? parsed : fallback;
}

export function formatCountdown(totalSeconds: number): string {
  const clamped = Math.max(0, Math.floor(totalSeconds));
  const hours = Math.floor(clamped / 3600);
  const minutes = Math.floor((clamped % 3600) / 60);
  const seconds = clamped % 60;

  const pad = (value: number): string => String(value).padStart(2, '0');
  if (hours > 0) {
    return `${hours}:${pad(minutes)}:${pad(seconds)}`;
  }

  return `${pad(minutes)}:${pad(seconds)}`;
}

export function computeClockOffsetMs(serverNowMs: number, clientNowMs: number): number {
  return serverNowMs - clientNowMs;
}

export function calculateThrottleMs(timeoutSeconds: number): number {
  return Math.min(15_000, Math.max(5_000, Math.floor((timeoutSeconds * 1000) / 3)));
}

export function computeRemainingSeconds(expiresAtMs: number, nowMs: number, clockOffsetMs: number): number {
  return Math.max(0, Math.ceil((expiresAtMs - (nowMs + clockOffsetMs)) / 1000));
}

export function resolveDynamicWarningCap(timeoutSeconds: number): number {
  const safeTimeout = Math.max(1, Math.floor(timeoutSeconds));
  const tierCap = safeTimeout <= 90 ? 10 : safeTimeout <= 180 ? 20 : safeTimeout <= 600 ? 30 : 60;
  const strictHalfCap = Math.max(5, Math.floor((safeTimeout - 1) / 2));

  return Math.min(tierCap, strictHalfCap);
}

export function resolveIdleWarningSeconds(
  timeoutSeconds: number,
  configuredWarningSeconds: number,
  isKiosk = false
): number {
  const safeTimeout = Math.max(1, Math.floor(timeoutSeconds));
  const bounded = Math.max(5, Math.min(300, Math.floor(configuredWarningSeconds)));
  const halfCap = Math.max(5, Math.floor(safeTimeout / 2));
  const dynamicCap = resolveDynamicWarningCap(safeTimeout);
  const effectiveCap = isKiosk ? Math.min(dynamicCap, 30) : dynamicCap;

  return Math.min(bounded, halfCap, effectiveCap);
}

export function stripTimeoutQueryParam(url: string): string {
  const trimmed = url.trim();
  if (trimmed === '') {
    return trimmed;
  }

  const hashIndex = trimmed.indexOf('#');
  const withoutHash = hashIndex >= 0 ? trimmed.slice(0, hashIndex) : trimmed;
  const hashPart = hashIndex >= 0 ? trimmed.slice(hashIndex) : '';
  const queryIndex = withoutHash.indexOf('?');
  if (queryIndex < 0) {
    return trimmed;
  }

  const basePath = withoutHash.slice(0, queryIndex);
  const params = new URLSearchParams(withoutHash.slice(queryIndex + 1));
  if (params.get('reason') === 'timeout') {
    params.delete('reason');
  }
  const remainingQuery = params.toString();

  return `${basePath}${remainingQuery !== '' ? `?${remainingQuery}` : ''}${hashPart}`;
}

export function computeIdleWarningState(remainingSeconds: number, warningSeconds: number): IdleWarningState {
  const clamped = Math.max(0, Math.floor(remainingSeconds));
  return {
    isWarning: clamped <= warningSeconds && clamped > 10,
    isCritical: clamped <= 10,
    shouldOpenDialog: clamped <= warningSeconds && clamped > 0,
    shouldCloseDialog: clamped > warningSeconds,
  };
}

export function mergeIncomingActivitySync(
  currentExpiresAtMs: number,
  message: Extract<IdleSyncMessage, { type: 'activity' }>,
  nowMs: number
): IncomingActivitySyncResult {
  if (message.expiresAtMs <= currentExpiresAtMs) {
    return {
      accepted: false,
      expiresAtMs: currentExpiresAtMs,
    };
  }

  return {
    accepted: true,
    expiresAtMs: message.expiresAtMs,
    clockOffsetMs: computeClockOffsetMs(message.serverNowMs, nowMs),
    timeoutSeconds: message.timeoutSeconds,
    warningSeconds: message.warningSeconds,
  };
}

export function resolveTimeoutRedirectUrl(targetUrl: string | undefined, defaultRedirectUrl: string): string {
  return targetUrl && targetUrl.trim() !== '' ? targetUrl : defaultRedirectUrl;
}

export function isIdleStatusPayload(data: unknown): data is IdleStatusResponse {
  if (typeof data !== 'object' || data === null) {
    return false;
  }

  const candidate = data as Record<string, unknown>;
  if (candidate.authenticated === false) {
    return true;
  }

  return (
    candidate.authenticated === true &&
    typeof candidate.expiresAtMs === 'number' &&
    typeof candidate.serverNowMs === 'number' &&
    typeof candidate.timeoutSeconds === 'number' &&
    typeof candidate.warningSeconds === 'number'
  );
}

export function isIdleSyncMessage(data: unknown): data is IdleSyncMessage {
  if (typeof data !== 'object' || data === null) {
    return false;
  }

  const candidate = data as Record<string, unknown>;
  if (typeof candidate.tabId !== 'string' || typeof candidate.sentAt !== 'number') {
    return false;
  }

  if (candidate.type === 'logout') {
    return typeof candidate.redirectUrl === 'string';
  }

  if (candidate.type === 'activity') {
    return (
      typeof candidate.expiresAtMs === 'number' &&
      typeof candidate.serverNowMs === 'number' &&
      typeof candidate.timeoutSeconds === 'number' &&
      typeof candidate.warningSeconds === 'number'
    );
  }

  return false;
}

export function initIdleTimeout(): void {
  const rootElement = document.querySelector<HTMLElement>('[data-idle-timeout-root]');
  if (!(rootElement instanceof HTMLDialogElement)) {
    return;
  }

  const dialog = rootElement;
  const scope = dialog.dataset.idleScope ?? 'normal';
  const facilityId = dialog.dataset.idleFacilityId ?? '';
  const statusUrl = dialog.dataset.idleStatusUrl ?? '';
  const keepaliveUrl = dialog.dataset.idleKeepaliveUrl ?? '';
  const keepaliveCsrf = dialog.dataset.idleKeepaliveCsrf ?? '';
  const defaultRedirectUrl = dialog.dataset.idleRedirectUrl ?? '/login?reason=timeout';

  if (!statusUrl || !keepaliveUrl || !keepaliveCsrf) {
    return;
  }

  const initialServerNowMs = parsePositiveInt(dialog.dataset.idleServerNowMs, Date.now());
  const initialTimeoutSeconds = parsePositiveInt(dialog.dataset.idleTimeoutSeconds, 900);
  const initialWarningSeconds = parsePositiveInt(dialog.dataset.idleWarningSeconds, 30);
  const initialExpiresAtMs = parsePositiveInt(
    dialog.dataset.idleExpiresAtMs,
    initialServerNowMs + initialTimeoutSeconds * 1000
  );

  const isKioskScope = scope === 'kiosk';
  let clockOffsetMs = computeClockOffsetMs(initialServerNowMs, Date.now());
  let expiresAtMs = initialExpiresAtMs;
  let timeoutSeconds = initialTimeoutSeconds;
  let warningSeconds = resolveIdleWarningSeconds(initialTimeoutSeconds, initialWarningSeconds, isKioskScope);
  let hasPendingActivity = false;
  let lastKeepaliveSentAt = Date.now();
  let keepaliveInFlight = false;
  let resyncInFlight = false;
  let expiryCheckInFlight = false;
  let redirected = false;
  let manualLogoutInProgress = false;
  let keepaliveTimerId: number | null = null;
  let resyncDebounceTimerId: number | null = null;
  let tickIntervalId: number | null = null;
  let resyncAbortController: AbortController | null = null;

  const tabId = `${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
  const channelScope = facilityId ? `${scope}-${facilityId}` : scope;
  const channelName = `dienstplan-idle-${channelScope}`;
  const storageKey = `dp_idle_sync_${channelScope}`;

  const countdownPills = Array.from(document.querySelectorAll<HTMLElement>('[data-idle-countdown]'));
  const countdownValues = Array.from(document.querySelectorAll<HTMLElement>('[data-idle-countdown-value]'));
  const dialogCountdown = dialog.querySelector<HTMLElement>('[data-idle-dialog-countdown]');
  const stayLoggedInButton = dialog.querySelector<HTMLButtonElement>('[data-idle-stay-logged-in]');

  let channel: BroadcastChannel | null = null;
  if (typeof BroadcastChannel === 'function') {
    try {
      channel = new BroadcastChannel(channelName);
    } catch {
      channel = null;
    }
  }

  const getServerNowMs = (): number => Date.now() + clockOffsetMs;
  const getRemainingMs = (): number => expiresAtMs - getServerNowMs();
  const getThrottleMs = (): number => calculateThrottleMs(timeoutSeconds);

  const broadcastMessage = (message: IdleSyncMessage): void => {
    if (channel !== null) {
      try {
        channel.postMessage(message);
      } catch {
        // Ignore channel errors when unloading
      }
    }

    try {
      window.localStorage.setItem(storageKey, JSON.stringify(message));
    } catch {
      // Ignore storage quota or private-mode restrictions
    }
  };

  const redirectToTimeout = (targetUrl: string | undefined, shouldBroadcast: boolean): void => {
    if (redirected) {
      return;
    }

    redirected = true;
    const destination = resolveTimeoutRedirectUrl(targetUrl, defaultRedirectUrl);

    if (shouldBroadcast) {
      broadcastMessage({
        type: 'logout',
        tabId,
        redirectUrl: destination,
        sentAt: Date.now(),
      });
    }

    if (dialog.open) {
      dialog.close();
    }

    window.location.assign(destination);
  };

  const applyServerSnapshot = (payload: IdleActiveResponse): void => {
    clockOffsetMs = computeClockOffsetMs(payload.serverNowMs, Date.now());
    expiresAtMs = payload.expiresAtMs;
    timeoutSeconds = payload.timeoutSeconds;
    warningSeconds = resolveIdleWarningSeconds(payload.timeoutSeconds, payload.warningSeconds, isKioskScope);
  };

  const renderUi = (): void => {
    const remainingSeconds = computeRemainingSeconds(expiresAtMs, Date.now(), clockOffsetMs);
    const formatted = formatCountdown(remainingSeconds);
    const { isWarning, isCritical, shouldOpenDialog, shouldCloseDialog } = computeIdleWarningState(
      remainingSeconds,
      warningSeconds
    );

    for (const pill of countdownPills) {
      pill.hidden = false;
      pill.classList.toggle('is-warning', isWarning);
      pill.classList.toggle('is-critical', isCritical);
    }

    for (const valueEl of countdownValues) {
      valueEl.textContent = formatted;
    }

    if (dialogCountdown !== null) {
      dialogCountdown.textContent = `${remainingSeconds} ${remainingSeconds === 1 ? 'Sekunde' : 'Sekunden'}`;
    }

    if (shouldOpenDialog) {
      if (!dialog.open) {
        dialog.showModal();
      }
    } else if (shouldCloseDialog && dialog.open) {
      dialog.close();
    }
  };

  const sendKeepalive = async (force: boolean): Promise<void> => {
    if (redirected || keepaliveInFlight) {
      return;
    }

    if (!force && (!hasPendingActivity || dialog.open)) {
      return;
    }

    keepaliveInFlight = true;
    hasPendingActivity = false;
    lastKeepaliveSentAt = Date.now();
    if (keepaliveTimerId !== null) {
      window.clearTimeout(keepaliveTimerId);
      keepaliveTimerId = null;
    }

    if (force && stayLoggedInButton !== null) {
      stayLoggedInButton.disabled = true;
    }

    try {
      const response = await fetch(keepaliveUrl, {
        method: 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          Accept: 'application/json',
          'Content-Type': 'application/json',
          'X-CSRF-Token': keepaliveCsrf,
        },
        body: JSON.stringify({ _token: keepaliveCsrf }),
      });

      let payload: unknown = null;
      try {
        payload = await response.json();
      } catch {
        payload = null;
      }

      if (redirected || manualLogoutInProgress) {
        return;
      }

      if (response.status === 401) {
        const redirectTarget =
          isIdleStatusPayload(payload) && !payload.authenticated ? payload.redirectUrl : defaultRedirectUrl;
        redirectToTimeout(redirectTarget, true);
        return;
      }

      if (response.ok && isIdleStatusPayload(payload) && payload.authenticated) {
        applyServerSnapshot(payload);
        broadcastMessage({
          type: 'activity',
          tabId,
          expiresAtMs: payload.expiresAtMs,
          serverNowMs: payload.serverNowMs,
          timeoutSeconds: payload.timeoutSeconds,
          warningSeconds: payload.warningSeconds,
          sentAt: Date.now(),
        });
        renderUi();
      }
    } catch {
      // Transient offline error: next visibility/online/tick will resync
    } finally {
      keepaliveInFlight = false;
      if (stayLoggedInButton !== null) {
        stayLoggedInButton.disabled = false;
      }
    }
  };

  const resyncFromServer = async (isExpiryVerification: boolean): Promise<void> => {
    if (redirected || manualLogoutInProgress) {
      return;
    }

    if (isExpiryVerification) {
      if (expiryCheckInFlight) {
        return;
      }
      expiryCheckInFlight = true;
    } else {
      if (resyncInFlight) {
        return;
      }
      resyncInFlight = true;
    }

    if (resyncAbortController !== null) {
      resyncAbortController.abort();
    }
    const controller = new AbortController();
    resyncAbortController = controller;

    try {
      const response = await fetch(statusUrl, {
        method: 'GET',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
          Accept: 'application/json',
        },
        signal: controller.signal,
      });

      if (redirected || manualLogoutInProgress || controller.signal.aborted) {
        return;
      }

      let payload: unknown = null;
      try {
        payload = await response.json();
      } catch {
        payload = null;
      }

      if (redirected || manualLogoutInProgress || controller.signal.aborted) {
        return;
      }

      if (response.status === 401) {
        const redirectTarget =
          isIdleStatusPayload(payload) && !payload.authenticated ? payload.redirectUrl : defaultRedirectUrl;
        redirectToTimeout(redirectTarget, true);
        return;
      }

      if (response.ok && isIdleStatusPayload(payload)) {
        if (!payload.authenticated) {
          redirectToTimeout(payload.redirectUrl, true);
          return;
        }

        applyServerSnapshot(payload);
        renderUi();

        if (isExpiryVerification && getRemainingMs() <= 0) {
          redirectToTimeout(defaultRedirectUrl, true);
        }
      } else if (isExpiryVerification) {
        redirectToTimeout(defaultRedirectUrl, true);
      }
    } catch (error: unknown) {
      if ((error instanceof DOMException && error.name === 'AbortError') || redirected || manualLogoutInProgress) {
        return;
      }
      if (isExpiryVerification) {
        redirectToTimeout(defaultRedirectUrl, false);
      }
    } finally {
      if (resyncAbortController === controller) {
        resyncAbortController = null;
      }
      if (isExpiryVerification) {
        expiryCheckInFlight = false;
      } else {
        resyncInFlight = false;
      }
    }
  };

  const scheduleWakeupResync = (): void => {
    if (redirected) {
      return;
    }

    if (resyncDebounceTimerId !== null) {
      window.clearTimeout(resyncDebounceTimerId);
    }

    resyncDebounceTimerId = window.setTimeout(() => {
      resyncDebounceTimerId = null;
      void resyncFromServer(false);
    }, 500);
  };

  const handleUserActivity = (): void => {
    if (redirected || dialog.open) {
      return;
    }

    hasPendingActivity = true;
    expiresAtMs = getServerNowMs() + timeoutSeconds * 1000;
    renderUi();

    const throttleMs = getThrottleMs();
    const elapsedSinceLast = Date.now() - lastKeepaliveSentAt;
    if (elapsedSinceLast >= throttleMs) {
      void sendKeepalive(false);
    } else if (keepaliveTimerId === null) {
      keepaliveTimerId = window.setTimeout(() => {
        keepaliveTimerId = null;
        void sendKeepalive(false);
      }, throttleMs - elapsedSinceLast);
    }
  };

  const handleIncomingSyncMessage = (data: unknown): void => {
    if (!isIdleSyncMessage(data) || data.tabId === tabId) {
      return;
    }

    if (data.type === 'logout') {
      redirectToTimeout(data.redirectUrl, false);
      return;
    }

    const nowMs = Date.now();
    const merged = mergeIncomingActivitySync(expiresAtMs, data, nowMs);
    if (merged.accepted) {
      clockOffsetMs = merged.clockOffsetMs ?? clockOffsetMs;
      expiresAtMs = merged.expiresAtMs;
      timeoutSeconds = merged.timeoutSeconds ?? timeoutSeconds;
      warningSeconds = resolveIdleWarningSeconds(timeoutSeconds, merged.warningSeconds ?? warningSeconds, isKioskScope);
      hasPendingActivity = false;
      lastKeepaliveSentAt = nowMs;
      renderUi();
    }
  };

  if (channel !== null) {
    channel.addEventListener('message', (event: MessageEvent) => {
      handleIncomingSyncMessage(event.data);
    });
  }

  window.addEventListener('storage', (event: StorageEvent) => {
    if (event.key !== storageKey || !event.newValue) {
      return;
    }

    try {
      handleIncomingSyncMessage(JSON.parse(event.newValue));
    } catch {
      // Ignore malformed storage values
    }
  });

  // Prevent dismissing the active warning dialog via ESC
  dialog.addEventListener('cancel', (event: Event) => {
    event.preventDefault();
  });

  if (stayLoggedInButton !== null) {
    stayLoggedInButton.addEventListener('click', () => {
      void sendKeepalive(true);
    });
  }

  for (const logoutForm of document.querySelectorAll<HTMLFormElement>('[data-idle-logout-form]')) {
    logoutForm.addEventListener('submit', (event: SubmitEvent) => {
      if (manualLogoutInProgress) {
        event.preventDefault();
        return;
      }

      manualLogoutInProgress = true;
      redirected = true;

      if (keepaliveTimerId !== null) {
        window.clearTimeout(keepaliveTimerId);
        keepaliveTimerId = null;
      }
      if (resyncDebounceTimerId !== null) {
        window.clearTimeout(resyncDebounceTimerId);
        resyncDebounceTimerId = null;
      }
      if (tickIntervalId !== null) {
        window.clearInterval(tickIntervalId);
        tickIntervalId = null;
      }
      if (resyncAbortController !== null) {
        resyncAbortController.abort();
        resyncAbortController = null;
      }

      broadcastMessage({
        type: 'logout',
        tabId,
        redirectUrl: stripTimeoutQueryParam(defaultRedirectUrl),
        sentAt: Date.now(),
      });
    });
  }

  const passiveActivityEvents: ReadonlyArray<keyof WindowEventMap> = [
    'click',
    'keydown',
    'pointerdown',
    'touchstart',
    'scroll',
  ];
  for (const eventName of passiveActivityEvents) {
    window.addEventListener(eventName, handleUserActivity, { passive: true });
  }

  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible') {
      scheduleWakeupResync();
    }
  });
  window.addEventListener('focus', scheduleWakeupResync);
  window.addEventListener('online', scheduleWakeupResync);

  renderUi();

  tickIntervalId = window.setInterval(() => {
    if (redirected || manualLogoutInProgress) {
      return;
    }

    renderUi();

    if (getRemainingMs() <= 0) {
      void resyncFromServer(true);
    }
  }, 1000);
}
