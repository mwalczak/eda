<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Domain\Order\Entity\Order;
use App\Domain\Order\Entity\OrderStatus;
use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Entity\OutboxMessageStatus;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Integration test demonstrating per-aggregate ordering guarantees.
 *
 * Scenario:
 *   - External system sends order status events via API
 *   - Events are written to the outbox in the same transaction as the order update
 *   - Outbox relay processes events, some fail (simulating downstream system errors)
 *   - Failed aggregate's lane is blocked — subsequent events for that order are held
 *   - Other orders proceed independently
 *   - After retry success, blocked lane resumes in correct order
 */
class OrderEventOutboxOrderingTest extends ApiTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private OutboxRepositoryInterface $outboxRepository;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();

        $em = $container->get(EntityManagerInterface::class);
        assert($em instanceof EntityManagerInterface);
        $this->em = $em;

        $outboxRepo = $container->get(OutboxRepositoryInterface::class);
        assert($outboxRepo instanceof OutboxRepositoryInterface);
        $this->outboxRepository = $outboxRepo;
    }

    public function testEventsAreWrittenToOutboxWhenOrderStatusIsUpdated(): void
    {
        $this->sendOrderEvent('order-1', 'created');
        $this->sendOrderEvent('order-1', 'paid');

        $processable = $this->outboxRepository->findProcessable(100);

        $this->assertCount(2, $processable);
        $this->assertSame(1, $processable[0]->getSequence());
        $this->assertSame(2, $processable[1]->getSequence());
    }

    public function testOrderEntityIsCreatedAndUpdated(): void
    {
        $this->sendOrderEvent('order-2', 'created');
        $this->sendOrderEvent('order-2', 'paid');

        $this->em->clear();
        $order = $this->em->find(Order::class, 'order-2');

        $this->assertNotNull($order);
        $this->assertSame(OrderStatus::PAID, $order->getStatus());
        $this->assertSame(2, $order->getVersion());
    }

    /**
     * Main scenario: two orders, one fails at processing, ordering is preserved.
     *
     * Timeline:
     *   1. External system sends: order-A CREATED, PAID, SENT + order-B CREATED, PAID
     *   2. Relay cycle 1: picks up all 5. order-A CREATED fails (Mirakl down for this order)
     *   3. Relay cycle 2: order-A lane is blocked. order-B proceeds (CREATED, PAID)
     *   4. Retry: order-A CREATED succeeds
     *   5. Relay cycle 3: order-A PAID and SENT now processable, in correct order
     */
    public function testFailedMessageBlocksAggregateWhileOtherAggregatesProceed(): void
    {
        // Step 1: External system sends events via API
        $this->sendOrderEvent('order-A', 'created');
        $this->sendOrderEvent('order-A', 'paid');
        $this->sendOrderEvent('order-A', 'sent');
        $this->sendOrderEvent('order-B', 'created');
        $this->sendOrderEvent('order-B', 'paid');

        // Step 2: Relay picks up all 5 messages
        $all = $this->outboxRepository->findProcessable(100);
        $this->assertCount(5, $all);

        // Simulate: order-A seq=1 (CREATED) fails at downstream processing
        $orderACreated = $this->findByAggregateAndSequence($all, 'order-A', 1);
        $orderACreated->markAsFailed('Mirakl returned 500 for order-A');
        $this->em->flush();

        // Step 3: Next relay cycle — order-A is blocked, order-B proceeds
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100);

        $aggregateIds = array_unique(array_map(
            static fn (OutboxMessage $m): string => $m->getAggregateId(),
            $processable,
        ));

        $this->assertNotContains('order-A', $aggregateIds, 'order-A must be blocked');
        $this->assertContains('order-B', $aggregateIds, 'order-B must proceed');

        // Process order-B successfully
        foreach ($processable as $msg) {
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // Step 4: Retry order-A CREATED — succeeds this time
        $this->em->clear();
        $orderACreated = $this->em->find(OutboxMessage::class, $orderACreated->getId());
        $this->assertNotNull($orderACreated);
        $this->assertSame(OutboxMessageStatus::FAILED, $orderACreated->getStatus());

        $orderACreated->markAsProcessed();
        $this->em->flush();

        // Step 5: order-A lane unblocked — PAID and SENT are now processable
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100);

        $this->assertCount(2, $processable);

        // Verify correct order: PAID (seq=2) before SENT (seq=3)
        $this->assertSame('order-A', $processable[0]->getAggregateId());
        $this->assertSame(2, $processable[0]->getSequence());
        $this->assertSame('order-A', $processable[1]->getAggregateId());
        $this->assertSame(3, $processable[1]->getSequence());
    }

    public function testDeadMessageBlocksAggregateIndefinitely(): void
    {
        $this->sendOrderEvent('order-C', 'created');
        $this->sendOrderEvent('order-C', 'paid');
        $this->sendOrderEvent('order-D', 'created');

        $all = $this->outboxRepository->findProcessable(100);
        $orderCCreated = $this->findByAggregateAndSequence($all, 'order-C', 1);

        // Exhaust retries (maxRetries = 5 by default)
        for ($i = 0; $i < 5; $i++) {
            $orderCCreated->markAsFailed("attempt {$i}");
        }
        $this->em->flush();

        $this->assertSame(OutboxMessageStatus::DEAD, $orderCCreated->getStatus());

        // order-C is permanently blocked, order-D proceeds
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100);

        $aggregateIds = array_map(
            static fn (OutboxMessage $m): string => $m->getAggregateId(),
            $processable,
        );

        $this->assertNotContains('order-C', $aggregateIds);
        $this->assertContains('order-D', $aggregateIds);
    }

    public function testMultipleAggregatesWithInterleavedFailuresPreserveOrder(): void
    {
        // 3 orders, each with full lifecycle
        foreach (['order-X', 'order-Y', 'order-Z'] as $orderId) {
            $this->sendOrderEvent($orderId, 'created');
            $this->sendOrderEvent($orderId, 'paid');
            $this->sendOrderEvent($orderId, 'sent');
            $this->sendOrderEvent($orderId, 'delivered');
        }

        $all = $this->outboxRepository->findProcessable(100);
        $this->assertCount(12, $all);

        // Process seq=1 for all: X succeeds, Y fails, Z succeeds
        $this->findByAggregateAndSequence($all, 'order-X', 1)->markAsProcessed();
        $this->findByAggregateAndSequence($all, 'order-Y', 1)->markAsFailed('Y downstream error');
        $this->findByAggregateAndSequence($all, 'order-Z', 1)->markAsProcessed();
        $this->em->flush();

        // Next cycle: X and Z proceed, Y is blocked
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100);

        $aggregateIds = array_unique(array_map(
            static fn (OutboxMessage $m): string => $m->getAggregateId(),
            $processable,
        ));

        $this->assertContains('order-X', $aggregateIds);
        $this->assertContains('order-Z', $aggregateIds);
        $this->assertNotContains('order-Y', $aggregateIds);

        // Process remaining X and Z
        foreach ($processable as $msg) {
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // Retry Y seq=1
        $this->em->clear();
        $yCreated = $this->em->createQueryBuilder()
            ->select('m')
            ->from(OutboxMessage::class, 'm')
            ->where('m.aggregateId = :agg')
            ->andWhere('m.sequence = :seq')
            ->setParameter('agg', 'order-Y')
            ->setParameter('seq', 1)
            ->getQuery()
            ->getSingleResult();
        assert($yCreated instanceof OutboxMessage);

        $yCreated->markAsProcessed();
        $this->em->flush();

        // Y lane unblocked — remaining 3 events processable in order
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100);

        $this->assertCount(3, $processable);
        $sequences = array_map(static fn (OutboxMessage $m): int => $m->getSequence(), $processable);
        $this->assertSame([2, 3, 4], $sequences);

        foreach ($processable as $msg) {
            $this->assertSame('order-Y', $msg->getAggregateId());
        }
    }

    private function sendOrderEvent(string $orderId, string $status): void
    {
        $this->client->request(
            'POST',
            '/api/order-events',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode(['order_id' => $orderId, 'status' => $status], JSON_THROW_ON_ERROR),
        );

        $this->assertSame(202, $this->client->getResponse()->getStatusCode());
    }

    /**
     * @param OutboxMessage[] $messages
     */
    private function findByAggregateAndSequence(array $messages, string $aggregateId, int $sequence): OutboxMessage
    {
        foreach ($messages as $message) {
            if ($message->getAggregateId() === $aggregateId && $message->getSequence() === $sequence) {
                return $message;
            }
        }

        throw new \RuntimeException("Message not found: {$aggregateId} seq={$sequence}");
    }
}
