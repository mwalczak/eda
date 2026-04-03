<?php

declare(strict_types=1);

namespace App\Infrastructure\Console\Command;

use App\Domain\Order\Service\ExternalApiClientInterface;
use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:external-outbox-relay',
    description: 'Reads events from the External outbox and sends them to External API in per-aggregate order',
)]
class ExternalOutboxRelayCommand extends Command
{
    private const CHANNEL = 'external';

    public function __construct(
        private OutboxRepositoryInterface $outboxRepository,
        private ExternalApiClientInterface $externalApiClient,
        private EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $this->entityManager->beginTransaction();

        try {
            $retryable = $this->outboxRepository->findRetryable(10, self::CHANNEL);
            $processable = $this->outboxRepository->findProcessable(10, self::CHANNEL);

            $messages = array_merge($retryable, $processable);

            if (empty($messages)) {
                $this->entityManager->commit();
                $io->info('No External messages to process.');

                return Command::SUCCESS;
            }

            foreach ($messages as $message) {
                $this->processMessage($message, $io);
            }

            $this->entityManager->commit();
            $io->success('Processed ' . count($messages) . ' External messages.');
        } catch (\Throwable $e) {
            $this->entityManager->rollback();
            $io->error('Critical error in External relay: ' . $e->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function processMessage(OutboxMessage $message, SymfonyStyle $io): void
    {
        $io->text(sprintf(
            'External [%s] %s seq=%d (aggregate=%s)',
            $message->getStatus()->value,
            $message->getType(),
            $message->getSequence(),
            $message->getAggregateId(),
        ));

        try {
            /** @var array{order_id: string, status: string} $payload */
            $payload = json_decode($message->getPayload(), true, 512, JSON_THROW_ON_ERROR);

            $this->externalApiClient->sendOrderUpdate($payload['order_id'], $payload['status']);

            $message->markAsProcessed();
            $this->outboxRepository->save($message);
        } catch (\Throwable $e) {
            $io->error(sprintf(
                'External failed %s (aggregate=%s, retry=%d/%d): %s',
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
