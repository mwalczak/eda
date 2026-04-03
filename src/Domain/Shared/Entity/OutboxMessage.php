<?php

namespace App\Domain\Shared\Entity;

use App\Domain\Shared\Message\HasMessageId;

class OutboxMessage implements HasMessageId
{
    private string $id;
    private string $aggregateId;
    private string $aggregateType;
    private int $sequence;
    private string $type;
    private string $payload;
    private string $channel;
    private OutboxMessageStatus $status;
    private int $retryCount;
    private int $maxRetries;
    private ?\DateTimeImmutable $nextRetryAt;
    private \DateTimeImmutable $occurredAt;
    private ?\DateTimeImmutable $processedAt = null;
    private ?string $error = null;

    public function __construct(
        string $id,
        string $aggregateId,
        string $aggregateType,
        int $sequence,
        string $type,
        string $payload,
        int $maxRetries = 5,
        string $channel = 'kafka',
    ) {
        $this->id = $id;
        $this->aggregateId = $aggregateId;
        $this->aggregateType = $aggregateType;
        $this->sequence = $sequence;
        $this->type = $type;
        $this->payload = $payload;
        $this->channel = $channel;
        $this->status = OutboxMessageStatus::UNSENT;
        $this->retryCount = 0;
        $this->maxRetries = $maxRetries;
        $this->nextRetryAt = null;
        $this->occurredAt = new \DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getMessageId(): string
    {
        return $this->id;
    }

    public function getAggregateId(): string
    {
        return $this->aggregateId;
    }

    public function getAggregateType(): string
    {
        return $this->aggregateType;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function getChannel(): string
    {
        return $this->channel;
    }

    public function getStatus(): OutboxMessageStatus
    {
        return $this->status;
    }

    public function getRetryCount(): int
    {
        return $this->retryCount;
    }

    public function getMaxRetries(): int
    {
        return $this->maxRetries;
    }

    public function getNextRetryAt(): ?\DateTimeImmutable
    {
        return $this->nextRetryAt;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getProcessedAt(): ?\DateTimeImmutable
    {
        return $this->processedAt;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function markAsProcessed(): void
    {
        $this->status = OutboxMessageStatus::PROCESSED;
        $this->processedAt = new \DateTimeImmutable();
        $this->error = null;
    }

    public function markAsFailed(string $error): void
    {
        $this->retryCount++;
        $this->error = $error;

        if ($this->retryCount >= $this->maxRetries) {
            $this->status = OutboxMessageStatus::DEAD;
            $this->nextRetryAt = null;
        } else {
            $this->status = OutboxMessageStatus::FAILED;
            $delaySeconds = (int) (2 ** $this->retryCount);
            $this->nextRetryAt = new \DateTimeImmutable("+{$delaySeconds} seconds");
        }
    }

    public function markForRetry(): void
    {
        $this->status = OutboxMessageStatus::UNSENT;
        $this->nextRetryAt = null;
    }

    public function isRetryable(): bool
    {
        return $this->status === OutboxMessageStatus::FAILED
            && $this->retryCount < $this->maxRetries;
    }

    public function isBlocking(): bool
    {
        return $this->status === OutboxMessageStatus::FAILED
            || $this->status === OutboxMessageStatus::DEAD;
    }
}
