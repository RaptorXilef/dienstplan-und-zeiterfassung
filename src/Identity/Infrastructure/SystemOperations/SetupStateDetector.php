<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\SystemOperations;

use App\Contracts\Security\UserRole;
use App\Identity\Application\SystemOperations\SetupDetectionResult;
use App\Identity\Application\SystemOperations\SetupState;
use Doctrine\DBAL\Connection;

final readonly class SetupStateDetector
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function detect(): SetupState
    {
        return $this->detectDetailed()->state;
    }

    public function detectDetailed(): SetupDetectionResult
    {
        $driverName = $this->resolveSafeDriverName();

        try {
            $schemaManager = $this->connection->createSchemaManager();
            if (!$schemaManager->tablesExist(['app_user'])) {
                return new SetupDetectionResult(
                    state: SetupState::TablesMissing,
                    driverName: $driverName,
                );
            }

            $rows = $this->connection->fetchAllAssociative('SELECT roles, is_active FROM app_user');
            foreach ($rows as $row) {
                if (!(bool) ($row['is_active'] ?? false)) {
                    continue;
                }

                $roles = $this->decodeRoles($row['roles'] ?? null);
                if (UserRole::highestFromStrings($roles) === UserRole::SuperAdmin) {
                    return new SetupDetectionResult(
                        state: SetupState::Initialized,
                        driverName: $driverName,
                    );
                }
            }

            return new SetupDetectionResult(
                state: SetupState::NoSuperAdmin,
                driverName: $driverName,
            );
        } catch (\Throwable) {
            return new SetupDetectionResult(
                state: SetupState::DatabaseUnreachable,
                driverName: $driverName,
                safeDiagnostic: 'Die Verbindung zur konfigurierten Datenbank ist derzeit nicht moeglich. Bitte pruefen Sie DATABASE_URL in .env.local bzw. .env.prod.local.',
            );
        }
    }

    private function resolveSafeDriverName(): string
    {
        try {
            $params = $this->connection->getParams();
            $driver = $params['driver'] ?? null;

            return is_string($driver) ? $driver : 'unknown';
        } catch (\Throwable) {
            return 'unknown';
        }
    }

    /**
     * @return list<string>
     */
    private function decodeRoles(mixed $rawRoles): array
    {
        if (!is_string($rawRoles) || trim($rawRoles) === '') {
            return [];
        }

        $decoded = json_decode($rawRoles, true);
        if (!is_array($decoded)) {
            return [];
        }

        $roles = [];
        foreach ($decoded as $role) {
            if (is_string($role) && $role !== '') {
                $roles[] = $role;
            }
        }

        return $roles;
    }
}
