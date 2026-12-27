<?php

declare(strict_types=1);

namespace App\Support\Infrastructure\Persistence;

use App\Contracts\Identity\AdminDirectoryLookupInterface;
use App\Contracts\Support\AssignedSupportTicketLookupInterface;
use App\Contracts\Support\AssignedSupportTicketSummary;
use App\Contracts\Support\SupportTicketUserCleanupInterface;
use App\SharedKernel\Domain\UserId;
use App\Support\Application\Port\SupportTagRepositoryInterface;
use App\Support\Application\Port\SupportTicketFilter;
use App\Support\Application\Port\SupportTicketRepositoryInterface;
use App\Support\Domain\SupportTicketMessageAuthorSide;
use App\Support\Domain\SupportTicketStatus;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketEntity;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketMessageEntity;
use App\Support\Infrastructure\Persistence\Entity\SupportTicketTagEntity;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineSupportTicketRepository implements SupportTicketRepositoryInterface, AssignedSupportTicketLookupInterface, SupportTicketUserCleanupInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private SupportTagRepositoryInterface $tagRepository,
        private AdminDirectoryLookupInterface $adminDirectoryLookup,
    ) {
    }

    public function save(SupportTicketEntity $ticket): void
    {
        $this->entityManager->persist($ticket);
        $this->entityManager->flush();
    }

    public function findById(string $id): ?SupportTicketEntity
    {
        return $this->entityManager->find(SupportTicketEntity::class, $id);
    }

    public function findMaxSequenceForYear(int $year): int
    {
        $prefix = sprintf('SUP-%04d-', $year);

        /** @var list<array{ticketNumber: string}> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('t.ticketNumber AS ticketNumber')
            ->from(SupportTicketEntity::class, 't')
            ->where('t.ticketNumber LIKE :prefix')
            ->setParameter('prefix', $prefix.'%')
            ->getQuery()
            ->getArrayResult();

        $max = 0;
        $prefixLen = strlen($prefix);
        foreach ($rows as $row) {
            $suffix = substr($row['ticketNumber'], $prefixLen);
            if (ctype_digit($suffix)) {
                $seq = (int) $suffix;
                if ($seq > $max) {
                    $max = $seq;
                }
            }
        }

        return $max;
    }

    public function existsByTicketNumber(string $ticketNumber): bool
    {
        $count = $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(t.id)')
            ->from(SupportTicketEntity::class, 't')
            ->where('t.ticketNumber = :ticketNumber')
            ->setParameter('ticketNumber', $ticketNumber)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count > 0;
    }

    public function findForReporter(UserId $reporterUserId, string $filter = 'all', int $limit = 100): array
    {
        $qb = $this->entityManager
            ->createQueryBuilder()
            ->select('t')
            ->from(SupportTicketEntity::class, 't')
            ->where('t.reporterUserId = :reporterUserId')
            ->setParameter('reporterUserId', $reporterUserId->toString());

        if ($filter === 'active') {
            $qb->andWhere('t.status IN (:activeStatuses)')
                ->setParameter('activeStatuses', [
                    SupportTicketStatus::Open->value,
                    SupportTicketStatus::InProgress->value,
                ]);
        } elseif ($filter === 'resolved') {
            $qb->andWhere('t.status = :resolvedStatus')
                ->setParameter('resolvedStatus', SupportTicketStatus::Resolved->value);
        }

        /** @var list<SupportTicketEntity> $tickets */
        $tickets = $qb
            ->orderBy('t.createdAt', \SortDirection::Descending)
            ->setMaxResults(max(1, min(200, $limit)))
            ->getQuery()
            ->getResult();

        return $tickets;
    }

    public function countForReporterByFilter(UserId $reporterUserId): array
    {
        /** @var list<array{status: SupportTicketStatus|string, ticketCount: int|string}> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('t.status AS status, COUNT(t.id) AS ticketCount')
            ->from(SupportTicketEntity::class, 't')
            ->where('t.reporterUserId = :reporterUserId')
            ->setParameter('reporterUserId', $reporterUserId->toString())
            ->groupBy('t.status')
            ->getQuery()
            ->getArrayResult();

        $active = 0;
        $resolved = 0;

        foreach ($rows as $row) {
            $statusKey = $row['status'] instanceof SupportTicketStatus
                ? $row['status']->value
                : (string) $row['status'];
            $count = (int) $row['ticketCount'];

            if ($statusKey === SupportTicketStatus::Resolved->value) {
                $resolved += $count;
            } elseif (
                $statusKey === SupportTicketStatus::Open->value
                || $statusKey === SupportTicketStatus::InProgress->value
            ) {
                $active += $count;
            }
        }

        return [
            'active' => $active,
            'resolved' => $resolved,
            'all' => $active + $resolved,
        ];
    }

    public function saveMessage(SupportTicketMessageEntity $message): void
    {
        $this->entityManager->persist($message);
        $this->entityManager->flush();
    }

    public function findMessagesByTicketIds(array $ticketIds): array
    {
        if ($ticketIds === []) {
            return [];
        }

        /** @var list<SupportTicketMessageEntity> $messages */
        $messages = $this->entityManager
            ->createQueryBuilder()
            ->select('m')
            ->from(SupportTicketMessageEntity::class, 'm')
            ->where('m.ticketId IN (:ticketIds)')
            ->setParameter('ticketIds', array_values(array_unique($ticketIds)))
            ->orderBy('m.createdAt', \SortDirection::Ascending)
            ->addOrderBy('m.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($messages as $message) {
            $map[$message->getTicketId()][] = $message;
        }

        return $map;
    }

    public function summarizeMessagesByTicketIds(array $ticketIds): array
    {
        if ($ticketIds === []) {
            return [];
        }

        /** @var list<array{ticketId: string, authorSide: SupportTicketMessageAuthorSide|string}> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('m.ticketId AS ticketId, m.authorSide AS authorSide')
            ->from(SupportTicketMessageEntity::class, 'm')
            ->where('m.ticketId IN (:ticketIds)')
            ->setParameter('ticketIds', array_values(array_unique($ticketIds)))
            ->orderBy('m.createdAt', \SortDirection::Ascending)
            ->addOrderBy('m.id', \SortDirection::Ascending)
            ->getQuery()
            ->getArrayResult();

        $summaries = [];
        foreach ($rows as $row) {
            $ticketId = $row['ticketId'];
            $side = $row['authorSide'] instanceof SupportTicketMessageAuthorSide
                ? $row['authorSide']
                : SupportTicketMessageAuthorSide::tryFrom((string) $row['authorSide']);

            $summaries[$ticketId] ??= [
                'count' => 0,
                'lastAuthorSide' => null,
            ];

            ++$summaries[$ticketId]['count'];
            $summaries[$ticketId]['lastAuthorSide'] = $side;
        }

        return $summaries;
    }

    public function findForAdmin(SupportTicketFilter $filter, int $limit = 200): array
    {
        $qb = $this->entityManager
            ->createQueryBuilder()
            ->select('t')
            ->from(SupportTicketEntity::class, 't');

        if ($filter->status === 'active') {
            $qb->andWhere('t.status IN (:activeStatuses)')
                ->setParameter('activeStatuses', [
                    SupportTicketStatus::Open->value,
                    SupportTicketStatus::InProgress->value,
                ]);
        } elseif ($filter->status === SupportTicketStatus::Open->value) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', SupportTicketStatus::Open->value);
        } elseif ($filter->status === SupportTicketStatus::InProgress->value) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', SupportTicketStatus::InProgress->value);
        } elseif ($filter->status === SupportTicketStatus::Resolved->value) {
            $qb->andWhere('t.status = :status')
                ->setParameter('status', SupportTicketStatus::Resolved->value);
        }

        if ($filter->urgency !== null) {
            $qb->andWhere('t.urgency = :urgency')
                ->setParameter('urgency', $filter->urgency->value);
        }

        if ($filter->assignee === 'mine' && $filter->currentAdminUserId !== null) {
            $qb->andWhere('t.assignedAdminUserId = :assigneeId')
                ->setParameter('assigneeId', $filter->currentAdminUserId->toString());
        } elseif ($filter->assignee === 'unassigned') {
            $qb->andWhere('t.assignedAdminUserId IS NULL');
        } elseif (!in_array($filter->assignee, ['all', '', 'mine'], true)) {
            $qb->andWhere('t.assignedAdminUserId = :assigneeId')
                ->setParameter('assigneeId', $filter->assignee);
        }

        if ($filter->search !== null && trim($filter->search) !== '') {
            $needle = '%'.mb_strtolower(trim($filter->search), 'UTF-8').'%';
            $qb->andWhere('LOWER(t.ticketNumber) LIKE :search OR LOWER(t.subject) LIKE :search OR LOWER(t.description) LIKE :search')
                ->setParameter('search', $needle);
        }

        if ($filter->tagIds !== []) {
            $tagIndex = 0;
            foreach (array_values(array_unique($filter->tagIds)) as $tagId) {
                $alias = 'tt'.$tagIndex;
                $param = 'tagId'.$tagIndex;
                $qb->andWhere(sprintf(
                    'EXISTS (SELECT 1 FROM %s %s WHERE %s.ticketId = t.id AND %s.tagId = :%s)',
                    SupportTicketTagEntity::class,
                    $alias,
                    $alias,
                    $alias,
                    $param,
                ))->setParameter($param, $tagId);
                ++$tagIndex;
            }
        }

        if ($filter->status === SupportTicketStatus::Resolved->value) {
            $qb->orderBy('t.resolvedAt', \SortDirection::Descending)
                ->addOrderBy('t.updatedAt', \SortDirection::Descending);
        } else {
            $qb->orderBy('t.urgencyRank', \SortDirection::Descending)
                ->addOrderBy('t.createdAt', \SortDirection::Ascending);
        }

        $qb->setMaxResults(max(1, min(300, $limit)));

        /** @var list<SupportTicketEntity> $tickets */
        $tickets = $qb->getQuery()->getResult();

        return $tickets;
    }

    public function countByStatus(): array
    {
        /** @var list<array{status: SupportTicketStatus|string, ticketCount: int|string}> $rows */
        $rows = $this->entityManager
            ->createQueryBuilder()
            ->select('t.status AS status, COUNT(t.id) AS ticketCount')
            ->from(SupportTicketEntity::class, 't')
            ->groupBy('t.status')
            ->getQuery()
            ->getArrayResult();

        $counts = [
            'open' => 0,
            'in_progress' => 0,
            'resolved' => 0,
        ];

        foreach ($rows as $row) {
            $statusKey = $row['status'] instanceof SupportTicketStatus
                ? $row['status']->value
                : (string) $row['status'];
            if (array_key_exists($statusKey, $counts)) {
                $counts[$statusKey] = (int) $row['ticketCount'];
            }
        }

        return $counts;
    }

    public function findTagIdsByTicketIds(array $ticketIds): array
    {
        if ($ticketIds === []) {
            return [];
        }

        /** @var list<SupportTicketTagEntity> $links */
        $links = $this->entityManager
            ->createQueryBuilder()
            ->select('tt')
            ->from(SupportTicketTagEntity::class, 'tt')
            ->where('tt.ticketId IN (:ticketIds)')
            ->setParameter('ticketIds', array_values(array_unique($ticketIds)))
            ->getQuery()
            ->getResult();

        $map = [];
        foreach ($links as $link) {
            $map[$link->getTicketId()][] = $link->getTagId();
        }

        return $map;
    }

    public function replaceTicketTags(string $ticketId, array $tagIds): void
    {
        $this->entityManager
            ->createQueryBuilder()
            ->delete(SupportTicketTagEntity::class, 'tt')
            ->where('tt.ticketId = :ticketId')
            ->setParameter('ticketId', $ticketId)
            ->getQuery()
            ->execute();

        $uniqueTagIds = array_values(array_unique(array_filter(
            $tagIds,
            static fn (string $id): bool => trim($id) !== '',
        )));

        foreach ($uniqueTagIds as $tagId) {
            $this->entityManager->persist(new SupportTicketTagEntity($ticketId, $tagId));
        }

        $this->entityManager->flush();
    }

    public function deleteTagLinksForTag(string $tagId): int
    {
        $affected = $this->entityManager
            ->createQueryBuilder()
            ->delete(SupportTicketTagEntity::class, 'tt')
            ->where('tt.tagId = :tagId')
            ->setParameter('tagId', $tagId)
            ->getQuery()
            ->execute();

        return is_int($affected) ? $affected : 0;
    }

    public function findActiveAssignedToAdmin(UserId $adminUserId, int $limit = 20): array
    {
        /** @var list<SupportTicketEntity> $tickets */
        $tickets = $this->entityManager
            ->createQueryBuilder()
            ->select('t')
            ->from(SupportTicketEntity::class, 't')
            ->where('t.assignedAdminUserId = :adminUserId')
            ->andWhere('t.status IN (:activeStatuses)')
            ->setParameter('adminUserId', $adminUserId->toString())
            ->setParameter('activeStatuses', [
                SupportTicketStatus::Open->value,
                SupportTicketStatus::InProgress->value,
            ])
            ->orderBy('t.urgencyRank', \SortDirection::Descending)
            ->addOrderBy('t.createdAt', \SortDirection::Ascending)
            ->setMaxResults(max(1, min(100, $limit)))
            ->getQuery()
            ->getResult();

        if ($tickets === []) {
            return [];
        }

        $ticketIds = [];
        $adminIds = [];
        foreach ($tickets as $ticket) {
            $ticketIds[] = $ticket->getId();
            $inProgressId = $ticket->getInProgressByUserIdString();
            if ($inProgressId !== null) {
                $adminIds[] = $inProgressId;
            }
        }

        $tagIdsByTicket = $this->findTagIdsByTicketIds($ticketIds);
        $allTagIds = [];
        foreach ($tagIdsByTicket as $ids) {
            foreach ($ids as $id) {
                $allTagIds[] = $id;
            }
        }

        $tagNamesById = [];
        foreach ($this->tagRepository->findByIds($allTagIds) as $tag) {
            $tagNamesById[$tag->getId()] = $tag->getName();
        }

        $displayNames = $this->adminDirectoryLookup->findDisplayNamesByIds($adminIds);

        $summaries = [];
        foreach ($tickets as $ticket) {
            $tagNames = [];
            foreach ($tagIdsByTicket[$ticket->getId()] ?? [] as $tagId) {
                if (isset($tagNamesById[$tagId])) {
                    $tagNames[] = $tagNamesById[$tagId];
                }
            }

            $inProgressById = $ticket->getInProgressByUserIdString();
            $inProgressByName = null;
            if ($ticket->getStatus() === SupportTicketStatus::InProgress) {
                $inProgressByName = ($inProgressById !== null && isset($displayNames[$inProgressById]))
                    ? $displayNames[$inProgressById]
                    : 'ehem. Admin';
            }

            $summaries[] = new AssignedSupportTicketSummary(
                id: $ticket->getId(),
                ticketNumber: $ticket->getTicketNumber(),
                subject: $ticket->getSubject(),
                categoryLabel: $ticket->getCategory()->label(),
                urgencyValue: $ticket->getUrgency()->value,
                urgencyLabel: $ticket->getUrgency()->label(),
                urgencyBadgeVariant: $ticket->getUrgency()->badgeVariant(),
                urgencyRank: $ticket->getUrgencyRank(),
                statusValue: $ticket->getStatus()->value,
                statusLabel: $ticket->getStatus()->label(),
                inProgressByName: $inProgressByName,
                tagNames: $tagNames,
                createdAt: $ticket->getCreatedAt(),
                updatedAt: $ticket->getUpdatedAt(),
                detailUrl: '/admin/support/'.$ticket->getId(),
            );
        }

        return $summaries;
    }

    public function countOpenOrInProgress(): int
    {
        $count = $this->entityManager
            ->createQueryBuilder()
            ->select('COUNT(t.id)')
            ->from(SupportTicketEntity::class, 't')
            ->where('t.status IN (:activeStatuses)')
            ->setParameter('activeStatuses', [
                SupportTicketStatus::Open->value,
                SupportTicketStatus::InProgress->value,
            ])
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $count;
    }

    public function anonymizeReporter(UserId $userId): int
    {
        $userIdString = $userId->toString();
        $total = 0;

        $ticketAffected = $this->entityManager
            ->createQueryBuilder()
            ->update(SupportTicketEntity::class, 't')
            ->set('t.reporterUserId', ':nullValue')
            ->set('t.reporterNameSnapshot', ':nullValue')
            ->where('t.reporterUserId = :userId')
            ->setParameter('nullValue', null)
            ->setParameter('userId', $userIdString)
            ->getQuery()
            ->execute();
        if (is_int($ticketAffected)) {
            $total += $ticketAffected;
        }

        $messageAffected = $this->entityManager
            ->createQueryBuilder()
            ->update(SupportTicketMessageEntity::class, 'm')
            ->set('m.authorUserId', ':nullValue')
            ->set('m.authorNameSnapshot', ':nullValue')
            ->where('m.authorUserId = :userId')
            ->setParameter('nullValue', null)
            ->setParameter('userId', $userIdString)
            ->getQuery()
            ->execute();
        if (is_int($messageAffected)) {
            $total += $messageAffected;
        }

        return $total;
    }

    public function unassignAdmin(UserId $userId, bool $clearResolvedBy = false): int
    {
        $userIdString = $userId->toString();
        $total = 0;

        $assignedAffected = $this->entityManager
            ->createQueryBuilder()
            ->update(SupportTicketEntity::class, 't')
            ->set('t.assignedAdminUserId', ':nullValue')
            ->where('t.assignedAdminUserId = :userId')
            ->setParameter('nullValue', null)
            ->setParameter('userId', $userIdString)
            ->getQuery()
            ->execute();
        if (is_int($assignedAffected)) {
            $total += $assignedAffected;
        }

        $inProgressAffected = $this->entityManager
            ->createQueryBuilder()
            ->update(SupportTicketEntity::class, 't')
            ->set('t.inProgressByUserId', ':nullValue')
            ->where('t.inProgressByUserId = :userId')
            ->setParameter('nullValue', null)
            ->setParameter('userId', $userIdString)
            ->getQuery()
            ->execute();
        if (is_int($inProgressAffected)) {
            $total += $inProgressAffected;
        }

        if ($clearResolvedBy) {
            $resolvedAffected = $this->entityManager
                ->createQueryBuilder()
                ->update(SupportTicketEntity::class, 't')
                ->set('t.resolvedByUserId', ':nullValue')
                ->where('t.resolvedByUserId = :userId')
                ->setParameter('nullValue', null)
                ->setParameter('userId', $userIdString)
                ->getQuery()
                ->execute();
            if (is_int($resolvedAffected)) {
                $total += $resolvedAffected;
            }
        }

        return $total;
    }
}
