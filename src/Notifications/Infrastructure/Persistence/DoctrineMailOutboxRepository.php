<?php

declare(strict_types=1);

namespace App\Notifications\Infrastructure\Persistence;

use App\Contracts\Notifications\MailOutboxStatus;
use App\Notifications\Application\Port\MailOutboxRepositoryInterface;
use App\Notifications\Infrastructure\Persistence\Entity\MailOutboxEntity;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineMailOutboxRepository implements MailOutboxRepositoryInterface
{
    private const string DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(MailOutboxEntity $entry): void
    {
        $this->entityManager->persist($entry);
        $this->entityManager->flush();
    }

    public function findByIdFresh(string $id): ?MailOutboxEntity
    {
        $existing = $this->entityManager->find(MailOutboxEntity::class, $id);
        if ($existing instanceof MailOutboxEntity) {
            $this->entityManager->refresh($existing);

            return $existing;
        }

        return null;
    }

    public function reclaimStaleLocks(\DateTimeImmutable $staleBefore, ?string $mailConfigId = null): int
    {
        $connection = $this->entityManager->getConnection();
        $staleBeforeFormatted = $staleBefore->format(self::DATETIME_FORMAT);

        // First permanently fail stale processing rows that have already reached max_attempts (poison-message cap)
        $exhaustedSql = 'UPDATE mail_outbox SET status = :failed, locked_at = NULL, last_error = :reason WHERE status = :processing AND locked_at IS NOT NULL AND locked_at < :staleBefore AND attempts >= max_attempts';
        $exhaustedParams = [
            'failed' => MailOutboxStatus::Failed->value,
            'processing' => MailOutboxStatus::Processing->value,
            'staleBefore' => $staleBeforeFormatted,
            'reason' => 'Maximale Zustellversuche nach wiederholtem Timeout erreicht.',
        ];
        if ($mailConfigId !== null) {
            $exhaustedSql .= ' AND mail_config_id = :configId';
            $exhaustedParams['configId'] = $mailConfigId;
        }
        $exhaustedCount = (int) $connection->executeStatement($exhaustedSql, $exhaustedParams);

        // Then reclaim remaining stale rows that still have attempts left
        $reclaimSql = 'UPDATE mail_outbox SET status = :pending, locked_at = NULL, last_error = :reason WHERE status = :processing AND locked_at IS NOT NULL AND locked_at < :staleBefore AND attempts < max_attempts';
        $reclaimParams = [
            'pending' => MailOutboxStatus::Pending->value,
            'processing' => MailOutboxStatus::Processing->value,
            'staleBefore' => $staleBeforeFormatted,
            'reason' => 'Lock nach Timeout automatisch freigegeben.',
        ];
        if ($mailConfigId !== null) {
            $reclaimSql .= ' AND mail_config_id = :configId';
            $reclaimParams['configId'] = $mailConfigId;
        }
        $reclaimedCount = (int) $connection->executeStatement($reclaimSql, $reclaimParams);

        return $exhaustedCount + $reclaimedCount;
    }

    public function countSentSince(string $mailConfigId, \DateTimeImmutable $since): int
    {
        $count = $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM mail_outbox WHERE mail_config_id = :configId AND ((status = :sent AND sent_at IS NOT NULL AND sent_at >= :since) OR (status = :processing AND locked_at IS NOT NULL AND locked_at >= :since))',
            [
                'configId' => $mailConfigId,
                'sent' => MailOutboxStatus::Sent->value,
                'processing' => MailOutboxStatus::Processing->value,
                'since' => $since->format(self::DATETIME_FORMAT),
            ],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    public function countDuePending(string $mailConfigId, \DateTimeImmutable $now): int
    {
        $count = $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM mail_outbox WHERE status = :pending AND mail_config_id = :configId AND next_attempt_at <= :now',
            [
                'pending' => MailOutboxStatus::Pending->value,
                'configId' => $mailConfigId,
                'now' => $now->format(self::DATETIME_FORMAT),
            ],
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    public function findDuePendingIds(string $mailConfigId, \DateTimeImmutable $now, int $limit): array
    {
        if ($limit <= 0) {
            return [];
        }

        $rows = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM mail_outbox WHERE status = :pending AND mail_config_id = :configId AND next_attempt_at <= :now ORDER BY priority DESC, created_at ASC, id ASC LIMIT :limit',
            [
                'pending' => MailOutboxStatus::Pending->value,
                'configId' => $mailConfigId,
                'now' => $now->format(self::DATETIME_FORMAT),
                'limit' => $limit,
            ],
            [
                'pending' => ParameterType::STRING,
                'configId' => ParameterType::STRING,
                'now' => ParameterType::STRING,
                'limit' => ParameterType::INTEGER,
            ],
        );

        $ids = [];
        foreach ($rows as $row) {
            if (is_string($row) && $row !== '') {
                $ids[] = $row;
            }
        }

        return $ids;
    }

    public function tryClaimForProcessing(string $id, \DateTimeImmutable $lockedAt): bool
    {
        $affected = $this->entityManager->getConnection()->executeStatement(
            'UPDATE mail_outbox SET status = :processing, locked_at = :lockedAt, attempts = attempts + 1 WHERE id = :id AND status = :pending',
            [
                'processing' => MailOutboxStatus::Processing->value,
                'lockedAt' => $lockedAt->format(self::DATETIME_FORMAT),
                'id' => $id,
                'pending' => MailOutboxStatus::Pending->value,
            ],
        );

        return (int) $affected === 1;
    }

    public function markEntryFailedById(string $id, string $sanitizedError): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE mail_outbox SET status = :failed, locked_at = NULL, last_error = :reason WHERE id = :id',
            [
                'failed' => MailOutboxStatus::Failed->value,
                'reason' => mb_substr(trim($sanitizedError), 0, 500),
                'id' => $id,
            ],
        );
        $this->entityManager->clear();
    }

    public function failPendingForConfig(string $mailConfigId, string $sanitizedReason): int
    {
        return (int) $this->entityManager->getConnection()->executeStatement(
            'UPDATE mail_outbox SET status = :failed, locked_at = NULL, last_error = :reason WHERE mail_config_id = :configId AND status IN (:pending, :processing)',
            [
                'failed' => MailOutboxStatus::Failed->value,
                'reason' => mb_substr(trim($sanitizedReason), 0, 500),
                'configId' => $mailConfigId,
                'pending' => MailOutboxStatus::Pending->value,
                'processing' => MailOutboxStatus::Processing->value,
            ],
        );
    }

    public function purgeCompletedBefore(\DateTimeImmutable $cutoff): int
    {
        return (int) $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM mail_outbox WHERE status IN (:sent, :failed) AND COALESCE(sent_at, created_at) < :cutoff',
            [
                'sent' => MailOutboxStatus::Sent->value,
                'failed' => MailOutboxStatus::Failed->value,
                'cutoff' => $cutoff->format(self::DATETIME_FORMAT),
            ],
        );
    }

    public function getStatusCountsForConfig(string $mailConfigId, \DateTimeImmutable $since24Hours): array
    {
        $connection = $this->entityManager->getConnection();

        $pending = $connection->fetchOne(
            'SELECT COUNT(*) FROM mail_outbox WHERE mail_config_id = :configId AND status IN (:pending, :processing)',
            [
                'configId' => $mailConfigId,
                'pending' => MailOutboxStatus::Pending->value,
                'processing' => MailOutboxStatus::Processing->value,
            ],
        );

        $sentLast24Hours = $connection->fetchOne(
            'SELECT COUNT(*) FROM mail_outbox WHERE mail_config_id = :configId AND status = :sent AND sent_at IS NOT NULL AND sent_at >= :since',
            [
                'configId' => $mailConfigId,
                'sent' => MailOutboxStatus::Sent->value,
                'since' => $since24Hours->format(self::DATETIME_FORMAT),
            ],
        );

        $failed = $connection->fetchOne(
            'SELECT COUNT(*) FROM mail_outbox WHERE mail_config_id = :configId AND status = :failed',
            [
                'configId' => $mailConfigId,
                'failed' => MailOutboxStatus::Failed->value,
            ],
        );

        return [
            'pending' => is_numeric($pending) ? (int) $pending : 0,
            'sentLast24Hours' => is_numeric($sentLast24Hours) ? (int) $sentLast24Hours : 0,
            'failed' => is_numeric($failed) ? (int) $failed : 0,
        ];
    }
}
