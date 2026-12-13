import { formatSignedMinutes, normalizeTimeInput, parseSignedMinutes } from './time-input.ts';
import type { DayDetailState } from './types.ts';

export interface DayDetailDialogContext {
  employeeName: string;
  weekdayLabel: string;
  state: DayDetailState;
  weeklyWorkDaysOverride: number | null;
  canEditOvertime: boolean;
  onApply: (nextState: DayDetailState, nextWeeklyWorkDaysOverride: number | null) => void;
}

export class DayDetailDialogController {
  private readonly dialog: HTMLDialogElement;
  private readonly form: HTMLFormElement;
  private readonly heading: HTMLElement;
  private readonly subheading: HTMLElement;
  private readonly errorBox: HTMLElement;
  private readonly block2StartInput: HTMLInputElement;
  private readonly block2EndInput: HTMLInputElement;
  private readonly manualBreakInput: HTMLInputElement;
  private readonly weeklyHoursInput: HTMLInputElement;
  private readonly weeklyWorkDaysInput: HTMLInputElement;
  private readonly overtimeDecimalInput: HTMLInputElement | null;
  private readonly overtimeTimeInput: HTMLInputElement | null;
  private activeContext: DayDetailDialogContext | null = null;

  public constructor(dialog: HTMLDialogElement) {
    const form = dialog.querySelector<HTMLFormElement>('[data-day-detail-form]');
    const heading = dialog.querySelector<HTMLElement>('[data-dialog-heading]');
    const subheading = dialog.querySelector<HTMLElement>('[data-dialog-subheading]');
    const errorBox = dialog.querySelector<HTMLElement>('[data-dialog-error]');
    const block2StartInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="block2Start"]');
    const block2EndInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="block2End"]');
    const manualBreakInput = dialog.querySelector<HTMLInputElement>(
      '[data-dialog-field="manualBreakCorrectionMinutes"]'
    );
    const weeklyHoursInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="weeklyHoursOverride"]');
    const weeklyWorkDaysInput = dialog.querySelector<HTMLInputElement>('[data-dialog-field="weeklyWorkDaysOverride"]');

    if (
      !form ||
      !heading ||
      !subheading ||
      !errorBox ||
      !block2StartInput ||
      !block2EndInput ||
      !manualBreakInput ||
      !weeklyHoursInput ||
      !weeklyWorkDaysInput
    ) {
      throw new Error('Day detail dialog is missing required form controls.');
    }

    this.dialog = dialog;
    this.form = form;
    this.heading = heading;
    this.subheading = subheading;
    this.errorBox = errorBox;
    this.block2StartInput = block2StartInput;
    this.block2EndInput = block2EndInput;
    this.manualBreakInput = manualBreakInput;
    this.weeklyHoursInput = weeklyHoursInput;
    this.weeklyWorkDaysInput = weeklyWorkDaysInput;
    this.overtimeDecimalInput = dialog.querySelector<HTMLInputElement>(
      '[data-dialog-field="manualOvertimeCorrectionDecimal"]'
    );
    this.overtimeTimeInput = dialog.querySelector<HTMLInputElement>(
      '[data-dialog-field="manualOvertimeCorrectionTime"]'
    );

    this.bindEvents();
  }

  public open(context: DayDetailDialogContext): void {
    this.activeContext = context;
    this.heading.textContent = `Tagesdetails: ${context.employeeName}`;
    this.subheading.textContent = context.weekdayLabel;
    this.clearError();

    this.block2StartInput.value = context.state.block2Start;
    this.block2EndInput.value = context.state.block2End;
    this.manualBreakInput.value = String(context.state.manualBreakCorrectionMinutes);
    this.weeklyHoursInput.value =
      context.state.weeklyHoursOverride !== null ? String(context.state.weeklyHoursOverride) : '';
    this.weeklyWorkDaysInput.value =
      context.weeklyWorkDaysOverride !== null ? String(context.weeklyWorkDaysOverride) : '';

    if (this.overtimeDecimalInput) {
      this.overtimeDecimalInput.value = String(context.state.manualOvertimeCorrectionDecimal);
    }

    if (this.overtimeTimeInput) {
      this.overtimeTimeInput.value = formatSignedMinutes(context.state.manualOvertimeCorrectionMinutes);
    }

    if (!this.dialog.open) {
      this.dialog.showModal();
    }
    this.block2StartInput.focus();
  }

  private bindEvents(): void {
    for (const input of [this.block2StartInput, this.block2EndInput]) {
      input.addEventListener('blur', () => {
        input.value = normalizeTimeInput(input.value);
      });
    }

    this.form.addEventListener('submit', (event: SubmitEvent) => {
      event.preventDefault();
      this.handleSubmit();
    });
  }

  private handleSubmit(): void {
    const context = this.activeContext;
    if (!context) {
      this.dialog.close();
      return;
    }

    const block2Start = normalizeTimeInput(this.block2StartInput.value);
    const block2End = normalizeTimeInput(this.block2EndInput.value);

    const manualBreakRaw = this.manualBreakInput.value.trim();
    const manualBreak = manualBreakRaw === '' ? 0 : Number.parseInt(manualBreakRaw, 10);
    if (!Number.isInteger(manualBreak) || manualBreak < -480 || manualBreak > 480) {
      this.showError('Die manuelle Pausenkorrektur muss zwischen -480 und 480 Minuten liegen.');
      return;
    }

    const weeklyHoursRaw = this.weeklyHoursInput.value.trim().replace(',', '.');
    let weeklyHoursOverride: number | null = null;
    if (weeklyHoursRaw !== '') {
      const parsed = Number.parseFloat(weeklyHoursRaw);
      if (!Number.isFinite(parsed) || parsed < 0 || parsed > 60) {
        this.showError('Die Wochenstunden-Ueberschreibung muss zwischen 0 und 60 liegen.');
        return;
      }
      weeklyHoursOverride = parsed;
    }

    const workDaysRaw = this.weeklyWorkDaysInput.value.trim();
    let weeklyWorkDaysOverride: number | null = null;
    if (workDaysRaw !== '') {
      const parsed = Number.parseInt(workDaysRaw, 10);
      if (!Number.isInteger(parsed) || parsed < 1 || parsed > 5) {
        this.showError('Wochenarbeitstage muessen zwischen 1 und 5 liegen.');
        return;
      }
      weeklyWorkDaysOverride = parsed;
    }

    let overtimeDecimal = context.state.manualOvertimeCorrectionDecimal;
    let overtimeMinutes = context.state.manualOvertimeCorrectionMinutes;

    if (context.canEditOvertime && this.overtimeDecimalInput && this.overtimeTimeInput) {
      const decRaw = this.overtimeDecimalInput.value.trim().replace(',', '.');
      const parsedDec = decRaw === '' ? 0 : Number.parseFloat(decRaw);
      if (!Number.isFinite(parsedDec) || parsedDec < -100 || parsedDec > 100) {
        this.showError('Mehrzeit-Korrektur (Dezimal) muss zwischen -100 und 100 liegen.');
        return;
      }
      overtimeDecimal = parsedDec;

      const parsedTime = parseSignedMinutes(this.overtimeTimeInput.value);
      if (parsedTime === null) {
        this.showError('Mehrzeit-Korrektur (HH:MM) muss im Format HH:MM, +HH:MM oder -HH:MM vorliegen.');
        return;
      }
      overtimeMinutes = parsedTime;
    }

    this.clearError();
    this.dialog.close();

    context.onApply(
      {
        block2Start,
        block2End,
        manualBreakCorrectionMinutes: manualBreak,
        manualOvertimeCorrectionDecimal: overtimeDecimal,
        manualOvertimeCorrectionMinutes: overtimeMinutes,
        weeklyHoursOverride,
      },
      weeklyWorkDaysOverride
    );
  }

  private showError(message: string): void {
    this.errorBox.textContent = message;
    this.errorBox.hidden = false;
  }

  private clearError(): void {
    this.errorBox.textContent = '';
    this.errorBox.hidden = true;
  }
}
