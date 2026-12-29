<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add 6-tier RBAC tables and columns: carriers, facility.carrier_id, permission_groups, app_user RBAC columns, and security_audit_logs.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            if (!$schema->hasTable('carriers')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE carriers (
                        id VARCHAR(36) NOT NULL,
                        name VARCHAR(160) NOT NULL,
                        created_at DATETIME NOT NULL,
                        updated_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
            }
            if ($schema->hasTable('facility')) {
                $facilityTable = $schema->getTable('facility');
                if (!$facilityTable->hasColumn('carrier_id')) {
                    $this->addSql('ALTER TABLE facility ADD COLUMN carrier_id VARCHAR(36) DEFAULT NULL');
                }
                if (!$facilityTable->hasIndex('idx_facility_carrier')) {
                    $this->addSql('CREATE INDEX idx_facility_carrier ON facility (carrier_id)');
                }
            }
            if (!$schema->hasTable('permission_groups')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE permission_groups (
                        id VARCHAR(36) NOT NULL,
                        code VARCHAR(80) NOT NULL,
                        name VARCHAR(160) NOT NULL,
                        description VARCHAR(500) DEFAULT NULL,
                        target_role VARCHAR(32) NOT NULL,
                        permissions CLOB NOT NULL,
                        is_system_default BOOLEAN NOT NULL,
                        created_at DATETIME NOT NULL,
                        updated_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE UNIQUE INDEX uniq_permission_groups_code ON permission_groups (code)');
            }
            if ($schema->hasTable('app_user')) {
                $userTable = $schema->getTable('app_user');
                if (!$userTable->hasColumn('carrier_id')) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN carrier_id VARCHAR(36) DEFAULT NULL');
                }
                if (!$userTable->hasColumn('permission_group_id')) {
                    $this->addSql('ALTER TABLE app_user ADD COLUMN permission_group_id VARCHAR(36) DEFAULT NULL');
                }
                if (!$userTable->hasColumn('delegated_permissions')) {
                    $this->addSql("ALTER TABLE app_user ADD COLUMN delegated_permissions CLOB NOT NULL DEFAULT '[]'");
                }
                if (!$userTable->hasIndex('idx_app_user_carrier')) {
                    $this->addSql('CREATE INDEX idx_app_user_carrier ON app_user (carrier_id)');
                }
                if (!$userTable->hasIndex('idx_app_user_permission_group')) {
                    $this->addSql('CREATE INDEX idx_app_user_permission_group ON app_user (permission_group_id)');
                }
            }
            if (!$schema->hasTable('security_audit_logs')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE security_audit_logs (
                        id VARCHAR(36) NOT NULL,
                        occurred_at DATETIME NOT NULL,
                        actor_user_id VARCHAR(36) DEFAULT NULL,
                        actor_email VARCHAR(180) DEFAULT NULL,
                        action VARCHAR(80) NOT NULL,
                        target_type VARCHAR(64) NOT NULL,
                        target_id VARCHAR(64) DEFAULT NULL,
                        metadata CLOB NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_audit_log_occurred_at ON security_audit_logs (occurred_at)');
                $this->addSql('CREATE INDEX idx_audit_log_action ON security_audit_logs (action)');
            }

            return;
        }

        if (!$schema->hasTable('carriers')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE carriers (
                    id VARCHAR(36) NOT NULL,
                    name VARCHAR(160) NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }

        if ($schema->hasTable('facility')) {
            $facilityTable = $schema->getTable('facility');
            if (!$facilityTable->hasColumn('carrier_id')) {
                $this->addSql('ALTER TABLE facility ADD carrier_id VARCHAR(36) DEFAULT NULL');
            }
            if (!$facilityTable->hasIndex('idx_facility_carrier')) {
                $this->addSql('CREATE INDEX idx_facility_carrier ON facility (carrier_id)');
            }
        }

        if (!$schema->hasTable('permission_groups')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE permission_groups (
                    id VARCHAR(36) NOT NULL,
                    code VARCHAR(80) NOT NULL,
                    name VARCHAR(160) NOT NULL,
                    description VARCHAR(500) DEFAULT NULL,
                    target_role VARCHAR(32) NOT NULL,
                    permissions JSON NOT NULL,
                    is_system_default TINYINT NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    UNIQUE INDEX uniq_permission_groups_code (code),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }

        if ($schema->hasTable('app_user')) {
            $userTable = $schema->getTable('app_user');
            if (!$userTable->hasColumn('carrier_id')) {
                $this->addSql('ALTER TABLE app_user ADD carrier_id VARCHAR(36) DEFAULT NULL');
            }
            if (!$userTable->hasColumn('permission_group_id')) {
                $this->addSql('ALTER TABLE app_user ADD permission_group_id VARCHAR(36) DEFAULT NULL');
            }
            if (!$userTable->hasColumn('delegated_permissions')) {
                $this->addSql('ALTER TABLE app_user ADD delegated_permissions LONGTEXT DEFAULT NULL');
                $this->addSql("UPDATE app_user SET delegated_permissions = '[]' WHERE delegated_permissions IS NULL");
                $this->addSql('ALTER TABLE app_user CHANGE delegated_permissions delegated_permissions JSON NOT NULL');
            }
            if (!$userTable->hasIndex('idx_app_user_carrier')) {
                $this->addSql('CREATE INDEX idx_app_user_carrier ON app_user (carrier_id)');
            }
            if (!$userTable->hasIndex('idx_app_user_permission_group')) {
                $this->addSql('CREATE INDEX idx_app_user_permission_group ON app_user (permission_group_id)');
            }
            if (!$userTable->hasForeignKey('FK_app_user_permission_group')) {
                $this->addSql('ALTER TABLE app_user ADD CONSTRAINT FK_app_user_permission_group FOREIGN KEY (permission_group_id) REFERENCES permission_groups (id) ON DELETE SET NULL');
            }
        }

        if (!$schema->hasTable('security_audit_logs')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE security_audit_logs (
                    id VARCHAR(36) NOT NULL,
                    occurred_at DATETIME NOT NULL,
                    actor_user_id VARCHAR(36) DEFAULT NULL,
                    actor_email VARCHAR(180) DEFAULT NULL,
                    action VARCHAR(80) NOT NULL,
                    target_type VARCHAR(64) NOT NULL,
                    target_id VARCHAR(64) DEFAULT NULL,
                    metadata JSON NOT NULL,
                    INDEX idx_audit_log_occurred_at (occurred_at),
                    INDEX idx_audit_log_action (action),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('DROP TABLE IF EXISTS security_audit_logs');
            $this->addSql('DROP INDEX IF EXISTS idx_app_user_permission_group');
            $this->addSql('DROP INDEX IF EXISTS idx_app_user_carrier');
            if ($schema->hasTable('app_user')) {
                $userTable = $schema->getTable('app_user');
                if ($userTable->hasColumn('delegated_permissions')) {
                    $this->addSql('ALTER TABLE app_user DROP COLUMN delegated_permissions');
                }
                if ($userTable->hasColumn('permission_group_id')) {
                    $this->addSql('ALTER TABLE app_user DROP COLUMN permission_group_id');
                }
                if ($userTable->hasColumn('carrier_id')) {
                    $this->addSql('ALTER TABLE app_user DROP COLUMN carrier_id');
                }
            }
            $this->addSql('DROP TABLE IF EXISTS permission_groups');
            $this->addSql('DROP INDEX IF EXISTS idx_facility_carrier');
            if ($schema->hasTable('facility') && $schema->getTable('facility')->hasColumn('carrier_id')) {
                $this->addSql('ALTER TABLE facility DROP COLUMN carrier_id');
            }
            $this->addSql('DROP TABLE IF EXISTS carriers');

            return;
        }

        $this->addSql('DROP TABLE security_audit_logs');
        $this->addSql('ALTER TABLE app_user DROP FOREIGN KEY FK_app_user_permission_group');
        $this->addSql('DROP INDEX idx_app_user_permission_group ON app_user');
        $this->addSql('DROP INDEX idx_app_user_carrier ON app_user');
        $this->addSql('ALTER TABLE app_user DROP carrier_id, DROP permission_group_id, DROP delegated_permissions');
        $this->addSql('DROP TABLE permission_groups');
        $this->addSql('DROP INDEX idx_facility_carrier ON facility');
        $this->addSql('ALTER TABLE facility DROP carrier_id');
        $this->addSql('DROP TABLE carriers');
    }
}
