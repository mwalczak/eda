<?php

namespace App\Infrastructure\Console\Command;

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
        private OutboxRepositoryInterface $outboxRepository,
        private MessageBusInterface $bus,
        private EntityManagerInterface $entityManager
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->entityManager->beginTransaction();

        try {
            $messages = $this->outboxRepository->findUnprocessed(10);

            if (empty($messages)) {
                $this->entityManager->commit();
                $io->info('No unprocessed messages found.');
                return Command::SUCCESS;
            }

            foreach ($messages as $message) {
                $io->text("Processing message ID: " . $message->getId());

                try {
                    // Dispatch the entity itself
                    $this->bus->dispatch($message);

                    $message->markAsProcessed();
                    // Just persist (unit of work handles update on flush/commit)
                    $this->outboxRepository->save($message);

                } catch (\Throwable $e) {
                    $io->error("Failed to process message {$message->getId()}: " . $e->getMessage());
                    $message->markAsFailed($e->getMessage());
                    $this->outboxRepository->save($message);
                }
            }

            // Commit the transaction, releasing the locks and saving changes
            $this->entityManager->commit();
            $io->success('Processed ' . count($messages) . ' messages.');

        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            $io->error("Critical error in relay: " . $e->getMessage());
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
