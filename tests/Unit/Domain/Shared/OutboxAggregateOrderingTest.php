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
        $this->repository->save(new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('2', 'order-A', 'Order', 2, 'OrderConfirmed', '{}'));
        $this->repository->save(new OutboxMessage('3', 'order-A', 'Order', 3, 'OrderShipped', '{}'));
        $this->repository->save(new OutboxMessage('4', 'order-B', 'Order', 1, 'OrderCreated', '{}'));

        $processable = $this->repository->findProcessable();
        $this->assertCount(4, $processable);

        $orderACreated = $this->findById($processable, '1');
        $orderACreated->markAsFailed('timeout');
        $this->repository->save($orderACreated);

        $processable = $this->repository->findProcessable();
        $this->assertCount(1, $processable);
        $this->assertSame('order-B', $processable[0]->getAggregateId());
    }

    public function testOtherAggregatesNotAffectedByFailure(): void
    {
        $this->repository->save(new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('2', 'order-B', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('3', 'order-C', 'Order', 1, 'OrderCreated', '{}'));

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

        $msg = $this->findById($this->repository->all(), '1');
        $msg->markAsFailed('timeout');
        $this->repository->save($msg);

        $this->assertCount(0, $this->repository->findProcessable());

        $msg->markAsProcessed();
        $this->repository->save($msg);

        $processable = $this->repository->findProcessable();
        $this->assertCount(1, $processable);
        $this->assertSame('OrderConfirmed', $processable[0]->getType());
        $this->assertSame(2, $processable[0]->getSequence());
    }

    public function testDeadMessageBlocksAggregateUntilManualIntervention(): void
    {
        $this->repository->save(new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}', maxRetries: 2));
        $this->repository->save(new OutboxMessage('2', 'order-A', 'Order', 2, 'OrderConfirmed', '{}'));

        $msg = $this->findById($this->repository->all(), '1');

        $msg->markAsFailed('attempt 1');
        $msg->markAsFailed('attempt 2');
        $this->repository->save($msg);

        $this->assertSame(OutboxMessageStatus::DEAD, $msg->getStatus());
        $this->assertCount(0, $this->repository->findProcessable());
        $this->assertCount(0, $this->repository->findRetryable());
    }

    public function testProcessingOrderRespectsSequenceWithinAggregate(): void
    {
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
        $this->repository->save(new OutboxMessage('a1', 'order-A', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('a2', 'order-A', 'Order', 2, 'OrderPaid', '{}'));
        $this->repository->save(new OutboxMessage('a3', 'order-A', 'Order', 3, 'OrderShipped', '{}'));
        $this->repository->save(new OutboxMessage('b1', 'order-B', 'Order', 1, 'OrderCreated', '{}'));
        $this->repository->save(new OutboxMessage('b2', 'order-B', 'Order', 2, 'OrderPaid', '{}'));
        $this->repository->save(new OutboxMessage('b3', 'order-B', 'Order', 3, 'OrderShipped', '{}'));

        // Relay cycle 1: process all
        $batch = $this->repository->findProcessable();
        $this->assertCount(6, $batch);

        // order-A seq=1 succeeds, order-B seq=1 fails
        $this->findById($batch, 'a1')->markAsProcessed();
        $this->findById($batch, 'b1')->markAsFailed('500');

        foreach ($batch as $m) {
            $this->repository->save($m);
        }

        // Relay cycle 2: order-A proceeds, order-B blocked
        $batch = $this->repository->findProcessable();

        $aggregateIds = array_map(static fn (OutboxMessage $m): string => $m->getAggregateId(), $batch);
        $this->assertNotContains('order-B', $aggregateIds);
        $this->assertContains('order-A', $aggregateIds);

        foreach ($batch as $m) {
            $m->markAsProcessed();
            $this->repository->save($m);
        }

        // Retry order-B seq=1
        $failedB1 = $this->findById($this->repository->all(), 'b1');
        $failedB1->markAsProcessed();
        $this->repository->save($failedB1);

        // Relay cycle 3: order-B unblocked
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
