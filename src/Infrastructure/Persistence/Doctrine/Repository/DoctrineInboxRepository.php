<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Domain\Shared\Entity\InboxMessage;
use App\Domain\Shared\Repository\InboxRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query\ResultSetMapping;

class DoctrineInboxRepository implements InboxRepositoryInterface
{
    /** @var EntityRepository<InboxMessage> */
    private EntityRepository $repository;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
        $this->repository = $entityManager->getRepository(InboxMessage::class);
    }

    public function save(InboxMessage $message): void
    {
        $this->entityManager->persist($message);
        $this->entityManager->flush();
    }

    public function exists(string $id): bool
    {
        return $this->repository->find($id) !== null;
    }

    /**
     * @return InboxMessage[]
     */
    public function findProcessable(int $limit = 10): array
    {
        $sql = <<<'SQL'
            SELECT id FROM inbox_messages
            WHERE status = 'unsent'
              AND aggregate_id NOT IN (
                  SELECT DISTINCT aggregate_id
                  FROM inbox_messages
                  WHERE status IN ('failed', 'dead')
              )
            ORDER BY occurred_at ASC, sequence ASC
            LIMIT :limit
            FOR UPDATE SKIP LOCKED
            SQL;

        return $this->fetchByNativeIds($sql, $limit);
    }

    /**
     * @return InboxMessage[]
     */
    public function findRetryable(int $limit = 10): array
    {
        $sql = <<<'SQL'
            SELECT id FROM inbox_messages
            WHERE status = 'failed'
              AND retry_count < max_retries
              AND next_retry_at <= NOW()
            ORDER BY occurred_at ASC, sequence ASC
            LIMIT :limit
            FOR UPDATE SKIP LOCKED
            SQL;

        return $this->fetchByNativeIds($sql, $limit);
    }

    /**
     * @return InboxMessage[]
     */
    private function fetchByNativeIds(string $sql, int $limit): array
    {
        $rsm = new ResultSetMapping();
        $rsm->addScalarResult('id', 'id');

        $query = $this->entityManager->createNativeQuery($sql, $rsm);
        $query->setParameter('limit', $limit);

        $ids = $query->getSingleColumnResult();

        if (empty($ids)) {
            return [];
        }

        return $this->repository->findBy(['id' => $ids]);
    }
}
