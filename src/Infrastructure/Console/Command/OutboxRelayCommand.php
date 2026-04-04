<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Command;

use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(
    name: 'app:outbox-relay',
    description: 'Reads events from Outbox and dispatches them to Messenger (Kafka)',
)]
class OutboxRelayCommand extends Command
{
    public function __construct(
        private readonly OutboxRepositoryInterface $outboxRepository,
        private readonly MessageBusInterface $bus,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->entityManager->beginTransaction();

        try {
            $retryable = $this->outboxRepository->findRetryable(10);
            $processable = $this->outboxRepository->findProcessable(10);

            $messages = array_merge($retryable, $processable);

            if (empty($messages)) {
                $this->entityManager->commit();
                $io->info('No messages to process.');

                return Command::SUCCESS;
            }

            foreach ($messages as $message) {
                $this->processMessage($message, $io);
            }

            $this->entityManager->commit();
            $io->success('Processed ' . count($messages) . ' messages.');
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            $io->error('Critical error in relay: ' . $e->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function processMessage(OutboxMessage $message, SymfonyStyle $io): void
    {
        $io->text(sprintf(
            'Processing [%s] %s seq=%d (aggregate=%s)',
            $message->getStatus()->value,
            $message->getType(),
            $message->getSequence(),
            $message->getAggregateId(),
        ));

        try {
            $this->bus->dispatch($message);
            $message->markAsProcessed();
            $this->outboxRepository->save($message);
        } catch (\Throwable $e) {
            $io->error(sprintf(
                'Failed %s (aggregate=%s, retry=%d/%d): %s',
                $message->getId(),
                $message->getAggregateId(),
                $message->getRetryCount() + 1,
                $message->getMaxRetries(),
                $e->getMessage(),
            ));
            $message->markAsFailed($e->getMessage());
            $this->outboxRepository->save($message);
        }
    }
}
