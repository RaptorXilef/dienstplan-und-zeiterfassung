import { normalizeTimeInput } from './time-input.ts';

export function initMyEventsForm(form: HTMLFormElement): void {
  const templateSelect = form.querySelector<HTMLSelectElement>('[data-my-event-template]');
  const targetAreaWrap = form.querySelector<HTMLElement>('[data-my-event-target-area-wrap]');
  const targetAreaSelect = form.querySelector<HTMLSelectElement>('[data-my-event-target-area]');
  const privateNoteWrap = form.querySelector<HTMLElement>('[data-my-event-private-note-wrap]');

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

  const timeInputs = form.querySelectorAll<HTMLInputElement>('[data-my-event-time]');
  for (const input of timeInputs) {
    input.addEventListener('blur', () => {
      input.value = normalizeTimeInput(input.value);
    });
  }
}
