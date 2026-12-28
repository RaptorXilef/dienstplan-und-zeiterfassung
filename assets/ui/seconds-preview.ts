export function formatSecondsPreview(rawValue: string | number): string {
  const numeric = typeof rawValue === 'number' ? rawValue : Number.parseInt(rawValue.trim(), 10);
  if (!Number.isFinite(numeric) || Number.isNaN(numeric) || numeric <= 0) {
    return '';
  }

  const totalSeconds = Math.floor(numeric);
  if (totalSeconds < 60) {
    return `${totalSeconds} Sek.`;
  }

  const minutes = Math.floor(totalSeconds / 60);
  const remainderSeconds = totalSeconds % 60;
  if (remainderSeconds === 0) {
    return `${minutes} Min.`;
  }

  return `${minutes} Min. ${remainderSeconds} Sek.`;
}

export function initSecondsPreviews(): void {
  const inputs = Array.from(document.querySelectorAll<HTMLInputElement>('input[data-seconds-preview]'));
  for (const input of inputs) {
    const targetId = input.dataset.secondsPreview;
    if (!targetId) {
      continue;
    }

    const targetEl = document.getElementById(targetId);
    if (!targetEl) {
      continue;
    }

    const sync = (): void => {
      const formatted = formatSecondsPreview(input.value);
      targetEl.textContent = formatted !== '' ? `= ${formatted}` : '';
    };

    input.addEventListener('input', sync);
    input.addEventListener('change', sync);
    sync();
  }
}
