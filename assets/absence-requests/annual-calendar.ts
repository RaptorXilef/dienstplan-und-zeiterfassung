export interface AnnualCalendarRuleStatusPayload {
  ruleName: string;
  areaRuleName?: string | null;
  facilityRuleName?: string | null;
  isAreaSpecificOverride?: boolean;
  areaName: string | null;
  areaCurrentCount: number;
  areaMaxAllowed: number | null;
  areaRemainingSlots: number | null;
  isAreaReached: boolean;
  isAreaTight: boolean;
  facilityCurrentCount: number;
  facilityMaxAllowed: number | null;
  facilityRemainingSlots: number | null;
  isFacilityReached: boolean;
  isFacilityTight: boolean;
}

interface AnnualCalendarQuotaConflictPayload {
  dateIso: string;
  dateGerman: string;
  tier: 'global_facility' | 'general_area' | 'area_specific' | string;
  ruleName: string;
  scopeLabel: string;
  currentCount: number;
  maxAllowed: number;
  message: string;
}

export interface AnnualCalendarQuotaEvaluationPayload {
  hasConflict: boolean;
  conflictSummary: string | null;
  conflicts: ReadonlyArray<AnnualCalendarQuotaConflictPayload>;
}

export interface AnnualCalendarReturnContext {
  year: string;
  areaId: string;
}

interface AnnualCalendarEntryPayload {
  staffDisplayName: string;
  areaName: string | null;
  category: string;
  typeLabel: string;
  shortCode: string;
  isPending: boolean;
  isSick: boolean;
  recordedByManagement: boolean;
  confirmationStatus: string;
  confirmationLabel: string;
  hourlyWindow: string | null;
  requestId?: string | null;
  startDateIso?: string | null;
  endDateIso?: string | null;
  dateRangeLabel?: string | null;
  canDecide?: boolean;
  decideUrl?: string | null;
  csrfToken?: string | null;
  quotaEvaluation?: AnnualCalendarQuotaEvaluationPayload | null;
}

export interface AnnualCalendarDayPayload {
  dateIso: string;
  dateGerman: string;
  weekdayShort: string;
  isWeekend: boolean;
  isHoliday: boolean;
  holidayLabel: string | null;
  status: string;
  canViewSensitive: boolean;
  approvedCount: number;
  sickCount: number;
  pendingCount: number;
  ruleStatus: AnnualCalendarRuleStatusPayload | null;
  entries: ReadonlyArray<AnnualCalendarEntryPayload>;
  approvalsUrl: string;
}

interface AnnualCalendarDialogSections {
  title: string;
  statusLabel: string;
  holidayBannerText: string | null;
  quotaLines: string[];
  approvedItems: ReadonlyArray<AnnualCalendarEntryPayload>;
  sickItems: ReadonlyArray<AnnualCalendarEntryPayload>;
  pendingItems: ReadonlyArray<AnnualCalendarEntryPayload>;
  showApprovalsLink: boolean;
  approvalsUrl: string;
}

export function formatAnnualCalendarStatusLabel(status: string): string {
  switch (status) {
    case 'holiday':
      return 'Feiertag / Einrichtungsfrei';
    case 'reached':
      return 'Kontingent-Limit erreicht';
    case 'tight':
      return 'Kontingent knapp';
    case 'open':
      return 'Abwesenheiten im Limit';
    default:
      return 'Keine Abwesenheiten';
  }
}

export function formatAnnualCalendarRuleLines(rule: AnnualCalendarRuleStatusPayload): string[] {
  const lines: string[] = [];

  if (rule.areaName !== null && rule.areaName !== '' && rule.areaMaxAllowed !== null) {
    const areaRuleLabel = rule.areaRuleName && rule.areaRuleName !== '' ? rule.areaRuleName : rule.ruleName;
    const overrideSuffix = rule.isAreaSpecificOverride ? ' (Bereichs-Ausnahme)' : '';
    const areaRemaining = rule.areaRemainingSlots ?? Math.max(0, rule.areaMaxAllowed - rule.areaCurrentCount);
    const areaSuffix = rule.isAreaReached
      ? ' - Limit erreicht'
      : rule.isAreaTight
        ? ` - knapp (${areaRemaining} frei)`
        : ` (${areaRemaining} frei)`;
    lines.push(
      `Regel "${areaRuleLabel}"${overrideSuffix} - Bereich ${rule.areaName}: ${rule.areaCurrentCount} / ${rule.areaMaxAllowed}${areaSuffix}`
    );
  }

  if (rule.facilityMaxAllowed !== null) {
    const facilityRuleLabel =
      rule.facilityRuleName && rule.facilityRuleName !== '' ? rule.facilityRuleName : rule.ruleName;
    const facilityRemaining =
      rule.facilityRemainingSlots ?? Math.max(0, rule.facilityMaxAllowed - rule.facilityCurrentCount);
    const facilitySuffix = rule.isFacilityReached
      ? ' - Limit erreicht'
      : rule.isFacilityTight
        ? ` - knapp (${facilityRemaining} frei)`
        : ` (${facilityRemaining} frei)`;
    lines.push(
      `Regel "${facilityRuleLabel}" - Haus gesamt: ${rule.facilityCurrentCount} / ${rule.facilityMaxAllowed}${facilitySuffix}`
    );
  }

  return lines;
}

export function buildAnnualCalendarDialogSections(payload: AnnualCalendarDayPayload): AnnualCalendarDialogSections {
  const approvedItems: AnnualCalendarEntryPayload[] = [];
  const sickItems: AnnualCalendarEntryPayload[] = [];
  const pendingItems: AnnualCalendarEntryPayload[] = [];

  for (const entry of payload.entries) {
    if (entry.isPending) {
      pendingItems.push(entry);
    } else if (payload.canViewSensitive && entry.isSick) {
      sickItems.push(entry);
    } else {
      approvedItems.push(entry);
    }
  }

  return {
    title: `${payload.weekdayShort}, ${payload.dateGerman}`,
    statusLabel: formatAnnualCalendarStatusLabel(payload.status),
    holidayBannerText: payload.isHoliday ? (payload.holidayLabel ?? 'Feiertag / Einrichtungsfrei') : null,
    quotaLines: payload.ruleStatus !== null ? formatAnnualCalendarRuleLines(payload.ruleStatus) : [],
    approvedItems,
    sickItems,
    pendingItems,
    showApprovalsLink: pendingItems.length > 0 && payload.approvalsUrl !== '',
    approvalsUrl: payload.approvalsUrl,
  };
}

export function resolveDirectAbsenceHourlyVisible(typeValue: string): boolean {
  return typeValue === 'overtime_reduction_hourly';
}

export function formatPendingQuotaStatus(evaluation: AnnualCalendarQuotaEvaluationPayload | null | undefined): {
  hasConflict: boolean;
  badgeText: string;
  badgeClass: string;
  messages: string[];
} {
  if (!evaluation?.hasConflict) {
    return {
      hasConflict: false,
      badgeText: 'Keine Regelverletzung',
      badgeClass: 'badge badge-success-soft',
      messages: [],
    };
  }

  const messages = evaluation.conflicts.map((conflict) => conflict.message);
  if (messages.length === 0 && evaluation.conflictSummary) {
    messages.push(evaluation.conflictSummary);
  }

  return {
    hasConflict: true,
    badgeText: 'Regelverletzung',
    badgeClass: 'badge badge-danger-soft',
    messages,
  };
}

function isSafeRelativePostUrl(url: string): boolean {
  return url.startsWith('/') && !url.startsWith('//');
}

interface MinimalDomNode {
  textContent: string | null;
  className: string;
  hidden?: boolean | 'until-found';
  setAttribute?(name: string, value: string): void;
  addEventListener?(type: string, listener: () => void): void;
}

interface MinimalDomDocument<TNode extends MinimalDomNode> {
  createElement(tagName: string): TNode;
}

function setAttr<TNode extends MinimalDomNode>(node: TNode, name: string, value: string): void {
  if (typeof node.setAttribute === 'function') {
    node.setAttribute(name, value);
  }
}

function onEvent<TNode extends MinimalDomNode>(node: TNode, type: string, listener: () => void): void {
  if (typeof node.addEventListener === 'function') {
    node.addEventListener(type, listener);
  }
}

function appendHiddenInput<TNode extends MinimalDomNode & { appendChild(node: TNode): unknown }>(
  doc: MinimalDomDocument<TNode>,
  form: TNode,
  name: string,
  value: string
): void {
  const input = doc.createElement('input');
  setAttr(input, 'type', 'hidden');
  setAttr(input, 'name', name);
  setAttr(input, 'value', value);
  appendChildNode(form, input);
}

function createDecisionForm<TNode extends MinimalDomNode & { appendChild(node: TNode): unknown }>(
  doc: MinimalDomDocument<TNode>,
  actionUrl: string,
  csrfToken: string,
  decision: 'approve' | 'reject',
  returnContext: AnnualCalendarReturnContext,
  confirmQuotaOverride: boolean
): TNode {
  const form = doc.createElement('form');
  form.className = 'mgmt-cal-decision-form';
  setAttr(form, 'method', 'post');
  setAttr(form, 'action', actionUrl);

  appendHiddenInput(doc, form, '_token', csrfToken);
  appendHiddenInput(doc, form, 'decision', decision);
  if (confirmQuotaOverride) {
    appendHiddenInput(doc, form, 'confirm_quota_override', '1');
  }
  appendHiddenInput(doc, form, 'return_tab', 'calendar');
  if (returnContext.year !== '') {
    appendHiddenInput(doc, form, 'return_year', returnContext.year);
  }
  if (returnContext.areaId !== '') {
    appendHiddenInput(doc, form, 'return_area_id', returnContext.areaId);
  }

  return form;
}

function appendPendingEntryList<TNode extends MinimalDomNode & { appendChild(node: TNode): unknown }>(
  doc: MinimalDomDocument<TNode>,
  container: TNode,
  items: ReadonlyArray<AnnualCalendarEntryPayload>,
  returnContext: AnnualCalendarReturnContext
): void {
  const list = doc.createElement('ul');
  list.className = 'mgmt-cal-dialog-list';

  items.forEach((item, index) => {
    const quotaStatus = formatPendingQuotaStatus(item.quotaEvaluation);

    const li = doc.createElement('li');
    li.className = quotaStatus.hasConflict
      ? 'mgmt-cal-pending-card mgmt-cal-pending-card-conflict'
      : 'mgmt-cal-pending-card';

    const headerRow = doc.createElement('div');
    headerRow.className = 'mgmt-cal-dialog-item-main';

    const nameEl = doc.createElement('strong');
    nameEl.textContent = item.staffDisplayName;
    appendChildNode(headerRow, nameEl);

    if (item.areaName !== null && item.areaName !== '') {
      const areaBadge = doc.createElement('span');
      areaBadge.className = 'badge badge-muted';
      areaBadge.textContent = item.areaName;
      appendChildNode(headerRow, areaBadge);
    }

    const typeBadge = doc.createElement('span');
    typeBadge.className = 'badge badge-warning';
    typeBadge.textContent = item.typeLabel;
    appendChildNode(headerRow, typeBadge);

    if (item.hourlyWindow !== null && item.hourlyWindow !== '') {
      const timeSpan = doc.createElement('span');
      timeSpan.className = 'text-muted tabular-nums';
      timeSpan.textContent = `(${item.hourlyWindow})`;
      appendChildNode(headerRow, timeSpan);
    }

    appendChildNode(li, headerRow);

    if (item.dateRangeLabel && item.dateRangeLabel !== '') {
      const rangeEl = doc.createElement('p');
      rangeEl.className = 'mgmt-cal-pending-range';
      rangeEl.textContent = `Zeitraum: ${item.dateRangeLabel}`;
      appendChildNode(li, rangeEl);
    }

    if (item.quotaEvaluation) {
      if (quotaStatus.hasConflict) {
        const conflictBox = doc.createElement('div');
        conflictBox.className = 'mgmt-cal-dialog-conflict-box';

        const conflictHeader = doc.createElement('div');
        const conflictBadge = doc.createElement('span');
        conflictBadge.className = quotaStatus.badgeClass;
        conflictBadge.textContent = quotaStatus.badgeText;
        appendChildNode(conflictHeader, conflictBadge);
        appendChildNode(conflictBox, conflictHeader);

        const conflictList = doc.createElement('ul');
        conflictList.className = 'mgmt-cal-dialog-conflict-list';
        for (const msg of quotaStatus.messages) {
          const conflictItem = doc.createElement('li');
          conflictItem.className = 'tabular-nums';
          conflictItem.textContent = msg;
          appendChildNode(conflictList, conflictItem);
        }
        appendChildNode(conflictBox, conflictList);
        appendChildNode(li, conflictBox);
      } else {
        const okRow = doc.createElement('div');
        const okBadge = doc.createElement('span');
        okBadge.className = quotaStatus.badgeClass;
        okBadge.textContent = quotaStatus.badgeText;
        appendChildNode(okRow, okBadge);
        appendChildNode(li, okRow);
      }
    }

    const canSubmitDecision =
      item.canDecide === true &&
      typeof item.decideUrl === 'string' &&
      isSafeRelativePostUrl(item.decideUrl) &&
      typeof item.csrfToken === 'string' &&
      item.csrfToken !== '';

    if (canSubmitDecision && item.decideUrl && item.csrfToken) {
      const actionsRow = doc.createElement('div');
      actionsRow.className = 'mgmt-cal-pending-actions';

      const rejectPanel = doc.createElement('div');
      rejectPanel.className = 'mgmt-cal-inline-panel';
      rejectPanel.hidden = true;
      setAttr(rejectPanel, 'data-cal-reject-panel', item.requestId ?? String(index));

      let overridePanel: TNode | null = null;
      let approveTriggerBtn: TNode | null = null;

      const rejectTriggerBtn = doc.createElement('button');
      rejectTriggerBtn.className = 'btn btn-danger touch-action';
      rejectTriggerBtn.textContent = 'Ablehnen';
      setAttr(rejectTriggerBtn, 'type', 'button');
      setAttr(rejectTriggerBtn, 'aria-expanded', 'false');
      setAttr(rejectTriggerBtn, 'data-cal-reject-trigger', item.requestId ?? String(index));

      if (quotaStatus.hasConflict) {
        overridePanel = doc.createElement('div');
        overridePanel.className = 'mgmt-cal-inline-panel mgmt-cal-inline-panel-warning';
        overridePanel.hidden = true;
        setAttr(overridePanel, 'data-cal-override-panel', item.requestId ?? String(index));

        approveTriggerBtn = doc.createElement('button');
        approveTriggerBtn.className = 'btn btn-primary touch-action';
        approveTriggerBtn.textContent = 'Bewilligen';
        setAttr(approveTriggerBtn, 'type', 'button');
        setAttr(approveTriggerBtn, 'aria-expanded', 'false');
        setAttr(approveTriggerBtn, 'data-cal-approve-trigger', item.requestId ?? String(index));
        appendChildNode(actionsRow, approveTriggerBtn);

        const confirmText = doc.createElement('p');
        confirmText.className = 'mgmt-cal-inline-panel-title';
        confirmText.textContent = 'Regel wirklich uebergehen und trotzdem bewilligen?';
        appendChildNode(overridePanel, confirmText);

        if (item.quotaEvaluation?.conflictSummary) {
          const summaryText = doc.createElement('p');
          summaryText.className = 'mgmt-cal-inline-panel-text tabular-nums';
          summaryText.textContent = item.quotaEvaluation.conflictSummary;
          appendChildNode(overridePanel, summaryText);
        }

        const overrideForm = createDecisionForm(doc, item.decideUrl, item.csrfToken, 'approve', returnContext, true);
        const overrideActions = doc.createElement('div');
        overrideActions.className = 'mgmt-cal-pending-actions';

        const overrideSubmitBtn = doc.createElement('button');
        overrideSubmitBtn.className = 'btn btn-primary touch-action';
        overrideSubmitBtn.textContent = 'Trotzdem bewilligen';
        setAttr(overrideSubmitBtn, 'type', 'submit');
        appendChildNode(overrideActions, overrideSubmitBtn);

        const overrideCancelBtn = doc.createElement('button');
        overrideCancelBtn.className = 'btn btn-secondary touch-action';
        overrideCancelBtn.textContent = 'Abbrechen';
        setAttr(overrideCancelBtn, 'type', 'button');
        appendChildNode(overrideActions, overrideCancelBtn);

        appendChildNode(overrideForm, overrideActions);
        appendChildNode(overridePanel, overrideForm);

        const currentOverridePanel = overridePanel;
        const currentApproveBtn = approveTriggerBtn;
        onEvent(currentApproveBtn, 'click', () => {
          const nextHidden = currentOverridePanel.hidden !== true;
          currentOverridePanel.hidden = nextHidden;
          setAttr(currentApproveBtn, 'aria-expanded', nextHidden ? 'false' : 'true');
          if (!nextHidden) {
            rejectPanel.hidden = true;
            setAttr(rejectTriggerBtn, 'aria-expanded', 'false');
          }
        });
        onEvent(overrideCancelBtn, 'click', () => {
          currentOverridePanel.hidden = true;
          setAttr(currentApproveBtn, 'aria-expanded', 'false');
        });
      } else {
        const directApproveForm = createDecisionForm(
          doc,
          item.decideUrl,
          item.csrfToken,
          'approve',
          returnContext,
          false
        );
        const directApproveBtn = doc.createElement('button');
        directApproveBtn.className = 'btn btn-primary touch-action';
        directApproveBtn.textContent = 'Bewilligen';
        setAttr(directApproveBtn, 'type', 'submit');
        appendChildNode(directApproveForm, directApproveBtn);
        appendChildNode(actionsRow, directApproveForm);
      }

      appendChildNode(actionsRow, rejectTriggerBtn);
      appendChildNode(li, actionsRow);

      if (overridePanel !== null) {
        appendChildNode(li, overridePanel);
      }

      const rejectForm = createDecisionForm(doc, item.decideUrl, item.csrfToken, 'reject', returnContext, false);
      const reasonId = `cal-reject-reason-${item.requestId ?? String(index)}`;

      const reasonLabel = doc.createElement('label');
      reasonLabel.className = 'mgmt-cal-inline-panel-title';
      reasonLabel.textContent = 'Begruendung (optional)';
      setAttr(reasonLabel, 'for', reasonId);
      appendChildNode(rejectForm, reasonLabel);

      const reasonTextarea = doc.createElement('textarea');
      setAttr(reasonTextarea, 'id', reasonId);
      setAttr(reasonTextarea, 'name', 'decision_reason');
      setAttr(reasonTextarea, 'rows', '2');
      setAttr(reasonTextarea, 'maxlength', '500');
      setAttr(reasonTextarea, 'placeholder', 'Optionale Begruendung...');
      appendChildNode(rejectForm, reasonTextarea);

      const rejectActions = doc.createElement('div');
      rejectActions.className = 'mgmt-cal-pending-actions';

      const rejectSubmitBtn = doc.createElement('button');
      rejectSubmitBtn.className = 'btn btn-danger touch-action';
      rejectSubmitBtn.textContent = 'Ablehnung bestaetigen';
      setAttr(rejectSubmitBtn, 'type', 'submit');
      appendChildNode(rejectActions, rejectSubmitBtn);

      const rejectCancelBtn = doc.createElement('button');
      rejectCancelBtn.className = 'btn btn-secondary touch-action';
      rejectCancelBtn.textContent = 'Abbrechen';
      setAttr(rejectCancelBtn, 'type', 'button');
      appendChildNode(rejectActions, rejectCancelBtn);

      appendChildNode(rejectForm, rejectActions);
      appendChildNode(rejectPanel, rejectForm);
      appendChildNode(li, rejectPanel);

      onEvent(rejectTriggerBtn, 'click', () => {
        const nextHidden = rejectPanel.hidden !== true;
        rejectPanel.hidden = nextHidden;
        setAttr(rejectTriggerBtn, 'aria-expanded', nextHidden ? 'false' : 'true');
        if (!nextHidden && overridePanel !== null && approveTriggerBtn !== null) {
          overridePanel.hidden = true;
          setAttr(approveTriggerBtn, 'aria-expanded', 'false');
        }
      });
      onEvent(rejectCancelBtn, 'click', () => {
        rejectPanel.hidden = true;
        setAttr(rejectTriggerBtn, 'aria-expanded', 'false');
      });
    } else if (item.canDecide === false) {
      const readonlyHint = doc.createElement('p');
      readonlyHint.className = 'text-muted mgmt-cal-readonly-hint';
      readonlyHint.textContent = 'Entscheidung nur durch berechtigte Freigeber.';
      appendChildNode(li, readonlyHint);
    }

    appendChildNode(list, li);
  });

  appendChildNode(container, list);
}

function appendChildNode<TNode extends MinimalDomNode>(
  parent: TNode & { appendChild(node: TNode): unknown },
  child: TNode
): void {
  parent.appendChild(child);
}

function appendSectionHeading<TNode extends MinimalDomNode & { appendChild(node: TNode): unknown }>(
  doc: MinimalDomDocument<TNode>,
  container: TNode,
  text: string
): void {
  const heading = doc.createElement('h3');
  heading.className = 'mgmt-cal-dialog-heading';
  heading.textContent = text;
  appendChildNode(container, heading);
}

function appendEntryList<TNode extends MinimalDomNode & { appendChild(node: TNode): unknown }>(
  doc: MinimalDomDocument<TNode>,
  container: TNode,
  items: ReadonlyArray<AnnualCalendarEntryPayload>,
  badgeClass: string
): void {
  const list = doc.createElement('ul');
  list.className = 'mgmt-cal-dialog-list';

  for (const item of items) {
    const li = doc.createElement('li');
    li.className = 'mgmt-cal-dialog-item';

    const mainWrap = doc.createElement('div');
    mainWrap.className = 'mgmt-cal-dialog-item-main';

    const nameEl = doc.createElement('strong');
    nameEl.textContent = item.staffDisplayName;
    appendChildNode(mainWrap, nameEl);

    if (item.areaName !== null && item.areaName !== '') {
      const areaBadge = doc.createElement('span');
      areaBadge.className = 'badge badge-muted';
      areaBadge.textContent = item.areaName;
      appendChildNode(mainWrap, areaBadge);
    }

    if (item.hourlyWindow !== null && item.hourlyWindow !== '') {
      const timeSpan = doc.createElement('span');
      timeSpan.className = 'text-muted tabular-nums';
      timeSpan.textContent = `(${item.hourlyWindow})`;
      appendChildNode(mainWrap, timeSpan);
    }

    appendChildNode(li, mainWrap);

    const badgeWrap = doc.createElement('div');
    badgeWrap.className = 'mgmt-cal-dialog-item-badges';

    const typeBadge = doc.createElement('span');
    typeBadge.className = `badge ${badgeClass}`;
    typeBadge.textContent = item.typeLabel;
    appendChildNode(badgeWrap, typeBadge);

    if (item.recordedByManagement && item.confirmationStatus !== 'not_required' && item.confirmationLabel !== '') {
      const confirmBadge = doc.createElement('span');
      confirmBadge.className =
        item.confirmationStatus === 'confirmed'
          ? 'badge badge-success-soft'
          : item.confirmationStatus === 'disputed'
            ? 'badge badge-danger-soft'
            : 'badge badge-warning';
      confirmBadge.textContent = item.confirmationLabel;
      appendChildNode(badgeWrap, confirmBadge);
    }

    appendChildNode(li, badgeWrap);
    appendChildNode(list, li);
  }

  appendChildNode(container, list);
}

/**
 * Safely populates the annual calendar day-detail dialog using createElement + textContent ONLY (zero innerHTML).
 */
export function renderAnnualCalendarDialogBody<TNode extends MinimalDomNode & { appendChild(node: TNode): unknown }>(
  doc: MinimalDomDocument<TNode>,
  container: TNode & { replaceChildren?: () => void },
  payload: AnnualCalendarDayPayload,
  returnContext: AnnualCalendarReturnContext = { year: '', areaId: '' }
): AnnualCalendarDialogSections {
  if (typeof container.replaceChildren === 'function') {
    container.replaceChildren();
  } else {
    container.textContent = '';
  }

  const sections = buildAnnualCalendarDialogSections(payload);

  const statusWrap = doc.createElement('div');
  statusWrap.className = 'mgmt-cal-dialog-status-row';
  const statusBadge = doc.createElement('span');
  statusBadge.className =
    payload.status === 'reached'
      ? 'badge badge-danger-soft'
      : payload.status === 'tight'
        ? 'badge badge-warning'
        : payload.status === 'open'
          ? 'badge badge-success-soft'
          : 'badge badge-muted';
  statusBadge.textContent = sections.statusLabel;
  appendChildNode(statusWrap, statusBadge);
  appendChildNode(container, statusWrap);

  if (sections.holidayBannerText !== null) {
    const banner = doc.createElement('p');
    banner.className = 'banner';
    banner.textContent = `Einrichtungsfrei / Feiertag: ${sections.holidayBannerText}`;
    appendChildNode(container, banner);
    return sections;
  }

  if (sections.quotaLines.length > 0) {
    const quotaBox = doc.createElement('div');
    quotaBox.className = 'mgmt-cal-dialog-quota-box';
    appendSectionHeading(doc, quotaBox, 'Aktive Kontingent-Regeln');
    const quotaList = doc.createElement('ul');
    quotaList.className = 'mgmt-cal-dialog-quota-list';
    for (const line of sections.quotaLines) {
      const li = doc.createElement('li');
      li.className = 'tabular-nums';
      li.textContent = line;
      appendChildNode(quotaList, li);
    }
    appendChildNode(quotaBox, quotaList);
    appendChildNode(container, quotaBox);
  }

  if (sections.approvedItems.length > 0) {
    appendSectionHeading(doc, container, `Genehmigte Abwesenheiten (${sections.approvedItems.length})`);
    appendEntryList(doc, container, sections.approvedItems, 'badge-success-soft');
  }

  if (payload.canViewSensitive && sections.sickItems.length > 0) {
    appendSectionHeading(doc, container, `Krankmeldungen (${sections.sickItems.length})`);
    appendEntryList(doc, container, sections.sickItems, 'badge-danger-soft');
  }

  if (sections.pendingItems.length > 0) {
    appendSectionHeading(doc, container, `Offene Antraege (${sections.pendingItems.length})`);
    appendPendingEntryList(doc, container, sections.pendingItems, returnContext);
  }

  if (sections.approvedItems.length === 0 && sections.sickItems.length === 0 && sections.pendingItems.length === 0) {
    const emptyText = doc.createElement('p');
    emptyText.className = 'text-muted';
    emptyText.textContent =
      'Fuer diesen Tag sind im ausgewaehlten Bereich keine Abwesenheiten oder Antraege hinterlegt.';
    appendChildNode(container, emptyText);
  }

  return sections;
}

export function initAnnualCalendarDialog(): void {
  const root = document.querySelector<HTMLElement>('[data-annual-calendar-root]');
  const dialogEl = document.querySelector<HTMLElement>('[data-annual-cal-dialog]');
  if (!root || !(dialogEl instanceof HTMLDialogElement)) {
    return;
  }

  const titleEl = dialogEl.querySelector<HTMLElement>('[data-annual-cal-dialog-title]');
  const bodyEl = dialogEl.querySelector<HTMLElement>('[data-annual-cal-dialog-body]');
  const approvalsLink = dialogEl.querySelector<HTMLAnchorElement>('[data-annual-cal-approvals-link]');
  if (!titleEl || !bodyEl) {
    return;
  }

  let activeAbortController: AbortController | null = null;

  dialogEl.addEventListener('close', () => {
    if (activeAbortController !== null) {
      activeAbortController.abort();
      activeAbortController = null;
    }
  });

  const returnContext: AnnualCalendarReturnContext = {
    year: dialogEl.dataset.annualCalYear ?? '',
    areaId: dialogEl.dataset.annualCalAreaId ?? '',
  };

  const dayButtons = root.querySelectorAll<HTMLButtonElement>('button[data-annual-cal-day]');
  for (const btn of dayButtons) {
    btn.addEventListener('click', () => {
      const url = btn.dataset.annualCalUrl ?? '';
      const dateIso = btn.dataset.annualCalDay ?? '';
      if (url === '' || dateIso === '') {
        return;
      }

      if (activeAbortController !== null) {
        activeAbortController.abort();
      }
      activeAbortController = new AbortController();

      titleEl.textContent = `Tagesdetails (${dateIso})`;
      bodyEl.replaceChildren();
      const loadingP = document.createElement('p');
      loadingP.className = 'text-muted';
      loadingP.textContent = 'Lade Tagesdetails...';
      bodyEl.appendChild(loadingP);

      if (approvalsLink) {
        approvalsLink.hidden = true;
      }

      if (!dialogEl.open) {
        dialogEl.showModal();
      }

      void fetch(url, {
        method: 'GET',
        headers: { Accept: 'application/json' },
        credentials: 'same-origin',
        signal: activeAbortController.signal,
      })
        .then(async (response) => {
          if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
          }
          return (await response.json()) as AnnualCalendarDayPayload;
        })
        .then((payload) => {
          const sections = renderAnnualCalendarDialogBody(document, bodyEl, payload, returnContext);
          titleEl.textContent = sections.title;
          if (approvalsLink) {
            approvalsLink.hidden = !sections.showApprovalsLink;
            if (sections.showApprovalsLink) {
              approvalsLink.href = sections.approvalsUrl;
            }
          }
        })
        .catch((error: unknown) => {
          if (error instanceof DOMException && error.name === 'AbortError') {
            return;
          }
          bodyEl.replaceChildren();
          const errP = document.createElement('p');
          errP.className = 'banner banner-danger';
          errP.textContent = 'Tagesdetails konnten nicht geladen werden. Bitte versuchen Sie es erneut.';
          bodyEl.appendChild(errP);
        });
    });
  }
}
