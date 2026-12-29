import { parseJsonResponse, SessionExpiredError } from '../ui/json-response.ts';

interface PublicKeyCredentialDescriptorJson {
  type: PublicKeyCredentialType;
  id: string;
  transports?: AuthenticatorTransport[];
}

interface CreationOptionsJson {
  rp: PublicKeyCredentialRpEntity;
  user: {
    id: string;
    name: string;
    displayName: string;
  };
  challenge: string;
  pubKeyCredParams: PublicKeyCredentialParameters[];
  timeout?: number;
  excludeCredentials?: PublicKeyCredentialDescriptorJson[];
  authenticatorSelection?: AuthenticatorSelectionCriteria;
  attestation?: AttestationConveyancePreference;
}

export interface RequestOptionsJson {
  challenge: string;
  timeout?: number;
  rpId?: string;
  allowCredentials?: PublicKeyCredentialDescriptorJson[];
  userVerification?: UserVerificationRequirement;
}

interface PasskeyApiResponse {
  error?: string;
  code?: string;
  redirect?: string;
}

interface CsrfRefreshResponse {
  loginToken?: string;
  passkeyToken?: string;
}

export function base64UrlToUint8Array(base64Url: string): Uint8Array<ArrayBuffer> {
  const padded = base64Url.replaceAll('-', '+').replaceAll('_', '/');
  const paddingLength = (4 - (padded.length % 4)) % 4;
  const binary = window.atob(padded + '='.repeat(paddingLength));
  const buffer = new ArrayBuffer(binary.length);
  const bytes = new Uint8Array(buffer);

  for (let i = 0; i < binary.length; i += 1) {
    bytes[i] = binary.charCodeAt(i);
  }

  return bytes;
}

export function arrayBufferToBase64Url(buffer: ArrayBuffer): string {
  const bytes = new Uint8Array(buffer);
  let binary = '';

  for (let i = 0; i < bytes.length; i += 1) {
    binary += String.fromCharCode(bytes[i] ?? 0);
  }

  return window.btoa(binary).replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/, '');
}

export function mapDescriptors(
  descriptors: PublicKeyCredentialDescriptorJson[] | undefined
): PublicKeyCredentialDescriptor[] | undefined {
  if (!descriptors || descriptors.length === 0) {
    return undefined;
  }

  return descriptors.map((descriptor) => ({
    type: descriptor.type,
    id: base64UrlToUint8Array(descriptor.id),
    ...(descriptor.transports ? { transports: descriptor.transports } : {}),
  }));
}

function setStatus(container: HTMLElement | null, message: string, isError: boolean): void {
  if (!container) {
    return;
  }

  container.textContent = message;
  container.hidden = false;
  container.classList.toggle('passkey-status-error', isError);
  container.classList.toggle('passkey-status-info', !isError);
}

export async function postJson<T>(
  url: string,
  csrfToken: string,
  body?: unknown
): Promise<{ ok: boolean; status: number; data: T }> {
  const response = await window.fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      'Content-Type': 'application/json',
      Accept: 'application/json',
      'X-CSRF-Token': csrfToken,
    },
    ...(body !== undefined ? { body: JSON.stringify(body) } : {}),
  });

  const data = await parseJsonResponse<T>(response);

  return { ok: response.ok, status: response.status, data };
}

async function refreshLoginCsrfTokens(refreshUrl: string, button: HTMLButtonElement): Promise<string | null> {
  try {
    const response = await window.fetch(refreshUrl, {
      method: 'GET',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        Accept: 'application/json',
      },
    });
    if (!response.ok) {
      return null;
    }

    const payload = (await response.json()) as CsrfRefreshResponse;
    if (typeof payload.loginToken === 'string' && payload.loginToken !== '') {
      const loginTokenInputs = document.querySelectorAll<HTMLInputElement>(
        '[data-login-csrf-input], form[action="/login"] input[name="_csrf_token"]'
      );
      for (const input of loginTokenInputs) {
        input.value = payload.loginToken;
      }
    }

    if (typeof payload.passkeyToken === 'string' && payload.passkeyToken !== '') {
      button.dataset.csrfToken = payload.passkeyToken;
      return payload.passkeyToken;
    }

    return null;
  } catch {
    return null;
  }
}

export function extractErrorMessage(error: unknown, fallback: string): string {
  if (error instanceof SessionExpiredError) {
    return error.message;
  }

  if (error instanceof DOMException && error.name === 'NotAllowedError') {
    return 'Der Passkey-Vorgang wurde abgebrochen oder ist abgelaufen.';
  }

  if (error instanceof TypeError) {
    return fallback;
  }

  if (error instanceof Error && error.message.trim() !== '') {
    return error.message;
  }

  return fallback;
}

async function handlePasskeyRegistration(button: HTMLButtonElement, statusBox: HTMLElement | null): Promise<void> {
  const optionsUrl = button.dataset.optionsUrl;
  const verifyUrl = button.dataset.verifyUrl;
  const csrfToken = button.dataset.csrfToken;

  if (!optionsUrl || !verifyUrl || !csrfToken) {
    return;
  }

  const labelInput = document.querySelector<HTMLInputElement>('[data-passkey-label-input]');
  const label = labelInput?.value.trim() || 'Passkey';
  const passwordInput = document.querySelector<HTMLInputElement>('[data-passkey-current-password-input]');
  let optionsPayload: Record<string, string> | undefined;

  if (passwordInput) {
    const currentPassword = passwordInput.value;
    if (currentPassword === '') {
      setStatus(statusBox, 'Bitte geben Sie Ihr aktuelles Passwort zur Bestaetigung ein.', true);
      passwordInput.focus();
      return;
    }
    optionsPayload = { current_password: currentPassword };
  }

  button.disabled = true;
  setStatus(statusBox, 'Bitte bestaetigen Sie den neuen Passkey auf Ihrem Geraet...', false);

  try {
    const optionsResult = await postJson<CreationOptionsJson & PasskeyApiResponse>(
      optionsUrl,
      csrfToken,
      optionsPayload
    );
    if (!optionsResult.ok) {
      setStatus(statusBox, optionsResult.data.error ?? 'Optionen konnten nicht geladen werden.', true);
      return;
    }

    const opts = optionsResult.data;
    if (!opts.rp || !opts.user?.id || !opts.challenge) {
      setStatus(statusBox, 'Ungueltige Passkey-Optionen vom Server erhalten. Bitte laden Sie die Seite neu.', true);
      return;
    }

    const publicKey: PublicKeyCredentialCreationOptions = {
      rp: opts.rp,
      user: {
        id: base64UrlToUint8Array(opts.user.id),
        name: opts.user.name,
        displayName: opts.user.displayName,
      },
      challenge: base64UrlToUint8Array(opts.challenge),
      pubKeyCredParams: opts.pubKeyCredParams,
      ...(opts.timeout !== undefined ? { timeout: opts.timeout } : {}),
      ...(opts.authenticatorSelection ? { authenticatorSelection: opts.authenticatorSelection } : {}),
      ...(opts.attestation ? { attestation: opts.attestation } : {}),
    };

    const excludeCredentials = mapDescriptors(opts.excludeCredentials);
    if (excludeCredentials) {
      publicKey.excludeCredentials = excludeCredentials;
    }

    const created = await navigator.credentials.create({ publicKey });
    if (!(created instanceof PublicKeyCredential) || !(created.response instanceof AuthenticatorAttestationResponse)) {
      setStatus(statusBox, 'Ungueltige Passkey-Antwort vom Browser erhalten.', true);
      return;
    }

    const transports = typeof created.response.getTransports === 'function' ? created.response.getTransports() : [];

    const credentialPayload = {
      id: created.id,
      rawId: arrayBufferToBase64Url(created.rawId),
      type: created.type,
      response: {
        clientDataJSON: arrayBufferToBase64Url(created.response.clientDataJSON),
        attestationObject: arrayBufferToBase64Url(created.response.attestationObject),
        transports,
      },
    };

    const verifyResult = await postJson<PasskeyApiResponse>(verifyUrl, csrfToken, {
      label,
      credential: credentialPayload,
    });

    if (!verifyResult.ok) {
      setStatus(statusBox, verifyResult.data.error ?? 'Passkey konnte nicht gespeichert werden.', true);
      return;
    }

    window.location.assign(verifyResult.data.redirect ?? '/account/security');
  } catch (error: unknown) {
    setStatus(statusBox, extractErrorMessage(error, 'Passkey-Registrierung fehlgeschlagen.'), true);
  } finally {
    button.disabled = false;
  }
}

async function handlePasskeyAssertion(button: HTMLButtonElement, statusBox: HTMLElement | null): Promise<void> {
  const optionsUrl = button.dataset.optionsUrl;
  const verifyUrl = button.dataset.verifyUrl;
  const csrfRefreshUrl = button.dataset.csrfRefreshUrl ?? '';
  let csrfToken = button.dataset.csrfToken ?? '';

  if (!optionsUrl || !verifyUrl || !csrfToken) {
    return;
  }

  button.disabled = true;
  setStatus(statusBox, 'Bitte bestaetigen Sie Ihren Passkey auf Ihrem Geraet...', false);

  try {
    let optionsResult = await postJson<RequestOptionsJson & PasskeyApiResponse>(optionsUrl, csrfToken);
    if (
      !optionsResult.ok &&
      optionsResult.status === 400 &&
      optionsResult.data.code === 'csrf_expired' &&
      csrfRefreshUrl !== ''
    ) {
      const refreshedToken = await refreshLoginCsrfTokens(csrfRefreshUrl, button);
      if (refreshedToken !== null) {
        csrfToken = refreshedToken;
        optionsResult = await postJson<RequestOptionsJson & PasskeyApiResponse>(optionsUrl, csrfToken);
      }
    }

    if (!optionsResult.ok) {
      const fallbackMessage =
        optionsResult.data.code === 'csrf_expired'
          ? 'Die Anmeldesitzung konnte nicht automatisch aktualisiert werden. Bitte laden Sie die Seite neu und versuchen Sie es erneut.'
          : 'Anmelde-Optionen konnten nicht geladen werden.';
      setStatus(statusBox, optionsResult.data.error ?? fallbackMessage, true);
      return;
    }

    const opts = optionsResult.data;
    if (!opts.challenge) {
      setStatus(statusBox, 'Ungueltige Anmelde-Optionen vom Server erhalten. Bitte laden Sie die Seite neu.', true);
      return;
    }

    const publicKey: PublicKeyCredentialRequestOptions = {
      challenge: base64UrlToUint8Array(opts.challenge),
      ...(opts.timeout !== undefined ? { timeout: opts.timeout } : {}),
      ...(opts.rpId ? { rpId: opts.rpId } : {}),
      ...(opts.userVerification ? { userVerification: opts.userVerification } : {}),
    };

    const allowCredentials = mapDescriptors(opts.allowCredentials);
    if (allowCredentials) {
      publicKey.allowCredentials = allowCredentials;
    }

    const assertion = await navigator.credentials.get({ publicKey });
    if (
      !(assertion instanceof PublicKeyCredential) ||
      !(assertion.response instanceof AuthenticatorAssertionResponse)
    ) {
      setStatus(statusBox, 'Ungueltige Passkey-Antwort vom Browser erhalten.', true);
      return;
    }

    const credentialPayload = {
      id: assertion.id,
      rawId: arrayBufferToBase64Url(assertion.rawId),
      type: assertion.type,
      response: {
        clientDataJSON: arrayBufferToBase64Url(assertion.response.clientDataJSON),
        authenticatorData: arrayBufferToBase64Url(assertion.response.authenticatorData),
        signature: arrayBufferToBase64Url(assertion.response.signature),
        userHandle: assertion.response.userHandle ? arrayBufferToBase64Url(assertion.response.userHandle) : null,
      },
    };

    const verifyResult = await postJson<PasskeyApiResponse>(verifyUrl, csrfToken, {
      credential: credentialPayload,
    });

    if (!verifyResult.ok) {
      setStatus(statusBox, verifyResult.data.error ?? 'Passkey-Anmeldung fehlgeschlagen.', true);
      if (verifyResult.data.redirect) {
        window.location.assign(verifyResult.data.redirect);
      }
      return;
    }

    window.location.assign(verifyResult.data.redirect ?? '/facilities');
  } catch (error: unknown) {
    setStatus(statusBox, extractErrorMessage(error, 'Passkey-Anmeldung fehlgeschlagen.'), true);
  } finally {
    button.disabled = false;
  }
}

function initCopyRecoveryCodes(): void {
  const copyButton = document.querySelector<HTMLButtonElement>('[data-copy-recovery-codes]');
  const list = document.querySelector<HTMLElement>('[data-recovery-codes-list]');
  const status = document.querySelector<HTMLElement>('[data-copy-recovery-status]');

  if (!copyButton || !list) {
    return;
  }

  copyButton.addEventListener('click', () => {
    const codes = Array.from(list.querySelectorAll('code'))
      .map((el) => el.textContent?.trim() ?? '')
      .filter((code) => code !== '')
      .join('\n');

    if (codes === '' || !navigator.clipboard) {
      if (status) {
        status.textContent = 'Kopieren nicht verfuegbar - bitte Codes manuell markieren.';
      }
      return;
    }

    void navigator.clipboard.writeText(codes).then(
      () => {
        if (status) {
          status.textContent = 'Wiederherstellungscodes in die Zwischenablage kopiert.';
        }
      },
      () => {
        if (status) {
          status.textContent = 'Kopieren fehlgeschlagen - bitte Codes manuell markieren.';
        }
      }
    );
  });
}

export function initPasskeyControls(): void {
  initCopyRecoveryCodes();

  const registerBtn = document.querySelector<HTMLButtonElement>('[data-passkey-register-btn]');
  const loginBtn = document.querySelector<HTMLButtonElement>('[data-passkey-login-btn]');
  const mfaBtn = document.querySelector<HTMLButtonElement>('[data-passkey-mfa-btn]');

  if (!registerBtn && !loginBtn && !mfaBtn) {
    return;
  }

  const supported = typeof window.PublicKeyCredential !== 'undefined' && typeof navigator.credentials !== 'undefined';

  if (!supported) {
    const sections = document.querySelectorAll<HTMLElement>('[data-passkey-section]');
    for (const section of sections) {
      const status = section.querySelector<HTMLElement>('[data-passkey-status]');
      const buttons = section.querySelectorAll<HTMLButtonElement>('button[data-options-url]');
      for (const btn of buttons) {
        btn.disabled = true;
      }
      setStatus(status, 'Dieser Browser unterstuetzt keine WebAuthn-Passkeys.', true);
    }
    return;
  }

  if (registerBtn) {
    const status =
      registerBtn.closest('[data-passkey-section]')?.querySelector<HTMLElement>('[data-passkey-status]') ?? null;
    registerBtn.addEventListener('click', () => {
      void handlePasskeyRegistration(registerBtn, status);
    });
  }

  if (loginBtn) {
    const status =
      loginBtn.closest('[data-passkey-section]')?.querySelector<HTMLElement>('[data-passkey-status]') ?? null;
    loginBtn.addEventListener('click', () => {
      void handlePasskeyAssertion(loginBtn, status);
    });
  }

  if (mfaBtn) {
    const status =
      mfaBtn.closest('[data-passkey-section]')?.querySelector<HTMLElement>('[data-passkey-status]') ?? null;
    mfaBtn.addEventListener('click', () => {
      void handlePasskeyAssertion(mfaBtn, status);
    });
  }
}
