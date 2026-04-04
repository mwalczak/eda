<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260404100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add aggregate ordering to outbox/inbox, create orders table';
    }

    public function up(Schema $schema): void
    {
        // === Rebuild outbox_messages with aggregate ordering ===
        $this->addSql('DROP TABLE IF EXISTS outbox_messages');
        $this->addSql('CREATE TABLE outbox_messages (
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
        $this->addSql('CREATE UNIQUE INDEX uniq_outbox_aggregate_sequence ON outbox_messages (aggregate_id, sequence)');
        $this->addSql('CREATE INDEX idx_outbox_processable ON outbox_messages (status, aggregate_id, sequence)');
        $this->addSql('CREATE INDEX idx_outbox_retryable ON outbox_messages (status, next_retry_at)');
        $this->addSql('CREATE INDEX idx_outbox_aggregate ON outbox_messages (aggregate_id, sequence)');

        // === Rebuild inbox_messages with aggregate ordering ===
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

        // === Create orders table ===
        $this->addSql('CREATE TABLE orders (
            id VARCHAR(255) PRIMARY KEY,
            status VARCHAR(50) NOT NULL,
            version INTEGER NOT NULL
        )');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS orders');

        $this->addSql('DROP TABLE IF EXISTS inbox_messages');
        $this->addSql('CREATE TABLE inbox_messages (
            id VARCHAR(255) PRIMARY KEY,
            occurred_at TIMESTAMP NOT NULL,
            processed_at TIMESTAMP NOT NULL
        )');

        $this->addSql('DROP TABLE IF EXISTS outbox_messages');
        $this->addSql('CREATE TABLE outbox_messages (
            id VARCHAR(36) PRIMARY KEY,
            type VARCHAR(255) NOT NULL,
            payload TEXT NOT NULL,
            occurred_at TIMESTAMP NOT NULL,
            processed_at TIMESTAMP DEFAULT NULL,
            error TEXT DEFAULT NULL
        )');
    }
}
