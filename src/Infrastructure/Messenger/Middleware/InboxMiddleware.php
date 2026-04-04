<?php

declare(strict_types=1);

namespace App\Infrastructure\Messenger\Middleware;

use App\Domain\Shared\Entity\InboxMessage;
use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Repository\InboxRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Inbox middleware that serves dual purpose:
 * 1. Deduplication — skips messages already recorded in the inbox
 * 2. External delivery queue — writes the full message to inbox_messages
 *    with aggregate ordering fields, for the external relay to pick up
 *
 * The middleware does NOT call downstream handlers. The external relay
 * command reads from the inbox and sends to external APIs.
 */
final class InboxMiddleware implements MiddlewareInterface
{
    public function __construct(
        private readonly InboxRepositoryInterface $inboxRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();

        // Only apply inbox logic on the consumer side (received messages)
        // and only for OutboxMessage instances (which carry aggregate data)
        if (
            !$envelope->last(ReceivedStamp::class)
            || !$message instanceof OutboxMessage
        ) {
            return $stack->next()->handle($envelope, $stack);
        }

        $messageId = $message->getMessageId();

        if ($this->inboxRepository->exists($messageId)) {
            $this->logger->info('Inbox: Duplicate message skipped.', [
                'message_id' => $messageId,
                'type' => $message->getType(),
            ]);

            return $envelope;
        }

        // Write full message to inbox for external relay to process
        $inboxMessage = new InboxMessage(
            id: $messageId,
            aggregateId: $message->getAggregateId(),
            aggregateType: $message->getAggregateType(),
            sequence: $message->getSequence(),
            type: $message->getType(),
            payload: $message->getPayload(),
        );

        $this->inboxRepository->save($inboxMessage);

        $this->logger->info('Inbox: Message recorded for external delivery.', [
            'message_id' => $messageId,
            'aggregate_id' => $message->getAggregateId(),
            'sequence' => $message->getSequence(),
            'type' => $message->getType(),
        ]);

        // Do NOT call $stack->next() — external relay handles delivery
        return $envelope;
    }
}
