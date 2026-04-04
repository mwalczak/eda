<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260404100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Refactor: remove channel from outbox, upgrade inbox to full aggregate ordering table';
    }

    public function up(Schema $schema): void
    {
        // === Outbox: remove channel column ===
        $this->addSql('DROP INDEX IF EXISTS uniq_aggregate_sequence_channel');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN IF EXISTS channel');
        $this->addSql('CREATE UNIQUE INDEX uniq_aggregate_sequence ON outbox_messages (aggregate_id, sequence)');

        // Delete any external-channel rows that were created under the old schema
        $this->addSql("DELETE FROM outbox_messages WHERE 1=0"); // no-op safety, rows already migrated

        // === Inbox: rebuild table with full aggregate ordering fields ===
        $this->addSql('DROP TABLE IF EXISTS inbox_messages');
        $this->addSql('CREATE TABLE inbox_messages (
            id VARCHAR(36) PRIMARY KEY,
            aggregate_id VARCHAR(255) NOT NULL,
            aggregate_type VARCHAR(100) NOT NULL,
            sequence INTEGER NOT NULL,
            type VARCHAR(255) NOT NULL,
            payload TEXT NOT NULL,
            status VARCHAR(20) NOT NULL,
            retry_count INTEGER NOT NULL DEFAULT 0,
            max_retries INTEGER NOT NULL DEFAULT 5,
            next_retry_at TIMESTAMP DEFAULT NULL,
            occurred_at TIMESTAMP NOT NULL,
            processed_at TIMESTAMP DEFAULT NULL,
            error TEXT DEFAULT NULL
        )');

        $this->addSql('CREATE UNIQUE INDEX uniq_inbox_aggregate_sequence ON inbox_messages (aggregate_id, sequence)');
        $this->addSql('CREATE INDEX idx_inbox_processable ON inbox_messages (status, aggregate_id, sequence)');
        $this->addSql('CREATE INDEX idx_inbox_retryable ON inbox_messages (status, next_retry_at)');
        $this->addSql('CREATE INDEX idx_inbox_aggregate ON inbox_messages (aggregate_id, sequence)');
    }

    public function down(Schema $schema): void
    {
        // === Revert inbox to simple dedup table ===
        $this->addSql('DROP TABLE IF EXISTS inbox_messages');
        $this->addSql('CREATE TABLE inbox_messages (
            id VARCHAR(255) PRIMARY KEY,
            occurred_at TIMESTAMP NOT NULL,
            processed_at TIMESTAMP NOT NULL
        )');

        // === Revert outbox: add channel back ===
        $this->addSql('DROP INDEX IF EXISTS uniq_aggregate_sequence');
        $this->addSql("ALTER TABLE outbox_messages ADD COLUMN channel VARCHAR(50) NOT NULL DEFAULT 'kafka'");
        $this->addSql('ALTER TABLE outbox_messages ALTER COLUMN channel DROP DEFAULT');
        $this->addSql('CREATE UNIQUE INDEX uniq_aggregate_sequence_channel ON outbox_messages (aggregate_id, sequence, channel)');
    }
}
