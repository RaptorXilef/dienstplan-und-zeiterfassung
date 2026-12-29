import { parseJsonResponse, SessionExpiredError } from '../ui/json-response.ts';
import { normalizeTimeInput } from './time-input.ts';

interface DayPreviewWorkBlock {
  start: string;
  end: string | null;
  workLocation: string;
  isRemote: boolean;
  isOpen: boolean;
  endsNextDay?: boolean;
  fromPreviousDay?: boolean;
}

interface DayPreviewBreakInterval {
  start: string;
  end: string | null;
  durationMinutes: number;
  isOpen: boolean;
  endsNextDay?: boolean;
  fromPreviousDay?: boolean;
}

interface DayPreviewPayload {
  dateIso: string;
  dateGerman: string;
  status: 'checked_out' | 'open_punch' | 'no_record';
  statusLabel: string;
  openSince: string | null;
  workBlocks: DayPreviewWorkBlock[];
  breakIntervals: DayPreviewBreakInterval[];
  rawStampedBreakMinutes: number;
  effectiveBreakMinutes: number;
  netMinutes: number | null;
  netFormatted: string | null;
  plannedShiftSummary: string | null;
  hasStampedData: boolean;
  suggestedStart: string | null;
  suggestedEnd: string | null;
  suggestedBreakMinutes: number;
  suggestedEndsNextDay?: boolean;
  summaryText: string;
}

function isDayPreviewPayload(value: unknown): value is DayPreviewPayload {
  if (typeof value !== 'object' || value === null) {
    return false;
  }
  const obj = value as Record<string, unknown>;
  return (
    typeof obj.dateIso === 'string' &&
    typeof obj.status === 'string' &&
    typeof obj.statusLabel === 'string' &&
    typeof obj.summaryText === 'string' &&
    Array.isArray(obj.workBlocks) &&
    Array.isArray(obj.breakIntervals)
  );
}

function createTextElement<K extends keyof HTMLElementTagNameMap>(
  tag: K,
  className: string,
  text: string
): HTMLElementTagNameMap[K] {
  const el = document.createElement(tag);
  if (className !== '') {
    el.className = className;
  }
  el.textContent = text;
  return el;
}

function renderPreviewDetails(container: HTMLElement, data: DayPreviewPayload): void {
  container.replaceChildren();

  if (data.workBlocks.length > 0) {
    const row = document.createElement('div');
    row.className = 'tc-preview-row';
    row.appendChild(createTextElement('span', 'text-muted', 'Gestempelte Arbeitsbloecke:'));

    const blocksWrap = document.createElement('span');
    blocksWrap.className = 'tc-preview-blocks tabular-nums';
    for (const block of data.workBlocks) {
      const endBase = block.end ?? 'offen';
      const nextDaySuffix = block.endsNextDay ? ' (+1)' : '';
      const prevDaySuffix = block.fromPreviousDay ? ' (Vortag)' : '';
      const remoteSuffix = block.isRemote ? ' [HO]' : '';
      blocksWrap.appendChild(
        createTextElement(
          'span',
          'tc-preview-pill',
          `${block.start}-${endBase}${nextDaySuffix}${prevDaySuffix}${remoteSuffix}`
        )
      );
    }
    row.appendChild(blocksWrap);
    container.appendChild(row);
  }

  if (data.breakIntervals.length > 0) {
    const row = document.createElement('div');
    row.className = 'tc-preview-row';
    row.appendChild(createTextElement('span', 'text-muted', 'Gestempelte Pausen:'));

    const breaksWrap = document.createElement('span');
    breaksWrap.className = 'tc-preview-blocks tabular-nums';
    for (const brk of data.breakIntervals) {
      const endBase = brk.end ?? 'offen';
      const nextDaySuffix = brk.endsNextDay ? ' (+1)' : '';
      breaksWrap.appendChild(
        createTextElement(
          'span',
          'tc-preview-pill',
          `${brk.start}-${endBase}${nextDaySuffix} (${brk.durationMinutes} min)`
        )
      );
    }
    breaksWrap.appendChild(createTextElement('span', 'text-muted', `Gesamt: ${data.rawStampedBreakMinutes} min`));
    row.appendChild(breaksWrap);
    container.appendChild(row);
  }

  if (data.plannedShiftSummary) {
    const row = document.createElement('div');
    row.className = 'tc-preview-row';
    row.appendChild(createTextElement('span', 'text-muted', 'Geplanter Dienst (freigegeben):'));
    row.appendChild(createTextElement('strong', 'tabular-nums', data.plannedShiftSummary));
    container.appendChild(row);
  }
}

export function initTimeCorrectionPreview(): void {
  const form = document.querySelector<HTMLFormElement>('[data-time-correction-form]');
  if (!form) {
    return;
  }

  const previewUrl = form.dataset.previewUrl ?? '';
  const dateInput = form.querySelector<HTMLInputElement>('#tc-work-date');
  const startInput = form.querySelector<HTMLInputElement>('#tc-start-time');
  const endInput = form.querySelector<HTMLInputElement>('#tc-end-time');
  const endsNextDayInput = form.querySelector<HTMLInputElement>('#tc-ends-next-day');
  const breakInput = form.querySelector<HTMLInputElement>('#tc-break-minutes');
  const reasonInput = form.querySelector<HTMLTextAreaElement>('#tc-reason');
  const previewBox = form.querySelector<HTMLElement>('[data-tc-preview-box]');
  const badgeEl = form.querySelector<HTMLElement>('[data-tc-preview-badge]');
  const summaryEl = form.querySelector<HTMLElement>('[data-tc-preview-summary]');
  const detailsEl = form.querySelector<HTMLElement>('[data-tc-preview-details]');
  const applyBtn = form.querySelector<HTMLButtonElement>('[data-tc-apply-btn]');

  for (const timeField of [startInput, endInput]) {
    if (timeField) {
      timeField.addEventListener('blur', () => {
        timeField.value = normalizeTimeInput(timeField.value);
      });
    }
  }

  if (applyBtn) {
    applyBtn.addEventListener('click', () => {
      const suggestedStart = applyBtn.dataset.suggestedStart ?? '';
      const suggestedEnd = applyBtn.dataset.suggestedEnd ?? '';
      const suggestedBreak = applyBtn.dataset.suggestedBreak ?? '0';

      if (startInput && suggestedStart !== '') {
        startInput.value = suggestedStart;
      }
      if (endInput && suggestedEnd !== '') {
        endInput.value = suggestedEnd;
      }
      if (endsNextDayInput) {
        endsNextDayInput.checked = applyBtn.dataset.suggestedEndsNextDay === '1';
      }
      if (breakInput) {
        breakInput.value = suggestedBreak;
      }

      if (endInput && endInput.value.trim() === '') {
        endInput.focus();
      } else if (reasonInput) {
        reasonInput.focus();
      }
    });
  }

  if (!dateInput || !previewBox || !badgeEl || !summaryEl || !detailsEl || previewUrl === '') {
    return;
  }

  let activeController: AbortController | null = null;

  const setStatusModifier = (status: string): void => {
    previewBox.classList.remove(
      'tc-day-preview--checked_out',
      'tc-day-preview--open_punch',
      'tc-day-preview--no_record'
    );
    previewBox.classList.add(`tc-day-preview--${status}`);

    badgeEl.classList.remove('badge-warning', 'badge-success-soft', 'badge-muted');
    if (status === 'open_punch') {
      badgeEl.classList.add('badge-warning');
    } else if (status === 'checked_out') {
      badgeEl.classList.add('badge-success-soft');
    } else {
      badgeEl.classList.add('badge-muted');
    }
  };

  dateInput.addEventListener('change', () => {
    const dateValue = dateInput.value.trim();
    if (!/^\d{4}-\d{2}-\d{2}$/.test(dateValue)) {
      return;
    }

    if (activeController) {
      activeController.abort();
    }
    activeController = new AbortController();

    summaryEl.textContent = 'Stempeldaten werden geladen...';

    const separator = previewUrl.includes('?') ? '&' : '?';
    const requestUrl = `${previewUrl}${separator}date=${encodeURIComponent(dateValue)}`;

    fetch(requestUrl, {
      method: 'GET',
      credentials: 'same-origin',
      headers: { Accept: 'application/json' },
      signal: activeController.signal,
    })
      .then(async (response): Promise<unknown> => {
        const parsed = await parseJsonResponse<unknown>(response);
        if (!response.ok) {
          throw new Error(`HTTP ${response.status}`);
        }
        return parsed;
      })
      .then((payload: unknown) => {
        if (!isDayPreviewPayload(payload)) {
          throw new Error('Invalid day preview response');
        }

        setStatusModifier(payload.status);
        badgeEl.textContent = payload.statusLabel;
        summaryEl.textContent = payload.summaryText;
        renderPreviewDetails(detailsEl, payload);

        if (applyBtn) {
          applyBtn.dataset.suggestedStart = payload.suggestedStart ?? '';
          applyBtn.dataset.suggestedEnd = payload.suggestedEnd ?? '';
          applyBtn.dataset.suggestedBreak = String(payload.suggestedBreakMinutes);
          applyBtn.dataset.suggestedEndsNextDay = payload.suggestedEndsNextDay ? '1' : '0';
          applyBtn.textContent = payload.hasStampedData ? 'Aktuelle Zeiten uebernehmen' : 'Geplante Zeiten uebernehmen';
          applyBtn.hidden = !payload.suggestedStart;
        }
      })
      .catch((error: unknown) => {
        if (error instanceof DOMException && error.name === 'AbortError') {
          return;
        }
        setStatusModifier('no_record');
        badgeEl.textContent = 'Hinweis';
        summaryEl.textContent =
          error instanceof SessionExpiredError
            ? error.message
            : 'Stempeldaten fuer diesen Tag konnten nicht geladen werden.';
        detailsEl.replaceChildren();
        if (applyBtn) {
          applyBtn.hidden = true;
        }
      });
  });
}
