<?php

declare(strict_types=1);

namespace DoctrineMigrations;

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
        // this up() migration is auto-generated, please modify it to your needs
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
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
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
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE facility_area (
                id VARCHAR(36) NOT NULL,
                name VARCHAR(120) NOT NULL,
                sort_order INT NOT NULL,
                facility_id VARCHAR(36) NOT NULL,
                INDEX idx_facility_area_facility_sort (facility_id, sort_order),
                INDEX IDX_FB3B679AA7014910 (facility_id),
                PRIMARY KEY (id)
            ) DEFAULT CHARACTER SET utf8mb4
        SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE
                facility_area
            ADD
                CONSTRAINT FK_FB3B679AA7014910 FOREIGN KEY (facility_id) REFERENCES facility (id) ON DELETE CASCADE
        SQL);
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE facility_area DROP FOREIGN KEY FK_FB3B679AA7014910');
        $this->addSql('DROP TABLE app_user');
        $this->addSql('DROP TABLE facility');
        $this->addSql('DROP TABLE facility_area');
    }
}
