<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Application\Order\Command\ForwardToExternalOutboxHandler;
use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Entity\OutboxMessageStatus;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Integration test demonstrating the double-outbox pattern for downstream ordering.
 *
 * The pipeline:
 *   API → Order + app_outbox (channel=kafka)
 *       → Kafka relay publishes to Redpanda
 *       → Kafka consumer (ForwardToExternalOutboxHandler) writes to channel=external
 *       → External relay sends to External API with per-aggregate blocking
 *
 * This test proves that when the External API fails for one order,
 * that order's subsequent events are held back while other orders proceed.
 */
class ExternalDownstreamOrderingTest extends ApiTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private OutboxRepositoryInterface $outboxRepository;
    private ForwardToExternalOutboxHandler $forwardHandler;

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

        $this->forwardHandler = new ForwardToExternalOutboxHandler($this->outboxRepository);
    }

    /**
     * Full double-outbox scenario:
     *
     * 1. External system sends order events via API
     * 2. Kafka relay publishes all successfully (app_outbox → Kafka)
     * 3. Kafka consumer handler writes to external channel
     * 4. External relay processes — order-A CREATED fails at External API
     * 5. order-A PAID and SENT are held back (same aggregate, blocked)
     * 6. order-B proceeds independently
     * 7. Retry order-A CREATED → succeeds
     * 8. order-A PAID and SENT now processable in correct order
     */
    public function testExternalFailureBlocksAggregateWhileOthersProcess(): void
    {
        // === Stage 1: External system sends events via API ===
        $this->sendOrderEvent('order-A', 'created');
        $this->sendOrderEvent('order-A', 'paid');
        $this->sendOrderEvent('order-A', 'sent');
        $this->sendOrderEvent('order-B', 'created');
        $this->sendOrderEvent('order-B', 'paid');

        // === Stage 2: Kafka relay processes app_outbox (all succeed) ===
        $kafkaMessages = $this->outboxRepository->findProcessable(100, 'kafka');
        $this->assertCount(5, $kafkaMessages);

        // === Stage 3: Forward to external channel ===
        // In production, the Messenger consumer calls ForwardToExternalOutboxHandler.
        // Here we call it directly with the kafka outbox messages,
        // simulating what happens after Redpanda delivers the message.
        foreach ($kafkaMessages as $msg) {
            ($this->forwardHandler)($msg);
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // === Stage 4: External relay — order-A CREATED fails ===
        $this->em->clear();
        $externalMessages = $this->outboxRepository->findProcessable(100, 'external');
        $this->assertCount(5, $externalMessages);

        $orderACreated = $this->findByAggregateAndSequence($externalMessages, 'order-A', 1);
        $orderACreated->markAsFailed('External API returned 503 Service Unavailable');
        $this->em->flush();

        // === Stage 5: Next External relay cycle — order-A blocked ===
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100, 'external');

        $aggregateIds = array_unique(array_map(
            static fn (OutboxMessage $m): string => $m->getAggregateId(),
            $processable,
        ));

        $this->assertNotContains('order-A', $aggregateIds, 'order-A must be blocked in external channel');
        $this->assertContains('order-B', $aggregateIds, 'order-B must proceed in external channel');

        // Process order-B at External successfully
        foreach ($processable as $msg) {
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // === Stage 6: Verify kafka channel is fully processed (independent) ===
        $this->em->clear();
        $kafkaProcessable = $this->outboxRepository->findProcessable(100, 'kafka');
        $this->assertCount(0, $kafkaProcessable, 'kafka channel should have no pending messages');

        // === Stage 7: Retry order-A CREATED at External — succeeds ===
        $this->em->clear();
        $orderACreated = $this->em->find(OutboxMessage::class, $orderACreated->getId());
        $this->assertNotNull($orderACreated);
        $this->assertSame(OutboxMessageStatus::FAILED, $orderACreated->getStatus());

        $orderACreated->markAsProcessed();
        $this->em->flush();

        // === Stage 8: order-A lane unblocked — PAID and SENT processable ===
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100, 'external');

        $this->assertCount(2, $processable);
        $this->assertSame('order-A', $processable[0]->getAggregateId());
        $this->assertSame(2, $processable[0]->getSequence()); // PAID
        $this->assertSame('order-A', $processable[1]->getAggregateId());
        $this->assertSame(3, $processable[1]->getSequence()); // SENT
    }

    /**
     * Verify that channels are fully independent — a failure in the external channel
     * does NOT block the kafka channel for the same aggregate.
     */
    public function testChannelsAreIndependent(): void
    {
        $this->sendOrderEvent('order-X', 'created');
        $this->sendOrderEvent('order-X', 'paid');

        // Kafka channel: all processable
        $kafkaMessages = $this->outboxRepository->findProcessable(100, 'kafka');
        $this->assertCount(2, $kafkaMessages);

        // Kafka relay succeeds, consumer handler writes to external
        foreach ($kafkaMessages as $msg) {
            ($this->forwardHandler)($msg);
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // Fail external seq=1
        $externalMessages = $this->outboxRepository->findProcessable(100, 'external');
        $externalMessages[0]->markAsFailed('External down');
        $this->em->flush();

        // Kafka channel unaffected — no pending messages
        $this->em->clear();
        $this->assertCount(0, $this->outboxRepository->findProcessable(100, 'kafka'));

        // External channel: order-X blocked
        $externalProcessable = $this->outboxRepository->findProcessable(100, 'external');
        $this->assertCount(0, $externalProcessable);
    }

    /**
     * Simulate the full lifecycle: created → paid → sent → delivered
     * with a failure mid-way that eventually resolves.
     */
    public function testFullOrderLifecycleWithMidwayFailure(): void
    {
        // Send full lifecycle
        $this->sendOrderEvent('order-F', 'created');
        $this->sendOrderEvent('order-F', 'paid');
        $this->sendOrderEvent('order-F', 'sent');
        $this->sendOrderEvent('order-F', 'delivered');

        // Kafka relay succeeds, consumer handler writes to external
        $kafkaMessages = $this->outboxRepository->findProcessable(100, 'kafka');
        foreach ($kafkaMessages as $msg) {
            ($this->forwardHandler)($msg);
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // External relay: CREATED succeeds, PAID fails
        $this->em->clear();
        $external = $this->outboxRepository->findProcessable(100, 'external');
        $this->findByAggregateAndSequence($external, 'order-F', 1)->markAsProcessed();
        $this->findByAggregateAndSequence($external, 'order-F', 2)->markAsFailed('External validation error');
        $this->em->flush();

        // SENT and DELIVERED are blocked
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100, 'external');
        $this->assertCount(0, $processable);

        // Retry PAID — succeeds
        $paidMsg = $this->em->createQueryBuilder()
            ->select('m')
            ->from(OutboxMessage::class, 'm')
            ->where('m.aggregateId = :agg')
            ->andWhere('m.sequence = :seq')
            ->andWhere('m.channel = :ch')
            ->setParameter('agg', 'order-F')
            ->setParameter('seq', 2)
            ->setParameter('ch', 'external')
            ->getQuery()
            ->getSingleResult();
        assert($paidMsg instanceof OutboxMessage);
        $paidMsg->markAsProcessed();
        $this->em->flush();

        // SENT and DELIVERED now processable in order
        $this->em->clear();
        $processable = $this->outboxRepository->findProcessable(100, 'external');
        $this->assertCount(2, $processable);

        $statuses = array_map(static function (OutboxMessage $m): string {
            /** @var array{status: string} $p */
            $p = json_decode($m->getPayload(), true, 512, JSON_THROW_ON_ERROR);

            return $p['status'];
        }, $processable);

        $this->assertSame(['sent', 'delivered'], $statuses);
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
