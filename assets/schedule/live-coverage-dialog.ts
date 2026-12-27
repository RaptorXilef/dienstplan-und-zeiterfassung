import {
  type CoverageCellInput,
  type CoverageRuleConfig,
  type CoverageRuleEvaluation,
  evaluateCoverageRulesForDay,
  evaluateEligibleStaffForRule,
  type TrafficLightState,
} from './coverage-traffic-light.ts';
import type { DayRuleCoverageFindingDto, WeekCoverageReportDto } from './types.ts';

export interface LiveCoverageDialogDayMeta {
  day: number;
  shortLabel: string;
  dateLabel: string;
  isWeekend: boolean;
}

export interface LiveCoverageDialogOptions {
  dialog: HTMLDialogElement;
  weekNumber: number;
  year: number;
  weekdays: ReadonlyArray<LiveCoverageDialogDayMeta>;
  getRules: () => ReadonlyArray<CoverageRuleConfig>;
  getDayRows: (day: number) => ReadonlyArray<CoverageCellInput>;
  isDayHoliday: (day: number) => boolean;
  isWeekendVisible: () => boolean;
  isDraftLive: () => boolean;
  getServerReport: () => WeekCoverageReportDto | null;
  onHighlightRule: (day: number, rule: CoverageRuleConfig) => void;
}

export interface LiveCoverageDialogController {
  openForDay(day?: number): void;
  refreshIfOpen(): void;
}

function worstState(states: ReadonlyArray<TrafficLightState>): TrafficLightState {
  if (states.includes('under')) {
    return 'under';
  }
  if (states.includes('tight')) {
    return 'tight';
  }
  if (states.includes('ok')) {
    return 'ok';
  }
  if (states.includes('holiday')) {
    return 'holiday';
  }
  return 'inactive';
}

function stateLabel(state: TrafficLightState): string {
  switch (state) {
    case 'under':
      return 'Verstoss';
    case 'tight':
      return 'Unter Ideal';
    case 'ok':
      return 'Optimal';
    case 'holiday':
      return 'Feiertag / Frei';
    default:
      return 'Keine Regel';
  }
}

function statePillClass(state: TrafficLightState): string {
  switch (state) {
    case 'under':
      return 'coverage-pill coverage-pill-violation';
    case 'tight':
      return 'coverage-pill coverage-pill-below_ideal';
    case 'ok':
      return 'coverage-pill coverage-pill-optimal';
    default:
      return 'coverage-pill coverage-pill-holiday_skipped';
  }
}

export function createLiveCoverageDialog(options: LiveCoverageDialogOptions): LiveCoverageDialogController {
  const { dialog } = options;
  const summaryEl = dialog.querySelector<HTMLElement>('[data-live-coverage-summary]');
  const tabsEl = dialog.querySelector<HTMLElement>('[data-live-coverage-tabs]');
  const listEl = dialog.querySelector<HTMLElement>('[data-live-coverage-list]');
  const draftBadgeEl = dialog.querySelector<HTMLElement>('[data-live-coverage-draft-badge]');
  const closeButtons = dialog.querySelectorAll<HTMLButtonElement>('[data-dialog-close]');

  let selectedDay = 1;

  for (const closeBtn of closeButtons) {
    closeBtn.addEventListener('click', () => {
      if (dialog.open) {
        dialog.close();
      }
    });
  }

  function evaluateWeek(): Map<number, CoverageRuleEvaluation[]> {
    const rules = options.getRules();
    const map = new Map<number, CoverageRuleEvaluation[]>();
    for (let day = 1; day <= 7; day += 1) {
      const dayRows = options.getDayRows(day);
      const isHoliday = options.isDayHoliday(day);
      map.set(day, evaluateCoverageRulesForDay(day, rules, dayRows, isHoliday));
    }
    return map;
  }

  function findServerFinding(day: number, rule: CoverageRuleConfig): DayRuleCoverageFindingDto | null {
    if (options.isDraftLive()) {
      return null;
    }
    const report = options.getServerReport();
    if (!report) {
      return null;
    }
    const colonIdx = rule.id.indexOf(':');
    const baseRuleId = colonIdx > 0 ? rule.id.slice(0, colonIdx) : rule.id;
    const expectedAreaId = rule.areaId ?? null;
    for (const finding of report.findings) {
      if (finding.dayOfWeek === day && finding.ruleId === baseRuleId && (finding.areaId ?? null) === expectedAreaId) {
        return finding;
      }
    }
    return null;
  }

  function render(): void {
    const evalsByDay = evaluateWeek();
    const weekendVisible = options.isWeekendVisible();
    const visibleWeekdays = options.weekdays.filter(
      (meta) => !meta.isWeekend || weekendVisible || (evalsByDay.get(meta.day)?.length ?? 0) > 0
    );

    if (!visibleWeekdays.some((m) => m.day === selectedDay)) {
      selectedDay = visibleWeekdays[0]?.day ?? 1;
    }

    let violationCount = 0;
    let tightCount = 0;
    let okCount = 0;
    let holidayCount = 0;

    for (const meta of visibleWeekdays) {
      for (const ev of evalsByDay.get(meta.day) ?? []) {
        if (ev.state === 'under') {
          violationCount += 1;
        } else if (ev.state === 'tight') {
          tightCount += 1;
        } else if (ev.state === 'ok') {
          okCount += 1;
        } else if (ev.state === 'holiday') {
          holidayCount += 1;
        }
      }
    }

    if (draftBadgeEl) {
      draftBadgeEl.hidden = !options.isDraftLive();
    }

    if (summaryEl) {
      const chips: HTMLElement[] = [];

      const overallState: TrafficLightState =
        violationCount > 0 ? 'under' : tightCount > 0 ? 'tight' : okCount > 0 ? 'ok' : 'holiday';

      const overallPill = document.createElement('span');
      overallPill.className = statePillClass(overallState);
      overallPill.textContent =
        violationCount + tightCount + okCount + holidayCount === 0 ? 'Keine Regeln aktiv' : stateLabel(overallState);
      chips.push(overallPill);

      const violChip = document.createElement('span');
      violChip.className = 'badge badge-danger-soft tabular-nums';
      violChip.textContent = `Verstoesse: ${violationCount}`;
      chips.push(violChip);

      const tightChip = document.createElement('span');
      tightChip.className = 'badge badge-warning tabular-nums';
      tightChip.textContent = `Unter Ideal: ${tightCount}`;
      chips.push(tightChip);

      const okChip = document.createElement('span');
      okChip.className = 'badge badge-success-soft tabular-nums';
      okChip.textContent = `Optimal: ${okCount}`;
      chips.push(okChip);

      if (holidayCount > 0) {
        const holChip = document.createElement('span');
        holChip.className = 'badge badge-muted tabular-nums';
        holChip.textContent = `Feiertag/Frei: ${holidayCount}`;
        chips.push(holChip);
      }

      summaryEl.replaceChildren(...chips);
    }

    if (tabsEl) {
      const tabButtons: HTMLButtonElement[] = [];
      for (const meta of visibleWeekdays) {
        const dayEvals = evalsByDay.get(meta.day) ?? [];
        const dayWorst = worstState(dayEvals.map((e) => e.state));
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = `live-coverage-day-tab${meta.day === selectedDay ? ' is-active' : ''}`;
        btn.dataset.liveCoverageDayTab = String(meta.day);
        btn.dataset.state = dayWorst;
        btn.setAttribute('role', 'tab');
        btn.setAttribute('aria-selected', meta.day === selectedDay ? 'true' : 'false');

        const dot = document.createElement('span');
        dot.className = 'live-coverage-tab-dot';
        dot.setAttribute('aria-hidden', 'true');

        const text = document.createElement('span');
        text.className = 'tabular-nums';
        text.textContent = `${meta.shortLabel} ${meta.dateLabel}`;

        btn.append(dot, text);
        btn.addEventListener('click', () => {
          selectedDay = meta.day;
          render();
        });
        tabButtons.push(btn);
      }
      tabsEl.replaceChildren(...tabButtons);
    }

    if (!listEl) {
      return;
    }

    const dayEvals = evalsByDay.get(selectedDay) ?? [];
    if (dayEvals.length === 0) {
      const empty = document.createElement('p');
      empty.className = 'text-muted live-coverage-empty';
      empty.textContent = 'Fuer diesen Tag sind keine Besetzungsregeln aktiv.';
      listEl.replaceChildren(empty);
      return;
    }

    const dayRows = options.getDayRows(selectedDay);
    const cards: HTMLElement[] = [];

    for (const ev of dayEvals) {
      const serverFinding = findServerFinding(selectedDay, ev.rule);

      const card = document.createElement('article');
      card.className = `live-coverage-rule-card live-coverage-rule-card--${ev.state}`;
      card.dataset.liveCoverageRuleId = ev.rule.id;

      const header = document.createElement('div');
      header.className = 'live-coverage-rule-head';

      const titleWrap = document.createElement('div');
      titleWrap.className = 'live-coverage-rule-title-wrap';

      const shortCode = document.createElement('span');
      shortCode.className = 'badge badge-muted live-coverage-rule-short tabular-nums';
      shortCode.textContent = ev.rule.shortLabel;

      const title = document.createElement('strong');
      title.textContent = ev.rule.name;

      const scope = document.createElement('span');
      scope.className = 'badge';
      scope.textContent = ev.rule.scopeLabel;

      const windowSpan = document.createElement('span');
      windowSpan.className = 'text-muted tabular-nums';
      windowSpan.textContent = ev.windowLabel;

      titleWrap.append(shortCode, title, scope, windowSpan);

      const statusPill = document.createElement('span');
      statusPill.className = statePillClass(ev.state);
      statusPill.textContent = stateLabel(ev.state);

      header.append(titleWrap, statusPill);
      card.append(header);

      if (ev.state === 'holiday') {
        const holText = document.createElement('p');
        holText.className = 'text-muted live-coverage-rule-note';
        holText.textContent = 'Feiertag / Einrichtungsfrei - Regel fuer diesen Tag ausgesetzt.';
        card.append(holText);
        cards.push(card);
        continue;
      }

      const metricsRow = document.createElement('div');
      metricsRow.className = 'live-coverage-rule-metrics tabular-nums';

      const staffMetric = document.createElement('span');
      let staffText = `Besetzung: ${ev.minObservedStaff} / Min ${ev.rule.minStaff}`;
      if (ev.rule.idealStaff !== null) {
        staffText += ` (Ideal ${ev.rule.idealStaff})`;
      }
      if (ev.rule.maxStaff !== null) {
        staffText += ` (Max ${ev.rule.maxStaff})`;
      }
      staffMetric.textContent = staffText;
      metricsRow.append(staffMetric);

      if (ev.rule.minQualifiedAdults > 0) {
        const qualMetric = document.createElement('span');
        qualMetric.textContent = `Fachkraft: ${ev.minObservedQualified}/${ev.rule.minQualifiedAdults}`;
        metricsRow.append(qualMetric);
      }

      if (ev.rule.requireKeyHolder) {
        const keyMetric = document.createElement('span');
        keyMetric.textContent = ev.keyHolderCovered ? 'Schluessel: OK' : 'Schluessel: Fehlt';
        metricsRow.append(keyMetric);
      }

      card.append(metricsRow);

      const issueSummaries: string[] =
        serverFinding && serverFinding.issues.length > 0
          ? serverFinding.issues.map((issue) => issue.summary)
          : ev.issues.map((issue) => issue.summary);

      if (issueSummaries.length > 0) {
        const issueList = document.createElement('ul');
        issueList.className = 'live-coverage-issue-list';
        for (const summaryText of issueSummaries) {
          const li = document.createElement('li');
          li.textContent = summaryText;
          issueList.append(li);
        }
        card.append(issueList);
      }

      const footer = document.createElement('div');
      footer.className = 'live-coverage-rule-footer';

      const eligibleResults = evaluateEligibleStaffForRule(selectedDay, ev.rule, dayRows);
      const eligibleCount = eligibleResults.filter((r) => r.eligible).length;
      const eligibleWithHoursCount = eligibleResults.filter((r) => r.eligible && r.hasRemainingHours).length;

      const eligibleHint = document.createElement('span');
      eligibleHint.className = 'text-muted tabular-nums';
      eligibleHint.textContent =
        eligibleCount > 0
          ? `${eligibleCount} konfliktfreie Person(en) verfuegbar (${eligibleWithHoursCount} mit Reststunden)`
          : 'Aktuell keine konfliktfreien Personen frei';

      const highlightBtn = document.createElement('button');
      highlightBtn.type = 'button';
      highlightBtn.className = 'btn btn-secondary live-coverage-highlight-btn';
      highlightBtn.dataset.coverageHighlightRule = ev.rule.id;
      highlightBtn.textContent = 'Einspringer zeigen';
      highlightBtn.disabled = eligibleCount === 0;
      highlightBtn.addEventListener('click', () => {
        if (dialog.open) {
          dialog.close();
        }
        options.onHighlightRule(selectedDay, ev.rule);
      });

      footer.append(eligibleHint, highlightBtn);
      card.append(footer);
      cards.push(card);
    }

    listEl.replaceChildren(...cards);
  }

  return {
    openForDay(day?: number): void {
      if (day !== undefined && day >= 1 && day <= 7) {
        selectedDay = day;
      } else {
        const evalsByDay = evaluateWeek();
        let bestDay = 1;
        for (let d = 1; d <= 7; d += 1) {
          const evs = evalsByDay.get(d) ?? [];
          if (evs.some((e) => e.state === 'under')) {
            bestDay = d;
            break;
          }
        }
        selectedDay = bestDay;
      }
      render();
      if (!dialog.open) {
        dialog.showModal();
      }
    },
    refreshIfOpen(): void {
      if (dialog.open) {
        render();
      }
    },
  };
}
