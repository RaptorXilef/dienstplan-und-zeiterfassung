<?php

declare(strict_types=1);

namespace App\ShiftPlanning\Domain;

use App\Contracts\Facility\FacilityAreaSummary;
use App\Contracts\Workspace\DayEntryRecord;
use App\Contracts\Workspace\DayEventRecord;
use App\Contracts\Workspace\DayEventTemplateRecord;
use App\Contracts\Workspace\EmployeeWeekRecord;
use App\Contracts\Workspace\ShiftBlockRecord;
use App\Contracts\Workspace\StaffMemberRecord;
use App\SharedKernel\Domain\IsoWeek;
use App\SharedKernel\Domain\ScheduleCodeCatalog;
use App\SharedKernel\Domain\SchedulePublishEmailScope;

/**
 * Pure domain builder for schedule publication emails ("Freigeben & Benachrichtigen").
 *
 * Security & DSGVO guarantees:
 * - Never receives or emits any colleague email address.
 * - For OwnOnly: strictly contains only the recipient's own schedule, notes, and events.
 * - For OwnArea / EntireFacility: colleague rows strictly display ONLY publicScheduleName() (shortName fallback
 *   to displayName), planned shift time windows, and non-sensitive operational transfer labels (Springen -> Area).
 * - ALL colleague absences (sick leave, child-sick, Kur, Beschaeftigungsverbot, vacation, AZV, RT, Frei, training, etc.)
 *   are masked uniformly to neutral "Abwesend" (or "-" when no entry exists).
 * - ALL colleague personal/private day notes, timesheet remarks, MPA/private event remarks, personnel numbers,
 *   and contract/overtime/vacation/AZV/RT balances are strictly excluded.
 */
final readonly class PublishedScheduleEmailContentBuilder
{
    public const string MASKED_COLLEAGUE_ABSENCE_LABEL = 'Abwesend';
    public const string EMPTY_COLLEAGUE_CELL_LABEL = '-';
    public const string UNASSIGNED_AREA_LABEL = 'Ohne Bereich';

    /** @var array<int, string> */
    private const array DAY_LABELS = [
        1 => 'Montag',
        2 => 'Dienstag',
        3 => 'Mittwoch',
        4 => 'Donnerstag',
        5 => 'Freitag',
        6 => 'Samstag',
        7 => 'Sonntag',
    ];

    /** @var array<int, string> */
    private const array SHORT_DAY_LABELS = [
        1 => 'Mo',
        2 => 'Di',
        3 => 'Mi',
        4 => 'Do',
        5 => 'Fr',
        6 => 'Sa',
        7 => 'So',
    ];

    /** @var list<string> */
    private const array EXTRA_ABSENCE_NOTE_KEYWORDS = [
        'kind krank',
        'beschaeftigungsverbot',
        'mutterschutz',
        'elternzeit',
        'sonderurlaub',
        'kur',
        'reha',
        'krank',
    ];

    private AbsenceCodeCatalog $absenceCatalog;

    public function __construct(
        ?AbsenceCodeCatalog $absenceCatalog = null,
        ?ScheduleCodeCatalog $customCatalog = null,
    ) {
        $this->absenceCatalog = $customCatalog !== null
            ? new AbsenceCodeCatalog($customCatalog)
            : ($absenceCatalog ?? new AbsenceCodeCatalog());
    }

    /**
     * @param list<StaffMemberRecord>           $allStaffMembers
     * @param list<FacilityAreaSummary>         $areas
     * @param array<string, EmployeeWeekRecord> $rowsByStaffId
     * @param array<int, string>                $facilityDayNotices
     */
    public function build(
        SchedulePublishEmailScope $scope,
        string $facilityName,
        IsoWeek $isoWeek,
        StaffMemberRecord $recipient,
        array $allStaffMembers,
        array $areas,
        array $rowsByStaffId,
        array $facilityDayNotices,
        ?string $publishNote,
        string $publisherName,
        ?string $changeSummary = null,
        ?ScheduleCodeCatalog $customCatalog = null,
    ): PublishedScheduleEmailContent {
        if ($customCatalog !== null) {
            return (new self(customCatalog: $customCatalog))->build(
                scope: $scope,
                facilityName: $facilityName,
                isoWeek: $isoWeek,
                recipient: $recipient,
                allStaffMembers: $allStaffMembers,
                areas: $areas,
                rowsByStaffId: $rowsByStaffId,
                facilityDayNotices: $facilityDayNotices,
                publishNote: $publishNote,
                publisherName: $publisherName,
                changeSummary: $changeSummary,
            );
        }
        $appliedScope = $scope;
        if ($scope === SchedulePublishEmailScope::OwnArea && $recipient->areaId === null) {
            $appliedScope = SchedulePublishEmailScope::OwnOnly;
        }

        $sortedAreas = $areas;
        usort(
            $sortedAreas,
            static fn (FacilityAreaSummary $left, FacilityAreaSummary $right): int => [$left->sortOrder, $left->name] <=> [$right->sortOrder, $right->name],
        );

        /** @var array<string, string> $areaNamesById */
        $areaNamesById = [];
        foreach ($sortedAreas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        $ownRow = $rowsByStaffId[$recipient->id->toString()] ?? null;
        $overviewGroups = $this->buildOverviewGroups(
            appliedScope: $appliedScope,
            recipient: $recipient,
            allStaffMembers: $allStaffMembers,
            sortedAreas: $sortedAreas,
            areaNamesById: $areaNamesById,
        );

        $overviewDays = $this->resolveOverviewDays($overviewGroups, $rowsByStaffId, $facilityDayNotices);

        $textBody = $this->renderText(
            appliedScope: $appliedScope,
            recipient: $recipient,
            facilityName: $facilityName,
            isoWeek: $isoWeek,
            ownRow: $ownRow,
            facilityDayNotices: $facilityDayNotices,
            publishNote: $publishNote,
            publisherName: $publisherName,
            overviewGroups: $overviewGroups,
            overviewDays: $overviewDays,
            rowsByStaffId: $rowsByStaffId,
            areaNamesById: $areaNamesById,
            changeSummary: $changeSummary,
        );

        $htmlBody = $this->renderHtml(
            appliedScope: $appliedScope,
            recipient: $recipient,
            facilityName: $facilityName,
            isoWeek: $isoWeek,
            ownRow: $ownRow,
            facilityDayNotices: $facilityDayNotices,
            publishNote: $publishNote,
            publisherName: $publisherName,
            overviewGroups: $overviewGroups,
            overviewDays: $overviewDays,
            rowsByStaffId: $rowsByStaffId,
            areaNamesById: $areaNamesById,
            changeSummary: $changeSummary,
        );

        return new PublishedScheduleEmailContent(
            textBody: $textBody,
            htmlBody: $htmlBody,
            appliedScope: $appliedScope,
        );
    }

    /**
     * Builds ONE bundled multi-week publication email (plain text + HTML) for a single recipient,
     * combining all released ISO weeks chronologically while preserving strict 13C DSGVO colleague masking
     * and zero colleague email exposure.
     *
     * When $weekSections contains exactly 1 week, delegates cleanly to build() so single-week output
     * remains identical to single-week release.
     *
     * @param list<PublishedWeekEmailSection> $weekSections
     * @param list<StaffMemberRecord>         $allStaffMembers
     * @param list<FacilityAreaSummary>       $areas
     */
    public function buildBundled(
        SchedulePublishEmailScope $scope,
        string $facilityName,
        array $weekSections,
        StaffMemberRecord $recipient,
        array $allStaffMembers,
        array $areas,
        ?string $publishNote,
        string $publisherName,
        ?ScheduleCodeCatalog $customCatalog = null,
    ): PublishedScheduleEmailContent {
        if ($customCatalog !== null) {
            return (new self(customCatalog: $customCatalog))->buildBundled(
                scope: $scope,
                facilityName: $facilityName,
                weekSections: $weekSections,
                recipient: $recipient,
                allStaffMembers: $allStaffMembers,
                areas: $areas,
                publishNote: $publishNote,
                publisherName: $publisherName,
            );
        }
        if ($weekSections === []) {
            throw new \InvalidArgumentException('At least one week section is required to build a bundled schedule email.');
        }

        $sortedSections = $weekSections;
        usort(
            $sortedSections,
            static fn (PublishedWeekEmailSection $left, PublishedWeekEmailSection $right): int => [$left->isoWeek->year, $left->isoWeek->week]
                <=> [$right->isoWeek->year, $right->isoWeek->week],
        );

        if (count($sortedSections) === 1) {
            $only = $sortedSections[0];

            return $this->build(
                scope: $scope,
                facilityName: $facilityName,
                isoWeek: $only->isoWeek,
                recipient: $recipient,
                allStaffMembers: $allStaffMembers,
                areas: $areas,
                rowsByStaffId: $only->rowsByStaffId,
                facilityDayNotices: $only->facilityDayNotices,
                publishNote: $publishNote,
                publisherName: $publisherName,
                changeSummary: $only->changeSummary,
            );
        }

        $appliedScope = $scope;
        if ($scope === SchedulePublishEmailScope::OwnArea && $recipient->areaId === null) {
            $appliedScope = SchedulePublishEmailScope::OwnOnly;
        }

        $sortedAreas = $areas;
        usort(
            $sortedAreas,
            static fn (FacilityAreaSummary $left, FacilityAreaSummary $right): int => [$left->sortOrder, $left->name] <=> [$right->sortOrder, $right->name],
        );

        /** @var array<string, string> $areaNamesById */
        $areaNamesById = [];
        foreach ($sortedAreas as $area) {
            $areaNamesById[$area->id->toString()] = $area->name;
        }

        $overviewGroups = $this->buildOverviewGroups(
            appliedScope: $appliedScope,
            recipient: $recipient,
            allStaffMembers: $allStaffMembers,
            sortedAreas: $sortedAreas,
            areaNamesById: $areaNamesById,
        );

        $textBody = $this->renderBundledText(
            appliedScope: $appliedScope,
            recipient: $recipient,
            facilityName: $facilityName,
            weekSections: $sortedSections,
            publishNote: $publishNote,
            publisherName: $publisherName,
            overviewGroups: $overviewGroups,
            areaNamesById: $areaNamesById,
        );

        $htmlBody = $this->renderBundledHtml(
            appliedScope: $appliedScope,
            recipient: $recipient,
            facilityName: $facilityName,
            weekSections: $sortedSections,
            publishNote: $publishNote,
            publisherName: $publisherName,
            overviewGroups: $overviewGroups,
            areaNamesById: $areaNamesById,
        );

        return new PublishedScheduleEmailContent(
            textBody: $textBody,
            htmlBody: $htmlBody,
            appliedScope: $appliedScope,
        );
    }

    /**
     * @param list<StaffMemberRecord>   $allStaffMembers
     * @param list<FacilityAreaSummary> $sortedAreas
     * @param array<string, string>     $areaNamesById
     *
     * @return list<array{areaName: string, members: list<StaffMemberRecord>}>
     */
    private function buildOverviewGroups(
        SchedulePublishEmailScope $appliedScope,
        StaffMemberRecord $recipient,
        array $allStaffMembers,
        array $sortedAreas,
        array $areaNamesById,
    ): array {
        if ($appliedScope === SchedulePublishEmailScope::OwnOnly) {
            return [];
        }

        $activeStaff = array_values(array_filter(
            $allStaffMembers,
            static fn (StaffMemberRecord $member): bool => $member->isActive,
        ));

        usort(
            $activeStaff,
            static fn (StaffMemberRecord $left, StaffMemberRecord $right): int => [
                $left->sortOrder,
                mb_strtolower($left->publicScheduleName(), 'UTF-8'),
                $left->id->toString(),
            ] <=> [
                $right->sortOrder,
                mb_strtolower($right->publicScheduleName(), 'UTF-8'),
                $right->id->toString(),
            ],
        );

        if ($appliedScope === SchedulePublishEmailScope::OwnArea) {
            $recipientAreaId = $recipient->areaId;
            if ($recipientAreaId === null) {
                return [];
            }

            $areaMembers = array_values(array_filter(
                $activeStaff,
                static fn (StaffMemberRecord $member): bool => $member->areaId !== null && $member->areaId->equals($recipientAreaId),
            ));

            if ($areaMembers === []) {
                return [];
            }

            return [[
                'areaName' => $areaNamesById[$recipientAreaId->toString()] ?? 'Eigener Bereich',
                'members' => $areaMembers,
            ]];
        }

        // EntireFacility: group by area in sort order, then "Ohne Bereich" if applicable
        /** @var list<array{areaName: string, members: list<StaffMemberRecord>}> $groups */
        $groups = [];
        /** @var array<string, list<StaffMemberRecord>> $membersByAreaId */
        $membersByAreaId = [];
        /** @var list<StaffMemberRecord> $unassignedMembers */
        $unassignedMembers = [];

        foreach ($activeStaff as $member) {
            $memberAreaKey = $member->areaId?->toString();
            if ($memberAreaKey !== null && isset($areaNamesById[$memberAreaKey])) {
                $membersByAreaId[$memberAreaKey][] = $member;
            } else {
                $unassignedMembers[] = $member;
            }
        }

        foreach ($sortedAreas as $area) {
            $areaKey = $area->id->toString();
            if (isset($membersByAreaId[$areaKey]) && $membersByAreaId[$areaKey] !== []) {
                $groups[] = [
                    'areaName' => $area->name,
                    'members' => $membersByAreaId[$areaKey],
                ];
            }
        }

        if ($unassignedMembers !== []) {
            $groups[] = [
                'areaName' => self::UNASSIGNED_AREA_LABEL,
                'members' => $unassignedMembers,
            ];
        }

        return $groups;
    }

    /**
     * @param list<array{areaName: string, members: list<StaffMemberRecord>}> $overviewGroups
     * @param array<string, EmployeeWeekRecord>                               $rowsByStaffId
     * @param array<int, string>                                              $facilityDayNotices
     *
     * @return list<int>
     */
    private function resolveOverviewDays(
        array $overviewGroups,
        array $rowsByStaffId,
        array $facilityDayNotices,
    ): array {
        $hasWeekend = trim($facilityDayNotices[6] ?? '') !== '' || trim($facilityDayNotices[7] ?? '') !== '';

        if (!$hasWeekend) {
            foreach ($overviewGroups as $group) {
                foreach ($group['members'] as $member) {
                    $row = $rowsByStaffId[$member->id->toString()] ?? null;
                    if ($row === null) {
                        continue;
                    }
                    if ($this->hasVisibleDayContent($row->days[6] ?? null) || $this->hasVisibleDayContent($row->days[7] ?? null)) {
                        $hasWeekend = true;
                        break 2;
                    }
                }
            }
        }

        return $hasWeekend ? [1, 2, 3, 4, 5, 6, 7] : [1, 2, 3, 4, 5];
    }

    /**
     * @param array<int, string>                                              $facilityDayNotices
     * @param list<array{areaName: string, members: list<StaffMemberRecord>}> $overviewGroups
     * @param list<int>                                                       $overviewDays
     * @param array<string, EmployeeWeekRecord>                               $rowsByStaffId
     * @param array<string, string>                                           $areaNamesById
     */
    private function renderText(
        SchedulePublishEmailScope $appliedScope,
        StaffMemberRecord $recipient,
        string $facilityName,
        IsoWeek $isoWeek,
        ?EmployeeWeekRecord $ownRow,
        array $facilityDayNotices,
        ?string $publishNote,
        string $publisherName,
        array $overviewGroups,
        array $overviewDays,
        array $rowsByStaffId,
        array $areaNamesById,
        ?string $changeSummary = null,
    ): string {
        $introLine = $changeSummary !== null
            ? sprintf('Ihr Dienstplan fuer KW %d/%d (%s) wurde von %s angepasst und freigegeben.', $isoWeek->week, $isoWeek->year, $facilityName, $publisherName)
            : sprintf('der Dienstplan fuer KW %d/%d (%s) wurde von %s freigegeben.', $isoWeek->week, $isoWeek->year, $facilityName, $publisherName);

        $lines = [
            sprintf('Hallo %s,', $recipient->displayName),
            '',
            $introLine,
        ];

        if ($changeSummary !== null) {
            $lines[] = '';
            $lines[] = 'Geaenderte Tage:';
            $lines[] = $changeSummary;
        }

        if ($publishNote !== null) {
            $lines[] = '';
            $lines[] = 'Nachricht der Planung:';
            $lines[] = $publishNote;
        }

        $lines[] = '';
        $lines[] = 'Ihre persoenlichen Dienstzeiten:';
        $lines[] = '----------------------------------------';

        for ($day = 1; $day <= 7; ++$day) {
            $dayEntry = $ownRow?->days[$day] ?? null;
            $notice = $facilityDayNotices[$day] ?? null;
            if ($day >= 6 && !$this->hasVisibleDayContent($dayEntry) && ($notice === null || trim($notice) === '')) {
                continue;
            }
            $dateLabel = $isoWeek->weekday($day)->format('d.m.Y');
            $shiftSummary = $this->formatOwnDaySummary($dayEntry);

            $line = sprintf('%s (%s): %s', self::DAY_LABELS[$day], $dateLabel, $shiftSummary);
            if ($notice !== null && trim($notice) !== '') {
                $line .= sprintf(' [Einrichtung: %s]', trim($notice));
            }
            $lines[] = $line;
        }

        $lines[] = '----------------------------------------';

        if ($appliedScope !== SchedulePublishEmailScope::OwnOnly && $overviewGroups !== []) {
            $lines[] = '';
            if ($appliedScope === SchedulePublishEmailScope::OwnArea) {
                $lines[] = sprintf('Wochenuebersicht Bereich "%s" (Kolleginnen nur mit Kurznamen):', $overviewGroups[0]['areaName']);
            } else {
                $lines[] = 'Wochenuebersicht gesamte Einrichtung (nach Bereichen, Kolleginnen nur mit Kurznamen):';
            }
            $lines[] = '========================================';

            foreach ($overviewGroups as $group) {
                if ($appliedScope === SchedulePublishEmailScope::EntireFacility) {
                    $lines[] = sprintf('[%s]', $group['areaName']);
                }

                foreach ($group['members'] as $member) {
                    $memberRow = $rowsByStaffId[$member->id->toString()] ?? null;
                    $memberLabel = $member->publicScheduleName();
                    if ($member->id->equals($recipient->id)) {
                        $memberLabel .= ' (Sie)';
                    }

                    $dayCells = [];
                    foreach ($overviewDays as $day) {
                        $dayShort = self::SHORT_DAY_LABELS[$day];
                        $dateShort = $isoWeek->weekday($day)->format('d.m.');
                        $cell = $this->formatColleagueDayCell($memberRow?->days[$day] ?? null, $areaNamesById);
                        $dayCells[] = sprintf('%s %s: %s', $dayShort, $dateShort, $cell);
                    }

                    $lines[] = sprintf('%s: %s', $memberLabel, implode(' | ', $dayCells));
                }

                if ($appliedScope === SchedulePublishEmailScope::EntireFacility) {
                    $lines[] = '';
                }
            }

            $lines[] = '========================================';
            $lines[] = 'Datenschutz-Hinweis: Kolleginnen und Kollegen werden ausschliesslich mit Kurznamen angezeigt; alle Abwesenheiten erscheinen neutral als "Abwesend" ohne Gruende, private Notizen oder Salden.';
            $lines[] = 'Diese E-Mail wurde als persoenliche 1-zu-1-Einzel-E-Mail nur an Sie versendet.';
        } else {
            $lines[] = 'Diese E-Mail enthaelt ausschliesslich Ihre eigenen Dienstzeiten und Termine.';
            $lines[] = 'Sie wurde als persoenliche 1-zu-1-Einzel-E-Mail nur an Sie versendet.';
        }

        $lines[] = 'Sie koennen den E-Mail-Versand fuer fertige Dienstplaene jederzeit unter Mein Konto > Sicherheit wieder deaktivieren.';

        return implode("\n", $lines);
    }

    /**
     * @param array<int, string>                                              $facilityDayNotices
     * @param list<array{areaName: string, members: list<StaffMemberRecord>}> $overviewGroups
     * @param list<int>                                                       $overviewDays
     * @param array<string, EmployeeWeekRecord>                               $rowsByStaffId
     * @param array<string, string>                                           $areaNamesById
     */
    private function renderHtml(
        SchedulePublishEmailScope $appliedScope,
        StaffMemberRecord $recipient,
        string $facilityName,
        IsoWeek $isoWeek,
        ?EmployeeWeekRecord $ownRow,
        array $facilityDayNotices,
        ?string $publishNote,
        string $publisherName,
        array $overviewGroups,
        array $overviewDays,
        array $rowsByStaffId,
        array $areaNamesById,
        ?string $changeSummary = null,
    ): string {
        $escapedEmployee = $this->escapeHtml($recipient->displayName);
        $escapedFacility = $this->escapeHtml($facilityName);
        $escapedPublisher = $this->escapeHtml($publisherName);

        $introHtml = $changeSummary !== null
            ? sprintf('Ihr Dienstplan fuer KW %d/%d wurde von %s angepasst und freigegeben.', $isoWeek->week, $isoWeek->year, $escapedPublisher)
            : sprintf('der Dienstplan fuer KW %d/%d wurde von %s freigegeben.', $isoWeek->week, $isoWeek->year, $escapedPublisher);

        $html = sprintf(
            '<h2>Dienstplan KW %d/%d - %s</h2><p>Hallo %s,</p><p>%s</p>',
            $isoWeek->week,
            $isoWeek->year,
            $escapedFacility,
            $escapedEmployee,
            $introHtml,
        );

        if ($changeSummary !== null) {
            $html .= sprintf('<p><strong>Geaenderte Tage:</strong> %s</p>', $this->escapeHtml($changeSummary));
        }

        if ($publishNote !== null) {
            $html .= sprintf('<p><strong>Nachricht der Planung:</strong> %s</p>', nl2br($this->escapeHtml($publishNote), false));
        }

        $html .= '<h3>Ihre persoenlichen Dienstzeiten</h3>';
        $html .= '<table><thead><tr><th>Tag</th><th>Datum</th><th>Ihre Dienstzeiten / Hinweise</th></tr></thead><tbody>';

        for ($day = 1; $day <= 7; ++$day) {
            $dayEntry = $ownRow?->days[$day] ?? null;
            $notice = $facilityDayNotices[$day] ?? null;
            if ($day >= 6 && !$this->hasVisibleDayContent($dayEntry) && ($notice === null || trim($notice) === '')) {
                continue;
            }
            $dateLabel = $isoWeek->weekday($day)->format('d.m.Y');
            $shiftSummary = $this->formatOwnDaySummary($dayEntry);

            $cellContent = $this->escapeHtml($shiftSummary);
            if ($notice !== null && trim($notice) !== '') {
                $cellContent .= sprintf('<br><em>Einrichtung: %s</em>', $this->escapeHtml(trim($notice)));
            }

            $html .= sprintf(
                '<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
                $this->escapeHtml(self::DAY_LABELS[$day]),
                $this->escapeHtml($dateLabel),
                $cellContent,
            );
        }

        $html .= '</tbody></table>';

        if ($appliedScope !== SchedulePublishEmailScope::OwnOnly && $overviewGroups !== []) {
            if ($appliedScope === SchedulePublishEmailScope::OwnArea) {
                $html .= sprintf(
                    '<h3>Wochenuebersicht Bereich: %s</h3>',
                    $this->escapeHtml($overviewGroups[0]['areaName']),
                );
            } else {
                $html .= '<h3>Wochenuebersicht gesamte Einrichtung</h3>';
            }

            foreach ($overviewGroups as $group) {
                if ($appliedScope === SchedulePublishEmailScope::EntireFacility) {
                    $html .= sprintf('<h4>%s</h4>', $this->escapeHtml($group['areaName']));
                }

                $html .= '<table><thead><tr><th>Mitarbeitende</th>';
                foreach ($overviewDays as $day) {
                    $headerLabel = sprintf('%s %s', self::SHORT_DAY_LABELS[$day], $isoWeek->weekday($day)->format('d.m.'));
                    $html .= sprintf('<th>%s</th>', $this->escapeHtml($headerLabel));
                }
                $html .= '</tr></thead><tbody>';

                foreach ($group['members'] as $member) {
                    $memberRow = $rowsByStaffId[$member->id->toString()] ?? null;
                    $isRecipient = $member->id->equals($recipient->id);
                    $escapedLabel = $this->escapeHtml($member->publicScheduleName());
                    $nameCell = $isRecipient
                        ? sprintf('<strong>%s (Sie)</strong>', $escapedLabel)
                        : $escapedLabel;

                    $html .= sprintf('<tr><td>%s</td>', $nameCell);
                    foreach ($overviewDays as $day) {
                        $cellText = $this->formatColleagueDayCell($memberRow?->days[$day] ?? null, $areaNamesById);
                        $html .= sprintf('<td>%s</td>', $this->escapeHtml($cellText));
                    }
                    $html .= '</tr>';
                }

                $html .= '</tbody></table>';
            }

            $html .= '<p>Datenschutz-Hinweis: Kolleginnen und Kollegen werden ausschliesslich mit Kurznamen angezeigt; alle Abwesenheiten erscheinen neutral als "Abwesend" ohne Gruende, private Notizen oder Salden. Diese E-Mail wurde als persoenliche 1-zu-1-Einzel-E-Mail nur an Sie versendet. Ihre E-Mail-Einstellungen koennen Sie jederzeit unter Mein Konto &gt; Sicherheit anpassen.</p>';
        } else {
            $html .= '<p>Diese E-Mail enthaelt ausschliesslich Ihre eigenen Dienstzeiten und Termine und wurde als persoenliche 1-zu-1-Einzel-E-Mail nur an Sie versendet. Ihre E-Mail-Einstellungen koennen Sie jederzeit unter Mein Konto &gt; Sicherheit anpassen.</p>';
        }

        return $html;
    }

    /**
     * @param list<PublishedWeekEmailSection>                                 $weekSections
     * @param list<array{areaName: string, members: list<StaffMemberRecord>}> $overviewGroups
     * @param array<string, string>                                           $areaNamesById
     */
    private function renderBundledText(
        SchedulePublishEmailScope $appliedScope,
        StaffMemberRecord $recipient,
        string $facilityName,
        array $weekSections,
        ?string $publishNote,
        string $publisherName,
        array $overviewGroups,
        array $areaNamesById,
    ): string {
        $weekLabels = array_map(
            static fn (PublishedWeekEmailSection $section): string => sprintf('KW %02d/%d', $section->isoWeek->week, $section->isoWeek->year),
            $weekSections,
        );

        $lines = [
            sprintf('Hallo %s,', $recipient->displayName),
            '',
            sprintf(
                'fuer %s wurden mehrere Dienstplaene von %s freigegeben: %s.',
                $facilityName,
                $publisherName,
                implode(', ', $weekLabels),
            ),
        ];

        if ($publishNote !== null) {
            $lines[] = '';
            $lines[] = 'Nachricht der Planung:';
            $lines[] = $publishNote;
        }

        foreach ($weekSections as $section) {
            $isoWeek = $section->isoWeek;
            $ownRow = $section->rowsByStaffId[$recipient->id->toString()] ?? null;
            $overviewDays = $this->resolveOverviewDays($overviewGroups, $section->rowsByStaffId, $section->facilityDayNotices);
            $rangeEndDay = in_array(6, $overviewDays, true) || in_array(7, $overviewDays, true) ? 7 : 5;
            $dateRange = sprintf(
                '%s - %s',
                $isoWeek->monday()->format('d.m.'),
                $isoWeek->weekday($rangeEndDay)->format('d.m.Y'),
            );

            $lines[] = '';
            $heading = sprintf('=== KW %02d/%d (%s) ===', $isoWeek->week, $isoWeek->year, $dateRange);
            if ($section->wasRepublish) {
                $heading .= ' [aktualisiert]';
            }
            $lines[] = $heading;

            if ($section->changeSummary !== null) {
                $lines[] = 'Geaenderte Tage: '.$section->changeSummary;
            }

            $lines[] = 'Ihre persoenlichen Dienstzeiten:';
            $lines[] = '----------------------------------------';

            for ($day = 1; $day <= 7; ++$day) {
                $dayEntry = $ownRow?->days[$day] ?? null;
                $notice = $section->facilityDayNotices[$day] ?? null;
                if ($day >= 6 && !$this->hasVisibleDayContent($dayEntry) && ($notice === null || trim($notice) === '')) {
                    continue;
                }
                $dateLabel = $isoWeek->weekday($day)->format('d.m.Y');
                $shiftSummary = $this->formatOwnDaySummary($dayEntry);

                $line = sprintf('%s (%s): %s', self::DAY_LABELS[$day], $dateLabel, $shiftSummary);
                if ($notice !== null && trim($notice) !== '') {
                    $line .= sprintf(' [Einrichtung: %s]', trim($notice));
                }
                $lines[] = $line;
            }

            $lines[] = '----------------------------------------';

            if ($appliedScope !== SchedulePublishEmailScope::OwnOnly && $overviewGroups !== []) {
                if ($appliedScope === SchedulePublishEmailScope::OwnArea) {
                    $lines[] = sprintf('Wochenuebersicht Bereich "%s" (Kolleginnen nur mit Kurznamen):', $overviewGroups[0]['areaName']);
                } else {
                    $lines[] = 'Wochenuebersicht gesamte Einrichtung (nach Bereichen, Kolleginnen nur mit Kurznamen):';
                }

                foreach ($overviewGroups as $group) {
                    if ($appliedScope === SchedulePublishEmailScope::EntireFacility) {
                        $lines[] = sprintf('[%s]', $group['areaName']);
                    }

                    foreach ($group['members'] as $member) {
                        $memberRow = $section->rowsByStaffId[$member->id->toString()] ?? null;
                        $memberLabel = $member->publicScheduleName();
                        if ($member->id->equals($recipient->id)) {
                            $memberLabel .= ' (Sie)';
                        }

                        $dayCells = [];
                        foreach ($overviewDays as $day) {
                            $dayShort = self::SHORT_DAY_LABELS[$day];
                            $dateShort = $isoWeek->weekday($day)->format('d.m.');
                            $cell = $this->formatColleagueDayCell($memberRow?->days[$day] ?? null, $areaNamesById);
                            $dayCells[] = sprintf('%s %s: %s', $dayShort, $dateShort, $cell);
                        }

                        $lines[] = sprintf('%s: %s', $memberLabel, implode(' | ', $dayCells));
                    }
                }
            }
        }

        $lines[] = '';
        if ($appliedScope !== SchedulePublishEmailScope::OwnOnly && $overviewGroups !== []) {
            $lines[] = 'Datenschutz-Hinweis: Kolleginnen und Kollegen werden ausschliesslich mit Kurznamen angezeigt; alle Abwesenheiten erscheinen neutral als "Abwesend" ohne Gruende, private Notizen oder Salden.';
            $lines[] = 'Diese E-Mail wurde als persoenliche 1-zu-1-Einzel-E-Mail nur an Sie versendet.';
        } else {
            $lines[] = 'Diese E-Mail enthaelt ausschliesslich Ihre eigenen Dienstzeiten und Termine.';
            $lines[] = 'Sie wurde als persoenliche 1-zu-1-Einzel-E-Mail nur an Sie versendet.';
        }

        $lines[] = 'Sie koennen den E-Mail-Versand fuer fertige Dienstplaene jederzeit unter Mein Konto > Sicherheit wieder deaktivieren.';

        return implode("\n", $lines);
    }

    /**
     * @param list<PublishedWeekEmailSection>                                 $weekSections
     * @param list<array{areaName: string, members: list<StaffMemberRecord>}> $overviewGroups
     * @param array<string, string>                                           $areaNamesById
     */
    private function renderBundledHtml(
        SchedulePublishEmailScope $appliedScope,
        StaffMemberRecord $recipient,
        string $facilityName,
        array $weekSections,
        ?string $publishNote,
        string $publisherName,
        array $overviewGroups,
        array $areaNamesById,
    ): string {
        $weekLabels = array_map(
            static fn (PublishedWeekEmailSection $section): string => sprintf('KW %02d/%d', $section->isoWeek->week, $section->isoWeek->year),
            $weekSections,
        );

        $escapedEmployee = $this->escapeHtml($recipient->displayName);
        $escapedFacility = $this->escapeHtml($facilityName);
        $escapedPublisher = $this->escapeHtml($publisherName);
        $escapedWeeks = $this->escapeHtml(implode(', ', $weekLabels));

        $html = sprintf(
            '<h2>Dienstplaene freigegeben (%s) - %s</h2><p>Hallo %s,</p><p>fuer %s wurden mehrere Dienstplaene von %s freigegeben: %s.</p>',
            $escapedWeeks,
            $escapedFacility,
            $escapedEmployee,
            $escapedFacility,
            $escapedPublisher,
            $escapedWeeks,
        );

        if ($publishNote !== null) {
            $html .= sprintf('<p><strong>Nachricht der Planung:</strong> %s</p>', nl2br($this->escapeHtml($publishNote), false));
        }

        foreach ($weekSections as $section) {
            $isoWeek = $section->isoWeek;
            $ownRow = $section->rowsByStaffId[$recipient->id->toString()] ?? null;
            $overviewDays = $this->resolveOverviewDays($overviewGroups, $section->rowsByStaffId, $section->facilityDayNotices);
            $rangeEndDay = in_array(6, $overviewDays, true) || in_array(7, $overviewDays, true) ? 7 : 5;
            $dateRange = sprintf(
                '%s - %s',
                $isoWeek->monday()->format('d.m.'),
                $isoWeek->weekday($rangeEndDay)->format('d.m.Y'),
            );

            $weekHeading = sprintf('KW %02d/%d (%s)', $isoWeek->week, $isoWeek->year, $dateRange);
            if ($section->wasRepublish) {
                $weekHeading .= ' - aktualisiert';
            }

            $html .= sprintf('<h3>%s</h3>', $this->escapeHtml($weekHeading));

            if ($section->changeSummary !== null) {
                $html .= sprintf('<p><strong>Geaenderte Tage:</strong> %s</p>', $this->escapeHtml($section->changeSummary));
            }

            $html .= '<h4>Ihre persoenlichen Dienstzeiten</h4>';
            $html .= '<table><thead><tr><th>Tag</th><th>Datum</th><th>Ihre Dienstzeiten / Hinweise</th></tr></thead><tbody>';

            for ($day = 1; $day <= 7; ++$day) {
                $dayEntry = $ownRow?->days[$day] ?? null;
                $notice = $section->facilityDayNotices[$day] ?? null;
                if ($day >= 6 && !$this->hasVisibleDayContent($dayEntry) && ($notice === null || trim($notice) === '')) {
                    continue;
                }
                $dateLabel = $isoWeek->weekday($day)->format('d.m.Y');
                $shiftSummary = $this->formatOwnDaySummary($dayEntry);

                $cellContent = $this->escapeHtml($shiftSummary);
                if ($notice !== null && trim($notice) !== '') {
                    $cellContent .= sprintf('<br><em>Einrichtung: %s</em>', $this->escapeHtml(trim($notice)));
                }

                $html .= sprintf(
                    '<tr><td>%s</td><td>%s</td><td>%s</td></tr>',
                    $this->escapeHtml(self::DAY_LABELS[$day]),
                    $this->escapeHtml($dateLabel),
                    $cellContent,
                );
            }

            $html .= '</tbody></table>';

            if ($appliedScope !== SchedulePublishEmailScope::OwnOnly && $overviewGroups !== []) {
                if ($appliedScope === SchedulePublishEmailScope::OwnArea) {
                    $html .= sprintf(
                        '<h4>Wochenuebersicht Bereich: %s</h4>',
                        $this->escapeHtml($overviewGroups[0]['areaName']),
                    );
                } else {
                    $html .= '<h4>Wochenuebersicht gesamte Einrichtung</h4>';
                }

                foreach ($overviewGroups as $group) {
                    if ($appliedScope === SchedulePublishEmailScope::EntireFacility) {
                        $html .= sprintf('<h5>%s</h5>', $this->escapeHtml($group['areaName']));
                    }

                    $html .= '<table><thead><tr><th>Mitarbeitende</th>';
                    foreach ($overviewDays as $day) {
                        $headerLabel = sprintf('%s %s', self::SHORT_DAY_LABELS[$day], $isoWeek->weekday($day)->format('d.m.'));
                        $html .= sprintf('<th>%s</th>', $this->escapeHtml($headerLabel));
                    }
                    $html .= '</tr></thead><tbody>';

                    foreach ($group['members'] as $member) {
                        $memberRow = $section->rowsByStaffId[$member->id->toString()] ?? null;
                        $isRecipient = $member->id->equals($recipient->id);
                        $escapedLabel = $this->escapeHtml($member->publicScheduleName());
                        $nameCell = $isRecipient
                            ? sprintf('<strong>%s (Sie)</strong>', $escapedLabel)
                            : $escapedLabel;

                        $html .= sprintf('<tr><td>%s</td>', $nameCell);
                        foreach ($overviewDays as $day) {
                            $cellText = $this->formatColleagueDayCell($memberRow?->days[$day] ?? null, $areaNamesById);
                            $html .= sprintf('<td>%s</td>', $this->escapeHtml($cellText));
                        }
                        $html .= '</tr>';
                    }

                    $html .= '</tbody></table>';
                }
            }
        }

        if ($appliedScope !== SchedulePublishEmailScope::OwnOnly && $overviewGroups !== []) {
            $html .= '<p>Datenschutz-Hinweis: Kolleginnen und Kollegen werden ausschliesslich mit Kurznamen angezeigt; alle Abwesenheiten erscheinen neutral als "Abwesend" ohne Gruende, private Notizen oder Salden. Diese E-Mail wurde als persoenliche 1-zu-1-Einzel-E-Mail nur an Sie versendet. Ihre E-Mail-Einstellungen koennen Sie jederzeit unter Mein Konto &gt; Sicherheit anpassen.</p>';
        } else {
            $html .= '<p>Diese E-Mail enthaelt ausschliesslich Ihre eigenen Dienstzeiten und Termine und wurde als persoenliche 1-zu-1-Einzel-E-Mail nur an Sie versendet. Ihre E-Mail-Einstellungen koennen Sie jederzeit unter Mein Konto &gt; Sicherheit anpassen.</p>';
        }

        return $html;
    }

    private function hasVisibleDayContent(?DayEntryRecord $entry): bool
    {
        if ($entry === null) {
            return false;
        }

        if ($entry->allPlannedBlocks() !== []) {
            return true;
        }

        if ($entry->dayNote !== null && trim($entry->dayNote) !== '') {
            return true;
        }

        return $entry->dayEvents !== [];
    }

    private function formatOwnDaySummary(?DayEntryRecord $entry): string
    {
        if ($entry === null) {
            return 'Frei';
        }

        $parts = [];

        $blocks = [];
        foreach ($entry->allPlannedBlocks() as $block) {
            $blocks[] = $this->formatBlock($block);
        }
        if ($blocks !== []) {
            $parts[] = implode(', ', $blocks);
        }

        if ($entry->dayNote !== null && trim($entry->dayNote) !== '') {
            $trimmedNote = trim($entry->dayNote);
            $parts[] = $this->absenceCatalog->isSensitiveHealthNote($trimmedNote)
                ? self::MASKED_COLLEAGUE_ABSENCE_LABEL
                : $trimmedNote;
        }

        $eventParts = [];
        foreach ($entry->dayEvents as $event) {
            $eventParts[] = $this->formatOwnNonPrivateEvent($event);
        }
        if ($eventParts !== []) {
            $parts[] = implode(', ', $eventParts);
        }

        if ($parts === []) {
            return 'Frei';
        }

        return implode(' | ', $parts);
    }

    /**
     * Strict DSGVO-masked colleague day cell formatter:
     * - Returns neutral "Abwesend" for ANY full/sensitive absence (sick leave, child-sick, Kur, Beschaeftigungsverbot,
     *   vacation, AZV, RT, Frei, training, etc.) without ever revealing the absence type or note text.
     * - Returns planned work shift windows + strictly operational area transfers (Springen -> TargetArea) ONLY.
     * - NEVER outputs raw dayNote, privateNote, event free-text note, timesheetRemarkOverride, or balances.
     *
     * @param array<string, string> $areaNamesById
     */
    private function formatColleagueDayCell(?DayEntryRecord $entry, array $areaNamesById): string
    {
        if ($entry === null) {
            return self::EMPTY_COLLEAGUE_CELL_LABEL;
        }

        $hasDayNote = $entry->dayNote !== null && trim($entry->dayNote) !== '';
        if ($hasDayNote && $this->isFullOrSensitiveAbsenceForColleague($entry->dayNote)) {
            return self::MASKED_COLLEAGUE_ABSENCE_LABEL;
        }

        $blocks = array_map(
            $this->formatBlock(...),
            $entry->allPlannedBlocks(),
        );

        $operationalEvents = [];
        foreach ($entry->dayEvents as $event) {
            $safeLabel = $this->formatSafeOperationalEventForColleague($event, $areaNamesById);
            if ($safeLabel !== null) {
                $operationalEvents[] = $safeLabel;
            }
        }

        $parts = [];
        if ($blocks !== []) {
            $parts[] = implode(', ', $blocks);
        }
        if ($operationalEvents !== []) {
            $parts[] = implode(', ', $operationalEvents);
        }

        if ($parts !== []) {
            return implode(' | ', $parts);
        }

        if ($hasDayNote) {
            return self::MASKED_COLLEAGUE_ABSENCE_LABEL;
        }

        return self::EMPTY_COLLEAGUE_CELL_LABEL;
    }

    private function isFullOrSensitiveAbsenceForColleague(string $dayNote): bool
    {
        if ($this->absenceCatalog->isSensitiveAbsenceNote($dayNote)) {
            return true;
        }

        $category = $this->absenceCatalog->classify($dayNote);
        if (in_array(
            $category,
            [
                AbsenceCategory::FullPaid,
                AbsenceCategory::NonWorkingDayTargetReduction,
                AbsenceCategory::UnpaidNoTargetReduction,
            ],
            true,
        )) {
            return true;
        }

        foreach ($this->absenceCatalog->splitTokens($dayNote) as $token) {
            $normalized = $this->absenceCatalog->normalize($token);
            foreach (self::EXTRA_ABSENCE_NOTE_KEYWORDS as $keyword) {
                if ($normalized === $keyword || preg_match('/(?:^|\b)'.preg_quote($keyword, '/').'(?:\b|$)/', $normalized) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Only operational cross-area assignment ("Springen") is shown for colleagues, strictly without free-text notes.
     *
     * @param array<string, string> $areaNamesById
     */
    private function formatSafeOperationalEventForColleague(DayEventRecord $event, array $areaNamesById): ?string
    {
        if ($event->code !== DayEventTemplateRecord::CODE_SPRINGEN) {
            return null;
        }

        $targetAreaName = $event->targetAreaId !== null
            ? ($areaNamesById[$event->targetAreaId->toString()] ?? null)
            : null;

        $label = $targetAreaName !== null
            ? sprintf('Springen -> %s', $targetAreaName)
            : 'Springen';

        $timeRange = $event->timeRangeFormatted();
        if ($timeRange !== null) {
            $label .= sprintf(' (%s)', $timeRange);
        }

        return $label;
    }

    private function formatBlock(ShiftBlockRecord $block): string
    {
        return sprintf(
            '%02d:%02d-%02d:%02d',
            $block->startHour,
            $block->startMinute,
            $block->endHour,
            $block->endMinute,
        );
    }

    private function formatOwnNonPrivateEvent(DayEventRecord $event): string
    {
        $publicEvent = $event->withoutPrivateNote();
        $label = $publicEvent->title;
        $timeRange = $publicEvent->timeRangeFormatted();
        if ($timeRange !== null) {
            $label .= sprintf(' (%s)', $timeRange);
        }
        if ($publicEvent->note !== null) {
            $label .= sprintf(': %s', $publicEvent->note);
        }

        return $label;
    }

    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
