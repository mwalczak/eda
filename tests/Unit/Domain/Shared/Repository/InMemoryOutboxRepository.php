<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shared\Repository;

use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Entity\OutboxMessageStatus;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;

/**
 * In-memory implementation of OutboxRepositoryInterface for testing.
 * Mirrors the per-aggregate blocking logic of the SQL queries.
 */
class InMemoryOutboxRepository implements OutboxRepositoryInterface
{
    /** @var array<string, OutboxMessage> */
    private array $messages = [];

    public function save(OutboxMessage $message): void
    {
        $this->messages[$message->getId()] = $message;
    }

    /**
     * @return OutboxMessage[]
     */
    public function findProcessable(int $limit = 10, string $channel = 'kafka'): array
    {
        $blockedAggregates = $this->findBlockedAggregateIds($channel);

        $processable = array_filter(
            $this->messages,
            static fn (OutboxMessage $m): bool => $m->getStatus() === OutboxMessageStatus::UNSENT
                && $m->getChannel() === $channel
                && !in_array($m->getAggregateId(), $blockedAggregates, true),
        );

        usort(
            $processable,
            static fn (OutboxMessage $a, OutboxMessage $b): int => $a->getSequence() <=> $b->getSequence(),
        );

        return array_slice($processable, 0, $limit);
    }

    /**
     * @return OutboxMessage[]
     */
    public function findRetryable(int $limit = 10, string $channel = 'kafka'): array
    {
        $now = new \DateTimeImmutable();

        $retryable = array_filter(
            $this->messages,
            static fn (OutboxMessage $m): bool => $m->getStatus() === OutboxMessageStatus::FAILED
                && $m->getChannel() === $channel
                && $m->getRetryCount() < $m->getMaxRetries()
                && $m->getNextRetryAt() !== null
                && $m->getNextRetryAt() <= $now,
        );

        usort(
            $retryable,
            static fn (OutboxMessage $a, OutboxMessage $b): int => $a->getSequence() <=> $b->getSequence(),
        );

        return array_slice($retryable, 0, $limit);
    }

    /**
     * @return string[]
     */
    private function findBlockedAggregateIds(string $channel): array
    {
        $blocked = [];
        foreach ($this->messages as $message) {
            if ($message->isBlocking() && $message->getChannel() === $channel) {
                $blocked[] = $message->getAggregateId();
            }
        }

        return array_unique($blocked);
    }

    /**
     * @return OutboxMessage[]
     */
    public function all(): array
    {
        return array_values($this->messages);
    }
}
