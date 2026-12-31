import { parseJsonResponse, SessionExpiredError } from '../ui/json-response.ts';

export type QualificationFilter = 'all' | 'specialist' | 'non_specialist';

interface PresenceChartPoint {
  minuteOfDay: number;
  label: string;
  actual: number | null;
}

export interface PresenceChartSeries {
  key: string;
  label: string;
  employedCeiling: number;
  scheduledTarget: number;
  peakActual: number;
  yMax: number;
  points: PresenceChartPoint[];
}

export interface PresenceChartPayload {
  date: string;
  dateLabel: string;
  isToday: boolean;
  currentMinuteOfDay: number | null;
  qualification: QualificationFilter;
  windowStartMinute: number;
  windowEndMinute: number;
  stepMinutes: number;
  isAreaRestricted: boolean;
  house: PresenceChartSeries | null;
  areas: PresenceChartSeries[];
}

interface ChartAxisTick {
  position: number;
  label: string;
}

export interface ChartGeometry {
  viewBoxWidth: number;
  viewBoxHeight: number;
  plotLeft: number;
  plotTop: number;
  plotRight: number;
  plotBottom: number;
  plotWidth: number;
  plotHeight: number;
  yMax: number;
  ceilingY: number;
  targetY: number;
  stepLinePath: string;
  areaFillPath: string;
  xTicks: ChartAxisTick[];
  yTicks: ChartAxisTick[];
  pointXs: number[];
}

const SVG_NS = 'http://www.w3.org/2000/svg';
const DEFAULT_VIEWBOX_WIDTH = 800;
const DEFAULT_VIEWBOX_HEIGHT = 230;
const PLOT_LEFT = 46;
const PLOT_RIGHT_PAD = 18;
const PLOT_TOP = 18;
const PLOT_BOTTOM_PAD = 34;

export function formatMinuteLabel(minuteOfDay: number): string {
  if (minuteOfDay >= 1440) {
    return '24:00';
  }
  const safe = Math.max(0, Math.floor(minuteOfDay));
  const hours = Math.floor(safe / 60);
  const minutes = safe % 60;
  return `${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
}

export function parseQualificationFilter(raw: string | undefined): QualificationFilter {
  if (raw === 'specialist' || raw === 'non_specialist') {
    return raw;
  }
  return 'all';
}

export function buildChartGeometry(
  series: PresenceChartSeries,
  windowStartMinute: number,
  windowEndMinute: number,
  viewBoxWidth = DEFAULT_VIEWBOX_WIDTH,
  viewBoxHeight = DEFAULT_VIEWBOX_HEIGHT
): ChartGeometry {
  const plotLeft = PLOT_LEFT;
  const plotTop = PLOT_TOP;
  const plotRight = viewBoxWidth - PLOT_RIGHT_PAD;
  const plotBottom = viewBoxHeight - PLOT_BOTTOM_PAD;
  const plotWidth = Math.max(1, plotRight - plotLeft);
  const plotHeight = Math.max(1, plotBottom - plotTop);

  const safeWindowSpan = Math.max(15, windowEndMinute - windowStartMinute);
  const yMax = Math.max(1, series.yMax, series.employedCeiling, series.scheduledTarget, series.peakActual);

  const toX = (minuteOfDay: number): number => {
    const ratio = (minuteOfDay - windowStartMinute) / safeWindowSpan;
    const clamped = Math.max(0, Math.min(1, ratio));
    return Number((plotLeft + clamped * plotWidth).toFixed(2));
  };

  const toY = (value: number): number => {
    const ratio = value / yMax;
    const clamped = Math.max(0, Math.min(1, ratio));
    return Number((plotBottom - clamped * plotHeight).toFixed(2));
  };

  const ceilingY = toY(series.employedCeiling);
  const targetY = toY(series.scheduledTarget);

  const pointXs: number[] = [];
  const validPoints: Array<{ x: number; y: number }> = [];
  for (const point of series.points) {
    const px = toX(point.minuteOfDay);
    pointXs.push(px);
    if (point.actual !== null) {
      validPoints.push({ x: px, y: toY(point.actual) });
    }
  }

  let stepLinePath = '';
  let areaFillPath = '';
  const firstValid = validPoints[0];
  if (firstValid) {
    const lineParts: string[] = [`M ${firstValid.x} ${firstValid.y}`];
    for (let i = 1; i < validPoints.length; i++) {
      const current = validPoints[i];
      if (!current) {
        continue;
      }
      lineParts.push(`H ${current.x}`);
      lineParts.push(`V ${current.y}`);
    }
    stepLinePath = lineParts.join(' ');

    const lastValid = validPoints[validPoints.length - 1] ?? firstValid;
    areaFillPath = `${stepLinePath} V ${plotBottom} H ${firstValid.x} Z`;
    if (validPoints.length === 1) {
      areaFillPath = `M ${firstValid.x} ${plotBottom} V ${firstValid.y} H ${lastValid.x} V ${plotBottom} Z`;
    }
  }

  const xTicks: ChartAxisTick[] = [];
  const totalHours = Math.max(1, Math.round(safeWindowSpan / 60));
  const hourStep = totalHours > 16 ? 3 : totalHours > 10 ? 2 : 1;
  const startHour = Math.ceil(windowStartMinute / 60);
  const endHour = Math.floor(windowEndMinute / 60);
  for (let h = startHour; h <= endHour; h += hourStep) {
    const minute = h * 60;
    xTicks.push({
      position: toX(minute),
      label: formatMinuteLabel(minute),
    });
  }

  const yTicks: ChartAxisTick[] = [];
  const yStep = yMax <= 6 ? 1 : Math.ceil(yMax / 5);
  for (let v = 0; v <= yMax; v += yStep) {
    yTicks.push({
      position: toY(v),
      label: String(v),
    });
  }
  const lastYTick = yTicks[yTicks.length - 1];
  if (!lastYTick || lastYTick.label !== String(yMax)) {
    yTicks.push({
      position: toY(yMax),
      label: String(yMax),
    });
  }

  return {
    viewBoxWidth,
    viewBoxHeight,
    plotLeft,
    plotTop,
    plotRight,
    plotBottom,
    plotWidth,
    plotHeight,
    yMax,
    ceilingY,
    targetY,
    stepLinePath,
    areaFillPath,
    xTicks,
    yTicks,
    pointXs,
  };
}

function createSvgElement(tag: string, attrs: Record<string, string | number>): SVGElement {
  const el = document.createElementNS(SVG_NS, tag);
  for (const [key, value] of Object.entries(attrs)) {
    el.setAttribute(key, String(value));
  }
  return el;
}

function formatReadoutText(series: PresenceChartSeries, point: PresenceChartPoint): string {
  const actualText = point.actual === null ? 'noch offen' : String(point.actual);
  return `${point.label} Uhr | Anwesend: ${actualText} | Tages-Soll: ${series.scheduledTarget} | Aktiv angestellt (Max): ${series.employedCeiling}`;
}

function renderSeriesCard(series: PresenceChartSeries, payload: PresenceChartPayload): HTMLElement {
  const card = document.createElement('article');
  card.className = series.key === 'house' ? 'tt-presence-chart-item tt-presence-chart-house' : 'tt-presence-chart-item';
  card.dataset.presenceChartSeries = series.key;

  const header = document.createElement('div');
  header.className = 'tt-presence-chart-item-header';

  const title = document.createElement('h3');
  title.className = 'tt-presence-chart-title';
  title.textContent = series.label;
  header.appendChild(title);

  const metrics = document.createElement('div');
  metrics.className = 'tt-presence-chart-metrics tabular-nums';
  const maxBadge = document.createElement('span');
  maxBadge.className = 'badge badge-warning';
  maxBadge.textContent = `Max: ${series.employedCeiling}`;
  const targetBadge = document.createElement('span');
  targetBadge.className = 'badge badge-success-soft';
  targetBadge.textContent = `Soll: ${series.scheduledTarget}`;
  const peakBadge = document.createElement('span');
  peakBadge.className = 'badge';
  peakBadge.textContent = `Spitze: ${series.peakActual}`;
  metrics.append(maxBadge, targetBadge, peakBadge);
  header.appendChild(metrics);
  card.appendChild(header);

  const geom = buildChartGeometry(series, payload.windowStartMinute, payload.windowEndMinute);
  const svg = createSvgElement('svg', {
    viewBox: `0 0 ${geom.viewBoxWidth} ${geom.viewBoxHeight}`,
    preserveAspectRatio: 'xMidYMid meet',
    role: 'img',
    'aria-label': `Anwesenheitsverlauf ${series.label} am ${payload.dateLabel}: Aktiv angestellt ${series.employedCeiling}, Tages-Soll ${series.scheduledTarget}, Spitze ${series.peakActual}`,
    class: 'tt-presence-svg',
    tabindex: '0',
  });

  // Horizontal grid lines + Y-axis labels
  for (const tick of geom.yTicks) {
    svg.appendChild(
      createSvgElement('line', {
        x1: geom.plotLeft,
        y1: tick.position,
        x2: geom.plotRight,
        y2: tick.position,
        class: 'tt-chart-grid-line',
      })
    );
    const label = createSvgElement('text', {
      x: geom.plotLeft - 8,
      y: tick.position + 4,
      'text-anchor': 'end',
      class: 'tt-chart-axis-text',
    });
    label.textContent = tick.label;
    svg.appendChild(label);
  }

  // X-axis baseline + tick labels
  svg.appendChild(
    createSvgElement('line', {
      x1: geom.plotLeft,
      y1: geom.plotBottom,
      x2: geom.plotRight,
      y2: geom.plotBottom,
      class: 'tt-chart-axis-line',
    })
  );
  for (const tick of geom.xTicks) {
    const label = createSvgElement('text', {
      x: tick.position,
      y: geom.plotBottom + 20,
      'text-anchor': 'middle',
      class: 'tt-chart-axis-text',
    });
    label.textContent = tick.label;
    svg.appendChild(label);
  }

  // Filled actual area + step curve
  if (geom.areaFillPath !== '') {
    svg.appendChild(
      createSvgElement('path', {
        d: geom.areaFillPath,
        class: 'tt-chart-actual-area',
      })
    );
  }
  if (geom.stepLinePath !== '') {
    svg.appendChild(
      createSvgElement('path', {
        d: geom.stepLinePath,
        class: 'tt-chart-actual-line',
      })
    );
  }

  // Daily scheduled target line ("Tages-Soll")
  svg.appendChild(
    createSvgElement('line', {
      x1: geom.plotLeft,
      y1: geom.targetY,
      x2: geom.plotRight,
      y2: geom.targetY,
      class: 'tt-chart-target-line',
    })
  );

  // Actively employed ceiling line ("Aktiv angestellt (Max)")
  svg.appendChild(
    createSvgElement('line', {
      x1: geom.plotLeft,
      y1: geom.ceilingY,
      x2: geom.plotRight,
      y2: geom.ceilingY,
      class: 'tt-chart-ceiling-line',
    })
  );

  // Focus/hover crosshair cursor
  const cursorLine = createSvgElement('line', {
    x1: geom.plotLeft,
    y1: geom.plotTop,
    x2: geom.plotLeft,
    y2: geom.plotBottom,
    class: 'tt-chart-cursor-line',
    visibility: 'hidden',
  });
  svg.appendChild(cursorLine);

  const readout = document.createElement('p');
  readout.className = 'tt-presence-chart-readout tabular-nums';
  readout.dataset.chartReadout = '';
  const defaultPoint = [...series.points].reverse().find((pt) => pt.actual !== null) ?? series.points[0];
  readout.textContent = defaultPoint
    ? formatReadoutText(series, defaultPoint)
    : `Keine Messpunkte fuer ${payload.dateLabel}.`;

  let activeIndex = defaultPoint ? series.points.indexOf(defaultPoint) : 0;

  const updateCursor = (index: number): void => {
    const point = series.points[index];
    const px = geom.pointXs[index];
    if (!point || px === undefined) {
      return;
    }
    activeIndex = index;
    cursorLine.setAttribute('x1', String(px));
    cursorLine.setAttribute('x2', String(px));
    cursorLine.setAttribute('visibility', 'visible');
    readout.textContent = formatReadoutText(series, point);
  };

  const hideCursor = (): void => {
    cursorLine.setAttribute('visibility', 'hidden');
    if (defaultPoint) {
      readout.textContent = formatReadoutText(series, defaultPoint);
    }
  };

  svg.addEventListener('pointermove', (event: Event) => {
    if (!(event instanceof PointerEvent) || series.points.length === 0) {
      return;
    }
    const rect = svg.getBoundingClientRect();
    if (rect.width <= 0) {
      return;
    }
    const svgX = ((event.clientX - rect.left) / rect.width) * geom.viewBoxWidth;
    let nearest = 0;
    let bestDist = Number.POSITIVE_INFINITY;
    for (let i = 0; i < geom.pointXs.length; i++) {
      const px = geom.pointXs[i];
      if (px === undefined) {
        continue;
      }
      const dist = Math.abs(px - svgX);
      if (dist < bestDist) {
        bestDist = dist;
        nearest = i;
      }
    }
    updateCursor(nearest);
  });

  svg.addEventListener('pointerleave', hideCursor);

  svg.addEventListener('keydown', (event: Event) => {
    if (!(event instanceof KeyboardEvent) || series.points.length === 0) {
      return;
    }
    if (event.key === 'ArrowRight') {
      event.preventDefault();
      updateCursor(Math.min(series.points.length - 1, activeIndex + 1));
    } else if (event.key === 'ArrowLeft') {
      event.preventDefault();
      updateCursor(Math.max(0, activeIndex - 1));
    } else if (event.key === 'Home') {
      event.preventDefault();
      updateCursor(0);
    } else if (event.key === 'End') {
      event.preventDefault();
      updateCursor(series.points.length - 1);
    } else if (event.key === 'Escape') {
      hideCursor();
    }
  });

  svg.addEventListener('blur', hideCursor);

  card.appendChild(svg);
  card.appendChild(readout);

  return card;
}

export function initTeamPresenceCharts(): void {
  const roots = document.querySelectorAll<HTMLElement>('[data-presence-charts]');
  for (const root of roots) {
    setupPresenceChartsRoot(root, (input, init) => fetch(input, init));
  }
}

export function setupPresenceChartsRoot(
  root: HTMLElement,
  fetchImpl: (input: string, init: RequestInit) => Promise<Response>
): void {
  const endpoint = root.dataset.chartEndpoint ?? '';
  const defaultDate = root.dataset.defaultDate ?? '';
  const toggleBtn = root.querySelector<HTMLButtonElement>('[data-presence-charts-toggle]');
  const body = root.querySelector<HTMLElement>('[data-presence-charts-body]');
  const dateInput = root.querySelector<HTMLInputElement>('[data-presence-charts-date]');
  const qualButtons = Array.from(root.querySelectorAll<HTMLButtonElement>('[data-presence-charts-qual]'));
  const statusEl = root.querySelector<HTMLElement>('[data-presence-charts-status]');
  const grid = root.querySelector<HTMLElement>('[data-presence-charts-grid]');

  if (!endpoint || !toggleBtn || !body || !statusEl || !grid) {
    return;
  }

  let isExpanded = false;
  let currentQualification: QualificationFilter = 'all';
  let activeController: AbortController | null = null;

  if (dateInput && dateInput.value === '' && defaultDate !== '') {
    dateInput.value = defaultDate;
  }

  const syncQualificationButtons = (): void => {
    for (const btn of qualButtons) {
      const qual = parseQualificationFilter(btn.dataset.presenceChartsQual);
      const isActive = qual === currentQualification;
      btn.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      btn.classList.toggle('is-active', isActive);
    }
  };

  const abortAndUnload = (): void => {
    if (activeController !== null) {
      activeController.abort();
      activeController = null;
    }
    grid.replaceChildren();
    statusEl.textContent = '';
    statusEl.classList.remove('is-error');
  };

  const loadCharts = async (): Promise<void> => {
    if (!isExpanded) {
      return;
    }

    if (activeController !== null) {
      activeController.abort();
      activeController = null;
    }

    const controller = new AbortController();
    activeController = controller;

    const params = new URLSearchParams();
    const dateVal = dateInput?.value.trim() || defaultDate;
    if (dateVal !== '') {
      params.set('date', dateVal);
    }
    params.set('qualification', currentQualification);

    statusEl.classList.remove('is-error');
    statusEl.textContent = 'Lade Anwesenheitsverlauf...';
    grid.replaceChildren();

    try {
      const separator = endpoint.includes('?') ? '&' : '?';
      const response = await fetchImpl(`${endpoint}${separator}${params.toString()}`, {
        method: 'GET',
        signal: controller.signal,
        headers: {
          Accept: 'application/json',
        },
        cache: 'no-store',
      });

      if (controller.signal.aborted || !isExpanded) {
        return;
      }

      if (!response.ok) {
        let errorMessage = 'Anwesenheitsverlauf konnte nicht geladen werden.';
        try {
          const errorBody = (await response.json()) as { error?: string };
          if (typeof errorBody.error === 'string' && errorBody.error.trim() !== '') {
            errorMessage = errorBody.error;
          }
        } catch {
          // keep generic message
        }
        statusEl.classList.add('is-error');
        statusEl.textContent = errorMessage;
        return;
      }

      const payload = await parseJsonResponse<PresenceChartPayload>(response);
      if (controller.signal.aborted || !isExpanded) {
        return;
      }

      const fragment = document.createDocumentFragment();
      if (payload.house !== null) {
        fragment.appendChild(renderSeriesCard(payload.house, payload));
      }
      for (const areaSeries of payload.areas) {
        fragment.appendChild(renderSeriesCard(areaSeries, payload));
      }

      if (fragment.childNodes.length === 0) {
        statusEl.textContent = `Keine sichtbaren Bereiche fuer ${payload.dateLabel}.`;
        return;
      }

      grid.replaceChildren(fragment);
      const qualLabel =
        payload.qualification === 'specialist'
          ? 'Nur Fachkraefte'
          : payload.qualification === 'non_specialist'
            ? 'Nur Nicht-Fachkraefte'
            : 'Alle';
      statusEl.textContent = `Anwesenheitsverlauf fuer ${payload.dateLabel} (${qualLabel}).`;
    } catch (error: unknown) {
      if (error instanceof DOMException && error.name === 'AbortError') {
        return;
      }
      if (error instanceof Error && error.name === 'AbortError') {
        return;
      }
      if (error instanceof SessionExpiredError) {
        statusEl.classList.add('is-error');
        statusEl.textContent = error.message;
        return;
      }
      statusEl.classList.add('is-error');
      statusEl.textContent = 'Verbindungsfehler beim Laden des Anwesenheitsverlaufs.';
    } finally {
      if (activeController === controller) {
        activeController = null;
      }
    }
  };

  syncQualificationButtons();

  toggleBtn.addEventListener('click', () => {
    isExpanded = !isExpanded;
    toggleBtn.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
    toggleBtn.textContent = isExpanded ? 'Anwesenheitsverlauf ausblenden' : 'Anwesenheitsverlauf anzeigen';
    body.hidden = !isExpanded;

    if (isExpanded) {
      void loadCharts();
    } else {
      abortAndUnload();
    }
  });

  for (const btn of qualButtons) {
    btn.addEventListener('click', () => {
      const nextQual = parseQualificationFilter(btn.dataset.presenceChartsQual);
      if (nextQual === currentQualification && isExpanded) {
        return;
      }
      currentQualification = nextQual;
      syncQualificationButtons();
      if (isExpanded) {
        void loadCharts();
      }
    });
  }

  dateInput?.addEventListener('change', () => {
    if (isExpanded) {
      void loadCharts();
    }
  });
}
