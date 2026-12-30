import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import {
  type AnnualCalendarDayPayload,
  type AnnualCalendarRuleStatusPayload,
  buildAnnualCalendarDialogSections,
  formatAnnualCalendarRuleLines,
  formatAnnualCalendarStatusLabel,
  renderAnnualCalendarDialogBody,
  resolveDirectAbsenceHourlyVisible,
} from '../../assets/absence-requests/annual-calendar.ts';

interface FakeElement {
  tagName: string;
  className: string;
  textContent: string | null;
  children: FakeElement[];
  appendChild<T extends FakeElement>(node: T): T;
  replaceChildren(): void;
}

function createFakeElement(tagName: string): FakeElement {
  const el: FakeElement = {
    tagName,
    className: '',
    textContent: null,
    children: [],
    appendChild<T extends FakeElement>(node: T): T {
      this.children.push(node);
      return node;
    },
    replaceChildren(): void {
      this.children = [];
      this.textContent = null;
    },
  };
  return el;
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
  });
});
