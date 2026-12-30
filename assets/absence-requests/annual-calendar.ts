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

interface MinimalDomNode {
  textContent: string | null;
  className: string;
}

interface MinimalDomDocument<TNode extends MinimalDomNode> {
  createElement(tagName: string): TNode;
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
  payload: AnnualCalendarDayPayload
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
    appendEntryList(doc, container, sections.pendingItems, 'badge-warning');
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
          const sections = renderAnnualCalendarDialogBody(document, bodyEl, payload);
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
