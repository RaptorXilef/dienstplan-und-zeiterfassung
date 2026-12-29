import { parseJsonResponse, SessionExpiredError } from '../ui/json-response.ts';
import { serializeTrackedEntries } from '../ui/unsaved-changes.ts';

interface CronRevealPreset {
  name?: string;
  title?: string;
  steps?: string[];
}

interface CronRevealResponse {
  ok?: boolean;
  error?: string;
  cronUrl?: string;
  secret?: string;
  headerName?: string;
  headerLine?: string;
  method?: string;
  intervalSeconds?: number;
  timeoutSeconds?: number;
  providerPreset?: CronRevealPreset;
}

function generateCryptoHexSecret(byteLength: number): string {
  const bytes = new Uint8Array(byteLength);
  window.crypto.getRandomValues(bytes);

  return Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
}

function setStatusNotice(element: HTMLElement | null, message: string, state: 'info' | 'success' | 'error'): void {
  if (!element) {
    return;
  }

  element.textContent = message;
  element.hidden = false;
  element.classList.toggle('passkey-status-info', state === 'info');
  element.classList.toggle('passkey-status-success', state === 'success');
  element.classList.toggle('passkey-status-error', state === 'error');
}

function createCopyRow(labelText: string, valueText: string, copyButtonLabel: string): HTMLElement {
  const row = document.createElement('div');
  row.className = 'mail-cron-reveal-row';

  const label = document.createElement('strong');
  label.textContent = labelText;
  row.appendChild(label);

  const valueWrap = document.createElement('div');
  valueWrap.className = 'mail-cron-reveal-value-wrap';

  const code = document.createElement('code');
  code.className = 'mail-cron-reveal-code';
  code.textContent = valueText;
  valueWrap.appendChild(code);

  const copyBtn = document.createElement('button');
  copyBtn.type = 'button';
  copyBtn.className = 'btn btn-secondary';
  copyBtn.textContent = copyButtonLabel;

  copyBtn.addEventListener('click', () => {
    if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
      copyBtn.textContent = 'Bitte manuell kopieren';
      return;
    }

    void navigator.clipboard
      .writeText(valueText)
      .then(() => {
        copyBtn.textContent = 'Kopiert';
        window.setTimeout(() => {
          copyBtn.textContent = copyButtonLabel;
        }, 2000);
      })
      .catch(() => {
        copyBtn.textContent = 'Kopieren fehlgeschlagen';
      });
  });

  valueWrap.appendChild(copyBtn);
  row.appendChild(valueWrap);

  return row;
}

function renderRevealedCronConfig(container: HTMLElement, payload: CronRevealResponse): void {
  container.replaceChildren();

  const heading = document.createElement('h4');
  heading.textContent = 'Einmalige Anzeige: Eigener Mail-Cronjob';
  container.appendChild(heading);

  const hint = document.createElement('p');
  hint.className = 'text-muted';
  hint.textContent =
    'Speichern Sie diese Daten in Ihrem externen HTTPS-Cron-Dienst. Nach dem Schliessen dieses Dialogs wird das Geheimnis wieder ausgeblendet.';
  container.appendChild(hint);

  if (payload.cronUrl) {
    container.appendChild(createCopyRow('Cron-URL (POST)', payload.cronUrl, 'URL kopieren'));
  }

  if (payload.secret) {
    container.appendChild(createCopyRow('Cron-Geheimnis', payload.secret, 'Geheimnis kopieren'));
  }

  if (payload.headerLine) {
    container.appendChild(createCopyRow('HTTP-Header', payload.headerLine, 'Header kopieren'));
  }

  if (
    payload.providerPreset &&
    Array.isArray(payload.providerPreset.steps) &&
    payload.providerPreset.steps.length > 0
  ) {
    const presetBox = document.createElement('div');
    presetBox.className = 'mail-cron-preset-box';

    const presetTitle = document.createElement('h4');
    presetTitle.textContent = payload.providerPreset.title ?? 'Empfohlene Standardeinstellung';
    presetBox.appendChild(presetTitle);

    const list = document.createElement('ul');
    for (const step of payload.providerPreset.steps) {
      const item = document.createElement('li');
      item.textContent = step;
      list.appendChild(item);
    }
    presetBox.appendChild(list);
    container.appendChild(presetBox);
  }

  container.hidden = false;
}

export function shouldShowCustomCronSecretRow(customCronEnabled: boolean, hasStoredSecret: boolean): boolean {
  return customCronEnabled || hasStoredSecret;
}

export function isMailSettingsDirty(baselineSnapshot: string, currentSnapshot: string): boolean {
  return baselineSnapshot !== currentSnapshot;
}

function serializeMailFormState(form: HTMLFormElement): string {
  const entries: Array<readonly [string, string]> = [];
  const formData = new FormData(form);
  for (const [key, value] of formData.entries()) {
    if (key === '_token') {
      continue;
    }
    if (typeof value === 'string') {
      entries.push([key, value]);
    }
  }
  return serializeTrackedEntries(entries);
}

export function initMailSettingsForm(form: HTMLFormElement): void {
  const customCronCheckbox = form.querySelector<HTMLInputElement>('#mail-custom-cron-enabled');
  const customCronSecretRow = form.querySelector<HTMLElement>('[data-mail-custom-cron-secret-row]');
  const generateBtn = form.querySelector<HTMLButtonElement>('[data-mail-generate-cron-secret]');
  const secretInput = form.querySelector<HTMLInputElement>('[data-mail-cron-secret-input]');
  const generateStatus = form.querySelector<HTMLElement>('[data-mail-generate-cron-secret-status]');

  const syncCustomCronFields = (): void => {
    if (!customCronCheckbox || !customCronSecretRow) {
      return;
    }

    const enabled = customCronCheckbox.checked;
    const hasStoredSecret = customCronSecretRow.dataset.hasCronSecret === '1';
    customCronSecretRow.hidden = !shouldShowCustomCronSecretRow(enabled, hasStoredSecret);

    if (secretInput) {
      secretInput.disabled = !enabled;
    }
    if (generateBtn) {
      generateBtn.disabled = !enabled;
    }
  };

  const driverSelect = form.querySelector<HTMLSelectElement>('[data-mail-driver-select]');
  if (driverSelect) {
    const descriptionEl = form.querySelector<HTMLElement>('[data-mail-driver-description]');
    const sections = Array.from(form.querySelectorAll<HTMLElement>('[data-driver-section]'));

    const syncDriverFields = (): void => {
      const activeDriver = driverSelect.value;

      for (const section of sections) {
        const supportedDrivers = (section.dataset.driverSection ?? '')
          .split(/\s+/)
          .map((entry) => entry.trim())
          .filter((entry) => entry !== '');

        const isVisible = supportedDrivers.includes(activeDriver);
        section.hidden = !isVisible;
        const controls = section.querySelectorAll<HTMLInputElement | HTMLSelectElement | HTMLTextAreaElement>(
          'input, select, textarea'
        );
        for (const control of controls) {
          control.disabled = !isVisible;
        }
      }

      syncCustomCronFields();

      if (descriptionEl) {
        const selectedOption = driverSelect.selectedOptions[0];
        const description = selectedOption?.dataset.driverDescription;
        if (description) {
          descriptionEl.textContent = description;
        }
      }
    };

    driverSelect.addEventListener('change', syncDriverFields);
    syncDriverFields();
  }

  if (customCronCheckbox && customCronSecretRow) {
    customCronCheckbox.addEventListener('change', syncCustomCronFields);
    syncCustomCronFields();
  }

  const baselineSnapshot = serializeMailFormState(form);
  let formIsDirty = false;
  const testDirtyWarning = document.querySelector<HTMLElement>('[data-mail-test-dirty-warning]');
  const testForm = document.querySelector<HTMLFormElement>('[data-mail-test-form]');
  const testUnsavedDialog = document.querySelector<HTMLDialogElement>('[data-mail-test-unsaved-dialog]');
  const testConfirmSendBtn =
    testUnsavedDialog?.querySelector<HTMLButtonElement>('[data-mail-test-confirm-send]') ?? null;

  const syncDirtyState = (): void => {
    formIsDirty = isMailSettingsDirty(baselineSnapshot, serializeMailFormState(form));
    if (testDirtyWarning) {
      testDirtyWarning.hidden = !formIsDirty;
    }
  };

  form.addEventListener('input', syncDirtyState);
  form.addEventListener('change', syncDirtyState);

  if (testForm) {
    let allowDirtyTestSubmit = false;
    testForm.addEventListener('submit', (event: SubmitEvent) => {
      if (!formIsDirty || allowDirtyTestSubmit) {
        allowDirtyTestSubmit = false;
        return;
      }

      if (testUnsavedDialog && !testUnsavedDialog.open) {
        event.preventDefault();
        testUnsavedDialog.showModal();
      }
    });

    testConfirmSendBtn?.addEventListener('click', () => {
      allowDirtyTestSubmit = true;
      testForm.dataset.bypassUnsavedSubmit = '1';
      if (testUnsavedDialog?.open) {
        testUnsavedDialog.close();
      }
      testForm.requestSubmit();
    });
  }

  if (generateBtn && secretInput) {
    generateBtn.addEventListener('click', () => {
      if (typeof window.crypto === 'undefined' || typeof window.crypto.getRandomValues !== 'function') {
        setStatusNotice(
          generateStatus,
          'Dieser Browser unterstuetzt keinen kryptografischen Zufallsgenerator. Bitte geben Sie manuell ein Geheimnis (mind. 32 Zeichen) ein.',
          'error'
        );
        return;
      }

      secretInput.value = generateCryptoHexSecret(24);
      secretInput.dispatchEvent(new Event('input', { bubbles: true }));
      setStatusNotice(
        generateStatus,
        'Neues 48-Zeichen-Cron-Geheimnis wurde erzeugt. Klicken Sie unten auf "E-Mail-Konfiguration speichern", um es verschluesselt zu uebernehmen.',
        'success'
      );
    });
  }
}

export function initMailCronRevealDialog(dialog: HTMLDialogElement): void {
  const form = dialog.querySelector<HTMLFormElement>('[data-mail-cron-reveal-form]');
  if (!form) {
    return;
  }

  const statusBox = dialog.querySelector<HTMLElement>('[data-mail-cron-reveal-status]');
  const resultBox = dialog.querySelector<HTMLElement>('[data-mail-cron-reveal-result]');
  const submitBtn = form.querySelector<HTMLButtonElement>('button[type="submit"]');

  const resetSensitiveState = (): void => {
    form.reset();
    const tokenInput = form.querySelector<HTMLInputElement>('[data-step-up-token-input]');
    if (tokenInput) {
      tokenInput.value = '';
    }
    if (resultBox) {
      resultBox.replaceChildren();
      resultBox.hidden = true;
    }
    if (statusBox) {
      statusBox.textContent = '';
      statusBox.hidden = true;
    }
  };

  dialog.addEventListener('close', resetSensitiveState);

  form.addEventListener('submit', (event: SubmitEvent) => {
    event.preventDefault();

    const revealUrl = form.dataset.revealUrl;
    const csrfToken = form.dataset.csrfToken;
    if (!revealUrl || !csrfToken) {
      return;
    }

    const formData = new FormData(form);
    const currentPassword = String(formData.get('current_password') ?? '');
    const totpCode = String(formData.get('totp_code') ?? '');
    const passkeyToken = String(formData.get('step_up_passkey_token') ?? '');

    if (submitBtn) {
      submitBtn.disabled = true;
    }
    setStatusNotice(statusBox, 'Step-Up-Bestaetigung wird geprueft...', 'info');

    void fetch(revealUrl, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-CSRF-Token': csrfToken,
      },
      body: JSON.stringify({
        current_password: currentPassword,
        totp_code: totpCode,
        step_up_passkey_token: passkeyToken,
      }),
    })
      .then(async (response) => {
        const data = await parseJsonResponse<CronRevealResponse>(response);
        if (!response.ok || !data.ok) {
          setStatusNotice(statusBox, data.error ?? 'Step-Up-Bestaetigung fehlgeschlagen.', 'error');
          if (resultBox) {
            resultBox.replaceChildren();
            resultBox.hidden = true;
          }
          return;
        }

        setStatusNotice(statusBox, 'Step-Up bestaetigt. Cron-Daten wurden entschluesselt.', 'success');
        if (resultBox) {
          renderRevealedCronConfig(resultBox, data);
        }
      })
      .catch((error: unknown) => {
        if (error instanceof SessionExpiredError) {
          setStatusNotice(statusBox, error.message, 'error');
          return;
        }
        setStatusNotice(statusBox, 'Netzwerkfehler beim Abrufen der Cron-Zugangsdaten.', 'error');
      })
      .finally(() => {
        if (submitBtn) {
          submitBtn.disabled = false;
        }
      });
  });
}
