import { normalizeTimeInput } from './time-input.ts';

export function shouldDisableMyEventTimeInputs(isAllDay: boolean): boolean {
  return isAllDay;
}

export function initMyEventsForm(form: HTMLFormElement): void {
  const templateSelect = form.querySelector<HTMLSelectElement>('[data-my-event-template]');
  const targetAreaWrap = form.querySelector<HTMLElement>('[data-my-event-target-area-wrap]');
  const targetAreaSelect = form.querySelector<HTMLSelectElement>('[data-my-event-target-area]');
  const privateNoteWrap = form.querySelector<HTMLElement>('[data-my-event-private-note-wrap]');
  const allDayCheckbox = form.querySelector<HTMLInputElement>('[data-my-event-all-day]');
  const timeRow = form.querySelector<HTMLElement>('[data-my-event-time-row]');
  const timeInputs = Array.from(form.querySelectorAll<HTMLInputElement>('[data-my-event-time]'));

  const syncFields = (): void => {
    if (!templateSelect) {
      return;
    }
    const selectedOption = templateSelect.options[templateSelect.selectedIndex];
    const requiresTargetArea = selectedOption?.dataset.requiresTargetArea === '1';
    const supportsPrivateNote = selectedOption?.dataset.supportsPrivateNote === '1';

    if (targetAreaWrap) {
      targetAreaWrap.hidden = !requiresTargetArea;
    }
    if (targetAreaSelect) {
      targetAreaSelect.required = requiresTargetArea;
    }
    if (privateNoteWrap) {
      privateNoteWrap.hidden = !supportsPrivateNote;
    }
  };

  if (templateSelect) {
    templateSelect.addEventListener('change', syncFields);
    syncFields();
  }

  const syncAllDay = (): void => {
    if (!allDayCheckbox) {
      return;
    }
    const disableTimes = shouldDisableMyEventTimeInputs(allDayCheckbox.checked);
    if (timeRow) {
      timeRow.hidden = disableTimes;
    }
    for (const input of timeInputs) {
      input.disabled = disableTimes;
      if (disableTimes) {
        input.value = '';
      }
    }
  };

  if (allDayCheckbox) {
    allDayCheckbox.addEventListener('change', syncAllDay);
    syncAllDay();
  }

  for (const input of timeInputs) {
    input.addEventListener('blur', () => {
      input.value = normalizeTimeInput(input.value);
    });
  }
}
