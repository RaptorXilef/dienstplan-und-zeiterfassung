import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  type AnnualCalendarDayPayload,
  type AnnualCalendarRuleStatusPayload,
  buildAnnualCalendarDialogSections,
  formatAnnualCalendarRuleLines,
  formatAnnualCalendarStatusLabel,
  formatPendingQuotaStatus,
  renderAnnualCalendarDialogBody,
  resolveDirectAbsenceHourlyVisible,
} from '../../assets/absence-requests/annual-calendar.ts';

interface FakeElement {
  tagName: string;
  className: string;
  textContent: string | null;
  hidden: boolean;
  attributes: Record<string, string>;
  listeners: Record<string, Array<() => void>>;
  children: FakeElement[];
  appendChild<T extends FakeElement>(node: T): T;
  replaceChildren(): void;
  setAttribute(name: string, value: string): void;
  addEventListener(type: string, listener: () => void): void;
  click(): void;
}

function createFakeElement(tagName: string): FakeElement {
  const el: FakeElement = {
    tagName,
    className: '',
    textContent: null,
    hidden: false,
    attributes: {},
    listeners: {},
    children: [],
    appendChild<T extends FakeElement>(node: T): T {
      this.children.push(node);
      return node;
    },
    replaceChildren(): void {
      this.children = [];
      this.textContent = null;
    },
    setAttribute(name: string, value: string): void {
      this.attributes[name] = value;
    },
    addEventListener(type: string, listener: () => void): void {
      if (!this.listeners[type]) {
        this.listeners[type] = [];
      }
      this.listeners[type].push(listener);
    },
    click(): void {
      for (const listener of this.listeners.click ?? []) {
        listener();
      }
    },
  };
  return el;
}

function findAll(node: FakeElement, predicate: (el: FakeElement) => boolean): FakeElement[] {
  const out: FakeElement[] = [];
  if (predicate(node)) {
    out.push(node);
  }
  for (const child of node.children) {
    out.push(...findAll(child, predicate));
  }
  return out;
}

function collectText(node: FakeElement): string[] {
  const out: string[] = [];
  if (node.textContent !== null && node.textContent !== '') {
    out.push(node.textContent);
  }
  for (const child of node.children) {
    out.push(...collectText(child));
  }
  return out;
}

describe('annual-calendar pure logic and CSP-safe DOM renderer', () => {
  describe('formatAnnualCalendarStatusLabel and resolveDirectAbsenceHourlyVisible', () => {
    it('maps all calendar status keys to clear German labels', () => {
      assert.equal(formatAnnualCalendarStatusLabel('holiday'), 'Feiertag / Einrichtungsfrei');
      assert.equal(formatAnnualCalendarStatusLabel('reached'), 'Kontingent-Limit erreicht');
      assert.equal(formatAnnualCalendarStatusLabel('tight'), 'Kontingent knapp');
      assert.equal(formatAnnualCalendarStatusLabel('open'), 'Abwesenheiten im Limit');
      assert.equal(formatAnnualCalendarStatusLabel('none'), 'Keine Abwesenheiten');
    });

    it('shows hourly time fields strictly for overtime_reduction_hourly', () => {
      assert.equal(resolveDirectAbsenceHourlyVisible('overtime_reduction_hourly'), true);
      assert.equal(resolveDirectAbsenceHourlyVisible('urlaub'), false);
      assert.equal(resolveDirectAbsenceHourlyVisible('overtime_reduction_day'), false);
      assert.equal(resolveDirectAbsenceHourlyVisible('custom:FB'), false);
    });
  });

  describe('formatAnnualCalendarRuleLines', () => {
    it('formats area reached and facility tight lines with remaining counts', () => {
      const rule: AnnualCalendarRuleStatusPayload = {
        ruleName: 'Januar-Limit',
        areaName: 'Mitte',
        areaCurrentCount: 2,
        areaMaxAllowed: 2,
        areaRemainingSlots: 0,
        isAreaReached: true,
        isAreaTight: false,
        facilityCurrentCount: 3,
        facilityMaxAllowed: 4,
        facilityRemainingSlots: 1,
        isFacilityReached: false,
        isFacilityTight: true,
      };

      assert.deepEqual(formatAnnualCalendarRuleLines(rule), [
        'Regel "Januar-Limit" - Bereich Mitte: 2 / 2 - Limit erreicht',
        'Regel "Januar-Limit" - Haus gesamt: 3 / 4 - knapp (1 frei)',
      ]);
    });
  });

  describe('buildAnnualCalendarDialogSections and renderAnnualCalendarDialogBody', () => {
    it('renders quota rules, approved, sick, and pending entries safely via createElement + textContent without innerHTML', () => {
      const payload: AnnualCalendarDayPayload = {
        dateIso: '2027-01-12',
        dateGerman: '12.01.2027',
        weekdayShort: 'Di',
        isWeekend: false,
        isHoliday: false,
        holidayLabel: null,
        status: 'reached',
        canViewSensitive: true,
        approvedCount: 1,
        sickCount: 1,
        pendingCount: 1,
        ruleStatus: {
          ruleName: 'Januar',
          areaName: 'Mitte',
          areaCurrentCount: 2,
          areaMaxAllowed: 2,
          areaRemainingSlots: 0,
          isAreaReached: true,
          isAreaTight: false,
          facilityCurrentCount: 2,
          facilityMaxAllowed: 4,
          facilityRemainingSlots: 2,
          isFacilityReached: false,
          isFacilityTight: false,
        },
        entries: [
          {
            staffDisplayName: 'Anna <img src=x onerror=alert(1)>',
            areaName: 'Mitte',
            category: 'urlaub',
            typeLabel: 'Urlaub',
            shortCode: 'U',
            isPending: false,
            isSick: false,
            recordedByManagement: true,
            confirmationStatus: 'pending',
            confirmationLabel: 'Bestaetigung ausstehend',
            hourlyWindow: null,
          },
          {
            staffDisplayName: 'Berta Krank',
            areaName: 'Mitte',
            category: 'sick',
            typeLabel: 'Krank mit Attest (KA)',
            shortCode: 'KA',
            isPending: false,
            isSick: true,
            recordedByManagement: false,
            confirmationStatus: 'not_required',
            confirmationLabel: '',
            hourlyWindow: null,
          },
          {
            staffDisplayName: 'Carla Offen',
            areaName: 'Mitte',
            category: 'azv',
            typeLabel: 'AZV',
            shortCode: 'AZV',
            isPending: true,
            isSick: false,
            recordedByManagement: false,
            confirmationStatus: 'not_required',
            confirmationLabel: '',
            hourlyWindow: null,
          },
        ],
        approvalsUrl: '/facilities/f1/requests?tab=approvals',
      };

      const sections = buildAnnualCalendarDialogSections(payload);
      assert.equal(sections.title, 'Di, 12.01.2027');
      assert.equal(sections.approvedItems.length, 1);
      assert.equal(sections.sickItems.length, 1);
      assert.equal(sections.pendingItems.length, 1);
      assert.equal(sections.showApprovalsLink, true);

      const container = createFakeElement('div');
      const fakeDoc = { createElement: (tag: string): FakeElement => createFakeElement(tag) };
      renderAnnualCalendarDialogBody(fakeDoc, container, payload);

      const texts = collectText(container);
      assert.ok(texts.includes('Kontingent-Limit erreicht'));
      assert.ok(texts.includes('Regel "Januar" - Bereich Mitte: 2 / 2 - Limit erreicht'));
      // XSS payload stays literal plain text inside textContent (never parsed as HTML)
      assert.ok(texts.includes('Anna <img src=x onerror=alert(1)>'));
      assert.ok(texts.includes('Bestaetigung ausstehend'));
      assert.ok(texts.includes('Krankmeldungen (1)'));
      assert.ok(texts.includes('Offene Antraege (1)'));
    });

    it('masks sick section when canViewSensitive is false (Art. 9 DSGVO)', () => {
      const payload: AnnualCalendarDayPayload = {
        dateIso: '2027-01-13',
        dateGerman: '13.01.2027',
        weekdayShort: 'Mi',
        isWeekend: false,
        isHoliday: false,
        holidayLabel: null,
        status: 'open',
        canViewSensitive: false,
        approvedCount: 1,
        sickCount: 0,
        pendingCount: 0,
        ruleStatus: null,
        entries: [
          {
            staffDisplayName: 'Berta Neutral',
            areaName: 'Mitte',
            category: 'absent_neutral',
            typeLabel: 'Abwesend',
            shortCode: 'A',
            isPending: false,
            isSick: false,
            recordedByManagement: false,
            confirmationStatus: 'not_required',
            confirmationLabel: '',
            hourlyWindow: null,
          },
        ],
        approvalsUrl: '/facilities/f1/requests?tab=approvals',
      };

      const container = createFakeElement('div');
      const fakeDoc = { createElement: (tag: string): FakeElement => createFakeElement(tag) };
      const sections = renderAnnualCalendarDialogBody(fakeDoc, container, payload);

      assert.equal(sections.sickItems.length, 0);
      assert.equal(sections.approvedItems.length, 1);
      assert.equal(sections.showApprovalsLink, false);

      const texts = collectText(container);
      assert.ok(texts.includes('Abwesend'));
      assert.ok(!texts.some((t) => t.includes('Krank')));
    });

    it('renders conflict-free pending request with direct approve form, return_tab=calendar, and hidden reject panel', () => {
      const payload: AnnualCalendarDayPayload = {
        dateIso: '2027-10-12',
        dateGerman: '12.10.2027',
        weekdayShort: 'Di',
        isWeekend: false,
        isHoliday: false,
        holidayLabel: null,
        status: 'open',
        canViewSensitive: true,
        approvedCount: 0,
        sickCount: 0,
        pendingCount: 1,
        ruleStatus: null,
        entries: [
          {
            staffDisplayName: 'Carla Frei',
            areaName: 'Bereich X',
            category: 'urlaub',
            typeLabel: 'Urlaub',
            shortCode: 'U',
            isPending: true,
            isSick: false,
            recordedByManagement: false,
            confirmationStatus: 'not_required',
            confirmationLabel: '',
            hourlyWindow: null,
            requestId: 'req-free-1',
            startDateIso: '2027-10-12',
            endDateIso: '2027-10-14',
            dateRangeLabel: '12.10.2027 - 14.10.2027',
            canDecide: true,
            decideUrl: '/facilities/f1/requests/req-free-1/decide',
            csrfToken: 'csrf-token-free',
            quotaEvaluation: {
              hasConflict: false,
              conflictSummary: null,
              conflicts: [],
            },
          },
        ],
        approvalsUrl: '/facilities/f1/requests?tab=approvals',
      };

      const container = createFakeElement('div');
      const fakeDoc = { createElement: (tag: string): FakeElement => createFakeElement(tag) };
      renderAnnualCalendarDialogBody(fakeDoc, container, payload, { year: '2027', areaId: 'area-x' });

      const texts = collectText(container);
      assert.ok(texts.includes('Zeitraum: 12.10.2027 - 14.10.2027'));
      assert.ok(texts.includes('Keine Regelverletzung'));
      assert.ok(texts.includes('Bewilligen'));
      assert.ok(texts.includes('Ablehnen'));

      const forms = findAll(container, (el) => el.tagName === 'form');
      assert.equal(forms.length, 2); // Direct approve + inline reject
      const approveForm = forms[0];
      assert.ok(approveForm);
      assert.equal(approveForm.attributes.action, '/facilities/f1/requests/req-free-1/decide');
      const approveInputs = findAll(approveForm, (el) => el.tagName === 'input');
      assert.ok(approveInputs.some((i) => i.attributes.name === 'decision' && i.attributes.value === 'approve'));
      assert.ok(approveInputs.some((i) => i.attributes.name === '_token' && i.attributes.value === 'csrf-token-free'));
      assert.ok(approveInputs.some((i) => i.attributes.name === 'return_tab' && i.attributes.value === 'calendar'));
      assert.ok(approveInputs.some((i) => i.attributes.name === 'return_year' && i.attributes.value === '2027'));
      assert.ok(approveInputs.some((i) => i.attributes.name === 'return_area_id' && i.attributes.value === 'area-x'));
      assert.ok(!approveInputs.some((i) => i.attributes.name === 'confirm_quota_override'));

      const rejectPanels = findAll(container, (el) => 'data-cal-reject-panel' in el.attributes);
      assert.equal(rejectPanels.length, 1);
      const rejectPanel = rejectPanels[0];
      assert.ok(rejectPanel);
      assert.equal(rejectPanel.hidden, true);
    });

    it('renders conflict badge, inline override confirmation with confirm_quota_override=1, mutual panel toggle, and XSS-safe text', () => {
      const xssConflict = "Verletzt Regel '<script>alert(1)</script>' am 14.10.2027 - Bereich X (1/1 belegt)";
      const payload: AnnualCalendarDayPayload = {
        dateIso: '2027-10-12',
        dateGerman: '12.10.2027',
        weekdayShort: 'Di',
        isWeekend: false,
        isHoliday: false,
        holidayLabel: null,
        status: 'tight',
        canViewSensitive: true,
        approvedCount: 0,
        sickCount: 0,
        pendingCount: 1,
        ruleStatus: null,
        entries: [
          {
            staffDisplayName: 'Carla Konflikt',
            areaName: 'Bereich X',
            category: 'urlaub',
            typeLabel: 'Urlaub',
            shortCode: 'U',
            isPending: true,
            isSick: false,
            recordedByManagement: false,
            confirmationStatus: 'not_required',
            confirmationLabel: '',
            hourlyWindow: null,
            requestId: 'req-conflict-1',
            startDateIso: '2027-10-12',
            endDateIso: '2027-10-16',
            dateRangeLabel: '12.10.2027 - 16.10.2027',
            canDecide: true,
            decideUrl: '/facilities/f1/requests/req-conflict-1/decide',
            csrfToken: 'csrf-token-conflict',
            quotaEvaluation: {
              hasConflict: true,
              conflictSummary: xssConflict,
              conflicts: [
                {
                  dateIso: '2027-10-14',
                  dateGerman: '14.10.2027',
                  tier: 'area_specific',
                  ruleName: '<script>alert(1)</script>',
                  scopeLabel: 'Bereich X (Bereichs-Ausnahme)',
                  currentCount: 1,
                  maxAllowed: 1,
                  message: xssConflict,
                },
              ],
            },
          },
        ],
        approvalsUrl: '/facilities/f1/requests?tab=approvals',
      };

      const entry = payload.entries[0];
      assert.ok(entry);
      const status = formatPendingQuotaStatus(entry.quotaEvaluation);
      assert.equal(status.hasConflict, true);
      assert.equal(status.badgeText, 'Regelverletzung');

      const container = createFakeElement('div');
      const fakeDoc = { createElement: (tag: string): FakeElement => createFakeElement(tag) };
      renderAnnualCalendarDialogBody(fakeDoc, container, payload, { year: '2027', areaId: '' });

      const texts = collectText(container);
      assert.ok(texts.includes('Regelverletzung'));
      assert.ok(texts.includes(xssConflict));
      assert.ok(texts.includes('Regel wirklich uebergehen und trotzdem bewilligen?'));
      assert.ok(texts.includes('Trotzdem bewilligen'));

      const overridePanels = findAll(container, (el) => 'data-cal-override-panel' in el.attributes);
      const rejectPanels = findAll(container, (el) => 'data-cal-reject-panel' in el.attributes);
      assert.equal(overridePanels.length, 1);
      assert.equal(rejectPanels.length, 1);
      const overridePanel = overridePanels[0];
      const rejectPanel = rejectPanels[0];
      assert.ok(overridePanel);
      assert.ok(rejectPanel);
      assert.equal(overridePanel.hidden, true);
      assert.equal(rejectPanel.hidden, true);

      const overrideInputs = findAll(overridePanel, (el) => el.tagName === 'input');
      assert.ok(
        overrideInputs.some((i) => i.attributes.name === 'confirm_quota_override' && i.attributes.value === '1')
      );

      const approveTrigger = findAll(container, (el) => 'data-cal-approve-trigger' in el.attributes)[0];
      const rejectTrigger = findAll(container, (el) => 'data-cal-reject-trigger' in el.attributes)[0];
      assert.ok(approveTrigger);
      assert.ok(rejectTrigger);

      // Mutual exclusion: opening override panel closes reject panel and vice versa.
      approveTrigger.click();
      assert.equal(overridePanel.hidden, false);
      assert.equal(rejectPanel.hidden, true);
      assert.equal(approveTrigger.attributes['aria-expanded'], 'true');

      rejectTrigger.click();
      assert.equal(overridePanel.hidden, true);
      assert.equal(rejectPanel.hidden, false);
      assert.equal(approveTrigger.attributes['aria-expanded'], 'false');
      assert.equal(rejectTrigger.attributes['aria-expanded'], 'true');
    });

    it('renders zero forms, CSRF tokens, or decision buttons when canDecide is false', () => {
      const payload: AnnualCalendarDayPayload = {
        dateIso: '2027-10-12',
        dateGerman: '12.10.2027',
        weekdayShort: 'Di',
        isWeekend: false,
        isHoliday: false,
        holidayLabel: null,
        status: 'tight',
        canViewSensitive: true,
        approvedCount: 0,
        sickCount: 0,
        pendingCount: 1,
        ruleStatus: null,
        entries: [
          {
            staffDisplayName: 'Leitung Geschuetzt',
            areaName: 'Bereich X',
            category: 'urlaub',
            typeLabel: 'Urlaub',
            shortCode: 'U',
            isPending: true,
            isSick: false,
            recordedByManagement: false,
            confirmationStatus: 'not_required',
            confirmationLabel: '',
            hourlyWindow: null,
            requestId: 'req-readonly-1',
            startDateIso: '2027-10-12',
            endDateIso: '2027-10-13',
            dateRangeLabel: '12.10.2027 - 13.10.2027',
            canDecide: false,
            decideUrl: null,
            csrfToken: null,
            quotaEvaluation: {
              hasConflict: false,
              conflictSummary: null,
              conflicts: [],
            },
          },
        ],
        approvalsUrl: '/facilities/f1/requests?tab=approvals',
      };

      const container = createFakeElement('div');
      const fakeDoc = { createElement: (tag: string): FakeElement => createFakeElement(tag) };
      renderAnnualCalendarDialogBody(fakeDoc, container, payload);

      assert.equal(findAll(container, (el) => el.tagName === 'form').length, 0);
      assert.equal(findAll(container, (el) => el.tagName === 'button').length, 0);
      assert.equal(findAll(container, (el) => el.tagName === 'input').length, 0);
      assert.ok(collectText(container).includes('Entscheidung nur durch berechtigte Freigeber.'));
    });
  });
});
