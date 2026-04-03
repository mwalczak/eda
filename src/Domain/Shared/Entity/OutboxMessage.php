<?php

namespace App\Domain\Shared\Entity;

use App\Domain\Shared\Message\HasMessageId;
use Doctrine\ORM\Mapping as ORM;

class OutboxMessage implements HasMessageId
{
    private string $id;
    private string $type;
    private string $payload;
    private \DateTimeImmutable $occurredAt;
    private ?\DateTimeImmutable $processedAt = null;
    private ?string $error = null;

    public function __construct(string $id, string $type, string $payload)
    {
        $this->id = $id;
        $this->type = $type;
        $this->payload = $payload;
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

    public function getType(): string
    {
        return $this->type;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getProcessedAt(): ?\DateTimeImmutable
    {
        return $this->processedAt;
    }

    public function markAsProcessed(): void
    {
        $this->processedAt = new \DateTimeImmutable();
    }

    public function markAsFailed(string $error): void
    {
        $this->error = $error;
    }

    public function getError(): ?string
    {
        return $this->error;
    }
}
