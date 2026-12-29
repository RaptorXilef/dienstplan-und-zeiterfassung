<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261213011135 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Initial schema for facility, facility_area, and app_user tables.';
    }

    public function up(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            if (!$schema->hasTable('app_user')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE app_user (
                        id VARCHAR(36) NOT NULL,
                        email VARCHAR(180) NOT NULL,
                        display_name VARCHAR(160) NOT NULL,
                        password_hash VARCHAR(255) NOT NULL,
                        roles CLOB NOT NULL,
                        facility_id VARCHAR(36) DEFAULT NULL,
                        linked_staff_id VARCHAR(36) DEFAULT NULL,
                        allowed_area_ids CLOB NOT NULL,
                        is_active BOOLEAN NOT NULL,
                        created_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
                $this->addSql('CREATE UNIQUE INDEX UNIQ_88BDF3E9E7927C74 ON app_user (email)');
                $this->addSql('CREATE INDEX idx_app_user_facility ON app_user (facility_id)');
            }
            if (!$schema->hasTable('facility')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE facility (
                        id VARCHAR(36) NOT NULL,
                        name VARCHAR(160) NOT NULL,
                        type VARCHAR(32) NOT NULL,
                        planning_year SMALLINT NOT NULL,
                        storage_mode VARCHAR(32) NOT NULL,
                        break_calculation_mode VARCHAR(32) NOT NULL,
                        default_view_detail_level SMALLINT NOT NULL,
                        keyword_color_groups CLOB NOT NULL,
                        created_at DATETIME NOT NULL,
                        updated_at DATETIME NOT NULL,
                        PRIMARY KEY (id)
                    )
                SQL);
            }
            if (!$schema->hasTable('facility_area')) {
                $this->addSql(<<<'SQL'
                    CREATE TABLE facility_area (
                        id VARCHAR(36) NOT NULL,
                        name VARCHAR(120) NOT NULL,
                        sort_order INTEGER NOT NULL,
                        facility_id VARCHAR(36) NOT NULL,
                        PRIMARY KEY (id),
                        CONSTRAINT FK_FB3B679AA7014910 FOREIGN KEY (facility_id) REFERENCES facility (id) ON DELETE CASCADE
                    )
                SQL);
                $this->addSql('CREATE INDEX idx_facility_area_facility_sort ON facility_area (facility_id, sort_order)');
                $this->addSql('CREATE INDEX IDX_FB3B679AA7014910 ON facility_area (facility_id)');
            }

            return;
        }

        if (!$schema->hasTable('app_user')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE app_user (
                    id VARCHAR(36) NOT NULL,
                    email VARCHAR(180) NOT NULL,
                    display_name VARCHAR(160) NOT NULL,
                    password_hash VARCHAR(255) NOT NULL,
                    roles JSON NOT NULL,
                    facility_id VARCHAR(36) DEFAULT NULL,
                    linked_staff_id VARCHAR(36) DEFAULT NULL,
                    allowed_area_ids JSON NOT NULL,
                    is_active TINYINT NOT NULL,
                    created_at DATETIME NOT NULL,
                    UNIQUE INDEX UNIQ_88BDF3E9E7927C74 (email),
                    INDEX idx_app_user_facility (facility_id),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
        if (!$schema->hasTable('facility')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE facility (
                    id VARCHAR(36) NOT NULL,
                    name VARCHAR(160) NOT NULL,
                    type VARCHAR(32) NOT NULL,
                    planning_year SMALLINT NOT NULL,
                    storage_mode VARCHAR(32) NOT NULL,
                    break_calculation_mode VARCHAR(32) NOT NULL,
                    default_view_detail_level SMALLINT NOT NULL,
                    keyword_color_groups JSON NOT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
        }
        if (!$schema->hasTable('facility_area')) {
            $this->addSql(<<<'SQL'
                CREATE TABLE facility_area (
                    id VARCHAR(36) NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    sort_order INT NOT NULL,
                    facility_id VARCHAR(36) NOT NULL,
                    INDEX idx_facility_area_facility_sort (facility_id, sort_order),
                    INDEX IDX_FB3B679AA7014910 (facility_id),
                    PRIMARY KEY (id)
                ) DEFAULT CHARACTER SET utf8mb4 ENGINE = InnoDB
            SQL);
            $this->addSql(<<<'SQL'
                ALTER TABLE
                    facility_area
                ADD
                    CONSTRAINT FK_FB3B679AA7014910 FOREIGN KEY (facility_id) REFERENCES facility (id) ON DELETE CASCADE
            SQL);
        }
    }

    public function down(Schema $schema): void
    {
        if ($this->connection->getDatabasePlatform() instanceof SQLitePlatform) {
            $this->addSql('DROP TABLE facility_area');
            $this->addSql('DROP TABLE facility');
            $this->addSql('DROP TABLE app_user');

            return;
        }

        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE facility_area DROP FOREIGN KEY FK_FB3B679AA7014910');
        $this->addSql('DROP TABLE app_user');
        $this->addSql('DROP TABLE facility');
        $this->addSql('DROP TABLE facility_area');
    }
}
