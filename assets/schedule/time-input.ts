function pad2(value: number): string {
  return value < 10 ? `0${value}` : String(value);
}

export function normalizeTimeInput(raw: string): string {
  const trimmed = raw.trim();
  if (trimmed === '') {
    return '';
  }

  const colonMatch = /^(\d{1,2})[:.,](\d{1,2})$/.exec(trimmed);
  if (colonMatch) {
    const hours = Number(colonMatch[1]);
    const minutes = Number(colonMatch[2]);
    if (hours >= 0 && hours <= 23 && minutes >= 0 && minutes <= 59) {
      return `${pad2(hours)}:${pad2(minutes)}`;
    }
    return trimmed;
  }

  if (/^\d{1,2}$/.test(trimmed)) {
    const hours = Number(trimmed);
    if (hours >= 0 && hours <= 23) {
      return `${pad2(hours)}:00`;
    }
    return trimmed;
  }

  if (/^\d{3,4}$/.test(trimmed)) {
    const padded = trimmed.length === 3 ? `0${trimmed}` : trimmed;
    const hours = Number(padded.slice(0, 2));
    const minutes = Number(padded.slice(2, 4));
    if (hours >= 0 && hours <= 23 && minutes >= 0 && minutes <= 59) {
      return `${pad2(hours)}:${pad2(minutes)}`;
    }
    return trimmed;
  }

  return trimmed;
}

function stepTimeValue(raw: string, deltaMinutes: number): string {
  const normalized = normalizeTimeInput(raw);
  const match = /^(\d{2}):(\d{2})$/.exec(normalized);
  if (!match) {
    return deltaMinutes > 0 ? '08:00' : '16:00';
  }

  const currentMinutes = Number(match[1]) * 60 + Number(match[2]);
  const stepped = Math.max(0, Math.min(23 * 60 + 59, currentMinutes + deltaMinutes));
  const nextHours = Math.floor(stepped / 60);
  const nextMinutes = stepped % 60;

  return `${pad2(nextHours)}:${pad2(nextMinutes)}`;
}

export function formatSignedMinutes(totalMinutes: number): string {
  if (totalMinutes === 0) {
    return '00:00';
  }

  const sign = totalMinutes > 0 ? '+' : '-';
  const absolute = Math.abs(totalMinutes);
  const hours = Math.floor(absolute / 60);
  const minutes = absolute % 60;

  return `${sign}${pad2(hours)}:${pad2(minutes)}`;
}

export function parseSignedMinutes(raw: string): number | null {
  const trimmed = raw.trim();
  if (trimmed === '' || trimmed === '0' || trimmed === '00:00' || trimmed === '0:00') {
    return 0;
  }

  const match = /^([+-])?(\d+):([0-5]\d)$/.exec(trimmed);
  if (!match) {
    return null;
  }

  const sign = match[1] === '-' ? -1 : 1;
  const hours = Number(match[2]);
  const minutes = Number(match[3]);

  return sign * (hours * 60 + minutes);
}

export function attachTimeInputBehaviors(
  input: HTMLInputElement,
  allTimeInputs: HTMLInputElement[],
  onValueUpdated: () => void
): void {
  input.addEventListener('blur', () => {
    const normalized = normalizeTimeInput(input.value);
    if (normalized !== input.value) {
      input.value = normalized;
      onValueUpdated();
    }
  });

  input.addEventListener('keydown', (event: KeyboardEvent) => {
    if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
      event.preventDefault();
      const step = event.shiftKey ? 5 : 15;
      const delta = event.key === 'ArrowUp' ? step : -step;
      input.value = stepTimeValue(input.value, delta);
      onValueUpdated();
      return;
    }

    if (event.key === 'Enter') {
      event.preventDefault();
      const normalized = normalizeTimeInput(input.value);
      if (normalized !== input.value) {
        input.value = normalized;
        onValueUpdated();
      }

      const currentIndex = allTimeInputs.indexOf(input);
      if (currentIndex >= 0 && currentIndex + 1 < allTimeInputs.length) {
        const nextInput = allTimeInputs[currentIndex + 1];
        if (nextInput) {
          nextInput.focus();
          nextInput.select();
        }
      }
    }
  });
}
