export function initCalendarUi(): void {
  const calendarRoot = document.querySelector<HTMLElement>('[data-calendar-view="month"]');
  if (!calendarRoot) {
    return;
  }

  const hashMatch = /^#day-(\d{4}-\d{2}-\d{2})$/.exec(window.location.hash);
  const focusDate = hashMatch?.[1] ?? calendarRoot.dataset.calendarFocusDate ?? '';
  if (focusDate === '') {
    return;
  }

  const tile = document.getElementById(`day-${focusDate}`);
  if (!tile) {
    return;
  }

  tile.classList.add('cal-day-focused');
  tile.scrollIntoView({ behavior: 'smooth', block: 'center' });

  const trigger = tile.querySelector<HTMLButtonElement>('[data-dialog-open]');
  if (trigger) {
    trigger.focus({ preventScroll: true });
  }
}
