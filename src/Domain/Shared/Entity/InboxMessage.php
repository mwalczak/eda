<?php

declare(strict_types=1);

namespace App\Domain\Shared\Entity;

use DateTimeImmutable;

class InboxMessage
{
    private DateTimeImmutable $processedAt;

    public function __construct(
        private string $id,
        private DateTimeImmutable $occurredAt
    ) {
        $this->processedAt = new DateTimeImmutable();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    public function getProcessedAt(): DateTimeImmutable
    {
        return $this->processedAt;
    }
}
