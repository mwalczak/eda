<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use App\Domain\Shared\Entity\InboxMessage;
use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Entity\OutboxMessageStatus;
use App\Domain\Shared\Repository\InboxRepositoryInterface;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;
use App\Infrastructure\Messenger\Middleware\InboxMiddleware;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * Integration test demonstrating the outbox+inbox pattern for downstream ordering.
 *
 * The pipeline:
 *   API → Order + outbox_messages (Kafka delivery)
 *       → Kafka relay publishes to Redpanda
 *       → Kafka consumer (InboxMiddleware) writes to inbox_messages
 *       → External relay reads inbox and sends to External API with per-aggregate blocking
 *
 * This test proves that when the External API fails for one order,
 * that order's subsequent events are held back while other orders proceed.
 */
class ExternalDownstreamOrderingTest extends ApiTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private OutboxRepositoryInterface $outboxRepository;
    private InboxRepositoryInterface $inboxRepository;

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

        $inboxRepo = $container->get(InboxRepositoryInterface::class);
        assert($inboxRepo instanceof InboxRepositoryInterface);
        $this->inboxRepository = $inboxRepo;
    }

    /**
     * Full outbox+inbox scenario:
     *
     * 1. External system sends order events via API → outbox_messages
     * 2. Kafka relay publishes all successfully (outbox → Kafka)
     * 3. Kafka consumer (InboxMiddleware) writes to inbox_messages
     * 4. External relay processes inbox — order-A CREATED fails at External API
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

        // === Stage 2: Kafka relay processes outbox (all succeed) ===
        $kafkaMessages = $this->outboxRepository->findProcessable(100);
        $this->assertCount(5, $kafkaMessages);

        // === Stage 3: Simulate Kafka consumer → InboxMiddleware writes to inbox ===
        foreach ($kafkaMessages as $msg) {
            $this->simulateKafkaConsumer($msg);
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // === Stage 4: External relay — order-A CREATED fails ===
        $this->em->clear();
        $inboxMessages = $this->inboxRepository->findProcessable(100);
        $this->assertCount(5, $inboxMessages);

        $orderACreated = $this->findByAggregateAndSequence($inboxMessages, 'order-A', 1);
        $orderACreated->markAsFailed('External API returned 503 Service Unavailable');
        $this->em->flush();

        // === Stage 5: Next External relay cycle — order-A blocked ===
        $this->em->clear();
        $processable = $this->inboxRepository->findProcessable(100);

        $aggregateIds = array_unique(array_map(
            static fn (InboxMessage $m): string => $m->getAggregateId(),
            $processable,
        ));

        $this->assertNotContains('order-A', $aggregateIds, 'order-A must be blocked in inbox');
        $this->assertContains('order-B', $aggregateIds, 'order-B must proceed in inbox');

        // Process order-B at External successfully
        foreach ($processable as $msg) {
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // === Stage 6: Verify outbox is fully processed (independent) ===
        $this->em->clear();
        $outboxProcessable = $this->outboxRepository->findProcessable(100);
        $this->assertCount(0, $outboxProcessable, 'outbox should have no pending messages');

        // === Stage 7: Retry order-A CREATED at External — succeeds ===
        $this->em->clear();
        $orderACreated = $this->em->find(InboxMessage::class, $orderACreated->getId());
        $this->assertNotNull($orderACreated);
        $this->assertSame(OutboxMessageStatus::FAILED, $orderACreated->getStatus());

        $orderACreated->markAsProcessed();
        $this->em->flush();

        // === Stage 8: order-A lane unblocked — PAID and SENT processable ===
        $this->em->clear();
        $processable = $this->inboxRepository->findProcessable(100);

        $this->assertCount(2, $processable);
        $this->assertSame('order-A', $processable[0]->getAggregateId());
        $this->assertSame(2, $processable[0]->getSequence()); // PAID
        $this->assertSame('order-A', $processable[1]->getAggregateId());
        $this->assertSame(3, $processable[1]->getSequence()); // SENT
    }

    /**
     * Verify that outbox and inbox are fully independent — a failure in the inbox
     * does NOT block the outbox for the same aggregate.
     */
    public function testOutboxAndInboxAreIndependent(): void
    {
        $this->sendOrderEvent('order-X', 'created');
        $this->sendOrderEvent('order-X', 'paid');

        // Outbox: all processable
        $kafkaMessages = $this->outboxRepository->findProcessable(100);
        $this->assertCount(2, $kafkaMessages);

        // Kafka relay succeeds, InboxMiddleware writes to inbox
        foreach ($kafkaMessages as $msg) {
            $this->simulateKafkaConsumer($msg);
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // Fail inbox seq=1
        $inboxMessages = $this->inboxRepository->findProcessable(100);
        $inboxMessages[0]->markAsFailed('External down');
        $this->em->flush();

        // Outbox unaffected — no pending messages
        $this->em->clear();
        $this->assertCount(0, $this->outboxRepository->findProcessable(100));

        // Inbox: order-X blocked
        $inboxProcessable = $this->inboxRepository->findProcessable(100);
        $this->assertCount(0, $inboxProcessable);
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

        // Kafka relay succeeds, InboxMiddleware writes to inbox
        $kafkaMessages = $this->outboxRepository->findProcessable(100);
        foreach ($kafkaMessages as $msg) {
            $this->simulateKafkaConsumer($msg);
            $msg->markAsProcessed();
        }
        $this->em->flush();

        // External relay: CREATED succeeds, PAID fails
        $this->em->clear();
        $inbox = $this->inboxRepository->findProcessable(100);
        $this->findByAggregateAndSequence($inbox, 'order-F', 1)->markAsProcessed();
        $this->findByAggregateAndSequence($inbox, 'order-F', 2)->markAsFailed('External validation error');
        $this->em->flush();

        // SENT and DELIVERED are blocked
        $this->em->clear();
        $processable = $this->inboxRepository->findProcessable(100);
        $this->assertCount(0, $processable);

        // Retry PAID — succeeds
        $paidMsg = $this->em->createQueryBuilder()
            ->select('m')
            ->from(InboxMessage::class, 'm')
            ->where('m.aggregateId = :agg')
            ->andWhere('m.sequence = :seq')
            ->setParameter('agg', 'order-F')
            ->setParameter('seq', 2)
            ->getQuery()
            ->getSingleResult();
        assert($paidMsg instanceof InboxMessage);
        $paidMsg->markAsProcessed();
        $this->em->flush();

        // SENT and DELIVERED now processable in order
        $this->em->clear();
        $processable = $this->inboxRepository->findProcessable(100);
        $this->assertCount(2, $processable);

        $statuses = array_map(static function (InboxMessage $m): string {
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
     * Simulates the Kafka consumer receiving an OutboxMessage and the
     * InboxMiddleware writing it to the inbox_messages table.
     */
    private function simulateKafkaConsumer(OutboxMessage $outboxMessage): void
    {
        $inboxMessage = new InboxMessage(
            id: $outboxMessage->getMessageId(),
            aggregateId: $outboxMessage->getAggregateId(),
            aggregateType: $outboxMessage->getAggregateType(),
            sequence: $outboxMessage->getSequence(),
            type: $outboxMessage->getType(),
            payload: $outboxMessage->getPayload(),
        );

        $this->inboxRepository->save($inboxMessage);
    }

    /**
     * @param InboxMessage[] $messages
     */
    private function findByAggregateAndSequence(array $messages, string $aggregateId, int $sequence): InboxMessage
    {
        foreach ($messages as $message) {
            if ($message->getAggregateId() === $aggregateId && $message->getSequence() === $sequence) {
                return $message;
            }
        }

        throw new \RuntimeException("Message not found: {$aggregateId} seq={$sequence}");
    }
}
