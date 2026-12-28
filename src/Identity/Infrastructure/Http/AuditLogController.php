<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Http;

use App\Contracts\Security\Permission;
use App\Identity\Application\Port\SecurityAuditLogRepositoryInterface;
use App\Identity\Domain\SecurityAuditAction;
use App\Identity\Infrastructure\Persistence\Entity\SecurityAuditLogEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AuditLogController extends AbstractController
{
    public function __construct(
        private readonly SecurityAuditLogRepositoryInterface $auditLogRepository,
    ) {
    }

    private const int PAGE_SIZE = 200;

    #[Route('/admin/audit-log', name: 'app_admin_audit_log_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $this->denyAccessUnlessGranted(Permission::SystemViewAuditLog->value);

        $actionFilter = trim($request->query->getString('action'));
        $rawCategory = trim($request->query->getString('category'));
        $categoryFilter = in_array($rawCategory, ['ees', 'users_roles', 'export'], true) ? $rawCategory : '';
        $searchFilter = trim($request->query->getString('q'));
        $fromRaw = trim($request->query->getString('from'));
        $toRaw = trim($request->query->getString('to'));

        $fromDate = $this->parseDateBoundary($fromRaw, endOfDay: false);
        $toDate = $this->parseDateBoundary($toRaw, endOfDay: true);
        $fromFilter = $fromDate?->format('Y-m-d') ?? '';
        $toFilter = $toDate?->format('Y-m-d') ?? '';

        $actionFilters = null;
        if ($actionFilter === '' && $categoryFilter !== '') {
            $actionFilters = match ($categoryFilter) {
                'ees' => SecurityAuditAction::eesActionValues(),
                'users_roles' => SecurityAuditAction::userAndRoleActionValues(),
                'export' => SecurityAuditAction::exportActionValues(),
            };
        }

        $effectiveActionFilter = $actionFilter !== '' ? $actionFilter : null;
        $effectiveSearch = $searchFilter !== '' ? $searchFilter : null;

        $totalMatching = $this->auditLogRepository->countFiltered(
            actionFilter: $effectiveActionFilter,
            actionFilters: $actionFilters,
            search: $effectiveSearch,
            from: $fromDate,
            to: $toDate,
        );

        $totalPages = max(1, (int) ceil($totalMatching / self::PAGE_SIZE));
        $requestedPage = max(1, $request->query->getInt('page', 1));
        $page = min($requestedPage, $totalPages);
        $offset = ($page - 1) * self::PAGE_SIZE;

        $entries = $this->auditLogRepository->findLatest(
            limit: self::PAGE_SIZE,
            actionFilter: $effectiveActionFilter,
            actionFilters: $actionFilters,
            search: $effectiveSearch,
            from: $fromDate,
            to: $toDate,
            offset: $offset,
        );

        $actionLabels = [];
        foreach (SecurityAuditAction::cases() as $action) {
            $actionLabels[$action->value] = $action->label();
        }

        $metadataSummaries = [];
        foreach ($entries as $entry) {
            $summary = $this->formatMetadataSummary($entry);
            if ($summary !== null) {
                $metadataSummaries[$entry->getId()] = $summary;
            }
        }

        return $this->render('identity/audit_log.html.twig', [
            'entries' => $entries,
            'actionFilter' => $actionFilter,
            'categoryFilter' => $categoryFilter,
            'searchFilter' => $searchFilter,
            'fromFilter' => $fromFilter,
            'toFilter' => $toFilter,
            'totalMatching' => $totalMatching,
            'page' => $page,
            'totalPages' => $totalPages,
            'pageSize' => self::PAGE_SIZE,
            'actions' => SecurityAuditAction::cases(),
            'actionLabels' => $actionLabels,
            'metadataSummaries' => $metadataSummaries,
        ]);
    }

    private function parseDateBoundary(string $raw, bool $endOfDay): ?\DateTimeImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }

        $suffix = $endOfDay ? ' 23:59:59' : ' 00:00:00';
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $raw.$suffix, new \DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format('Y-m-d') !== $raw) {
            return null;
        }

        return $parsed;
    }

    /**
     * Formats known EES audit metadata into concise, privacy-safe German key/value lines.
     *
     * @return list<string>|null
     */
    private function formatMetadataSummary(SecurityAuditLogEntity $entry): ?array
    {
        $meta = $entry->getMetadata();
        if ($meta === []) {
            return null;
        }

        return match ($entry->getAction()) {
            SecurityAuditAction::TimesheetSigned->value,
            SecurityAuditAction::TimesheetResignedAfterChange->value => $this->formatTimesheetSignedMetadata($meta),
            SecurityAuditAction::TimesheetModifiedAfterSignature->value => $this->formatTimesheetModifiedMetadata($meta),
            SecurityAuditAction::CarrierEesVisibilityUpdated->value => $this->formatCarrierEesVisibilityMetadata($meta),
            SecurityAuditAction::FacilityEesVisibilityUpdated->value => $this->formatFacilityEesVisibilityMetadata($meta),
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return list<string>
     */
    private function formatTimesheetSignedMetadata(array $meta): array
    {
        $parts = [];
        $monthLabel = $this->formatYearMonth($meta);
        if ($monthLabel !== null) {
            $parts[] = 'Monat: '.$monthLabel;
        }

        if (is_int($meta['revision'] ?? null)) {
            $parts[] = 'Revision: '.$meta['revision'];
        }

        if (is_string($meta['signature_mode'] ?? null)) {
            $modeLabel = match ($meta['signature_mode']) {
                'drawn_canvas' => 'Gezeichnete Unterschrift',
                'typed_name' => 'Namenszug',
                default => $meta['signature_mode'],
            };
            $parts[] = 'Verfahren: '.$modeLabel;
        }

        if (is_string($meta['snapshot_hash_sha256'] ?? null) && $meta['snapshot_hash_sha256'] !== '') {
            $version = is_string($meta['snapshot_version'] ?? null) && $meta['snapshot_version'] !== ''
                ? $meta['snapshot_version']
                : 'v1';
            $parts[] = sprintf('Hash: %s... (%s)', substr($meta['snapshot_hash_sha256'], 0, 16), $version);
        }

        if (($meta['was_resign_after_change'] ?? false) === true) {
            $parts[] = 'Erneut nach Aenderung unterschrieben';
        }

        return $parts;
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return list<string>
     */
    private function formatTimesheetModifiedMetadata(array $meta): array
    {
        $parts = [];
        $monthLabel = $this->formatYearMonth($meta);
        if ($monthLabel !== null) {
            $parts[] = 'Monat: '.$monthLabel;
        }

        if (is_string($meta['source'] ?? null) && $meta['source'] !== '') {
            $sourceLabel = match ($meta['source']) {
                'time_tracking.retroactive_edit' => 'Nachtraegliche Zeitkorrektur',
                'time_tracking.correction_approved' => 'Genehmigte Zeitkorrektur',
                'reporting.timesheet_remarks' => 'Bemerkungen (Leitung)',
                'reporting.employee_remarks' => 'Eigene Bemerkungen',
                'overtime_credit.grant' => 'Mehrzeit-Gutschrift',
                'overtime_credit.revoke' => 'Mehrzeit-Gutschrift storniert',
                'shift_planning.day_update' => 'Dienstplan-Aenderung',
                default => $meta['source'],
            };
            $parts[] = 'Quelle: '.$sourceLabel;
        }

        if (is_int($meta['revision'] ?? null)) {
            $parts[] = 'Betroffene Revision: '.$meta['revision'];
        }

        if (is_string($meta['previous_snapshot_hash'] ?? null) && $meta['previous_snapshot_hash'] !== '') {
            $parts[] = sprintf('Vorheriger Hash: %s...', substr($meta['previous_snapshot_hash'], 0, 16));
        }

        return $parts;
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return list<string>
     */
    private function formatCarrierEesVisibilityMetadata(array $meta): array
    {
        $parts = [];
        if (is_array($meta['updated'] ?? null)) {
            $parts[] = 'Neu: '.$this->formatCarrierVisibilityFlags($meta['updated']);
        }
        if (is_array($meta['previous'] ?? null)) {
            $parts[] = 'Vorher: '.$this->formatCarrierVisibilityFlags($meta['previous']);
        }

        return $parts;
    }

    /**
     * @param array<mixed, mixed> $flags
     */
    private function formatCarrierVisibilityFlags(array $flags): string
    {
        $carrier = ($flags['ees_visible_to_carrier'] ?? false) === true ? 'ja' : 'nein';
        $regional = ($flags['ees_visible_to_regional_lead'] ?? false) === true ? 'ja' : 'nein';
        $facility = ($flags['ees_visible_to_facility_lead'] ?? false) === true ? 'ja' : 'nein';

        return sprintf('Traeger: %s, Regionalleitung: %s, Einrichtungsleitung: %s', $carrier, $regional, $facility);
    }

    /**
     * @param array<string, mixed> $meta
     *
     * @return list<string>
     */
    private function formatFacilityEesVisibilityMetadata(array $meta): array
    {
        $previous = ($meta['previous_ees_visible_to_facility_lead'] ?? false) === true ? 'ja' : 'nein';
        $updated = ($meta['updated_ees_visible_to_facility_lead'] ?? false) === true ? 'ja' : 'nein';

        return [
            sprintf('Einrichtungsleitung: vorher %s -> neu %s', $previous, $updated),
        ];
    }

    /**
     * @param array<string, mixed> $meta
     */
    private function formatYearMonth(array $meta): ?string
    {
        $year = $meta['year'] ?? null;
        $month = $meta['month'] ?? null;
        if (!is_int($year) || !is_int($month)) {
            return null;
        }

        return sprintf('%02d/%04d', $month, $year);
    }
}
