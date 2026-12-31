import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { describe, it } from 'node:test';
import {
  buildChartGeometry,
  formatMinuteLabel,
  type PresenceChartPayload,
  type PresenceChartSeries,
  parseQualificationFilter,
  setupPresenceChartsRoot,
} from '../../assets/time-tracking/team-presence-charts.ts';

class FakeNode {
  tagName: string;
  namespaceURI: string | null;
  attributes = new Map<string, string>();
  children: FakeNode[] = [];
  dataset: Record<string, string> = {};
  textContent = '';
  className = '';
  hidden = false;
  value = '';
  private listeners = new Map<string, Array<(event: unknown) => void>>();
  private classes = new Set<string>();

  classList = {
    add: (cls: string): void => {
      this.classes.add(cls);
      this.className = Array.from(this.classes).join(' ');
    },
    remove: (cls: string): void => {
      this.classes.delete(cls);
      this.className = Array.from(this.classes).join(' ');
    },
    toggle: (cls: string, force?: boolean): void => {
      const shouldAdd = force ?? !this.classes.has(cls);
      if (shouldAdd) {
        this.classes.add(cls);
      } else {
        this.classes.delete(cls);
      }
      this.className = Array.from(this.classes).join(' ');
    },
    contains: (cls: string): boolean => this.classes.has(cls),
  };

  constructor(tagName: string, namespaceURI: string | null = null) {
    this.tagName = tagName;
    this.namespaceURI = namespaceURI;
  }

  get childNodes(): FakeNode[] {
    return this.children;
  }

  setAttribute(name: string, val: string): void {
    this.attributes.set(name, val);
  }

  getAttribute(name: string): string | null {
    return this.attributes.get(name) ?? null;
  }

  appendChild(child: FakeNode): FakeNode {
    if (child.tagName === '#fragment') {
      for (const grand of child.children) {
        this.children.push(grand);
      }
      child.children = [];
      return child;
    }
    this.children.push(child);
    return child;
  }

  append(...nodes: FakeNode[]): void {
    for (const node of nodes) {
      this.appendChild(node);
    }
  }

  replaceChildren(...nodes: FakeNode[]): void {
    this.children = [];
    for (const node of nodes) {
      this.appendChild(node);
    }
  }

  addEventListener(type: string, cb: (event: unknown) => void): void {
    const existing = this.listeners.get(type) ?? [];
    existing.push(cb);
    this.listeners.set(type, existing);
  }

  dispatch(type: string, event: unknown = {}): void {
    for (const cb of this.listeners.get(type) ?? []) {
      cb(event);
    }
  }

  countByTag(tag: string): number {
    let count = this.tagName === tag ? 1 : 0;
    for (const child of this.children) {
      count += child.countByTag(tag);
    }
    return count;
  }
}

function createFakeDom(): {
  root: FakeNode;
  toggleBtn: FakeNode;
  body: FakeNode;
  dateInput: FakeNode;
  qualButtons: FakeNode[];
  statusEl: FakeNode;
  grid: FakeNode;
} {
  const root = new FakeNode('section');
  root.dataset.chartEndpoint = '/facilities/f1/time-tracking/team/presence-chart';
  root.dataset.defaultDate = '2026-06-15';

  const toggleBtn = new FakeNode('button');
  toggleBtn.setAttribute('aria-expanded', 'false');
  const body = new FakeNode('div');
  body.hidden = true;
  const dateInput = new FakeNode('input');
  dateInput.value = '2026-06-15';

  const qualAll = new FakeNode('button');
  qualAll.dataset.presenceChartsQual = 'all';
  const qualSpec = new FakeNode('button');
  qualSpec.dataset.presenceChartsQual = 'specialist';
  const qualNonSpec = new FakeNode('button');
  qualNonSpec.dataset.presenceChartsQual = 'non_specialist';
  const qualButtons = [qualAll, qualSpec, qualNonSpec];

  const statusEl = new FakeNode('p');
  const grid = new FakeNode('div');

  const selectorMap = new Map<string, FakeNode>([
    ['[data-presence-charts-toggle]', toggleBtn],
    ['[data-presence-charts-body]', body],
    ['[data-presence-charts-date]', dateInput],
    ['[data-presence-charts-status]', statusEl],
    ['[data-presence-charts-grid]', grid],
  ]);

  Object.assign(root, {
    querySelector: (sel: string): FakeNode | null => selectorMap.get(sel) ?? null,
    querySelectorAll: (sel: string): FakeNode[] => (sel === '[data-presence-charts-qual]' ? qualButtons : []),
  });

  const fakeDocument = {
    createElement: (tag: string): FakeNode => new FakeNode(tag),
    createElementNS: (ns: string, tag: string): FakeNode => new FakeNode(tag, ns),
    createDocumentFragment: (): FakeNode => new FakeNode('#fragment'),
  };
  Object.assign(globalThis, { document: fakeDocument });

  return { root, toggleBtn, body, dateInput, qualButtons, statusEl, grid };
}

function samplePayload(qualification: 'all' | 'specialist' | 'non_specialist' = 'all'): PresenceChartPayload {
  return {
    date: '2026-06-15',
    dateLabel: '15.06.2026',
    isToday: true,
    currentMinuteOfDay: 600,
    qualification,
    windowStartMinute: 360,
    windowEndMinute: 720,
    stepMinutes: 15,
    isAreaRestricted: false,
    house: {
      key: 'house',
      label: 'Haus gesamt',
      employedCeiling: 6,
      scheduledTarget: 4,
      peakActual: 3,
      yMax: 6,
      points: [
        { minuteOfDay: 360, label: '06:00', actual: 1 },
        { minuteOfDay: 420, label: '07:00', actual: 3 },
        { minuteOfDay: 600, label: '10:00', actual: 2 },
        { minuteOfDay: 660, label: '11:00', actual: null },
      ],
    },
    areas: [
      {
        key: 'a1',
        label: 'Krippe',
        employedCeiling: 3,
        scheduledTarget: 2,
        peakActual: 2,
        yMax: 3,
        points: [
          { minuteOfDay: 360, label: '06:00', actual: 1 },
          { minuteOfDay: 420, label: '07:00', actual: 2 },
        ],
      },
    ],
  };
}

describe('team-presence-charts pure geometry & helpers', () => {
  it('formats minute labels cleanly including 24:00', () => {
    assert.equal(formatMinuteLabel(0), '00:00');
    assert.equal(formatMinuteLabel(375), '06:15');
    assert.equal(formatMinuteLabel(1440), '24:00');
  });

  it('normalizes qualification filter values', () => {
    assert.equal(parseQualificationFilter('specialist'), 'specialist');
    assert.equal(parseQualificationFilter('non_specialist'), 'non_specialist');
    assert.equal(parseQualificationFilter('unknown'), 'all');
    assert.equal(parseQualificationFilter(undefined), 'all');
  });

  it('builds step line, area fill, ceiling and target geometry skipping future null points', () => {
    const series: PresenceChartSeries = {
      key: 'house',
      label: 'Haus gesamt',
      employedCeiling: 10,
      scheduledTarget: 8,
      peakActual: 5,
      yMax: 0,
      points: [
        { minuteOfDay: 360, label: '06:00', actual: 0 },
        { minuteOfDay: 420, label: '07:00', actual: 5 },
        { minuteOfDay: 480, label: '08:00', actual: null },
      ],
    };

    const geom = buildChartGeometry(series, 360, 720);
    assert.equal(geom.yMax, 10);
    assert.ok(geom.ceilingY < geom.targetY, 'ceiling line must sit above target line');
    assert.ok(geom.stepLinePath.startsWith('M '));
    assert.ok(geom.areaFillPath.endsWith('Z'));
    assert.equal(geom.stepLinePath.includes('NaN'), false);
    assert.equal(geom.pointXs.length, 3);
  });
});

describe('team-presence-charts lazy-load / unload & strict CSP', () => {
  it('starts collapsed with 0 fetch calls and 0 SVG nodes, loads on expand, filters, and unloads cleanly on collapse', async () => {
    const dom = createFakeDom();
    const calls: Array<{ url: string; signal: AbortSignal | null | undefined }> = [];

    const fakeFetch = async (url: string, init: RequestInit): Promise<Response> => {
      calls.push({ url, signal: init.signal });
      const qual = url.includes('qualification=specialist')
        ? 'specialist'
        : url.includes('qualification=non_specialist')
          ? 'non_specialist'
          : 'all';
      return new Response(JSON.stringify(samplePayload(qual)), {
        status: 200,
        headers: { 'Content-Type': 'application/json' },
      });
    };

    setupPresenceChartsRoot(dom.root as unknown as HTMLElement, fakeFetch);

    assert.equal(calls.length, 0);
    assert.equal(dom.grid.children.length, 0);
    assert.equal(dom.grid.countByTag('svg'), 0);

    // Expand -> fetches once and renders house + 1 area SVG via createElementNS
    dom.toggleBtn.dispatch('click');
    await new Promise((resolve) => setTimeout(resolve, 10));
    assert.equal(calls.length, 1);
    assert.ok(calls[0]?.url.includes('qualification=all'));
    assert.equal(dom.toggleBtn.getAttribute('aria-expanded'), 'true');
    assert.equal(dom.body.hidden, false);
    assert.equal(dom.grid.countByTag('svg'), 2);

    // Switch qualification filter -> re-fetches with specialist
    dom.qualButtons[1]?.dispatch('click');
    await new Promise((resolve) => setTimeout(resolve, 10));
    assert.equal(calls.length, 2);
    assert.ok(calls[1]?.url.includes('qualification=specialist'));

    // Collapse -> completely clears SVG DOM
    dom.toggleBtn.dispatch('click');
    assert.equal(dom.toggleBtn.getAttribute('aria-expanded'), 'false');
    assert.equal(dom.body.hidden, true);
    assert.equal(dom.grid.children.length, 0);
    assert.equal(dom.grid.countByTag('svg'), 0);
  });

  it('aborts in-flight fetch when collapsed before response arrives', async () => {
    const dom = createFakeDom();
    const state: { signal: AbortSignal | null | undefined } = { signal: null };

    const hangingFetch = async (_url: string, init: RequestInit): Promise<Response> => {
      state.signal = init.signal;
      return new Promise<Response>((_resolve, reject) => {
        init.signal?.addEventListener('abort', () => {
          reject(new DOMException('Aborted', 'AbortError'));
        });
      });
    };

    setupPresenceChartsRoot(dom.root as unknown as HTMLElement, hangingFetch);
    dom.toggleBtn.dispatch('click');
    assert.equal(state.signal?.aborted, false);

    dom.toggleBtn.dispatch('click');
    assert.equal(state.signal?.aborted, true);
    assert.equal(dom.grid.children.length, 0);
  });

  it('uses strict CSP-safe DOM APIs (0 innerHTML, 0 insertAdjacentHTML, 0 inline style)', () => {
    const sourcePath = path.resolve(process.cwd(), 'assets/time-tracking/team-presence-charts.ts');
    const source = readFileSync(sourcePath, 'utf8');
    assert.equal(source.includes('innerHTML'), false);
    assert.equal(source.includes('insertAdjacentHTML'), false);
    assert.equal(source.includes('.style.'), false);
    assert.equal(/setAttribute\s*\(\s*['"]style['"]/.test(source), false);
  });
});
