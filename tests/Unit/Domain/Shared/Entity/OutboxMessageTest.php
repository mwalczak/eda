<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Shared\Entity;

use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Entity\OutboxMessageStatus;
use PHPUnit\Framework\TestCase;

class OutboxMessageTest extends TestCase
{
    public function testConstructorSetsProperties(): void
    {
        $message = new OutboxMessage('msg-123', 'order-A', 'Order', 1, 'OrderCreated', '{"id":"abc"}');

        $this->assertSame('msg-123', $message->getId());
        $this->assertSame('order-A', $message->getAggregateId());
        $this->assertSame('Order', $message->getAggregateType());
        $this->assertSame(1, $message->getSequence());
        $this->assertSame('OrderCreated', $message->getType());
        $this->assertSame('{"id":"abc"}', $message->getPayload());
        $this->assertSame(OutboxMessageStatus::UNSENT, $message->getStatus());
        $this->assertSame(0, $message->getRetryCount());
        $this->assertNull($message->getProcessedAt());
        $this->assertNull($message->getError());
        $this->assertNull($message->getNextRetryAt());
    }

    public function testGetMessageIdReturnsSameAsGetId(): void
    {
        $message = new OutboxMessage('msg-456', 'order-A', 'Order', 1, 'OrderCreated', '{}');

        $this->assertSame($message->getId(), $message->getMessageId());
    }

    public function testMarkAsProcessedSetsStatusAndTimestamp(): void
    {
        $message = new OutboxMessage('msg-789', 'order-A', 'Order', 1, 'OrderCreated', '{}');

        $message->markAsProcessed();

        $this->assertSame(OutboxMessageStatus::PROCESSED, $message->getStatus());
        $this->assertInstanceOf(\DateTimeImmutable::class, $message->getProcessedAt());
    }

    public function testMarkAsFailedIncrementsRetryCountAndSetsStatus(): void
    {
        $message = new OutboxMessage('msg-fail', 'order-A', 'Order', 1, 'OrderCreated', '{}');

        $message->markAsFailed('Connection timeout');

        $this->assertSame(OutboxMessageStatus::FAILED, $message->getStatus());
        $this->assertSame(1, $message->getRetryCount());
        $this->assertSame('Connection timeout', $message->getError());
        $this->assertNotNull($message->getNextRetryAt());
    }

    public function testExhaustedRetriesSetsDeadStatus(): void
    {
        $message = new OutboxMessage('msg-dead', 'order-A', 'Order', 1, 'OrderCreated', '{}', maxRetries: 3);

        $message->markAsFailed('fail 1');
        $this->assertSame(OutboxMessageStatus::FAILED, $message->getStatus());
        $this->assertTrue($message->isRetryable());

        $message->markAsFailed('fail 2');
        $this->assertSame(OutboxMessageStatus::FAILED, $message->getStatus());
        $this->assertTrue($message->isRetryable());

        $message->markAsFailed('fail 3');
        $this->assertSame(OutboxMessageStatus::DEAD, $message->getStatus());
        $this->assertFalse($message->isRetryable());
        $this->assertNull($message->getNextRetryAt());
    }

    public function testExponentialBackoffOnRetry(): void
    {
        $message = new OutboxMessage('msg-bo', 'order-A', 'Order', 1, 'OrderCreated', '{}', maxRetries: 5);

        $message->markAsFailed('fail 1');
        $retry1 = $message->getNextRetryAt();

        $message->markAsFailed('fail 2');
        $retry2 = $message->getNextRetryAt();

        $this->assertNotNull($retry1);
        $this->assertNotNull($retry2);
        // Second retry delay should be longer than first
        $this->assertGreaterThan($retry1, $retry2);
    }

    public function testIsBlockingReturnsTrueForFailedAndDead(): void
    {
        $failed = new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}');
        $failed->markAsFailed('err');
        $this->assertTrue($failed->isBlocking());

        $dead = new OutboxMessage('2', 'order-A', 'Order', 1, 'OrderCreated', '{}', maxRetries: 1);
        $dead->markAsFailed('err');
        $this->assertSame(OutboxMessageStatus::DEAD, $dead->getStatus());
        $this->assertTrue($dead->isBlocking());
    }

    public function testIsBlockingReturnsFalseForUnsentAndProcessed(): void
    {
        $unsent = new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}');
        $this->assertFalse($unsent->isBlocking());

        $processed = new OutboxMessage('2', 'order-A', 'Order', 1, 'OrderCreated', '{}');
        $processed->markAsProcessed();
        $this->assertFalse($processed->isBlocking());
    }

    public function testMarkAsProcessedClearsError(): void
    {
        $message = new OutboxMessage('1', 'order-A', 'Order', 1, 'OrderCreated', '{}');

        $message->markAsFailed('timeout');
        $this->assertSame('timeout', $message->getError());

        $message->markAsProcessed();
        $this->assertNull($message->getError());
    }
}
