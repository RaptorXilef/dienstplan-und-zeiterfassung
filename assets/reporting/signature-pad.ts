export type SignatureMode = 'typed_name' | 'drawn_canvas';

export const SIGNATURE_LOGICAL_WIDTH = 600;
export const SIGNATURE_LOGICAL_HEIGHT = 200;
const SIGNATURE_MAX_DPR = 2;
export const SIGNATURE_DEFAULT_INK = '#0f172a';

export interface CanvasBackingSize {
  width: number;
  height: number;
  scale: number;
}

export interface CanvasPoint {
  x: number;
  y: number;
}

export interface SignatureSubmissionInput {
  confirmAccuracy: boolean;
  mode: SignatureMode;
  typedName: string;
  hasDrawnStroke: boolean;
}

export function isValidSignatureMode(value: string): value is SignatureMode {
  return value === 'typed_name' || value === 'drawn_canvas';
}

export function computeCanvasBackingSize(
  logicalWidth: number,
  logicalHeight: number,
  devicePixelRatio: number
): CanvasBackingSize {
  const safeWidth = Math.max(100, Math.round(logicalWidth));
  const safeHeight = Math.max(40, Math.round(logicalHeight));
  const clampedDpr = Number.isFinite(devicePixelRatio) ? Math.min(SIGNATURE_MAX_DPR, Math.max(1, devicePixelRatio)) : 1;

  return {
    width: Math.round(safeWidth * clampedDpr),
    height: Math.round(safeHeight * clampedDpr),
    scale: clampedDpr,
  };
}

export function computePointerCanvasPoint(
  clientX: number,
  clientY: number,
  rectLeft: number,
  rectTop: number,
  rectWidth: number,
  rectHeight: number,
  logicalWidth: number,
  logicalHeight: number
): CanvasPoint {
  if (rectWidth <= 0 || rectHeight <= 0) {
    return { x: 0, y: 0 };
  }

  const ratioX = (clientX - rectLeft) / rectWidth;
  const ratioY = (clientY - rectTop) / rectHeight;
  const clampedX = Math.min(1, Math.max(0, ratioX));
  const clampedY = Math.min(1, Math.max(0, ratioY));

  return {
    x: clampedX * logicalWidth,
    y: clampedY * logicalHeight,
  };
}

export function resolveInkColor(rawTokenValue: string): string {
  const trimmed = rawTokenValue.trim();
  if (trimmed === '') {
    return SIGNATURE_DEFAULT_INK;
  }

  return trimmed;
}

export function validateSignatureSubmission(input: SignatureSubmissionInput): string | null {
  if (!input.confirmAccuracy) {
    return 'Bitte bestaetigen Sie ueber das Kontrollkaestchen, dass Sie alle Zeiten geprueft haben.';
  }

  if (input.mode === 'typed_name') {
    if (input.typedName.trim() === '') {
      return 'Bitte geben Sie Ihren vollstaendigen Namen als Namenszug ein.';
    }
    return null;
  }

  if (!input.hasDrawnStroke) {
    return 'Bitte zeichnen Sie Ihre Unterschrift im Feld oder wechseln Sie auf die Namenszug-Bestaetigung.';
  }

  return null;
}

function showInlineError(errorEl: HTMLElement | null, message: string | null): void {
  if (!errorEl) {
    return;
  }

  if (message === null || message === '') {
    errorEl.textContent = '';
    errorEl.hidden = true;
    return;
  }

  errorEl.textContent = message;
  errorEl.hidden = false;
}

function initSingleSignaturePad(form: HTMLFormElement): void {
  const canvas = form.querySelector<HTMLCanvasElement>('[data-signature-pad-canvas]');
  const canvasWrap = form.querySelector<HTMLElement>('[data-signature-pad-canvas-wrap]');
  const dataInput = form.querySelector<HTMLInputElement>('[data-signature-pad-input]');
  const clearButton = form.querySelector<HTMLButtonElement>('[data-signature-pad-clear]');
  const typedNameInput = form.querySelector<HTMLInputElement>('[data-signature-typed-name]');
  const typedNameHint = form.querySelector<HTMLElement>('[data-signature-typed-name-hint]');
  const confirmCheckbox = form.querySelector<HTMLInputElement>('[data-signature-confirm]');
  const errorEl = form.querySelector<HTMLElement>('[data-signature-pad-error]');
  const modeRadios = Array.from(form.querySelectorAll<HTMLInputElement>('input[name="signature_mode"]'));

  if (!canvas || !canvasWrap || !dataInput) {
    return;
  }

  const ctx = canvas.getContext('2d');
  if (!ctx) {
    return;
  }

  const backing = computeCanvasBackingSize(
    SIGNATURE_LOGICAL_WIDTH,
    SIGNATURE_LOGICAL_HEIGHT,
    window.devicePixelRatio || 1
  );
  canvas.width = backing.width;
  canvas.height = backing.height;
  ctx.setTransform(backing.scale, 0, 0, backing.scale, 0, 0);

  let isDrawing = false;
  let activePointerId: number | null = null;
  let hasDrawnStroke = false;
  let lastPoint: CanvasPoint | null = null;

  const getActiveMode = (): SignatureMode => {
    for (const radio of modeRadios) {
      if (radio.checked && isValidSignatureMode(radio.value)) {
        return radio.value;
      }
    }
    return 'typed_name';
  };

  const syncModeUi = (): void => {
    const mode = getActiveMode();
    const isCanvasMode = mode === 'drawn_canvas';
    canvasWrap.hidden = !isCanvasMode;
    if (typedNameInput) {
      typedNameInput.required = !isCanvasMode;
    }
    if (typedNameHint) {
      typedNameHint.hidden = !isCanvasMode;
    }
    showInlineError(errorEl, null);
  };

  const configureStrokeStyle = (): void => {
    const tokenValue = getComputedStyle(canvas).getPropertyValue('--signature-pad-ink');
    ctx.strokeStyle = resolveInkColor(tokenValue);
    ctx.lineWidth = 2.5;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
  };

  const clearCanvas = (): void => {
    ctx.clearRect(0, 0, SIGNATURE_LOGICAL_WIDTH, SIGNATURE_LOGICAL_HEIGHT);
    hasDrawnStroke = false;
    isDrawing = false;
    activePointerId = null;
    lastPoint = null;
    dataInput.value = '';
    showInlineError(errorEl, null);
  };

  const getPointFromEvent = (event: PointerEvent): CanvasPoint => {
    const rect = canvas.getBoundingClientRect();
    return computePointerCanvasPoint(
      event.clientX,
      event.clientY,
      rect.left,
      rect.top,
      rect.width,
      rect.height,
      SIGNATURE_LOGICAL_WIDTH,
      SIGNATURE_LOGICAL_HEIGHT
    );
  };

  canvas.addEventListener('pointerdown', (event: PointerEvent) => {
    if (event.button !== 0 && event.pointerType === 'mouse') {
      return;
    }
    event.preventDefault();
    isDrawing = true;
    activePointerId = event.pointerId;
    canvas.setPointerCapture(event.pointerId);
    configureStrokeStyle();

    const point = getPointFromEvent(event);
    lastPoint = point;
    ctx.beginPath();
    ctx.moveTo(point.x, point.y);
    ctx.lineTo(point.x + 0.1, point.y + 0.1);
    ctx.stroke();
    hasDrawnStroke = true;
    showInlineError(errorEl, null);
  });

  canvas.addEventListener('pointermove', (event: PointerEvent) => {
    if (!isDrawing || activePointerId !== event.pointerId) {
      return;
    }
    event.preventDefault();

    const point = getPointFromEvent(event);
    if (lastPoint) {
      ctx.beginPath();
      ctx.moveTo(lastPoint.x, lastPoint.y);
      ctx.lineTo(point.x, point.y);
      ctx.stroke();
      hasDrawnStroke = true;
    }
    lastPoint = point;
  });

  const finishStroke = (event: PointerEvent): void => {
    if (!isDrawing || activePointerId !== event.pointerId) {
      return;
    }
    isDrawing = false;
    activePointerId = null;
    lastPoint = null;
    if (canvas.hasPointerCapture(event.pointerId)) {
      canvas.releasePointerCapture(event.pointerId);
    }
  };

  canvas.addEventListener('pointerup', finishStroke);
  canvas.addEventListener('pointercancel', finishStroke);

  if (clearButton) {
    clearButton.addEventListener('click', () => {
      clearCanvas();
    });
  }

  for (const radio of modeRadios) {
    radio.addEventListener('change', syncModeUi);
  }

  form.addEventListener('submit', (event: SubmitEvent) => {
    const mode = getActiveMode();
    const error = validateSignatureSubmission({
      confirmAccuracy: confirmCheckbox ? confirmCheckbox.checked : true,
      mode,
      typedName: typedNameInput ? typedNameInput.value : '',
      hasDrawnStroke,
    });

    if (error !== null) {
      event.preventDefault();
      showInlineError(errorEl, error);
      return;
    }

    showInlineError(errorEl, null);
    if (mode === 'drawn_canvas') {
      dataInput.value = canvas.toDataURL('image/png');
    } else {
      dataInput.value = '';
    }
  });

  syncModeUi();
}

export function initSignaturePads(): void {
  const forms = document.querySelectorAll<HTMLFormElement>('[data-signature-pad-form]');
  for (const form of forms) {
    initSingleSignaturePad(form);
  }
}
