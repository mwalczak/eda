<?php

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Domain\Shared\Entity\OutboxMessage;
use App\Domain\Shared\Repository\OutboxRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

class DoctrineOutboxRepository implements OutboxRepositoryInterface
{
    /** @var EntityRepository<OutboxMessage> */
    private EntityRepository $repository;

    public function __construct(
        private EntityManagerInterface $entityManager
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
    public function findUnprocessed(int $limit = 10): array
    {
        // Use Native Query for Postgres SKIP LOCKED support
        $sql = 'SELECT id FROM outbox_messages WHERE processed_at IS NULL ORDER BY occurred_at ASC LIMIT :limit FOR UPDATE SKIP LOCKED';

        $rsm = new \Doctrine\ORM\Query\ResultSetMapping();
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
