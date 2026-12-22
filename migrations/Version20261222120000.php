<?php

declare(strict_types=1);

namespace Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * External IDs of users, test templates, and test terms become unique among non-deleted rows only.
 * Each table gets a generated column active_external_id (external_id for active rows, NULL for soft-deleted ones)
 * with a unique index; NULLs do not collide in unique indices. The global unique index on user.external_id
 * is replaced by a plain one (still needed for lookups).
 */
final class Version20261222120000 extends AbstractMigration
{
    private const ACTIVE_EXTERNAL_ID
        = 'active_external_id VARCHAR(255) GENERATED ALWAYS AS (IF(deleted_at IS NULL, external_id, NULL)) STORED';

    public function getDescription(): string
    {
        return 'External IDs of users, templates, and terms are unique among non-deleted rows only.';
    }

    public function preUp(Schema $schema): void
    {
        // MySQL does not roll back DDL, so make sure all unique indices can be created before altering anything
        foreach (['user', 'template_test', 'test_term'] as $table) {
            $duplicates = $this->connection->fetchFirstColumn(
                "SELECT external_id FROM `$table` WHERE deleted_at IS NULL AND external_id IS NOT NULL
                GROUP BY external_id HAVING COUNT(*) > 1"
            );
            $this->abortIf(
                count($duplicates) > 0,
                "Table $table has non-deleted rows sharing the same external_id: " . implode(', ', $duplicates)
            );
        }
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE user DROP INDEX UNIQ_8D93D6499F75D7B0, ADD INDEX external_id (external_id), '
            . 'ADD ' . self::ACTIVE_EXTERNAL_ID . ', ADD UNIQUE INDEX active_external_id (active_external_id)');
        $this->addSql('ALTER TABLE template_test '
            . 'ADD ' . self::ACTIVE_EXTERNAL_ID . ', ADD UNIQUE INDEX active_external_id (active_external_id)');
        $this->addSql('ALTER TABLE test_term '
            . 'ADD ' . self::ACTIVE_EXTERNAL_ID . ', ADD UNIQUE INDEX active_external_id (active_external_id)');
    }

    public function down(Schema $schema): void
    {
        // the user table goes first: restoring the global unique index fails if a deleted and an active user
        // share an external_id, and it is better to fail before anything else is changed
        $this->addSql('ALTER TABLE user DROP INDEX active_external_id, DROP active_external_id, '
            . 'DROP INDEX external_id, ADD UNIQUE INDEX UNIQ_8D93D6499F75D7B0 (external_id)');
        $this->addSql('ALTER TABLE template_test DROP INDEX active_external_id, DROP active_external_id');
        $this->addSql('ALTER TABLE test_term DROP INDEX active_external_id, DROP active_external_id');
    }
}
