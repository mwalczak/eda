<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260403120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add per-aggregate ordering and retry support to outbox_messages';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE outbox_messages ADD COLUMN aggregate_id VARCHAR(255) NOT NULL DEFAULT \'\'');
        $this->addSql('ALTER TABLE outbox_messages ADD COLUMN aggregate_type VARCHAR(100) NOT NULL DEFAULT \'\'');
        $this->addSql('ALTER TABLE outbox_messages ADD COLUMN sequence INTEGER NOT NULL DEFAULT 0');
        $this->addSql("ALTER TABLE outbox_messages ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'unsent'");
        $this->addSql('ALTER TABLE outbox_messages ADD COLUMN retry_count INTEGER NOT NULL DEFAULT 0');
        $this->addSql('ALTER TABLE outbox_messages ADD COLUMN max_retries INTEGER NOT NULL DEFAULT 5');
        $this->addSql('ALTER TABLE outbox_messages ADD COLUMN next_retry_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');

        // Backfill existing rows
        $this->addSql("UPDATE outbox_messages SET status = 'processed' WHERE processed_at IS NOT NULL");
        $this->addSql("UPDATE outbox_messages SET status = 'failed' WHERE error IS NOT NULL AND processed_at IS NULL");
        $this->addSql("UPDATE outbox_messages SET aggregate_id = id WHERE aggregate_id = ''");

        // Remove defaults used for migration
        $this->addSql('ALTER TABLE outbox_messages ALTER COLUMN aggregate_id DROP DEFAULT');
        $this->addSql('ALTER TABLE outbox_messages ALTER COLUMN aggregate_type DROP DEFAULT');
        $this->addSql('ALTER TABLE outbox_messages ALTER COLUMN sequence DROP DEFAULT');
        $this->addSql('ALTER TABLE outbox_messages ALTER COLUMN status DROP DEFAULT');

        // Indexes for the per-aggregate blocking query
        $this->addSql('CREATE INDEX idx_outbox_processable ON outbox_messages (status, aggregate_id, sequence)');
        $this->addSql('CREATE INDEX idx_outbox_retryable ON outbox_messages (status, next_retry_at)');
        $this->addSql('CREATE INDEX idx_outbox_aggregate ON outbox_messages (aggregate_id, sequence)');
        $this->addSql('CREATE UNIQUE INDEX uniq_aggregate_sequence ON outbox_messages (aggregate_id, sequence)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS uniq_aggregate_sequence');
        $this->addSql('DROP INDEX IF EXISTS idx_outbox_aggregate');
        $this->addSql('DROP INDEX IF EXISTS idx_outbox_retryable');
        $this->addSql('DROP INDEX IF EXISTS idx_outbox_processable');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN IF EXISTS next_retry_at');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN IF EXISTS max_retries');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN IF EXISTS retry_count');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN IF EXISTS status');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN IF EXISTS sequence');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN IF EXISTS aggregate_type');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN IF EXISTS aggregate_id');
    }
}
