<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Repository;

use App\Domain\Shared\Entity\InboxMessage;
use App\Domain\Shared\Repository\InboxRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;

class DoctrineInboxRepository implements InboxRepositoryInterface
{
    /** @var EntityRepository<InboxMessage> */
    private EntityRepository $repository;

    public function __construct(
        private readonly EntityManagerInterface $entityManager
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
}
