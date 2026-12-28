const HEX_COLOR_RE = /^#[0-9a-f]{6}$/i;
const SAFE_PREFIX_RE = /^[a-z0-9_-]+$/i;

let previewStyleSheet: CSSStyleSheet | null = null;
const activePreviewRules = new Map<string, string>();

function ensurePreviewStyleSheet(): CSSStyleSheet | null {
  if (previewStyleSheet) {
    return previewStyleSheet;
  }

  try {
    const sheet = new CSSStyleSheet();
    document.adoptedStyleSheets = [...document.adoptedStyleSheets, sheet];
    previewStyleSheet = sheet;
    return sheet;
  } catch {
    return null;
  }
}

function flushPreviewRules(): void {
  const sheet = ensurePreviewStyleSheet();
  if (!sheet) {
    return;
  }

  const combined = Array.from(activePreviewRules.values()).join('\n');
  sheet.replaceSync(combined);
}

function updatePreviewCssRule(prefix: string, textColor: string | null, bgColor: string | null): void {
  if (!SAFE_PREFIX_RE.test(prefix)) {
    return;
  }

  const declarations: string[] = [];
  if (textColor && HEX_COLOR_RE.test(textColor)) {
    declarations.push(`--code-fg: ${textColor.toLowerCase()};`);
  }
  if (bgColor && HEX_COLOR_RE.test(bgColor)) {
    declarations.push(`--code-bg: ${bgColor.toLowerCase()};`);
  }

  if (declarations.length === 0) {
    activePreviewRules.delete(prefix);
  } else {
    activePreviewRules.set(prefix, `.schedule-code-live-preview--${prefix} { ${declarations.join(' ')} }`);
  }

  flushPreviewRules();
}

export function initScheduleCodeForms(): void {
  const forms = document.querySelectorAll<HTMLFormElement>('[data-schedule-code-form]');

  for (const form of forms) {
    const prefix = form.dataset.scheduleCodeForm ?? '';
    const codeInput = form.querySelector<HTMLInputElement>('[data-code-input]');
    const fullNameInput = form.querySelector<HTMLInputElement>('[data-full-name-input]');
    const effectSelect = form.querySelector<HTMLSelectElement>('select[name="effect"]');
    const counterSelect = form.querySelector<HTMLSelectElement>('select[name="counter"]');
    const factorRow = form.querySelector<HTMLElement>('[data-schedule-code-factor-row]');
    const useTextCheckbox = form.querySelector<HTMLInputElement>('[data-use-text-color]');
    const textColorInput = form.querySelector<HTMLInputElement>('[data-text-color-input]');
    const textColorPickerWrap = form.querySelector<HTMLElement>('[data-text-color-picker-wrap]');
    const textColorLabel = form.querySelector<HTMLElement>('[data-text-color-label]');
    const resetTextBtn = form.querySelector<HTMLButtonElement>('[data-reset-text-color]');
    const useBgCheckbox = form.querySelector<HTMLInputElement>('[data-use-bg-color]');
    const bgColorInput = form.querySelector<HTMLInputElement>('[data-bg-color-input]');
    const bgColorPickerWrap = form.querySelector<HTMLElement>('[data-bg-color-picker-wrap]');
    const bgColorLabel = form.querySelector<HTMLElement>('[data-bg-color-label]');
    const resetBgBtn = form.querySelector<HTMLButtonElement>('[data-reset-bg-color]');
    const previewBadge = form.querySelector<HTMLElement>('[data-code-preview-badge]');
    const previewMeaning = form.querySelector<HTMLElement>('[data-code-preview-meaning]');

    const syncFactorVisibility = (): void => {
      if (!factorRow) {
        return;
      }
      const effect = effectSelect?.value ?? '';
      const counter = counterSelect?.value ?? 'none';
      const needsFactor = effect === 'partial_paid_absence' || counter !== 'none';
      factorRow.hidden = !needsFactor;
    };

    const syncPreview = (): void => {
      const code = (codeInput?.value ?? '').trim() || 'CODE';
      const fullName = (fullNameInput?.value ?? '').trim() || 'Voller Name / Bedeutung';

      if (previewBadge) {
        previewBadge.textContent = code;
      }
      if (previewMeaning) {
        previewMeaning.textContent = `= ${fullName}`;
      }

      const useText = Boolean(useTextCheckbox?.checked);
      const useBg = Boolean(useBgCheckbox?.checked);
      const activeTextHex = useText && textColorInput ? textColorInput.value : null;
      const activeBgHex = useBg && bgColorInput ? bgColorInput.value : null;

      if (textColorPickerWrap) {
        textColorPickerWrap.hidden = !useText;
      }
      if (bgColorPickerWrap) {
        bgColorPickerWrap.hidden = !useBg;
      }
      if (resetTextBtn) {
        resetTextBtn.hidden = !useText;
      }
      if (resetBgBtn) {
        resetBgBtn.hidden = !useBg;
      }

      if (textColorLabel) {
        textColorLabel.textContent = activeTextHex ? activeTextHex.toLowerCase() : 'Standard';
      }
      if (bgColorLabel) {
        bgColorLabel.textContent = activeBgHex ? activeBgHex.toLowerCase() : 'Standard';
      }

      updatePreviewCssRule(prefix, activeTextHex, activeBgHex);
      syncFactorVisibility();
    };

    codeInput?.addEventListener('input', syncPreview);
    fullNameInput?.addEventListener('input', syncPreview);
    effectSelect?.addEventListener('change', syncFactorVisibility);
    counterSelect?.addEventListener('change', syncFactorVisibility);
    useTextCheckbox?.addEventListener('change', syncPreview);
    useBgCheckbox?.addEventListener('change', syncPreview);

    textColorInput?.addEventListener('input', () => {
      if (useTextCheckbox) {
        useTextCheckbox.checked = true;
      }
      syncPreview();
    });

    bgColorInput?.addEventListener('input', () => {
      if (useBgCheckbox) {
        useBgCheckbox.checked = true;
      }
      syncPreview();
    });

    resetTextBtn?.addEventListener('click', () => {
      if (useTextCheckbox) {
        useTextCheckbox.checked = false;
      }
      syncPreview();
    });

    resetBgBtn?.addEventListener('click', () => {
      if (useBgCheckbox) {
        useBgCheckbox.checked = false;
      }
      syncPreview();
    });

    form.addEventListener('row-dialog:populated', syncPreview);

    syncPreview();
  }
}
