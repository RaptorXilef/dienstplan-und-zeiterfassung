<?php

declare(strict_types=1);

namespace App\SharedKernel\Infrastructure\Persistence;

use App\Contracts\Security\DatabaseFieldEncryptorInterface;
use App\Contracts\Security\SecretEncryptionException;
use App\Contracts\Security\SecretEncryptorInterface;
use App\Contracts\Security\SecretRotationSummary;
use Doctrine\ORM\EntityManagerInterface;

final readonly class EncryptedTableColumnRotator
{
    private const int BATCH_SIZE = 500;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private DatabaseFieldEncryptorInterface $fieldEncryptor,
    ) {
    }

    /**
     * @param array<string, list<string>> $tablesAndColumns
     */
    public function rotateTables(
        array $tablesAndColumns,
        SecretEncryptorInterface $encryptor,
        bool $dryRun,
    ): SecretRotationSummary {
        $connection = $this->entityManager->getConnection();
        $totalInspected = 0;
        $rotatedCount = 0;
        $alreadyCurrentCount = 0;
        $legacyPlaintextCount = 0;

        foreach ($tablesAndColumns as $tableName => $columns) {
            if ($columns === []) {
                continue;
            }

            $columnSql = implode(', ', $columns);
            $lastId = null;

            while (true) {
                if ($lastId === null) {
                    $sql = sprintf(
                        'SELECT id, %s FROM %s ORDER BY id ASC LIMIT %d',
                        $columnSql,
                        $tableName,
                        self::BATCH_SIZE,
                    );
                    /** @var list<array<string, mixed>> $rows */
                    $rows = $connection->fetchAllAssociative($sql);
                } else {
                    $sql = sprintf(
                        'SELECT id, %s FROM %s WHERE id > ? ORDER BY id ASC LIMIT %d',
                        $columnSql,
                        $tableName,
                        self::BATCH_SIZE,
                    );
                    /** @var list<array<string, mixed>> $rows */
                    $rows = $connection->fetchAllAssociative($sql, [$lastId]);
                }

                if ($rows === []) {
                    break;
                }

                $lastRow = $rows[count($rows) - 1];
                $rawLastId = $lastRow['id'] ?? null;
                $lastId = is_scalar($rawLastId) ? (string) $rawLastId : '';

                foreach ($rows as $row) {
                    $rawRowId = $row['id'] ?? null;
                    $rowId = is_scalar($rawRowId) ? (string) $rawRowId : '?';
                    /** @var array<string, string> $rowUpdates */
                    $rowUpdates = [];

                    foreach ($columns as $column) {
                        $rawValue = $row[$column] ?? null;
                        if (!is_string($rawValue) || $rawValue === '') {
                            continue;
                        }

                        ++$totalInspected;

                        if ($this->fieldEncryptor->isLegacyPlaintext($rawValue)) {
                            ++$legacyPlaintextCount;
                            ++$rotatedCount;
                            if (!$dryRun) {
                                $rowUpdates[$column] = $encryptor->encrypt($rawValue);
                            }

                            continue;
                        }

                        try {
                            $needsReEncryption = $encryptor->needsReEncryption($rawValue);
                            if (!$needsReEncryption) {
                                ++$alreadyCurrentCount;
                                continue;
                            }

                            ++$rotatedCount;
                            if (!$dryRun) {
                                $rowUpdates[$column] = $this->fieldEncryptor->rotateStoredValue($rawValue, $encryptor);
                            }
                        } catch (\Throwable $exception) {
                            throw new SecretEncryptionException(sprintf('Entschluesselung von %s.%s (ID %s) fehlgeschlagen: %s. Abbruch ohne Datenbankaenderung.', $tableName, $column, $rowId, $exception->getMessage()), 0, $exception);
                        }
                    }

                    if (!$dryRun && $rowUpdates !== []) {
                        $connection->update($tableName, $rowUpdates, ['id' => $rawRowId]);
                    }
                }

                if (count($rows) < self::BATCH_SIZE) {
                    break;
                }
            }
        }

        return new SecretRotationSummary(
            totalInspected: $totalInspected,
            rotatedCount: $rotatedCount,
            alreadyCurrentCount: $alreadyCurrentCount,
            legacyPlaintextCount: $legacyPlaintextCount,
        );
    }
}
