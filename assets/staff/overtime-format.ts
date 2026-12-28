export function formatMinutesAsHoursMinutes(raw: string): string | null {
  const trimmed = raw.trim();
  if (trimmed === '' || !/^[+-]?\d+$/.test(trimmed)) {
    return null;
  }

  const totalMinutes = Number.parseInt(trimmed, 10);
  if (!Number.isSafeInteger(totalMinutes)) {
    return null;
  }

  if (totalMinutes === 0) {
    return '0:00 h';
  }

  const sign = totalMinutes < 0 ? '-' : '+';
  const absMinutes = Math.abs(totalMinutes);
  const hours = Math.floor(absMinutes / 60);
  const minutes = absMinutes % 60;

  return `${sign}${hours}:${String(minutes).padStart(2, '0')} h`;
}

export function initOvertimeMinutesPreviews(root: ParentNode = document): void {
  const inputs = root.querySelectorAll<HTMLInputElement>('[data-overtime-minutes-input]');
  for (const input of inputs) {
    const targetId = input.dataset.overtimeMinutesTarget ?? '';
    const preview =
      (targetId !== '' ? document.getElementById(targetId) : null) ??
      input.closest('.form-group, .setting-row')?.querySelector<HTMLElement>('[data-overtime-minutes-preview]') ??
      null;

    if (!preview) {
      continue;
    }

    const sync = (): void => {
      const formatted = formatMinutesAsHoursMinutes(input.value);
      preview.textContent = formatted !== null ? `= ${formatted}` : '';
      preview.hidden = formatted === null;
    };

    input.addEventListener('input', sync);
    input.addEventListener('change', sync);
    sync();
  }
}
