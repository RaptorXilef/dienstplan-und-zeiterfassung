import {
  arrayBufferToBase64Url,
  base64UrlToUint8Array,
  extractErrorMessage,
  mapDescriptors,
  postJson,
  type RequestOptionsJson,
} from './passkeys.ts';

interface StepUpApiResponse {
  ok?: boolean;
  proofToken?: string;
  error?: string;
}

function setStepUpStatus(container: HTMLElement | null, message: string, state: 'info' | 'success' | 'error'): void {
  if (!container) {
    return;
  }

  container.textContent = message;
  container.hidden = false;
  container.classList.toggle('passkey-status-info', state === 'info');
  container.classList.toggle('passkey-status-success', state === 'success');
  container.classList.toggle('passkey-status-error', state === 'error');
}

async function handleStepUpPasskey(
  button: HTMLButtonElement,
  tokenInput: HTMLInputElement | null,
  statusBox: HTMLElement | null
): Promise<void> {
  const action = button.dataset.action;
  const optionsUrl = button.dataset.optionsUrl;
  const verifyUrl = button.dataset.verifyUrl;
  const csrfToken = button.dataset.csrfToken;

  if (!action || !optionsUrl || !verifyUrl || !csrfToken) {
    return;
  }

  button.disabled = true;
  if (tokenInput) {
    tokenInput.value = '';
  }
  setStepUpStatus(statusBox, 'Bitte bestaetigen Sie Ihren Passkey auf Ihrem Geraet...', 'info');

  try {
    const optionsResult = await postJson<RequestOptionsJson & StepUpApiResponse>(optionsUrl, csrfToken, {
      action,
    });

    if (!optionsResult.ok) {
      setStepUpStatus(statusBox, optionsResult.data.error ?? 'Step-Up-Optionen konnten nicht geladen werden.', 'error');
      return;
    }

    const opts = optionsResult.data;
    if (!opts.challenge) {
      setStepUpStatus(
        statusBox,
        'Ungueltige Step-Up-Optionen vom Server erhalten. Bitte laden Sie die Seite neu.',
        'error'
      );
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
      setStepUpStatus(statusBox, 'Ungueltige Passkey-Antwort vom Browser erhalten.', 'error');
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

    const verifyResult = await postJson<StepUpApiResponse>(verifyUrl, csrfToken, {
      action,
      credential: credentialPayload,
    });

    if (!verifyResult.ok || !verifyResult.data.proofToken) {
      setStepUpStatus(statusBox, verifyResult.data.error ?? 'Passkey-Bestaetigung fehlgeschlagen.', 'error');
      return;
    }

    if (tokenInput) {
      tokenInput.value = verifyResult.data.proofToken;
    }

    setStepUpStatus(statusBox, 'Passkey bestaetigt - jetzt Passwort eingeben und Aktion ausfuehren', 'success');
  } catch (error: unknown) {
    setStepUpStatus(statusBox, extractErrorMessage(error, 'Passkey-Bestaetigung fehlgeschlagen.'), 'error');
  } finally {
    button.disabled = false;
  }
}

export function initStepUpControls(): void {
  const buttons = document.querySelectorAll<HTMLButtonElement>('[data-step-up-passkey-btn]');
  if (buttons.length === 0) {
    return;
  }

  const supported = typeof window.PublicKeyCredential !== 'undefined' && typeof navigator.credentials !== 'undefined';

  for (const button of buttons) {
    const section = button.closest<HTMLElement>('[data-step-up-section]');
    const tokenInput = section?.querySelector<HTMLInputElement>('[data-step-up-token-input]') ?? null;
    const statusBox = section?.querySelector<HTMLElement>('[data-step-up-status]') ?? null;

    if (!supported) {
      button.disabled = true;
      setStepUpStatus(statusBox, 'Dieser Browser unterstuetzt keine WebAuthn-Passkeys.', 'error');
      continue;
    }

    button.addEventListener('click', () => {
      void handleStepUpPasskey(button, tokenInput, statusBox);
    });
  }
}
