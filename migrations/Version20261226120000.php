<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226120000 extends AbstractMigration
{
    private const array SEED_PRESETS = [
        [
            'id' => '019b2000-0000-7000-8000-000000000001',
            'code' => 'kita_soziales',
            'label' => 'Kita / Soziales',
            'org_singular' => 'Traeger',
            'org_plural' => 'Traeger',
            'region_singular' => 'Regionalbuero',
            'region_plural' => 'Regionalbueros',
            'unit_singular' => 'Einrichtung',
            'unit_plural' => 'Einrichtungen',
            'sort_order' => 10,
            'is_system_default' => 1,
        ],
        [
            'id' => '019b2000-0000-7000-8000-000000000002',
            'code' => 'unternehmen',
            'label' => 'Unternehmen',
            'org_singular' => 'Unternehmen',
            'org_plural' => 'Unternehmen',
            'region_singular' => 'Region',
            'region_plural' => 'Regionen',
            'unit_singular' => 'Standort',
            'unit_plural' => 'Standorte',
            'sort_order' => 20,
            'is_system_default' => 0,
        ],
        [
            'id' => '019b2000-0000-7000-8000-000000000003',
            'code' => 'handel_handwerk',
            'label' => 'Handel / Handwerk',
            'org_singular' => 'Firma',
            'org_plural' => 'Firmen',
            'region_singular' => 'Bezirk',
            'region_plural' => 'Bezirke',
            'unit_singular' => 'Filiale',
            'unit_plural' => 'Filialen',
            'sort_order' => 30,
            'is_system_default' => 0,
        ],
    ];

    private const array SEED_TERMS = [
        ['id' => '019b2000-0000-7000-8000-000000000101', 'level' => 1, 'singular' => 'Traeger', 'plural' => 'Traeger', 'sort_order' => 10, 'is_protected' => 1],
        ['id' => '019b2000-0000-7000-8000-000000000102', 'level' => 1, 'singular' => 'Unternehmen', 'plural' => 'Unternehmen', 'sort_order' => 20, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000103', 'level' => 1, 'singular' => 'Firma', 'plural' => 'Firmen', 'sort_order' => 30, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000104', 'level' => 1, 'singular' => 'Organisation', 'plural' => 'Organisationen', 'sort_order' => 40, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000105', 'level' => 1, 'singular' => 'Verbund', 'plural' => 'Verbuende', 'sort_order' => 50, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000201', 'level' => 2, 'singular' => 'Regionalbuero', 'plural' => 'Regionalbueros', 'sort_order' => 10, 'is_protected' => 1],
        ['id' => '019b2000-0000-7000-8000-000000000202', 'level' => 2, 'singular' => 'Region', 'plural' => 'Regionen', 'sort_order' => 20, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000203', 'level' => 2, 'singular' => 'Bezirk', 'plural' => 'Bezirke', 'sort_order' => 30, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000204', 'level' => 2, 'singular' => 'Niederlassung', 'plural' => 'Niederlassungen', 'sort_order' => 40, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000205', 'level' => 2, 'singular' => 'Bereich', 'plural' => 'Bereiche', 'sort_order' => 50, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000301', 'level' => 3, 'singular' => 'Einrichtung', 'plural' => 'Einrichtungen', 'sort_order' => 10, 'is_protected' => 1],
        ['id' => '019b2000-0000-7000-8000-000000000302', 'level' => 3, 'singular' => 'Kita', 'plural' => 'Kitas', 'sort_order' => 20, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000303', 'level' => 3, 'singular' => 'Hort', 'plural' => 'Horte', 'sort_order' => 30, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000304', 'level' => 3, 'singular' => 'Schule', 'plural' => 'Schulen', 'sort_order' => 40, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000305', 'level' => 3, 'singular' => 'Standort', 'plural' => 'Standorte', 'sort_order' => 50, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000306', 'level' => 3, 'singular' => 'Filiale', 'plural' => 'Filialen', 'sort_order' => 60, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000307', 'level' => 3, 'singular' => 'Buero', 'plural' => 'Bueros', 'sort_order' => 70, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000308', 'level' => 3, 'singular' => 'Baustelle', 'plural' => 'Baustellen', 'sort_order' => 80, 'is_protected' => 0],
        ['id' => '019b2000-0000-7000-8000-000000000309', 'level' => 3, 'singular' => 'Heizwerk', 'plural' => 'Heizwerke', 'sort_order' => 90, 'is_protected' => 0],
    ];

    private const array CARRIER_TERM_COLUMNS = [
        'term_org_singular',
        'term_org_plural',
        'term_region_singular',
        'term_region_plural',
        'term_unit_singular',
        'term_unit_plural',
    ];

    public function getDescription(): string
    {
        return 'Phase 20-1: Create terminology_presets and terminology_terms tables with multi-industry seeds and add 6 nullable terminology override columns to carriers.';
    }

    public function up(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $isMysql = $platform instanceof AbstractMySQLPlatform;
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        $presetsExisted = $schema->hasTable('terminology_presets');
        if (!$presetsExisted) {
            if ($isMysql) {
                $this->addSql(
                    'CREATE TABLE terminology_presets (id VARCHAR(36) NOT NULL, code VARCHAR(64) NOT NULL, label VARCHAR(120) NOT NULL, org_singular VARCHAR(60) NOT NULL, org_plural VARCHAR(60) NOT NULL, region_singular VARCHAR(60) NOT NULL, region_plural VARCHAR(60) NOT NULL, unit_singular VARCHAR(60) NOT NULL, unit_plural VARCHAR(60) NOT NULL, sort_order INT DEFAULT 0 NOT NULL, is_system_default TINYINT(1) DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE INDEX uniq_terminology_presets_code (code), INDEX idx_terminology_presets_sort (sort_order, label), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB',
                );
            } else {
                $this->addSql(
                    'CREATE TABLE terminology_presets (id VARCHAR(36) NOT NULL, code VARCHAR(64) NOT NULL, label VARCHAR(120) NOT NULL, org_singular VARCHAR(60) NOT NULL, org_plural VARCHAR(60) NOT NULL, region_singular VARCHAR(60) NOT NULL, region_plural VARCHAR(60) NOT NULL, unit_singular VARCHAR(60) NOT NULL, unit_plural VARCHAR(60) NOT NULL, sort_order INTEGER DEFAULT 0 NOT NULL, is_system_default BOOLEAN DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id))',
                );
                $this->addSql('CREATE UNIQUE INDEX uniq_terminology_presets_code ON terminology_presets (code)');
                $this->addSql('CREATE INDEX idx_terminology_presets_sort ON terminology_presets (sort_order, label)');
            }
        }

        /** @var array<string, true> $existingPresetCodes */
        $existingPresetCodes = [];
        if ($presetsExisted) {
            /** @var list<string> $codes */
            $codes = $this->connection->fetchFirstColumn('SELECT code FROM terminology_presets');
            foreach ($codes as $code) {
                $existingPresetCodes[$code] = true;
            }
        }

        foreach (self::SEED_PRESETS as $preset) {
            if (isset($existingPresetCodes[$preset['code']])) {
                continue;
            }

            $this->addSql(
                'INSERT INTO terminology_presets (id, code, label, org_singular, org_plural, region_singular, region_plural, unit_singular, unit_plural, sort_order, is_system_default, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $preset['id'],
                    $preset['code'],
                    $preset['label'],
                    $preset['org_singular'],
                    $preset['org_plural'],
                    $preset['region_singular'],
                    $preset['region_plural'],
                    $preset['unit_singular'],
                    $preset['unit_plural'],
                    $preset['sort_order'],
                    $preset['is_system_default'],
                    $now,
                    $now,
                ],
            );
        }

        $termsExisted = $schema->hasTable('terminology_terms');
        if (!$termsExisted) {
            if ($isMysql) {
                $this->addSql(
                    'CREATE TABLE terminology_terms (id VARCHAR(36) NOT NULL, level SMALLINT NOT NULL, singular VARCHAR(60) NOT NULL, plural VARCHAR(60) NOT NULL, sort_order INT DEFAULT 0 NOT NULL, is_protected TINYINT(1) DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE INDEX uniq_terminology_terms_level_singular (level, singular), INDEX idx_terminology_terms_level_sort (level, sort_order, singular), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB',
                );
            } else {
                $this->addSql(
                    'CREATE TABLE terminology_terms (id VARCHAR(36) NOT NULL, level SMALLINT NOT NULL, singular VARCHAR(60) NOT NULL, plural VARCHAR(60) NOT NULL, sort_order INTEGER DEFAULT 0 NOT NULL, is_protected BOOLEAN DEFAULT 0 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id))',
                );
                $this->addSql('CREATE UNIQUE INDEX uniq_terminology_terms_level_singular ON terminology_terms (level, singular)');
                $this->addSql('CREATE INDEX idx_terminology_terms_level_sort ON terminology_terms (level, sort_order, singular)');
            }
        }

        /** @var array<string, true> $existingTermKeys */
        $existingTermKeys = [];
        if ($termsExisted) {
            /** @var list<array{level: int|string, singular: string}> $rows */
            $rows = $this->connection->fetchAllAssociative('SELECT level, singular FROM terminology_terms');
            foreach ($rows as $row) {
                $existingTermKeys[sprintf('%d|%s', (int) $row['level'], $row['singular'])] = true;
            }
        }

        foreach (self::SEED_TERMS as $term) {
            $key = sprintf('%d|%s', $term['level'], $term['singular']);
            if (isset($existingTermKeys[$key])) {
                continue;
            }

            $this->addSql(
                'INSERT INTO terminology_terms (id, level, singular, plural, sort_order, is_protected, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $term['id'],
                    $term['level'],
                    $term['singular'],
                    $term['plural'],
                    $term['sort_order'],
                    $term['is_protected'],
                    $now,
                    $now,
                ],
            );
        }

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');
            foreach (self::CARRIER_TERM_COLUMNS as $column) {
                if (!$carriersTable->hasColumn($column)) {
                    $this->addSql($isMysql
                        ? sprintf('ALTER TABLE carriers ADD %s VARCHAR(60) DEFAULT NULL', $column)
                        : sprintf('ALTER TABLE carriers ADD COLUMN %s VARCHAR(60) DEFAULT NULL', $column));
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        $platform = $this->connection->getDatabasePlatform();
        $isMysql = $platform instanceof AbstractMySQLPlatform;

        if ($schema->hasTable('carriers')) {
            $carriersTable = $schema->getTable('carriers');
            foreach (array_reverse(self::CARRIER_TERM_COLUMNS) as $column) {
                if ($carriersTable->hasColumn($column)) {
                    $this->addSql($isMysql
                        ? sprintf('ALTER TABLE carriers DROP %s', $column)
                        : sprintf('ALTER TABLE carriers DROP COLUMN %s', $column));
                }
            }
        }

        if ($schema->hasTable('terminology_terms')) {
            $this->addSql('DROP TABLE terminology_terms');
        }

        if ($schema->hasTable('terminology_presets')) {
            $this->addSql('DROP TABLE terminology_presets');
        }
    }
}
