<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260403140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add channel column to outbox_messages for multi-stage outbox pattern';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE outbox_messages ADD COLUMN channel VARCHAR(50) NOT NULL DEFAULT 'kafka'");
        $this->addSql('ALTER TABLE outbox_messages ALTER COLUMN channel DROP DEFAULT');

        // Replace the old unique constraint with one that includes channel
        $this->addSql('DROP INDEX IF EXISTS uniq_aggregate_sequence');
        $this->addSql('CREATE UNIQUE INDEX uniq_aggregate_sequence_channel ON outbox_messages (aggregate_id, sequence, channel)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS uniq_aggregate_sequence_channel');
        $this->addSql('CREATE UNIQUE INDEX uniq_aggregate_sequence ON outbox_messages (aggregate_id, sequence)');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN IF EXISTS channel');
    }
}
