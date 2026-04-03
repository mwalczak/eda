<?php

declare(strict_types=1);

namespace App\Domain\Shared\Repository;

use App\Domain\Shared\Entity\InboxMessage;

interface InboxRepositoryInterface
{
    public function save(InboxMessage $message): void;

    public function exists(string $id): bool;

    /**
     * Find UNSENT inbox messages whose aggregate has no FAILED/DEAD predecessor.
     *
     * @return InboxMessage[]
     */
    public function findProcessable(int $limit = 10): array;

    /**
     * Find FAILED inbox messages that are due for retry.
     *
     * @return InboxMessage[]
     */
    public function findRetryable(int $limit = 10): array;
}
