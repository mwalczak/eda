<?php

declare(strict_types=1);

namespace App\Application\Order\Command;

use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;
use Ramsey\Uuid\Uuid;

class ForwardToExternalOutboxHandler
{
    public function __construct(
        private OutboxRepositoryInterface $outboxRepository,
    ) {}

    public function __invoke(OutboxMessage $message): void
    {
        $externalMessage = new OutboxMessage(
            Uuid::uuid4()->toString(),
            $message->getAggregateId(),
            $message->getAggregateType(),
            $message->getSequence(),
            $message->getType(),
            $message->getPayload(),
            channel: 'external',
        );

        $this->outboxRepository->save($externalMessage);
    }
}
