<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shared;

use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Entity\OutboxMessageStatus;
use App\Tests\Unit\Domain\Shared\Repository\InMemoryOutboxRepository;
use PHPUnit\Framework\TestCase;

/**
 * Demonstrates per-aggregate ordering guarantees in the outbox pattern.
 *
 * Key invariant: if a message for aggregate X fails, all subsequent messages
 * for aggregate X are held back until the failure is resolved. Messages for
 * other aggregates proceed independently.
 */
class OutboxAggregateOrderingTest extends TestCase
{
    private InMemoryOutboxRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new InMemoryOutboxRepository();
    }

    public function testAllUnsentMessagesAreProcessableWhenNoneAreFailed(): void
    {
        $this->repository->save(new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('2', 'order-B', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('3', 'order-C', 'Order', 1, 'OrderCreated', '{}'));

        $processable = $this->repository->findProcessable();

        $this->assertCount(3, $processable);
    }

    public function testFailedMessageBlocksSubsequentMessagesForSameAggregate(): void
    {
        // order-A has 3 events in sequence
        $this->repository->save(new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('2', 'order-A', 'Order', 2, 'OrderConfirmed', '{}'));
        $this->repository->save(new OutboxMessage('3', 'order-A', 'Order', 3, 'OrderShipped', '{}'));

        // order-B has 1 event
        $this->repository->save(new OutboxMessage('4', 'order-B', 'Order', 1, 'OrderCreated', '{}'));

        // Simulate: relay picks up order-A seq=1, Mirakl call fails
        $processable = $this->repository->findProcessable();
        $this->assertCount(4, $processable);

        $orderACreated = $this->findById($processable, '1');
        $orderACreated->markAsFailed('Mirakl timeout');
        $this->repository->save($orderACreated);

        // Next relay cycle: order-A is blocked, order-B proceeds
        $processable = $this->repository->findProcessable();
        $this->assertCount(1, $processable);
        $this->assertSame('order-B', $processable[0]->getAggregateId());
        $this->assertSame('OrderCreated', $processable[0]->getType());
    }

    public function testOtherAggregatesNotAffectedByFailure(): void
    {
        $this->repository->save(new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('2', 'order-B', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('3', 'order-C', 'Order', 1, 'OrderCreated', '{}'));

        // Fail order-A
        $orderA = $this->findById($this->repository->all(), '1');
        $orderA->markAsFailed('Service unavailable');
        $this->repository->save($orderA);

        $processable = $this->repository->findProcessable();
        $ids = array_map(static fn (OutboxMessage $m): string => $m->getAggregateId(), $processable);

        $this->assertContains('order-B', $ids);
        $this->assertContains('order-C', $ids);
        $this->assertNotContains('order-A', $ids);
    }

    public function testRetrySuccessUnblocksAggregate(): void
    {
        $this->repository->save(new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('2', 'order-A', 'Order', 2, 'OrderConfirmed', '{}'));

        // Fail seq=1
        $msg = $this->findById($this->repository->all(), '1');
        $msg->markAsFailed('timeout');
        $this->repository->save($msg);

        // order-A is blocked
        $this->assertCount(0, $this->repository->findProcessable());

        // Retry succeeds — mark as processed
        $msg->markAsProcessed();
        $this->repository->save($msg);

        // order-A unblocked, seq=2 is now processable
        $processable = $this->repository->findProcessable();
        $this->assertCount(1, $processable);
        $this->assertSame('OrderConfirmed', $processable[0]->getType());
        $this->assertSame(2, $processable[0]->getSequence());
    }

    public function testDeadMessageBlocksAggregateUntilManualIntervention(): void
    {
        // maxRetries = 2 for quick exhaustion
        $this->repository->save(new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}', maxRetries: 2));
        $this->repository->save(new OutboxMessage('2', 'order-A', 'Order', 2, 'OrderConfirmed', '{}'));

        $msg = $this->findById($this->repository->all(), '1');

        // Fail twice — exhausts retries
        $msg->markAsFailed('attempt 1');
        $msg->markAsFailed('attempt 2');
        $this->repository->save($msg);

        $this->assertSame(OutboxMessageStatus::DEAD, $msg->getStatus());

        // Aggregate is blocked — DEAD status blocks like FAILED
        $this->assertCount(0, $this->repository->findProcessable());

        // Not retryable either
        $this->assertCount(0, $this->repository->findRetryable());
    }

    public function testProcessingOrderRespectSequenceWithinAggregate(): void
    {
        // Insert out of sequence order to verify sorting
        $this->repository->save(new OutboxMessage('3', 'order-A', 'Order', 3, 'OrderShipped', '{}'));
        $this->repository->save(new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('2', 'order-A', 'Order', 2, 'OrderConfirmed', '{}'));

        $processable = $this->repository->findProcessable();

        $this->assertSame(1, $processable[0]->getSequence());
        $this->assertSame(2, $processable[1]->getSequence());
        $this->assertSame(3, $processable[2]->getSequence());
    }

    public function testFullRelayScenarioWithMixedAggregates(): void
    {
        // Two orders, each with 3 events
        $this->repository->save(new OutboxMessage('a1', 'order-A', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('a2', 'order-A', 'Order', 2, 'OrderPaid', '{}'));
        $this->repository->save(new OutboxMessage('a3', 'order-A', 'Order', 3, 'OrderShipped', '{}'));
        $this->repository->save(new OutboxMessage('b1', 'order-B', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('b2', 'order-B', 'Order', 2, 'OrderPaid', '{}'));
        $this->repository->save(new OutboxMessage('b3', 'order-B', 'Order', 3, 'OrderShipped', '{}'));

        // --- Relay cycle 1: process all ---
        $batch = $this->repository->findProcessable();
        $this->assertCount(6, $batch);

        // Simulate: order-A seq=1 succeeds, order-B seq=1 fails
        $this->findById($batch, 'a1')->markAsProcessed();
        $this->findById($batch, 'b1')->markAsFailed('Mirakl 500');

        // Save all
        foreach ($batch as $m) {
            $this->repository->save($m);
        }

        // --- Relay cycle 2 ---
        $batch = $this->repository->findProcessable();

        // order-A: seq=2,3 are processable (seq=1 succeeded)
        // order-B: blocked (seq=1 is FAILED)
        $aggregateIds = array_map(static fn (OutboxMessage $m): string => $m->getAggregateId(), $batch);
        $this->assertNotContains('order-B', $aggregateIds);

        $types = array_map(static fn (OutboxMessage $m): string => $m->getType(), $batch);
        $this->assertContains('OrderPaid', $types);
        $this->assertContains('OrderShipped', $types);

        // Process order-A remaining
        foreach ($batch as $m) {
            $m->markAsProcessed();
            $this->repository->save($m);
        }

        // --- Retry order-B seq=1 ---
        $failedB1 = $this->findById($this->repository->all(), 'b1');
        $failedB1->markAsProcessed();
        $this->repository->save($failedB1);

        // --- Relay cycle 3: order-B unblocked ---
        $batch = $this->repository->findProcessable();
        $this->assertCount(2, $batch);

        $aggregateIds = array_map(static fn (OutboxMessage $m): string => $m->getAggregateId(), $batch);
        $this->assertSame(['order-B', 'order-B'], $aggregateIds);

        $sequences = array_map(static fn (OutboxMessage $m): int => $m->getSequence(), $batch);
        $this->assertSame([2, 3], $sequences);
    }

    /**
     * @param OutboxMessage[] $messages
     */
    private function findById(array $messages, string $id): OutboxMessage
    {
        foreach ($messages as $message) {
            if ($message->getId() === $id) {
                return $message;
            }
        }

        throw new \RuntimeException("Message {$id} not found");
    }
}
