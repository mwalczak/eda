<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shared\Entity;

use App\Domain\Shared\Entity\OutboxMessage;
use PHPUnit\Framework\TestCase;

class OutboxMessageTest extends TestCase
{
    public function testConstructorSetsProperties(): void
    {
        $message = new OutboxMessage('msg-123', 'video.created', '{"id":"abc"}');

        $this->assertSame('msg-123', $message->getId());
        $this->assertSame('video.created', $message->getType());
        $this->assertSame('{"id":"abc"}', $message->getPayload());
        $this->assertNull($message->getProcessedAt());
        $this->assertNull($message->getError());
    }

    public function testGetMessageIdReturnsSameAsGetId(): void
    {
        $message = new OutboxMessage('msg-456', 'video.updated', '{}');

        $this->assertSame($message->getId(), $message->getMessageId());
    }

    public function testMarkAsProcessedSetsProcessedAt(): void
    {
        $message = new OutboxMessage('msg-789', 'video.deleted', '{}');

        $this->assertNull($message->getProcessedAt());

        $message->markAsProcessed();

        $this->assertInstanceOf(\DateTimeImmutable::class, $message->getProcessedAt());
    }

    public function testMarkAsFailedSetsError(): void
    {
        $message = new OutboxMessage('msg-fail', 'video.created', '{}');

        $this->assertNull($message->getError());

        $message->markAsFailed('Connection timeout');

        $this->assertSame('Connection timeout', $message->getError());
    }

    public function testMarkAsProcessedThenFailedRetainsBothStates(): void
    {
        $message = new OutboxMessage('msg-both', 'video.created', '{}');

        $message->markAsProcessed();
        $message->markAsFailed('Late failure');

        $this->assertNotNull($message->getProcessedAt());
        $this->assertSame('Late failure', $message->getError());
    }
}
