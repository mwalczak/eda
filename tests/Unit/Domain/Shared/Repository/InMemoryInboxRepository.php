<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shared\Repository;

use App\Domain\Shared\Entity\InboxMessage;
use App\Domain\Shared\Entity\OutboxMessageStatus;
use App\Domain\Shared\Repository\InboxRepositoryInterface;

/**
 * In-memory implementation of InboxRepositoryInterface for testing.
 * Mirrors the per-aggregate blocking logic of the SQL queries.
 */
class InMemoryInboxRepository implements InboxRepositoryInterface
{
    /** @var array<string, InboxMessage> */
    private array $messages = [];

    public function save(InboxMessage $message): void
    {
        $this->messages[$message->getId()] = $message;
    }

    public function exists(string $id): bool
    {
        return isset($this->messages[$id]);
    }

    /**
     * @return InboxMessage[]
     */
    public function findProcessable(int $limit = 10): array
    {
        $blockedAggregates = $this->findBlockedAggregateIds();

        $processable = array_filter(
            $this->messages,
            static fn (InboxMessage $m): bool => $m->getStatus() === OutboxMessageStatus::UNSENT
                && !in_array($m->getAggregateId(), $blockedAggregates, true),
        );

        usort(
            $processable,
            static fn (InboxMessage $a, InboxMessage $b): int => $a->getSequence() <=> $b->getSequence(),
        );

        return array_slice($processable, 0, $limit);
    }

    /**
     * @return InboxMessage[]
     */
    public function findRetryable(int $limit = 10): array
    {
        $now = new \DateTimeImmutable();

        $retryable = array_filter(
            $this->messages,
            static fn (InboxMessage $m): bool => $m->getStatus() === OutboxMessageStatus::FAILED
                && $m->getRetryCount() < $m->getMaxRetries()
                && $m->getNextRetryAt() !== null
                && $m->getNextRetryAt() <= $now,
        );

        usort(
            $retryable,
            static fn (InboxMessage $a, InboxMessage $b): int => $a->getSequence() <=> $b->getSequence(),
        );

        return array_slice($retryable, 0, $limit);
    }

    /**
     * @return string[]
     */
    private function findBlockedAggregateIds(): array
    {
        $blocked = [];
        foreach ($this->messages as $message) {
            if ($message->isBlocking()) {
                $blocked[] = $message->getAggregateId();
            }
        }

        return array_unique($blocked);
    }

    /**
     * @return InboxMessage[]
     */
    public function all(): array
    {
        return array_values($this->messages);
    }
}
