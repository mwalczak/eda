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
 * Integration tests for the outbox pattern with per-aggregate ordering.
 * Tests the API → Order + outbox_messages flow.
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

        $messages = $this->outboxRepository->findProcessable(100);

        $this->assertCount(2, $messages);
        $this->assertSame(OutboxMessageStatus::UNSENT, $messages[0]->getStatus());
    }

    public function testOrderEntityIsCreatedAndUpdated(): void
    {
        $this->sendOrderEvent('order-2', 'created');
        $this->sendOrderEvent('order-2', 'paid');

        $order = $this->em->find(Order::class, 'order-2');

        $this->assertNotNull($order);
        $this->assertSame(OrderStatus::PAID, $order->getStatus());
        $this->assertSame(2, $order->getVersion());
    }

    public function testFailedMessageBlocksAggregateWhileOtherAggregatesProceed(): void
    {
        $this->sendOrderEvent('order-A', 'created');
        $this->sendOrderEvent('order-A', 'paid');
        $this->sendOrderEvent('order-B', 'created');

        $processable = $this->outboxRepository->findProcessable(100);
        $this->assertCount(3, $processable);

        // Fail order-A seq=1
        $orderACreated = $this->findByAggregateAndSequence($processable, 'order-A', 1);
        $orderACreated->markAsFailed('Kafka unavailable');
        $this->em->flush();

        // Next cycle: order-A blocked, order-B proceeds
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100);

        $aggregateIds = array_map(
            static fn (OutboxMessage $m): string => $m->getAggregateId(),
            $processable,
        );

        $this->assertNotContains('order-A', $aggregateIds);
        $this->assertContains('order-B', $aggregateIds);
    }

    public function testDeadMessageBlocksAggregateIndefinitely(): void
    {
        $this->sendOrderEvent('order-D', 'created');
        $this->sendOrderEvent('order-D', 'paid');

        $processable = $this->outboxRepository->findProcessable(100);
        $msg = $this->findByAggregateAndSequence($processable, 'order-D', 1);

        // Exhaust retries
        for ($i = 0; $i < 5; $i++) {
            $msg->markAsFailed("attempt {$i}");
        }
        $this->em->flush();

        $this->assertSame(OutboxMessageStatus::DEAD, $msg->getStatus());

        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100);

        $aggregateIds = array_map(
            static fn (OutboxMessage $m): string => $m->getAggregateId(),
            $processable,
        );

        $this->assertNotContains('order-D', $aggregateIds);
    }

    public function testMultipleAggregatesWithInterleavedFailuresPreserveOrder(): void
    {
        $this->sendOrderEvent('order-X', 'created');
        $this->sendOrderEvent('order-X', 'paid');
        $this->sendOrderEvent('order-X', 'sent');
        $this->sendOrderEvent('order-Y', 'created');
        $this->sendOrderEvent('order-Y', 'paid');

        $processable = $this->outboxRepository->findProcessable(100);
        $this->assertCount(5, $processable);

        // Fail order-X seq=1
        $this->findByAggregateAndSequence($processable, 'order-X', 1)->markAsFailed('err');
        $this->em->flush();

        // order-Y proceeds, order-X blocked
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100);
        $this->assertCount(2, $processable);

        foreach ($processable as $msg) {
            $this->assertSame('order-Y', $msg->getAggregateId());
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // Retry order-X seq=1
        $this->em->clear();
        $orderXCreated = $this->em->createQueryBuilder()
            ->select('m')
            ->from(OutboxMessage::class, 'm')
            ->where('m.aggregateId = :agg')
            ->andWhere('m.sequence = :seq')
            ->setParameter('agg', 'order-X')
            ->setParameter('seq', 1)
            ->getQuery()
            ->getSingleResult();
        assert($orderXCreated instanceof OutboxMessage);
        $orderXCreated->markAsProcessed();
        $this->em->flush();

        // order-X unblocked
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100);
        $this->assertCount(2, $processable);

        $sequences = array_map(static fn (OutboxMessage $m): int => $m->getSequence(), $processable);
        $this->assertSame([2, 3], $sequences);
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
