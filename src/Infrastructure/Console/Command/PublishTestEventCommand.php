<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Command;

use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:publish-test-event',
    description: 'Publishes a test event to the Outbox',
)]
class PublishTestEventCommand extends Command
{
    public function __construct(
        private readonly OutboxRepositoryInterface $outboxRepository,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $event = new OutboxMessage(
            id: Uuid::uuid4()->toString(),
            aggregateId: 'test-' . Uuid::uuid4()->toString(),
            aggregateType: 'Test',
            sequence: 1,
            type: 'TestEvent',
            payload: json_encode(['message' => 'Hello from Outbox!', 'timestamp' => time()], JSON_THROW_ON_ERROR),
        );

        $this->outboxRepository->save($event);

        $io->success('Event saved to Outbox! ID: ' . $event->getId());

        return Command::SUCCESS;
    }
}
