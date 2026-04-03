<?php

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query\ResultSetMapping;

class DoctrineOutboxRepository implements OutboxRepositoryInterface
{
    /** @var EntityRepository<OutboxMessage> */
    private EntityRepository $repository;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
        $this->repository = $entityManager->getRepository(OutboxMessage::class);
    }

    public function save(OutboxMessage $message): void
    {
        $this->entityManager->persist($message);
        $this->entityManager->flush();
    }

    /**
     * @return OutboxMessage[]
     */
    public function findProcessable(int $limit = 10, string $channel = 'kafka'): array
    {
        $sql = <<<'SQL'
            SELECT id FROM outbox_messages
            WHERE status = 'unsent'
              AND channel = :channel
              AND aggregate_id NOT IN (
                  SELECT DISTINCT aggregate_id
                  FROM outbox_messages
                  WHERE status IN ('failed', 'dead')
                    AND channel = :channel
              )
            ORDER BY occurred_at ASC, sequence ASC
            LIMIT :limit
            FOR UPDATE SKIP LOCKED
            SQL;

        return $this->fetchByNativeIds($sql, $limit, $channel);
    }

    /**
     * @return OutboxMessage[]
     */
    public function findRetryable(int $limit = 10, string $channel = 'kafka'): array
    {
        $sql = <<<'SQL'
            SELECT id FROM outbox_messages
            WHERE status = 'failed'
              AND channel = :channel
              AND retry_count < max_retries
              AND next_retry_at <= NOW()
            ORDER BY occurred_at ASC, sequence ASC
            LIMIT :limit
            FOR UPDATE SKIP LOCKED
            SQL;

        return $this->fetchByNativeIds($sql, $limit, $channel);
    }

    /**
     * @return OutboxMessage[]
     */
    private function fetchByNativeIds(string $sql, int $limit, string $channel): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('id', 'id');

        $query = $this->entityManager->createNativeQuery($sql, $rsm);
        $query->setParameter('limit', $limit);
        $query->setParameter('channel', $channel);

        $ids = $query->getSingleColumnResult();

        if (empty($ids)) {
            return [];
        }

        return $this->repository->findBy(['id' => $ids]);
    }
}
