<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shared\Entity;

use App\Domain\Shared\Entity\InboxMessage;
use PHPUnit\Framework\TestCase;

class InboxMessageTest extends TestCase
{
    public function testConstructorSetsProperties(): void
    {
        $occurredAt = new \DateTimeImmutable('2026-01-15 10:00:00');
        $message = new InboxMessage('inbox-123', $occurredAt);

        $this->assertSame('inbox-123', $message->getId());
        $this->assertSame($occurredAt, $message->getOccurredAt());
        $this->assertNotSame($occurredAt, $message->getProcessedAt());
    }

    public function testProcessedAtIsSetAutomatically(): void
    {
        $before = new \DateTimeImmutable();
        $message = new InboxMessage('inbox-456', new \DateTimeImmutable());
        $after = new \DateTimeImmutable();

        $this->assertGreaterThanOrEqual($before, $message->getProcessedAt());
        $this->assertLessThanOrEqual($after, $message->getProcessedAt());
    }

    public function testTwoInboxMessagesWithDifferentIdsAreDistinct(): void
    {
        $occurredAt = new \DateTimeImmutable();
        $message1 = new InboxMessage('inbox-aaa', $occurredAt);
        $message2 = new InboxMessage('inbox-bbb', $occurredAt);

        $this->assertNotSame($message1->getId(), $message2->getId());
    }
}
