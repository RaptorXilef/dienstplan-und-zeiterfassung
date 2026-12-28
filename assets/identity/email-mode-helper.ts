export interface FictionalEmailSuggestionOptions {
  personnelNumber?: string;
  displayName?: string;
  carrierShortCode?: string;
  carrierDomainSuffix?: string;
  fallbackDomain?: string;
}

const DEFAULT_FALLBACK_DOMAIN = 'einrichtung.local';

export function normalizeLoginLocalPart(value: string): string {
  return value
    .trim()
    .toLowerCase()
    .replace(/ä/g, 'ae')
    .replace(/ö/g, 'oe')
    .replace(/ü/g, 'ue')
    .replace(/ß/g, 'ss')
    .replace(/\s+/g, '.')
    .replace(/[^a-z0-9._-]/g, '')
    .replace(/\.{2,}/g, '.')
    .replace(/^[._-]+|[._-]+$/g, '');
}

export function resolveFictionalLoginDomain(
  carrierShortCode?: string,
  carrierDomainSuffix?: string,
  fallbackDomain?: string
): string {
  const shortCode = (carrierShortCode ?? '').trim().toLowerCase();
  if (shortCode !== '') {
    const suffix = (carrierDomainSuffix ?? 'de').trim().toLowerCase() || 'de';
    return `${shortCode}.${suffix}`;
  }

  const normalizedFallback = (fallbackDomain ?? '').trim().toLowerCase();
  return normalizedFallback !== '' ? normalizedFallback : DEFAULT_FALLBACK_DOMAIN;
}

export function buildFictionalEmailSuggestion(options: FictionalEmailSuggestionOptions): string {
  const domain = resolveFictionalLoginDomain(
    options.carrierShortCode,
    options.carrierDomainSuffix,
    options.fallbackDomain
  );

  const fromPnr = normalizeLoginLocalPart(options.personnelNumber ?? '');
  if (fromPnr !== '') {
    return `${fromPnr}@${domain}`;
  }

  const fromName = normalizeLoginLocalPart(options.displayName ?? '');
  if (fromName !== '') {
    return `${fromName}@${domain}`;
  }

  return `mitarbeiter@${domain}`;
}

function randomInt(maxExclusive: number): number {
  if (maxExclusive <= 1) {
    return 0;
  }

  const limit = Math.floor(0x1_0000_0000 / maxExclusive) * maxExclusive;
  const buffer = new Uint32Array(1);
  let value = 0;

  do {
    globalThis.crypto.getRandomValues(buffer);
    value = buffer[0] ?? 0;
  } while (value >= limit);

  return value % maxExclusive;
}

export function generateSecurePassword(length = 16): string {
  const targetLength = Math.max(12, Math.min(32, length));
  const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
  const lower = 'abcdefghijkmnopqrstuvwxyz';
  const digits = '23456789';
  const symbols = '!@#$%&*-_=+?';
  const all = upper + lower + digits + symbols;

  const chars: string[] = [
    upper[randomInt(upper.length)] ?? 'A',
    lower[randomInt(lower.length)] ?? 'a',
    digits[randomInt(digits.length)] ?? '7',
    symbols[randomInt(symbols.length)] ?? '!',
  ];

  while (chars.length < targetLength) {
    chars.push(all[randomInt(all.length)] ?? 'k');
  }

  for (let i = chars.length - 1; i > 0; i -= 1) {
    const swapIdx = randomInt(i + 1);
    const current = chars[i];
    const swap = chars[swapIdx];
    if (current !== undefined && swap !== undefined) {
      chars[i] = swap;
      chars[swapIdx] = current;
    }
  }

  return chars.join('');
}

export function wirePasswordFieldHelpers(container: ParentNode): void {
  const toggleButtons = container.querySelectorAll<HTMLButtonElement>('[data-password-toggle]');
  for (const button of toggleButtons) {
    if (button.dataset.passwordToggleBound === '1') {
      continue;
    }

    const targetId = button.dataset.passwordTarget ?? '';
    if (targetId === '') {
      continue;
    }

    const input = document.getElementById(targetId);
    if (!(input instanceof HTMLInputElement)) {
      continue;
    }

    button.dataset.passwordToggleBound = '1';
    button.addEventListener('click', () => {
      const reveal = input.type === 'password';
      input.type = reveal ? 'text' : 'password';
      button.setAttribute('aria-pressed', reveal ? 'true' : 'false');
      button.textContent = reveal ? 'Verbergen' : 'Anzeigen';
    });
  }

  const generateButtons = container.querySelectorAll<HTMLButtonElement>('[data-password-generate]');
  for (const button of generateButtons) {
    if (button.dataset.passwordGenerateBound === '1') {
      continue;
    }

    const targetId = button.dataset.passwordTarget ?? '';
    if (targetId === '') {
      continue;
    }

    const input = document.getElementById(targetId);
    if (!(input instanceof HTMLInputElement)) {
      continue;
    }

    button.dataset.passwordGenerateBound = '1';
    button.addEventListener('click', () => {
      input.value = generateSecurePassword(16);
      input.type = 'text';
      const matchingToggle = container.querySelector<HTMLButtonElement>(
        `[data-password-toggle][data-password-target="${targetId}"]`
      );
      if (matchingToggle) {
        matchingToggle.setAttribute('aria-pressed', 'true');
        matchingToggle.textContent = 'Verbergen';
      }
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.focus();
    });
  }
}
