<?php

declare(strict_types=1);

namespace App\Infrastructure\Messenger\Middleware;

use App\Domain\Shared\Entity\InboxMessage;
use App\Domain\Shared\Message\HasMessageId;
use App\Domain\Shared\Repository\InboxRepositoryInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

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

        // Only apply inbox deduplication on the consumer side (received messages)
        // and only for messages that carry a unique ID
        if (
            !$envelope->last(ReceivedStamp::class)
            || !$message instanceof HasMessageId
        ) {
            return $stack->next()->handle($envelope, $stack);
        }

        $messageId = $message->getMessageId();

        if ($this->inboxRepository->exists($messageId)) {
            $this->logger->info('Inbox: Duplicate message skipped.', [
                'message_id' => $messageId,
                'message_class' => $message::class,
            ]);

            // Return the envelope without calling $stack->next(),
            // effectively skipping all downstream handlers
            return $envelope;
        }

        // Process the message
        $envelope = $stack->next()->handle($envelope, $stack);

        // Record in inbox after successful processing
        $inboxMessage = new InboxMessage(
            id: $messageId,
            occurredAt: new \DateTimeImmutable(),
        );

        $this->inboxRepository->save($inboxMessage);

        $this->logger->info('Inbox: Message processed and recorded.', [
            'message_id' => $messageId,
            'message_class' => $message::class,
        ]);

        return $envelope;
    }
}
