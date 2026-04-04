<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Messenger\Middleware;

use App\Domain\Shared\Entity\InboxMessage;
use App\Domain\Shared\Entity\OutboxMessage;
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

    public function testNewMessageIsRecordedInInbox(): void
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
            ->with($this->callback(function (InboxMessage $inbox) {
                return $inbox->getId() === 'msg-001'
                    && $inbox->getAggregateId() === 'agg-1'
                    && $inbox->getAggregateType() === 'Test'
                    && $inbox->getSequence() === 1
                    && $inbox->getType() === 'video.created'
                    && $inbox->getPayload() === '{}';
            }));

        $stack = $this->createMock(StackInterface::class);
        $stack->expects($this->never())->method('next');

        $result = $this->middleware->handle($envelope, $stack);

        $this->assertSame($message, $result->getMessage());
    }

    public function testNewMessageDoesNotCallDownstreamHandler(): void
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
            ->method('save');

        // Stack's next() should NOT be called — middleware stops here
        $stack = $this->createMock(StackInterface::class);
        $stack->expects($this->never())->method('next');

        $this->middleware->handle($envelope, $stack);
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

        $this->inboxRepository
            ->expects($this->never())
            ->method('save');

        $stack = $this->createMock(StackInterface::class);
        $stack->expects($this->never())->method('next');

        $result = $this->middleware->handle($envelope, $stack);

        $this->assertSame($message, $result->getMessage());
    }

    public function testNonReceivedMessagePassesThrough(): void
    {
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

        $stack = $this->createMock(StackInterface::class);
        $stack->expects($this->once())->method('next')->willReturn($nextMiddleware);

        $result = $this->middleware->handle($envelope, $stack);

        $this->assertSame($message, $result->getMessage());
    }

    public function testNonOutboxMessagePassesThrough(): void
    {
        // A plain object that is not an OutboxMessage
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

        $stack = $this->createMock(StackInterface::class);
        $stack->expects($this->once())->method('next')->willReturn($nextMiddleware);

        $result = $this->middleware->handle($envelope, $stack);

        $this->assertSame($message, $result->getMessage());
    }

    public function testSameMessageProcessedTwiceIsDeduplicatedOnSecondCall(): void
    {
        $message = new OutboxMessage('msg-004', 'agg-1', 'Test', 1, 'video.created', '{}');

        $callCount = 0;
        $this->inboxRepository
            ->method('exists')
            ->with('msg-004')
            ->willReturnCallback(function () use (&$callCount) {
                return $callCount++ > 0;
            });

        $this->inboxRepository
            ->expects($this->once())
            ->method('save');

        // First call: new message — recorded in inbox
        $envelope1 = new Envelope($message, [new ReceivedStamp('kafka')]);
        $stack1 = $this->createMock(StackInterface::class);
        $stack1->expects($this->never())->method('next');
        $this->middleware->handle($envelope1, $stack1);

        // Second call: duplicate — skipped
        $envelope2 = new Envelope($message, [new ReceivedStamp('kafka')]);
        $stack2 = $this->createMock(StackInterface::class);
        $stack2->expects($this->never())->method('next');

        $this->middleware->handle($envelope2, $stack2);
    }
}
