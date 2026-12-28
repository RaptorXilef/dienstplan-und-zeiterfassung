import type { DayRuleCoverageFindingDto, WeekScheduleDto } from './types.ts';

interface LiveWarningChipModel {
  id: string;
  shortLabel: string;
  detailTitle: string;
  detailText: string;
  plainSummary: string;
}

interface LiveWarningDayGroupModel {
  dayOfWeek: number;
  dayLabel: string;
  items: LiveWarningChipModel[];
}

interface LiveEmployeeWarningModel {
  staffName: string;
  message: string;
  plainSummary: string;
}

export interface LiveWarningsSummaryModel {
  totalCount: number;
  dayGroups: LiveWarningDayGroupModel[];
  employeeWarnings: LiveEmployeeWarningModel[];
}

const WEEKDAY_SHORT_LABELS: Record<number, string> = {
  1: 'Mo',
  2: 'Di',
  3: 'Mi',
  4: 'Do',
  5: 'Fr',
  6: 'Sa',
  7: 'So',
};

const REDUNDANT_RULE_SUFFIX_RE =
  /\s*\((?:Mindestbesetzung|Sollbesetzung|Idealbesetzung|Pflichtbesetzung|Besetzung|Gesamthaus)\)\s*$/iu;

export function shortenCoverageRuleName(ruleName: string, areaName: string | null): string {
  const original = ruleName.trim();
  let clean = original !== '' ? original : 'Besetzung';
  clean = clean.replace(REDUNDANT_RULE_SUFFIX_RE, '').trim();
  if (clean === '') {
    clean = original !== '' ? original : 'Besetzung';
  }

  const trimmedArea = areaName !== null ? areaName.trim() : '';
  if (trimmedArea !== '' && !clean.toLowerCase().includes(trimmedArea.toLowerCase())) {
    return `${clean} - ${trimmedArea}`;
  }

  return clean;
}

function joinGermanList(parts: readonly string[]): string {
  if (parts.length === 0) {
    return '';
  }
  if (parts.length === 1) {
    return parts[0] ?? '';
  }
  if (parts.length === 2) {
    return `${parts[0] ?? ''} und ${parts[1] ?? ''}`;
  }
  return `${parts.slice(0, -1).join(', ')} und ${parts[parts.length - 1] ?? ''}`;
}

function buildPlainGermanSentence(
  minStaff: number,
  maxStaff: number | null,
  minQualifiedAdults: number,
  requireKeyHolder: boolean,
  observedStaff: number,
  observedQualifiedAdults: number,
  keyHolderCovered: boolean,
  fallbackReason: string
): string {
  const missingStaff = Math.max(0, minStaff - observedStaff);
  const overMaxStaff = maxStaff !== null && observedStaff > maxStaff ? observedStaff - maxStaff : 0;
  const missingQualified = Math.max(0, minQualifiedAdults - observedQualifiedAdults);
  const missingKeyHolder = requireKeyHolder && !keyHolderCovered;

  const missingParts: string[] = [];
  if (missingStaff === 1) {
    missingParts.push('1 Person');
  } else if (missingStaff > 1) {
    missingParts.push(`${missingStaff} Personen`);
  }

  if (missingQualified === 1) {
    missingParts.push('1 qual. Fach-/Ergaenzungskraft');
  } else if (missingQualified > 1) {
    missingParts.push(`${missingQualified} qual. Fach-/Ergaenzungskraefte`);
  }

  if (missingKeyHolder) {
    missingParts.push('1 Schluesseltraeger');
  }

  const sentences: string[] = [];
  if (missingParts.length > 0) {
    const isSingular =
      missingParts.length === 1 &&
      (missingStaff === 1 ||
        (missingStaff === 0 && missingQualified === 1) ||
        (missingStaff === 0 && missingQualified === 0 && missingKeyHolder));
    const verb = isSingular ? 'Es fehlt' : 'Es fehlen';
    sentences.push(`${verb} ${joinGermanList(missingParts)}.`);
  }

  if (overMaxStaff > 0 && maxStaff !== null) {
    const overLabel = overMaxStaff === 1 ? '1 Person' : `${overMaxStaff} Personen`;
    sentences.push(`Zu viele Personen eingeplant: ${overLabel} ueber dem Maximum (max. ${maxStaff}).`);
  }

  if (sentences.length > 0) {
    return sentences.join(' ');
  }

  const trimmedFallback = fallbackReason.trim();
  if (trimmedFallback !== '') {
    return trimmedFallback.endsWith('.') ? trimmedFallback : `${trimmedFallback}.`;
  }

  return 'Besetzungsregel nicht erfuellt.';
}

function formatCoverageCountSuffix(finding: DayRuleCoverageFindingDto): string {
  if (finding.minObservedStaff < finding.minStaff) {
    return `(${finding.minObservedStaff}/${finding.minStaff})`;
  }
  if (finding.maxStaff !== null && finding.maxObservedStaff > finding.maxStaff) {
    return `(${finding.maxObservedStaff}/max. ${finding.maxStaff})`;
  }
  if (finding.minObservedQualifiedAdults < finding.minQualifiedAdults) {
    return `(${finding.minObservedQualifiedAdults}/${finding.minQualifiedAdults} Fachkr.)`;
  }
  if (finding.requireKeyHolder && !finding.keyHolderCovered) {
    return '(Schluessel fehlt)';
  }
  return `(${finding.minObservedStaff}/${finding.minStaff})`;
}

export function formatCoverageDetailText(finding: DayRuleCoverageFindingDto): string {
  const scope = finding.scopeLabel.trim() !== '' ? finding.scopeLabel.trim() : (finding.areaName ?? 'Gesamthaus');
  const hardIssues = finding.issues.filter((issue) => issue.isHardViolation);
  const relevantIssues = hardIssues.length > 0 ? hardIssues : finding.issues;

  if (relevantIssues.length === 0) {
    const sentence = buildPlainGermanSentence(
      finding.minStaff,
      finding.maxStaff,
      finding.minQualifiedAdults,
      finding.requireKeyHolder,
      finding.minObservedStaff,
      finding.minObservedQualifiedAdults,
      finding.keyHolderCovered,
      ''
    );
    return `${scope}, ${finding.timeRangeLabel}: ${sentence}`;
  }

  if (relevantIssues.length === 1) {
    const issue = relevantIssues[0];
    if (!issue) {
      return `${scope}, ${finding.timeRangeLabel}: Besetzungsregel nicht erfuellt.`;
    }
    const windowLabel = `${issue.startFormatted}-${issue.endFormatted}`;
    const sentence = buildPlainGermanSentence(
      finding.minStaff,
      finding.maxStaff,
      finding.minQualifiedAdults,
      finding.requireKeyHolder,
      issue.observedStaff,
      issue.observedQualifiedAdults,
      issue.keyHolderCovered,
      issue.reason
    );
    return `${scope}, ${windowLabel}: ${sentence}`;
  }

  const segments = relevantIssues.map((issue) => {
    const windowLabel = `${issue.startFormatted}-${issue.endFormatted}`;
    const sentence = buildPlainGermanSentence(
      finding.minStaff,
      finding.maxStaff,
      finding.minQualifiedAdults,
      finding.requireKeyHolder,
      issue.observedStaff,
      issue.observedQualifiedAdults,
      issue.keyHolderCovered,
      issue.reason
    );
    return `${windowLabel}: ${sentence}`;
  });

  return `${scope} - ${segments.join(' ')}`;
}

function formatCoverageFindingChip(
  finding: DayRuleCoverageFindingDto,
  dayLabel: string,
  indexInDay: number
): LiveWarningChipModel {
  const shortRuleName = shortenCoverageRuleName(finding.ruleName, finding.areaName);
  const countSuffix = formatCoverageCountSuffix(finding);
  const shortLabel = `${shortRuleName} ${countSuffix}`;
  const detailTitle = `${dayLabel} - ${shortRuleName}`;
  const detailText = formatCoverageDetailText(finding);
  const plainSummary = `${dayLabel} - ${shortLabel}: ${detailText}`;

  return {
    id: `live-warn-d${finding.dayOfWeek}-${indexInDay}`,
    shortLabel,
    detailTitle,
    detailText,
    plainSummary,
  };
}

export function buildLiveWarningsModel(schedule: WeekScheduleDto): LiveWarningsSummaryModel {
  const itemsByDay = new Map<number, LiveWarningChipModel[]>();
  let coverageCount = 0;

  const report = schedule.coverageReport;
  if (report?.hasActiveRules && report.violationCount > 0) {
    for (const finding of report.findings) {
      if (finding.status !== 'violation') {
        continue;
      }
      const dayLabel = WEEKDAY_SHORT_LABELS[finding.dayOfWeek] ?? `Tag ${finding.dayOfWeek}`;
      const existing = itemsByDay.get(finding.dayOfWeek) ?? [];
      existing.push(formatCoverageFindingChip(finding, dayLabel, existing.length));
      itemsByDay.set(finding.dayOfWeek, existing);
      coverageCount += 1;
    }
  }

  const sortedDays = Array.from(itemsByDay.keys()).sort((a, b) => a - b);
  const dayGroups: LiveWarningDayGroupModel[] = sortedDays.map((dayOfWeek) => ({
    dayOfWeek,
    dayLabel: WEEKDAY_SHORT_LABELS[dayOfWeek] ?? `Tag ${dayOfWeek}`,
    items: itemsByDay.get(dayOfWeek) ?? [],
  }));

  const employeeWarnings: LiveEmployeeWarningModel[] = [];
  for (const rowDto of schedule.rows) {
    const staffName = rowDto.displayName.trim();
    for (const err of rowDto.validationErrors) {
      const message = err.message.trim();
      if (message === '') {
        continue;
      }
      employeeWarnings.push({
        staffName,
        message,
        plainSummary: staffName !== '' ? `${staffName}: ${message}` : message,
      });
    }
  }

  return {
    totalCount: coverageCount + employeeWarnings.length,
    dayGroups,
    employeeWarnings,
  };
}
