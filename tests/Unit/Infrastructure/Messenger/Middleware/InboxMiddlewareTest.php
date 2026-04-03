<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Messenger\Middleware;

use App\Domain\Shared\Entity\InboxMessage;
use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Message\HasMessageId;
use App\Domain\Shared\Repository\InboxRepositoryInterface;
use App\Infrastructure\Messenger\Middleware\InboxMiddleware;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

class InboxMiddlewareTest extends TestCase
{
    private MockObject&InboxRepositoryInterface $inboxRepository;
    private InboxMiddleware $middleware;

    protected function setUp(): void
    {
        $this->inboxRepository = $this->createMock(InboxRepositoryInterface::class);
        $this->middleware = new InboxMiddleware($this->inboxRepository, new NullLogger());
    }

    public function testNewMessageIsProcessedAndRecorded(): void
    {
        $message = new OutboxMessage('msg-001', 'agg-1', 'Test', 1, 'video.created', '{}');
        $envelope = new Envelope($message, [new ReceivedStamp('kafka')]);

        $this->inboxRepository
            ->expects($this->once())
            ->method('exists')
            ->with('msg-001')
            ->willReturn(false);

        $this->inboxRepository
            ->expects($this->once())
            ->method('save')
            ->with($this->isInstanceOf(InboxMessage::class));

        // Create a mock for the next middleware in the stack
        $nextMiddleware = $this->createMock(MiddlewareInterface::class);
        $nextMiddleware
            ->expects($this->once())
            ->method('handle')
            ->willReturnArgument(0);

        $stack = $this->createStub(StackInterface::class);
        $stack->method('next')->willReturn($nextMiddleware);

        $result = $this->middleware->handle($envelope, $stack);

        $this->assertSame($message, $result->getMessage());
    }

    public function testDuplicateMessageIsSkipped(): void
    {
        $message = new OutboxMessage('msg-002', 'agg-1', 'Test', 1, 'video.created', '{}');
        $envelope = new Envelope($message, [new ReceivedStamp('kafka')]);

        $this->inboxRepository
            ->expects($this->once())
            ->method('exists')
            ->with('msg-002')
            ->willReturn(true);

        // save() should NOT be called for duplicates
        $this->inboxRepository
            ->expects($this->never())
            ->method('save');

        $stack = $this->createMock(StackInterface::class);
        // next() should NOT be called — the middleware short-circuits
        $stack->expects($this->never())->method('next');

        $result = $this->middleware->handle($envelope, $stack);

        $this->assertSame($message, $result->getMessage());
    }

    public function testNonReceivedMessagePassesThrough(): void
    {
        // Message dispatched locally (no ReceivedStamp) should pass through
        $message = new OutboxMessage('msg-003', 'agg-1', 'Test', 1, 'video.created', '{}');
        $envelope = new Envelope($message); // No ReceivedStamp

        $this->inboxRepository
            ->expects($this->never())
            ->method('exists');

        $nextMiddleware = $this->createMock(MiddlewareInterface::class);
        $nextMiddleware
            ->expects($this->once())
            ->method('handle')
            ->willReturnArgument(0);

        $stack = $this->createStub(StackInterface::class);
        $stack->method('next')->willReturn($nextMiddleware);

        $result = $this->middleware->handle($envelope, $stack);

        $this->assertSame($message, $result->getMessage());
    }

    public function testMessageWithoutHasMessageIdPassesThrough(): void
    {
        // A plain object that doesn't implement HasMessageId
        $message = new \stdClass();
        $envelope = new Envelope($message, [new ReceivedStamp('kafka')]);

        $this->inboxRepository
            ->expects($this->never())
            ->method('exists');

        $nextMiddleware = $this->createMock(MiddlewareInterface::class);
        $nextMiddleware
            ->expects($this->once())
            ->method('handle')
            ->willReturnArgument(0);

        $stack = $this->createStub(StackInterface::class);
        $stack->method('next')->willReturn($nextMiddleware);

        $result = $this->middleware->handle($envelope, $stack);

        $this->assertSame($message, $result->getMessage());
    }

    public function testSameMessageProcessedTwiceIsDeduplicatedOnSecondCall(): void
    {
        $message = new OutboxMessage('msg-004', 'agg-1', 'Test', 1, 'video.created', '{}');

        // First call: new message
        $envelope1 = new Envelope($message, [new ReceivedStamp('kafka')]);

        $callCount = 0;
        $this->inboxRepository
            ->method('exists')
            ->with('msg-004')
            ->willReturnCallback(function () use (&$callCount) {
                return $callCount++ > 0; // false on first call, true on second
            });

        $this->inboxRepository
            ->expects($this->once()) // save only called once
            ->method('save');

        $nextMiddleware = $this->createMock(MiddlewareInterface::class);
        $nextMiddleware
            ->expects($this->once()) // handler called only once
            ->method('handle')
            ->willReturnArgument(0);

        $stack1 = $this->createStub(StackInterface::class);
        $stack1->method('next')->willReturn($nextMiddleware);

        $this->middleware->handle($envelope1, $stack1);

        // Second call: same message ID — should be skipped
        $envelope2 = new Envelope($message, [new ReceivedStamp('kafka')]);

        $stack2 = $this->createMock(StackInterface::class);
        $stack2->expects($this->never())->method('next');

        $this->middleware->handle($envelope2, $stack2);
    }
}
